import 'dart:async';
import 'dart:io';
import 'package:flutter/material.dart';
import 'package:geolocator/geolocator.dart';
import 'package:device_info_plus/device_info_plus.dart';
import '../models/geotag.dart';
import '../database/database_helper.dart';
import '../services/location_service.dart';
import '../services/image_service.dart';
import '../services/metadata_service.dart';
import '../services/sync_service.dart';
import 'package:flutter_compass/flutter_compass.dart';

class FieldDataScreen extends StatefulWidget {
  final int projectId;
  final int? serverId;
  final String? qrToken;
  final String initialMode;
  const FieldDataScreen({
    super.key,
    required this.projectId,
    this.serverId,
    this.qrToken,
    this.initialMode = 'penanaman',
  });

  @override
  State<FieldDataScreen> createState() => _FieldDataScreenState();
}

class _FieldDataScreenState extends State<FieldDataScreen> {
  final _formKey = GlobalKey<FormState>();
  final TextEditingController _detailsController = TextEditingController();
  final TextEditingController _heightController = TextEditingController();
  final TextEditingController _diameterController = TextEditingController();
  final TextEditingController _plotController = TextEditingController();
  final TextEditingController _countQtyController = TextEditingController();
  final TextEditingController _customItemTypeController = TextEditingController();
  late String _activeMode;
  String? _suggestedPlotName;
  double? _suggestedPlotDistMeters;
  bool _plotAutoChecked = false;
  String _pemantauanSubType = 'Tanaman';
  String _penilaianPhase = 'Tahun ke-3';
  String _satwaAge = 'Dewasa';
  String _satwaFreq = 'Jarang';
  String _satwaEncounter = 'Langsung';
  String _regenClass = 'Semai';
  String _regenTrait = 'Klimaks';
  final List<String> _pemantauanSubTypes = ['Tanaman', 'Regenerasi Alam', 'Satwa'];
  final List<String> _penilaianPhases = ['Tahun ke-3', 'Tahun ke-5', 'Tahun ke-10', 'Tahun ke-15', 'Tahun ke-20'];
  final List<String> _satwaAges = ['Anakan', 'Remaja', 'Dewasa'];
  final List<String> _satwaFreqs = ['Sering', 'Jarang'];
  final List<String> _satwaEncounters = ['Langsung', 'Jejak', 'Kotoran', 'Suara', 'Bekas Aktivitas'];
  final List<String> _regenClasses = ['Semai', 'Pancang', 'Tiang', 'Pohon'];
  final List<String> _regenTraits = ['Klimaks', 'Pionir', 'Invasif', 'Eksotik'];
  bool get _isSatwaInput => !_isMonitoringMode && _activeMode == 'pemantauan' && _pemantauanSubType == 'Satwa';
  bool get _isRegenInput => !_isMonitoringMode && _activeMode == 'pemantauan' && _pemantauanSubType == 'Regenerasi Alam';
  final List<String> _satwaTypes = [
    'Owa Jawa',
    'Surili',
    'Lutung Jawa',
    'Macan Tutul Jawa',
    'Elang Jawa',
    'Rangkong / Julang Emas',
    'Babi Hutan',
    'Kijang / Mencek',
    'Trenggiling',
    'Musang / Luwak',
    'Kukang Jawa',
    'Burung Kicau',
    'Reptil / Amfibi',
    'Serangga / Kupu-kupu',
    'Lainnya',
  ];

  List<String> get _currentSpeciesOptions {
    if (_activeMode == 'pemantauan' && _pemantauanSubType == 'Satwa') {
      return _satwaTypes;
    }
    final list = List<String>.from(_treeTypes);
    if (!list.any((e) => e.toLowerCase() == 'lainnya')) {
      list.add('Lainnya');
    }
    return list;
  }

  String _normalizeCustomItemType(String raw) {
    final cleaned = raw.trim().replaceAll(RegExp(r'\s+'), ' ');
    if (cleaned.isEmpty) return '';
    final words = cleaned.split(' ');
    return words.map((w) {
      if (w.isEmpty) return w;
      if (w.startsWith('(') && w.length > 1) {
        return '(${w[1].toUpperCase()}${w.substring(2).toLowerCase()}';
      }
      if (w.contains('-')) {
        return w
            .split('-')
            .map((p) => p.isEmpty ? p : '${p[0].toUpperCase()}${p.substring(1).toLowerCase()}')
            .join('-');
      }
      return '${w[0].toUpperCase()}${w.substring(1).toLowerCase()}';
    }).join(' ');
  }

  // --- DATA MONITORING PUP (Plot Ukur Permanen / Timeseries) ---
  bool _isMonitoringMode = false;
  Geotag? _existingGeotag;
  List<Geotag> _monitoringHistory = [];

  // --- DATA PROJECT & INPUT FORM (Lokasi Terkunci dari Project ID & Metadata per Group Project) ---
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

  // --- LOGIC GPS SMART FILTERING (Fitur Baru: Akurasi Tinggi) ---
  StreamSubscription<Position>? _positionStream;
  final List<Position> _positionBuffer = []; // Buffer untuk menampung data GPS
  Position? _finalPosition; // Hasil perhitungan terbaik
  
  // Status UI GPS
  String _gpsStatusText = "Menunggu Sinyal...";
  Color _gpsColor = Colors.orange;
  double _currentRawAccuracy = 0; // Akurasi mentah dari satelit
  bool _isLocked = false; // Fitur kunci lokasi agar tidak berubah saat foto
  double _heading = 0; // Arah kompas (derajat), bekerja offline
  StreamSubscription<CompassEvent>? _compassStream;

  @override
  void initState() {
    super.initState();
    _activeMode = widget.initialMode;
    _loadMetadata(); // Muat data dropdown sesuai Group Project & cek mode monitoring PUP
    _compassStream = FlutterCompass.events?.listen((e) {
      if (e.heading != null) _heading = (e.heading! + 360) % 360;
    });
  }

  @override
  void dispose() {
    _positionStream?.cancel(); // Matikan GPS saat keluar menu ini hemat baterai
    _compassStream?.cancel();
    _detailsController.dispose();
    _heightController.dispose();
    _diameterController.dispose();
    _plotController.dispose();
    _countQtyController.dispose();
    _customItemTypeController.dispose();
    super.dispose();
  }

