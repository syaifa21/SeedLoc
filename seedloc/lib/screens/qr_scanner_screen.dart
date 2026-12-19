import 'dart:convert';
import 'package:flutter/material.dart';
import 'package:mobile_scanner/mobile_scanner.dart';
import '../database/database_helper.dart';
import 'field_data_screen.dart';

class QRScannerScreen extends StatefulWidget {
  final int? activeProjectId;
  const QRScannerScreen({super.key, this.activeProjectId});

  @override
  _QRScannerScreenState createState() => _QRScannerScreenState();
}

class _QRScannerScreenState extends State<QRScannerScreen> {
  MobileScannerController cameraController = MobileScannerController();
  bool _isProcessing = false;

  void _onDetect(BarcodeCapture capture) async {
    if (_isProcessing) return;
    final List<Barcode> barcodes = capture.barcodes;
    if (barcodes.isNotEmpty) {
      final String? code = barcodes.first.rawValue;
      if (code != null) {
        setState(() {
          _isProcessing = true;
        });

        try {
          // Format QR Blanko Global per Group Project: {"serverId": 123, "groupId": 2, "projectId": 0, "t": "..."}
          // Tetap kompatibel dengan QR lama yang memiliki projectId > 0
          Map<String, dynamic> data = jsonDecode(code);
          if (data.containsKey('serverId')) {
            int serverId = int.parse(data['serverId'].toString());
            int qrProjectId = int.tryParse(data['projectId']?.toString() ?? '0') ?? 0;

            // QR bersifat general: gunakan Project ID aktif di HP petugas (bebas project & bebas group)
            int targetProjectId = widget.activeProjectId ?? 0;
            if (targetProjectId <= 0) {
              try {
                final projects = await DatabaseHelper().getProjects();
                if (projects.isNotEmpty) {
                  targetProjectId = projects.first.projectId;
                }
              } catch (_) {}
            }
            if (targetProjectId <= 0 && qrProjectId > 0) {
              targetProjectId = qrProjectId;
            }
            if (targetProjectId <= 0) {
              _showError('Pilih / tambahkan Project ID terlebih dahulu di menu Pengaturan.');
              return;
            }

            cameraController.stop();

            if (!mounted) return;
            final selectedMode = await _pickModeForQr(serverId, targetProjectId);
            if (!mounted) return;
            if (selectedMode == null) {
              cameraController.start();
              setState(() => _isProcessing = false);
              return;
            }

            Navigator.pushReplacement(
              context,
              MaterialPageRoute(
                builder: (context) => FieldDataScreen(
                  projectId: targetProjectId,
                  serverId: serverId,
                  qrToken: data['t']?.toString(),
                  initialMode: selectedMode,
                ),
              ),
            );
          } else {
            _showError('Format QR Code tidak sesuai.');
          }
        } catch (e) {
          _showError('Gagal membaca QR Code: Bukan format JSON yang valid.');
        }
      }
    }
  }

