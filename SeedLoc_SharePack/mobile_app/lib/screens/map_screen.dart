import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:latlong2/latlong.dart';
import 'package:geolocator/geolocator.dart';
import 'package:path_provider/path_provider.dart';
import 'package:flutter_map_cache/flutter_map_cache.dart';
import 'package:http_cache_hive_store/http_cache_hive_store.dart';
import 'package:shared_preferences/shared_preferences.dart';
import '../database/database_helper.dart';
import '../models/geotag.dart';
import '../services/location_service.dart';
import '../services/offline_map_service.dart';

enum SeedLocMapLayer {
  googleBasic,
  googleHybrid,
  googleTerrain,
  offline15km,
}

class MapScreen extends StatefulWidget {
  const MapScreen({super.key});

  @override
  State<MapScreen> createState() => _MapScreenState();
}

class _MapScreenState extends State<MapScreen> {
  final MapController _mapController = MapController();
  static const String _prefMapLayer = 'selected_map_layer_v2';

  // Posisi Default (Indonesia) - hanya placeholder jika GPS mati total
  LatLng _currentLocation = const LatLng(-6.2088, 106.8456);
  double _currentAccuracy = 0;

  bool _isFirstLoad = true;
  String _errorMessage = '';

  // Layer aktif: Default Google Basic Maps + Opsi Hybrid Satelit, Terrain & Offline 15km
  SeedLocMapLayer _activeLayer = SeedLocMapLayer.googleBasic;
  bool _showPlantedTrees = true;
  List<Geotag> _plantedTrees = [];

  StreamSubscription<Position>? _positionStream;

  HiveCacheStore? _hiveCacheStore;
  Future<void>? _initializationFuture;
  String? _offlineTilesPath;

  @override
  void initState() {
    super.initState();
    _loadSavedLayerPref();
    _initializationFuture = _initializeHiveCache();
    _initLocationService();
    _loadPlantedTrees();
  }

  Future<void> _loadSavedLayerPref() async {
    try {
      final prefs = await SharedPreferences.getInstance();
      final saved = prefs.getString(_prefMapLayer);
      if (saved != null && mounted) {
        final match = SeedLocMapLayer.values.where((e) => e.name == saved);
        if (match.isNotEmpty) {
          setState(() => _activeLayer = match.first);
        }
      }
    } catch (_) {}
  }

  Future<void> _setMapLayer(SeedLocMapLayer layer) async {
    setState(() => _activeLayer = layer);
    try {
      final prefs = await SharedPreferences.getInstance();
      await prefs.setString(_prefMapLayer, layer.name);
    } catch (_) {}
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
      _mapController.move(_currentLocation, 16.5);
    }