  // --- 1. LOAD DATA DARI SERVER/LOKAL & CEK PUP MODE ---
  Future<void> _loadMetadata() async {
    try {
      // Coba perbarui metadata Group Project & lokasi terkunci Project ID dari server (jika online)
      await MetadataService.fetchAndSaveMetadata(projectId: widget.projectId);

      var trees = await MetadataService.getTreeTypes(projectId: widget.projectId);
      var locs = await MetadataService.getLocations(projectId: widget.projectId);
      final lockedLoc = await MetadataService.getLockedProjectLocation(widget.projectId);
      final projOfficers = await MetadataService.getProjectOfficers(widget.projectId);

      // Cek apakah QR ini sudah terdaftar sebagai pohon (PUP - Plot Ukur Permanen)
      Geotag? existing;
      List<Geotag> history = [];

      if (widget.serverId != null) {
        // 1. Cek dari database SQLite lokal (Bekerja 100% OFFLINE)
        existing = await DatabaseHelper().getGeotagByServerId(widget.serverId!);

        // 2. Jika belum ada di lokal, coba cek secara online via SyncService (Fallback online)
        if (existing == null) {
          try {
            final qrRes = await SyncService().checkQrStatus(widget.serverId!, widget.projectId, widget.qrToken);
            if (qrRes['state'] == 'used' && qrRes['info'] != null) {
              final info = qrRes['info'];
              final lat = double.tryParse(info['latitude']?.toString() ?? '') ?? 0.0;
              final lng = double.tryParse(info['longitude']?.toString() ?? '') ?? 0.0;
              if (lat != 0.0 || lng != 0.0) {
                existing = Geotag(
                  projectId: widget.projectId,
                  latitude: lat,
                  longitude: lng,
                  locationName: info['locationName']?.toString() ?? '',
                  timestamp: info['timestamp']?.toString() ?? DateTime.now().toIso8601String(),
                  itemType: info['itemType']?.toString() ?? '',
                  condition: info['condition']?.toString() ?? 'Hidup',
                  details: '',
                  photoPath: '',
                  isSynced: true,
                  deviceId: 'Server',
                  serverId: widget.serverId,
                  qrToken: widget.qrToken,
                );
                // Simpan cache ke SQLite agar selanjutnya bisa offline
                await DatabaseHelper().upsertDownloadedGeotag(existing);
              }
            }
          } catch (_) {}
        }

        // Ambil riwayat pemantauan sebelumnya untuk melihat rekam jejak pertumbuhan
        history = await DatabaseHelper().getGeotagHistoryByServerId(widget.serverId!);

        // Gabungkan dengan riwayat petugas lain yang sudah diunduh (offline), buang duplikat
        try {
          final seen = history.map((h) => '${h.timestamp}|${h.deviceId}').toSet();
          final remote = await DatabaseHelper().getRemoteHistoryByServerId(widget.serverId!);
          for (final r in remote) {
            final key = '${r['timestamp']}|${r['deviceId']}';
            if (seen.contains(key)) continue;
            seen.add(key);
            history.add(Geotag(
              projectId: widget.projectId,
              latitude: 0,
              longitude: 0,
              locationName: '',
              timestamp: (r['timestamp'] ?? '').toString(),
              itemType: '',
              condition: (r['condition'] ?? '').toString(),
              details: (r['details'] ?? '').toString(),
              photoPath: '',
              isSynced: true,
              deviceId: (r['deviceId'] ?? '').toString(),
              serverId: widget.serverId,
              heightCm: (r['heightCm'] as num?)?.toDouble(),
              diameterCm: (r['diameterCm'] as num?)?.toDouble(),
              officerName: (r['officerName'] ?? '').toString(),
            ));
          }
          history.sort((a, b) => b.timestamp.compareTo(a.timestamp));
        } catch (_) {}
      }
      
      if (mounted) {
        setState(() {
          _treeTypes = trees;
          _locations = locs;
          _monitoringHistory = history;
          _lockedProjectLocation = lockedLoc;
          _projectOfficerName = projOfficers;

          if (existing != null) {
            // MODE MONITORING PUP AKTIF (Plot Ukur Permanen)
            _isMonitoringMode = true;
            _activeMode = widget.initialMode == 'penilaian' ? 'penilaian' : 'pemantauan';
            _existingGeotag = existing;
            _selectedLocation = (lockedLoc != null && lockedLoc.isNotEmpty) ? lockedLoc : existing.locationName;
            _itemType = existing.itemType;
            _condition = existing.condition;
            _isLocked = true;
            _finalPosition = Position(
              latitude: existing.latitude,
              longitude: existing.longitude,
              accuracy: 0.0,
              timestamp: DateTime.now(),
              altitude: 0.0,
              heading: 0.0,
              speed: 0.0,
              speedAccuracy: 0.0,
              altitudeAccuracy: 0.0,
              headingAccuracy: 0.0,
            );
            _gpsStatusText = "PUP Terkunci (Titik Tetap)";
            _gpsColor = Colors.teal;
          } else {
            // Mode Pendaftaran Pohon Baru
            if (_treeTypes.isNotEmpty) _itemType = _treeTypes.first;
            if (lockedLoc != null && lockedLoc.isNotEmpty) {
              if (!_locations.contains(lockedLoc)) {
                _locations = [lockedLoc, ..._locations];
              }
              _selectedLocation = lockedLoc;
            } else if (_locations.isNotEmpty) {
              _selectedLocation = _locations.first;
            }
          }
          _isLoadingMeta = false;
        });

        // Jalankan GPS hanya jika bukan mode monitoring PUP (karena PUP titik koordinatnya tetap)
        if (existing == null) {
          _startSmartTracking();
        }
      }
    } catch (e) {
      print("Error loading metadata: $e");
      if (mounted) {
        setState(() => _isLoadingMeta = false);
        _startSmartTracking();
      }
    }
  }

  // --- 2. LOGIC GPS PINTAR (SMART BUFFERING) ---
  void _startSmartTracking() async {
    // Jika mode monitoring PUP, koordinat tetap mengacu pada data awal pohon
    if (_isMonitoringMode) return;

    // Cek Izin Lokasi
    LocationPermission permission = await Geolocator.checkPermission();
    if (permission == LocationPermission.denied) {
      permission = await Geolocator.requestPermission();
      if (permission == LocationPermission.denied || permission == LocationPermission.deniedForever) {
         setState(() {
           _gpsStatusText = "Izin Ditolak";
           _gpsColor = Colors.red;
         });
         return;
      }
    }

    // Mulai Stream (Menggunakan stream High Accuracy dari LocationService)
    _positionStream = LocationService.getHighAccuracyStream().listen((Position newPos) {
      if (!mounted || _isLocked || _isMonitoringMode) return; // Jangan update jika dikunci / mode PUP

      setState(() {
        _currentRawAccuracy = newPos.accuracy;
      });

      // LOGIKA RESET OTOMATIS:
      // Jika user berjalan lebih dari 10 meter dari titik rata-rata sebelumnya, 
      // kita anggap user pindah ke pohon baru -> Reset Buffer.
      if (_finalPosition != null) {
        double dist = LocationService.calculateDistance(
          newPos.latitude, newPos.longitude, 
          _finalPosition!.latitude, _finalPosition!.longitude
        );
        if (dist > 10.0) {
          _positionBuffer.clear(); 
          // _finalPosition = null; // Opsional: null-kan atau biarkan update perlahan
        }
      }

      // LOGIKA FILTER SAMPAH:
      // Buang data jika akurasi > 30m (kecuali belum punya data sama sekali)
      if (newPos.accuracy < 30.0 || _positionBuffer.isEmpty) {
        _positionBuffer.add(newPos);
        
        // Hanya simpan 10 data terbaik terakhir (Sliding Window)
        if (_positionBuffer.length > 10) {
          _positionBuffer.removeAt(0);
        }
        
        // HITUNG RATA-RATA TERBOBOT (Weighted Average)
        _finalPosition = _calculateWeightedAverage(_positionBuffer);
        
        // Update Tampilan Status
        _updateGpsStatus(_finalPosition!);
        _detectNearbyPlot(_finalPosition!.latitude, _finalPosition!.longitude);
      }
    }, onError: (e) {
      setState(() {
        _gpsStatusText = "GPS Error";
        _gpsColor = Colors.red;
      });
    });
  }

  Future<void> _detectNearbyPlot(double lat, double lng) async {
    if (_plotAutoChecked) return;
    _plotAutoChecked = true;
    try {
      final list = await DatabaseHelper().getGeotagsByProject(widget.projectId);
      String? bestPlot;
      double bestDist = 25.1;
      for (final g in list) {
        final pn = g.plotNumber.trim();
        if (pn.isEmpty) continue;
        final d = Geolocator.distanceBetween(lat, lng, g.latitude, g.longitude);
        if (d <= 25.0 && d < bestDist) {
          bestDist = d;
          bestPlot = pn;
        }
      }
      if (!mounted || bestPlot == null) return;
      setState(() {
        _suggestedPlotName = bestPlot;
        _suggestedPlotDistMeters = bestDist;
        if (_plotController.text.trim().isEmpty) {
          _plotController.text = bestPlot!;
        }
      });
    } catch (_) {}
  }

