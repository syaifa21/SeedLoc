import 'dart:convert';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import '../config/app_config.dart';
import '../database/database_helper.dart';
import '../models/project.dart';

class MetadataService {
  static String get _baseUrl => '${AppConfig.baseUrl}/index.php?path=meta';

  static Map<String, String> get _headers => {
        'X-API-KEY': AppConfig.apiKey,
        'Accept': 'application/json',
      };

  static const String _keyTreeTypes = 'meta_tree_types';
  static const String _keyLocations = 'meta_locations';
  static String _keyProjectLoc(int pid) => 'meta_proj_loc_$pid';
  static String _keyProjectOfficers(int pid) => 'meta_proj_officers_$pid';
  static String _keyProjectActivity(int pid) => 'meta_proj_activity_$pid';
  static String _keyProjectGroupId(int pid) => 'meta_proj_group_id_$pid';
  static String _keyProjectGroupName(int pid) => 'meta_proj_group_name_$pid';

  /// 1. Fetch dari API (Otomatis membawa projectId aktif agar mengambil metadata sesuai Group Project
  ///    dan mengunci lokasi penanaman + petugas sesuai setting Admin pada Project ID tersebut)
  static Future<Map<String, dynamic>?> fetchAndSaveMetadata({int? projectId, int? groupId}) async {
    try {
      int resolvedPid = projectId ?? 0;
      if (resolvedPid <= 0) {
        try {
          final projects = await DatabaseHelper().getProjects();
          if (projects.isNotEmpty) {
            resolvedPid = projects.first.projectId;
          }
        } catch (_) {}
      }

      final qp = <String>[];
      if (resolvedPid > 0) qp.add('projectId=$resolvedPid');
      if (groupId != null && groupId > 0) qp.add('groupId=$groupId');
      final String targetUrl = qp.isEmpty ? _baseUrl : '$_baseUrl&${qp.join('&')}';

      final response = await http
          .get(Uri.parse(targetUrl), headers: _headers)
          .timeout(const Duration(seconds: 10));

      if (response.statusCode == 200) {
        final data = json.decode(response.body);
        if (data['success'] == true && data['data'] is Map) {
          final metaMap = Map<String, dynamic>.from(data['data'] as Map);
          final prefs = await SharedPreferences.getInstance();

          final List<String> treeTypes = List<String>.from(metaMap['treeTypes'] ?? []);
          final List<String> locations = List<String>.from(metaMap['locations'] ?? []);

          await prefs.setStringList(_keyTreeTypes, treeTypes);
          await prefs.setStringList(_keyLocations, locations);
          if (resolvedPid > 0) {
            await prefs.setStringList('${_keyTreeTypes}_p$resolvedPid', treeTypes);
            await prefs.setStringList('${_keyLocations}_p$resolvedPid', locations);
          }

          // Jika server mengembalikan detail Project dari Admin, sinkronkan ke SQLite & kunci lokasi/petugas
          if (metaMap['project'] is Map) {
            final pInfo = Map<String, dynamic>.from(metaMap['project'] as Map);
            final int pid = int.tryParse(pInfo['projectId']?.toString() ?? '$resolvedPid') ?? resolvedPid;
            final String actName = (pInfo['activityName'] ?? '').toString().trim();
            final String locName = (pInfo['locationName'] ?? '').toString().trim();
            final String offStr = (pInfo['officers'] ?? '').toString().trim();
            final String status = (pInfo['status'] ?? 'Active').toString().trim();
            final int grpId = int.tryParse(pInfo['groupId']?.toString() ?? '${metaMap['groupId'] ?? 0}') ?? 0;
            final String grpName = (pInfo['groupName'] ?? '').toString().trim();

            if (pid > 0) {
              if (locName.isNotEmpty && locName != '-') {
                await prefs.setString(_keyProjectLoc(pid), locName);
              }
              if (offStr.isNotEmpty && offStr != '-') {
                await prefs.setString(_keyProjectOfficers(pid), offStr);
              }
              if (actName.isNotEmpty) {
                await prefs.setString(_keyProjectActivity(pid), actName);
              }
              if (grpId > 0) {
                await prefs.setInt(_keyProjectGroupId(pid), grpId);
              }
              if (grpName.isNotEmpty) {
                await prefs.setString(_keyProjectGroupName(pid), grpName);
              }

              // Update tabel projects lokal agar tampilan Pengaturan juga sesuai setting Admin
              try {
                final db = DatabaseHelper();
                final existing = await db.getProjects();
                if (existing.any((p) => p.projectId == pid)) {
                  final officersList = offStr.isNotEmpty
                      ? offStr.split(',').map((s) => s.trim()).where((s) => s.isNotEmpty).toList()
                      : <String>['Petugas'];
                  await db.updateProject(Project(
                    projectId: pid,
                    activityName: actName.isNotEmpty ? actName : 'Project #$pid',
                    locationName: locName.isNotEmpty ? locName : '-',
                    officers: officersList,
                    status: status.isNotEmpty ? status : 'Active',
                  ));
                }
              } catch (_) {}
            }
          }
          return metaMap;
        }
      }
    } catch (_) {}
    return null;
  }

