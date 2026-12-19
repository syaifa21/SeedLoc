import 'dart:async';
import 'package:flutter/material.dart';
import 'home_screen.dart';
import '../services/metadata_service.dart';
import '../services/update_service.dart';

class SplashScreen extends StatefulWidget {
  const SplashScreen({super.key});

  @override
  State<SplashScreen> createState() => _SplashScreenState();
}

class _SplashScreenState extends State<SplashScreen> {
  String _versionLabel = '';

  @override
  void initState() {
    super.initState();
    _loadAppVersion();
    _initializeApp();
  }

  Future<void> _loadAppVersion() async {
    try {
      final ver = await UpdateService.getCurrentAppVersion();
      final vName = (ver['nativeVersionName'] ?? ver['versionName'] ?? '').toString().trim();
      if (mounted && vName.isNotEmpty) {
        setState(() {
          _versionLabel = 'v$vName';
        });
      }
    } catch (_) {}
  }

  Future<void> _initializeApp() async {
    // 1. Download data terbaru dari Server (Metadata)
    // Kita gunakan 'await' agar yakin data sudah ada sebelum masuk Home,
    // tapi dibungkus try-catch di dalam servicenya agar tidak crash jika offline.
    await MetadataService.fetchAndSaveMetadata();

    // 2. Tambahan delay sedikit agar logo terlihat (opsional)
    await Future.delayed(const Duration(seconds: 2));

    // 3. Pindah ke Home
    if (mounted) {
      Navigator.of(context).pushReplacement(
        MaterialPageRoute(builder: (_) => const HomeScreen()),
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: Container(
        width: double.infinity,
        height: double.infinity,
        decoration: const BoxDecoration(
          gradient: LinearGradient(
            begin: Alignment.topCenter,
            end: Alignment.bottomCenter,
            colors: [
              Color(0xFF0F3D17), // Deep forest green
              Color(0xFF1B5E20),
              Color(0xFF2E7D32),
            ],
          ),
        ),
        child: SafeArea(
          child: Column(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: [
              const SizedBox(height: 20),
              // Center Branding
              Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Container(
                    width: 130,
                    height: 130,
                    padding: const EdgeInsets.all(16),
                    decoration: BoxDecoration(
                      color: Colors.white,
                      shape: BoxShape.circle,
                      boxShadow: [
                        BoxShadow(
                          color: Colors.black.withOpacity(0.25),
                          blurRadius: 20,
                          offset: const Offset(0, 8),
                        ),
                      ],
                    ),
                    child: Image.asset(
                      'lib/assets/Logo.png',
                      errorBuilder: (context, error, stackTrace) =>
                          const Icon(Icons.forest_rounded, size: 70, color: Color(0xFF1B5E20)),
                    ),
                  ),
                  const SizedBox(height: 24),
                  const Text(
                    'SeedLoc',
                    style: TextStyle(
                      color: Colors.white,
                      fontSize: 34,
                      fontWeight: FontWeight.bold,
                      letterSpacing: 1.2,
                    ),
                  ),
                  const SizedBox(height: 8),
                  Text(
                    'Sistem Geotagging & Monitoring Presisi',
                    textAlign: TextAlign.center,
                    style: TextStyle(
                      color: Colors.white.withOpacity(0.85),
                      fontSize: 14,
                      fontWeight: FontWeight.w400,
                      letterSpacing: 0.3,
                    ),
                  ),
                  const SizedBox(height: 36),
                  const SizedBox(
                    width: 28,
                    height: 28,
                    child: CircularProgressIndicator(
                      strokeWidth: 2.8,
                      valueColor: AlwaysStoppedAnimation<Color>(Colors.white),
                    ),
                  ),
                  const SizedBox(height: 14),
                  Text(
                    'Menyiapkan data offline & lokasi...',
                    style: TextStyle(
                      color: Colors.white.withOpacity(0.7),
                      fontSize: 12,
                      letterSpacing: 0.2,
                    ),
                  ),
                ],
              ),

              // Bottom footer badge
              Padding(
                padding: const EdgeInsets.only(bottom: 24.0),
                child: Container(
                  padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 6),
                  decoration: BoxDecoration(
                    color: Colors.white.withOpacity(0.12),
                    borderRadius: BorderRadius.circular(20),
                    border: Border.all(color: Colors.white.withOpacity(0.2)),
                  ),
                  child: Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Icon(Icons.offline_pin_outlined, size: 14, color: Colors.green.shade200),
                      const SizedBox(width: 6),
                      Text(
                        '${_versionLabel.isNotEmpty ? _versionLabel : "SeedLoc"} • Plot Ukur Permanen Ready',
                        style: TextStyle(
                          color: Colors.white.withOpacity(0.85),
                          fontSize: 11,
                          fontWeight: FontWeight.w500,
                        ),
                      ),
                    ],
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}