import 'dart:async';
import 'dart:io';
import 'package:flutter/material.dart';
import 'package:geolocator/geolocator.dart';
import 'package:device_info_plus/device_info_plus.dart';
import 'package:flutter_compass/flutter_compass.dart';
import '../models/geotag.dart';
import '../database/database_helper.dart';
import '../services/location_service.dart';
import '../services/image_service.dart';
import '../services/metadata_service.dart';
import '../services/sync_service.dart';

class FieldDataScreen extends StatefulWidget {
  final int projectId;
  const FieldDataScreen({super.key, required this.projectId});

  @override
  State<FieldDataScreen> createState() => _FieldDataScreenState();
}

class _FieldDataScreenState extends State<FieldDataScreen> {
  final _formKey = GlobalKey<FormState>();
  final TextEditingController _detailsController = TextEditingController();
  final TextEditingController _heightController = TextEditingController();
  final TextEditingController _diameterController = TextEditingController();

  // --- DATA PROJECT & INPUT FORM ---
  String? _lockedProjectLocation;
  String _projectOfficerName = '';
  List<String> _locations = [];
  List<String> _treeTypes = [];
  bool _isLoadingMeta = true;
  String? _selectedLocation;
  String? _itemType;
  String _condition = 'Hidup';
  final List<String> _conditions = ['Hidup', 'Merana', 'Mati'];
  String? _photoPath;

  // --- LOGIC GPS SMART FILTERING ---
  StreamSubscription<Position>? _positionStream;
  final List<Position> _positionBuffer = [];
  Position? _finalPosition;

  // Status UI GPS
  String _gpsStatusText = "Menunggu Sinyal...";
  Color _gpsColor = Colors.orange;
  double _currentRawAccuracy = 0;
  bool _isLocked = false;
  double _heading = 0;
  StreamSubscription<CompassEvent>? _compassStream;

  @override
  void initState() {
    super.initState();
    _loadMetadata();
    _compassStream = FlutterCompass.events?.listen((e) {
      if (e.heading != null) _heading = (e.heading! + 360) % 360;
    });
  }

  @override
  void dispose() {
    _positionStream?.cancel();
    _compassStream?.cancel();
    _detailsController.dispose();
    _heightController.dispose();
    _diameterController.dispose();
    super.dispose();
  }

  Future<void> _loadMetadata() async {
    try {
      await MetadataService.fetchAndSaveMetadata(projectId: widget.projectId);

      var trees = await MetadataService.getTreeTypes(projectId: widget.projectId);
      var locs = await MetadataService.getLocations(projectId: widget.projectId);
      final lockedLoc = await MetadataService.getLockedProjectLocation(widget.projectId);
      final projOfficers = await MetadataService.getProjectOfficers(widget.projectId);

      if (mounted) {
        setState(() {
          _treeTypes = trees;
          _locations = locs;
          _lockedProjectLocation = lockedLoc;
          _projectOfficerName = projOfficers;

          if (_treeTypes.isNotEmpty) _itemType = _treeTypes.first;
          if (lockedLoc != null && lockedLoc.isNotEmpty) {
            if (!_locations.contains(lockedLoc)) {
              _locations = [lockedLoc, ..._locations];
            }
            _selectedLocation = lockedLoc;
          } else if (_locations.isNotEmpty) {
            _selectedLocation = _locations.first;
          }
          _isLoadingMeta = false;
        });

        _startSmartTracking();
      }
    } catch (e) {
      print("Error loading metadata: $e");
      if (mounted) {
        setState(() => _isLoadingMeta = false);
        _startSmartTracking();
      }
    }
  }

