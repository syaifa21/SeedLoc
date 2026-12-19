import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'dart:io';
import 'dart:async';
import 'dart:math' as math;
import 'package:flutter_compass/flutter_compass.dart';
import 'package:geolocator/geolocator.dart';
import '../models/geotag.dart';
import '../services/location_service.dart';

class GeotagDetailScreen extends StatefulWidget {
  final Geotag geotag;

  const GeotagDetailScreen({super.key, required this.geotag});

  @override
  State<GeotagDetailScreen> createState() => _GeotagDetailScreenState();
}

class _GeotagDetailScreenState extends State<GeotagDetailScreen> {
  Position? _currentPosition;
  String _currentAccuracy = '--';
  Timer? _locationTimer;
  double? _compassHeading;
  StreamSubscription<CompassEvent>? _compassSub;

  @override
  void initState() {
    super.initState();
    _startLocationTracking();
    try {
      _compassSub = FlutterCompass.events?.listen((event) {
        if (mounted && event.heading != null) {
          setState(() => _compassHeading = event.heading);
        }
      });
    } catch (_) {}
  }

  @override
  void dispose() {
    _locationTimer?.cancel();
    _compassSub?.cancel();
    super.dispose();
  }

  void _startLocationTracking() {
    _locationTimer = Timer.periodic(const Duration(seconds: 2), (timer) async {
      try {
        Position position = await LocationService.getCurrentPosition();
        if (mounted) {
          setState(() {
            _currentPosition = position;
            _currentAccuracy = '${position.accuracy.toStringAsFixed(1)} m';
          });
        }
      } catch (e) {
        if (mounted) {
          setState(() {
            _currentAccuracy = 'Error';
          });
        }
      }
    });
  }

