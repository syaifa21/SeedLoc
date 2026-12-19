import 'package:flutter/material.dart';
import 'settings_screen.dart';
import 'project_creation_screen.dart';
import 'geotag_list_screen.dart';
import 'map_screen.dart';
import '../database/database_helper.dart';
import '../models/project.dart';
import '../services/background_location_service.dart';
import '../services/update_service.dart';

class HomeScreen extends StatefulWidget {
  const HomeScreen({super.key});

  @override
  State<HomeScreen> createState() => _HomeScreenState();
}

class _HomeScreenState extends State<HomeScreen> {
  int _selectedIndex = 0;
  bool _projectExists = false;

  @override
  void initState() {
    super.initState();
    _checkProjectExists();
    _startBackgroundTracking();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) {
        UpdateService.checkAndPromptUpdate(context, silentIfUpToDate: true);
      }
    });
  }

  @override
  void dispose() {
    // Stop background tracking when app closes
    BackgroundLocationService().stopTracking();
    super.dispose();
  }

  Future<void> _startBackgroundTracking() async {
    // Start continuous background location tracking
    await BackgroundLocationService().startTracking();
  }

  Future<void> _checkProjectExists() async {
    DatabaseHelper dbHelper = DatabaseHelper();
    List<Project> projects = await dbHelper.getProjects();
    setState(() {
      _projectExists = projects.isNotEmpty;
    });
  }

  Widget _getCurrentScreen() {
    if (!_projectExists) {
      return const ProjectCreationScreen();
    }

    switch (_selectedIndex) {
      case 0:
        return const GeotagListScreen();
      case 1:
        return const MapScreen();
      case 2:
        return const SettingsScreen();
      default:
        return const GeotagListScreen();
    }
  }

  void _onItemTapped(int index) {
    if (_projectExists) {
      setState(() {
        _selectedIndex = index;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: _getCurrentScreen(),
      bottomNavigationBar: _projectExists
          ? Container(
              decoration: const BoxDecoration(
                boxShadow: [
                  BoxShadow(
                    color: Color(0x0A000000),
                    blurRadius: 10,
                    offset: Offset(0, -3),
                  ),
                ],
              ),
              child: NavigationBar(
                selectedIndex: _selectedIndex,
                onDestinationSelected: _onItemTapped,
                destinations: const [
                  NavigationDestination(
                    icon: Icon(Icons.format_list_bulleted_outlined),
                    selectedIcon: Icon(Icons.format_list_bulleted),
                    label: 'Data Lapangan',
                  ),
                  NavigationDestination(
                    icon: Icon(Icons.map_outlined),
                    selectedIcon: Icon(Icons.map),
                    label: 'Peta',
                  ),
                  NavigationDestination(
                    icon: Icon(Icons.settings_outlined),
                    selectedIcon: Icon(Icons.settings),
                    label: 'Pengaturan',
                  ),
                ],
              ),
            )
          : null,
    );
  }
}