  // ALGORITMA: Semakin kecil nilai akurasi (misal 3m), semakin besar bobotnya.
  // Data 3m jauh lebih dipercaya daripada data 15m.
  Position _calculateWeightedAverage(List<Position> positions) {
    if (positions.isEmpty) return positions.first;

    double sumLat = 0, sumLng = 0, sumWeight = 0;
    double bestAcc = 999.0;

    for (var p in positions) {
      if (p.accuracy < bestAcc) bestAcc = p.accuracy;

      // Rumus Bobot: 1 / kuadrat akurasi
      double weight = 1 / (p.accuracy * p.accuracy);
      
      sumLat += p.latitude * weight;
      sumLng += p.longitude * weight;
      sumWeight += weight;
    }

    return Position(
      latitude: sumLat / sumWeight,
      longitude: sumLng / sumWeight,
      accuracy: bestAcc, // Kita pakai akurasi terbaik yang pernah didapat sebagai patokan
      timestamp: DateTime.now(),
      altitude: positions.last.altitude,
      heading: positions.last.heading,
      speed: positions.last.speed,
      speedAccuracy: 0, 
      altitudeAccuracy: 0, 
      headingAccuracy: 0
    );
  }

  void _updateGpsStatus(Position pos) {
    setState(() {
      if (pos.accuracy <= 5.0) {
        _gpsStatusText = "SANGAT BAGUS (${pos.accuracy.toStringAsFixed(1)}m)";
        _gpsColor = Colors.green.shade700;
      } else if (pos.accuracy <= 10.0) {
        _gpsStatusText = "BAGUS (${pos.accuracy.toStringAsFixed(1)}m)";
        _gpsColor = Colors.green;
      } else if (pos.accuracy <= 15.0) {
        _gpsStatusText = "CUKUP (${pos.accuracy.toStringAsFixed(1)}m)";
        _gpsColor = Colors.orange;
      } else {
        _gpsStatusText = "LEMAH (${pos.accuracy.toStringAsFixed(1)}m)";
        _gpsColor = Colors.red;
      }
    });
  }

