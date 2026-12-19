import 'package:flutter/material.dart';
import '../services/sync_service.dart';
import '../services/export_service.dart';
import '../services/metadata_service.dart';
import '../services/offline_map_service.dart';
import '../services/location_service.dart';
import '../services/update_service.dart';
import '../database/database_helper.dart';
import '../models/project.dart'; // Digunakan untuk Project? _activeProject
import 'package:permission_handler/permission_handler.dart';
import 'package:path_provider/path_provider.dart';
import 'package:path/path.dart' as path;
import 'dart:io';
import 'home_screen.dart';
import '../config/app_config.dart';

class SettingsScreen extends StatefulWidget {
  const SettingsScreen({super.key});

  @override
  State<SettingsScreen> createState() => _SettingsScreenState();
}

class _SettingsScreenState extends State<SettingsScreen> {
  // NEW STATE VARIABLE
  Project? _activeProject; 

  bool _isSyncing = false;
  bool _isDownloadingPup = false;
  bool _isExporting = false;
  bool _isCheckingConnection = false;
  String _syncStatus = '';
  String _downloadPupStatus = '';
  double _syncProgress = 0; // 0..1 untuk progress bar
  String _syncProgressText = '';
  String _exportStatus = '';
  String _connectionStatus = 'Belum diperiksa';
  Map<String, int> _syncStats = {'total': 0, 'synced': 0, 'unsynced': 0};
  Map<String, dynamic> _offlineMapInfo = {'tileCount': 0, 'sizeMB': 0.0};
  bool _isDownloadingMap = false;
  double _mapDownloadProgress = 0.0;
  String _mapDownloadStatus = '';
  bool _mapCancelRequested = false;
  String _appVersionLabel = 'Memuat...';
  bool _isCheckingUpdate = false;

  @override
  void initState() {
    super.initState();
    _loadSyncStats();
    _checkApiConnection();
    _loadActiveProject(); // <-- NEW CALL
    _loadOfflineMapInfo();
    _loadAppVersion();
  }

  Future<void> _loadAppVersion() async {
    final ver = await UpdateService.getCurrentAppVersion();
    if (mounted) {
      setState(() {
        _appVersionLabel = 'v${ver['versionName']} (Build #${ver['versionCode']})';
      });
    }
  }
  
  // NEW METHOD: Load Active Project
  Future<void> _loadActiveProject() async {
    DatabaseHelper dbHelper = DatabaseHelper();
    List<Project> projects = await dbHelper.getProjects();
    if (mounted) {
      setState(() {
        // Asumsi proyek pertama adalah proyek aktif
        _activeProject = projects.isNotEmpty ? projects.first : null;
      });
    }
  }

