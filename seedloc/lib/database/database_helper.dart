import 'dart:io';
import 'package:path/path.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';
import '../models/project.dart';
import '../models/geotag.dart';

class DatabaseHelper {
  static final DatabaseHelper _instance = DatabaseHelper._internal();
  static Database? _database;

  factory DatabaseHelper() => _instance;

  DatabaseHelper._internal() {
    // Initialize sqflite for desktop/web
    if (Platform.isWindows || Platform.isLinux || Platform.isMacOS) {
      sqfliteFfiInit();
      databaseFactory = databaseFactoryFfi;
    }
  }

  Future<Database> get database async {
    if (_database != null) return _database!;
    _database = await _initDatabase();
    return _database!;
  }

  Future<Database> _initDatabase() async {
    String path = join(await getDatabasesPath(), 'seedloc.db');
    return await openDatabase(
      path,
      version: 5,
      onCreate: _onCreate,
      onUpgrade: _onUpgrade,
    );
  }

  Future<void> _onUpgrade(Database db, int oldVersion, int newVersion) async {
    if (oldVersion < 2) {
      await db.execute('ALTER TABLE geotags ADD COLUMN serverId INTEGER');
    }
    if (oldVersion < 3) {
      await db.execute('ALTER TABLE geotags ADD COLUMN qrToken TEXT');
    }
    if (oldVersion < 4) {
      await db.execute('ALTER TABLE geotags ADD COLUMN heightCm REAL');
      await db.execute('ALTER TABLE geotags ADD COLUMN diameterCm REAL');
      await db.execute("ALTER TABLE geotags ADD COLUMN officerName TEXT DEFAULT ''");
      await _createMonitoringHistory(db);
    }
    if (oldVersion < 5) {
      await db.execute("ALTER TABLE geotags ADD COLUMN activityMode TEXT DEFAULT 'penanaman'");
      await db.execute("ALTER TABLE geotags ADD COLUMN plotNumber TEXT DEFAULT ''");
      await db.execute("ALTER TABLE geotags ADD COLUMN subType TEXT DEFAULT ''");
      await db.execute("ALTER TABLE geotags ADD COLUMN countQty INTEGER");
    }
  }

  // Cache riwayat pengukuran semua petugas (hasil unduhan server) agar bisa dilihat offline
  Future<void> _createMonitoringHistory(Database db) async {
    await db.execute('''
      CREATE TABLE IF NOT EXISTS monitoring_history(
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        projectId INTEGER,
        serverId INTEGER,
        timestamp TEXT,
        condition TEXT,
        details TEXT,
        heightCm REAL,
        diameterCm REAL,
        officerName TEXT,
        deviceId TEXT
      )
    ''');
    await db.execute('CREATE INDEX IF NOT EXISTS idx_mh_server ON monitoring_history(serverId)');
  }

  Future<void> replaceMonitoringHistory(int projectId, List<Map<String, dynamic>> rows) async {
    Database db = await database;
    await db.transaction((txn) async {
      await txn.delete('monitoring_history', where: 'projectId = ?', whereArgs: [projectId]);
      final batch = txn.batch();
      for (final r in rows) {
        batch.insert('monitoring_history', r);
      }
      await batch.commit(noResult: true);
    });
  }

  Future<List<Map<String, dynamic>>> getRemoteHistoryByServerId(int serverId) async {
    Database db = await database;
    return await db.query(
      'monitoring_history',
      where: 'serverId = ?',
      whereArgs: [serverId],
      orderBy: 'timestamp DESC',
    );
  }

  Future<void> _onCreate(Database db, int version) async {
    await db.execute('''
      CREATE TABLE projects(
        projectId INTEGER PRIMARY KEY,
        activityName TEXT,
        locationName TEXT,
        officers TEXT,
        status TEXT
      )
    ''');

    await db.execute('''
      CREATE TABLE geotags(
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        projectId INTEGER,
        latitude REAL,
        longitude REAL,
        locationName TEXT,
        timestamp TEXT,
        itemType TEXT,
        condition TEXT,
        details TEXT,
        photoPath TEXT,
        isSynced INTEGER,
        deviceId TEXT,
        serverId INTEGER,
        qrToken TEXT,
        heightCm REAL,
        diameterCm REAL,
        officerName TEXT DEFAULT '',
        activityMode TEXT DEFAULT 'penanaman',
        plotNumber TEXT DEFAULT '',
        subType TEXT DEFAULT '',
        countQty INTEGER,
        FOREIGN KEY (projectId) REFERENCES projects (projectId)
      )
    ''');

    // Create indexes for performance
    await db.execute('CREATE INDEX idx_projectId ON geotags(projectId)');
    await db.execute('CREATE INDEX idx_isSynced ON geotags(isSynced)');
    await _createMonitoringHistory(db);
  }

