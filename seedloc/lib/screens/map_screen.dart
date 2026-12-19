import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:math' as math;
import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import 'package:flutter_compass/flutter_compass.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:latlong2/latlong.dart';
import 'package:geolocator/geolocator.dart';
import 'package:path_provider/path_provider.dart';
import 'package:share_plus/share_plus.dart';
import 'package:flutter_map_cache/flutter_map_cache.dart';
import 'package:http_cache_hive_store/http_cache_hive_store.dart';
import '../database/database_helper.dart';
import '../models/geotag.dart';
import '../services/location_service.dart';
import '../services/offline_map_service.dart';

class _KmlLayerItem {
  final String id;
  final String name;
  final String filePath;
  bool visible;
  int colorValue;
  final List<List<LatLng>> polygons;
  final List<List<LatLng>> polylines;
  final List<Map<String, dynamic>> points;
  final LatLngBounds? bounds;

  _KmlLayerItem({
    required this.id,
    required this.name,
    required this.filePath,
    required this.visible,
    required this.colorValue,
    required this.polygons,
    required this.polylines,
    required this.points,
    required this.bounds,
  });

  Color get color => Color(colorValue);
}

class MapScreen extends StatefulWidget {
  const MapScreen({super.key});

  @override
  State<MapScreen> createState() => _MapScreenState();
}

class _MapScreenState extends State<MapScreen> {
  final MapController _mapController = MapController();

  // Posisi Default (Indonesia) - hanya placeholder jika GPS mati total
  LatLng _currentLocation = const LatLng(-6.2088, 106.8456);
  double _currentAccuracy = 0;

  bool _isFirstLoad = true;
  String _errorMessage = '';

  // Layer dikunci ke Google Terrain + Offline Cache 20km
  bool _showPlantedTrees = true;
  List<Geotag> _plantedTrees = [];
  bool _isAutoDownloading20Km = false;
  double _autoDownloadProgress = 0.0;
  bool _autoDownloadTriggered = false;

  // Kompas, Rotasi Peta & Update GPS per 2 detik
  double? _compassHeading;
  double _mapRotation = 0.0;
  Timer? _gpsRefreshTimer;
  bool _isRefreshingGps = false;
  StreamSubscription<CompassEvent>? _compassSub;

  // Multi-Layer KML kustom dari HP petugas (bisa >1, on/off masing-masing, ganti warna, zoom to layer)
  final List<_KmlLayerItem> _kmlLayers = [];
  static const List<int> _kmlColorPalette = [
    0xFFEA580C, // Deep Orange
    0xFF0284C7, // Sky Blue
    0xFF7C3AED, // Purple
    0xFFDB2777, // Pink
    0xFF0D9488, // Teal
    0xFFD97706, // Amber
    0xFFDC2626, // Red
  ];

  // Auto-download tile saat geser peta
  Timer? _panDownloadDebounce;
  LatLng? _lastPanDownloadCenter;

  // Mode Rekam Jalur (Tracklog ON/OFF - default OFF agar hemat memori)
  bool _isRecordingTrack = false;
  final List<LatLng> _trackPoints = [];
  final List<DateTime> _trackTimes = [];
  static const int _maxTrackPoints = 5000;

  // Target Navigasi Pohon di Peta
  Geotag? _navTargetTree;

  StreamSubscription<Position>? _positionStream;

  HiveCacheStore? _hiveCacheStore;
  Future<void>? _initializationFuture;
  String? _offlineTilesPath;

  @override
  void initState() {
    super.initState();
    _initializationFuture = _initializeHiveCache();
    _initLocationService();
    _initCompassAndRotation();
    _loadPlantedTrees();
    _loadSavedKmlLayer();
  }

  Future<void> _loadPlantedTrees() async {
    try {
      final list = await DatabaseHelper().getGeotags();
      if (mounted) {
        setState(() {
          _plantedTrees = list.where((g) => g.latitude != 0.0 || g.longitude != 0.0).toList();
        });
      }
    } catch (_) {}
  }

  // 1. Inisialisasi Cache Peta & Folder Offline Tiles
  Future<void> _initializeHiveCache() async {
    try {
      final appDir = await getApplicationDocumentsDirectory();
      _hiveCacheStore = HiveCacheStore(
        appDir.path,
        hiveBoxName: 'SeedLocMapCache',
      );
      final offDir = await OfflineMapService.getOfflineTilesDir();
      if (mounted) {
        setState(() {
          _offlineTilesPath = offDir.path;
        });
      }
    } catch (e) {
      debugPrint('Error Hive Cache: $e');
    }
  }

  // 2. Inisialisasi Lokasi (Cepat & Akurat)
  void _initLocationService() async {
    final lastKnown = await LocationService.getLastKnownPosition();
    if (lastKnown != null && mounted) {
      setState(() {
        _currentLocation = LatLng(lastKnown.latitude, lastKnown.longitude);
        _currentAccuracy = lastKnown.accuracy;
        _isFirstLoad = false;
      });
      _mapController.move(_currentLocation, 14.5);
      _maybeAutoDownload20Km(lastKnown.latitude, lastKnown.longitude);
    }

    _positionStream = LocationService.getPositionStream().listen(
      (Position position) {
        if (!mounted) return;
        setState(() {
          _currentLocation = LatLng(position.latitude, position.longitude);
          _currentAccuracy = position.accuracy;

          if (_isFirstLoad) {
            _isFirstLoad = false;
            _mapController.move(_currentLocation, 14.5);
          }
        });
        _maybeAutoDownload20Km(position.latitude, position.longitude);
        _recordTrackPointIfActive(position.latitude, position.longitude);
      },
      onError: (e) {
        if (mounted) {
          setState(() {
            _errorMessage = 'Gagal mengambil lokasi GPS: $e';
            _isFirstLoad = false;
          });
        }
      },
    );

    // Auto-update posisi GPS setiap 2 detik selama user berada di halaman peta
    _gpsRefreshTimer?.cancel();
    _gpsRefreshTimer = Timer.periodic(const Duration(seconds: 2), (_) => _refreshGpsTick());
  }

  Future<void> _refreshGpsTick() async {
    if (!mounted || _isRefreshingGps) return;
    _isRefreshingGps = true;
    try {
      final pos = await Geolocator.getCurrentPosition(
        locationSettings: const LocationSettings(
          accuracy: LocationAccuracy.high,
          timeLimit: Duration(seconds: 2),
        ),
      );
      if (!mounted) return;
      setState(() {
        _currentLocation = LatLng(pos.latitude, pos.longitude);
        _currentAccuracy = pos.accuracy;
        _isFirstLoad = false;
      });
      _recordTrackPointIfActive(pos.latitude, pos.longitude);
    } catch (_) {
      // Abaikan timeout 2 detik agar tidak mengganggu UI
    } finally {
      _isRefreshingGps = false;
    }
  }

  void _initCompassAndRotation() {
    try {
      _compassSub = FlutterCompass.events?.listen((event) {
        if (!mounted || event.heading == null) return;
        setState(() => _compassHeading = event.heading);
      });
    } catch (_) {}
  }

  void _recordTrackPointIfActive(double lat, double lng) {
    if (!_isRecordingTrack) return;
    if (_trackPoints.length >= _maxTrackPoints) return;
    final pt = LatLng(lat, lng);
    if (_trackPoints.isNotEmpty) {
      final last = _trackPoints.last;
      final dist = Geolocator.distanceBetween(last.latitude, last.longitude, pt.latitude, pt.longitude);
      if (dist < 3.0) return; // Abaikan pergeseran < 3m agar tidak boros memori
    }
    if (mounted) {
      setState(() {
        _trackPoints.add(pt);
        _trackTimes.add(DateTime.now());
      });
    }
  }

