import 'dart:io';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:tunesa_mobile/core/config/app_config.dart';
import 'package:tunesa_mobile/core/config/app_config_controller.dart';
import 'package:tunesa_mobile/core/config/version_gate.dart';
import 'package:tunesa_mobile/features/app_update/app_updater.dart';
import 'package:tunesa_mobile/features/app_update/presentation/update_screen.dart';

final _sha = 'a' * 64;

AndroidUpdate _update({int size = 10}) => AndroidUpdate(version: '1.6.180', versionCode: 2180, files: {
      'universal': UpdateFile(url: 'https://x.test/u.apk', size: size, sha256: _sha),
    });

class _Platform extends UpdatePlatform {
  _Platform(this.dir);

  final Directory dir;
  bool allowed = true;
  bool valid = true;
  final installed = <String>[];

  @override
  Future<Directory> directory() async => dir;
  @override
  Future<String?> abi() async => 'arm64-v8a';
  @override
  Future<bool> canInstall() async => allowed;
  @override
  Future<bool> verify(String path, String sha256) async => valid;
  @override
  Future<bool> install(String path) async {
    installed.add(path);
    return true;
  }
}

/// Servidor de 10 bytes que respeta Range; con [cutAt] corta la conexión ahí la primera vez.
class _Server implements HttpClientAdapter {
  _Server({this.cutAt});

  int? cutAt;
  final ranges = <String?>[];

  @override
  Future<ResponseBody> fetch(RequestOptions options, Stream<Uint8List>? requestStream, Future<void>? cancelFuture) async {
    final range = options.headers['Range'] as String?;
    ranges.add(range);
    final from = range == null ? 0 : int.parse(RegExp(r'\d+').firstMatch(range)!.group(0)!);
    final cut = cutAt;
    cutAt = null;
    Stream<Uint8List> body() async* {
      for (var i = from; i < 10; i++) {
        if (i == cut) throw const SocketException('corte');
        yield Uint8List.fromList([i]);
      }
    }

    return ResponseBody(body(), range == null ? 200 : 206);
  }

  @override
  void close({bool force = false}) {}
}

void main() {
  late Directory dir;

  setUp(() => dir = Directory.systemTemp.createTempSync('updates'));
  tearDown(() => dir.deleteSync(recursive: true));

  (ProviderContainer, _Platform) make(_Server server) {
    TestWidgetsFlutterBinding.ensureInitialized();
    final platform = _Platform(dir);
    final container = ProviderContainer(overrides: [
      updatePlatformProvider.overrideWithValue(platform),
      updateDioProvider.overrideWithValue(Dio()..httpClientAdapter = server),
    ]);
    addTearDown(container.dispose);
    return (container, platform);
  }

  test('descarga con porcentaje hasta 100, comprueba y abre el instalador', () async {
    final (c, platform) = make(_Server());
    final percents = <int>[];
    c.listen(appUpdaterProvider, (_, s) {
      if (s.step == UpdateStep.downloading) percents.add(s.percent);
    });
    await c.read(appUpdaterProvider.notifier).start(_update());

    expect(percents.last, 100);
    expect(percents, containsAllInOrder([10, 50, 100]));
    expect(c.read(appUpdaterProvider).step, UpdateStep.ready);
    expect(File(platform.installed.single).readAsBytesSync(), List.generate(10, (i) => i));
  });

  test('si se corta la red, reintentar continúa desde donde quedó', () async {
    final server = _Server(cutAt: 6);
    final (c, platform) = make(server);
    await c.read(appUpdaterProvider.notifier).start(_update());
    expect(c.read(appUpdaterProvider).step, UpdateStep.failed);
    expect(platform.installed, isEmpty);

    await c.read(appUpdaterProvider.notifier).start(_update());
    expect(server.ranges, [null, 'bytes=6-']);
    expect(c.read(appUpdaterProvider).step, UpdateStep.ready);
    expect(File(platform.installed.single).readAsBytesSync(), List.generate(10, (i) => i));
  });

  test('un archivo que no es el original se borra y no se instala', () async {
    final (c, platform) = make(_Server());
    platform.valid = false;
    await c.read(appUpdaterProvider.notifier).start(_update());

    expect(c.read(appUpdaterProvider).step, UpdateStep.failed);
    expect(platform.installed, isEmpty);
    expect(dir.listSync(), isEmpty);
  });

  test('sin permiso de instalación lo pide; al tenerlo instala sin volver a descargar', () async {
    final server = _Server();
    final (c, platform) = make(server);
    platform.allowed = false;
    await c.read(appUpdaterProvider.notifier).start(_update());
    expect(c.read(appUpdaterProvider).step, UpdateStep.needsPermission);

    platform.allowed = true;
    await c.read(appUpdaterProvider.notifier).install();
    expect(platform.installed, hasLength(1));
    expect(server.ranges, hasLength(1));
  });

  test('la configuración sobrevive a la caché y descarta archivos sin huella', () {
    final json = {
      'version': '1.6.180',
      'version_code': 2180,
      'files': {
        'arm64-v8a': {'url': 'https://x.test/a.apk', 'size': 5, 'sha256': 'mal'},
        'universal': {'url': 'https://x.test/u.apk', 'size': 10, 'sha256': _sha},
      },
    };
    final update = MobileConfig.fromJson(MobileConfig.fromJson({'android_update': json}).toJson()).androidUpdate!;
    expect(update.versionCode, 2180);
    expect(update.fileFor('arm64-v8a')!.url, 'https://x.test/u.apk');
    expect(MobileConfig.fromJson({'android_update': null}).androidUpdate, isNull);
  });

  testWidgets('pantalla obligatoria: novedades y botón; de Google Play no usa el APK', (tester) async {
    Future<void> pump(String channel) => tester.pumpWidget(ProviderScope(
          key: ValueKey(channel),
          overrides: [
            appConfigProvider.overrideWith(_Config.new),
            appVersionProvider.overrideWithValue('1.6.100'),
            appChannelProvider.overrideWithValue(channel),
          ],
          child: const MaterialApp(home: UpdateScreen()),
        ));

    await pump('apk');
    await tester.pump();
    expect(find.text('Actualiza para continuar'), findsOneWidget);
    expect(find.text('Horas extras desde la app'), findsOneWidget);
    expect(find.byKey(const Key('update-action')), findsOneWidget);

    await pump('play');
    await tester.pump();
    expect(find.byKey(const Key('update-action')), findsNothing);
    expect(find.widgetWithText(FilledButton, 'Actualizar'), findsOneWidget);
  });
}

class _Config extends AppConfigController {
  @override
  AppConfigState build() => AppConfigState(
        config: AppConfig(mobile: MobileConfig(forceUpdate: true, updateNotes: '- Horas extras desde la app', androidUpdate: _update())),
        ready: true,
      );

  @override
  Future<void> refresh() async {}
}