  // --- NEW WIDGETS ---
  // Widget untuk menampilkan informasi proyek
  Widget _buildProjectInfoCard() {
    if (_activeProject == null) {
      return Card(
        color: const Color(0xFFFEE2E2),
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(16),
          side: const BorderSide(color: Color(0xFFFCA5A5)),
        ),
        child: const Padding(
          padding: EdgeInsets.all(16.0),
          child: Row(
            children: [
              Icon(Icons.warning_amber_rounded, color: Colors.red),
              SizedBox(width: 10),
              Expanded(
                child: Text(
                  'Tidak ada proyek aktif. Harap mulai proyek baru dari Home Screen.',
                  style: TextStyle(color: Color(0xFF991B1B), fontWeight: FontWeight.w500),
                ),
              ),
            ],
          ),
        ),
      );
    }

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(18.0),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Container(
                  width: 38,
                  height: 38,
                  decoration: BoxDecoration(
                    color: const Color(0xFFE8F5E9),
                    borderRadius: BorderRadius.circular(10),
                  ),
                  child: const Icon(Icons.folder_special_rounded, color: Color(0xFF2E7D32), size: 22),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const Text('Proyek Aktif Lapangan', style: TextStyle(fontSize: 16, fontWeight: FontWeight.bold, color: Color(0xFF111827))),
                      Text('Project #${_activeProject!.projectId}', style: const TextStyle(fontSize: 12, color: Color(0xFF6B7280), fontWeight: FontWeight.w500)),
                    ],
                  ),
                ),
                Container(
                  padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                  decoration: BoxDecoration(
                    color: const Color(0xFFE8F5E9),
                    borderRadius: BorderRadius.circular(20),
                    border: Border.all(color: const Color(0xFFA5D6A7)),
                  ),
                  child: Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Container(width: 6, height: 6, decoration: const BoxDecoration(shape: BoxShape.circle, color: Color(0xFF2E7D32))),
                      const SizedBox(width: 5),
                      Text(
                        _activeProject!.status,
                        style: const TextStyle(
                          fontSize: 11,
                          fontWeight: FontWeight.bold,
                          color: Color(0xFF1B5E20),
                        ),
                      ),
                    ],
                  ),
                ),
              ],
            ),
            const Divider(height: 24),
            _buildInfoRow('Kegiatan', _activeProject!.activityName),
            _buildInfoRow('Lokasi Kerja', _activeProject!.locationName),
            _buildInfoRow('Petugas Lapangan', _activeProject!.officers.join(', ')),
          ],
        ),
      ),
    );
  }
  
  // Helper untuk baris informasi
  Widget _buildInfoRow(String label, String value) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 6.0),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          SizedBox(
            width: 120,
            child: Text(
              label,
              style: const TextStyle(
                fontWeight: FontWeight.w500,
                fontSize: 13,
                color: Color(0xFF6B7280),
              ),
            ),
          ),
          Expanded(
            child: Text(
              value,
              style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w600, color: Color(0xFF1F2937)),
            ),
          ),
        ],
      ),
    );
  }
  // --- END NEW WIDGETS ---


  // --- EXISTING METHODS (Disederhanakan) ---

  Future<void> _loadSyncStats() async {
    try {
      SyncService syncService = SyncService();
      Map<String, int> stats = await syncService.getSyncStats();
      if (mounted) {
        setState(() {
          _syncStats = stats;
        });
      }
    } catch (e) {
      print('Error loading sync stats: $e');
    }
  }

  Future<void> _checkApiConnection() async {
    setState(() {
      _isCheckingConnection = true;
      _connectionStatus = 'Memeriksa koneksi...';
    });
    // ... (rest of _checkApiConnection logic)
    try {
      SyncService syncService = SyncService();
      bool isConnected = await syncService.checkConnection();
      if (mounted) {
        setState(() {
          _connectionStatus = isConnected 
              ? '✓ Terhubung ke API' 
              : '✗ Tidak dapat terhubung ke API';
        });
      }
    } catch (e) {
      if (mounted) {
        setState(() {
          _connectionStatus = '✗ Error: ${e.toString()}';
        });
      }
    } finally {
      if (mounted) {
        setState(() {
          _isCheckingConnection = false;
        });
      }
    }
  }

  // Dialog untuk mengatur URL Server API dan API Key secara dinamis (tidak di-hardcode)
  void _showEditApiDialog() {
    final urlController = TextEditingController(text: AppConfig.baseUrl);
    final keyController = TextEditingController(text: AppConfig.apiKey);
    bool obscureApiKey = true;
    bool isTesting = false;
    String? testMessage;
    bool? testSuccess;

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
                      color: Colors.blue.shade50,
                      borderRadius: BorderRadius.circular(8),
                    ),
                    child: const Icon(Icons.dns, color: Colors.blue),
                  ),
                  const SizedBox(width: 12),
                  const Expanded(
                    child: Text(
                      'Pengaturan Server & API',
                      style: TextStyle(fontSize: 18, fontWeight: FontWeight.bold),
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
                      'Atur alamat server backend (URL API) jika aplikasi dipindahkan ke server atau jaringan lokal lain.',
                      style: TextStyle(fontSize: 13, color: Colors.black87),
                    ),
                    const SizedBox(height: 16),
                    TextField(
                      controller: urlController,
                      keyboardType: TextInputType.url,
                      decoration: InputDecoration(
                        labelText: 'URL Server / API Endpoint',
                        hintText: 'https://seedloc.my.id/api',
                        prefixIcon: const Icon(Icons.link),
                        border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
                        helperText: 'Contoh: https://domain.com/api atau http://192.168.1.100/api',
                        helperMaxLines: 2,
                      ),
                    ),
                    const SizedBox(height: 14),
                    TextField(
                      controller: keyController,
                      obscureText: obscureApiKey,
                      decoration: InputDecoration(
                        labelText: 'API Secret Key',
                        prefixIcon: const Icon(Icons.key),
                        border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
                        suffixIcon: IconButton(
                          icon: Icon(obscureApiKey ? Icons.visibility : Icons.visibility_off),
                          onPressed: () {
                            setDialogState(() {
                              obscureApiKey = !obscureApiKey;
                            });
                          },
                        ),
                      ),
                    ),
                    const SizedBox(height: 14),
                    // Tombol Uji Koneksi
                    SizedBox(
                      width: double.infinity,
                      child: OutlinedButton.icon(
                        onPressed: isTesting
                            ? null
                            : () async {
                                final inputUrl = urlController.text.trim();
                                if (inputUrl.isEmpty) {
                                  setDialogState(() {
                                    testSuccess = false;
                                    testMessage = 'URL API tidak boleh kosong';
                                  });
                                  return;
                                }
                                setDialogState(() {
                                  isTesting = true;
                                  testMessage = 'Menguji koneksi ke $inputUrl...';
                                  testSuccess = null;
                                });
                                final ok = await SyncService().testConnection(inputUrl, keyController.text);
                                if (!dialogContext.mounted) return;
                                setDialogState(() {
                                  isTesting = false;
                                  testSuccess = ok;
                                  testMessage = ok
                                      ? '✓ Terhubung! Server aktif & merespons.'
                                      : '✗ Gagal terhubung. Pastikan URL & koneksi benar.';
                                });
                              },
                        icon: isTesting
                            ? const SizedBox(
                                width: 16,
                                height: 16,
                                child: CircularProgressIndicator(strokeWidth: 2),
                              )
                            : const Icon(Icons.network_check),
                        label: Text(isTesting ? 'Menguji...' : 'Uji Koneksi Server'),
                      ),
                    ),
                    if (testMessage != null) ...[
                      const SizedBox(height: 10),
                      Container(
                        padding: const EdgeInsets.all(10),
                        decoration: BoxDecoration(
                          color: testSuccess == true
                              ? Colors.green.shade50
                              : testSuccess == false
                                  ? Colors.red.shade50
                                  : Colors.blue.shade50,
                          borderRadius: BorderRadius.circular(8),
                          border: Border.all(
                            color: testSuccess == true
                                ? Colors.green.shade300
                                : testSuccess == false
                                    ? Colors.red.shade300
                                    : Colors.blue.shade300,
                          ),
                        ),
                        child: Row(
                          children: [
                            Icon(
                              testSuccess == true
                                  ? Icons.check_circle
                                  : testSuccess == false
                                      ? Icons.cancel
                                      : Icons.info,
                              color: testSuccess == true
                                  ? Colors.green
                                  : testSuccess == false
                                      ? Colors.red
                                      : Colors.blue,
                              size: 18,
                            ),
                            const SizedBox(width: 8),
                            Expanded(
                              child: Text(
                                testMessage!,
                                style: TextStyle(
                                  fontSize: 12,
                                  fontWeight: FontWeight.w600,
                                  color: testSuccess == true
                                      ? Colors.green.shade800
                                      : testSuccess == false
                                          ? Colors.red.shade800
                                          : Colors.blue.shade800,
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
                TextButton(
                  onPressed: () {
                    // Reset field ke default
                    setDialogState(() {
                      urlController.text = AppConfig.defaultBaseUrl;
                      keyController.text = AppConfig.defaultApiKey;
                      testMessage = 'Nilai direset ke default. Klik Simpan untuk menerapkan.';
                      testSuccess = null;
                    });
                  },
                  child: const Text('Reset Default'),
                ),
                TextButton(
                  onPressed: () => Navigator.of(dialogContext).pop(),
                  child: const Text('Batal'),
                ),
                ElevatedButton(
                  style: ElevatedButton.styleFrom(
                    backgroundColor: Colors.blue,
                    foregroundColor: Colors.white,
                  ),
                  onPressed: () async {
                    final messenger = ScaffoldMessenger.of(context);
                    final newUrl = urlController.text.trim();
                    final newKey = keyController.text.trim();
                    if (newUrl.isEmpty) {
                      messenger.showSnackBar(
                        const SnackBar(content: Text('URL API tidak boleh kosong!')),
                      );
                      return;
                    }
                    await AppConfig.saveConfig(url: newUrl, key: newKey);
                    if (dialogContext.mounted) {
                      Navigator.of(dialogContext).pop();
                    }
                    if (mounted) {
                      setState(() {});
                      _checkApiConnection();
                      MetadataService.fetchAndSaveMetadata();
                      messenger.showSnackBar(
                        const SnackBar(
                          content: Text('Pengaturan API Server berhasil disimpan!'),
                          backgroundColor: Colors.green,
                        ),
                      );
                    }
                  },
                  child: const Text('Simpan'),
                ),
              ],
            );
          },
        );
      },
    );
  }
  
  Future<void> _syncData() async {
     if (_isSyncing) return; // cegah tap ganda
     setState(() {
      _isSyncing = true;
      _syncProgress = 0;
      _syncProgressText = 'Menyiapkan...';
      _syncStatus = 'Menyinkronkan...';
    });

    Map<String, dynamic> result; 

    try {
      SyncService syncService = SyncService();
      
      bool isConnected = await syncService.checkConnection();
      if (!isConnected) {
        if (mounted) {
          setState(() {
            _syncStatus = '✗ Tidak dapat terhubung ke API. Periksa koneksi internet Anda.';
          });
        }
        return;
      }

      result = await syncService.syncGeotags(onProgress: (done, total, msg) {
        if (!mounted) return;
        setState(() {
          _syncProgress = total == 0 ? 0 : done / total;
          _syncProgressText = '$msg ($done/$total)';
        });
      });

      await _loadSyncStats();

      if (mounted) {
        setState(() {
          _syncStatus = result['success'] 
              ? '✓ Sinkronisasi berhasil! (${result['synced']} data)' 
              : '⚠ ${result['message']} (Berhasil: ${result['synced']}, Gagal: ${result['failed']})';
        });
      }

      String? detailedError = result['detailedError'] as String?;
      if (!result['success'] && detailedError != null && mounted) {
        _showDetailedErrorDialog(detailedError);
      }

      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(result['message']),
            backgroundColor: result['success'] ? Colors.green : Colors.orange,
            duration: const Duration(seconds: 4),
          ),
        );
      }
    } catch (e) {
      if (mounted) {
        setState(() {
          _syncStatus = '✗ Error sinkronisasi: $e';
        });
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text('Error: $e'),
            backgroundColor: Colors.red,
          ),
        );
      }
    } finally {
      if (mounted) {
        setState(() {
          _isSyncing = false;
        });
      }
    }
  }

  // Unduh data pohon proyek untuk persiapan kerja offline (Plot Ukur Permanen / PUP)
  Future<void> _downloadPupData() async {
    if (_isDownloadingPup) return;
    if (_activeProject == null) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('Tidak ada proyek aktif!')),
        );
      }
      return;
    }

    setState(() {
      _isDownloadingPup = true;
      _downloadPupStatus = 'Menghubungkan ke server...';
    });

    try {
      SyncService syncService = SyncService();
      bool isConnected = await syncService.checkConnection();
      if (!isConnected) {
        if (mounted) {
          setState(() {
            _downloadPupStatus = '✗ Gagal terhubung ke server. Periksa koneksi internet.';
            _isDownloadingPup = false;
          });
        }
        return;
      }

      if (mounted) {
        setState(() {
          _downloadPupStatus = 'Mengunduh pohon proyek #${_activeProject!.projectId}...';
        });
      }

      final res = await syncService.downloadProjectGeotags(_activeProject!.projectId);

      if (mounted) {
        setState(() {
          _downloadPupStatus = res['success'] ? '✓ ${res['message']}' : '✗ ${res['message']}';
          _isDownloadingPup = false;
        });
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(res['message']),
            backgroundColor: res['success'] ? Colors.green : Colors.red,
            duration: const Duration(seconds: 4),
          ),
        );
        await _loadSyncStats();
      }
    } catch (e) {
      if (mounted) {
        setState(() {
          _downloadPupStatus = '✗ Terjadi kesalahan: $e';
          _isDownloadingPup = false;
        });
      }
    }
  }

  // --- METODE PETA OFFLINE (15 KM) ---
  Future<void> _loadOfflineMapInfo() async {
    final info = await OfflineMapService.getStorageInfo();
    if (mounted) {
      setState(() {
        _offlineMapInfo = info;
      });
    }
  }

  Future<void> _downloadOfflineMap15Km() async {
    if (_isDownloadingMap) return;

    setState(() {
      _isDownloadingMap = true;
      _mapCancelRequested = false;
      _mapDownloadProgress = 0.0;
      _mapDownloadStatus = 'Mencari sinyal GPS untuk titik tengah peta...';
    });

    try {
      double lat = -6.97;
      double lng = 108.48;

      try {
        final pos = await LocationService.getCurrentPosition();
        lat = pos.latitude;
        lng = pos.longitude;
      } catch (_) {
        final last = await LocationService.getLastKnownPosition();
        if (last != null) {
          lat = last.latitude;
          lng = last.longitude;
        }
      }

      if (mounted) {
        setState(() {
          _mapDownloadStatus = 'Memulai unduh Google Terrain 20 km di (${lat.toStringAsFixed(4)}, ${lng.toStringAsFixed(4)})...';
        });
      }

      final res = await OfflineMapService.downloadOfflineMap(
        centerLat: lat,
        centerLng: lng,
        radiusKm: 20.0,
        onProgress: (done, total, status) {
          if (!mounted) return;
          setState(() {
            _mapDownloadProgress = total > 0 ? done / total : 0;
            _mapDownloadStatus = '$status (${(_mapDownloadProgress * 100).round()}%)';
          });
        },
        isCancelled: () => _mapCancelRequested,
      );

      await _loadOfflineMapInfo();

      if (mounted) {
        setState(() {
          _isDownloadingMap = false;
          _mapDownloadStatus = res['message'] ?? '';
        });
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(res['message'] ?? 'Unduh selesai'),
            backgroundColor: res['success'] == true ? Colors.teal : Colors.orange,
            duration: const Duration(seconds: 4),
          ),
        );
      }
    } catch (e) {
      if (mounted) {
        setState(() {
          _isDownloadingMap = false;
          _mapDownloadStatus = 'Gagal mengunduh: $e';
        });
      }
    }
  }

  Future<void> _clearOfflineMapData() async {
    final confirm = await showDialog<bool>(
      context: context,
      builder: (c) => AlertDialog(
        title: const Text('Hapus Peta Offline?'),
        content: const Text('Semua file tile peta offline yang tersimpan di HP akan dihapus untuk menghemat memori.'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(c, false), child: const Text('Batal')),
          TextButton(
            onPressed: () => Navigator.pop(c, true),
            style: TextButton.styleFrom(foregroundColor: Colors.red),
            child: const Text('Hapus'),
          ),
        ],
      ),
    );

    if (confirm == true) {
      await OfflineMapService.clearOfflineTiles();
      await _loadOfflineMapInfo();
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('Cache peta offline berhasil dibersihkan!')),
        );
      }
    }
  }


  void _showDetailedErrorDialog(String detailedError) {
    // ... (Dialog logic remains the same)
    showDialog(
      context: context,
      builder: (BuildContext context) {
        return AlertDialog(
          title: const Text('Detail Error Sinkronisasi'),
          content: SingleChildScrollView(
            child: ListBody(
              children: <Widget>[
                const Text(
                  'Terjadi kegagalan saat sinkronisasi data/foto. Ini adalah pesan detail dari server/aplikasi:',
                  style: TextStyle(fontWeight: FontWeight.bold),
                ),
                const SizedBox(height: 10),
                SizedBox(
                  width: double.maxFinite,
                  child: SelectableText( 
                    detailedError,
                    style: const TextStyle(fontFamily: 'monospace', color: Colors.red),
                  ),
                ),
                const SizedBox(height: 15),
                const Text(
                  'Tips: Jika Anda melihat "Raw Server Output", itu adalah pesan mentah dari server PHP Anda (cek izin folder uploads).',
                  style: TextStyle(fontSize: 12, fontStyle: FontStyle.italic),
                ),
              ],
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.of(context).pop(),
              child: const Text('Tutup'),
            ),
          ],
        );
      },
    );
  }

  Future<void> _exportData() async {
    // ... (Export logic remains the same)
    setState(() {
      _isExporting = true;
      _exportStatus = 'Mengekspor...';
    });

    try {
      PermissionStatus status = await Permission.storage.request();
      
      if (status.isDenied) {
        if (mounted) {
          setState(() {
            _exportStatus = '✗ Ekspor dibatalkan: Izin penyimpanan ditolak.';
          });
        }
        if (status.isPermanentlyDenied) {
          openAppSettings();
        }
        return;
      }

      DatabaseHelper dbHelper = DatabaseHelper();
      List<Project> projects = await dbHelper.getProjects();

      if (projects.isEmpty) {
        if (mounted) {
          setState(() {
            _exportStatus = 'Tidak ada proyek untuk diekspor';
          });
        }
        return;
      }

      String exportPath = await ExportService.exportGeotagsToCsv(projects.first.projectId);

      if (mounted) {
        setState(() {
          _exportStatus = 'Ekspor selesai: $exportPath';
        });
      }
    } catch (e) {
      if (mounted) {
        setState(() {
          _exportStatus = 'Error ekspor: $e';
        });
      }
    } finally {
      if (mounted) {
        setState(() {
          _isExporting = false;
        });
      }
    }
  }

  Future<void> _stopProject() async {
    // ... (Stop Project logic remains the same)
    showDialog(
      context: context,
      builder: (BuildContext context) {
        return AlertDialog(
          title: const Text('Stop Project'),
          content: const Text('Apakah Anda yakin ingin menghentikan project ini? Semua data akan dihapus dan Anda akan kembali ke halaman pembuatan project baru.'),
          actions: [
            TextButton(
              onPressed: () => Navigator.of(context).pop(),
              child: const Text('Batal'),
            ),
            TextButton(
              onPressed: () async {
                Navigator.of(context).pop();
                await _confirmStopProject();
              },
              style: TextButton.styleFrom(foregroundColor: Colors.red),
              child: const Text('Stop Project'),
            ),
          ],
        );
      },
    );
  }

  Future<void> _confirmStopProject() async {
    // ... (Confirm Stop Project logic remains the same)
    try {
      DatabaseHelper dbHelper = DatabaseHelper();
      await dbHelper.clearAllData();

      // TAMBAHAN: Hapus semua gambar lokal yang tersimpan
      try {
        final Directory appDir = await getApplicationDocumentsDirectory();
        final String imagesDirPath = path.join(appDir.path, 'images');
        final Directory imagesDir = Directory(imagesDirPath);

        if (await imagesDir.exists()) {
          await imagesDir.delete(recursive: true);
          print('Local images directory cleared');
        }
      } catch (e) {
        print('Error clearing local images: $e');
      }

      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('Project dihentikan. Membuat project baru...')),
        );
        // FIX: Gunakan pushReplacement untuk menghindari bug navbar
        Navigator.of(context).pushReplacement(
          MaterialPageRoute(builder: (_) => const HomeScreen()),
        );
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text('Error menghentikan project: $e')),
        );
      }
    }
  }


  Widget _buildStatCard(String label, int value, Color color) {
    return Container(
      constraints: const BoxConstraints(minWidth: 85),
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
      decoration: BoxDecoration(
        color: color.withOpacity(0.08),
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: color.withOpacity(0.2)),
      ),
      child: Column(
        children: [
          Text(
            value.toString(),
            style: TextStyle(
              fontSize: 22,
              fontWeight: FontWeight.bold,
              color: color,
            ),
          ),
          const SizedBox(height: 4),
          Text(
            label,
            style: TextStyle(
              fontSize: 11,
              fontWeight: FontWeight.w600,
              color: color.withOpacity(0.85),
            ),
          ),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: const Color(0xFFF6F8F6),
      appBar: AppBar(
        title: const Text('Pengaturan & Manajemen'),
      ),
      body: ListView(
        padding: const EdgeInsets.symmetric(horizontal: 16.0, vertical: 16.0),
        children: [
          // 1. Proyek Aktif
          _buildProjectInfoCard(),
          
          const SizedBox(height: 14),
          
          // 2. Server & API Endpoint
          Card(
            shape: RoundedRectangleBorder(
              borderRadius: BorderRadius.circular(16),
              side: BorderSide(
                color: _connectionStatus.contains('✓')
                    ? const Color(0xFFA5D6A7)
                    : const Color(0xFFE5E7EB),
              ),
            ),
            child: Padding(
              padding: const EdgeInsets.all(18.0),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    mainAxisAlignment: MainAxisAlignment.spaceBetween,
                    children: [
                      Row(
                        children: [
                          Container(
                            width: 36,
                            height: 36,
                            decoration: BoxDecoration(
                              color: const Color(0xFFE0F2FE),
                              borderRadius: BorderRadius.circular(10),
                            ),
                            child: const Icon(Icons.dns_rounded, color: Color(0xFF0284C7), size: 20),
                          ),
                          const SizedBox(width: 10),
                          const Text(
                            'Server & API Endpoint',
                            style: TextStyle(fontSize: 16, fontWeight: FontWeight.bold, color: Color(0xFF111827)),
                          ),
                        ],
                      ),
                      IconButton(
                        icon: _isCheckingConnection
                            ? const SizedBox(
                                width: 18,
                                height: 18,
                                child: CircularProgressIndicator(strokeWidth: 2, color: Color(0xFF0284C7)),
                              )
                            : const Icon(Icons.refresh_rounded, color: Color(0xFF4B5563)),
                        tooltip: 'Periksa Koneksi',
                        onPressed: _isCheckingConnection ? null : _checkApiConnection,
                      ),
                    ],
                  ),
                  const SizedBox(height: 12),
                  // Status Koneksi Badge
                  Container(
                    padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
                    decoration: BoxDecoration(
                      color: _connectionStatus.contains('✓')
                          ? const Color(0xFFE8F5E9)
                          : _connectionStatus.contains('Memeriksa')
                              ? const Color(0xFFE0F2FE)
                              : const Color(0xFFFEE2E2),
                      borderRadius: BorderRadius.circular(20),
                      border: Border.all(
                        color: _connectionStatus.contains('✓')
                            ? const Color(0xFFA5D6A7)
                            : _connectionStatus.contains('Memeriksa')
                                ? const Color(0xFFBAE6FD)
                                : const Color(0xFFFCA5A5),
                      ),
                    ),
                    child: Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Icon(
                          _connectionStatus.contains('✓')
                              ? Icons.cloud_done_rounded
                              : _connectionStatus.contains('Memeriksa')
                                  ? Icons.cloud_sync_rounded
                                  : Icons.cloud_off_rounded,
                          size: 16,
                          color: _connectionStatus.contains('✓')
                              ? const Color(0xFF2E7D32)
                              : _connectionStatus.contains('Memeriksa')
                                  ? const Color(0xFF0284C7)
                                  : const Color(0xFFDC2626),
                        ),
                        const SizedBox(width: 6),
                        Text(
                          _connectionStatus,
                          style: TextStyle(
                            fontSize: 12,
                            color: _connectionStatus.contains('✓')
                                ? const Color(0xFF1B5E20)
                                : _connectionStatus.contains('Memeriksa')
                                    ? const Color(0xFF0369A1)
                                    : const Color(0xFF991B1B),
                            fontWeight: FontWeight.bold,
                          ),
                        ),
                      ],
                    ),
                  ),
                  const SizedBox(height: 12),
                  // Box URL Aktif
                  Container(
                    width: double.infinity,
                    padding: const EdgeInsets.all(12),
                    decoration: BoxDecoration(
                      color: const Color(0xFFF9FAFB),
                      borderRadius: BorderRadius.circular(12),
                      border: Border.all(color: const Color(0xFFE5E7EB)),
                    ),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Row(
                          mainAxisAlignment: MainAxisAlignment.spaceBetween,
                          children: [
                            const Text(
                              'URL Server Aktif:',
                              style: TextStyle(fontSize: 11, color: Color(0xFF6B7280), fontWeight: FontWeight.bold),
                            ),
                            Container(
                              padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 2),
                              decoration: BoxDecoration(
                                color: AppConfig.isDefault ? const Color(0xFFE0F2FE) : const Color(0xFFFEF3C7),
                                borderRadius: BorderRadius.circular(6),
                              ),
                              child: Text(
                                AppConfig.isDefault ? 'Default' : 'Kustom',
                                style: TextStyle(
                                  fontSize: 10,
                                  fontWeight: FontWeight.bold,
                                  color: AppConfig.isDefault ? const Color(0xFF0369A1) : const Color(0xFFB45309),
                                ),
                              ),
                            ),
                          ],
                        ),
                        const SizedBox(height: 4),
                        SelectableText(
                          AppConfig.baseUrl,
                          style: const TextStyle(
                            fontSize: 13,
                            fontWeight: FontWeight.w600,
                            color: Color(0xFF1F2937),
                          ),
                        ),
                      ],
                    ),
                  ),
                  const SizedBox(height: 14),
                  // Tombol Ubah URL API
                  SizedBox(
                    width: double.infinity,
                    child: OutlinedButton.icon(
                      onPressed: _showEditApiDialog,
                      icon: const Icon(Icons.edit_rounded, size: 18),
                      label: const Text('Atur Alamat Server / API'),
                      style: OutlinedButton.styleFrom(
                        padding: const EdgeInsets.symmetric(vertical: 12),
                        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                      ),
                    ),
                  ),
                ],
              ),
            ),
          ),

          const SizedBox(height: 14),

          // 3. Sync Statistics & Action
          Card(
            child: Padding(
              padding: const EdgeInsets.all(18.0),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      Container(
                        width: 36,
                        height: 36,
                        decoration: BoxDecoration(
                          color: const Color(0xFFE8F5E9),
                          borderRadius: BorderRadius.circular(10),
                        ),
                        child: const Icon(Icons.sync_rounded, color: Color(0xFF2E7D32), size: 20),
                      ),
                      const SizedBox(width: 10),
                      const Text('Sinkronisasi Data Lapangan', style: TextStyle(fontSize: 16, fontWeight: FontWeight.bold, color: Color(0xFF111827))),
                    ],
                  ),
                  const SizedBox(height: 16),
                  Row(
                    mainAxisAlignment: MainAxisAlignment.spaceAround,
                    children: [
                      _buildStatCard('Total', _syncStats['total']!, const Color(0xFF0284C7)),
                      _buildStatCard('Tersinkron', _syncStats['synced']!, const Color(0xFF16A34A)),
                      _buildStatCard('Belum Sync', _syncStats['unsynced']!, const Color(0xFFEA580C)),
                    ],
                  ),
                  const SizedBox(height: 16),
                  Text(
                    '${_syncStats['unsynced']} geotag lokal siap dikirimkan ke server backend.',
                    style: const TextStyle(color: Color(0xFF6B7280), fontSize: 13),
                  ),
                  const SizedBox(height: 12),
                  SizedBox(
                    width: double.infinity,
                    height: 48,
                    child: ElevatedButton.icon(
                      onPressed: (_isSyncing || _syncStats['unsynced']! == 0) ? null : _syncData,
                      icon: _isSyncing 
                          ? const SizedBox(
                              width: 20,
                              height: 20,
                              child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white),
                            )
                          : const Icon(Icons.cloud_upload_rounded),
                      label: Text(_isSyncing ? 'Menyinkronkan...' : 'Sinkronkan Data Sekarang'),
                      style: ElevatedButton.styleFrom(
                        backgroundColor: const Color(0xFF2E7D32),
                        foregroundColor: Colors.white,
                        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                      ),
                    ),
                  ),
                  if (_isSyncing)
                    Padding(
                      padding: const EdgeInsets.only(top: 12),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          ClipRRect(
                            borderRadius: BorderRadius.circular(6),
                            child: LinearProgressIndicator(value: _syncProgress, minHeight: 8, color: const Color(0xFF2E7D32)),
                          ),
                          const SizedBox(height: 4),
                          Text('${(_syncProgress * 100).round()}% - $_syncProgressText',
                              style: const TextStyle(fontSize: 12, color: Color(0xFF4B5563))),
                        ],
                      ),
                    ),
                  if (_syncStatus.isNotEmpty)
                    Padding(
                      padding: const EdgeInsets.only(top: 10),
                      child: Text(
                        _syncStatus,
                        style: TextStyle(
                          fontSize: 12,
                          fontWeight: FontWeight.w600,
                          color: _syncStatus.contains('✓') ? const Color(0xFF16A34A) : 
                                 _syncStatus.contains('⚠') ? const Color(0xFFD97706) : const Color(0xFFDC2626),
                        ),
                      ),
                    ),
                ],
              ),
            ),
          ),

          const SizedBox(height: 14),

          // 4. Persiapan Kerja Offline (Plot Ukur Permanen / PUP)
          Card(
            shape: RoundedRectangleBorder(
              side: const BorderSide(color: Color(0xFF80CBC4), width: 1.2),
              borderRadius: BorderRadius.circular(16),
            ),
            child: Padding(
              padding: const EdgeInsets.all(18.0),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      Container(
                        width: 36,
                        height: 36,
                        decoration: BoxDecoration(
                          color: const Color(0xFFE0F2F1),
                          borderRadius: BorderRadius.circular(10),
                        ),
                        child: const Icon(Icons.nature_people_rounded, color: Color(0xFF00796B), size: 20),
                      ),
                      const SizedBox(width: 10),
                      const Text(
                        'PUP (Plot Ukur Permanen)',
                        style: TextStyle(fontSize: 16, fontWeight: FontWeight.bold, color: Color(0xFF111827)),
                      ),
                    ],
                  ),
                  const SizedBox(height: 10),
                  const Text(
                    'Unduh seluruh pohon yang terdaftar di server sebelum ke hutan tanpa sinyal. Saat offline, scan QR akan langsung mengenali identitas, lokasi, dan koordinat pohon untuk dicatat pertumbuhannya (timeseries).',
                    style: TextStyle(color: Color(0xFF4B5563), fontSize: 13, height: 1.35),
                  ),
                  const SizedBox(height: 14),
                  SizedBox(
                    width: double.infinity,
                    height: 48,
                    child: ElevatedButton.icon(
                      onPressed: _isDownloadingPup ? null : _downloadPupData,
                      icon: _isDownloadingPup
                          ? const SizedBox(
                              width: 20,
                              height: 20,
                              child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white),
                            )
                          : const Icon(Icons.download_rounded),
                      label: Text(_isDownloadingPup ? 'Mengunduh Data Pohon...' : 'Unduh Data Pohon untuk Offline'),
                      style: ElevatedButton.styleFrom(
                        backgroundColor: const Color(0xFF00796B),
                        foregroundColor: Colors.white,
                        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                      ),
                    ),
                  ),
                  if (_downloadPupStatus.isNotEmpty)
                    Padding(
                      padding: const EdgeInsets.only(top: 10),
                      child: Text(
                        _downloadPupStatus,
                        style: TextStyle(
                          color: _downloadPupStatus.contains('✓') ? const Color(0xFF16A34A) : 
                                 _downloadPupStatus.contains('✗') ? const Color(0xFFDC2626) : const Color(0xFF00796B),
                          fontWeight: FontWeight.w600,
                          fontSize: 12,
                        ),
                      ),
                    ),
                ],
              ),
            ),
          ),

          const SizedBox(height: 14),

          // 5. Card Peta Offline Lapangan (15 km)
          Card(
            shape: RoundedRectangleBorder(
              side: const BorderSide(color: Color(0xFFA5B4FC), width: 1.2),
              borderRadius: BorderRadius.circular(16),
            ),
            child: Padding(
              padding: const EdgeInsets.all(18.0),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      Container(
                        width: 36,
                        height: 36,
                        decoration: BoxDecoration(
                          color: const Color(0xFFEEF2FF),
                          borderRadius: BorderRadius.circular(10),
                        ),
                        child: const Icon(Icons.map_rounded, color: Color(0xFF4338CA), size: 20),
                      ),
                      const SizedBox(width: 10),
                      const Text(
                        'Peta Offline Lapangan (15 km)',
                        style: TextStyle(fontSize: 16, fontWeight: FontWeight.bold, color: Color(0xFF111827)),
                      ),
                    ],
                  ),
                  const SizedBox(height: 10),
                  const Text(
                    'Unduh peta detail area kerja seluas radius 15 km (~900 km²) saat ada koneksi. Di tengah hutan tanpa internet, peta interaktif dan navigasi GPS dapat langsung digunakan offline.',
                    style: TextStyle(color: Color(0xFF4B5563), fontSize: 13, height: 1.35),
                  ),
                  const SizedBox(height: 12),
                  // Info storage
                  Container(
                    width: double.infinity,
                    padding: const EdgeInsets.all(12),
                    decoration: BoxDecoration(
                      color: const Color(0xFFEEF2FF),
                      borderRadius: BorderRadius.circular(12),
                      border: Border.all(color: const Color(0xFFC7D2FE)),
                    ),
                    child: Row(
                      children: [
                        const Icon(Icons.sd_storage_rounded, color: Color(0xFF4338CA), size: 20),
                        const SizedBox(width: 10),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(
                                'Tersimpan: ${_offlineMapInfo['tileCount'] ?? 0} tile (${((_offlineMapInfo['sizeMB'] ?? 0.0) as double).toStringAsFixed(1)} MB)',
                                style: const TextStyle(fontWeight: FontWeight.bold, color: Color(0xFF312E81), fontSize: 13),
                              ),
                              if (_offlineMapInfo['lastDownload'] != null)
                                Text(
                                  'Terakhir diunduh: ${(_offlineMapInfo['lastDownload'] as DateTime).day}/${(_offlineMapInfo['lastDownload'] as DateTime).month}/${(_offlineMapInfo['lastDownload'] as DateTime).year}',
                                  style: const TextStyle(fontSize: 11, color: Color(0xFF6B7280)),
                                )
                              else
                                const Text('Belum pernah diunduh', style: TextStyle(fontSize: 11, color: Color(0xFF6B7280))),
                            ],
                          ),
                        ),
                        if ((_offlineMapInfo['tileCount'] ?? 0) > 0)
                          IconButton(
                            icon: const Icon(Icons.delete_outline_rounded, color: Colors.red),
                            tooltip: 'Hapus Cache Peta',
                            onPressed: _isDownloadingMap ? null : _clearOfflineMapData,
                          ),
                      ],
                    ),
                  ),
                  const SizedBox(height: 14),
                  Row(
                    children: [
                      Expanded(
                        child: SizedBox(
                          height: 48,
                          child: ElevatedButton.icon(
                            onPressed: _isDownloadingMap ? null : _downloadOfflineMap15Km,
                            icon: _isDownloadingMap
                                ? const SizedBox(
                                    width: 20,
                                    height: 20,
                                    child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white),
                                  )
                                : const Icon(Icons.download_for_offline_rounded),
                            label: Text(_isDownloadingMap ? 'Mengunduh...' : 'Unduh Peta Offline (15 km)'),
                            style: ElevatedButton.styleFrom(
                              backgroundColor: const Color(0xFF4338CA),
                              foregroundColor: Colors.white,
                              shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                            ),
                          ),
                        ),
                      ),
                      if (_isDownloadingMap) ...[
                        const SizedBox(width: 8),
                        OutlinedButton(
                          onPressed: () {
                            setState(() {
                              _mapCancelRequested = true;
                              _mapDownloadStatus = 'Membatalkan...';
                            });
                          },
                          style: OutlinedButton.styleFrom(
                            foregroundColor: Colors.red,
                            side: const BorderSide(color: Colors.red),
                            shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                          ),
                          child: const Text('Batal'),
                        ),
                      ],
                    ],
                  ),
                  if (_isDownloadingMap) ...[
                    const SizedBox(height: 12),
                    ClipRRect(
                      borderRadius: BorderRadius.circular(6),
                      child: LinearProgressIndicator(
                        value: _mapDownloadProgress > 0 ? _mapDownloadProgress : null,
                        minHeight: 8,
                        color: const Color(0xFF4338CA),
                      ),
                    ),
                  ],
                  if (_mapDownloadStatus.isNotEmpty)
                    Padding(
                      padding: const EdgeInsets.only(top: 10),
                      child: Text(
                        _mapDownloadStatus,
                        style: TextStyle(
                          color: _mapDownloadStatus.contains('✓') || _mapDownloadStatus.contains('Berhasil')
                              ? const Color(0xFF16A34A)
                              : _mapDownloadStatus.contains('Gagal')
                                  ? const Color(0xFFDC2626)
                                  : const Color(0xFF312E81),
                          fontWeight: FontWeight.w600,
                          fontSize: 12,
                        ),
                      ),
                    ),
                ],
              ),
            ),
          ),

          const SizedBox(height: 14),

          // 5. Ekspor Data Geotagging
          Card(
            shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
            child: Padding(
              padding: const EdgeInsets.all(18.0),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      Container(
                        padding: const EdgeInsets.all(8),
                        decoration: BoxDecoration(
                          color: const Color(0xFFF3E8FF),
                          borderRadius: BorderRadius.circular(10),
                        ),
                        child: const Icon(Icons.table_chart_rounded, color: Color(0xFF7E22CE), size: 22),
                      ),
                      const SizedBox(width: 12),
                      const Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              'Ekspor Data Geotag',
                              style: TextStyle(fontSize: 16, fontWeight: FontWeight.bold, color: Color(0xFF1F2937)),
                            ),
                            Text(
                              'Simpan data pohon ke file format CSV',
                              style: TextStyle(fontSize: 12, color: Color(0xFF6B7280)),
                            ),
                          ],
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 14),
                  const Text(
                    'Ekspor seluruh rekaman data pohon, titik GPS, dan riwayat pemantauan ke dalam file CSV di penyimpanan perangkat untuk dibuka di Excel atau GIS.',
                    style: TextStyle(fontSize: 13, color: Color(0xFF4B5563)),
                  ),
                  const SizedBox(height: 14),
                  SizedBox(
                    width: double.infinity,
                    height: 48,
                    child: ElevatedButton.icon(
                      onPressed: _isExporting ? null : _exportData,
                      icon: _isExporting
                          ? const SizedBox(
                              width: 20,
                              height: 20,
                              child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white),
                            )
                          : const Icon(Icons.download_rounded, color: Colors.white),
                      label: Text(
                        _isExporting ? 'Mengekspor Data...' : 'Ekspor ke CSV',
                        style: const TextStyle(fontWeight: FontWeight.bold, color: Colors.white),
                      ),
                      style: ElevatedButton.styleFrom(
                        backgroundColor: const Color(0xFF7E22CE),
                        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                      ),
                    ),
                  ),
                  if (_exportStatus.isNotEmpty)
                    Padding(
                      padding: const EdgeInsets.only(top: 10),
                      child: Text(
                        _exportStatus,
                        style: TextStyle(
                          color: _exportStatus.contains('selesai') || _exportStatus.contains('✓')
                              ? const Color(0xFF16A34A)
                              : const Color(0xFFDC2626),
                          fontWeight: FontWeight.w600,
                          fontSize: 12,
                        ),
                      ),
                    ),
                ],
              ),
            ),
          ),

          const SizedBox(height: 14),

          // 6. Stop Project Section
          Card(
            shape: RoundedRectangleBorder(
              borderRadius: BorderRadius.circular(16),
              side: const BorderSide(color: Color(0xFFFCA5A5), width: 1.2),
            ),
            child: Padding(
              padding: const EdgeInsets.all(18.0),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const Row(
                    children: [
                      Icon(Icons.warning_amber_rounded, color: Colors.red, size: 22),
                      SizedBox(width: 8),
                      Text(
                        'Manajemen & Reset Proyek',
                        style: TextStyle(fontSize: 16, fontWeight: FontWeight.bold, color: Color(0xFF991B1B)),
                      ),
                    ],
                  ),
                  const SizedBox(height: 8),
                  const Text(
                    'Hentikan proyek saat ini dan reset database lokal untuk memulai proyek baru.',
                    style: TextStyle(color: Color(0xFF6B7280), fontSize: 13),
                  ),
                  const SizedBox(height: 14),
                  SizedBox(
                    width: double.infinity,
                    height: 48,
                    child: OutlinedButton.icon(
                      onPressed: _stopProject,
                      icon: const Icon(Icons.stop_circle_outlined, color: Colors.red),
                      label: const Text('Hentikan Proyek Ini', style: TextStyle(color: Colors.red, fontWeight: FontWeight.bold)),
                      style: OutlinedButton.styleFrom(
                        side: const BorderSide(color: Colors.red),
                        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                      ),
                    ),
                  ),
                ],
              ),
            ),
          ),

          const SizedBox(height: 14),

          // 7. App Info Section
          Card(
            child: Padding(
              padding: const EdgeInsets.all(18.0),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.center,
                children: [
                  Container(
                    width: 44,
                    height: 44,
                    decoration: BoxDecoration(
                      color: const Color(0xFFE8F5E9),
                      shape: BoxShape.circle,
                    ),
                    child: const Icon(Icons.forest_rounded, color: Color(0xFF2E7D32), size: 24),
                  ),
                  const SizedBox(height: 10),
                  Text('SeedLoc $_appVersionLabel', style: const TextStyle(fontSize: 16, fontWeight: FontWeight.bold, color: Color(0xFF111827))),
                  const SizedBox(height: 4),
                  const Text('Aplikasi Geotagging & Monitoring Presisi Pohon', style: TextStyle(fontSize: 13, color: Color(0xFF4B5563))),
                  const SizedBox(height: 6),
                  const Text('Latsar CPNS Kemenhut 2025', style: TextStyle(fontSize: 12, color: Color(0xFF6B7280))),
                  const SizedBox(height: 14),
                  SizedBox(
                    width: double.infinity,
                    height: 44,
                    child: OutlinedButton.icon(
                      onPressed: _isCheckingUpdate
                          ? null
                          : () async {
                              setState(() => _isCheckingUpdate = true);
                              try {
                                await UpdateService.checkAndPromptUpdate(
                                  context,
                                  silentIfUpToDate: false,
                                );
                              } finally {
                                if (mounted) setState(() => _isCheckingUpdate = false);
                              }
                            },
                      icon: _isCheckingUpdate
                          ? const SizedBox(
                              width: 16,
                              height: 16,
                              child: CircularProgressIndicator(strokeWidth: 2, color: Color(0xFF2E7D32)),
                            )
                          : const Icon(Icons.system_update_rounded, color: Color(0xFF2E7D32)),
                      label: Text(
                        _isCheckingUpdate ? 'Memeriksa Update Server...' : 'Cek Update Aplikasi (OTA)',
                        style: const TextStyle(color: Color(0xFF2E7D32), fontWeight: FontWeight.bold),
                      ),
                      style: OutlinedButton.styleFrom(
                        side: const BorderSide(color: Color(0xFF2E7D32)),
                        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                      ),
                    ),
                  ),
                  const Divider(height: 24),
                  Row(
                    mainAxisAlignment: MainAxisAlignment.center,
                    children: [
                      const Icon(Icons.person_outline_rounded, size: 16, color: Color(0xFF9CA3AF)),
                      const SizedBox(width: 6),
                      Text('Pengembang: Ali Syaifarudin', style: TextStyle(fontSize: 12, color: Colors.grey.shade600)),
                    ],
                  ),
                  const SizedBox(height: 4),
                  Row(
                    mainAxisAlignment: MainAxisAlignment.center,
                    children: [
                      const Icon(Icons.mail_outline_rounded, size: 16, color: Color(0xFF9CA3AF)),
                      const SizedBox(width: 6),
                      Text('alisyaifarudin04@gmail.com', style: TextStyle(fontSize: 12, color: Colors.grey.shade600)),
                    ],
                  ),
                ],
              ),
            ),
          ),
          const SizedBox(height: 16),
        ],
      ),
    );
  }
}