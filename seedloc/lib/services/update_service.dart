import 'dart:io';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:path_provider/path_provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import '../config/app_config.dart';
import '../database/database_helper.dart';
import 'sync_service.dart';

class UpdateService {
  static const MethodChannel _channel = MethodChannel('com.tngc.seedloc/app_updater');
  static bool _hasCheckedInSession = false;

  static const String _prefInstalledSig = 'ota_installed_release_sig';
  static const String _prefInstalledCode = 'ota_installed_version_code';
  static const String _prefInstalledName = 'ota_installed_version_name';

  static String _buildReleaseSignature({
    required int versionCode,
    required String versionName,
    required int fileSize,
    required String releasedAt,
  }) {
    return '${versionCode}_${versionName}_${fileSize}_$releasedAt';
  }

  /// Membaca versi aplikasi saat ini langsung dari Android PackageManager (pubspec.yaml)
  static Future<Map<String, dynamic>> getCurrentAppVersion() async {
    int nativeCode = 1;
    String nativeName = '1.0.7';
    int lastUpdateTime = 0;

    try {
      final res = await _channel.invokeMethod('getAppVersion');
      if (res is Map) {
        nativeCode = int.tryParse(res['versionCode']?.toString() ?? '1') ?? 1;
        nativeName = res['versionName']?.toString() ?? '1.0.7';
        lastUpdateTime = int.tryParse(res['lastUpdateTime']?.toString() ?? '0') ?? 0;
      }
    } catch (_) {}

    // Hitung versionCode turunan dari versionName jika buildNumber di pubspec.yaml lupa dinaikkan
    final parts = nativeName.split('.');
    int derivedCode = 1;
    if (parts.length >= 3) {
      final maj = int.tryParse(parts[0]) ?? 1;
      final min = int.tryParse(parts[1]) ?? 0;
      final pat = int.tryParse(parts[2].replaceAll(RegExp(r'[^0-9]'), '')) ?? 0;
      derivedCode = (maj == 1 && min == 0 && pat > 0) ? pat : (maj * 1000 + min * 100 + pat);
    }
    if (derivedCode > nativeCode) {
      nativeCode = derivedCode;
    }

    try {
      final prefs = await SharedPreferences.getInstance();
      final int savedOtaCode = prefs.getInt(_prefInstalledCode) ?? 0;
      final String? savedOtaName = prefs.getString(_prefInstalledName);

      // Hanya gunakan savedOtaCode jika versionName sama dengan rilis yang sudah dipasang
      if (savedOtaName == nativeName && savedOtaCode > nativeCode) {
        return {
          'versionCode': savedOtaCode,
          'versionName': nativeName,
          'nativeVersionCode': nativeCode,
          'nativeVersionName': nativeName,
          'lastUpdateTime': lastUpdateTime,
        };
      }
    } catch (_) {}

    return {
      'versionCode': nativeCode,
      'versionName': nativeName,
      'nativeVersionCode': nativeCode,
      'nativeVersionName': nativeName,
      'lastUpdateTime': lastUpdateTime,
    };
  }

  /// Simpan penanda bahwa rilis server ini sudah dijalankan proses instalasinya
  static Future<void> markReleaseInstalled({
    required int versionCode,
    required String versionName,
    required int fileSize,
    required String releasedAt,
  }) async {
    try {
      final prefs = await SharedPreferences.getInstance();
      final sig = _buildReleaseSignature(
        versionCode: versionCode,
        versionName: versionName,
        fileSize: fileSize,
        releasedAt: releasedAt,
      );
      await prefs.setString(_prefInstalledSig, sig);
      await prefs.setInt(_prefInstalledCode, versionCode);
      await prefs.setString(_prefInstalledName, versionName);
    } catch (_) {}
  }

