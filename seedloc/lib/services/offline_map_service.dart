import 'dart:io';
import 'dart:math' as math;
import 'package:flutter/widgets.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:http/http.dart' as http;
import 'package:path_provider/path_provider.dart';
import 'package:path/path.dart' as path;
import 'package:shared_preferences/shared_preferences.dart';

/// Provider Peta Hybrid: Mengutamakan file tile lokal offline dari disk,
/// jika belum terdownload maka fallback ke cached / network tile provider.
class OfflineHybridTileProvider extends TileProvider {
  final String offlineDir;
  final TileProvider fallbackProvider;

  OfflineHybridTileProvider({
    required this.offlineDir,
    required this.fallbackProvider,
  });

  @override
  ImageProvider getImage(TileCoordinates coordinates, TileLayer options) {
    final localFile = File('$offlineDir/${coordinates.z}/${coordinates.x}/${coordinates.y}.png');
    if (localFile.existsSync()) {
      return FileImage(localFile);
    }
    return fallbackProvider.getImage(coordinates, options);
  }
}

class OfflineMapService {
  static const String _prefLastDownload = 'offline_map_last_download';
  static const String _prefLastLat = 'offline_map_last_lat';
  static const String _prefLastLng = 'offline_map_last_lng';
  static const String _prefLastRadius = 'offline_map_last_radius';

  /// Folder penyimpanan tile peta offline di perangkat
  static Future<Directory> getOfflineTilesDir() async {
    final appDir = await getApplicationDocumentsDirectory();
    final dir = Directory(path.join(appDir.path, 'offline_map_tiles'));
    if (!await dir.exists()) {
      await dir.create(recursive: true);
    }
    return dir;
  }

  /// Menghitung jumlah tile yang sudah tersimpan dan estimasi ukuran (MB)
  static Future<Map<String, dynamic>> getStorageInfo() async {
    try {
      final dir = await getOfflineTilesDir();
      int count = 0;
      int totalBytes = 0;

      if (await dir.exists()) {
        await for (final entity in dir.list(recursive: true, followLinks: false)) {
          if (entity is File && entity.path.endsWith('.png')) {
            count++;
            totalBytes += await entity.length();
          }
        }
      }

      final prefs = await SharedPreferences.getInstance();
      final lastDownloadStr = prefs.getString(_prefLastDownload);
      final lastLat = prefs.getDouble(_prefLastLat);
      final lastLng = prefs.getDouble(_prefLastLng);
      final lastRadius = prefs.getDouble(_prefLastRadius) ?? 15.0;

      DateTime? lastDownload;
      if (lastDownloadStr != null) {
        lastDownload = DateTime.tryParse(lastDownloadStr);
      }

      final double sizeMB = totalBytes / (1024 * 1024);

      return {
        'tileCount': count,
        'totalBytes': totalBytes,
        'sizeMB': sizeMB,
        'lastDownload': lastDownload,
        'lastLat': lastLat,
        'lastLng': lastLng,
        'radiusKm': lastRadius,
      };
    } catch (e) {
      return {
        'tileCount': 0,
        'totalBytes': 0,
        'sizeMB': 0.0,
        'lastDownload': null,
        'lastLat': null,
        'lastLng': null,
        'radiusKm': 15.0,
      };
    }
  }

  /// Hapus seluruh tile peta offline untuk membersihkan ruang penyimpanan
  static Future<void> clearOfflineTiles() async {
    try {
      final dir = await getOfflineTilesDir();
      if (await dir.exists()) {
        await dir.delete(recursive: true);
        await dir.create(recursive: true);
      }
      final prefs = await SharedPreferences.getInstance();
      await prefs.remove(_prefLastDownload);
      await prefs.remove(_prefLastLat);
      await prefs.remove(_prefLastLng);
      await prefs.remove(_prefLastRadius);
    } catch (e) {
      print('Error clearing offline tiles: $e');
    }
  }

  /// Konversi latitude ke Slippy Tile Y
  static int latToTileY(double lat, int zoom) {
    final latRad = lat * math.pi / 180.0;
    final n = math.pow(2.0, zoom);
    final y = ((1.0 - math.log(math.tan(latRad) + 1.0 / math.cos(latRad)) / math.pi) / 2.0 * n).floor();
    return y.clamp(0, (n - 1).toInt());
  }

  /// Konversi longitude ke Slippy Tile X
  static int lonToTileX(double lon, int zoom) {
    final n = math.pow(2.0, zoom);
    final x = (((lon + 180.0) / 360.0) * n).floor();
    return x.clamp(0, (n - 1).toInt());
  }

