class Geotag {
  final int? id;
  final int projectId;
  final double latitude;
  final double longitude;
  final String locationName;
  final String timestamp;
  final String itemType;
  final String condition;
  final String details;
  final String photoPath;
  final bool isSynced;
  final String deviceId;
  final int? serverId;
  final String? qrToken;
  final double? heightCm;
  final double? diameterCm;
  final String officerName;
  final String activityMode; // 'penanaman' | 'pemantauan' | 'penilaian'
  final String plotNumber;   // Nomor Plot sampling (terutama untuk Pemantauan & Penilaian)
  final String subType;      // Sub-tipe: 'Tanaman'/'Regenerasi Alam'/'Satwa' atau Fase Penilaian
  final int? countQty;       // Jumlah/frekuensi (untuk Regenerasi Alam / Satwa)

  Geotag({
    this.id,
    required this.projectId,
    required this.latitude,
    required this.longitude,
    required this.locationName,
    required this.timestamp,
    required this.itemType,
    required this.condition,
    required this.details,
    required this.photoPath,
    this.isSynced = false,
    required this.deviceId,
    this.serverId,
    this.qrToken,
    this.heightCm,
    this.diameterCm,
    this.officerName = '',
    this.activityMode = 'penanaman',
    this.plotNumber = '',
    this.subType = '',
    this.countQty,
  });

  Map<String, dynamic> toMap() {
    return {
      'id': id,
      'projectId': projectId,
      'latitude': latitude,
      'longitude': longitude,
      'locationName': locationName,
      'timestamp': timestamp,
      'itemType': itemType,
      'condition': condition,
      'details': details,
      'photoPath': photoPath,
      'isSynced': isSynced ? 1 : 0,
      'deviceId': deviceId,
      'serverId': serverId,
      'qrToken': qrToken,
      'heightCm': heightCm,
      'diameterCm': diameterCm,
      'officerName': officerName,
      'activityMode': activityMode,
      'plotNumber': plotNumber,
      'subType': subType,
      'countQty': countQty,
    };
  }

  factory Geotag.fromMap(Map<String, dynamic> map) {
    return Geotag(
      id: map['id'],
      projectId: map['projectId'],
      latitude: map['latitude'],
      longitude: map['longitude'],
      locationName: map['locationName'],
      timestamp: map['timestamp'],
      itemType: map['itemType'],
      condition: map['condition'],
      details: map['details'],
      photoPath: map['photoPath'],
      isSynced: map['isSynced'] == 1,
      deviceId: map['deviceId'],
      serverId: map['serverId'],
      qrToken: map['qrToken'],
      heightCm: (map['heightCm'] as num?)?.toDouble(),
      diameterCm: (map['diameterCm'] as num?)?.toDouble(),
      officerName: (map['officerName'] ?? '').toString(),
      activityMode: (map['activityMode'] ?? 'penanaman').toString().isNotEmpty
          ? (map['activityMode'] ?? 'penanaman').toString()
          : 'penanaman',
      plotNumber: (map['plotNumber'] ?? '').toString(),
      subType: (map['subType'] ?? '').toString(),
      countQty: (map['countQty'] as num?)?.toInt(),
    );
  }
}
