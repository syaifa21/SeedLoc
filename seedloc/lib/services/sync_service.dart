import 'dart:convert';
import 'dart:io';
import 'package:dio/dio.dart';
import 'package:http/http.dart' as http;
import '../models/geotag.dart';
import '../database/database_helper.dart';

import '../config/app_config.dart';

class SyncService {
  // URL dasar API (dinamis dari AppConfig)
  static String get baseUrl => AppConfig.baseUrl;
  
  // API KEY (dinamis dari AppConfig)
  static String get _apiKey => AppConfig.apiKey;

  final Dio _dio = Dio();

  SyncService() {
    _dio.options.connectTimeout = const Duration(seconds: 30);
    _dio.options.receiveTimeout = const Duration(seconds: 30);
    // Masukkan API Key ke Header Global Dio
    _dio.options.headers = {
      'Content-Type': 'application/json',
      'Accept': 'application/json',
      'X-API-KEY': _apiKey, 
    };
  }

  // Test koneksi ke server (Utama)
  Future<bool> testConnection([String? customUrl, String? customApiKey]) async {
    final targetUrl = customUrl != null ? AppConfig.cleanUrl(customUrl) : baseUrl;
    final targetKey = customApiKey ?? _apiKey;
    try {
      final dio = Dio(BaseOptions(
        connectTimeout: const Duration(seconds: 8),
        receiveTimeout: const Duration(seconds: 8),
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-API-KEY': targetKey,
        },
      ));
      final response = await dio.get('$targetUrl/status'); 
      print('API Status Check: HTTP ${response.statusCode}, Data: ${response.data}');
      return response.statusCode == 200;
    } catch (e) {
      print('Connection test failed: $e');
      return false;
    }
  }

  // --- Alias untuk SettingsScreen ---
  Future<bool> checkConnection([String? customUrl, String? customApiKey]) async {
    return testConnection(customUrl, customApiKey);
  }
  // ------------------------------------------------------------

  // Kunci global: mencegah dua sync berjalan bersamaan (penyebab data dobel/triple)
  static bool _isRunning = false;
  static bool get isSyncRunning => _isRunning;
  static const int _maxRetries = 3;

  /// Menjalankan Auto-Sync antrean di latar belakang jika ada sinyal internet dan ada data belum tersinkron
  Future<int> tryAutoSyncInBackground({
    void Function(int done, int total, String message)? onProgress,
  }) async {
    if (_isRunning) return 0;
    try {
      final dbHelper = DatabaseHelper();
      final unsynced = await dbHelper.getUnsyncedGeotags();
      if (unsynced.isEmpty) return 0;

      final online = await testConnection();
      if (!online) return 0;

      final res = await syncGeotags(onProgress: onProgress);
      return (res['synced'] as int?) ?? 0;
    } catch (_) {
      return 0;
    }
  }

  // Sync semua geotags yang belum tersinkronisasi.
  // onProgress(selesai, total, pesan) dipanggil untuk progress bar.
  Future<Map<String, dynamic>> syncGeotags({void Function(int done, int total, String message)? onProgress}) async {
    if (_isRunning) {
      return {
        'success': false,
        'message': 'Sinkronisasi sedang berjalan, mohon tunggu.',
        'synced': 0,
        'failed': 0,
        'detailedError': null,
      };
    }
    _isRunning = true;
    try {
      return await _doSync(onProgress);
    } finally {
      _isRunning = false;
    }
  }

  Future<Map<String, dynamic>> _doSync(void Function(int, int, String)? onProgress) async {
    DatabaseHelper dbHelper = DatabaseHelper();
    List<Geotag> unsyncedGeotags = await dbHelper.getUnsyncedGeotags();

    if (unsyncedGeotags.isEmpty) {
      return {
        'success': true,
        'message': 'Tidak ada data untuk disinkronkan',
        'synced': 0,
        'failed': 0,
        'detailedError': null,
      };
    }

    int syncedCount = 0;
    int failedCount = 0;
    List<String> errors = [];
    String? lastDetailedError;
    
    print('--- START SYNC: Found ${unsyncedGeotags.length} unsynced geotags ---');
    
    try {
      final int total = unsyncedGeotags.length;
      onProgress?.call(0, total, 'Memulai antrean sinkronisasi ($total pohon)...');
      for (int idx = 0; idx < unsyncedGeotags.length; idx++) {
        final geotag = unsyncedGeotags[idx];
        final int currentNum = idx + 1;
        final String treeLabel = geotag.itemType.isNotEmpty
            ? geotag.itemType
            : (geotag.serverId != null ? 'QR #${geotag.serverId}' : 'ID #${geotag.id}');

        print('Processing Geotag ID: ${geotag.id}');
        onProgress?.call(
          idx,
          total,
          'Mengunggah pohon $currentNum dari $total ($treeLabel)...',
        );
        
        String finalPhotoPath = geotag.photoPath;
        bool localPhotoExists = geotag.photoPath.isNotEmpty && File(geotag.photoPath).existsSync();
        bool isUploadSuccessful = true;

        // 1. UPLOAD FOTO DENGAN AUTO-RETRY (hingga 3x jika sinyal putus-nyambung)
        if (localPhotoExists) {
          print('  > Local photo found. Starting upload...');
          String? uploadedUrl;
          Object? uploadErr;

          for (int attempt = 1; attempt <= _maxRetries; attempt++) {
            try {
              if (attempt > 1) {
                onProgress?.call(
                  idx,
                  total,
                  'Retry foto ($attempt/$_maxRetries) pohon $currentNum/$total ($treeLabel)...',
                );
                await Future.delayed(Duration(milliseconds: 1200 * attempt));
              }
              uploadedUrl = await uploadPhoto(geotag.photoPath);
              if (uploadedUrl != null && uploadedUrl.isNotEmpty) {
                break;
              }
            } catch (e) {
              uploadErr = e;
              print('  > Photo upload attempt $attempt/$_maxRetries failed: $e');
            }
          }

          if (uploadedUrl != null && uploadedUrl.isNotEmpty) {
            finalPhotoPath = uploadedUrl;
            print('  > Photo upload SUCCESS. URL: $uploadedUrl');
            // Simpan URL segera & hapus file lokal, agar jika data JSON gagal tidak perlu upload foto lagi
            await dbHelper.updateGeotag(Geotag(
              id: geotag.id,
              projectId: geotag.projectId,
              latitude: geotag.latitude,
              longitude: geotag.longitude,
              locationName: geotag.locationName,
              timestamp: geotag.timestamp,
              itemType: geotag.itemType,
              condition: geotag.condition,
              details: geotag.details,
              photoPath: finalPhotoPath,
              isSynced: false,
              deviceId: geotag.deviceId,
              serverId: geotag.serverId,
              qrToken: geotag.qrToken,
              heightCm: geotag.heightCm,
              diameterCm: geotag.diameterCm,
              officerName: geotag.officerName,
              activityMode: geotag.activityMode,
              plotNumber: geotag.plotNumber,
              subType: geotag.subType,
              countQty: geotag.countQty,
            ));
            try {
              await File(geotag.photoPath).delete();
            } catch (_) {}
            localPhotoExists = false;
          } else {
            isUploadSuccessful = false;
            failedCount++;
            lastDetailedError = uploadErr?.toString() ?? 'Gagal mengunggah foto setelah $_maxRetries percobaan';
            errors.add('Pohon $treeLabel: Gagal upload foto ($lastDetailedError)');
            print('  > Photo upload FAILED after $_maxRetries attempts. Continuing to next item...');
            // Lanjutkan ke pohon berikutnya tanpa menghentikan antrean!
            continue;
          }
        }
        
        // 2. SYNC GEOTAG DATA DENGAN AUTO-RETRY (hingga 3x)
        Geotag geotagToSync = Geotag(
          id: geotag.id,
          projectId: geotag.projectId,
          latitude: geotag.latitude,
          longitude: geotag.longitude,
          locationName: geotag.locationName,
          timestamp: geotag.timestamp,
          itemType: geotag.itemType,
          condition: geotag.condition,
          details: geotag.details,
          photoPath: finalPhotoPath,
          isSynced: true,
          deviceId: geotag.deviceId,
          serverId: geotag.serverId,
          qrToken: geotag.qrToken,
          heightCm: geotag.heightCm,
          diameterCm: geotag.diameterCm,
          officerName: geotag.officerName,
          activityMode: geotag.activityMode,
          plotNumber: geotag.plotNumber,
          subType: geotag.subType,
          countQty: geotag.countQty,
        );

        bool dataSynced = false;
        Object? dataErr;

        for (int attempt = 1; attempt <= _maxRetries; attempt++) {
          try {
            if (attempt > 1) {
              onProgress?.call(
                idx,
                total,
                'Retry data ($attempt/$_maxRetries) pohon $currentNum/$total ($treeLabel)...',
              );
              await Future.delayed(Duration(milliseconds: 1200 * attempt));
            }
            await _syncSingleGeotag(geotagToSync);
            dataSynced = true;
            break;
          } catch (e) {
            dataErr = e;
            print('  > Geotag data sync attempt $attempt/$_maxRetries failed: $e');
          }
        }

        if (dataSynced) {
          print('  > Geotag data sync SUCCESS for ID: ${geotag.id}');
          if (localPhotoExists && isUploadSuccessful) {
            try {
              await File(geotag.photoPath).delete();
            } catch (_) {}
          }
          await dbHelper.updateGeotag(geotagToSync);
          syncedCount++;
        } else {
          failedCount++;
          lastDetailedError = dataErr?.toString() ?? 'Gagal kirim data setelah $_maxRetries percobaan';
          errors.add('Pohon $treeLabel: Gagal sync data ($lastDetailedError)');
          print('  > Geotag data sync FAILED after $_maxRetries attempts. Continuing...');
        }
      }
      onProgress?.call(total, total, 'Selesai ($syncedCount berhasil, $failedCount tertunda)');

      print('--- SYNC COMPLETE: Success: $syncedCount, Failed: $failedCount ---');

      return {
        'success': failedCount == 0,
        'message': failedCount == 0
            ? 'Sinkronisasi berhasil: $syncedCount data pohon terkirim.'
            : 'Terkirim: $syncedCount data, Tertunda: $failedCount data (akan dicoba ulang otomatis saat sinyal stabil).',
        'synced': syncedCount,
        'failed': failedCount,
        'errors': errors,
        'detailedError': lastDetailedError,
      };
    } catch (e) {
      print('FATAL Sync FAILED: $e');
      return {
        'success': false,
        'message': 'Sinkronisasi gagal total: ${e.toString()}',
        'synced': syncedCount,
        'failed': unsyncedGeotags.length - syncedCount,
        'detailedError': e.toString(),
      };
    }
  }

  // Upload photo to server (HTTP MULTIPART REQUEST dengan timeout)
  Future<String?> uploadPhoto(String filePath) async {
    var request = http.MultipartRequest('POST', Uri.parse('$baseUrl/upload'));

    // PENTING: Tambahkan API Key ke Header Multipart
    request.headers['X-API-KEY'] = _apiKey;
    
    request.files.add(await http.MultipartFile.fromPath('photo', filePath));
    
    try {
      var streamedResponse = await request.send().timeout(const Duration(seconds: 45));
      var response = await http.Response.fromStream(streamedResponse).timeout(const Duration(seconds: 30));
      
      if (response.statusCode == 200) {
        var jsonResponse = jsonDecode(response.body);
        if (jsonResponse['success']) {
          return jsonResponse['url']; // URL foto yang sudah dikompres server
        } else {
          throw Exception('API Error: ${jsonResponse['message']}');
        }
      } else {
        throw Exception('HTTP Error ${response.statusCode}: ${response.body}');
      }
    } catch (e) {
      print('  > Upload FAILED: $e');
      rethrow; 
    }
  }

  // Sync single geotag (DIO REQUEST)
  Future<void> _syncSingleGeotag(Geotag geotag) async {
    // Header X-API-KEY sudah ada di _dio.options.headers (Constructor)
    final response = await _dio.post(
      '$baseUrl/geotags',
      data: {
        'projectId': geotag.projectId,
        'latitude': geotag.latitude,
        'longitude': geotag.longitude,
        'locationName': geotag.locationName,
        'timestamp': geotag.timestamp,
        'itemType': geotag.itemType,
        'condition': geotag.condition,
        'details': geotag.details,
        'photoPath': geotag.photoPath,
        'deviceId': geotag.deviceId,
        if (geotag.serverId != null) 'serverId': geotag.serverId,
        if (geotag.qrToken != null && geotag.qrToken!.isNotEmpty) 'qrToken': geotag.qrToken,
        if (geotag.heightCm != null) 'heightCm': geotag.heightCm,
        if (geotag.diameterCm != null) 'diameterCm': geotag.diameterCm,
        'officerName': geotag.officerName,
        'activityMode': geotag.activityMode,
        if (geotag.plotNumber.isNotEmpty) 'plotNumber': geotag.plotNumber,
        if (geotag.subType.isNotEmpty) 'subType': geotag.subType,
        if (geotag.countQty != null) 'countQty': geotag.countQty,
      },
    );

    if (response.statusCode != 200 || !response.data['success']) {
      throw Exception('Failed to sync geotag: ${response.data['message']}');
    }
  }

  // Get sync statistics
  Future<Map<String, int>> getSyncStats() async {
    try {
      DatabaseHelper dbHelper = DatabaseHelper();
      List<Geotag> allGeotags = await dbHelper.getGeotags();
      List<Geotag> unsyncedGeotags = await dbHelper.getUnsyncedGeotags();
      return {
        'total': allGeotags.length,
        'synced': allGeotags.length - unsyncedGeotags.length,
        'unsynced': unsyncedGeotags.length,
      };
    } catch (e) {
      return {'total': 0, 'synced': 0, 'unsynced': 0};
    }
  }

  // Unduh semua data pohon proyek dari server untuk persiapan kerja offline (Plot Ukur Permanen)
  Future<Map<String, dynamic>> downloadProjectGeotags(int projectId) async {
    try {
      final response = await _dio.get(
        '$baseUrl/geotags',
        queryParameters: {'projectId': projectId},
      );

      if (response.statusCode != 200 || response.data['success'] != true) {
        return {
          'success': false,
          'message': response.data['message'] ?? 'Gagal mengambil data dari server',
          'count': 0,
        };
      }

      final List list = response.data['data'] as List? ?? [];
      DatabaseHelper dbHelper = DatabaseHelper();
      int savedCount = 0;

      for (var item in list) {
        try {
          int? sId = item['serverId'] != null ? int.tryParse(item['serverId'].toString()) : null;
          int? id = item['id'] != null ? int.tryParse(item['id'].toString()) : null;

          Geotag geotag = Geotag(
            id: id,
            projectId: int.parse(item['projectId'].toString()),
            latitude: double.parse(item['latitude'].toString()),
            longitude: double.parse(item['longitude'].toString()),
            locationName: item['locationName']?.toString() ?? '',
            timestamp: item['timestamp']?.toString() ?? '',
            itemType: item['itemType']?.toString() ?? '',
            condition: item['condition']?.toString() ?? 'Hidup',
            details: item['details']?.toString() ?? '',
            photoPath: item['photoPath']?.toString() ?? '',
            isSynced: true,
            deviceId: item['deviceId']?.toString() ?? 'Server',
            serverId: sId,
            qrToken: null,
            heightCm: double.tryParse(item['heightCm']?.toString() ?? ''),
            diameterCm: double.tryParse(item['diameterCm']?.toString() ?? ''),
            officerName: item['officerName']?.toString() ?? '',
            activityMode: (item['activityMode']?.toString() ?? 'penanaman').isNotEmpty
                ? item['activityMode'].toString()
                : 'penanaman',
            plotNumber: item['plotNumber']?.toString() ?? '',
            subType: item['subType']?.toString() ?? '',
            countQty: item['countQty'] != null ? int.tryParse(item['countQty'].toString()) : null,
          );

          await dbHelper.upsertDownloadedGeotag(geotag);
          savedCount++;
        } catch (e) {
          print('Error parsing geotag item: $e');
        }
      }

      // Unduh riwayat pengukuran SEMUA petugas agar bisa dilihat offline (gagal tidak membatalkan unduhan pohon)
      int historyCount = 0;
      try {
        final hRes = await _dio.get('$baseUrl/monitoring', queryParameters: {'projectId': projectId});
        if (hRes.statusCode == 200 && hRes.data['success'] == true) {
          final List hList = hRes.data['data'] as List? ?? [];
          final rows = <Map<String, dynamic>>[];
          for (var h in hList) {
            final qid = int.tryParse(h['qrId']?.toString() ?? '');
            if (qid == null) continue;
            rows.add({
              'projectId': projectId,
              'serverId': qid,
              'timestamp': h['timestamp']?.toString() ?? '',
              'condition': h['condition']?.toString() ?? '',
              'details': h['details']?.toString() ?? '',
              'heightCm': double.tryParse(h['heightCm']?.toString() ?? ''),
              'diameterCm': double.tryParse(h['diameterCm']?.toString() ?? ''),
              'officerName': h['officerName']?.toString() ?? '',
              'deviceId': h['deviceId']?.toString() ?? '',
            });
          }
          await dbHelper.replaceMonitoringHistory(projectId, rows);
          historyCount = rows.length;
        }
      } catch (e) {
        print('Gagal unduh riwayat monitoring: $e');
      }

      return {
        'success': true,
        'message': 'Berhasil mengunduh $savedCount data pohon & $historyCount riwayat pengukuran untuk offline',
        'count': savedCount,
      };
    } catch (e) {
      return {
        'success': false,
        'message': 'Gagal mengunduh: $e',
        'count': 0,
      };
    }
  }

  // Cek status QR online (opsional, fallback jika data lokal belum ada)
  Future<Map<String, dynamic>> checkQrStatus(int serverId, int projectId, String? token) async {
    try {
      final response = await _dio.get(
        '$baseUrl/qr',
        queryParameters: {
          'id': serverId,
          'projectId': projectId,
          if (token != null && token.isNotEmpty) 't': token,
        },
      );
      if (response.statusCode == 200 && response.data['success'] == true) {
        return response.data;
      }
      return {'success': false, 'message': response.data['message'] ?? 'QR tidak valid'};
    } catch (e) {
      return {'success': false, 'message': 'Offline / koneksi gagal: $e'};
    }
  }
}