  /// Memanggil endpoint API server untuk memeriksa apakah ada rilis APK baru
  static Future<Map<String, dynamic>> checkServerUpdate() async {
    final localVer = await getCurrentAppVersion();
    final int localCode = localVer['versionCode'] as int;
    final String localName = localVer['versionName'] as String;

    final dio = Dio(BaseOptions(
      connectTimeout: const Duration(seconds: 10),
      receiveTimeout: const Duration(seconds: 12),
      headers: {
        'Accept': 'application/json',
        'X-API-KEY': AppConfig.apiKey,
      },
    ));

    final String base = AppConfig.baseUrl;
    final List<String> urlsToTry = [
      '$base/app_version',
      '$base/index.php?path=app_version',
    ];

    Map<String, dynamic>? serverData;
    String? lastErr;

    for (final url in urlsToTry) {
      try {
        final response = await dio.get(url);
        if (response.statusCode == 200 && response.data is Map) {
          serverData = Map<String, dynamic>.from(response.data as Map);
          break;
        }
      } catch (e) {
        lastErr = e.toString();
      }
    }

    if (serverData == null || serverData['success'] != true) {
      return {
        'success': false,
        'hasUpdate': false,
        'localVersionCode': localCode,
        'localVersionName': localName,
        'message': lastErr ?? 'Gagal menghubungi server update',
      };
    }

    final bool hasRelease = serverData['hasRelease'] == true;
    final int serverCode = int.tryParse(serverData['versionCode']?.toString() ?? '1') ?? 1;
    final String serverName = serverData['versionName']?.toString() ?? '1.0.0';
    final String apkUrl = serverData['apkUrl']?.toString() ?? '';
    final String directApkUrl = serverData['directApkUrl']?.toString() ?? apkUrl;
    final int fileSize = int.tryParse(serverData['fileSize']?.toString() ?? '0') ?? 0;
    final String releasedAt = serverData['releasedAt']?.toString() ?? '';

    final String serverSig = _buildReleaseSignature(
      versionCode: serverCode,
      versionName: serverName,
      fileSize: fileSize,
      releasedAt: releasedAt,
    );

    String installedSig = '';
    try {
      final prefs = await SharedPreferences.getInstance();
      installedSig = prefs.getString(_prefInstalledSig) ?? '';
    } catch (_) {}

    // Jika rilis dengan signature persis sama sudah pernah di-install, atau versionName+versionCode sudah sama/lebih tinggi,
    // maka TIDAK ada update baru (mencegah bug loop update berulang-ulang).
    final bool alreadyInstalledThisRelease =
        (installedSig.isNotEmpty && installedSig == serverSig) ||
        (localName == serverName && localCode >= serverCode);

    final bool hasUpdate =
        hasRelease && apkUrl.isNotEmpty && !alreadyInstalledThisRelease && (serverCode > localCode);

    return {
      'success': true,
      'hasUpdate': hasUpdate,
      'hasRelease': hasRelease,
      'localVersionCode': localCode,
      'localVersionName': localName,
      'serverVersionCode': serverCode,
      'serverVersionName': serverName,
      'apkUrl': apkUrl,
      'directApkUrl': directApkUrl,
      'fileSize': fileSize,
      'changelog': serverData['changelog']?.toString() ?? '',
      'forceUpdate': serverData['forceUpdate'] == true,
      'releasedAt': releasedAt,
    };
  }