  /// Unduh Peta Otomatis Radius 15 km
  /// Mencakup zoom level 12..15 untuk seluruh radius 15 km, dan zoom 16 untuk radius inti 4 km.
  static Future<Map<String, dynamic>> downloadOfflineMap({
    required double centerLat,
    required double centerLng,
    double radiusKm = 15.0,
    void Function(int done, int total, String status)? onProgress,
    bool Function()? isCancelled,
  }) async {
    final offlineDir = await getOfflineTilesDir();

    // 1 derajat latitude ~ 111.32 km
    final double deltaLat = radiusKm / 111.32;
    final double deltaLng = radiusKm / (111.32 * math.cos(centerLat * math.pi / 180.0));

    final double minLat = centerLat - deltaLat;
    final double maxLat = centerLat + deltaLat;
    final double minLng = centerLng - deltaLng;
    final double maxLng = centerLng + deltaLng;

    // Untuk zoom 16 (detail pohon/jalur), gunakan radius 4 km di pusat area kerja agar hemat kuota
    final double coreDeltaLat = 4.0 / 111.32;
    final double coreDeltaLng = 4.0 / (111.32 * math.cos(centerLat * math.pi / 180.0));
    final double coreMinLat = centerLat - coreDeltaLat;
    final double coreMaxLat = centerLat + coreDeltaLat;
    final double coreMinLng = centerLng - coreDeltaLng;
    final double coreMaxLng = centerLng + coreDeltaLng;

    // Kumpulkan daftar tile yang perlu diunduh
    final List<Map<String, int>> tasks = [];

    for (int z = 12; z <= 16; z++) {
      final double bMinLat = (z == 16) ? coreMinLat : minLat;
      final double bMaxLat = (z == 16) ? coreMaxLat : maxLat;
      final double bMinLng = (z == 16) ? coreMinLng : minLng;
      final double bMaxLng = (z == 16) ? coreMaxLng : maxLng;

      final y1 = latToTileY(bMaxLat, z);
      final y2 = latToTileY(bMinLat, z);
      final x1 = lonToTileX(bMinLng, z);
      final x2 = lonToTileX(bMaxLng, z);

      final minY = math.min(y1, y2);
      final maxY = math.max(y1, y2);
      final minX = math.min(x1, x2);
      final maxX = math.max(x1, x2);

      for (int x = minX; x <= maxX; x++) {
        for (int y = minY; y <= maxY; y++) {
          tasks.add({'z': z, 'x': x, 'y': y});
        }
      }
    }

    final int total = tasks.length;
    onProgress?.call(0, total, 'Menyiapkan daftar $total tile...');

    // Buat client HTTP dengan User-Agent yang sesuai
    final client = http.Client();
    final headers = {
      'User-Agent': 'Mozilla/5.0 (Linux; Android 10; Mobile) SeedLoc/2.0 (Forest Survey)',
      'Accept': 'image/png,image/*;q=0.8',
    };

    int downloaded = 0;
    int skipped = 0;
    int failed = 0;

    // Worker pool: 6 koneksi paralel
    const int concurrency = 6;
    int currentIndex = 0;

    Future<void> worker() async {
      while (true) {
        if (isCancelled?.call() == true) return;

        int taskIndex;
        if (currentIndex >= tasks.length) return;
        taskIndex = currentIndex++;

        final t = tasks[taskIndex];
        final z = t['z']!;
        final x = t['x']!;
        final y = t['y']!;

        final tilePath = path.join(offlineDir.path, '$z', '$x', '$y.png');
        final tileFile = File(tilePath);

        // Jika tile sudah ada di lokal, lewati
        if (tileFile.existsSync() && tileFile.lengthSync() > 100) {
          skipped++;
          downloaded++;
          if (downloaded % 5 == 0 || downloaded == total) {
            onProgress?.call(downloaded, total, 'Memeriksa tile ($downloaded/$total)...');
          }
          continue;
        }

        bool success = false;
        final tileUrls = [
          'https://mt1.google.com/vt/lyrs=y&hl=id&x=$x&y=$y&z=$z',
          'https://mt0.google.com/vt/lyrs=s&hl=id&x=$x&y=$y&z=$z',
          'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/$z/$y/$x',
        ];

        for (final url in tileUrls) {
          try {
            final res = await client
                .get(Uri.parse(url), headers: headers)
                .timeout(const Duration(seconds: 8));

            if (res.statusCode == 200 && res.bodyBytes.length > 100) {
              await tileFile.parent.create(recursive: true);
              await tileFile.writeAsBytes(res.bodyBytes);
              success = true;
              break;
            }
          } catch (_) {
            // Coba server alternatif
          }
        }

        downloaded++;
        if (!success) {
          failed++;
        }

        if (downloaded % 5 == 0 || downloaded == total) {
          onProgress?.call(downloaded, total, 'Mengunduh tile ($downloaded/$total)...');
        }

        // Sedikit jeda ramah server
        await Future.delayed(const Duration(milliseconds: 15));
      }
    }

    try {
      final futures = List.generate(concurrency, (_) => worker());
      await Future.wait(futures);
    } finally {
      client.close();
    }

    final bool cancelled = isCancelled?.call() == true;

    // Simpan metadata unduhan
    if (!cancelled && downloaded > 0) {
      final prefs = await SharedPreferences.getInstance();
      await prefs.setString(_prefLastDownload, DateTime.now().toIso8601String());
      await prefs.setDouble(_prefLastLat, centerLat);
      await prefs.setDouble(_prefLastLng, centerLng);
      await prefs.setDouble(_prefLastRadius, radiusKm);
    }

    final storageInfo = await getStorageInfo();

    return {
      'success': !cancelled && failed < (total * 0.3),
      'cancelled': cancelled,
      'total': total,
      'downloaded': downloaded - skipped,
      'skipped': skipped,
      'failed': failed,
      'tileCount': storageInfo['tileCount'],
      'sizeMB': storageInfo['sizeMB'],
      'message': cancelled
          ? 'Unduh peta dibatalkan.'
          : 'Berhasil mengunduh peta offline 15 km (${storageInfo['tileCount']} tile, ${(storageInfo['sizeMB'] as double).toStringAsFixed(1)} MB).',
    };
  }
}