  void _startSmartTracking() async {
    LocationPermission permission = await Geolocator.checkPermission();
    if (permission == LocationPermission.denied) {
      permission = await Geolocator.requestPermission();
      if (permission == LocationPermission.denied || permission == LocationPermission.deniedForever) {
        if (mounted) {
          setState(() {
            _gpsStatusText = "Izin Lokasi Ditolak";
            _gpsColor = Colors.red;
          });
        }
        return;
      }
    }

    _positionStream = LocationService.getHighAccuracyStream().listen((Position newPos) {
      if (!mounted || _isLocked) return;

      setState(() {
        _currentRawAccuracy = newPos.accuracy;
      });

      if (_finalPosition != null) {
        double dist = LocationService.calculateDistance(
          newPos.latitude,
          newPos.longitude,
          _finalPosition!.latitude,
          _finalPosition!.longitude,
        );
        if (dist > 10.0) {
          _positionBuffer.clear();
        }
      }

      if (newPos.accuracy <= 25.0) {
        _positionBuffer.add(newPos);
        if (_positionBuffer.length > 10) {
          _positionBuffer.removeAt(0);
        }
      }

      if (_positionBuffer.isNotEmpty) {
        double sumLat = 0, sumLng = 0, sumAcc = 0, totalWeight = 0;
        for (var p in _positionBuffer) {
          double weight = 1.0 / (p.accuracy > 0 ? p.accuracy : 1.0);
          sumLat += p.latitude * weight;
          sumLng += p.longitude * weight;
          sumAcc += p.accuracy * weight;
          totalWeight += weight;
        }
        double avgLat = sumLat / totalWeight;
        double avgLng = sumLng / totalWeight;
        double avgAcc = sumAcc / totalWeight;

        Position calculatedPos = Position(
          latitude: avgLat,
          longitude: avgLng,
          accuracy: avgAcc,
          timestamp: newPos.timestamp,
          altitude: newPos.altitude,
          heading: newPos.heading,
          speed: newPos.speed,
          speedAccuracy: newPos.speedAccuracy,
          altitudeAccuracy: newPos.altitudeAccuracy,
          headingAccuracy: newPos.headingAccuracy,
        );

        String status;
        Color color;
        if (avgAcc <= 5.0) {
          status = "Sangat Akurat (${avgAcc.toStringAsFixed(1)}m)";
          color = Colors.green;
        } else if (avgAcc <= 10.0) {
          status = "Akurat (${avgAcc.toStringAsFixed(1)}m)";
          color = Colors.lightGreen;
        } else if (avgAcc <= 15.0) {
          status = "Cukup (${avgAcc.toStringAsFixed(1)}m)";
          color = Colors.orange;
        } else {
          status = "Kurang Akurat (${avgAcc.toStringAsFixed(1)}m)";
          color = Colors.red;
        }

        setState(() {
          _finalPosition = calculatedPos;
          _gpsStatusText = status;
          _gpsColor = color;
        });
      } else {
        setState(() {
          _finalPosition = newPos;
          _gpsStatusText = "Mencari Sinyal Kuat (${newPos.accuracy.toStringAsFixed(1)}m)";
          _gpsColor = Colors.orange;
        });
      }
    });
  }

  void _toggleLock() {
    setState(() {
      _isLocked = !_isLocked;
      if (!_isLocked) {
        _positionBuffer.clear();
        _gpsStatusText = "Mengambil ulang posisi...";
        _gpsColor = Colors.orange;
      }
    });
  }