  @override
  Widget build(BuildContext context) {
    bool hasPhoto = widget.geotag.photoPath.isNotEmpty && File(widget.geotag.photoPath).existsSync();

    // Hitung jarak & arah kompas real-time dari posisi pengguna sekarang ke titik tersimpan
    String distanceText = '--';
    double? targetBearingDeg;
    if (_currentPosition != null) {
      double dist = LocationService.calculateDistance(
        _currentPosition!.latitude,
        _currentPosition!.longitude,
        widget.geotag.latitude,
        widget.geotag.longitude,
      );
      if (dist < 1000) {
        distanceText = '${dist.toStringAsFixed(1)} meter';
      } else {
        distanceText = '${(dist / 1000).toStringAsFixed(2)} km';
      }
      final rawBearing = Geolocator.bearingBetween(
        _currentPosition!.latitude,
        _currentPosition!.longitude,
        widget.geotag.latitude,
        widget.geotag.longitude,
      );
      targetBearingDeg = (rawBearing + 360.0) % 360.0;
    }

    return Scaffold(
      backgroundColor: const Color(0xFFF6F8F6),
      appBar: AppBar(
        title: const Text('Detail Data Geotag'),
      ),
      body: SingleChildScrollView(
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            // 1. Photo Hero Banner
            if (hasPhoto)
              Card(
                margin: EdgeInsets.zero,
                clipBehavior: Clip.antiAlias,
                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
                child: Stack(
                  children: [
                    Image.file(
                      File(widget.geotag.photoPath),
                      width: double.infinity,
                      height: 240,
                      fit: BoxFit.cover,
                    ),
                    Positioned(
                      bottom: 0,
                      left: 0,
                      right: 0,
                      child: Container(
                        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 10),
                        decoration: BoxDecoration(
                          gradient: LinearGradient(
                            begin: Alignment.bottomCenter,
                            end: Alignment.topCenter,
                            colors: [
                              Colors.black.withOpacity(0.8),
                              Colors.transparent,
                            ],
                          ),
                        ),
                        child: Row(
                          children: [
                            const Icon(Icons.photo_camera_rounded, color: Colors.white, size: 16),
                            const SizedBox(width: 8),
                            Expanded(
                              child: Text(
                                widget.geotag.photoPath.split('/').last,
                                style: const TextStyle(color: Colors.white, fontSize: 12),
                                overflow: TextOverflow.ellipsis,
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                  ],
                ),
              )
            else
              Card(
                margin: EdgeInsets.zero,
                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
                color: const Color(0xFFE8F5E9),
                child: Padding(
                  padding: const EdgeInsets.symmetric(vertical: 36),
                  child: Column(
                    children: [
                      Icon(Icons.forest_rounded, size: 64, color: Colors.green.shade700),
                      const SizedBox(height: 10),
                      Text(
                        'Tidak ada foto tersimpan',
                        style: TextStyle(color: Colors.green.shade900, fontWeight: FontWeight.w500),
                      ),
                    ],
                  ),
                ),
              ),

            const SizedBox(height: 16),

            // 2. Identification & Condition Header Card
            Card(
              margin: EdgeInsets.zero,
              child: Padding(
                padding: const EdgeInsets.all(18.0),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Expanded(
                          child: Text(
                            widget.geotag.itemType.isNotEmpty ? widget.geotag.itemType : 'Tanaman Tanpa Nama',
                            style: const TextStyle(
                              fontSize: 22,
                              fontWeight: FontWeight.bold,
                              color: Color(0xFF111827),
                            ),
                          ),
                        ),
                        if (widget.geotag.serverId != null)
                          Container(
                            padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
                            decoration: BoxDecoration(
                              color: const Color(0xFFE0F2FE),
                              borderRadius: BorderRadius.circular(8),
                            ),
                            child: Text(
                              'PUP #${widget.geotag.serverId}',
                              style: const TextStyle(
                                fontSize: 12,
                                fontWeight: FontWeight.bold,
                                color: Color(0xFF0369A1),
                              ),
                            ),
                          ),
                      ],
                    ),
                    const SizedBox(height: 12),
                    Wrap(
                      spacing: 8,
                      runSpacing: 8,
                      children: [
                        // Condition pill
                        Container(
                          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
                          decoration: BoxDecoration(
                            color: _getConditionColor(widget.geotag.condition).withOpacity(0.12),
                            borderRadius: BorderRadius.circular(20),
                            border: Border.all(color: _getConditionColor(widget.geotag.condition).withOpacity(0.5)),
                          ),
                          child: Row(
                            mainAxisSize: MainAxisSize.min,
                            children: [
                              Container(
                                width: 8,
                                height: 8,
                                decoration: BoxDecoration(
                                  shape: BoxShape.circle,
                                  color: _getConditionColor(widget.geotag.condition),
                                ),
                              ),
                              const SizedBox(width: 6),
                              Text(
                                'Kondisi: ${widget.geotag.condition}',
                                style: TextStyle(
                                  color: _getConditionColor(widget.geotag.condition),
                                  fontWeight: FontWeight.bold,
                                  fontSize: 12,
                                ),
                              ),
                            ],
                          ),
                        ),
                        // Sync status pill
                        Container(
                          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
                          decoration: BoxDecoration(
                            color: widget.geotag.isSynced ? const Color(0xFFE8F5E9) : const Color(0xFFFFF7ED),
                            borderRadius: BorderRadius.circular(20),
                            border: Border.all(
                              color: widget.geotag.isSynced ? const Color(0xFFA5D6A7) : const Color(0xFFFFCC80),
                            ),
                          ),
                          child: Row(
                            mainAxisSize: MainAxisSize.min,
                            children: [
                              Icon(
                                widget.geotag.isSynced ? Icons.cloud_done_rounded : Icons.cloud_upload_outlined,
                                size: 14,
                                color: widget.geotag.isSynced ? const Color(0xFF2E7D32) : const Color(0xFFEA580C),
                              ),
                              const SizedBox(width: 6),
                              Text(
                                widget.geotag.isSynced ? 'Tersinkron ke Server' : 'Tersimpan Lokal',
                                style: TextStyle(
                                  fontSize: 12,
                                  fontWeight: FontWeight.bold,
                                  color: widget.geotag.isSynced ? const Color(0xFF2E7D32) : const Color(0xFFEA580C),
                                ),
                              ),
                            ],
                          ),
                        ),
                      ],
                    ),
                  ],
                ),
              ),
            ),

            const SizedBox(height: 14),

            // 3. Saved Location Card (with Copy Coordinates action)
            Card(
              margin: EdgeInsets.zero,
              child: Padding(
                padding: const EdgeInsets.all(18.0),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Row(
                      children: [
                        Icon(Icons.pin_drop_rounded, color: Color(0xFF2E7D32), size: 20),
                        SizedBox(width: 8),
                        Text(
                          'Lokasi & Koordinat Titik',
                          style: TextStyle(fontSize: 16, fontWeight: FontWeight.bold, color: Color(0xFF1F2937)),
                        ),
                      ],
                    ),
                    const Divider(height: 22),
                    // Coordinate with copy chip
                    Container(
                      padding: const EdgeInsets.all(12),
                      decoration: BoxDecoration(
                        color: const Color(0xFFF9FAFB),
                        borderRadius: BorderRadius.circular(12),
                        border: Border.all(color: const Color(0xFFE5E7EB)),
                      ),
                      child: Row(
                        children: [
                          const Icon(Icons.my_location_rounded, size: 20, color: Color(0xFF4B5563)),
                          const SizedBox(width: 10),
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                const Text('Koordinat GPS:', style: TextStyle(fontSize: 11, color: Color(0xFF6B7280))),
                                Text(
                                  '${widget.geotag.latitude.toStringAsFixed(6)}, ${widget.geotag.longitude.toStringAsFixed(6)}',
                                  style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 14, color: Color(0xFF111827)),
                                ),
                              ],
                            ),
                          ),
                          IconButton(
                            icon: const Icon(Icons.copy_rounded, size: 18, color: Color(0xFF2E7D32)),
                            tooltip: 'Salin Koordinat',
                            onPressed: () {
                              Clipboard.setData(ClipboardData(
                                text: '${widget.geotag.latitude.toStringAsFixed(6)}, ${widget.geotag.longitude.toStringAsFixed(6)}',
                              ));
                              ScaffoldMessenger.of(context).showSnackBar(
                                const SnackBar(content: Text('Koordinat berhasil disalin ke clipboard!')),
                              );
                            },
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(height: 12),
                    _buildInfoRow(
                      'Mode Kegiatan',
                      widget.geotag.activityMode == 'pemantauan'
                          ? '2. Pemantauan'
                          : (widget.geotag.activityMode == 'penilaian' ? '3. Penilaian' : '1. Penanaman'),
                    ),
                    if (widget.geotag.plotNumber.isNotEmpty)
                      _buildInfoRow('Nomor Plot', widget.geotag.plotNumber),
                    if (widget.geotag.subType.isNotEmpty)
                      _buildInfoRow(
                        widget.geotag.activityMode == 'penilaian' ? 'Fase Penilaian' : 'Kategori',
                        widget.geotag.subType,
                      ),
                    if (widget.geotag.countQty != null)
                      _buildInfoRow('Jumlah / Frekuensi', '${widget.geotag.countQty} individu'),
                    _buildInfoRow('Lokasi / Blok', widget.geotag.locationName.isNotEmpty ? widget.geotag.locationName : '-'),
                    _buildInfoRow('Device ID', widget.geotag.deviceId.isNotEmpty ? widget.geotag.deviceId : '-'),
                    if (widget.geotag.qrToken != null && widget.geotag.qrToken!.isNotEmpty)
                      _buildInfoRow('QR Token', widget.geotag.qrToken!),
                  ],
                ),
              ),
            ),

            const SizedBox(height: 14),

            // 4. Live GPS Proximity Tracker Card
            Card(
              margin: EdgeInsets.zero,
              color: const Color(0xFFF0FDF4),
              shape: RoundedRectangleBorder(
                borderRadius: BorderRadius.circular(16),
                side: const BorderSide(color: Color(0xFFBBF7D0)),
              ),
              child: Padding(
                padding: const EdgeInsets.all(16.0),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      children: [
                        const Icon(Icons.radar_rounded, color: Color(0xFF16A34A), size: 20),
                        const SizedBox(width: 8),
                        const Text(
                          'Radar Jarak Real-Time',
                          style: TextStyle(fontSize: 15, fontWeight: FontWeight.bold, color: Color(0xFF166534)),
                        ),
                        const Spacer(),
                        Container(
                          padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
                          decoration: BoxDecoration(
                            color: const Color(0xFFDCFCE7),
                            borderRadius: BorderRadius.circular(10),
                          ),
                          child: const Text('Live GPS 2s', style: TextStyle(fontSize: 10, fontWeight: FontWeight.bold, color: Color(0xFF15803D))),
                        ),
                      ],
                    ),
                    const SizedBox(height: 12),
                    Row(
                      mainAxisAlignment: MainAxisAlignment.spaceBetween,
                      children: [
                        const Text('Jarak dari posisi Anda:', style: TextStyle(fontSize: 13, color: Color(0xFF374151))),
                        Text(
                          distanceText,
                          style: const TextStyle(fontSize: 16, fontWeight: FontWeight.bold, color: Color(0xFF15803D)),
                        ),
                      ],
                    ),
                    const SizedBox(height: 6),
                    Row(
                      mainAxisAlignment: MainAxisAlignment.spaceBetween,
                      children: [
                        const Text('Akurasi sinyal saat ini:', style: TextStyle(fontSize: 12, color: Color(0xFF6B7280))),
                        Text(_currentAccuracy, style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600)),
                      ],
                    ),
                    if (targetBearingDeg != null) ...[
                      const Divider(height: 20),
                      Row(
                        children: [
                          Container(
                            width: 48,
                            height: 48,
                            decoration: BoxDecoration(
                              color: Colors.white,
                              shape: BoxShape.circle,
                              border: Border.all(color: const Color(0xFF86EFAC), width: 1.5),
                            ),
                            child: Center(
                              child: Transform.rotate(
                                angle: (((_compassHeading != null ? (targetBearingDeg - _compassHeading!) : targetBearingDeg)) * math.pi) / 180.0,
                                child: const Icon(Icons.navigation_rounded, color: Color(0xFF15803D), size: 28),
                              ),
                            ),
                          ),
                          const SizedBox(width: 12),
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(
                                  'Arah Target: ${targetBearingDeg.toStringAsFixed(0)}°',
                                  style: const TextStyle(fontSize: 13.5, fontWeight: FontWeight.bold, color: Color(0xFF166534)),
                                ),
                                Text(
                                  _compassHeading != null
                                      ? 'Putar HP mengikuti panah hijau menuju titik pohon/plot'
                                      : 'Arah sudut dari Utara sejati (kompas HP tidak aktif)',
                                  style: const TextStyle(fontSize: 11.5, color: Color(0xFF4B5563)),
                                ),
                              ],
                            ),
                          ),
                        ],
                      ),
                    ],
                  ],
                ),
              ),
            ),

            const SizedBox(height: 14),

            // 5. Timestamp Information Card
            Card(
              margin: EdgeInsets.zero,
              child: Padding(
                padding: const EdgeInsets.all(18.0),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Row(
                      children: [
                        Icon(Icons.calendar_today_rounded, color: Color(0xFF2E7D32), size: 18),
                        SizedBox(width: 8),
                        Text(
                          'Informasi Waktu Perekaman',
                          style: TextStyle(fontSize: 15, fontWeight: FontWeight.bold, color: Color(0xFF1F2937)),
                        ),
                      ],
                    ),
                    const Divider(height: 20),
                    _buildInfoRow('Waktu Lokal', _formatDateTime(widget.geotag.timestamp)),
                    _buildInfoRow('Timestamp ISO', widget.geotag.timestamp),
                  ],
                ),
              ),
            ),

            const SizedBox(height: 14),

            // 6. Details / Notes Card
            Card(
              margin: EdgeInsets.zero,
              child: Padding(
                padding: const EdgeInsets.all(18.0),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Row(
                      children: [
                        Icon(Icons.notes_rounded, color: Color(0xFF2E7D32), size: 20),
                        SizedBox(width: 8),
                        Text(
                          'Catatan Lapangan & Pertumbuhan',
                          style: TextStyle(fontSize: 15, fontWeight: FontWeight.bold, color: Color(0xFF1F2937)),
                        ),
                      ],
                    ),
                    const Divider(height: 20),
                    Text(
                      widget.geotag.details.isNotEmpty ? widget.geotag.details : 'Tidak ada catatan tambahan untuk tanaman ini.',
                      style: TextStyle(
                        fontSize: 14,
                        color: widget.geotag.details.isNotEmpty ? const Color(0xFF374151) : Colors.grey.shade500,
                        fontStyle: widget.geotag.details.isNotEmpty ? FontStyle.normal : FontStyle.italic,
                        height: 1.4,
                      ),
                    ),
                  ],
                ),
              ),
            ),

            const SizedBox(height: 20),
          ],
        ),
      ),
    );
  }

  Widget _buildInfoRow(String label, String value) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 8.0),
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
              style: const TextStyle(
                fontSize: 13,
                fontWeight: FontWeight.w600,
                color: Color(0xFF111827),
              ),
            ),
          ),
        ],
      ),
    );
  }

  Color _getConditionColor(String condition) {
    switch (condition.toLowerCase()) {
      case 'hidup':
      case 'baik':
        return const Color(0xFF16A34A);
      case 'merana':
      case 'cukup':
        return const Color(0xFFD97706);
      case 'mati':
      case 'buruk':
      case 'rusak':
        return const Color(0xFFDC2626);
      default:
        return const Color(0xFF6B7280);
    }
  }

  String _formatDateTime(String timestamp) {
    try {
      DateTime dateTime = DateTime.parse(timestamp).toLocal();
      return '${dateTime.day}/${dateTime.month}/${dateTime.year} ${dateTime.hour}:${dateTime.minute.toString().padLeft(2, '0')}:${dateTime.second.toString().padLeft(2, '0')}';
    } catch (e) {
      return timestamp;
    }
  }
}