    _positionStream = LocationService.getPositionStream().listen(
      (Position position) {
        if (!mounted) return;
        setState(() {
          _currentLocation = LatLng(position.latitude, position.longitude);
          _currentAccuracy = position.accuracy;

          if (_isFirstLoad) {
            _isFirstLoad = false;
            _mapController.move(_currentLocation, 17.0);
          }
        });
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
  }

  @override
  void dispose() {
    _positionStream?.cancel();
    _mapController.dispose();
    super.dispose();
  }

  void _centerOnCurrentLocation() {
    _mapController.move(_currentLocation, 17.5);
  }

  String _getLayerUrlTemplate(SeedLocMapLayer layer) {
    switch (layer) {
      case SeedLocMapLayer.googleBasic:
        // Google Basic Maps (Standard Road & Features)
        return 'https://mt1.google.com/vt/lyrs=m&hl=id&x={x}&y={y}&z={z}';
      case SeedLocMapLayer.googleHybrid:
        // Google Satellite Hybrid (Citra Satelit + Nama Jalan/Tempat)
        return 'https://mt1.google.com/vt/lyrs=y&hl=id&x={x}&y={y}&z={z}';
      case SeedLocMapLayer.googleTerrain:
        // Google Terrain (Kontur Topografi & Ketinggian Hutan)
        return 'https://mt1.google.com/vt/lyrs=p&hl=id&x={x}&y={y}&z={z}';
      case SeedLocMapLayer.offline15km:
        // Mode Offline 15 km (Mengutamakan tile lokal di HP, fallback Google Basic)
        return 'https://mt1.google.com/vt/lyrs=m&hl=id&x={x}&y={y}&z={z}';
    }
  }

  String _getLayerTitle(SeedLocMapLayer layer) {
    switch (layer) {
      case SeedLocMapLayer.googleBasic:
        return 'Google Basic Maps';
      case SeedLocMapLayer.googleHybrid:
        return 'Google Satelit';
      case SeedLocMapLayer.googleTerrain:
        return 'Google Terrain';
      case SeedLocMapLayer.offline15km:
        return 'Mode Offline 15km';
    }
  }

  IconData _getLayerIcon(SeedLocMapLayer layer) {
    switch (layer) {
      case SeedLocMapLayer.googleBasic:
        return Icons.map_rounded;
      case SeedLocMapLayer.googleHybrid:
        return Icons.satellite_alt_rounded;
      case SeedLocMapLayer.googleTerrain:
        return Icons.terrain_rounded;
      case SeedLocMapLayer.offline15km:
        return Icons.offline_pin_rounded;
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
                  'Tinggi: ${tree.heightCm?.toStringAsFixed(1) ?? "-"} cm  •  Diameter: ${tree.diameterCm?.toStringAsFixed(1) ?? "-"} cm',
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
                      'Unduh Google Maps Offline (15 km)',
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
                      'Unduh tile Google Basic Maps seluas radius 15 km di sekitar posisi Anda agar peta tetap tampil penuh saat berada di tengah hutan tanpa sinyal.',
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
                              Text('15 km (Luas ~900 km²)', style: TextStyle(fontSize: 12, fontWeight: FontWeight.bold)),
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
                        statusText = 'Menyiapkan unduhan Google Maps 15 km...';
                        resultMessage = null;
                      });

                      final res = await OfflineMapService.downloadOfflineMap(
                        centerLat: _currentLocation.latitude,
                        centerLng: _currentLocation.longitude,
                        radiusKm: 15.0,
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
                          if (res['success'] == true) {
                            _activeLayer = SeedLocMapLayer.offline15km;
                          }
                        });
                      }
                    },
                    icon: const Icon(Icons.download),
                    label: const Text('Mulai Unduh 15 km'),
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

    // Gunakan OfflineHybridTileProvider untuk Google Basic & Mode Offline 15km
    final bool useOfflinePriority =
        (_activeLayer == SeedLocMapLayer.offline15km || _activeLayer == SeedLocMapLayer.googleBasic) &&
        _offlineTilesPath != null;

    final TileProvider activeTileProvider = useOfflinePriority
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
              '${_getLayerTitle(_activeLayer)} • ${_plantedTrees.length} Pohon',
              style: const TextStyle(fontSize: 11, fontWeight: FontWeight.normal),
            ),
          ],
        ),
        actions: [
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
            tooltip: 'Unduh Peta Offline (15 km)',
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
              // 1. PETA UTAMA (Google Maps Basic / Satelit / Terrain + Offline Hybrid 15km)
              FlutterMap(
                mapController: _mapController,
                options: MapOptions(
                  initialCenter: _currentLocation,
                  initialZoom: 16.0,
                  maxZoom: 20.0,
                  minZoom: 5.0,
                  interactionOptions: const InteractionOptions(
                    flags: InteractiveFlag.all & ~InteractiveFlag.rotate,
                  ),
                ),
                children: [
                  TileLayer(
                    key: ValueKey(_activeLayer.name),
                    urlTemplate: _getLayerUrlTemplate(_activeLayer),
                    userAgentPackageName: 'com.tngc.seedloc',
                    maxNativeZoom: 19,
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

                  // Layer Marker Posisi Petugas Saat Ini
                  if (!_isFirstLoad)
                    MarkerLayer(
                      markers: [
                        Marker(
                          point: _currentLocation,
                          width: 60,
                          height: 60,
                          child: const Icon(
                            Icons.location_on,
                            color: Colors.red,
                            size: 42,
                            shadows: [Shadow(blurRadius: 10, color: Colors.black45)],
                          ),
                        ),
                      ],
                    ),
                ],
              ),

              // 2. PEMILIH JENIS PETA (Google Basic / Satelit / Terrain / Offline 15km)
              Positioned(
                top: 12,
                left: 12,
                right: 12,
                child: SingleChildScrollView(
                  scrollDirection: Axis.horizontal,
                  child: Row(
                    children: SeedLocMapLayer.values.map((layer) {
                      final bool isSelected = _activeLayer == layer;
                      return Padding(
                        padding: const EdgeInsets.only(right: 8),
                        child: ChoiceChip(
                          avatar: Icon(
                            _getLayerIcon(layer),
                            size: 16,
                            color: isSelected ? Colors.white : const Color(0xFF1E293B),
                          ),
                          label: Text(
                            _getLayerTitle(layer),
                            style: TextStyle(
                              fontSize: 12,
                              fontWeight: FontWeight.w700,
                              color: isSelected ? Colors.white : const Color(0xFF1E293B),
                            ),
                          ),
                          selected: isSelected,
                          selectedColor: const Color(0xFF2E7D32),
                          backgroundColor: Colors.white.withValues(alpha: 0.94),
                          showCheckmark: false,
                          elevation: 2,
                          shape: RoundedRectangleBorder(
                            borderRadius: BorderRadius.circular(20),
                            side: BorderSide(
                              color: isSelected ? const Color(0xFF1B5E20) : const Color(0xFFCBD5E1),
                            ),
                          ),
                          onSelected: (_) => _setMapLayer(layer),
                        ),
                      );
                    }).toList(),
                  ),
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
                    FloatingActionButton.small(
                      heroTag: 'fab_offline_map',
                      backgroundColor: Colors.white,
                      foregroundColor: const Color(0xFF00695C),
                      elevation: 3,
                      onPressed: _showDownloadOfflineMapDialog,
                      tooltip: 'Unduh Google Maps Offline 15 km',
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
