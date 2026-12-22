// Footfall app SDK for Dart and Flutter (iOS, Android, desktop). MIT licence. No dependencies beyond dart:io.
// Events wait in memory only and go out in batches of 25. Nothing identifies the person across launches.

import 'dart:async';
import 'dart:convert';
import 'dart:io';

class Footfall {
  Footfall._();

  static Uri? _endpoint;
  static String _appKey = '';
  static Map<String, Object> _system = {};
  static final List<Map<String, Object>> _events = [];
  static String _current = '/';
  static Timer? _timer;
  static bool _sending = false;

  /// Starts sending. Pass your app version, and `kDebugMode` from Flutter for [debug].
  static void start({required String endpoint, required String appKey, String appVersion = '', String model = '', bool debug = false}) {
    _endpoint = Uri.parse(endpoint);
    _appKey = appKey;
    _system = {
      'appVersion': appVersion,
      'os': Platform.operatingSystem == 'ios' ? 'iOS' : Platform.operatingSystem,
      'osVersion': Platform.operatingSystemVersion.split(' ').first,
      'model': model,
      'locale': Platform.localeName.replaceAll('_', '-'),
      'debug': debug,
    };
    _timer?.cancel();
    _timer = Timer.periodic(const Duration(seconds: 10), (_) => flush());
  }

  /// A screen view, such as `/home` or `settings`.
  static void screen(String name) {
    if (name.isEmpty) return;
    _current = '/${name.replaceFirst(RegExp(r'^/+'), '')}';
    _push({'type': 'screen', 'name': _current, 'ts': DateTime.now().millisecondsSinceEpoch});
  }

  /// A named event on the current screen. Values are strings, numbers or booleans.
  static void event(String name, [Map<String, Object?> props = const {}]) {
    if (name.isEmpty) return;
    final clean = <String, Object>{};
    for (final entry in props.entries.take(30)) {
      final value = entry.value;
      if (value is String) {
        clean[entry.key] = value.length > 500 ? value.substring(0, 500) : value;
      } else if (value is bool || (value is num && value.isFinite)) {
        clean[entry.key] = value!;
      }
    }
    _push({'type': 'event', 'name': name, 'screen': _current, 'props': clean, 'ts': DateTime.now().millisecondsSinceEpoch});
  }

  /// Stops sending and empties the queue.
  static void stop() {
    _timer?.cancel();
    _timer = null;
    _endpoint = null;
    _events.clear();
  }

  static void _push(Map<String, Object> event) {
    if (_endpoint == null) return;
    _events.add(event);
    if (_events.length > 500) _events.removeRange(0, _events.length - 500);
    if (_events.length >= 25) flush();
  }

  /// Sends what is queued. 429, 5xx and network errors keep the batch for the next tick; any other reply removes it.
  static Future<void> flush() async {
    final endpoint = _endpoint;
    if (_sending || endpoint == null) return;
    _sending = true;
    final client = HttpClient();
    try {
      while (_events.isNotEmpty) {
        final batch = _events.take(25).toList();
        var status = 0;
        try {
          final request = await client.postUrl(endpoint);
          request.headers.contentType = ContentType.json;
          request.headers.set('App-Key', _appKey);
          request.write(jsonEncode({'system': _system, 'events': batch}));
          final response = await request.close();
          status = response.statusCode;
          await response.drain<void>();
        } catch (_) {
          status = 0;
        }
        if (status == 0 || status == 429 || status >= 500) break;
        for (final sent in batch) {
          _events.remove(sent);
        }
      }
    } finally {
      client.close();
      _sending = false;
    }
  }
}