  /// 2. Ambil List Jenis Pohon (Sesuai Group Project dari Project ID)
  static Future<List<String>> getTreeTypes({int? projectId}) async {
    final prefs = await SharedPreferences.getInstance();
    if (projectId != null && projectId > 0) {
      final byProj = prefs.getStringList('${_keyTreeTypes}_p$projectId');
      if (byProj != null && byProj.isNotEmpty) return byProj;
    }
    return prefs.getStringList(_keyTreeTypes) ?? ['Saninten (Castanopsis argentea)', 'Lainnya'];
  }

  /// 3. Ambil List Lokasi (Sesuai Group Project dari Project ID)
  static Future<List<String>> getLocations({int? projectId}) async {
    final prefs = await SharedPreferences.getInstance();
    if (projectId != null && projectId > 0) {
      final byProj = prefs.getStringList('${_keyLocations}_p$projectId');
      if (byProj != null && byProj.isNotEmpty) return byProj;
    }
    return prefs.getStringList(_keyLocations) ?? ['Sayangkaak', 'Lainnya'];
  }

  /// 4. Ambil Lokasi Penanaman yang Dikunci Admin untuk Project ID tertentu
  static Future<String?> getLockedProjectLocation(int projectId) async {
    final prefs = await SharedPreferences.getInstance();
    final cached = prefs.getString(_keyProjectLoc(projectId))?.trim();
    if (cached != null && cached.isNotEmpty && cached != '-') {
      return cached;
    }
    try {
      final projects = await DatabaseHelper().getProjects();
      for (final p in projects) {
        if (p.projectId == projectId && p.locationName.trim().isNotEmpty && p.locationName.trim() != '-') {
          return p.locationName.trim();
        }
      }
    } catch (_) {}
    return null;
  }

  /// 5. Ambil Nama Petugas yang Diset Admin pada Project ID tertentu
  static Future<String> getProjectOfficers(int projectId) async {
    final prefs = await SharedPreferences.getInstance();
    final cached = prefs.getString(_keyProjectOfficers(projectId))?.trim();
    if (cached != null && cached.isNotEmpty && cached != '-') {
      return cached;
    }
    try {
      final projects = await DatabaseHelper().getProjects();
      for (final p in projects) {
        if (p.projectId == projectId && p.officers.isNotEmpty) {
          final joined = p.officers.join(', ').trim();
          if (joined.isNotEmpty && joined != '-') return joined;
        }
      }
    } catch (_) {}
    return '';
  }

  /// 6. Ambil ID Group Project untuk Project ID tertentu (untuk validasi QR Blanko per Group Project)
  static Future<int> getProjectGroupId(int projectId) async {
    final prefs = await SharedPreferences.getInstance();
    return prefs.getInt(_keyProjectGroupId(projectId)) ?? 0;
  }

  /// 7. Ambil Nama Group Project untuk Project ID tertentu
  static Future<String> getProjectGroupName(int projectId) async {
    final prefs = await SharedPreferences.getInstance();
    return prefs.getString(_keyProjectGroupName(projectId))?.trim() ?? '';
  }
}