  // Project operations
  Future<int> insertProject(Project project) async {
    Database db = await database;
    return await db.insert('projects', project.toMap());
  }

  Future<List<Project>> getProjects() async {
    Database db = await database;
    final List<Map<String, dynamic>> maps = await db.query('projects');
    return List.generate(maps.length, (i) => Project.fromMap(maps[i]));
  }

  Future<int> updateProject(Project project) async {
    Database db = await database;
    return await db.update(
      'projects',
      project.toMap(),
      where: 'projectId = ?',
      whereArgs: [project.projectId],
    );
  }

  // Geotag operations
  Future<int> insertGeotag(Geotag geotag) async {
    Database db = await database;
    return await db.insert('geotags', geotag.toMap());
  }

  Future<int> updateGeotag(Geotag geotag) async {
    if (geotag.id == null) return 0; // Pastikan ada ID untuk update
    Database db = await database;
    return await db.update(
      'geotags',
      geotag.toMap(),
      where: 'id = ?',
      whereArgs: [geotag.id],
    );
  }

  Future<List<Geotag>> getGeotagsByProject(int projectId) async {
    Database db = await database;
    final List<Map<String, dynamic>> maps = await db.query(
      'geotags',
      where: 'projectId = ?',
      whereArgs: [projectId],
    );
    return List.generate(maps.length, (i) => Geotag.fromMap(maps[i]));
  }

  // Ambil data pohon berdasarkan serverId (ID QR) untuk pemantauan offline PUP
  Future<Geotag?> getGeotagByServerId(int serverId) async {
    Database db = await database;
    final List<Map<String, dynamic>> maps = await db.query(
      'geotags',
      where: 'serverId = ?',
      whereArgs: [serverId],
      orderBy: 'id ASC', // Data induk awal pohon
      limit: 1,
    );
    if (maps.isNotEmpty) {
      return Geotag.fromMap(maps.first);
    }
    return null;
  }

  // Ambil riwayat pemantauan pohon berdasarkan serverId (timeseries data)
  Future<List<Geotag>> getGeotagHistoryByServerId(int serverId) async {
    Database db = await database;
    final List<Map<String, dynamic>> maps = await db.query(
      'geotags',
      where: 'serverId = ?',
      whereArgs: [serverId],
      orderBy: 'timestamp DESC',
    );
    return List.generate(maps.length, (i) => Geotag.fromMap(maps[i]));
  }

  // Simpan / update data pohon yang diunduh dari server untuk persiapan offline
  Future<void> upsertDownloadedGeotag(Geotag geotag) async {
    Database db = await database;
    List<Map<String, dynamic>> existing = [];
    if (geotag.serverId != null) {
      existing = await db.query('geotags', where: 'serverId = ?', whereArgs: [geotag.serverId], limit: 1);
    }
    if (existing.isEmpty && geotag.id != null) {
      existing = await db.query('geotags', where: 'id = ?', whereArgs: [geotag.id], limit: 1);
    }

    if (existing.isNotEmpty) {
      int existingId = existing.first['id'] as int;
      // Hanya update jika data lokal sudah tersinkron (tidak menimpa kerjaan lokal yang belum sync)
      if (existing.first['isSynced'] == 1) {
        Map<String, dynamic> data = geotag.toMap();
        data['id'] = existingId;
        data['isSynced'] = 1;
        await db.update('geotags', data, where: 'id = ?', whereArgs: [existingId]);
      }
    } else {
      Map<String, dynamic> data = geotag.toMap();
      data.remove('id');
      data['isSynced'] = 1;
      await db.insert('geotags', data);
    }
  }

  Future<List<Geotag>> getUnsyncedGeotags() async {
    Database db = await database;
    final List<Map<String, dynamic>> maps = await db.query(
      'geotags',
      where: 'isSynced = ?',
      whereArgs: [0],
    );
    return List.generate(maps.length, (i) => Geotag.fromMap(maps[i]));
  }

  Future<int> updateGeotagSyncStatus(int id, bool isSynced) async {
    Database db = await database;
    return await db.update(
      'geotags',
      {'isSynced': isSynced ? 1 : 0},
      where: 'id = ?',
      whereArgs: [id],
    );
  }

  Future<int> deleteGeotag(int id) async {
    Database db = await database;
    return await db.delete(
      'geotags',
      where: 'id = ?',
      whereArgs: [id],
    );
  }

  Future<List<Geotag>> getGeotags() async {
    Database db = await database;
    final List<Map<String, dynamic>> maps = await db.query('geotags');
    return List.generate(maps.length, (i) => Geotag.fromMap(maps[i]));
  }

  Future<void> clearAllData() async {
    Database db = await database;
    await db.delete('geotags');
    await db.delete('monitoring_history');
    await db.delete('projects');
  }
}