  Future<void> _takePhoto() async {
    if (_finalPosition == null) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Tunggu sinyal GPS...')),
      );
      return;
    }

    if (!_isLocked) setState(() => _isLocked = true);

    final DateTime now = DateTime.now();
    final String timeStr =
        '${now.day.toString().padLeft(2, '0')}/${now.month.toString().padLeft(2, '0')}/${now.year} '
        '${now.hour.toString().padLeft(2, '0')}:${now.minute.toString().padLeft(2, '0')}:${now.second.toString().padLeft(2, '0')}';
    String info = 'Lat: ${_finalPosition!.latitude.toStringAsFixed(6)}\n'
        'Long: ${_finalPosition!.longitude.toStringAsFixed(6)}\n'
        'Akurasi: ${_finalPosition!.accuracy.toStringAsFixed(1)}m\n'
        'Waktu: $timeStr';

    String fileName = 'IMG_${now.millisecondsSinceEpoch}';

    String? photoPath = await ImageService.pickImage(
      geotagInfo: info,
      customFileName: fileName,
      tempPath: 'unused',
      latitude: _finalPosition!.latitude,
      longitude: _finalPosition!.longitude,
      accuracy: _finalPosition!.accuracy,
      heading: _heading,
      timestamp: now,
    );

    if (photoPath != null) {
      setState(() => _photoPath = photoPath);
    }
  }

  Future<void> _saveData() async {
    if (!_formKey.currentState!.validate()) return;

    if (_finalPosition == null) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Lokasi belum terkunci!')),
      );
      return;
    }

    if (_finalPosition!.accuracy > 15.0) {
      bool confirm = await showDialog(
            context: context,
            builder: (c) => AlertDialog(
              title: const Text("Akurasi Rendah"),
              content: Text("Akurasi saat ini ${_finalPosition!.accuracy.toStringAsFixed(1)}m. Tetap simpan?"),
              actions: [
                TextButton(onPressed: () => Navigator.pop(c, false), child: const Text("Batal")),
                TextButton(onPressed: () => Navigator.pop(c, true), child: const Text("Ya, Simpan")),
              ],
            ),
          ) ??
          false;
      if (!confirm) return;
    }

    String deviceId = "Unknown";
    try {
      AndroidDeviceInfo androidInfo = await DeviceInfoPlugin().androidInfo;
      deviceId = androidInfo.id;
    } catch (e) {
      print("Error getting device ID: $e");
    }

    final double? heightCm = double.tryParse(_heightController.text.trim().replaceAll(',', '.'));
    final double? diameterCm = double.tryParse(_diameterController.text.trim().replaceAll(',', '.'));

    final Geotag newGeotag = Geotag(
      projectId: widget.projectId,
      latitude: _finalPosition!.latitude,
      longitude: _finalPosition!.longitude,
      locationName: _selectedLocation ?? '-',
      timestamp: DateTime.now().toIso8601String(),
      itemType: _itemType ?? 'Lainnya',
      condition: _condition,
      details: _detailsController.text.trim(),
      photoPath: _photoPath ?? '',
      isSynced: false,
      deviceId: deviceId,
      heightCm: heightCm,
      diameterCm: diameterCm,
      officerName: _projectOfficerName,
    );

    await DatabaseHelper().insertGeotag(newGeotag);

    // Trigger sinkronisasi otomatis di latar belakang tanpa memblokir UI
    SyncService().tryAutoSyncInBackground();

    if (mounted) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text('Data Geotag berhasil disimpan!'),
          backgroundColor: Color(0xFF2E7D32),
        ),
      );
      Navigator.pop(context, true);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: const Color(0xFFF6F8F6),
      appBar: AppBar(
        title: const Text('Input Data Lapangan'),
        backgroundColor: const Color(0xFF1B5E20),
        foregroundColor: Colors.white,
      ),
      body: _isLoadingMeta
          ? const Center(child: CircularProgressIndicator())
          : SingleChildScrollView(
              padding: const EdgeInsets.all(16),
              child: Form(
                key: _formKey,
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    // KARTU STATUS GPS
                    Card(
                      elevation: 1,
                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                      child: Padding(
                        padding: const EdgeInsets.all(14),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Row(
                              mainAxisAlignment: MainAxisAlignment.spaceBetween,
                              children: [
                                Row(
                                  children: [
                                    Icon(Icons.gps_fixed_rounded, color: _gpsColor, size: 22),
                                    const SizedBox(width: 8),
                                    Text(
                                      _gpsStatusText,
                                      style: TextStyle(fontWeight: FontWeight.bold, color: _gpsColor, fontSize: 13.5),
                                    ),
                                  ],
                                ),
                                TextButton.icon(
                                  onPressed: _toggleLock,
                                  icon: Icon(_isLocked ? Icons.lock : Icons.lock_open, size: 16),
                                  label: Text(_isLocked ? 'Terkunci' : 'Kunci GPS'),
                                ),
                              ],
                            ),
                            if (_finalPosition != null) ...[
                              const SizedBox(height: 6),
                              Text(
                                'Lat: ${_finalPosition!.latitude.toStringAsFixed(6)}, Lng: ${_finalPosition!.longitude.toStringAsFixed(6)} (±${_finalPosition!.accuracy.toStringAsFixed(1)}m)',
                                style: const TextStyle(fontFamily: 'monospace', fontSize: 12, color: Color(0xFF374151)),
                              ),
                            ],
                            if (_currentRawAccuracy > 0 && !_isLocked)
                              Padding(
                                padding: const EdgeInsets.only(top: 4),
                                child: Text(
                                  'Sinyal mentah satelit: ±${_currentRawAccuracy.toStringAsFixed(1)}m (sampel: ${_positionBuffer.length}/10)',
                                  style: const TextStyle(fontSize: 11, color: Colors.grey),
                                ),
                              ),
                          ],
                        ),
                      ),
                    ),
                    const SizedBox(height: 14),

                    // LOKASI & JENIS POHON
                    Card(
                      elevation: 1,
                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                      child: Padding(
                        padding: const EdgeInsets.all(14),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            const Text('Informasi Lokasi & Jenis Bibit', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14)),
                            const SizedBox(height: 12),
                            DropdownButtonFormField<String>(
                              initialValue: _selectedLocation,
                              isExpanded: true,
                              decoration: InputDecoration(
                                labelText: _lockedProjectLocation != null && _lockedProjectLocation!.isNotEmpty
                                    ? 'Lokasi Penanaman (Sesuai Project)'
                                    : 'Lokasi Penanaman',
                                prefixIcon: const Icon(Icons.location_on_outlined),
                                border: const OutlineInputBorder(),
                              ),
                              items: _locations.map((loc) => DropdownMenuItem(value: loc, child: Text(loc))).toList(),
                              onChanged: (_lockedProjectLocation != null && _lockedProjectLocation!.isNotEmpty)
                                  ? null
                                  : (val) => setState(() => _selectedLocation = val),
                            ),
                            const SizedBox(height: 12),
                            DropdownButtonFormField<String>(
                              initialValue: _itemType,
                              isExpanded: true,
                              decoration: const InputDecoration(
                                labelText: 'Jenis Pohon / Bibit',
                                prefixIcon: Icon(Icons.park_outlined),
                                border: OutlineInputBorder(),
                              ),
                              items: _treeTypes.map((t) => DropdownMenuItem(value: t, child: Text(t))).toList(),
                              onChanged: (val) => setState(() => _itemType = val),
                            ),
                          ],
                        ),
                      ),
                    ),
                    const SizedBox(height: 14),

                    // UKURAN, KONDISI & KETERANGAN
                    Card(
                      elevation: 1,
                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                      child: Padding(
                        padding: const EdgeInsets.all(14),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            const Text('Ukuran, Kondisi & Catatan', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14)),
                            const SizedBox(height: 12),
                            Row(
                              children: [
                                Expanded(
                                  child: TextFormField(
                                    controller: _heightController,
                                    keyboardType: const TextInputType.numberWithOptions(decimal: true),
                                    decoration: const InputDecoration(
                                      labelText: 'Tinggi (cm)',
                                      prefixIcon: Icon(Icons.height),
                                      border: OutlineInputBorder(),
                                    ),
                                  ),
                                ),
                                const SizedBox(width: 10),
                                Expanded(
                                  child: TextFormField(
                                    controller: _diameterController,
                                    keyboardType: const TextInputType.numberWithOptions(decimal: true),
                                    decoration: const InputDecoration(
                                      labelText: 'Diameter (cm)',
                                      prefixIcon: Icon(Icons.straighten),
                                      border: OutlineInputBorder(),
                                    ),
                                  ),
                                ),
                              ],
                            ),
                            const SizedBox(height: 12),
                            DropdownButtonFormField<String>(
                              initialValue: _condition,
                              decoration: const InputDecoration(
                                labelText: 'Kondisi',
                                prefixIcon: Icon(Icons.favorite_outline),
                                border: OutlineInputBorder(),
                              ),
                              items: _conditions.map((c) => DropdownMenuItem(value: c, child: Text(c))).toList(),
                              onChanged: (val) {
                                if (val != null) setState(() => _condition = val);
                              },
                            ),
                            const SizedBox(height: 12),
                            TextFormField(
                              controller: _detailsController,
                              maxLines: 2,
                              decoration: const InputDecoration(
                                labelText: 'Detail / Keterangan',
                                hintText: 'Opsional: catatan lapangan...',
                                prefixIcon: Icon(Icons.notes_outlined),
                                border: OutlineInputBorder(),
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                    const SizedBox(height: 14),

                    // FOTO GEOTAG
                    Card(
                      elevation: 1,
                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                      child: Padding(
                        padding: const EdgeInsets.all(14),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.stretch,
                          children: [
                            const Text('Foto Dokumentasi (Stamping Kompas & GPS)', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14)),
                            const SizedBox(height: 10),
                            if (_photoPath != null && File(_photoPath!).existsSync()) ...[
                              ClipRRect(
                                borderRadius: BorderRadius.circular(10),
                                child: Image.file(
                                  File(_photoPath!),
                                  height: 260,
                                  fit: BoxFit.cover,
                                ),
                              ),
                              const SizedBox(height: 10),
                            ],
                            OutlinedButton.icon(
                              onPressed: _takePhoto,
                              icon: const Icon(Icons.camera_alt_rounded, color: Color(0xFF2E7D32)),
                              label: Text(
                                _photoPath == null ? 'Ambil Foto Geotag' : 'Ambil Ulang Foto',
                                style: const TextStyle(color: Color(0xFF2E7D32), fontWeight: FontWeight.bold),
                              ),
                              style: OutlinedButton.styleFrom(
                                padding: const EdgeInsets.symmetric(vertical: 12),
                                side: const BorderSide(color: Color(0xFF2E7D32)),
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                    const SizedBox(height: 20),

                    ElevatedButton.icon(
                      onPressed: _saveData,
                      icon: const Icon(Icons.save_rounded),
                      label: const Text('SIMPAN DATA GEOTAG', style: TextStyle(fontWeight: FontWeight.bold, fontSize: 15)),
                      style: ElevatedButton.styleFrom(
                        backgroundColor: const Color(0xFF2E7D32),
                        foregroundColor: Colors.white,
                        padding: const EdgeInsets.symmetric(vertical: 15),
                        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                      ),
                    ),
                    const SizedBox(height: 24),
                  ],
                ),
              ),
            ),
    );
  }
}
