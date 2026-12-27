// Reads one JSON command per line and calls the SDK, for contract.mjs.
import 'dart:convert';
import 'dart:io';

import 'footfall.dart';

Future<void> main() async {
  await for (final line in stdin.transform(utf8.decoder).transform(const LineSplitter())) {
    final c = jsonDecode(line) as Map<String, dynamic>;
    switch (c['do']) {
      case 'start':
        Footfall.start(endpoint: c['endpoint'] as String, appKey: c['appKey'] as String, appVersion: '2.3.0', model: 'Test', debug: true);
      case 'screen':
        Footfall.screen(c['name'] as String);
      case 'event':
        Footfall.event(c['name'] as String, (c['props'] as Map).cast<String, Object?>());
      case 'odd':
        Footfall.event('odd', {
          'nan': double.nan, 'inf': double.infinity, 'list': [1], 'map': {'a': 1}, 'none': null,
          for (var i = 0; i < 40; i++) 'p$i': 'x' * 600,
        });
      case 'big':
        Footfall.event('big', {for (var i = 0; i < 20; i++) 'p$i': 'ü' * 500, 'revenue': 9.5});
      case 'flush':
        Footfall.flush();
      case 'stop':
        Footfall.stop();
    }
    stdout.writeln('ok');
  }
  exit(0);
}
