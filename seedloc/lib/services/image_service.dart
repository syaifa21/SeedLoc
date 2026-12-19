import 'dart:io';
import 'dart:math' as math;
import 'dart:typed_data';
import 'dart:ui' as ui;
import 'package:flutter/material.dart';
import 'package:image/image.dart' as img;
import 'package:image_picker/image_picker.dart';
import 'package:path/path.dart' as path;
import 'package:path_provider/path_provider.dart';

class ImageService {
  static final ImagePicker _picker = ImagePicker();

  // Resolusi output ringan: 720 x 1280 (portrait dari 1280 x 720) tanpa kompresi berlebih
  static const int _outW = 720;
  static const int _outH = 1280;

  static const List<String> _monthsShort = [
    'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun',
    'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec',
  ];

  static Future<String?> pickImage({
    required String geotagInfo,
    required String customFileName,
    required String tempPath,
    double? latitude,
    double? longitude,
    double? accuracy,
    double? heading,
    DateTime? timestamp,
  }) async {
    try {
      // Ambil foto dari kamera langsung di resolusi max 1280x720 (imageQuality: 100 = tanpa kompresi tambahan)
      final XFile? image = await _picker.pickImage(
        source: ImageSource.camera,
        maxWidth: 1280,
        maxHeight: 1280,
        imageQuality: 100,
      );
      if (image != null) {
        final String rawImagePath = image.path;
        final File rawFile = File(rawImagePath);
        final Uint8List bytes = await rawFile.readAsBytes();

        // Proses Stamping langsung dengan decoder native Flutter (jauh lebih cepat & ringan)
        final String stampedImagePath = await _stampImageWithGeotagData(
          bytes,
          customFileName,
          latitude: latitude,
          longitude: longitude,
          accuracy: accuracy,
          heading: heading,
          timestamp: timestamp ?? DateTime.now(),
        );

        // Hapus foto mentah asli untuk menghemat ruang
        if (await rawFile.exists()) {
          await rawFile.delete();
        }

        return stampedImagePath;
      }
    } catch (e) {
      print('Error picking image: $e');
    }
    return null;
  }

  /// Konversi derajat kompas (0..359) menjadi arah mata angin 8 penjuru (N, NE, E, SE, S, SW, W, NW)
  static String _cardinalDirection(double heading) {
    const dirs = ['N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW'];
    final double normalized = ((heading % 360) + 360) % 360;
    final int idx = ((normalized + 22.5) ~/ 45) % 8;
    return dirs[idx];
  }

  /// Format tanggal & waktu seperti: Dec 9, 2026 10:31:18
  static String _formatTimestamp(DateTime dt) {
    final String mon = _monthsShort[dt.month - 1];
    final String hh = dt.hour.toString().padLeft(2, '0');
    final String mm = dt.minute.toString().padLeft(2, '0');
    final String ss = dt.second.toString().padLeft(2, '0');
    return '$mon ${dt.day}, ${dt.year} $hh:$mm:$ss';
  }

  /// Format koordinat & akurasi seperti: 6.8574S 108.4487E ±2.00m
  static String _formatCoordinateLine(double? lat, double? lng, double? accuracy) {
    final double latVal = lat ?? 0.0;
    final double lngVal = lng ?? 0.0;
    final String latDir = latVal >= 0 ? 'N' : 'S';
    final String lngDir = lngVal >= 0 ? 'E' : 'W';
    final String latStr = '${latVal.abs().toStringAsFixed(4)}$latDir';
    final String lngStr = '${lngVal.abs().toStringAsFixed(4)}$lngDir';
    if (accuracy != null && accuracy >= 0) {
      return '$latStr $lngStr ±${accuracy.toStringAsFixed(2)}m';
    }
    return '$latStr $lngStr';
  }