  // --- 3. FITUR KUNCI LOKASI ---
  void _toggleLock() {
    if (_isMonitoringMode) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Koordinat Plot Ukur Permanen (PUP) tidak dapat diubah.')),
      );
      return;
    }
    if (_finalPosition == null) return;
    setState(() {
      _isLocked = !_isLocked;
      if (!_isLocked) {
        // Jika buka kunci, reset buffer agar ambil data fresh untuk pohon berikutnya
        _positionBuffer.clear();
        _finalPosition = null;
        _gpsStatusText = "Mencari ulang...";
        _photoPath = null; // Reset foto juga jika lokasi direset
      }
    });
  }

  // --- 4. AMBIL FOTO (Fitur Penting: Watermark) ---
  Future<void> _takePhoto() async {
    // Validasi: Lokasi harus ada
    if (_finalPosition == null) {
      ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('Tunggu sinyal GPS...')));
      return;
    }

    // Kunci lokasi otomatis saat mau foto agar data konsisten
    if (!_isLocked && !_isMonitoringMode) setState(() => _isLocked = true);

    // Siapkan Info Watermark (hanya Lat, Long, Akurasi, Waktu)
    final DateTime now = DateTime.now();
    final String timeStr =
        '${now.day.toString().padLeft(2, '0')}/${now.month.toString().padLeft(2, '0')}/${now.year} '
        '${now.hour.toString().padLeft(2, '0')}:${now.minute.toString().padLeft(2, '0')}:${now.second.toString().padLeft(2, '0')}';
    String info = 'Lat: ${_finalPosition!.latitude.toStringAsFixed(6)}\n'
        'Long: ${_finalPosition!.longitude.toStringAsFixed(6)}\n'
        'Akurasi: ${_isMonitoringMode ? "PUP Tetap" : "${_finalPosition!.accuracy.toStringAsFixed(1)}m"}\n'
        'Waktu: $timeStr';

    String fileName = 'IMG_${now.millisecondsSinceEpoch}';

    // Panggil Service Foto (Stamping kompas kiri atas + koordinat/waktu/arah kanan bawah tanpa peta)
    String? path = await ImageService.pickImage(
        geotagInfo: info,
        customFileName: fileName,
        tempPath: 'unused', // Parameter pelengkap
        latitude: _finalPosition!.latitude,
        longitude: _finalPosition!.longitude,
        accuracy: _finalPosition!.accuracy,
        heading: _heading,
        timestamp: now,
    );

    if (path != null) {
      setState(() => _photoPath = path);
    }
  }

  // --- 5. SIMPAN DATA (Fitur Penting: Device ID & DB Save Timeseries) ---
  Future<void> _saveData() async {
    if (!_formKey.currentState!.validate()) return;
    
    if (_finalPosition == null) {
       ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('Lokasi belum terkunci!')));
       return;
    }

    if (_isMonitoringMode && _photoPath == null) {
      ScaffoldMessenger.of(context).showSnackBar(const SnackBar(
        content: Text('Silakan ambil foto kondisi pertumbuhan terbaru pohon!'),
        backgroundColor: Colors.orange,
      ));
      return;
    }
    
    // Warning jika akurasi masih di atas 15m (hanya untuk pohon baru)
    if (!_isMonitoringMode && _finalPosition!.accuracy > 15.0) {
      bool confirm = await showDialog(
        context: context, 
        builder: (c) => AlertDialog(
          title: const Text("Akurasi Rendah"),
          content: Text("Akurasi saat ini ${_finalPosition!.accuracy.toStringAsFixed(1)}m. Tetap simpan?"),
          actions: [
            TextButton(onPressed: () => Navigator.pop(c, false), child: const Text("Batal")),
            TextButton(onPressed: () => Navigator.pop(c, true), child: const Text("Ya, Simpan")),
          ],
        )
      ) ?? false;
      if (!confirm) return;
    }

    // Ambil Device ID (Penting untuk tracking user)
    String deviceId = "Unknown";
    try {
      AndroidDeviceInfo androidInfo = await DeviceInfoPlugin().androidInfo;
      deviceId = androidInfo.id;
    } catch (e) {
      print("Error getting device ID: $e");
    }

    final double? heightCm = double.tryParse(_heightController.text.trim().replaceAll(',', '.'));
    final double? diameterCm = double.tryParse(_diameterController.text.trim().replaceAll(',', '.'));
    final String officerName = _projectOfficerName;

    // Peringatan kualitas data time series (hanya mode monitoring, boleh dilanjutkan)
    if (_isMonitoringMode && _monitoringHistory.isNotEmpty) {
      final warnings = <String>[];
      final last = _monitoringHistory.first; // riwayat sudah urut terbaru
      final lastTime = DateTime.tryParse(last.timestamp);
      if (lastTime != null && DateTime.now().difference(lastTime).inHours < 24) {
        final who = last.officerName.isNotEmpty ? last.officerName : 'petugas lain';
        warnings.add('Pohon ini sudah diukur oleh $who kurang dari 24 jam lalu (${last.timestamp.split('T').first}).');
      }
      final prevHeights = _monitoringHistory.where((h) => h.heightCm != null).toList();
      if (heightCm != null && prevHeights.isNotEmpty && heightCm < prevHeights.first.heightCm! * 0.8) {
        warnings.add('Tinggi ${heightCm.toStringAsFixed(0)} cm turun lebih dari 20% dari pengukuran terakhir (${prevHeights.first.heightCm!.toStringAsFixed(0)} cm).');
      }
      final prevDiam = _monitoringHistory.where((h) => h.diameterCm != null).toList();
      if (diameterCm != null && prevDiam.isNotEmpty && diameterCm < prevDiam.first.diameterCm! * 0.8) {
        warnings.add('Diameter ${diameterCm.toStringAsFixed(1)} mm turun lebih dari 20% dari pengukuran terakhir (${prevDiam.first.diameterCm!.toStringAsFixed(1)} mm).');
      }
      if (warnings.isNotEmpty) {
        bool proceed = await showDialog<bool>(
          context: context,
          builder: (c) => AlertDialog(
            title: const Text('Periksa Kembali'),
            content: Text(warnings.join('\n\n')),
            actions: [
              TextButton(onPressed: () => Navigator.pop(c, false), child: const Text('Perbaiki')),
              TextButton(onPressed: () => Navigator.pop(c, true), child: const Text('Tetap Simpan')),
            ],
          ),
        ) ?? false;
        if (!proceed) return;
      }
    }

    final String activeMode = _isMonitoringMode
        ? (_activeMode == 'penilaian' ? 'penilaian' : 'pemantauan')
        : _activeMode;
    final String plotNum = _plotController.text.trim();
    final String subTypeVal = activeMode == 'pemantauan'
        ? (_isMonitoringMode ? 'Tanaman' : _pemantauanSubType)
        : (activeMode == 'penilaian' ? _penilaianPhase : '');
    final int? countQtyVal = (activeMode == 'pemantauan' &&
            !_isMonitoringMode &&
            (_pemantauanSubType == 'Regenerasi Alam' || _pemantauanSubType == 'Satwa'))
        ? int.tryParse(_countQtyController.text.trim())
        : null;

    final String finalItemType = (_itemType == 'Lainnya')
        ? _normalizeCustomItemType(_customItemTypeController.text)
        : (_itemType ?? '');

    // Buat Objek Geotag Baru (Record Timeseries baru, data lama tetap tersimpan)
    Geotag newGeotag = Geotag(
      projectId: widget.projectId,
      latitude: _finalPosition!.latitude,
      longitude: _finalPosition!.longitude,
      locationName: _selectedLocation ?? _lockedProjectLocation ?? '',
      timestamp: DateTime.now().toIso8601String(),
      itemType: finalItemType,
      condition: _isSatwaInput
          ? _satwaAge
          : (_isRegenInput ? _regenClass : _condition),
      details: _isSatwaInput
          ? 'Frekuensi: $_satwaFreq | Perjumpaan: $_satwaEncounter'
          : (_isRegenInput ? _regenTrait : _detailsController.text.trim()),
      photoPath: _photoPath ?? "",
      deviceId: deviceId,
      serverId: widget.serverId,
      qrToken: widget.qrToken,
      isSynced: false,
      heightCm: (_isSatwaInput || _isRegenInput) ? null : heightCm,
      diameterCm: (_isSatwaInput || _isRegenInput) ? null : diameterCm,
      officerName: officerName,
      activityMode: activeMode,
      plotNumber: plotNum,
      subType: subTypeVal,
      countQty: countQtyVal,
    );

    // Simpan ke SQLite (Menambahkan baris baru ke time-series tanpa menimpa data lama)
    await DatabaseHelper().insertGeotag(newGeotag);

    if (mounted) {
      final String successMsg = _isMonitoringMode
          ? '✓ Data Pemantauan PUP (Timeseries) Berhasil Disimpan!'
          : (widget.serverId != null
              ? '✓ Data Pohon & Pemantauan Pertama (Sesi #1) Berhasil Disimpan!'
              : (activeMode == 'pemantauan'
                  ? '✓ Data Pemantauan (Mode 2) Berhasil Disimpan!'
                  : (activeMode == 'penilaian'
                      ? '✓ Data Penilaian (Mode 3) Berhasil Disimpan!'
                      : '✓ Data Penanaman (Mode 1) Berhasil Disimpan!')));
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(
        content: Text(successMsg),
        backgroundColor: Colors.green,
      ));
      
      if (widget.serverId != null) {
        Navigator.pop(context, true); // Kembali jika dari mode QR Scan
      } else {
        // RESET FORM UNTUK INPUT BERIKUTNYA
        _detailsController.clear();
        _heightController.clear();
        _diameterController.clear();
        _countQtyController.clear();
        _customItemTypeController.clear();
        setState(() { 
          _photoPath = null; 
          _isLocked = false; // Buka kunci GPS
          _positionBuffer.clear(); // Reset buffer GPS
          _gpsStatusText = "Mencari titik baru...";
          // _selectedLocation, _itemType, _plotController JANGAN direset agar mempercepat input berulang dalam 1 plot
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    if (_isLoadingMeta) {
      return const Scaffold(
        body: Center(
          child: CircularProgressIndicator(color: Color(0xFF2E7D32)),
        ),
      );
    }

    return Scaffold(
      backgroundColor: const Color(0xFFF6F8F6),
      appBar: AppBar(
        title: Text(_isMonitoringMode
            ? 'Monitoring PUP #${widget.serverId}'
            : (_activeMode == 'pemantauan'
                ? 'Mode 2: Pemantauan Plot'
                : (_activeMode == 'penilaian'
                    ? 'Mode 3: Penilaian PE'
                    : 'Mode 1: Penanaman'))),
        backgroundColor: (_isMonitoringMode || _activeMode == 'pemantauan')
            ? const Color(0xFF00695C)
            : (_activeMode == 'penilaian' ? const Color(0xFF6A1B9A) : const Color(0xFF1B5E20)),
        foregroundColor: Colors.white,
      ),
      body: SingleChildScrollView(
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 16),
        child: Form(
          key: _formKey,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              // --- PILIHAN MODE KEGIATAN ---
              if (!_isMonitoringMode)
                Card(
                  margin: const EdgeInsets.only(bottom: 16),
                  child: Padding(
                    padding: const EdgeInsets.all(12),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        const Text(
                          'Mode Kegiatan Lapangan',
                          style: TextStyle(fontSize: 13, fontWeight: FontWeight.bold, color: Color(0xFF374151)),
                        ),
                        const SizedBox(height: 8),
                        Row(
                          children: [
                            Expanded(
                              child: ChoiceChip(
                                label: const Center(child: Text('1. Tanam', style: TextStyle(fontSize: 12))),
                                selected: _activeMode == 'penanaman',
                                selectedColor: const Color(0xFFDCFCE7),
                                onSelected: (_) => setState(() {
                                  _activeMode = 'penanaman';
                                  if (_itemType != null && !_currentSpeciesOptions.contains(_itemType)) {
                                    _itemType = null;
                                  }
                                }),
                              ),
                            ),
                            const SizedBox(width: 6),
                            Expanded(
                              child: ChoiceChip(
                                label: const Center(child: Text('2. Pantau', style: TextStyle(fontSize: 12))),
                                selected: _activeMode == 'pemantauan',
                                selectedColor: const Color(0xFFCCFBF1),
                                onSelected: (_) => setState(() {
                                  _activeMode = 'pemantauan';
                                  if (_itemType != null && !_currentSpeciesOptions.contains(_itemType)) {
                                    _itemType = null;
                                  }
                                }),
                              ),
                            ),
                            const SizedBox(width: 6),
                            Expanded(
                              child: ChoiceChip(
                                label: const Center(child: Text('3. Nilai', style: TextStyle(fontSize: 12))),
                                selected: _activeMode == 'penilaian',
                                selectedColor: const Color(0xFFF3E8FF),
                                onSelected: (_) => setState(() {
                                  _activeMode = 'penilaian';
                                  if (_itemType != null && !_currentSpeciesOptions.contains(_itemType)) {
                                    _itemType = null;
                                  }
                                }),
                              ),
                            ),
                          ],
                        ),
                      ],
                    ),
                  ),
                ),

              // --- BANNER PUP (Plot Ukur Permanen) / PEMANTAUAN PERTAMA ---
              if (_isMonitoringMode)
                Container(
                  margin: const EdgeInsets.only(bottom: 16),
                  padding: const EdgeInsets.all(14),
                  decoration: BoxDecoration(
                    color: const Color(0xFFE0F2F1),
                    borderRadius: BorderRadius.circular(16),
                    border: Border.all(color: const Color(0xFF80CBC4), width: 1.2),
                  ),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        children: [
                          const Icon(Icons.nature_people_rounded, color: Color(0xFF004D40), size: 22),
                          const SizedBox(width: 8),
                          Expanded(
                            child: Text(
                              "Plot Ukur Permanen (PUP) #${widget.serverId}",
                              style: const TextStyle(fontWeight: FontWeight.bold, color: Color(0xFF004D40), fontSize: 15),
                            ),
                          ),
                          Container(
                            padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
                            decoration: BoxDecoration(
                              color: const Color(0xFFB2DFDB),
                              borderRadius: BorderRadius.circular(12),
                            ),
                            child: Text(
                              "SESI #${(_monitoringHistory.isNotEmpty ? _monitoringHistory.length : 1) + 1}",
                              style: const TextStyle(fontSize: 10, fontWeight: FontWeight.bold, color: Color(0xFF004D40)),
                            ),
                          ),
                        ],
                      ),
                      const SizedBox(height: 6),
                      const Text(
                        "Pohon ini sudah terdaftar (Pemantauan #1 selesai). Koordinat, lokasi, dan jenis pohon terkunci. Silakan perbarui kondisi, ambil foto ulang pertumbuhan, dan tuliskan catatan berkala (Timeseries).",
                        style: TextStyle(fontSize: 12, color: Color(0xFF004D40), height: 1.35),
                      ),
                    ],
                  ),
                )
              else if (widget.serverId != null)
                Container(
                  margin: const EdgeInsets.only(bottom: 16),
                  padding: const EdgeInsets.all(14),
                  decoration: BoxDecoration(
                    color: const Color(0xFFECFDF5),
                    borderRadius: BorderRadius.circular(16),
                    border: Border.all(color: const Color(0xFF6EE7B7), width: 1.2),
                  ),
                  child: Row(
                    children: [
                      const Icon(Icons.qr_code_2_rounded, color: Color(0xFF047857), size: 26),
                      const SizedBox(width: 10),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              "QR Blanko #${widget.serverId} • Pemantauan Pertama (Sesi #1)",
                              style: const TextStyle(fontWeight: FontWeight.bold, color: Color(0xFF065F46), fontSize: 13.5),
                            ),
                            const SizedBox(height: 2),
                            const Text(
                              "Pengisian pertama QR Blanko ini otomatis tercatat sebagai Sesi Pemantauan #1 (Tanam Awal).",
                              style: TextStyle(fontSize: 11.5, color: Color(0xFF047857)),
                            ),
                          ],
                        ),
                      ),
                    ],
                  ),
                ),

              // --- PANEL LOKASI & KOORDINAT ---
              if (_isMonitoringMode)
                Card(
                  margin: const EdgeInsets.only(bottom: 16),
                  shape: RoundedRectangleBorder(
                    side: const BorderSide(color: Color(0xFF4DB6AC), width: 1.2),
                    borderRadius: BorderRadius.circular(16),
                  ),
                  child: Padding(
                    padding: const EdgeInsets.all(16),
                    child: Column(
                      children: [
                        Row(
                          children: [
                            const Icon(Icons.lock_rounded, color: Color(0xFF00796B), size: 20),
                            const SizedBox(width: 8),
                            const Text("Identitas Terkunci (PUP)", style: TextStyle(fontWeight: FontWeight.bold, color: Color(0xFF00796B), fontSize: 15)),
                            const Spacer(),
                            if (_existingGeotag != null)
                              Text(
                                "Didaftar: ${_existingGeotag!.timestamp.split('T').first}",
                                style: const TextStyle(fontSize: 11, color: Colors.grey, fontWeight: FontWeight.w500),
                              ),
                          ],
                        ),
                        const Divider(height: 20),
                        Row(
                          children: [
                            const Icon(Icons.place_rounded, size: 18, color: Color(0xFF546E7A)),
                            const SizedBox(width: 8),
                            const Text("Lokasi:", style: TextStyle(fontSize: 13, color: Color(0xFF6B7280))),
                            const SizedBox(width: 6),
                            Expanded(
                              child: Text(_selectedLocation ?? '-', style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 13, color: Color(0xFF1F2937))),
                            ),
                          ],
                        ),
                        const SizedBox(height: 10),
                        Row(
                          children: [
                            const Icon(Icons.forest_rounded, size: 18, color: Color(0xFF2E7D32)),
                            const SizedBox(width: 8),
                            const Text("Jenis Pohon:", style: TextStyle(fontSize: 13, color: Color(0xFF6B7280))),
                            const SizedBox(width: 6),
                            Expanded(
                              child: Text(_itemType ?? '-', style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 13, color: Color(0xFF1F2937))),
                            ),
                          ],
                        ),
                        const SizedBox(height: 10),
                        Row(
                          children: [
                            const Icon(Icons.my_location_rounded, size: 18, color: Color(0xFF00897B)),
                            const SizedBox(width: 8),
                            const Text("Koordinat:", style: TextStyle(fontSize: 13, color: Color(0xFF6B7280))),
                            const SizedBox(width: 6),
                            Expanded(
                              child: Text(
                                _finalPosition != null
                                    ? "${_finalPosition!.latitude.toStringAsFixed(6)}, ${_finalPosition!.longitude.toStringAsFixed(6)}"
                                    : "-",
                                style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 13, color: Color(0xFF1F2937)),
                              ),
                            ),
                          ],
                        ),
                      ],
                    ),
                  ),
                )
              else
                // --- PANEL GPS (Pohon Baru) ---
                Card(
                  margin: const EdgeInsets.only(bottom: 16),
                  color: _gpsColor.withOpacity(0.08),
                  shape: RoundedRectangleBorder(
                    side: BorderSide(color: _gpsColor, width: 1.5),
                    borderRadius: BorderRadius.circular(16),
                  ),
                  child: Padding(
                    padding: const EdgeInsets.all(16),
                    child: Row(
                      children: [
                        Container(
                          width: 48,
                          height: 48,
                          decoration: BoxDecoration(
                            color: _gpsColor.withOpacity(0.18),
                            shape: BoxShape.circle,
                          ),
                          child: Icon(Icons.satellite_alt_rounded, color: _gpsColor, size: 28),
                        ),
                        const SizedBox(width: 14),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(_gpsStatusText, style: TextStyle(fontWeight: FontWeight.bold, color: _gpsColor, fontSize: 15)),
                              const SizedBox(height: 3),
                              if (_finalPosition != null)
                                Text(
                                  "${_finalPosition!.latitude.toStringAsFixed(6)}, ${_finalPosition!.longitude.toStringAsFixed(6)}",
                                  style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: Color(0xFF1F2937)),
                                ),
                              Text("Sinyal Mentah: ${_currentRawAccuracy.toStringAsFixed(1)}m", style: const TextStyle(fontSize: 11, color: Color(0xFF6B7280))),
                            ],
                          ),
                        ),
                        // Tombol Kunci Manual
                        IconButton(
                          onPressed: _toggleLock,
                          icon: Icon(
                            _isLocked ? Icons.lock_rounded : Icons.lock_open_rounded,
                            color: _isLocked ? const Color(0xFF2E7D32) : Colors.grey.shade400,
                            size: 28,
                          ),
                          tooltip: _isLocked ? "Buka Kunci (Cari Ulang)" : "Kunci Posisi Ini",
                        )
                      ],
                    ),
                  ),
                ),

              // --- FORM INPUT DROPDOWN LOKASI & JENIS POHON (Hanya untuk Pohon Baru) ---
              if (!_isMonitoringMode) ...[
                Card(
                  margin: const EdgeInsets.only(bottom: 16),
                  child: Padding(
                    padding: const EdgeInsets.all(16),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        const Row(
                          children: [
                            Icon(Icons.nature_rounded, color: Color(0xFF2E7D32), size: 20),
                            SizedBox(width: 8),
                            Text('Spesimen & Wilayah', style: TextStyle(fontSize: 15, fontWeight: FontWeight.bold, color: Color(0xFF1F2937))),
                          ],
                        ),
                        const Divider(height: 20),
                        DropdownButtonFormField<String>(
                          value: _selectedLocation,
                          isExpanded: true,
                          decoration: InputDecoration(
                            labelText: _lockedProjectLocation != null
                                ? 'Lokasi Penanaman (Default Project #${widget.projectId})'
                                : 'Lokasi / Blok Penanaman',
                            prefixIcon: const Icon(
                              Icons.place_outlined,
                              color: Color(0xFF2E7D32),
                            ),
                            helperText: _lockedProjectLocation != null
                                ? 'Default sesuai Project #${widget.projectId} • Dapat disesuaikan dengan lokasi di Group Project'
                                : null,
                            helperStyle: const TextStyle(color: Color(0xFF2E7D32), fontWeight: FontWeight.w600, fontSize: 11),
                          ),
                          items: _locations.map((e) => DropdownMenuItem(value: e, child: Text(e))).toList(),
                          onChanged: (v) => setState(() => _selectedLocation = v),
                          validator: (v) => v == null ? 'Wajib diisi' : null,
                        ),
                        const SizedBox(height: 14),
                        if (_activeMode == 'pemantauan') ...[
                          const SizedBox(height: 14),
                          DropdownButtonFormField<String>(
                            value: _pemantauanSubType,
                            isExpanded: true,
                            decoration: const InputDecoration(
                              labelText: 'Objek Pemantauan (Sampling)',
                              prefixIcon: Icon(Icons.category_outlined, color: Color(0xFF00695C)),
                            ),
                            items: _pemantauanSubTypes.map((e) => DropdownMenuItem(value: e, child: Text(e))).toList(),
                            onChanged: (v) => setState(() {
                              if (v != null && v != _pemantauanSubType) {
                                _pemantauanSubType = v;
                                if (_itemType != null && !_currentSpeciesOptions.contains(_itemType)) {
                                  _itemType = null;
                                  _customItemTypeController.clear();
                                }
                              }
                            }),
                          ),
                        ],
                        const SizedBox(height: 14),
                        DropdownButtonFormField<String>(
                          value: _currentSpeciesOptions.contains(_itemType) ? _itemType : null,
                          isExpanded: true,
                          decoration: InputDecoration(
                            labelText: _activeMode == 'pemantauan' && _pemantauanSubType == 'Satwa'
                                ? 'Jenis / Spesies Satwa *'
                                : (_activeMode == 'pemantauan' && _pemantauanSubType == 'Regenerasi Alam'
                                    ? 'Jenis / Spesies Regenerasi Alam *'
                                    : 'Jenis Pohon *'),
                            prefixIcon: Icon(
                              _activeMode == 'pemantauan' && _pemantauanSubType == 'Satwa'
                                  ? Icons.pets_rounded
                                  : Icons.forest_outlined,
                              color: _activeMode == 'pemantauan' && _pemantauanSubType == 'Satwa'
                                  ? const Color(0xFF00695C)
                                  : const Color(0xFF2E7D32),
                            ),
                          ),
                          items: _currentSpeciesOptions
                              .map((e) => DropdownMenuItem(value: e, child: Text(e, overflow: TextOverflow.ellipsis)))
                              .toList(),
                          onChanged: (v) => setState(() {
                            _itemType = v;
                            if (v != 'Lainnya') {
                              _customItemTypeController.clear();
                            }
                          }),
                          validator: (v) => v == null ? 'Wajib diisi' : null,
                        ),
                        if (_itemType == 'Lainnya') ...[
                          const SizedBox(height: 12),
                          TextFormField(
                            controller: _customItemTypeController,
                            textCapitalization: TextCapitalization.words,
                            onChanged: (_) => setState(() {}),
                            decoration: InputDecoration(
                              labelText: _activeMode == 'pemantauan' && _pemantauanSubType == 'Satwa'
                                  ? 'Nama Satwa (Input Manual) *'
                                  : 'Nama Jenis / Spesies (Input Manual) *',
                              hintText: _activeMode == 'pemantauan' && _pemantauanSubType == 'Satwa'
                                  ? 'Contoh: Elang Brontok'
                                  : 'Contoh: Rasamala',
                              helperText: 'Format diarahkan otomatis: Kapital Tiap Kata (tanpa spasi ganda/angka saja)',
                              helperMaxLines: 2,
                              prefixIcon: const Icon(Icons.edit_note_rounded, color: Color(0xFFD97706)),
                            ),
                            validator: (v) {
                              final norm = _normalizeCustomItemType(v ?? '');
                              if (norm.isEmpty) return 'Sebutkan nama jenis / spesiesnya';
                              if (norm.length < 3) return 'Minimal 3 karakter';
                              if (norm.toLowerCase() == 'lainnya') return 'Isi nama spesifik, bukan "Lainnya"';
                              if (RegExp(r'^\d+$').hasMatch(norm)) return 'Tidak boleh hanya angka';
                              return null;
                            },
                          ),
                          if (_customItemTypeController.text.trim().isNotEmpty)
                            Padding(
                              padding: const EdgeInsets.only(top: 6, left: 4),
                              child: Text(
                                'Format tersimpan: ${_normalizeCustomItemType(_customItemTypeController.text)}',
                                style: const TextStyle(
                                  fontSize: 12,
                                  fontWeight: FontWeight.w600,
                                  color: Color(0xFF00695C),
                                ),
                              ),
                            ),
                        ],
                        if (_activeMode == 'pemantauan' || _activeMode == 'penilaian') ...[
                          const SizedBox(height: 14),
                          TextFormField(
                            controller: _plotController,
                            decoration: InputDecoration(
                              labelText: _activeMode == 'pemantauan'
                                  ? 'No. Plot / No. Jalur *'
                                  : 'No. Plot / No. Jalur Penilaian *',
                              hintText: 'Contoh: Jalur 01 / Plot A',
                              prefixIcon: const Icon(Icons.grid_view_rounded, color: Color(0xFF00695C)),
                            ),
                            validator: (v) => (v == null || v.trim().isEmpty)
                                ? 'No. Plot / Jalur wajib diisi untuk mode ini'
                                : null,
                          ),
                          if (_suggestedPlotName != null) ...[
                            const SizedBox(height: 6),
                            InkWell(
                              onTap: () => setState(() => _plotController.text = _suggestedPlotName!),
                              borderRadius: BorderRadius.circular(8),
                              child: Container(
                                padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
                                decoration: BoxDecoration(
                                  color: const Color(0xFFE0F2F1),
                                  borderRadius: BorderRadius.circular(8),
                                  border: Border.all(color: const Color(0xFF80CBC4)),
                                ),
                                child: Row(
                                  mainAxisSize: MainAxisSize.min,
                                  children: [
                                    const Icon(Icons.my_location_rounded, size: 14, color: Color(0xFF00695C)),
                                    const SizedBox(width: 6),
                                    Flexible(
                                      child: Text(
                                        'Plot terdekat (${_suggestedPlotDistMeters?.toStringAsFixed(1) ?? "0"} m): $_suggestedPlotName',
                                        style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: Color(0xFF00695C)),
                                      ),
                                    ),
                                  ],
                                ),
                              ),
                            ),
                          ],
                        ],
                        if (_activeMode == 'pemantauan' && (_pemantauanSubType == 'Regenerasi Alam' || _pemantauanSubType == 'Satwa')) ...[
                          const SizedBox(height: 14),
                          TextFormField(
                            controller: _countQtyController,
                            keyboardType: TextInputType.number,
                            decoration: const InputDecoration(
                              labelText: 'Jumlah / Frekuensi Individu',
                              hintText: 'Contoh: 5',
                              prefixIcon: Icon(Icons.numbers_rounded, color: Color(0xFF00695C)),
                            ),
                            validator: (v) {
                              final t = (v ?? '').trim();
                              if (t.isEmpty) return null;
                              final n = int.tryParse(t);
                              if (n == null || n < 0) return 'Angka tidak valid';
                              return null;
                            },
                          ),
                        ],
                        if (_activeMode == 'penilaian') ...[
                          const SizedBox(height: 14),
                          DropdownButtonFormField<String>(
                            value: _penilaianPhase,
                            isExpanded: true,
                            decoration: const InputDecoration(
                              labelText: 'Fase / Tahun Penilaian',
                              prefixIcon: Icon(Icons.event_available_outlined, color: Color(0xFF6A1B9A)),
                            ),
                            items: _penilaianPhases.map((e) => DropdownMenuItem(value: e, child: Text(e))).toList(),
                            onChanged: (v) => setState(() {
                              if (v != null) _penilaianPhase = v;
                            }),
                          ),
                        ],
                      ],
                    ),
                  ),
                ),
              ],

              // --- FORM KONDISI & CATATAN PERTUMBUHAN / UMUR SATWA ---
              Card(
                margin: const EdgeInsets.only(bottom: 16),
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        children: [
                          Icon(
                            _isSatwaInput ? Icons.pets_rounded : Icons.monitor_heart_outlined,
                            color: _isMonitoringMode ? const Color(0xFF00796B) : const Color(0xFF2E7D32),
                            size: 20,
                          ),
                          const SizedBox(width: 8),
                          Text(
                            _isSatwaInput
                                ? 'Detail Perjumpaan Satwa (Tally Sheet 3)'
                                : (_isRegenInput
                                    ? 'Klasifikasi Regenerasi Alam (Tally Sheet 2)'
                                    : (_isMonitoringMode ? 'Update Pertumbuhan & Catatan' : 'Ukuran, Kondisi & Catatan Pohon')),
                            style: const TextStyle(fontSize: 15, fontWeight: FontWeight.bold, color: Color(0xFF1F2937)),
                          ),
                        ],
                      ),
                      const SizedBox(height: 14),
                      if (_isSatwaInput) ...[
                        DropdownButtonFormField<String>(
                          value: _satwaAge,
                          isExpanded: true,
                          decoration: const InputDecoration(
                            labelText: 'Umur Satwa *',
                            prefixIcon: Icon(Icons.cake_outlined, color: Color(0xFF00695C)),
                          ),
                          items: _satwaAges.map((e) => DropdownMenuItem(value: e, child: Text(e))).toList(),
                          onChanged: (v) => setState(() {
                            if (v != null) _satwaAge = v;
                          }),
                          validator: (v) => v == null ? 'Wajib diisi' : null,
                        ),
                        const SizedBox(height: 12),
                        DropdownButtonFormField<String>(
                          value: _satwaFreq,
                          isExpanded: true,
                          decoration: const InputDecoration(
                            labelText: 'Frekuensi Kehadiran *',
                            prefixIcon: Icon(Icons.repeat_rounded, color: Color(0xFF00695C)),
                          ),
                          items: _satwaFreqs.map((e) => DropdownMenuItem(value: e, child: Text(e))).toList(),
                          onChanged: (v) => setState(() {
                            if (v != null) _satwaFreq = v;
                          }),
                          validator: (v) => v == null ? 'Wajib diisi' : null,
                        ),
                        const SizedBox(height: 12),
                        DropdownButtonFormField<String>(
                          value: _satwaEncounter,
                          isExpanded: true,
                          decoration: const InputDecoration(
                            labelText: 'Keterangan Perjumpaan *',
                            prefixIcon: Icon(Icons.visibility_outlined, color: Color(0xFF00695C)),
                          ),
                          items: _satwaEncounters.map((e) => DropdownMenuItem(value: e, child: Text(e))).toList(),
                          onChanged: (v) => setState(() {
                            if (v != null) _satwaEncounter = v;
                          }),
                          validator: (v) => v == null ? 'Wajib diisi' : null,
                        ),
                      ] else if (_isRegenInput) ...[
                        DropdownButtonFormField<String>(
                          value: _regenClass,
                          isExpanded: true,
                          decoration: const InputDecoration(
                            labelText: 'Klasifikasi Pertumbuhan *',
                            helperText: 'Semai (<1.5m) • Pancang (>=1.5m, D<10cm) • Tiang (D 10-20cm) • Pohon (D>20cm)',
                            helperMaxLines: 2,
                            prefixIcon: Icon(Icons.nature_people_outlined, color: Color(0xFF00695C)),
                          ),
                          items: _regenClasses.map((e) => DropdownMenuItem(value: e, child: Text(e))).toList(),
                          onChanged: (v) => setState(() {
                            if (v != null) _regenClass = v;
                          }),
                          validator: (v) => v == null ? 'Wajib diisi' : null,
                        ),
                        const SizedBox(height: 12),
                        DropdownButtonFormField<String>(
                          value: _regenTrait,
                          isExpanded: true,
                          decoration: const InputDecoration(
                            labelText: 'Keterangan Sifat Jenis *',
                            prefixIcon: Icon(Icons.label_outline_rounded, color: Color(0xFF00695C)),
                          ),
                          items: _regenTraits.map((e) => DropdownMenuItem(value: e, child: Text(e))).toList(),
                          onChanged: (v) => setState(() {
                            if (v != null) _regenTrait = v;
                          }),
                          validator: (v) => v == null ? 'Wajib diisi' : null,
                        ),
                      ] else ...[
                        Row(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Expanded(
                              child: TextFormField(
                                controller: _heightController,
                                keyboardType: const TextInputType.numberWithOptions(decimal: true),
                                decoration: InputDecoration(
                                  labelText: _isMonitoringMode ? 'Tinggi (cm) *' : 'Tinggi (cm)',
                                  prefixIcon: const Icon(Icons.height_rounded),
                                ),
                                validator: (v) {
                                  final t = (v ?? '').trim().replaceAll(',', '.');
                                  if (t.isEmpty) return _isMonitoringMode ? 'Wajib' : null;
                                  final n = double.tryParse(t);
                                  if (n == null || n <= 0 || n > 6000) return 'Tidak valid';
                                  return null;
                                },
                              ),
                            ),
                            const SizedBox(width: 10),
                            Expanded(
                              child: TextFormField(
                                controller: _diameterController,
                                keyboardType: const TextInputType.numberWithOptions(decimal: true),
                                decoration: InputDecoration(
                                  labelText: _isMonitoringMode ? 'Diameter (mm) *' : 'Diameter (mm)',
                                  prefixIcon: const Icon(Icons.straighten_rounded),
                                ),
                                validator: (v) {
                                  final t = (v ?? '').trim().replaceAll(',', '.');
                                  if (t.isEmpty) return _isMonitoringMode ? 'Wajib' : null;
                                  final n = double.tryParse(t);
                                  if (n == null || n <= 0 || n > 5000) return 'Tidak valid';
                                  return null;
                                },
                              ),
                            ),
                          ],
                        ),
                        const Divider(height: 20),
                        Row(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Expanded(
                              flex: 2,
                              child: DropdownButtonFormField<String>(
                                value: _condition,
                                decoration: InputDecoration(
                                  labelText: _isMonitoringMode ? 'Kondisi Terkini' : 'Kondisi',
                                ),
                                items: _conditions.map((e) => DropdownMenuItem(value: e, child: Text(e))).toList(),
                                onChanged: (v) => setState(() { if (v != null) _condition = v; }),
                              ),
                            ),
                            const SizedBox(width: 10),
                            Expanded(
                              flex: 3,
                              child: TextFormField(
                                controller: _detailsController,
                                decoration: InputDecoration(
                                  labelText: _isMonitoringMode ? 'Catatan Pertumbuhan' : 'Detail/Keterangan',
                                  hintText: _isMonitoringMode ? 'Opsional: daun kering, dimakan hama, dll' : 'Keterangan tambahan',
                                ),
                              ),
                            ),
                          ],
                        ),
                      ],
                    ],
                  ),
                ),
              ),

              // --- RIWAYAT PERTUMBUHAN TIMESERIES (Jika ada catatan sebelumnya) ---
              if (_isMonitoringMode && _monitoringHistory.isNotEmpty) ...[
                Container(
                  margin: const EdgeInsets.only(bottom: 16),
                  decoration: BoxDecoration(
                    color: const Color(0xFFE0F2F1),
                    borderRadius: BorderRadius.circular(16),
                    border: Border.all(color: const Color(0xFF80CBC4)),
                  ),
                  child: Theme(
                    data: Theme.of(context).copyWith(dividerColor: Colors.transparent),
                    child: ExpansionTile(
                      initiallyExpanded: false,
                      tilePadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 2),
                      leading: const Icon(Icons.history_rounded, color: Color(0xFF00796B)),
                      title: Text(
                        "Riwayat Pertumbuhan (${_monitoringHistory.length} Sesi)",
                        style: const TextStyle(fontSize: 14, fontWeight: FontWeight.bold, color: Color(0xFF004D40)),
                      ),
                      children: _monitoringHistory.asMap().entries.map((entry) {
                        final idx = entry.key;
                        final h = entry.value;
                        final sessionNo = _monitoringHistory.length - idx;
                        final sessionLabel = sessionNo == 1
                            ? 'Pemantauan #1 (Tanam Awal)'
                            : 'Pemantauan #$sessionNo';
                        final dateStr = h.timestamp.split('T').first;
                        Color condColor = h.condition.toLowerCase() == 'hidup'
                            ? const Color(0xFF16A34A)
                            : (h.condition.toLowerCase() == 'merana' ? const Color(0xFFD97706) : const Color(0xFFDC2626));
                        return Container(
                          margin: const EdgeInsets.symmetric(horizontal: 12, vertical: 4),
                          padding: const EdgeInsets.all(10),
                          decoration: BoxDecoration(
                            color: Colors.white,
                            borderRadius: BorderRadius.circular(10),
                            border: Border.all(color: const Color(0xFFB2DFDB)),
                          ),
                          child: Row(
                            children: [
                              CircleAvatar(
                                radius: 14,
                                backgroundColor: condColor.withOpacity(0.15),
                                child: Text(
                                  h.condition.isNotEmpty ? h.condition.substring(0, 1) : '-',
                                  style: TextStyle(fontSize: 12, fontWeight: FontWeight.bold, color: condColor),
                                ),
                              ),
                              const SizedBox(width: 10),
                              Expanded(
                                child: Column(
                                  crossAxisAlignment: CrossAxisAlignment.start,
                                  children: [
                                    Text("$sessionLabel • $dateStr • ${h.condition}${h.officerName.isNotEmpty ? ' • ${h.officerName}' : ''}", style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 13, color: Color(0xFF1F2937))),
                                    if (h.heightCm != null || h.diameterCm != null)
                                      Text(
                                        [
                                          if (h.heightCm != null) 'Tinggi ${h.heightCm!.toStringAsFixed(h.heightCm! % 1 == 0 ? 0 : 1)} cm',
                                          if (h.diameterCm != null) 'Diameter ${h.diameterCm!.toStringAsFixed(h.diameterCm! % 1 == 0 ? 0 : 1)} mm',
                                        ].join(' • '),
                                        style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: Color(0xFF00695C)),
                                      ),
                                    if (h.details.isNotEmpty)
                                      Text(h.details, style: const TextStyle(fontSize: 12, color: Color(0xFF4B5563))),
                                  ],
                                ),
                              ),
                            ],
                          ),
                        );
                      }).toList(),
                    ),
                  ),
                ),
              ],

              // --- FOTO WATERMARK SECTION (WITH LIVE THUMBNAIL PREVIEW) ---
              Card(
                margin: const EdgeInsets.only(bottom: 20),
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const Row(
                        children: [
                          Icon(Icons.photo_camera_rounded, color: Color(0xFF2E7D32), size: 20),
                          SizedBox(width: 8),
                          Text(
                            'Foto Ber-Watermark GPS',
                            style: TextStyle(fontSize: 15, fontWeight: FontWeight.bold, color: Color(0xFF1F2937)),
                          ),
                        ],
                      ),
                      const Divider(height: 20),
                      if (_photoPath != null && File(_photoPath!).existsSync()) ...[
                        ClipRRect(
                          borderRadius: BorderRadius.circular(12),
                          child: Stack(
                            alignment: Alignment.bottomLeft,
                            children: [
                              Image.file(
                                File(_photoPath!),
                                width: double.infinity,
                                height: 190,
                                fit: BoxFit.cover,
                              ),
                              Container(
                                width: double.infinity,
                                padding: const EdgeInsets.all(8),
                                color: Colors.black.withOpacity(0.65),
                                child: Text(
                                  '✓ Watermark GPS otomatis tercantum pada foto',
                                  style: const TextStyle(color: Colors.white, fontSize: 11, fontWeight: FontWeight.w500),
                                ),
                              ),
                            ],
                          ),
                        ),
                        const SizedBox(height: 12),
                      ],
                      SizedBox(
                        width: double.infinity,
                        height: 48,
                        child: OutlinedButton.icon(
                          onPressed: _finalPosition == null ? null : _takePhoto,
                          icon: Icon(
                            _photoPath == null ? Icons.camera_alt_rounded : Icons.refresh_rounded,
                            color: _isMonitoringMode ? const Color(0xFF00796B) : const Color(0xFF2E7D32),
                          ),
                          label: Text(
                            _photoPath == null
                                ? (_isMonitoringMode ? 'Ambil Foto Pertumbuhan' : 'Ambil Foto Geotag')
                                : 'Ambil Ulang Foto',
                            style: TextStyle(
                              color: _isMonitoringMode ? const Color(0xFF00796B) : const Color(0xFF2E7D32),
                              fontWeight: FontWeight.bold,
                            ),
                          ),
                          style: OutlinedButton.styleFrom(
                            side: BorderSide(
                              color: _isMonitoringMode ? const Color(0xFF00796B) : const Color(0xFF2E7D32),
                              width: 1.5,
                            ),
                            shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                          ),
                        ),
                      ),
                    ],
                  ),
                ),
              ),

              // --- TOMBOL SIMPAN ---
              SizedBox(
                height: 52,
                child: ElevatedButton.icon(
                  onPressed: (_finalPosition != null) ? _saveData : null,
                  icon: const Icon(Icons.check_circle_rounded),
                  label: Text(
                    _isMonitoringMode ? 'SIMPAN PEMANTAUAN (TIMESERIES)' : 'SIMPAN DATA GEOTAG',
                    style: const TextStyle(fontSize: 15, fontWeight: FontWeight.bold, letterSpacing: 0.3),
                  ),
                  style: ElevatedButton.styleFrom(
                    backgroundColor: _isMonitoringMode ? const Color(0xFF00695C) : const Color(0xFF2E7D32),
                    foregroundColor: Colors.white,
                    shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                    elevation: 2,
                  ),
                ),
              ),
              const SizedBox(height: 16),
            ],
          ),
        ),
      ),
    );
  }
}