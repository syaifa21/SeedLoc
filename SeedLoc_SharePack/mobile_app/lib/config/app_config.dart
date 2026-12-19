import 'package:shared_preferences/shared_preferences.dart';

class AppConfig {
  // =========================================================================
  // KONFIGURASI SERVER & API (UBAH SESUAI SERVER KANTOR/INSTANSI ANDA)
  // =========================================================================

  // URL Dasar Default untuk API Server (contoh: https://namadomainanda.go.id/api)
  static const String defaultBaseUrl = 'https://your-domain.com/api';

  // API Key Default (HARUS SAMA dengan SEEDLOC_API_KEY di web/server_config.php)
  static const String defaultApiKey = 'GANTI_DENGAN_API_KEY_RAHASIA_ANDA';

  // Kunci SharedPreferences
  static const String _keyBaseUrl = 'app_config_base_url';
  static const String _keyApiKey = 'app_config_api_key';

  static String _baseUrl = defaultBaseUrl;
  static String _apiKey = defaultApiKey;

  /// URL Dasar aktif untuk API Server
  static String get baseUrl => _baseUrl;

  /// API Key aktif untuk keamanan komunikasi
  static String get apiKey => _apiKey;

  /// Cek apakah saat ini memakai konfigurasi bawaan (default)
  static bool get isDefault => _baseUrl == defaultBaseUrl && _apiKey == defaultApiKey;

  /// Inisialisasi konfigurasi dari SharedPreferences saat aplikasi start
  static Future<void> init() async {
    try {
      final prefs = await SharedPreferences.getInstance();
      final savedUrl = prefs.getString(_keyBaseUrl);
      final savedKey = prefs.getString(_keyApiKey);
      if (savedUrl != null && savedUrl.trim().isNotEmpty) {
        _baseUrl = cleanUrl(savedUrl);
      }
      if (savedKey != null && savedKey.trim().isNotEmpty) {
        _apiKey = savedKey.trim();
      }
    } catch (e) {
      print('AppConfig init error: $e');
    }
  }

  static Future<void> setBaseUrl(String url) async {
    _baseUrl = cleanUrl(url);
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString(_keyBaseUrl, _baseUrl);
  }

  static Future<void> setApiKey(String key) async {
    _apiKey = key.trim();
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString(_keyApiKey, _apiKey);
  }

  static Future<void> saveConfig({required String url, required String key}) async {
    _baseUrl = cleanUrl(url);
    _apiKey = key.trim();
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString(_keyBaseUrl, _baseUrl);
    await prefs.setString(_keyApiKey, _apiKey);
  }

  static Future<void> resetToDefault() async {
    _baseUrl = defaultBaseUrl;
    _apiKey = defaultApiKey;
    final prefs = await SharedPreferences.getInstance();
    await prefs.remove(_keyBaseUrl);
    await prefs.remove(_keyApiKey);
  }

  static String cleanUrl(String url) {
    var cleaned = url.trim();
    while (cleaned.endsWith('/')) {
      cleaned = cleaned.substring(0, cleaned.length - 1);
    }
    return cleaned;
  }
}