  /// Gambar kompas transparan di pojok kiri atas (cincin gelap semi-transparan + N/E/S/W berputar + jarum cyan ke atas)
  static void _drawCompassOverlay(Canvas canvas, Offset center, double radius, double heading) {
    final double ringStroke = radius * 0.24;
    final double ringRadius = radius - ringStroke / 2;

    // 1. Cincin lingkaran abu-abu gelap semi-transparan (tengah bolong/transparan)
    final Paint ringPaint = Paint()
      ..color = const Color.fromARGB(135, 32, 32, 32)
      ..style = PaintingStyle.stroke
      ..strokeWidth = ringStroke
      ..isAntiAlias = true;
    canvas.drawCircle(center, ringRadius, ringPaint);

    // 2. Label mata angin N, E, S, W di atas cincin (berputar sesuai -heading, huruf tetap tegak)
    final double normalizedHeading = ((heading % 360) + 360) % 360;
    final double baseRad = (-normalizedHeading) * math.pi / 180.0;

    final List<MapEntry<String, double>> cardinals = [
      const MapEntry('N', 0.0),
      const MapEntry('E', math.pi / 2),
      const MapEntry('S', math.pi),
      const MapEntry('W', 3 * math.pi / 2),
    ];

    final TextStyle dirStyle = TextStyle(
      color: Colors.white,
      fontSize: radius * 0.23,
      fontWeight: FontWeight.w800,
      height: 1.0,
      shadows: const [
        Shadow(
          color: Color.fromARGB(180, 0, 0, 0),
          blurRadius: 2.0,
          offset: Offset(0.7, 0.7),
        ),
      ],
    );

    for (final entry in cardinals) {
      final double angle = baseRad + entry.value;
      final double lx = center.dx + math.sin(angle) * ringRadius;
      final double ly = center.dy - math.cos(angle) * ringRadius;

      final TextPainter tp = TextPainter(
        text: TextSpan(text: entry.key, style: dirStyle),
        textDirection: TextDirection.ltr,
      )..layout();

      tp.paint(canvas, Offset(lx - tp.width / 2, ly - tp.height / 2));
    }

    // 3. Jarum kompas segitiga panjang berwarna cyan cerah menunjuk ke atas (arah bidik kamera)
    final double tipY = center.dy - ringRadius * 0.78;
    final double baseY = center.dy + ringRadius * 0.56;
    final double halfBaseW = ringRadius * 0.17;

    final Path needlePath = Path()
      ..moveTo(center.dx, tipY)
      ..lineTo(center.dx + halfBaseW, baseY)
      ..lineTo(center.dx - halfBaseW, baseY)
      ..close();

    // Bayangan tipis jarum
    final Paint shadowPaint = Paint()
      ..color = const Color.fromARGB(110, 0, 0, 0)
      ..style = PaintingStyle.fill
      ..maskFilter = const MaskFilter.blur(BlurStyle.normal, 2.0)
      ..isAntiAlias = true;
    canvas.drawPath(needlePath.shift(const Offset(1.2, 1.2)), shadowPaint);

    // Isi jarum cyan
    final Paint needlePaint = Paint()
      ..color = const Color(0xFF00B8D4)
      ..style = PaintingStyle.fill
      ..isAntiAlias = true;
    canvas.drawPath(needlePath, needlePaint);
  }

  /// Gambar teks watermark rata kanan di pojok kanan bawah tanpa kotak background
  static void _drawBottomRightStamp(
    Canvas canvas,
    double width,
    double height,
    List<String> lines,
  ) {
    const double marginRight = 14.0;
    const double marginBottom = 14.0;
    const double fontSize = 26.0;
    const double lineGap = 3.0;

    const TextStyle textStyle = TextStyle(
      color: Colors.white,
      fontSize: fontSize,
      fontWeight: FontWeight.w500,
      height: 1.12,
      shadows: [
        Shadow(
          color: Color.fromARGB(210, 0, 0, 0),
          blurRadius: 3.0,
          offset: Offset(1.2, 1.2),
        ),
        Shadow(
          color: Color.fromARGB(140, 0, 0, 0),
          blurRadius: 6.0,
          offset: Offset(0, 0.8),
        ),
      ],
    );

    final List<TextPainter> painters = lines.map((line) {
      return TextPainter(
        text: TextSpan(text: line, style: textStyle),
        textDirection: TextDirection.ltr,
        textAlign: TextAlign.right,
      )..layout(maxWidth: width - marginRight * 2);
    }).toList();

    double totalH = 0;
    for (int i = 0; i < painters.length; i++) {
      totalH += painters[i].height;
      if (i < painters.length - 1) totalH += lineGap;
    }

    double currentY = height - marginBottom - totalH;
    for (final tp in painters) {
      final double dx = width - marginRight - tp.width;
      tp.paint(canvas, Offset(dx, currentY));
      currentY += tp.height + lineGap;
    }
  }

