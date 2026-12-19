import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import '../models/project.dart';
import '../database/database_helper.dart';
import '../services/metadata_service.dart';
import 'home_screen.dart';

class ProjectCreationScreen extends StatefulWidget {
  const ProjectCreationScreen({super.key});

  @override
  State<ProjectCreationScreen> createState() => _ProjectCreationScreenState();
}

class _ProjectCreationScreenState extends State<ProjectCreationScreen> {
  final _formKey = GlobalKey<FormState>();
  final TextEditingController _projectIdController = TextEditingController();
  bool _isCreating = false;

  @override
  void dispose() {
    _projectIdController.dispose();
    super.dispose();
  }

  // Hanya Project ID yang dibutuhkan; otomatis menarik lokasi penanaman, petugas, & metadata grup dari server
  Future<void> _createProject() async {
    if (!_formKey.currentState!.validate()) return;

    final int projectId = int.parse(_projectIdController.text.trim());
    setState(() => _isCreating = true);

    try {
      final dbHelper = DatabaseHelper();
      final existing = await dbHelper.getProjects();
      if (existing.any((p) => p.projectId == projectId)) {
        throw Exception('Project ID $projectId sudah terdaftar');
      }

      // Tarik detail Project (lokasi terkunci, nama petugas, kegiatan) & metadata Group Project dari server
      String activityName = 'Project #$projectId';
      String locationName = '-';
      List<String> officers = ['Petugas'];
      String status = 'Active';

      final metaRes = await MetadataService.fetchAndSaveMetadata(projectId: projectId);
      if (metaRes != null && metaRes['project'] is Map) {
        final pInfo = Map<String, dynamic>.from(metaRes['project'] as Map);
        final srvAct = (pInfo['activityName'] ?? '').toString().trim();
        final srvLoc = (pInfo['locationName'] ?? '').toString().trim();
        final srvOff = (pInfo['officers'] ?? '').toString().trim();
        final srvStat = (pInfo['status'] ?? '').toString().trim();
        if (srvAct.isNotEmpty) activityName = srvAct;
        if (srvLoc.isNotEmpty) locationName = srvLoc;
        if (srvOff.isNotEmpty) {
          officers = srvOff.split(',').map((s) => s.trim()).where((s) => s.isNotEmpty).toList();
          if (officers.isEmpty) officers = [srvOff];
        }
        if (srvStat.isNotEmpty) status = srvStat;
      }

      await dbHelper.insertProject(Project(
        projectId: projectId,
        activityName: activityName,
        locationName: locationName,
        officers: officers,
        status: status,
      ));

      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            locationName != '-'
                ? 'Proyek #$projectId aktif (Lokasi terkunci: $locationName)'
                : 'Proyek #$projectId berhasil diaktifkan',
          ),
        ),
      );
      Navigator.of(context).pushReplacement(
        MaterialPageRoute(builder: (_) => const HomeScreen()),
      );
    } catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(e.toString().replaceFirst('Exception: ', '')),
          backgroundColor: Colors.red,
        ),
      );
    } finally {
      if (mounted) setState(() => _isCreating = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: const Color(0xFFF6F8F6),
      appBar: AppBar(
        title: const Text('Mulai Proyek Lapangan'),
      ),
      body: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.symmetric(horizontal: 24, vertical: 20),
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 420),
              child: Form(
                key: _formKey,
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Center(
                      child: Container(
                        width: 96,
                        height: 96,
                        decoration: BoxDecoration(
                          shape: BoxShape.circle,
                          color: const Color(0xFFE8F5E9),
                          border: Border.all(color: const Color(0xFFC8E6C9), width: 3),
                          boxShadow: [
                            BoxShadow(
                              color: const Color(0xFF2E7D32).withValues(alpha: 0.12),
                              blurRadius: 16,
                              offset: const Offset(0, 6),
                            ),
                          ],
                        ),
                        child: const Icon(Icons.forest_rounded, size: 52, color: Color(0xFF1B5E20)),
                      ),
                    ),
                    const SizedBox(height: 20),
                    const Text(
                      'Selamat Datang di SeedLoc',
                      textAlign: TextAlign.center,
                      style: TextStyle(
                        fontSize: 23,
                        fontWeight: FontWeight.bold,
                        color: Color(0xFF111827),
                        letterSpacing: -0.3,
                      ),
                    ),
                    const SizedBox(height: 8),
                    Text(
                      'Masukkan nomor Project ID yang ditugaskan oleh Admin. Lokasi penanaman, petugas, dan daftar jenis pohon Group Project akan terkonfigurasi otomatis.',
                      textAlign: TextAlign.center,
                      style: TextStyle(
                        fontSize: 13,
                        color: Colors.grey.shade600,
                        height: 1.4,
                      ),
                    ),
                    const SizedBox(height: 24),

                    Card(
                      elevation: 0,
                      shape: RoundedRectangleBorder(
                        borderRadius: BorderRadius.circular(20),
                        side: const BorderSide(color: Color(0xFFE5E7EB), width: 1.2),
                      ),
                      child: Padding(
                        padding: const EdgeInsets.all(22),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            const Row(
                              children: [
                                Icon(Icons.pin_outlined, size: 20, color: Color(0xFF2E7D32)),
                                SizedBox(width: 8),
                                Text(
                                  'Identitas Proyek',
                                  style: TextStyle(
                                    fontSize: 15,
                                    fontWeight: FontWeight.bold,
                                    color: Color(0xFF374151),
                                  ),
                                ),
                              ],
                            ),
                            const SizedBox(height: 14),
                            TextFormField(
                              controller: _projectIdController,
                              autofocus: true,
                              keyboardType: TextInputType.number,
                              textInputAction: TextInputAction.done,
                              onFieldSubmitted: (_) => _isCreating ? null : _createProject(),
                              inputFormatters: [FilteringTextInputFormatter.digitsOnly],
                              style: const TextStyle(
                                fontSize: 22,
                                fontWeight: FontWeight.bold,
                                letterSpacing: 2.0,
                                color: Color(0xFF1B5E20),
                              ),
                              decoration: InputDecoration(
                                labelText: 'Project ID',
                                hintText: 'Contoh: 101',
                                hintStyle: TextStyle(
                                  fontSize: 15,
                                  color: Colors.grey.shade400,
                                  letterSpacing: 0,
                                  fontWeight: FontWeight.normal,
                                ),
                                prefixIcon: const Icon(Icons.tag_rounded, color: Color(0xFF2E7D32)),
                                helperText: 'Lokasi tanam & petugas otomatis mengikuti Project ID ini',
                                helperStyle: TextStyle(fontSize: 11, color: Colors.grey.shade500),
                              ),
                              validator: (value) {
                                if (value == null || value.trim().isEmpty) {
                                  return 'Harap masukkan Project ID';
                                }
                                if (int.tryParse(value.trim()) == null) {
                                  return 'Project ID harus berupa angka';
                                }
                                return null;
                              },
                            ),
                          ],
                        ),
                      ),
                    ),
                    const SizedBox(height: 16),

                    Container(
                      padding: const EdgeInsets.all(14),
                      decoration: BoxDecoration(
                        color: const Color(0xFFE8F5E9),
                        borderRadius: BorderRadius.circular(14),
                        border: Border.all(color: const Color(0xFFC8E6C9)),
                      ),
                      child: const Row(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Icon(Icons.lock_outline_rounded, size: 19, color: Color(0xFF2E7D32)),
                          SizedBox(width: 10),
                          Expanded(
                            child: Text(
                              'Lokasi penanaman dan nama petugas dikunci otomatis mengikuti pengaturan Admin pada Project ID ini agar tidak terjadi salah pilih lokasi.',
                              style: TextStyle(
                                fontSize: 12,
                                color: Color(0xFF1B5E20),
                                height: 1.4,
                              ),
                            ),
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(height: 24),

                    SizedBox(
                      height: 52,
                      child: ElevatedButton.icon(
                        onPressed: _isCreating ? null : _createProject,
                        icon: _isCreating
                            ? const SizedBox(
                                width: 20,
                                height: 20,
                                child: CircularProgressIndicator(
                                  strokeWidth: 2.5,
                                  color: Colors.white,
                                ),
                              )
                            : const Icon(Icons.arrow_forward_rounded),
                        label: Text(
                          _isCreating ? 'Menyiapkan Proyek...' : 'Mulai Pengambilan Data',
                          style: const TextStyle(fontSize: 15, fontWeight: FontWeight.bold),
                        ),
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}