  double _calculateTrackDistanceMeters() {
    if (_trackPoints.length < 2) return 0.0;
    double total = 0.0;
    for (int i = 1; i < _trackPoints.length; i++) {
      total += Geolocator.distanceBetween(
        _trackPoints[i - 1].latitude,
        _trackPoints[i - 1].longitude,
        _trackPoints[i].latitude,
        _trackPoints[i].longitude,
      );
    }
    return total;
  }

  Future<void> _exportTracklog(String format) async {
    if (_trackPoints.isEmpty) return;
    try {
      final dir = await getTemporaryDirectory();
      final ts = DateTime.now().toIso8601String().replaceAll(':', '-').split('.').first;
      final file = File('${dir.path}/SeedLoc_Track_$ts.$format');
      if (format == 'gpx') {
        final buf = StringBuffer()
          ..writeln('<?xml version="1.0" encoding="UTF-8"?>')
          ..writeln('<gpx version="1.1" creator="SeedLoc">')
          ..writeln('  <trk><name>Tracklog SeedLoc $ts</name><trkseg>');
        for (int i = 0; i < _trackPoints.length; i++) {
          final p = _trackPoints[i];
          final t = _trackTimes[i].toUtc().toIso8601String();
          buf.writeln('    <trkpt lat="${p.latitude}" lon="${p.longitude}"><time>$t</time></trkpt>');
        }
        buf.writeln('  </trkseg></trk></gpx>');
        await file.writeAsString(buf.toString());
      } else {
        final coords = _trackPoints.map((p) => '${p.longitude},${p.latitude},0').join(' ');
        final kml = '<?xml version="1.0" encoding="UTF-8"?>\n'
            '<kml xmlns="http://www.opengis.net/kml/2.2"><Document>'
            '<name>Tracklog SeedLoc $ts</name>'
            '<Placemark><name>Jalur Patroli</name><LineString><tessellate>1</tessellate><coordinates>$coords</coordinates></LineString></Placemark>'
            '</Document></kml>';
        await file.writeAsString(kml);
      }
      await Share.shareXFiles([XFile(file.path)], text: 'Tracklog Patroli SeedLoc ($format)');
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text('Gagal ekspor tracklog: $e'), backgroundColor: Colors.red),
        );
      }
    }
  }

  void _showTracklogSheet() {
    showModalBottomSheet(
      context: context,
      shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(20))),
      builder: (ctx) {
        return StatefulBuilder(
          builder: (ctx2, setSheetState) {
            final distM = _calculateTrackDistanceMeters();
            final distTxt = distM >= 1000 ? '${(distM / 1000).toStringAsFixed(2)} km' : '${distM.toStringAsFixed(0)} m';
            return SafeArea(
              child: Padding(
                padding: const EdgeInsets.fromLTRB(20, 16, 20, 24),
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Row(
                      children: [
                        Icon(Icons.route_rounded, color: _isRecordingTrack ? Colors.red : const Color(0xFF4F46E5)),
                        const SizedBox(width: 8),
                        const Text('Rekam Jalur Patroli (Tracklog)', style: TextStyle(fontSize: 16.5, fontWeight: FontWeight.bold)),
                      ],
                    ),
                    const SizedBox(height: 6),
                    Text(
                      'Default OFF agar hemat memori. Aktifkan hanya saat merekam jalur survei (maks $_maxTrackPoints titik).',
                      style: TextStyle(fontSize: 12.5, color: Colors.grey.shade700),
                    ),
                    const SizedBox(height: 12),
                    SwitchListTile(
                      contentPadding: EdgeInsets.zero,
                      title: Text(_isRecordingTrack ? 'Rekam Jalur: AKTIF (ON)' : 'Rekam Jalur: MATI (OFF)',
                          style: TextStyle(fontWeight: FontWeight.bold, color: _isRecordingTrack ? Colors.red.shade700 : Colors.grey.shade800)),
                      subtitle: Text('${_trackPoints.length} titik terekam • Jarak: $distTxt'),
                      value: _isRecordingTrack,
                      activeColor: Colors.red,
                      onChanged: (v) {
                        setState(() {
                          _isRecordingTrack = v;
                          if (v && !_isFirstLoad) {
                            _recordTrackPointIfActive(_currentLocation.latitude, _currentLocation.longitude);
                          }
                        });
                        setSheetState(() {});
                      },
                    ),
                    if (_trackPoints.isNotEmpty) ...[
                      const SizedBox(height: 8),
                      Row(
                        children: [
                          Expanded(
                            child: ElevatedButton.icon(
                              style: ElevatedButton.styleFrom(backgroundColor: const Color(0xFF4F46E5), foregroundColor: Colors.white),
                              onPressed: () {
                                Navigator.pop(ctx);
                                _exportTracklog('gpx');
                              },
                              icon: const Icon(Icons.share_rounded, size: 18),
                              label: const Text('Ekspor GPX'),
                            ),
                          ),
                          const SizedBox(width: 8),
                          Expanded(
                            child: ElevatedButton.icon(
                              style: ElevatedButton.styleFrom(backgroundColor: const Color(0xFF0284C7), foregroundColor: Colors.white),
                              onPressed: () {
                                Navigator.pop(ctx);
                                _exportTracklog('kml');
                              },
                              icon: const Icon(Icons.share_rounded, size: 18),
                              label: const Text('Ekspor KML'),
                            ),
                          ),
                        ],
                      ),
                      const SizedBox(height: 6),
                      TextButton.icon(
                        onPressed: () {
                          setState(() {
                            _isRecordingTrack = false;
                            _trackPoints.clear();
                            _trackTimes.clear();
                          });
                          Navigator.pop(ctx);
                        },
                        style: TextButton.styleFrom(foregroundColor: Colors.red),
                        icon: const Icon(Icons.delete_outline_rounded),
                        label: const Text('Hapus Jalur & Kosongkan Memori'),
                      ),
                    ],
                  ],
                ),
              ),
            );
          },
        );
      },
    );
  }

  Future<File> _getKmlIndexFile() async {
    final appDir = await getApplicationDocumentsDirectory();
    return File('${appDir.path}/kml_layers_index.json');
  }

  Future<void> _saveKmlIndex() async {
    try {
      final f = await _getKmlIndexFile();
      final payload = _kmlLayers
          .map((e) => {
                'id': e.id,
                'name': e.name,
                'filePath': e.filePath,
                'visible': e.visible,
                'colorValue': e.colorValue,
              })
          .toList();
      await f.writeAsString(jsonEncode(payload));
    } catch (_) {}
  }

  Future<void> _loadSavedKmlLayer() async {
    try {
      final appDir = await getApplicationDocumentsDirectory();
      final idxFile = await _getKmlIndexFile();
      if (await idxFile.exists()) {
        final rawIdx = jsonDecode(await idxFile.readAsString());
        if (rawIdx is List) {
          final loaded = <_KmlLayerItem>[];
          for (final item in rawIdx) {
            if (item is! Map) continue;
            final fp = (item['filePath'] ?? '').toString();
            if (fp.isEmpty || !await File(fp).exists()) continue;
            final raw = await File(fp).readAsString();
            loaded.add(_parseKmlToLayerItem(
              id: (item['id'] ?? DateTime.now().millisecondsSinceEpoch.toString()).toString(),
              name: (item['name'] ?? 'Layer KML').toString(),
              filePath: fp,
              visible: item['visible'] != false,
              colorValue: (item['colorValue'] as num?)?.toInt() ?? _kmlColorPalette[loaded.length % _kmlColorPalette.length],
              raw: raw,
            ));
          }
          if (mounted && loaded.isNotEmpty) {
            setState(() {
              _kmlLayers
                ..clear()
                ..addAll(loaded);
            });
          }
          return;
        }
      }
      // Migrasi dari format single KML lama jika ada
      final legacyFile = File('${appDir.path}/custom_overlay.kml');
      if (await legacyFile.exists()) {
        final raw = await legacyFile.readAsString();
        final item = _parseKmlToLayerItem(
          id: 'legacy_1',
          name: 'Layer KML Tersimpan',
          filePath: legacyFile.path,
          visible: true,
          colorValue: _kmlColorPalette[0],
          raw: raw,
        );
        if (mounted) {
          setState(() => _kmlLayers.add(item));
          await _saveKmlIndex();
        }
      }
    } catch (_) {}
  }

  List<LatLng> _parseKmlCoords(String coordsText) {
    final pts = <LatLng>[];
    final tokens = coordsText.trim().split(RegExp(r'\s+'));
    for (final tok in tokens) {
      if (tok.trim().isEmpty) continue;
      final parts = tok.split(',');
      if (parts.length >= 2) {
        final lon = double.tryParse(parts[0].trim());
        final lat = double.tryParse(parts[1].trim());
        if (lat != null && lon != null && lat.abs() <= 90 && lon.abs() <= 180) {
          pts.add(LatLng(lat, lon));
        }
      }
    }
    return pts;
  }

  _KmlLayerItem _parseKmlToLayerItem({
    required String id,
    required String name,
    required String filePath,
    required bool visible,
    required int colorValue,
    required String raw,
  }) {
    final polys = <List<LatLng>>[];
    final lines = <List<LatLng>>[];
    final points = <Map<String, dynamic>>[];
    final allPts = <LatLng>[];

    final placemarkRe = RegExp(r'<Placemark\b[^>]*>([\s\S]*?)</Placemark>', caseSensitive: false);
    final matches = placemarkRe.allMatches(raw).toList();
    final blocks = matches.isNotEmpty ? matches.map((m) => m.group(1) ?? '').toList() : [raw];

    for (final block in blocks) {
      final nameMatch = RegExp(r'<name>([\s\S]*?)</name>', caseSensitive: false).firstMatch(block);
      final pmName = (nameMatch?.group(1) ?? '').replaceAll(RegExp(r'<!\[CDATA\[|\]\]>'), '').trim();

      final polyMatches = RegExp(r'<Polygon\b[^>]*>[\s\S]*?<coordinates>([\s\S]*?)</coordinates>[\s\S]*?</Polygon>', caseSensitive: false).allMatches(block);
      for (final pm in polyMatches) {
        final pts = _parseKmlCoords(pm.group(1) ?? '');
        if (pts.length >= 3) {
          polys.add(pts);
          allPts.addAll(pts);
        }
      }

      final lineMatches = RegExp(r'<LineString\b[^>]*>[\s\S]*?<coordinates>([\s\S]*?)</coordinates>[\s\S]*?</LineString>', caseSensitive: false).allMatches(block);
      for (final lm in lineMatches) {
        final pts = _parseKmlCoords(lm.group(1) ?? '');
        if (pts.length >= 2) {
          lines.add(pts);
          allPts.addAll(pts);
        }
      }

      final ptMatches = RegExp(r'<Point\b[^>]*>[\s\S]*?<coordinates>([\s\S]*?)</coordinates>[\s\S]*?</Point>', caseSensitive: false).allMatches(block);
      for (final ptm in ptMatches) {
        final pts = _parseKmlCoords(ptm.group(1) ?? '');
        if (pts.isNotEmpty) {
          points.add({'point': pts.first, 'name': pmName.isNotEmpty ? pmName : 'Titik KML'});
          allPts.add(pts.first);
        }
      }
    }

    LatLngBounds? bounds;
    if (allPts.isNotEmpty) {
      bounds = LatLngBounds.fromPoints(allPts);
    }

    return _KmlLayerItem(
      id: id,
      name: name,
      filePath: filePath,
      visible: visible,
      colorValue: colorValue,
      polygons: polys,
      polylines: lines,
      points: points,
      bounds: bounds,
    );
  }

  void _zoomToKmlLayer(_KmlLayerItem layer) {
    final b = layer.bounds;
    if (b == null) return;
    if ((b.north - b.south).abs() < 0.0001 && (b.east - b.west).abs() < 0.0001) {
      _mapController.move(b.center, 16.0);
    } else {
      _mapController.fitCamera(
        CameraFit.bounds(bounds: b, padding: const EdgeInsets.all(42)),
      );
    }
  }

  Future<void> _pickAndImportKml() async {
    try {
      final res = await FilePicker.platform.pickFiles(type: FileType.any);
      if (res == null || res.files.isEmpty) return;
      final picked = res.files.first;
      if (picked.path == null) return;
      if (!picked.name.toLowerCase().endsWith('.kml')) {
        if (mounted) {
          ScaffoldMessenger.of(context).showSnackBar(
            const SnackBar(content: Text('Pilih file dengan format .kml'), backgroundColor: Colors.red),
          );
        }
        return;
      }
      final raw = await File(picked.path!).readAsString();
      final appDir = await getApplicationDocumentsDirectory();
      final kmlDir = Directory('${appDir.path}/kml_layers');
      if (!await kmlDir.exists()) await kmlDir.create(recursive: true);

      final layerId = DateTime.now().millisecondsSinceEpoch.toString();
      final savedFile = File('${kmlDir.path}/$layerId.kml');
      await savedFile.writeAsString(raw);

      final colorVal = _kmlColorPalette[_kmlLayers.length % _kmlColorPalette.length];
      final newLayer = _parseKmlToLayerItem(
        id: layerId,
        name: picked.name,
        filePath: savedFile.path,
        visible: true,
        colorValue: colorVal,
        raw: raw,
      );

      if (mounted) {
        setState(() => _kmlLayers.add(newLayer));
        await _saveKmlIndex();
        _zoomToKmlLayer(newLayer);
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              '✓ KML "${picked.name}" ditambahkan (${newLayer.polygons.length} poligon, ${newLayer.polylines.length} garis, ${newLayer.points.length} titik)',
            ),
            backgroundColor: Colors.green,
          ),
        );
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text('Gagal membaca file KML: $e'), backgroundColor: Colors.red),
        );
      }
    }
  }

  Future<void> _removeKmlLayer(_KmlLayerItem layer) async {
    try {
      final f = File(layer.filePath);
      if (await f.exists()) await f.delete();
    } catch (_) {}
    if (mounted) {
      setState(() => _kmlLayers.removeWhere((e) => e.id == layer.id));
      await _saveKmlIndex();
    }
  }

  void _showKmlLayerSheet() {
    showModalBottomSheet(
      context: context,
      isScrollControlled: true,
      shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(20))),
      builder: (ctx) {
        return StatefulBuilder(
          builder: (ctx2, setSheetState) {
            return SafeArea(
              child: Padding(
                padding: const EdgeInsets.fromLTRB(20, 16, 20, 20),
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Row(
                      mainAxisAlignment: MainAxisAlignment.spaceBetween,
                      children: [
                        Text('Layer Peta KML (${_kmlLayers.length})',
                            style: const TextStyle(fontSize: 17, fontWeight: FontWeight.bold)),
                        ElevatedButton.icon(
                          style: ElevatedButton.styleFrom(
                            backgroundColor: const Color(0xFF2E7D32),
                            foregroundColor: Colors.white,
                            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
                          ),
                          onPressed: () async {
                            Navigator.pop(ctx);
                            await _pickAndImportKml();
                          },
                          icon: const Icon(Icons.add_rounded, size: 18),
                          label: const Text('Tambah .kml'),
                        ),
                      ],
                    ),
                    const SizedBox(height: 8),
                    if (_kmlLayers.isEmpty)
                      Padding(
                        padding: const EdgeInsets.symmetric(vertical: 20),
                        child: Text(
                          'Belum ada layer KML. Tekan "+ Tambah .kml" untuk mengimpor satu atau lebih file KML sebagai batas blok / jalur.',
                          textAlign: TextAlign.center,
                          style: TextStyle(fontSize: 13, color: Colors.grey.shade600),
                        ),
                      )
                    else
                      ConstrainedBox(
                        constraints: BoxConstraints(maxHeight: MediaQuery.of(ctx).size.height * 0.5),
                        child: ListView.separated(
                          shrinkWrap: true,
                          itemCount: _kmlLayers.length,
                          separatorBuilder: (_, __) => const SizedBox(height: 8),
                          itemBuilder: (_, idx) {
                            final layer = _kmlLayers[idx];
                            return Container(
                              padding: const EdgeInsets.all(10),
                              decoration: BoxDecoration(
                                color: const Color(0xFFF8FAFC),
                                borderRadius: BorderRadius.circular(12),
                                border: Border.all(
                                  color: layer.visible ? layer.color.withValues(alpha: 0.6) : const Color(0xFFE2E8F0),
                                ),
                              ),
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  Row(
                                    children: [
                                      Container(
                                        width: 12,
                                        height: 12,
                                        decoration: BoxDecoration(color: layer.color, shape: BoxShape.circle),
                                      ),
                                      const SizedBox(width: 8),
                                      Expanded(
                                        child: Column(
                                          crossAxisAlignment: CrossAxisAlignment.start,
                                          children: [
                                            Text(layer.name,
                                                style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 13.5),
                                                overflow: TextOverflow.ellipsis),
                                            Text(
                                              '${layer.polygons.length} poligon • ${layer.polylines.length} garis • ${layer.points.length} titik',
                                              style: TextStyle(fontSize: 11, color: Colors.grey.shade600),
                                            ),
                                          ],
                                        ),
                                      ),
                                      IconButton(
                                        icon: const Icon(Icons.center_focus_strong_rounded, size: 20, color: Color(0xFF0284C7)),
                                        tooltip: 'Zoom to Layer',
                                        onPressed: () {
                                          Navigator.pop(ctx);
                                          _zoomToKmlLayer(layer);
                                        },
                                      ),
                                      Switch(
                                        value: layer.visible,
                                        activeThumbColor: layer.color,
                                        onChanged: (v) {
                                          setState(() => layer.visible = v);
                                          setSheetState(() {});
                                          _saveKmlIndex();
                                        },
                                      ),
                                      IconButton(
                                        icon: const Icon(Icons.delete_outline_rounded, size: 20, color: Colors.red),
                                        tooltip: 'Hapus Layer',
                                        onPressed: () async {
                                          await _removeKmlLayer(layer);
                                          setSheetState(() {});
                                        },
                                      ),
                                    ],
                                  ),
                                  const SizedBox(height: 6),
                                  Row(
                                    children: [
                                      Text('Warna:', style: TextStyle(fontSize: 11.5, color: Colors.grey.shade700)),
                                      const SizedBox(width: 8),
                                      ..._kmlColorPalette.map((cv) {
                                        final selected = layer.colorValue == cv;
                                        return GestureDetector(
                                          onTap: () {
                                            setState(() => layer.colorValue = cv);
                                            setSheetState(() {});
                                            _saveKmlIndex();
                                          },
                                          child: Container(
                                            margin: const EdgeInsets.only(right: 8),
                                            width: 22,
                                            height: 22,
                                            decoration: BoxDecoration(
                                              color: Color(cv),
                                              shape: BoxShape.circle,
                                              border: Border.all(
                                                color: selected ? Colors.black : Colors.white,
                                                width: selected ? 2.5 : 1.5,
                                              ),
                                            ),
                                          ),
                                        );
                                      }),
                                    ],
                                  ),
                                ],
                              ),
                            );
                          },
                        ),
                      ),
                  ],
                ),
              ),
            );
          },
        );
      },
    );
  }

  void _schedulePanAutoDownload(LatLng center) {
    _panDownloadDebounce?.cancel();
    _panDownloadDebounce = Timer(const Duration(milliseconds: 1200), () {
      _onMapPanSettled(center);
    });
  }

  Future<void> _onMapPanSettled(LatLng center) async {
    if (!mounted || _isAutoDownloading20Km) return;
    if (_lastPanDownloadCenter != null) {
      final d = Geolocator.distanceBetween(
        _lastPanDownloadCenter!.latitude,
        _lastPanDownloadCenter!.longitude,
        center.latitude,
        center.longitude,
      );
      if (d < 4000) return; // Abaikan geser kecil < 4 km
    }
    _lastPanDownloadCenter = center;
    try {
      if (mounted) {
        setState(() {
          _isAutoDownloading20Km = true;
          _autoDownloadProgress = 0.0;
        });
      }
      await OfflineMapService.downloadOfflineMap(
        centerLat: center.latitude,
        centerLng: center.longitude,
        radiusKm: 10.0,
        onProgress: (done, total, _) {
          if (!mounted) return;
          setState(() => _autoDownloadProgress = total > 0 ? done / total : 0.0);
        },
      );
      final updatedDir = await OfflineMapService.getOfflineTilesDir();
      if (mounted) {
        setState(() {
          _offlineTilesPath = updatedDir.path;
          _isAutoDownloading20Km = false;
        });
      }
    } catch (_) {
      if (mounted) setState(() => _isAutoDownloading20Km = false);
    }
  }

  @override
  void dispose() {
    _panDownloadDebounce?.cancel();
    _gpsRefreshTimer?.cancel();
    _compassSub?.cancel();
    _positionStream?.cancel();
    _mapController.dispose();
    super.dispose();
  }

  void _centerOnCurrentLocation() {
    _mapController.move(_currentLocation, 15.0);
  }

  Future<void> _maybeAutoDownload20Km(double lat, double lng) async {
    if (_autoDownloadTriggered || _isAutoDownloading20Km) return;
    _autoDownloadTriggered = true;
    try {
      final info = await OfflineMapService.getStorageInfo();
      final int tileCount = (info['tileCount'] as int?) ?? 0;
      final double savedRadius = (info['radiusKm'] as double?) ?? 0.0;
      final double? lastLat = info['lastLat'] as double?;
      final double? lastLng = info['lastLng'] as double?;

      bool needDownload = tileCount == 0 || savedRadius < 20.0 || lastLat == null || lastLng == null;
      if (!needDownload) {
        final distMeters = Geolocator.distanceBetween(lastLat, lastLng, lat, lng);
        if (distMeters > 10000) needDownload = true;
      }
      if (!needDownload) return;

      if (mounted) {
        setState(() {
          _isAutoDownloading20Km = true;
          _autoDownloadProgress = 0.0;
        });
      }

      await OfflineMapService.downloadOfflineMap(
        centerLat: lat,
        centerLng: lng,
        radiusKm: 20.0,
        onProgress: (done, total, _) {
          if (!mounted) return;
          setState(() {
            _autoDownloadProgress = total > 0 ? done / total : 0.0;
          });
        },
      );

      final updatedDir = await OfflineMapService.getOfflineTilesDir();
      if (mounted) {
        setState(() {
          _offlineTilesPath = updatedDir.path;
          _isAutoDownloading20Km = false;
        });
      }
    } catch (_) {
      if (mounted) {
        setState(() => _isAutoDownloading20Km = false);
      }
    }
  }

  void _showTreeDetailSheet(Geotag tree) {
    final Color condColor = tree.condition == 'Hidup'
        ? const Color(0xFF16A34A)
        : (tree.condition == 'Merana' ? const Color(0xFFD97706) : const Color(0xFFDC2626));

    showModalBottomSheet(
      context: context,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(top: Radius.circular(20)),
      ),
      builder: (ctx) {
        return Padding(
          padding: const EdgeInsets.fromLTRB(20, 16, 20, 24),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Container(
                    padding: const EdgeInsets.all(10),
                    decoration: BoxDecoration(
                      color: condColor.withValues(alpha: 0.12),
                      borderRadius: BorderRadius.circular(12),
                    ),
                    child: Icon(Icons.park_rounded, color: condColor, size: 26),
                  ),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          tree.itemType.isNotEmpty ? tree.itemType : 'Pohon Terdata',
                          style: const TextStyle(fontSize: 16, fontWeight: FontWeight.bold),
                        ),
                        Text(
                          'Lokasi: ${tree.locationName.isNotEmpty ? tree.locationName : "-"}',
                          style: const TextStyle(fontSize: 12.5, color: Color(0xFF64748B)),
                        ),
                      ],
                    ),
                  ),
                  Container(
                    padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                    decoration: BoxDecoration(
                      color: condColor.withValues(alpha: 0.14),
                      borderRadius: BorderRadius.circular(999),
                    ),
                    child: Text(
                      tree.condition,
                      style: TextStyle(fontSize: 12, fontWeight: FontWeight.bold, color: condColor),
                    ),
                  ),
                ],
              ),
              const Divider(height: 22),
              Text(
                'Koordinat: ${tree.latitude.toStringAsFixed(6)}, ${tree.longitude.toStringAsFixed(6)}',
                style: const TextStyle(fontSize: 12.5, fontWeight: FontWeight.w600),
              ),
              if (tree.heightCm != null || tree.diameterCm != null) ...[
                const SizedBox(height: 4),
                Text(
                  'Tinggi: ${tree.heightCm?.toStringAsFixed(1) ?? "-"} cm  •  Diameter: ${tree.diameterCm?.toStringAsFixed(1) ?? "-"} mm',
                  style: const TextStyle(fontSize: 12.5, color: Color(0xFF334155)),
                ),
              ],
              if (tree.serverId != null) ...[
                const SizedBox(height: 4),
                Text(
                  'ID QR Pohon: #${tree.serverId}',
                  style: const TextStyle(fontSize: 12, color: Color(0xFF0F766E), fontWeight: FontWeight.w600),
                ),
              ],
              const SizedBox(height: 14),
              SizedBox(
                width: double.infinity,
                child: ElevatedButton.icon(
                  style: ElevatedButton.styleFrom(
                    backgroundColor: const Color(0xFF1A73E8),
                    foregroundColor: Colors.white,
                    padding: const EdgeInsets.symmetric(vertical: 12),
                  ),
                  onPressed: () {
                    Navigator.pop(ctx);
                    setState(() => _navTargetTree = tree);
                  },
                  icon: const Icon(Icons.navigation_rounded),
                  label: const Text('Arahkan ke Titik Ini'),
                ),
              ),
            ],
          ),
        );
      },
    );
  }

  // Dialog Interaktif Unduh Peta Offline Otomatis (Radius 15 km)
  void _showDownloadOfflineMapDialog() async {
    final info = await OfflineMapService.getStorageInfo();
    if (!mounted) return;

    bool isDownloading = false;
    double progress = 0.0;
    String statusText = 'Siap mengunduh';
    bool cancelRequested = false;
    String? resultMessage;
    bool? isSuccess;

    showDialog(
      context: context,
      barrierDismissible: false,
      builder: (BuildContext dialogContext) {
        return StatefulBuilder(
          builder: (context, setDialogState) {
            return AlertDialog(
              shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
              title: Row(
                children: [
                  Container(
                    padding: const EdgeInsets.all(8),
                    decoration: BoxDecoration(
                      color: Colors.teal.shade50,
                      borderRadius: BorderRadius.circular(8),
                    ),
                    child: Icon(Icons.cloud_download, color: Colors.teal.shade700),
                  ),
                  const SizedBox(width: 12),
                  const Expanded(
                    child: Text(
                      'Unduh Google Terrain Offline (20 km)',
                      style: TextStyle(fontSize: 16, fontWeight: FontWeight.bold),
                    ),
                  ),
                ],
              ),
              content: SingleChildScrollView(
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Text(
                      'Unduh tile Google Terrain seluas radius 20 km di sekitar posisi Anda agar peta tetap tampil penuh di hutan tanpa sinyal dan tidak blank saat zoom.',
                      style: TextStyle(fontSize: 13, color: Colors.black87),
                    ),
                    const SizedBox(height: 14),
                    Container(
                      padding: const EdgeInsets.all(12),
                      decoration: BoxDecoration(
                        color: Colors.grey.shade100,
                        borderRadius: BorderRadius.circular(8),
                        border: Border.all(color: Colors.grey.shade300),
                      ),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Row(
                            children: [
                              const Icon(Icons.my_location, size: 16, color: Colors.blue),
                              const SizedBox(width: 6),
                              Expanded(
                                child: Text(
                                  'Pusat: ${_currentLocation.latitude.toStringAsFixed(4)}, ${_currentLocation.longitude.toStringAsFixed(4)}',
                                  style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600),
                                ),
                              ),
                            ],
                          ),
                          const SizedBox(height: 6),
                          const Row(
                            children: [
                              Icon(Icons.radar, size: 16, color: Colors.teal),
                              SizedBox(width: 6),
                              Text('Radius Cakupan: ', style: TextStyle(fontSize: 12, color: Colors.grey)),
                              Text('20 km (Zoom 9–15, upscale s/d 20)', style: TextStyle(fontSize: 12, fontWeight: FontWeight.bold)),
                            ],
                          ),
                          const SizedBox(height: 6),
                          Row(
                            children: [
                              const Icon(Icons.storage, size: 16, color: Colors.orange),
                              const SizedBox(width: 6),
                              Text(
                                'Tersimpan di HP: ${info['tileCount']} tile (${(info['sizeMB'] as double).toStringAsFixed(1)} MB)',
                                style: const TextStyle(fontSize: 12),
                              ),
                            ],
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(height: 16),
                    if (isDownloading) ...[
                      ClipRRect(
                        borderRadius: BorderRadius.circular(6),
                        child: LinearProgressIndicator(value: progress > 0 ? progress : null, minHeight: 8),
                      ),
                      const SizedBox(height: 8),
                      Text(
                        statusText,
                        style: const TextStyle(fontSize: 12, color: Colors.blueGrey, fontWeight: FontWeight.w500),
                      ),
                    ],
                    if (resultMessage != null) ...[
                      const SizedBox(height: 10),
                      Container(
                        padding: const EdgeInsets.all(10),
                        decoration: BoxDecoration(
                          color: isSuccess == true ? Colors.green.shade50 : Colors.red.shade50,
                          borderRadius: BorderRadius.circular(8),
                          border: Border.all(color: isSuccess == true ? Colors.green.shade300 : Colors.red.shade300),
                        ),
                        child: Row(
                          children: [
                            Icon(
                              isSuccess == true ? Icons.check_circle : Icons.error,
                              color: isSuccess == true ? Colors.green.shade700 : Colors.red.shade700,
                              size: 18,
                            ),
                            const SizedBox(width: 8),
                            Expanded(
                              child: Text(
                                resultMessage!,
                                style: TextStyle(
                                  fontSize: 12,
                                  fontWeight: FontWeight.w600,
                                  color: isSuccess == true ? Colors.green.shade800 : Colors.red.shade800,
                                ),
                              ),
                            ),
                          ],
                        ),
                      ),
                    ],
                  ],
                ),
              ),
              actions: [
                if (!isDownloading) ...[
                  if ((info['tileCount'] as int? ?? 0) > 0)
                    TextButton(
                      onPressed: () async {
                        await OfflineMapService.clearOfflineTiles();
                        if (!dialogContext.mounted) return;
                        Navigator.of(dialogContext).pop();
                        if (mounted) {
                          ScaffoldMessenger.of(context).showSnackBar(
                            const SnackBar(content: Text('Cache peta offline berhasil dibersihkan')),
                          );
                        }
                      },
                      style: TextButton.styleFrom(foregroundColor: Colors.red),
                      child: const Text('Hapus Cache'),
                    ),
                  TextButton(
                    onPressed: () => Navigator.of(dialogContext).pop(),
                    child: const Text('Tutup'),
                  ),
                  ElevatedButton.icon(
                    style: ElevatedButton.styleFrom(
                      backgroundColor: Colors.teal.shade700,
                      foregroundColor: Colors.white,
                    ),
                    onPressed: () async {
                      setDialogState(() {
                        isDownloading = true;
                        cancelRequested = false;
                        progress = 0.0;
                        statusText = 'Menyiapkan unduhan Google Terrain 20 km...';
                        resultMessage = null;
                      });

                      final res = await OfflineMapService.downloadOfflineMap(
                        centerLat: _currentLocation.latitude,
                        centerLng: _currentLocation.longitude,
                        radiusKm: 20.0,
                        onProgress: (done, total, status) {
                          if (!dialogContext.mounted) return;
                          setDialogState(() {
                            progress = total > 0 ? done / total : 0;
                            statusText = '$status (${(progress * 100).round()}%)';
                          });
                        },
                        isCancelled: () => cancelRequested,
                      );

                      if (!dialogContext.mounted) return;
                      setDialogState(() {
                        isDownloading = false;
                        isSuccess = res['success'];
                        resultMessage = res['message'];
                      });

                      final updatedDir = await OfflineMapService.getOfflineTilesDir();
                      if (mounted) {
                        setState(() {
                          _offlineTilesPath = updatedDir.path;
                        });
                      }
                    },
                    icon: const Icon(Icons.download),
                    label: const Text('Mulai Unduh 20 km'),
                  ),
                ] else ...[
                  TextButton(
                    onPressed: () {
                      setDialogState(() {
                        cancelRequested = true;
                        statusText = 'Membatalkan unduhan...';
                      });
                    },
                    style: TextButton.styleFrom(foregroundColor: Colors.red),
                    child: const Text('Batal'),
                  ),
                ],
              ],
            );
          },
        );
      },
    );
  }

  @override
  Widget build(BuildContext context) {
    Color accColor = _currentAccuracy <= 5.0
        ? const Color(0xFF16A34A)
        : (_currentAccuracy <= 15.0 ? const Color(0xFFD97706) : const Color(0xFFDC2626));
    String accLabel = _currentAccuracy <= 5.0
        ? 'Presisi'
        : (_currentAccuracy <= 15.0 ? 'Cukup' : 'Lemah');

    // Selalu utamakan OfflineHybridTileProvider untuk Google Terrain (radius 20 km)
    final TileProvider activeTileProvider = _offlineTilesPath != null
        ? OfflineHybridTileProvider(
            offlineDir: _offlineTilesPath!,
            fallbackProvider: _hiveCacheStore != null
                ? CachedTileProvider(
                    store: _hiveCacheStore!,
                    maxStale: const Duration(days: 365),
                  )
                : NetworkTileProvider(),
          )
        : (_hiveCacheStore != null
            ? CachedTileProvider(
                store: _hiveCacheStore!,
                maxStale: const Duration(days: 365),
              )
            : NetworkTileProvider());

    return Scaffold(
      appBar: AppBar(
        title: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Text('Peta Survei Lapangan', style: TextStyle(fontSize: 16, fontWeight: FontWeight.bold)),
            Text(
              'Google Terrain (20 km) • ${_plantedTrees.length} Pohon',
              style: const TextStyle(fontSize: 11, fontWeight: FontWeight.normal),
            ),
          ],
        ),
        actions: [
          IconButton(
            icon: Icon(
              Icons.route_rounded,
              color: _isRecordingTrack ? Colors.redAccent : null,
            ),
            onPressed: _showTracklogSheet,
            tooltip: 'Rekam Jalur (ON/OFF)',
          ),
          IconButton(
            icon: const Icon(Icons.layers_rounded),
            onPressed: _showKmlLayerSheet,
            tooltip: 'Input / Kelola Layer KML',
          ),
          IconButton(
            icon: Icon(_showPlantedTrees ? Icons.forest_rounded : Icons.forest_outlined),
            onPressed: () {
              setState(() => _showPlantedTrees = !_showPlantedTrees);
            },
            tooltip: _showPlantedTrees ? 'Sembunyikan Pin Pohon' : 'Tampilkan Pin Pohon',
          ),
          IconButton(
            icon: const Icon(Icons.download_for_offline_rounded),
            onPressed: _showDownloadOfflineMapDialog,
            tooltip: 'Unduh Peta Offline (20 km)',
          ),
          IconButton(
            icon: const Icon(Icons.my_location_rounded),
            onPressed: _centerOnCurrentLocation,
            tooltip: 'Pusatkan Lokasi',
          ),
        ],
      ),
      body: FutureBuilder(
        future: _initializationFuture,
        builder: (context, snapshot) {
          if (snapshot.connectionState == ConnectionState.waiting && _hiveCacheStore == null) {
            return const Center(child: CircularProgressIndicator(color: Color(0xFF2E7D32)));
          }

          return Stack(
            children: [
              // 1. PETA UTAMA (Google Terrain + Offline Hybrid 20km, smooth upscale zoom 9..20)
              FlutterMap(
                mapController: _mapController,
                options: MapOptions(
                  initialCenter: _currentLocation,
                  initialZoom: 14.5,
                  maxZoom: 20.0,
                  minZoom: 9.0,
                  onPositionChanged: (pos, hasGesture) {
                    if (mounted && (_mapRotation - _mapController.camera.rotation).abs() > 0.5) {
                      setState(() => _mapRotation = _mapController.camera.rotation);
                    }
                    if (hasGesture) {
                      _schedulePanAutoDownload(pos.center);
                    }
                  },
                  interactionOptions: const InteractionOptions(
                    flags: InteractiveFlag.all,
                  ),
                ),
                children: [
                  TileLayer(
                    key: const ValueKey('googleTerrainLocked'),
                    urlTemplate: 'https://mt1.google.com/vt/lyrs=p&hl=id&x={x}&y={y}&z={z}',
                    userAgentPackageName: 'com.tngc.seedloc',
                    minNativeZoom: 9,
                    maxNativeZoom: 15,
                    maxZoom: 20,
                    tileProvider: activeTileProvider,
                  ),

                  // Lingkaran Akurasi GPS Petugas
                  if (!_isFirstLoad)
                    CircleLayer(
                      circles: [
                        CircleMarker(
                          point: _currentLocation,
                          radius: _currentAccuracy,
                          useRadiusInMeter: true,
                          color: const Color(0xFF1D4ED8).withValues(alpha: 0.14),
                          borderColor: const Color(0xFF1D4ED8).withValues(alpha: 0.5),
                          borderStrokeWidth: 1.5,
                        ),
                      ],
                    ),

                  // Layer Titik Pohon yang Sudah Ditanam di Database Lokal
                  if (_showPlantedTrees && _plantedTrees.isNotEmpty)
                    MarkerLayer(
                      markers: _plantedTrees.map((tree) {
                        final Color treeColor = tree.condition == 'Hidup'
                            ? const Color(0xFF16A34A)
                            : (tree.condition == 'Merana' ? const Color(0xFFD97706) : const Color(0xFFDC2626));
                        return Marker(
                          point: LatLng(tree.latitude, tree.longitude),
                          width: 34,
                          height: 34,
                          child: GestureDetector(
                            onTap: () => _showTreeDetailSheet(tree),
                            child: Container(
                              decoration: BoxDecoration(
                                color: treeColor,
                                shape: BoxShape.circle,
                                border: Border.all(color: Colors.white, width: 2),
                                boxShadow: const [
                                  BoxShadow(color: Colors.black26, blurRadius: 4, offset: Offset(0, 2)),
                                ],
                              ),
                              child: const Icon(Icons.park_rounded, color: Colors.white, size: 18),
                            ),
                          ),
                        );
                      }).toList(),
                    ),

                  // Multi-Layer KML Kustom (Poligon, Garis, Titik dengan warna & visibilitas masing-masing)
                  for (final layer in _kmlLayers)
                    if (layer.visible) ...[
                      if (layer.polygons.isNotEmpty)
                        PolygonLayer(
                          polygons: layer.polygons
                              .map(
                                (pts) => Polygon(
                                  points: pts,
                                  color: layer.color.withValues(alpha: 0.16),
                                  borderColor: layer.color,
                                  borderStrokeWidth: 2.5,
                                ),
                              )
                              .toList(),
                        ),
                      if (layer.polylines.isNotEmpty)
                        PolylineLayer(
                          polylines: layer.polylines
                              .map(
                                (pts) => Polyline(
                                  points: pts,
                                  color: layer.color,
                                  strokeWidth: 3.0,
                                ),
                              )
                              .toList(),
                        ),
                      if (layer.points.isNotEmpty)
                        MarkerLayer(
                          markers: layer.points.map((pt) {
                            final latLng = pt['point'] as LatLng;
                            final label = pt['name'] as String;
                            return Marker(
                              point: latLng,
                              width: 28,
                              height: 28,
                              child: Tooltip(
                                message: label,
                                child: Container(
                                  decoration: BoxDecoration(
                                    color: layer.color,
                                    shape: BoxShape.circle,
                                    border: Border.all(color: Colors.white, width: 2),
                                  ),
                                  child: const Icon(Icons.flag_rounded, color: Colors.white, size: 14),
                                ),
                              ),
                            );
                          }).toList(),
                        ),
                    ],

                  // Layer Tracklog Patroli (Jika ada titik terekam)
                  if (_trackPoints.length >= 2)
                    PolylineLayer(
                      polylines: [
                        Polyline(
                          points: _trackPoints,
                          color: const Color(0xFF4F46E5),
                          strokeWidth: 4.0,
                        ),
                      ],
                    ),

                  // Garis Pandu Navigasi ke Target Pohon / Plot
                  if (_navTargetTree != null && !_isFirstLoad)
                    PolylineLayer(
                      polylines: [
                        Polyline(
                          points: [_currentLocation, LatLng(_navTargetTree!.latitude, _navTargetTree!.longitude)],
                          color: const Color(0xFF1A73E8),
                          strokeWidth: 3.0,
                        ),
                      ],
                    ),

                  // Layer Marker Posisi Petugas Saat Ini (Google Maps Blue Dot + Arah Kompas)
                  if (!_isFirstLoad)
                    MarkerLayer(
                      markers: [
                        Marker(
                          point: _currentLocation,
                          width: 56,
                          height: 56,
                          child: Stack(
                            alignment: Alignment.center,
                            children: [
                              if (_compassHeading != null)
                                Transform.rotate(
                                  angle: (_compassHeading! * math.pi) / 180.0,
                                  child: Align(
                                    alignment: Alignment.topCenter,
                                    child: Container(
                                      width: 14,
                                      height: 14,
                                      decoration: BoxDecoration(
                                        color: const Color(0xFF1A73E8).withValues(alpha: 0.75),
                                        shape: BoxShape.circle,
                                      ),
                                      child: const Icon(Icons.navigation_rounded, size: 11, color: Colors.white),
                                    ),
                                  ),
                                ),
                              Container(
                                width: 34,
                                height: 34,
                                decoration: BoxDecoration(
                                  color: const Color(0xFF1A73E8).withValues(alpha: 0.18),
                                  shape: BoxShape.circle,
                                ),
                              ),
                              Container(
                                width: 18,
                                height: 18,
                                decoration: BoxDecoration(
                                  color: const Color(0xFF1A73E8),
                                  shape: BoxShape.circle,
                                  border: Border.all(color: Colors.white, width: 3),
                                  boxShadow: const [
                                    BoxShadow(color: Colors.black26, blurRadius: 4, offset: Offset(0, 1)),
                                  ],
                                ),
                              ),
                            ],
                          ),
                        ),
                      ],
                    ),
                ],
              ),

              // 2. BADGE PETA TERKUNCI GOOGLE TERRAIN + PROGRESS AUTO-DOWNLOAD 20 KM
              Positioned(
                top: 12,
                left: 12,
                right: 12,
                child: Row(
                  children: [
                    Container(
                      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 7),
                      decoration: BoxDecoration(
                        color: const Color(0xFF1B5E20).withValues(alpha: 0.92),
                        borderRadius: BorderRadius.circular(20),
                        boxShadow: const [BoxShadow(color: Colors.black12, blurRadius: 6)],
                      ),
                      child: const Row(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Icon(Icons.terrain_rounded, size: 16, color: Colors.white),
                          SizedBox(width: 6),
                          Text(
                            'Google Terrain (20 km)',
                            style: TextStyle(fontSize: 12, fontWeight: FontWeight.w700, color: Colors.white),
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(width: 8),
                    GestureDetector(
                      onTap: _showTracklogSheet,
                      child: Container(
                        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 7),
                        decoration: BoxDecoration(
                          color: _isRecordingTrack
                              ? const Color(0xFFDC2626).withValues(alpha: 0.94)
                              : Colors.white.withValues(alpha: 0.94),
                          borderRadius: BorderRadius.circular(20),
                          boxShadow: const [BoxShadow(color: Colors.black12, blurRadius: 6)],
                        ),
                        child: Row(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            Icon(
                              Icons.fiber_manual_record_rounded,
                              size: 12,
                              color: _isRecordingTrack ? Colors.white : Colors.grey.shade500,
                            ),
                            const SizedBox(width: 5),
                            Text(
                              _isRecordingTrack ? 'REC (${_trackPoints.length})' : 'Track OFF',
                              style: TextStyle(
                                fontSize: 11.5,
                                fontWeight: FontWeight.w700,
                                color: _isRecordingTrack ? Colors.white : const Color(0xFF334155),
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                    if (_isAutoDownloading20Km) ...[
                      const SizedBox(width: 8),
                      Expanded(
                        child: Container(
                          padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
                          decoration: BoxDecoration(
                            color: Colors.white.withValues(alpha: 0.95),
                            borderRadius: BorderRadius.circular(20),
                            boxShadow: const [BoxShadow(color: Colors.black12, blurRadius: 6)],
                          ),
                          child: Row(
                            children: [
                              const SizedBox(
                                width: 14,
                                height: 14,
                                child: CircularProgressIndicator(strokeWidth: 2, color: Color(0xFF00695C)),
                              ),
                              const SizedBox(width: 8),
                              Expanded(
                                child: Text(
                                  'Unduh offline 20km: ${(_autoDownloadProgress * 100).round()}%',
                                  style: const TextStyle(fontSize: 11.5, fontWeight: FontWeight.w600, color: Color(0xFF00695C)),
                                  overflow: TextOverflow.ellipsis,
                                ),
                              ),
                            ],
                          ),
                        ),
                      ),
                    ],
                  ],
                ),
              ),

              // BANNER NAVIGASI TARGET POHON / PLOT (Jika aktif)
              if (_navTargetTree != null && !_isFirstLoad)
                Positioned(
                  top: 56,
                  left: 12,
                  right: 12,
                  child: Builder(
                    builder: (_) {
                      final dist = Geolocator.distanceBetween(
                        _currentLocation.latitude,
                        _currentLocation.longitude,
                        _navTargetTree!.latitude,
                        _navTargetTree!.longitude,
                      );
                      final rawBrg = Geolocator.bearingBetween(
                        _currentLocation.latitude,
                        _currentLocation.longitude,
                        _navTargetTree!.latitude,
                        _navTargetTree!.longitude,
                      );
                      final brg = (rawBrg + 360.0) % 360.0;
                      final rel = _compassHeading != null ? (brg - _compassHeading!) : brg;
                      final distTxt = dist >= 1000 ? '${(dist / 1000).toStringAsFixed(2)} km' : '${dist.toStringAsFixed(1)} m';
                      return Card(
                        margin: EdgeInsets.zero,
                        color: const Color(0xFF1E3A8A),
                        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                        child: Padding(
                          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
                          child: Row(
                            children: [
                              Transform.rotate(
                                angle: (rel * math.pi) / 180.0,
                                child: const Icon(Icons.navigation_rounded, color: Colors.white, size: 26),
                              ),
                              const SizedBox(width: 10),
                              Expanded(
                                child: Column(
                                  crossAxisAlignment: CrossAxisAlignment.start,
                                  children: [
                                    Text(
                                      'Menuju: ${_navTargetTree!.itemType.isNotEmpty ? _navTargetTree!.itemType : "Titik Target"}',
                                      style: const TextStyle(color: Colors.white, fontWeight: FontWeight.bold, fontSize: 13),
                                      overflow: TextOverflow.ellipsis,
                                    ),
                                    Text(
                                      'Jarak: $distTxt • Arah: ${brg.toStringAsFixed(0)}°',
                                      style: const TextStyle(color: Colors.white70, fontSize: 12),
                                    ),
                                  ],
                                ),
                              ),
                              IconButton(
                                icon: const Icon(Icons.close_rounded, color: Colors.white),
                                onPressed: () => setState(() => _navTargetTree = null),
                                padding: EdgeInsets.zero,
                                constraints: const BoxConstraints(),
                              ),
                            ],
                          ),
                        ),
                      );
                    },
                  ),
                ),

              // 3. LOADING INDICATOR
              if (_isFirstLoad)
                Container(
                  color: Colors.white.withValues(alpha: 0.85),
                  child: Center(
                    child: Container(
                      padding: const EdgeInsets.symmetric(horizontal: 24, vertical: 20),
                      decoration: BoxDecoration(
                        color: Colors.white,
                        borderRadius: BorderRadius.circular(16),
                        boxShadow: const [BoxShadow(color: Colors.black12, blurRadius: 16)],
                      ),
                      child: const Column(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          CircularProgressIndicator(color: Color(0xFF2E7D32)),
                          SizedBox(height: 14),
                          Text(
                            "Menghubungkan sinyal GPS satelit...",
                            style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14),
                          ),
                        ],
                      ),
                    ),
                  ),
                ),

              // 4. ERROR MESSAGE
              if (_errorMessage.isNotEmpty)
                Positioned(
                  top: 64,
                  left: 16,
                  right: 16,
                  child: Card(
                    color: const Color(0xFFFEE2E2),
                    shape: RoundedRectangleBorder(
                      borderRadius: BorderRadius.circular(12),
                      side: const BorderSide(color: Color(0xFFFCA5A5)),
                    ),
                    child: Padding(
                      padding: const EdgeInsets.all(12),
                      child: Row(
                        children: [
                          const Icon(Icons.error_outline_rounded, color: Colors.red, size: 20),
                          const SizedBox(width: 8),
                          Expanded(
                            child: Text(_errorMessage, style: const TextStyle(color: Color(0xFFB91C1C), fontSize: 12)),
                          ),
                        ],
                      ),
                    ),
                  ),
                ),

              // 5. FLOATING QUICK ACTION BUTTONS
              Positioned(
                bottom: 100,
                right: 16,
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    if (_mapRotation.abs() > 1.0) ...[
                      FloatingActionButton.small(
                        heroTag: 'fab_reset_north',
                        backgroundColor: Colors.white,
                        foregroundColor: const Color(0xFFDC2626),
                        elevation: 3,
                        onPressed: () {
                          _mapController.rotate(0.0);
                          setState(() => _mapRotation = 0.0);
                        },
                        tooltip: 'Hadap Utara (Reset Rotasi)',
                        child: Transform.rotate(
                          angle: (_mapRotation * math.pi) / 180.0,
                          child: const Icon(Icons.explore_rounded),
                        ),
                      ),
                      const SizedBox(height: 8),
                    ],
                    FloatingActionButton.small(
                      heroTag: 'fab_kml_layer',
                      backgroundColor: Colors.white,
                      foregroundColor: _kmlLayers.any((l) => l.visible)
                          ? const Color(0xFFEA580C)
                          : const Color(0xFF475569),
                      elevation: 3,
                      onPressed: _showKmlLayerSheet,
                      tooltip: 'Layer KML',
                      child: const Icon(Icons.layers_rounded),
                    ),
                    const SizedBox(height: 8),
                    FloatingActionButton.small(
                      heroTag: 'fab_zoom_in',
                      backgroundColor: Colors.white,
                      foregroundColor: const Color(0xFF1E293B),
                      elevation: 3,
                      onPressed: () {
                        final cam = _mapController.camera;
                        _mapController.move(cam.center, (cam.zoom + 1).clamp(9.0, 20.0));
                      },
                      tooltip: 'Perbesar Peta',
                      child: const Icon(Icons.add_rounded),
                    ),
                    const SizedBox(height: 8),
                    FloatingActionButton.small(
                      heroTag: 'fab_zoom_out',
                      backgroundColor: Colors.white,
                      foregroundColor: const Color(0xFF1E293B),
                      elevation: 3,
                      onPressed: () {
                        final cam = _mapController.camera;
                        _mapController.move(cam.center, (cam.zoom - 1).clamp(9.0, 20.0));
                      },
                      tooltip: 'Perkecil Peta',
                      child: const Icon(Icons.remove_rounded),
                    ),
                    const SizedBox(height: 10),
                    FloatingActionButton.small(
                      heroTag: 'fab_offline_map',
                      backgroundColor: Colors.white,
                      foregroundColor: const Color(0xFF00695C),
                      elevation: 3,
                      onPressed: _showDownloadOfflineMapDialog,
                      tooltip: 'Unduh Google Terrain Offline 20 km',
                      child: const Icon(Icons.download_for_offline_rounded),
                    ),
                    const SizedBox(height: 10),
                    FloatingActionButton.small(
                      heroTag: 'fab_recenter',
                      backgroundColor: const Color(0xFF2E7D32),
                      foregroundColor: Colors.white,
                      elevation: 3,
                      onPressed: _centerOnCurrentLocation,
                      tooltip: 'Pusatkan ke Posisi Saya',
                      child: const Icon(Icons.my_location_rounded),
                    ),
                  ],
                ),
              ),

              // 6. INFO PANEL TELEMETRY
              Positioned(
                bottom: 16,
                left: 16,
                right: 16,
                child: Card(
                  elevation: 4,
                  shape: RoundedRectangleBorder(
                    borderRadius: BorderRadius.circular(16),
                    side: const BorderSide(color: Color(0xFFE5E7EB)),
                  ),
                  child: Padding(
                    padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
                    child: Row(
                      children: [
                        Container(
                          width: 42,
                          height: 42,
                          decoration: const BoxDecoration(
                            color: Color(0xFFE8F5E9),
                            shape: BoxShape.circle,
                          ),
                          child: const Icon(Icons.satellite_alt_rounded, color: Color(0xFF2E7D32), size: 22),
                        ),
                        const SizedBox(width: 12),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            mainAxisSize: MainAxisSize.min,
                            children: [
                              Text(
                                "Lat: ${_currentLocation.latitude.toStringAsFixed(6)}",
                                style: const TextStyle(fontSize: 13, fontWeight: FontWeight.bold, color: Color(0xFF111827)),
                              ),
                              Text(
                                "Lng: ${_currentLocation.longitude.toStringAsFixed(6)}",
                                style: const TextStyle(fontSize: 13, fontWeight: FontWeight.bold, color: Color(0xFF111827)),
                              ),
                            ],
                          ),
                        ),
                        Column(
                          crossAxisAlignment: CrossAxisAlignment.end,
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            Container(
                              padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                              decoration: BoxDecoration(
                                color: accColor.withValues(alpha: 0.12),
                                borderRadius: BorderRadius.circular(6),
                              ),
                              child: Text(
                                accLabel,
                                style: TextStyle(
                                  fontSize: 10,
                                  fontWeight: FontWeight.bold,
                                  color: accColor,
                                ),
                              ),
                            ),
                            const SizedBox(height: 3),
                            Text(
                              "${_currentAccuracy.toStringAsFixed(1)} m",
                              style: TextStyle(
                                fontSize: 15,
                                fontWeight: FontWeight.bold,
                                color: accColor,
                              ),
                            ),
                          ],
                        )
                      ],
                    ),
                  ),
                ),
              ),
            ],
          );
        },
      ),
    );
  }
}