  static Future<String> _stampImageWithGeotagData(
    Uint8List rawBytes,
    String customFileName, {
    double? latitude,
    double? longitude,
    double? accuracy,
    double? heading,
    required DateTime timestamp,
  }) async {
    // 1. Decode langsung via engine native Flutter (otomatis menghormati orientasi EXIF & jauh lebih cepat)
    final ui.Codec codec = await ui.instantiateImageCodec(rawBytes);
    final ui.FrameInfo frame = await codec.getNextFrame();
    final ui.Image baseUiImage = frame.image;

    final ui.PictureRecorder recorder = ui.PictureRecorder();
    final Canvas canvas = Canvas(
      recorder,
      Rect.fromLTWH(0, 0, _outW.toDouble(), _outH.toDouble()),
    );

    // 2. Gambar foto dasar memenuhi kanvas 720x1280 (portrait), putar 90° jika foto landscape
    final double srcW = baseUiImage.width.toDouble();
    final double srcH = baseUiImage.height.toDouble();
    final Rect srcRect = Rect.fromLTWH(0, 0, srcW, srcH);
    final Paint photoPaint = Paint()..filterQuality = FilterQuality.medium;

    canvas.save();
    if (srcW > srcH) {
      // Foto landscape (mis. 1280x720) -> putar 90° searah jarum jam ke portrait 720x1280
      canvas.translate(_outW.toDouble(), 0);
      canvas.rotate(math.pi / 2);
      final double dstW = _outH.toDouble();
      final double dstH = _outW.toDouble();
      final double scale = math.max(dstW / srcW, dstH / srcH);
      final double drawW = srcW * scale;
      final double drawH = srcH * scale;
      final double dx = (dstW - drawW) / 2;
      final double dy = (dstH - drawH) / 2;
      canvas.drawImageRect(baseUiImage, srcRect, Rect.fromLTWH(dx, dy, drawW, drawH), photoPaint);
    } else {
      final double dstW = _outW.toDouble();
      final double dstH = _outH.toDouble();
      final double scale = math.max(dstW / srcW, dstH / srcH);
      final double drawW = srcW * scale;
      final double drawH = srcH * scale;
      final double dx = (dstW - drawW) / 2;
      final double dy = (dstH - drawH) / 2;
      canvas.drawImageRect(baseUiImage, srcRect, Rect.fromLTWH(dx, dy, drawW, drawH), photoPaint);
    }
    canvas.restore();

    // 3. Kompas transparan di pojok kiri atas (skala proporsional untuk 720x1280)
    final double headingVal = heading ?? 0.0;
    const double compassRadius = 70.0;
    const double compassMargin = 12.0;
    _drawCompassOverlay(
      canvas,
      const Offset(compassMargin + compassRadius, compassMargin + compassRadius),
      compassRadius,
      headingVal,
    );

    // 4. Teks watermark rata kanan di pojok kanan bawah (tanpa peta, tanpa kotak)
    final int headingDeg = ((headingVal.round() % 360) + 360) % 360;
    final List<String> stampLines = [
      _formatTimestamp(timestamp),
      _formatCoordinateLine(latitude, longitude, accuracy),
      '$headingDeg° ${_cardinalDirection(headingVal)}',
    ];
    _drawBottomRightStamp(canvas, _outW.toDouble(), _outH.toDouble(), stampLines);

    // 5. Render hasil akhir ke gambar JPG tanpa kompresi (quality: 100)
    final ui.Picture picture = recorder.endRecording();
    final ui.Image finalUiImage = await picture.toImage(_outW, _outH);
    final ByteData? rgbaBytes = await finalUiImage.toByteData(format: ui.ImageByteFormat.rawRgba);

    baseUiImage.dispose();
    finalUiImage.dispose();
    picture.dispose();

    if (rgbaBytes == null) {
      throw Exception('Gagal merender hasil stamping foto.');
    }

    final img.Image outputImage = img.Image.fromBytes(
      width: _outW,
      height: _outH,
      bytes: rgbaBytes.buffer,
      numChannels: 4,
      order: img.ChannelOrder.rgba,
    );

    // 6. Simpan ke folder images aplikasi
    final Directory appDir = await getApplicationDocumentsDirectory();
    final String imagesDirPath = path.join(appDir.path, 'images');
    final Directory imagesDir = Directory(imagesDirPath);
    if (!await imagesDir.exists()) {
      await imagesDir.create(recursive: true);
    }

    final String fileName = '$customFileName.jpg';
    final String filePath = path.join(imagesDirPath, fileName);

    await File(filePath).writeAsBytes(img.encodeJpg(outputImage, quality: 100));
    return filePath;
  }

  static Future<void> deleteImage(String imagePath) async {
    try {
      final File imageFile = File(imagePath);
      if (await imageFile.exists()) {
        await imageFile.delete();
      }
    } catch (e) {
      print('Error deleting image: $e');
    }
  }
}
