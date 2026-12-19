import 'dart:io';
import 'package:flutter/material.dart';
import 'dart:async';
import 'package:geolocator/geolocator.dart';
import '../models/geotag.dart';
import '../database/database_helper.dart';
import 'field_data_screen.dart';
import 'geotag_detail_screen.dart';
import '../services/location_service.dart';
import '../services/sync_service.dart';
import '../models/project.dart';
import 'qr_scanner_screen.dart';

class GeotagListScreen extends StatefulWidget {
  const GeotagListScreen({super.key});

  @override
  State<GeotagListScreen> createState() => _GeotagListScreenState();
}

class _GeotagListScreenState extends State<GeotagListScreen> {
  List<Geotag> _geotags = [];
  bool _isLoading = true;
  String _currentAccuracy = '--';
  String _currentLocationText = '--';
  Timer? _locationTimer;
  Timer? _autoSyncTimer;
  Project? _activeProject; // <-- STATE BARU UNTUK MENYIMPAN PROJECT AKTIF
  bool _isSyncingQueue = false;
  String _syncQueueStatus = '';
  double _syncQueueProgress = 0.0;
  String _selectedModeFilter = 'all'; // 'all' | 'penanaman' | 'pemantauan' | 'penilaian'

  @override
  void initState() {
    super.initState();
    // Memastikan project dimuat sebelum memuat geotags
    _loadActiveProject().then((_) { 
      _loadGeotags();
    });
    _startLocationTracking();
    _startAutoSyncWatcher();
  }
  
  // METHOD BARU: Load Active Project ID
  Future<void> _loadActiveProject() async {
    DatabaseHelper dbHelper = DatabaseHelper();
    List<Project> projects = await dbHelper.getProjects();
    if (mounted) {
      setState(() {
        // Asumsi proyek pertama adalah proyek aktif yang sedang dikerjakan
        _activeProject = projects.isNotEmpty ? projects.first : null;
      });
    }
  }

  @override
  void dispose() {
    LocationService.stopContinuousTracking();
    _locationTimer?.cancel();
    _autoSyncTimer?.cancel();
    super.dispose();
  }

  void _startAutoSyncWatcher() {
    // Cek antrean belum tersinkron setiap 30 detik; otomatis kirim saat sinyal kembali
    _autoSyncTimer = Timer.periodic(const Duration(seconds: 30), (_) {
      final hasUnsynced = _geotags.any((g) => !g.isSynced);
      if (hasUnsynced && !_isSyncingQueue && !SyncService.isSyncRunning) {
        _runQueueSync(silent: true);
      }
    });
  }