  /// Otomatis cek update saat aplikasi dibuka (atau saat tombol manual ditekan)
  static Future<void> checkAndPromptUpdate(
    BuildContext context, {
    bool silentIfUpToDate = true,
  }) async {
    if (silentIfUpToDate && _hasCheckedInSession) return;
    _hasCheckedInSession = true;

    final info = await checkServerUpdate();
    if (!context.mounted) return;

    if (info['success'] != true) {
      if (!silentIfUpToDate) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text('Tidak dapat memeriksa update: ${info['message']}'),
            backgroundColor: Colors.red.shade700,
          ),
        );
      }
      return;
    }

    if (info['hasUpdate'] == true) {
      await showUpdateDialog(context, info);
    } else if (!silentIfUpToDate) {
      final bool hasRelease = info['hasRelease'] == true && (info['apkUrl']?.toString().isNotEmpty ?? false);
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            'Aplikasi sudah versi terbaru (v${info['localVersionName']} Build #${info['localVersionCode']})',
          ),
          backgroundColor: const Color(0xFF2E7D32),
          action: hasRelease
              ? SnackBarAction(
                  label: 'Pasang Ulang',
                  textColor: Colors.yellowAccent,
                  onPressed: () {
                    if (context.mounted) {
                      showUpdateDialog(context, info);
                    }
                  },
                )
              : null,
        ),
      );
    }
  }

  /// Membuka installer Android untuk file APK yang sudah diunduh
  static Future<String> triggerInstallApk(String filePath) async {
    try {
      final res = await _channel.invokeMethod('installApk', {'filePath': filePath});
      return res?.toString() ?? 'STARTED';
    } catch (e) {
      throw Exception('Gagal membuka installer APK: $e');
    }
  }

  static String _formatSize(int bytes) {
    if (bytes <= 0) return '';
    final mb = bytes / (1024 * 1024);
    return '${mb.toStringAsFixed(1)} MB';
  }

  /// Menampilkan dialog interaktif download & install APK
  static Future<void> showUpdateDialog(
    BuildContext context,
    Map<String, dynamic> info,
  ) async {
    final bool forceUpdate = info['forceUpdate'] == true;
    final String serverVersionName = info['serverVersionName'] ?? '';
    final int serverVersionCode = info['serverVersionCode'] ?? 1;
    final String localVersionName = info['localVersionName'] ?? '';
    final int localVersionCode = info['localVersionCode'] ?? 1;
    final String changelog = (info['changelog'] ?? '').toString().trim();
    final int fileSize = info['fileSize'] ?? 0;
    final String releasedAt = (info['releasedAt'] ?? '').toString();

    int unsyncedCount = 0;
    try {
      unsyncedCount = (await DatabaseHelper().getUnsyncedGeotags()).length;
    } catch (_) {}
    if (!context.mounted) return;

    bool isDownloading = false;
    bool isSyncingBeforeUpdate = false;
    double progress = 0.0;
    String statusText = '';
    String? downloadedFilePath;
    bool needPermissionRetry = false;
    CancelToken? cancelToken;

    await showDialog(
      context: context,
      barrierDismissible: !forceUpdate,
      builder: (dialogCtx) {
        return StatefulBuilder(
          builder: (ctx, setDialogState) {
            Future<void> startDownloadAndInstall() async {
              // 0. CEK & AMANKAN DATA BELUM SYNC SEBELUM UPDATE
              try {
                final unsyncedList = await DatabaseHelper().getUnsyncedGeotags();
                if (unsyncedList.isNotEmpty) {
                  setDialogState(() {
                    isSyncingBeforeUpdate = true;
                    unsyncedCount = unsyncedList.length;
                    statusText = 'Mengamankan ${unsyncedList.length} data lapangan ke server sebelum update...';
                  });
                  await SyncService().syncGeotags(
                    onProgress: (done, total, status) {
                      if (!dialogCtx.mounted) return;
                      setDialogState(() {
                        progress = total > 0 ? done / total : 0.0;
                        statusText = 'Sync data ($done/$total): $status';
                      });
                    },
                  );
                  final remaining = await DatabaseHelper().getUnsyncedGeotags();
                  if (remaining.isNotEmpty) {
                    setDialogState(() {
                      isSyncingBeforeUpdate = false;
                      unsyncedCount = remaining.length;
                      progress = 0.0;
                      statusText = 'Gagal mengamankan ${remaining.length} data ke server. Cek internet lalu tekan "Update Sekarang" lagi.';
                    });
                    return;
                  }
                  setDialogState(() {
                    isSyncingBeforeUpdate = false;
                    unsyncedCount = 0;
                    progress = 0.0;
                  });
                }
              } catch (e) {
                setDialogState(() {
                  isSyncingBeforeUpdate = false;
                  statusText = 'Gagal memeriksa/sinkron data sebelum update: $e';
                });
                return;
              }

              // Jika sudah terunduh (misal setelah memberikan izin install unknown apps), langsung install
              if (downloadedFilePath != null && File(downloadedFilePath!).existsSync()) {
                try {
                  final res = await triggerInstallApk(downloadedFilePath!);
                  if (res == 'NEED_PERMISSION') {
                    setDialogState(() {
                      needPermissionRetry = true;
                      statusText = 'Silakan aktifkan izin "Install aplikasi tidak dikenal" lalu tekan Pasang APK kembali.';
                    });
                  } else {
                    await markReleaseInstalled(
                      versionCode: serverVersionCode,
                      versionName: serverVersionName,
                      fileSize: fileSize,
                      releasedAt: releasedAt,
                    );
                  }
                } catch (e) {
                  setDialogState(() => statusText = e.toString());
                }
                return;
              }

              setDialogState(() {
                isDownloading = true;
                needPermissionRetry = false;
                progress = 0.0;
                statusText = 'Menyiapkan unduhan APK...';
              });

              try {
                Directory? dir;
                try {
                  dir = await getExternalStorageDirectory();
                } catch (_) {}
                dir ??= await getTemporaryDirectory();
                final savePath = '${dir.path}/SeedLoc_update_v${serverVersionName}_b$serverVersionCode.apk';
                final file = File(savePath);
                if (file.existsSync()) {
                  await file.delete();
                }

                cancelToken = CancelToken();
                final dio = Dio(BaseOptions(
                  connectTimeout: const Duration(seconds: 30),
                  receiveTimeout: const Duration(minutes: 15),
                  headers: {'X-API-KEY': AppConfig.apiKey},
                ));

                final String apiApkUrl = info['apkUrl']?.toString() ?? '';
                final String directApkUrl = info['directApkUrl']?.toString() ?? '';
                // Utamakan directApkUrl (static file server, bebas timeout PHP) lalu fallback ke apiApkUrl
                final List<String> candidateUrls = [
                  if (directApkUrl.isNotEmpty) directApkUrl,
                  if (apiApkUrl.isNotEmpty && apiApkUrl != directApkUrl) apiApkUrl,
                ];

                Future<void> verifyDownloadedApk(File f) async {
                  if (!f.existsSync()) {
                    throw Exception('File APK gagal disimpan.');
                  }
                  final int len = f.lengthSync();
                  if (len < 102400) {
                    throw Exception('Ukuran file terlalu kecil (${_formatSize(len)}), bukan paket APK yang valid.');
                  }
                  if (fileSize > 0 && len != fileSize) {
                    throw Exception('Unduhan terputus di tengah jalan (${_formatSize(len)} dari ${_formatSize(fileSize)}).');
                  }
                  // Cek magic header ZIP/APK: PK\x03\x04 (0x50, 0x4B, 0x03, 0x04)
                  final raf = await f.open(mode: FileMode.read);
                  final header = await raf.read(4);
                  await raf.close();
                  if (header.length < 4 || header[0] != 0x50 || header[1] != 0x4B || header[2] != 0x03 || header[3] != 0x04) {
                    throw Exception('File yang terunduh bukan arsip APK yang valid.');
                  }
                }

                Future<void> downloadFrom(String targetUrl) async {
                  final f = File(savePath);
                  if (f.existsSync()) await f.delete();
                  await dio.download(
                    targetUrl,
                    savePath,
                    cancelToken: cancelToken,
                    onReceiveProgress: (received, total) {
                      final totalBytes = total > 0 ? total : (fileSize > 0 ? fileSize : -1);
                      setDialogState(() {
                        if (totalBytes > 0) {
                          progress = (received / totalBytes).clamp(0.0, 1.0);
                          statusText =
                              'Mengunduh: ${(progress * 100).toStringAsFixed(0)}% (${_formatSize(received)} / ${_formatSize(totalBytes)})';
                        } else {
                          statusText = 'Mengunduh: ${_formatSize(received)}...';
                        }
                      });
                    },
                  );
                  await verifyDownloadedApk(File(savePath));
                }

                Object? lastDlError;
                bool downloadSuccess = false;
                for (final url in candidateUrls) {
                  try {
                    await downloadFrom(url);
                    downloadSuccess = true;
                    break;
                  } catch (e) {
                    lastDlError = e;
                    if (e is DioException && CancelToken.isCancel(e)) {
                      rethrow;
                    }
                  }
                }
                if (!downloadSuccess) {
                  throw lastDlError ?? Exception('Gagal mengunduh file APK dari server.');
                }

                setDialogState(() {
                  isDownloading = false;
                  progress = 1.0;
                  downloadedFilePath = savePath;
                  statusText = 'Unduhan selesai! Membuka installer Android...';
                });

                final installState = await triggerInstallApk(savePath);
                if (installState == 'NEED_PERMISSION') {
                  setDialogState(() {
                    needPermissionRetry = true;
                    statusText =
                        'Izinkan "Install dari sumber ini" pada pengaturan yang terbuka, lalu klik tombol Pasang di bawah.';
                  });
                } else {
                  await markReleaseInstalled(
                    versionCode: serverVersionCode,
                    versionName: serverVersionName,
                    fileSize: fileSize,
                    releasedAt: releasedAt,
                  );
                }
              } catch (e) {
                if (CancelToken.isCancel(e as DioException? ?? DioException(requestOptions: RequestOptions()))) {
                  setDialogState(() {
                    isDownloading = false;
                    statusText = 'Unduhan dibatalkan.';
                  });
                } else {
                  setDialogState(() {
                    isDownloading = false;
                    statusText = 'Gagal mengunduh update: $e';
                  });
                }
              }
            }

            return PopScope(
              canPop: !forceUpdate && !isDownloading,
              child: AlertDialog(
                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18)),
                titlePadding: const EdgeInsets.fromLTRB(20, 20, 20, 8),
                contentPadding: const EdgeInsets.fromLTRB(20, 8, 20, 16),
                title: Row(
                  children: [
                    Container(
                      padding: const EdgeInsets.all(10),
                      decoration: BoxDecoration(
                        color: const Color(0xFFE8F5E9),
                        borderRadius: BorderRadius.circular(12),
                      ),
                      child: const Icon(Icons.system_update_rounded, color: Color(0xFF2E7D32), size: 26),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          const Text(
                            'Update Aplikasi Tersedia',
                            style: TextStyle(fontSize: 17, fontWeight: FontWeight.bold, color: Color(0xFF111827)),
                          ),
                          Text(
                            'v$localVersionName (#$localVersionCode)  ➔  v$serverVersionName (#$serverVersionCode)',
                            style: const TextStyle(fontSize: 12, color: Color(0xFF2E7D32), fontWeight: FontWeight.w700),
                          ),
                        ],
                      ),
                    ),
                  ],
                ),
                content: SingleChildScrollView(
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      if (forceUpdate)
                        Container(
                          width: double.infinity,
                          margin: const EdgeInsets.only(bottom: 10),
                          padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
                          decoration: BoxDecoration(
                            color: const Color(0xFFFEF3C7),
                            borderRadius: BorderRadius.circular(8),
                            border: Border.all(color: const Color(0xFFFDE68A)),
                          ),
                          child: const Row(
                            children: [
                              Icon(Icons.info_outline_rounded, size: 16, color: Color(0xFFB45309)),
                              SizedBox(width: 6),
                              Expanded(
                                child: Text(
                                  'Pembaruan penting — wajib di-install untuk sinkronisasi data lapangan.',
                                  style: TextStyle(fontSize: 11.5, color: Color(0xFF92400E), fontWeight: FontWeight.w600),
                                ),
                              ),
                            ],
                          ),
                        ),
                      if (fileSize > 0)
                        Padding(
                          padding: const EdgeInsets.only(bottom: 8),
                          child: Text(
                            'Ukuran Paket: ${_formatSize(fileSize)} • Data offline lokal tetap aman',
                            style: const TextStyle(fontSize: 12, color: Color(0xFF6B7280)),
                          ),
                        ),
                      const Text(
                        'Apa yang baru:',
                        style: TextStyle(fontSize: 12.5, fontWeight: FontWeight.bold, color: Color(0xFF374151)),
                      ),
                      const SizedBox(height: 6),
                      Container(
                        width: double.infinity,
                        padding: const EdgeInsets.all(12),
                        decoration: BoxDecoration(
                          color: const Color(0xFFF8FAFC),
                          borderRadius: BorderRadius.circular(10),
                          border: Border.all(color: const Color(0xFFE2E8F0)),
                        ),
                        child: Text(
                          changelog.isNotEmpty ? changelog : '- Pembaruan sistem & peningkatan performa aplikasi.',
                          style: const TextStyle(fontSize: 12.5, color: Color(0xFF334155), height: 1.4),
                        ),
                      ),
                      if (unsyncedCount > 0) ...[
                        const SizedBox(height: 12),
                        Container(
                          width: double.infinity,
                          padding: const EdgeInsets.all(10),
                          decoration: BoxDecoration(
                            color: const Color(0xFFFEF3C7),
                            borderRadius: BorderRadius.circular(10),
                            border: Border.all(color: const Color(0xFFFCD34D)),
                          ),
                          child: Row(
                            children: [
                              const Icon(Icons.warning_amber_rounded, color: Color(0xFFB45309), size: 20),
                              const SizedBox(width: 8),
                              Expanded(
                                child: Text(
                                  'Ada $unsyncedCount data lapangan belum sync. Sistem akan otomatis mengamankan data ke server sebelum mengunduh update.',
                                  style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: Color(0xFF92400E)),
                                ),
                              ),
                            ],
                          ),
                        ),
                      ],
                      if (isDownloading || isSyncingBeforeUpdate || statusText.isNotEmpty) ...[
                        const SizedBox(height: 14),
                        if (isDownloading || isSyncingBeforeUpdate)
                          ClipRRect(
                            borderRadius: BorderRadius.circular(6),
                            child: LinearProgressIndicator(
                              value: progress > 0 ? progress : null,
                              minHeight: 8,
                              color: const Color(0xFF2E7D32),
                              backgroundColor: const Color(0xFFE2E8F0),
                            ),
                          ),
                        const SizedBox(height: 8),
                        Text(
                          statusText,
                          style: TextStyle(
                            fontSize: 12,
                            fontWeight: FontWeight.w600,
                            color: statusText.contains('Gagal')
                                ? Colors.red.shade700
                                : const Color(0xFF1B5E20),
                          ),
                        ),
                      ],
                    ],
                  ),
                ),
                actionsPadding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
                actions: [
                  if (!forceUpdate && !isDownloading && !isSyncingBeforeUpdate)
                    TextButton(
                      onPressed: () => Navigator.of(dialogCtx).pop(),
                      child: const Text('Nanti Saja', style: TextStyle(color: Color(0xFF64748B))),
                    ),
                  if (isDownloading)
                    TextButton(
                      onPressed: () {
                        cancelToken?.cancel('Dibatalkan pengguna');
                      },
                      child: const Text('Batal', style: TextStyle(color: Colors.red)),
                    ),
                  ElevatedButton.icon(
                    onPressed: (isDownloading || isSyncingBeforeUpdate) ? null : startDownloadAndInstall,
                    icon: Icon(
                      needPermissionRetry || downloadedFilePath != null
                          ? Icons.install_mobile_rounded
                          : Icons.download_rounded,
                      size: 18,
                    ),
                    label: Text(
                      needPermissionRetry || downloadedFilePath != null
                          ? 'Pasang APK Sekarang'
                          : 'Update Sekarang',
                    ),
                    style: ElevatedButton.styleFrom(
                      backgroundColor: const Color(0xFF2E7D32),
                      foregroundColor: Colors.white,
                      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 11),
                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                    ),
                  ),
                ],
              ),
            );
          },
        );
      },
    );
  }
}