  Future<String?> _pickModeForQr(int serverId, int projectId) {
    return showModalBottomSheet<String>(
      context: context,
      isScrollControlled: true,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(top: Radius.circular(20)),
      ),
      builder: (sheetCtx) {
        return SafeArea(
          child: Padding(
            padding: const EdgeInsets.fromLTRB(20, 14, 20, 20),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Center(
                  child: Container(
                    width: 40,
                    height: 4,
                    margin: const EdgeInsets.only(bottom: 14),
                    decoration: BoxDecoration(
                      color: Colors.grey.shade300,
                      borderRadius: BorderRadius.circular(2),
                    ),
                  ),
                ),
                Text(
                  'QR #$serverId Terdeteksi',
                  style: const TextStyle(fontSize: 17, fontWeight: FontWeight.bold, color: Color(0xFF111827)),
                ),
                const SizedBox(height: 4),
                Text(
                  'Project aktif: #$projectId • Pilih mode kegiatan untuk QR ini:',
                  style: TextStyle(fontSize: 13, color: Colors.grey.shade600),
                ),
                const SizedBox(height: 16),
                _buildQrModeTile(
                  sheetCtx,
                  mode: 'penanaman',
                  icon: Icons.park_rounded,
                  bg: const Color(0xFFE8F5E9),
                  color: const Color(0xFF2E7D32),
                  title: '1. Mode Penanaman',
                  subtitle: 'Input bibit baru atau registrasi awal pada QR',
                ),
                const SizedBox(height: 10),
                _buildQrModeTile(
                  sheetCtx,
                  mode: 'pemantauan',
                  icon: Icons.fact_check_rounded,
                  bg: const Color(0xFFE0F2F1),
                  color: const Color(0xFF00695C),
                  title: '2. Mode Pemantauan',
                  subtitle: 'Monitoring pertumbuhan / sampling plot berkala',
                ),
                const SizedBox(height: 10),
                _buildQrModeTile(
                  sheetCtx,
                  mode: 'penilaian',
                  icon: Icons.verified_rounded,
                  bg: const Color(0xFFFEF3C7),
                  color: const Color(0xFFD97706),
                  title: '3. Mode Penilaian',
                  subtitle: 'Input data evaluasi & penilaian pemulihan ekosistem',
                ),
              ],
            ),
          ),
        );
      },
    );
  }

  Widget _buildQrModeTile(
    BuildContext sheetCtx, {
    required String mode,
    required IconData icon,
    required Color bg,
    required Color color,
    required String title,
    required String subtitle,
  }) {
    return InkWell(
      borderRadius: BorderRadius.circular(14),
      onTap: () => Navigator.pop(sheetCtx, mode),
      child: Container(
        padding: const EdgeInsets.all(14),
        decoration: BoxDecoration(
          border: Border.all(color: Colors.grey.shade200),
          borderRadius: BorderRadius.circular(14),
        ),
        child: Row(
          children: [
            Container(
              padding: const EdgeInsets.all(10),
              decoration: BoxDecoration(color: bg, borderRadius: BorderRadius.circular(10)),
              child: Icon(icon, color: color, size: 22),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(title, style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 14.5)),
                  const SizedBox(height: 2),
                  Text(subtitle, style: TextStyle(fontSize: 12, color: Colors.grey.shade600)),
                ],
              ),
            ),
            Icon(Icons.chevron_right_rounded, color: Colors.grey.shade400),
          ],
        ),
      ),
    );
  }

  void _showError(String message) {
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content: Text(message), backgroundColor: Colors.red),
    );
    Future.delayed(Duration(seconds: 2), () {
      if (mounted) {
        setState(() {
          _isProcessing = false;
        });
      }
    });
  }

  @override
  void dispose() {
    cameraController.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: Colors.black,
      appBar: AppBar(
        title: const Text('Scan QR Blanko Pohon'),
        backgroundColor: Colors.black,
        foregroundColor: Colors.white,
        actions: [
          IconButton(
            icon: ValueListenableBuilder<MobileScannerState>(
              valueListenable: cameraController,
              builder: (context, state, child) {
                switch (state.torchState) {
                  case TorchState.off:
                    return const Icon(Icons.flash_off_rounded, color: Colors.white70);
                  case TorchState.on:
                    return const Icon(Icons.flash_on_rounded, color: Colors.amber);
                  case TorchState.unavailable:
                  case TorchState.auto:
                    return const Icon(Icons.flash_off_rounded, color: Colors.white30);
                }
              },
            ),
            tooltip: 'Lampu Kilat',
            onPressed: () => cameraController.toggleTorch(),
          ),
          IconButton(
            icon: ValueListenableBuilder<MobileScannerState>(
              valueListenable: cameraController,
              builder: (context, state, child) {
                switch (state.cameraDirection) {
                  case CameraFacing.front:
                    return const Icon(Icons.camera_front_rounded, color: Colors.white);
                  case CameraFacing.back:
                    return const Icon(Icons.camera_rear_rounded, color: Colors.white);
                }
              },
            ),
            tooltip: 'Ganti Kamera',
            onPressed: () => cameraController.switchCamera(),
          ),
        ],
      ),
      body: Stack(
        children: [
          MobileScanner(
            controller: cameraController,
            onDetect: _onDetect,
          ),

          // 1. Dark Vignette with Viewfinder Cutout
          Center(
            child: Container(
              width: 260,
              height: 260,
              decoration: BoxDecoration(
                borderRadius: BorderRadius.circular(24),
                border: Border.all(color: const Color(0xFF2E7D32), width: 3),
                boxShadow: [
                  BoxShadow(
                    color: const Color(0xFF2E7D32).withOpacity(0.3),
                    blurRadius: 20,
                    spreadRadius: 2,
                  ),
                ],
              ),
              child: Stack(
                children: [
                  // Corner brackets
                  Positioned(
                    top: 8, left: 8,
                    child: Container(width: 20, height: 20, decoration: const BoxDecoration(border: Border(top: BorderSide(color: Colors.white, width: 3), left: BorderSide(color: Colors.white, width: 3)))),
                  ),
                  Positioned(
                    top: 8, right: 8,
                    child: Container(width: 20, height: 20, decoration: const BoxDecoration(border: Border(top: BorderSide(color: Colors.white, width: 3), right: BorderSide(color: Colors.white, width: 3)))),
                  ),
                  Positioned(
                    bottom: 8, left: 8,
                    child: Container(width: 20, height: 20, decoration: const BoxDecoration(border: Border(bottom: BorderSide(color: Colors.white, width: 3), left: BorderSide(color: Colors.white, width: 3)))),
                  ),
                  Positioned(
                    bottom: 8, right: 8,
                    child: Container(width: 20, height: 20, decoration: const BoxDecoration(border: Border(bottom: BorderSide(color: Colors.white, width: 3), right: BorderSide(color: Colors.white, width: 3)))),
                  ),
                ],
              ),
            ),
          ),

          // 2. Top Instruction Pill
          Positioned(
            top: 24,
            left: 20,
            right: 20,
            child: Center(
              child: Container(
                padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 10),
                decoration: BoxDecoration(
                  color: Colors.black.withOpacity(0.7),
                  borderRadius: BorderRadius.circular(20),
                  border: Border.all(color: Colors.white24),
                ),
                child: const Row(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Icon(Icons.qr_code_2_rounded, color: Colors.greenAccent, size: 20),
                    SizedBox(width: 8),
                    Text(
                      'Posisikan QR Blanko di dalam kotak',
                      style: TextStyle(color: Colors.white, fontSize: 13, fontWeight: FontWeight.w500),
                    ),
                  ],
                ),
              ),
            ),
          ),

          // 3. Processing Indicator
          if (_isProcessing)
            Container(
              color: Colors.black.withOpacity(0.7),
              child: const Center(
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    CircularProgressIndicator(color: Colors.greenAccent),
                    SizedBox(height: 16),
                    Text(
                      'Membaca Data QR Pohon...',
                      style: TextStyle(color: Colors.white, fontSize: 15, fontWeight: FontWeight.bold),
                    ),
                  ],
                ),
              ),
            ),

          // 4. Bottom Information Pill
          Positioned(
            bottom: 40,
            left: 24,
            right: 24,
            child: Center(
              child: Container(
                padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 10),
                decoration: BoxDecoration(
                  color: Colors.black.withOpacity(0.65),
                  borderRadius: BorderRadius.circular(16),
                ),
                child: const Text(
                  'Scan untuk input baru atau monitoring berkala (PUP)',
                  textAlign: TextAlign.center,
                  style: TextStyle(color: Colors.white70, fontSize: 12),
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }
}