  Future<void> _runQueueSync({bool silent = false}) async {
    if (_isSyncingQueue || SyncService.isSyncRunning) return;
    final unsyncedCount = _geotags.where((g) => !g.isSynced).length;
    if (unsyncedCount == 0) return;

    final syncService = SyncService();
    final online = await syncService.testConnection();
    if (!online) {
      if (!silent && mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text('Belum ada sinyal internet. Data aman di antrean lokal & akan terkirim otomatis saat sinyal stabil.'),
            backgroundColor: Colors.orange,
          ),
        );
      }
      return;
    }

    if (!mounted) return;
    setState(() {
      _isSyncingQueue = true;
      _syncQueueProgress = 0.0;
      _syncQueueStatus = 'Menyiapkan sinkronisasi $unsyncedCount data...';
    });

    try {
      final res = await syncService.syncGeotags(
        onProgress: (done, total, msg) {
          if (!mounted) return;
          setState(() {
            _syncQueueProgress = total > 0 ? (done / total).clamp(0.0, 1.0) : 0.0;
            _syncQueueStatus = msg;
          });
        },
      );

      if (!mounted) return;
      final int synced = (res['synced'] as int?) ?? 0;
      if (synced > 0) {
        await _loadGeotags(triggerAutoSync: false);
      }

      if (mounted && (!silent || synced > 0)) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(res['message']?.toString() ?? 'Sinkronisasi selesai'),
            backgroundColor: res['success'] == true ? const Color(0xFF2E7D32) : Colors.orange.shade800,
          ),
        );
      }
    } finally {
      if (mounted) {
        setState(() {
          _isSyncingQueue = false;
          _syncQueueStatus = '';
        });
      }
    }
  }

  void _startLocationTracking() {
    _locationTimer = Timer.periodic(const Duration(seconds: 2), (timer) async {
      try {
        Position position = await LocationService.getCurrentPosition();
        if (mounted) {
          setState(() {
            _currentAccuracy = '${position.accuracy.toStringAsFixed(1)} m';
            _currentLocationText = '${position.latitude.toStringAsFixed(6)}, ${position.longitude.toStringAsFixed(6)}';
          });
        }
      } catch (e) {
        if (mounted) {
          setState(() {
            _currentAccuracy = 'Error';
            _currentLocationText = 'Error';
          });
        }
      }
    });
  }

  Future<void> _loadGeotags({bool triggerAutoSync = true}) async {
    setState(() {
      _isLoading = true;
    });

    try {
      DatabaseHelper dbHelper = DatabaseHelper();
      
      if (_activeProject != null) {
        // MENGAMBIL HANYA GEOTAG DARI PROYEK YANG AKTIF
        _geotags = await dbHelper.getGeotagsByProject(_activeProject!.projectId);
      } else {
        // Fallback: Jika tidak ada proyek aktif, tampilkan pesan kosong
        _geotags = []; 
      }
      
    } catch (e) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text('Error memuat data: $e')),
      );
    } finally {
      if (mounted) {
        setState(() {
          _isLoading = false;
        });
      }
      if (triggerAutoSync && _geotags.any((g) => !g.isSynced)) {
        _runQueueSync(silent: true);
      }
    }
  }

  Future<void> _deleteGeotag(int id) async {
    // ... (Logika delete tetap sama)
    try {
      DatabaseHelper dbHelper = DatabaseHelper();
      await dbHelper.deleteGeotag(id);
      await _loadGeotags(); // Reload the list
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Data berhasil dihapus')),
      );
    } catch (e) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text('Error menghapus data: $e')),
      );
    }
  }

  void _showDeleteDialog(int id) {
    // ... (Logika dialog tetap sama)
    showDialog(
      context: context,
      builder: (BuildContext context) {
        return AlertDialog(
          title: const Text('Konfirmasi Hapus'),
          content: const Text('Apakah Anda yakin ingin menghapus data ini?'),
          actions: [
            TextButton(
              onPressed: () => Navigator.of(context).pop(),
              child: const Text('Batal'),
            ),
            TextButton(
              onPressed: () {
                Navigator.of(context).pop();
                _deleteGeotag(id);
              },
              style: TextButton.styleFrom(foregroundColor: Colors.red),
              child: const Text('Hapus'),
            ),
          ],
        );
      },
    );
  }

  @override
  Widget build(BuildContext context) {
    String projectTitle = _activeProject != null 
        ? 'Data Proyek #${_activeProject!.projectId}' 
        : (_isLoading ? 'Memuat Data...' : 'Tidak Ada Proyek Aktif');

    // Evaluasi warna akurasi GPS
    Color gpsStatusColor = Colors.grey;
    String gpsLabel = 'Menunggu';
    if (_currentAccuracy != '--' && _currentAccuracy != 'Error') {
      double? acc = double.tryParse(_currentAccuracy.replaceAll(' m', ''));
      if (acc != null) {
        if (acc <= 5.0) {
          gpsStatusColor = const Color(0xFF1B5E20);
          gpsLabel = 'Sangat Bagus';
        } else if (acc <= 15.0) {
          gpsStatusColor = const Color(0xFFD97706);
          gpsLabel = 'Cukup';
        } else {
          gpsStatusColor = const Color(0xFFDC2626);
          gpsLabel = 'Lemah';
        }
      }
    }

    return Scaffold(
      appBar: AppBar(
        title: Text(projectTitle),
        actions: [
          IconButton(
            icon: const Icon(Icons.qr_code_scanner_rounded),
            onPressed: _openQrScanner,
            tooltip: 'Scan QR Blanko',
          ),
          IconButton(
            icon: const Icon(Icons.refresh_rounded),
            onPressed: _loadGeotags,
            tooltip: 'Refresh',
          ),
        ],
        bottom: PreferredSize(
          preferredSize: const Size.fromHeight(56),
          child: Container(
            padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
            decoration: const BoxDecoration(
              color: Colors.white,
              border: Border(bottom: BorderSide(color: Color(0xFFE5E7EB))),
            ),
            child: Row(
              children: [
                Container(
                  width: 36,
                  height: 36,
                  decoration: BoxDecoration(
                    color: gpsStatusColor.withOpacity(0.12),
                    shape: BoxShape.circle,
                  ),
                  child: Icon(Icons.satellite_alt_rounded, color: gpsStatusColor, size: 20),
                ),
                const SizedBox(width: 10),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    mainAxisAlignment: MainAxisAlignment.center,
                    children: [
                      Row(
                        children: [
                          Text(
                            'GPS: $_currentLocationText',
                            style: const TextStyle(
                              fontSize: 12,
                              fontWeight: FontWeight.w600,
                              color: Color(0xFF1F2937),
                            ),
                            overflow: TextOverflow.ellipsis,
                          ),
                        ],
                      ),
                      const SizedBox(height: 2),
                      Row(
                        children: [
                          Container(
                            width: 6,
                            height: 6,
                            decoration: BoxDecoration(
                              shape: BoxShape.circle,
                              color: gpsStatusColor,
                            ),
                          ),
                          const SizedBox(width: 5),
                          Text(
                            'Akurasi: $_currentAccuracy ($gpsLabel)',
                            style: TextStyle(
                              fontSize: 11,
                              fontWeight: FontWeight.w500,
                              color: gpsStatusColor,
                            ),
                          ),
                        ],
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
      body: _isLoading
          ? const Center(
              child: CircularProgressIndicator(color: Color(0xFF2E7D32)),
            )
          : _geotags.isEmpty
              ? Center(
                  child: SingleChildScrollView(
                    padding: const EdgeInsets.all(32),
                    child: Column(
                      mainAxisAlignment: MainAxisAlignment.center,
                      children: [
                        Container(
                          width: 88,
                          height: 88,
                          decoration: BoxDecoration(
                            shape: BoxShape.circle,
                            color: const Color(0xFFE8F5E9),
                            border: Border.all(color: const Color(0xFFC8E6C9), width: 2),
                          ),
                          child: const Icon(Icons.forest_outlined, size: 48, color: Color(0xFF2E7D32)),
                        ),
                        const SizedBox(height: 18),
                        Text(
                          _activeProject == null
                              ? 'Tidak Ada Proyek Aktif'
                              : 'Belum Ada Data Geotag',
                          style: const TextStyle(
                            fontSize: 18,
                            fontWeight: FontWeight.bold,
                            color: Color(0xFF1F2937),
                          ),
                        ),
                        const SizedBox(height: 8),
                        Text(
                          _activeProject == null
                              ? 'Silakan mulai atau buat proyek baru terlebih dahulu.'
                              : 'Proyek #${_activeProject!.projectId} belum memiliki data bibit/pohon yang tersimpan.',
                          textAlign: TextAlign.center,
                          style: TextStyle(fontSize: 13, color: Colors.grey.shade600, height: 1.4),
                        ),
                        const SizedBox(height: 24),
                        if (_activeProject != null)
                          ElevatedButton.icon(
                            onPressed: _showInputOptions,
                            style: ElevatedButton.styleFrom(
                              backgroundColor: const Color(0xFF2E7D32),
                              foregroundColor: Colors.white,
                              shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                            ),
                            icon: const Icon(Icons.add_rounded),
                            label: const Text('Tambah Data Baru'),
                          ),
                      ],
                    ),
                  ),
                )
              : Column(
                  children: [
                    if (_isSyncingQueue || _geotags.any((g) => !g.isSynced))
                      Container(
                        width: double.infinity,
                        margin: const EdgeInsets.fromLTRB(14, 10, 14, 2),
                        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                        decoration: BoxDecoration(
                          color: _isSyncingQueue ? const Color(0xFFEFF6FF) : const Color(0xFFFFFBEB),
                          borderRadius: BorderRadius.circular(12),
                          border: Border.all(
                            color: _isSyncingQueue ? const Color(0xFFBFDBFE) : const Color(0xFFFDE68A),
                          ),
                        ),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Row(
                              children: [
                                if (_isSyncingQueue)
                                  const SizedBox(
                                    width: 16,
                                    height: 16,
                                    child: CircularProgressIndicator(strokeWidth: 2, color: Color(0xFF1D4ED8)),
                                  )
                                else
                                  const Icon(Icons.cloud_upload_outlined, size: 18, color: Color(0xFFB45309)),
                                const SizedBox(width: 10),
                                Expanded(
                                  child: Text(
                                    _isSyncingQueue
                                        ? (_syncQueueStatus.isNotEmpty ? _syncQueueStatus : 'Menyinkronkan antrean...')
                                        : '${_geotags.where((g) => !g.isSynced).length} data pohon di antrean (Auto-Sync saat ada sinyal)',
                                    style: TextStyle(
                                      fontSize: 12,
                                      fontWeight: FontWeight.w600,
                                      color: _isSyncingQueue ? const Color(0xFF1E40AF) : const Color(0xFF92400E),
                                    ),
                                  ),
                                ),
                                if (!_isSyncingQueue)
                                  TextButton.icon(
                                    onPressed: () => _runQueueSync(silent: false),
                                    style: TextButton.styleFrom(
                                      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                                      minimumSize: Size.zero,
                                      tapTargetSize: MaterialTapTargetSize.shrinkWrap,
                                      foregroundColor: const Color(0xFF1B5E20),
                                    ),
                                    icon: const Icon(Icons.sync_rounded, size: 15),
                                    label: const Text(
                                      'Kirim',
                                      style: TextStyle(fontSize: 12, fontWeight: FontWeight.bold),
                                    ),
                                  ),
                              ],
                            ),
                            if (_isSyncingQueue) ...[
                              const SizedBox(height: 6),
                              ClipRRect(
                                borderRadius: BorderRadius.circular(4),
                                child: LinearProgressIndicator(
                                  value: _syncQueueProgress > 0 ? _syncQueueProgress : null,
                                  minHeight: 5,
                                  color: const Color(0xFF2563EB),
                                  backgroundColor: const Color(0xFFDBEAFE),
                                ),
                              ),
                            ],
                          ],
                        ),
                      ),
                      // Filter Mode (Semua / Penanaman / Pemantauan / Penilaian)
                      Padding(
                        padding: const EdgeInsets.fromLTRB(12, 8, 12, 2),
                        child: SingleChildScrollView(
                          scrollDirection: Axis.horizontal,
                          child: Row(
                            children: [
                              for (final m in const [
                                ['all', 'Semua'],
                                ['penanaman', '1. Penanaman'],
                                ['pemantauan', '2. Pemantauan'],
                                ['penilaian', '3. Penilaian'],
                              ])
                                Padding(
                                  padding: const EdgeInsets.only(right: 8),
                                  child: ChoiceChip(
                                    label: Text(m[1], style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600)),
                                    selected: _selectedModeFilter == m[0],
                                    selectedColor: m[0] == 'pemantauan'
                                        ? const Color(0xFFF3E5F5)
                                        : (m[0] == 'penilaian' ? const Color(0xFFFEF3C7) : const Color(0xFFE8F5E9)),
                                    onSelected: (_) => setState(() => _selectedModeFilter = m[0]),
                                  ),
                                ),
                            ],
                          ),
                        ),
                      ),
                    Expanded(
                      child: Builder(
                        builder: (context) {
                          final visibleGeotags = _selectedModeFilter == 'all'
                              ? _geotags
                              : _geotags.where((g) => g.activityMode == _selectedModeFilter).toList();
                          if (visibleGeotags.isEmpty) {
                            return const Center(
                              child: Text('Belum ada data pada mode ini.', style: TextStyle(color: Colors.grey)),
                            );
                          }
                          return ListView.builder(
                            padding: const EdgeInsets.symmetric(vertical: 10),
                            itemCount: visibleGeotags.length,
                            itemBuilder: (context, index) {
                              final geotag = visibleGeotags[index];

                    // Tentukan warna kondisi
                    Color condBg = const Color(0xFFE8F5E9);
                    Color condText = const Color(0xFF1B5E20);
                    if (geotag.condition.toLowerCase() == 'merana') {
                      condBg = const Color(0xFFFEF3C7);
                      condText = const Color(0xFFB45309);
                    } else if (geotag.condition.toLowerCase() == 'mati') {
                      condBg = const Color(0xFFFEE2E2);
                      condText = const Color(0xFFB91C1C);
                    }

                    // Format tanggal
                    String formattedDate = '';
                    try {
                      final dt = DateTime.parse(geotag.timestamp).toLocal();
                      formattedDate = '${dt.day}/${dt.month}/${dt.year} ${dt.hour}:${dt.minute.toString().padLeft(2, '0')}';
                    } catch (_) {
                      formattedDate = geotag.timestamp;
                    }

                    // Check photo file
                    bool hasPhoto = geotag.photoPath.isNotEmpty && File(geotag.photoPath).existsSync();

                    return Card(
                      child: InkWell(
                        borderRadius: BorderRadius.circular(16),
                        onTap: () {
                          Navigator.push(
                            context,
                            MaterialPageRoute(
                              builder: (_) => GeotagDetailScreen(geotag: geotag),
                            ),
                          );
                        },
                        child: Padding(
                          padding: const EdgeInsets.all(14),
                          child: Row(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              // Left: Thumbnail Photo / Avatar (Klik untuk pop-up foto)
                              GestureDetector(
                                onTap: hasPhoto ? () => _showPhotoPopup(geotag, formattedDate) : null,
                                child: Stack(
                                  children: [
                                    ClipRRect(
                                      borderRadius: BorderRadius.circular(12),
                                      child: hasPhoto
                                          ? Image.file(
                                              File(geotag.photoPath),
                                              width: 68,
                                              height: 68,
                                              cacheWidth: 160,
                                              fit: BoxFit.cover,
                                              errorBuilder: (_, __, ___) => _buildAvatarFallback(index, geotag),
                                            )
                                          : _buildAvatarFallback(index, geotag),
                                    ),
                                    if (hasPhoto)
                                      Positioned(
                                        right: 4,
                                        bottom: 4,
                                        child: Container(
                                          padding: const EdgeInsets.all(3),
                                          decoration: BoxDecoration(
                                            color: Colors.black54,
                                            borderRadius: BorderRadius.circular(6),
                                          ),
                                          child: const Icon(Icons.zoom_in_rounded, color: Colors.white, size: 13),
                                        ),
                                      ),
                                  ],
                                ),
                              ),
                              const SizedBox(width: 14),

                              // Center Info
                              Expanded(
                                child: Column(
                                  crossAxisAlignment: CrossAxisAlignment.start,
                                  children: [
                                    // Row Title + Tag
                                    Row(
                                      children: [
                                        Expanded(
                                          child: Text(
                                            geotag.itemType.isNotEmpty ? geotag.itemType : 'Tanaman Tanpa Nama',
                                            style: const TextStyle(
                                              fontWeight: FontWeight.bold,
                                              fontSize: 15,
                                              color: Color(0xFF111827),
                                            ),
                                            overflow: TextOverflow.ellipsis,
                                          ),
                                        ),
                                        Text(
                                          '#${index + 1}',
                                          style: TextStyle(
                                            fontSize: 12,
                                            fontWeight: FontWeight.bold,
                                            color: Colors.grey.shade500,
                                          ),
                                        ),
                                      ],
                                    ),
                                    const SizedBox(height: 6),

                                    // Row Badges (Mode + Plot + Kondisi + Sync)
                                    Wrap(
                                      spacing: 6,
                                      runSpacing: 4,
                                      children: [
                                        // Mode Badge
                                        Container(
                                          padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2.5),
                                          decoration: BoxDecoration(
                                            color: geotag.activityMode == 'pemantauan'
                                                ? const Color(0xFFF3E5F5)
                                                : (geotag.activityMode == 'penilaian'
                                                    ? const Color(0xFFFEF3C7)
                                                    : const Color(0xFFE8F5E9)),
                                            borderRadius: BorderRadius.circular(6),
                                          ),
                                          child: Text(
                                            geotag.activityMode == 'pemantauan'
                                                ? 'Pemantauan'
                                                : (geotag.activityMode == 'penilaian' ? 'Penilaian' : 'Penanaman'),
                                            style: TextStyle(
                                              fontSize: 10.5,
                                              fontWeight: FontWeight.bold,
                                              color: geotag.activityMode == 'pemantauan'
                                                  ? const Color(0xFF6A1B9A)
                                                  : (geotag.activityMode == 'penilaian'
                                                      ? const Color(0xFFB45309)
                                                      : const Color(0xFF2E7D32)),
                                            ),
                                          ),
                                        ),
                                        if (geotag.plotNumber.isNotEmpty)
                                          Container(
                                            padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2.5),
                                            decoration: BoxDecoration(
                                              color: const Color(0xFFE0F2FE),
                                              borderRadius: BorderRadius.circular(6),
                                            ),
                                            child: Text(
                                              'Plot ${geotag.plotNumber}',
                                              style: const TextStyle(
                                                fontSize: 10.5,
                                                fontWeight: FontWeight.bold,
                                                color: Color(0xFF0369A1),
                                              ),
                                            ),
                                          ),
                                        // Condition Badge
                                        Container(
                                          padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2.5),
                                          decoration: BoxDecoration(
                                            color: condBg,
                                            borderRadius: BorderRadius.circular(6),
                                          ),
                                          child: Text(
                                            geotag.condition.isNotEmpty ? geotag.condition : 'Hidup',
                                            style: TextStyle(
                                              fontSize: 11,
                                              fontWeight: FontWeight.bold,
                                              color: condText,
                                            ),
                                          ),
                                        ),
                                        // Sync Status Badge
                                        Container(
                                          padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2.5),
                                          decoration: BoxDecoration(
                                            color: geotag.isSynced ? const Color(0xFFE8F5E9) : const Color(0xFFFFF7ED),
                                            borderRadius: BorderRadius.circular(6),
                                          ),
                                          child: Row(
                                            mainAxisSize: MainAxisSize.min,
                                            children: [
                                              Icon(
                                                geotag.isSynced ? Icons.cloud_done_rounded : Icons.cloud_upload_outlined,
                                                size: 12,
                                                color: geotag.isSynced ? const Color(0xFF2E7D32) : const Color(0xFFEA580C),
                                              ),
                                              const SizedBox(width: 4),
                                              Text(
                                                geotag.isSynced ? 'Synced' : 'Lokal',
                                                style: TextStyle(
                                                  fontSize: 10,
                                                  fontWeight: FontWeight.bold,
                                                  color: geotag.isSynced ? const Color(0xFF2E7D32) : const Color(0xFFEA580C),
                                                ),
                                              ),
                                            ],
                                          ),
                                        ),
                                      ],
                                    ),
                                    const SizedBox(height: 6),

                                    // Location Name
                                    if (geotag.locationName.isNotEmpty)
                                      Row(
                                        children: [
                                          const Icon(Icons.place_outlined, size: 13, color: Color(0xFF6B7280)),
                                          const SizedBox(width: 4),
                                          Expanded(
                                            child: Text(
                                              geotag.locationName,
                                              style: const TextStyle(fontSize: 12, color: Color(0xFF4B5563)),
                                              overflow: TextOverflow.ellipsis,
                                            ),
                                          ),
                                        ],
                                      ),

                                    // Date
                                    Row(
                                      children: [
                                        const Icon(Icons.schedule_rounded, size: 13, color: Color(0xFF9CA3AF)),
                                        const SizedBox(width: 4),
                                        Text(
                                          formattedDate,
                                          style: const TextStyle(fontSize: 11, color: Color(0xFF9CA3AF)),
                                        ),
                                      ],
                                    ),
                                  ],
                                ),
                              ),

                              // Trailing Menu
                              PopupMenuButton<String>(
                                padding: EdgeInsets.zero,
                                icon: const Icon(Icons.more_vert_rounded, color: Color(0xFF9CA3AF)),
                                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                                onSelected: (value) {
                                  if (value == 'delete') {
                                    _showDeleteDialog(geotag.id!);
                                  }
                                },
                                itemBuilder: (BuildContext context) => [
                                  const PopupMenuItem<String>(
                                    value: 'delete',
                                    child: Row(
                                      children: [
                                        Icon(Icons.delete_outline_rounded, color: Colors.red, size: 20),
                                        SizedBox(width: 10),
                                        Text('Hapus Data', style: TextStyle(color: Colors.red, fontWeight: FontWeight.w500)),
                                      ],
                                    ),
                                  ),
                                ],
                              ),
                            ],
                          ),
                        ),
                      ),
                    );
                        },
                      );
                    },
                  ),
                ),
                  ],
                ),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: _showInputOptions,
        backgroundColor: const Color(0xFF2E7D32),
        foregroundColor: Colors.white,
        elevation: 3,
        tooltip: 'Tambah Data Baru',
        icon: const Icon(Icons.add_rounded),
        label: const Text('Tambah Data', style: TextStyle(fontWeight: FontWeight.bold)),
      ),
    );
  }

  void _showPhotoPopup(Geotag geotag, String formattedDate) {
    showDialog(
      context: context,
      builder: (ctx) {
        return Dialog(
          backgroundColor: Colors.black,
          insetPadding: const EdgeInsets.all(16),
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 12, 8, 8),
                child: Row(
                  children: [
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            geotag.itemType.isNotEmpty ? geotag.itemType : 'Foto Geotag',
                            style: const TextStyle(color: Colors.white, fontWeight: FontWeight.bold, fontSize: 15),
                            overflow: TextOverflow.ellipsis,
                          ),
                          Text(
                            '${geotag.plotNumber.isNotEmpty ? "Plot ${geotag.plotNumber} • " : ""}$formattedDate',
                            style: const TextStyle(color: Colors.white70, fontSize: 12),
                          ),
                        ],
                      ),
                    ),
                    IconButton(
                      icon: const Icon(Icons.close_rounded, color: Colors.white),
                      onPressed: () => Navigator.pop(ctx),
                    ),
                  ],
                ),
              ),
              ConstrainedBox(
                constraints: BoxConstraints(maxHeight: MediaQuery.of(ctx).size.height * 0.65),
                child: InteractiveViewer(
                  minScale: 1.0,
                  maxScale: 4.0,
                  child: ClipRRect(
                    borderRadius: const BorderRadius.vertical(bottom: Radius.circular(16)),
                    child: Image.file(
                      File(geotag.photoPath),
                      fit: BoxFit.contain,
                    ),
                  ),
                ),
              ),
            ],
          ),
        );
      },
    );
  }

  Widget _buildAvatarFallback(int index, Geotag geotag) {
    return Container(
      width: 68,
      height: 68,
      decoration: BoxDecoration(
        color: const Color(0xFFE8F5E9),
        borderRadius: BorderRadius.circular(12),
      ),
      child: Center(
        child: Icon(
          Icons.forest_rounded,
          color: geotag.isSynced ? const Color(0xFF2E7D32) : const Color(0xFF4B5563),
          size: 32,
        ),
      ),
    );
  }

  // Pilihan Mode Input Data (1. Penanaman, 2. Pemantauan, 3. Penilaian, + Scan QR)
  void _showInputOptions() {
    showModalBottomSheet(
      context: context,
      isScrollControlled: true,
      backgroundColor: Colors.white,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
      ),
      builder: (sheetContext) => SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(20, 12, 20, 20),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Container(
                width: 40,
                height: 4,
                margin: const EdgeInsets.only(bottom: 14),
                decoration: BoxDecoration(
                  color: Colors.grey.shade300,
                  borderRadius: BorderRadius.circular(2),
                ),
              ),
              const Text(
                'Pilih Mode Kegiatan Lapangan',
                style: TextStyle(fontSize: 17, fontWeight: FontWeight.bold, color: Color(0xFF111827)),
              ),
              const SizedBox(height: 4),
              Text(
                'Sesuaikan input data dengan tahap kegiatan di lapangan',
                style: TextStyle(fontSize: 12, color: Colors.grey.shade600),
              ),
              const SizedBox(height: 14),
              _buildModeOptionTile(
                icon: Icons.park_rounded,
                iconBg: const Color(0xFFE8F5E9),
                iconColor: const Color(0xFF2E7D32),
                title: '1. Mode Penanaman',
                subtitle: 'Registrasi penanaman bibit baru & koordinat GPS',
                onTap: () {
                  Navigator.pop(sheetContext);
                  _openManualInput(activityMode: 'penanaman');
                },
              ),
              const SizedBox(height: 10),
              _buildModeOptionTile(
                icon: Icons.fact_check_rounded,
                iconBg: const Color(0xFFF3E5F5),
                iconColor: const Color(0xFF6A1B9A),
                title: '2. Mode Pemantauan (Sampling Plot)',
                subtitle: 'Input Nomor Plot + Tanaman / Regenerasi Alam / Satwa',
                onTap: () {
                  Navigator.pop(sheetContext);
                  _openManualInput(activityMode: 'pemantauan');
                },
              ),
              const SizedBox(height: 10),
              _buildModeOptionTile(
                icon: Icons.workspace_premium_rounded,
                iconBg: const Color(0xFFFEF3C7),
                iconColor: const Color(0xFFB45309),
                title: '3. Mode Penilaian',
                subtitle: 'Input sampling penilaian (Nomor Plot, fase tahun, ukuran)',
                onTap: () {
                  Navigator.pop(sheetContext);
                  _openManualInput(activityMode: 'penilaian');
                },
              ),
              const SizedBox(height: 10),
              _buildModeOptionTile(
                icon: Icons.qr_code_scanner_rounded,
                iconBg: const Color(0xFFE0F2FE),
                iconColor: const Color(0xFF0284C7),
                title: 'Scan QR Blanko / Pohon PUP',
                subtitle: 'Isi QR baru atau pantau pohon ber-QR secara timeseries',
                onTap: () {
                  Navigator.pop(sheetContext);
                  _openQrScanner();
                },
              ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _buildModeOptionTile({
    required IconData icon,
    required Color iconBg,
    required Color iconColor,
    required String title,
    required String subtitle,
    required VoidCallback onTap,
  }) {
    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(14),
      child: Container(
        padding: const EdgeInsets.all(13),
        decoration: BoxDecoration(
          color: const Color(0xFFF9FAFB),
          borderRadius: BorderRadius.circular(14),
          border: Border.all(color: const Color(0xFFE5E7EB)),
        ),
        child: Row(
          children: [
            Container(
              width: 42,
              height: 42,
              decoration: BoxDecoration(color: iconBg, borderRadius: BorderRadius.circular(10)),
              child: Icon(icon, color: iconColor, size: 24),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(title, style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 13.5, color: Color(0xFF1F2937))),
                  const SizedBox(height: 2),
                  Text(subtitle, style: const TextStyle(fontSize: 11.5, color: Color(0xFF6B7280))),
                ],
              ),
            ),
            const Icon(Icons.arrow_forward_ios_rounded, size: 14, color: Color(0xFF9CA3AF)),
          ],
        ),
      ),
    );
  }

  Future<void> _openManualInput({String activityMode = 'penanaman'}) async {
    // CEK KRITIS: Pastikan Project ID sudah dimuat
    if (_activeProject == null) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Tidak ada Proyek aktif. Gagal menambah data.')),
      );
      await _loadActiveProject();
      return;
    }

    final result = await Navigator.push(
      context,
      MaterialPageRoute(
        builder: (_) => FieldDataScreen(
          projectId: _activeProject!.projectId,
          initialMode: activityMode,
        ),
      ),
    );
    if (result == true) {
      _loadGeotags();
    }
  }

  Future<void> _openQrScanner() async {
    final result = await Navigator.push(
      context,
      MaterialPageRoute(
        builder: (context) => QRScannerScreen(activeProjectId: _activeProject?.projectId),
      ),
    );
    if (result == true) {
      _loadGeotags();
    }
  }
}