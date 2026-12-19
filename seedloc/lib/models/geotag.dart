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
    );
  }
}
