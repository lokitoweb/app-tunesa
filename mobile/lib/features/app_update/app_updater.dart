import 'dart:async';
import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter/services.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:path_provider/path_provider.dart';

import '../../core/config/app_config.dart';

/// Parte de Android (AppUpdate.kt). En pruebas se reemplaza.
class UpdatePlatform {
  const UpdatePlatform();

  static const _channel = MethodChannel('tunesa/app_update');

  Future<T?> _call<T>(String method, [Map<String, Object?>? args]) async {
    try {
      return await _channel.invokeMethod<T>(method, args);
    } on PlatformException {
      return null;
    } on MissingPluginException {
      return null;
    }
  }

  Future<Directory> directory() async => Directory('${(await getTemporaryDirectory()).path}/updates');

  Future<String?> abi() => _call<String>('abi');

  /// ¿Android ya permite que esta app instale actualizaciones?
  Future<bool> canInstall() async => await _call<bool>('canInstall') ?? false;

  Future<void> openInstallSettings() => _call<bool>('openInstallSettings');

  Future<bool> verify(String path, String sha256) async => await _call<bool>('verify', {'path': path, 'sha256': sha256}) ?? false;

  Future<bool> install(String path) async => await _call<bool>('install', {'path': path}) ?? false;

  /// Abre la actualización de Google Play; false si la tienda aún no tiene una versión más nueva.
  Future<bool> playUpdate() async => await _call<bool>('playUpdate') ?? false;
}

final updatePlatformProvider = Provider<UpdatePlatform>((ref) => const UpdatePlatform());

/// Cliente propio: la descarga no lleva sesión ni empresa.
final updateDioProvider = Provider<Dio>((ref) => Dio(BaseOptions(
      connectTimeout: const Duration(seconds: 20),
      receiveTimeout: const Duration(seconds: 45),
    )));

enum UpdateStep {
  idle,
  downloading,
  verifying,

  /// Falta que la persona permita instalar desde esta app (Android lo pide una vez).
  needsPermission,

  /// Descargada y comprobada: lista para el instalador de Android.
  ready,
  failed,
}

class UpdateState {
  const UpdateState(this.step, {this.received = 0, this.total = 0, this.error});

  final UpdateStep step;
  final int received;
  final int total;
  final String? error;

  double get progress => total <= 0 ? 0 : (received / total).clamp(0, 1).toDouble();

  int get percent => (progress * 100).floor();

  bool get busy => step == UpdateStep.downloading || step == UpdateStep.verifying;
}

/// Descarga la versión nueva, la comprueba y abre el instalador. Si se corta la red, continúa
/// desde donde quedó.
class AppUpdater extends Notifier<UpdateState> {
  CancelToken? _cancel;
  String? _apk;

  @override
  UpdateState build() {
    // Al volver de los ajustes con el permiso dado, sigue sola
    final lifecycle = AppLifecycleListener(onResume: () {
      if (state.step == UpdateStep.needsPermission) unawaited(_resumeAfterPermission());
    });
    ref.onDispose(() {
      lifecycle.dispose();
      _cancel?.cancel();
    });
    return const UpdateState(UpdateStep.idle);
  }

  UpdatePlatform get _platform => ref.read(updatePlatformProvider);

  Future<void> start(AndroidUpdate update) async {
    if (state.busy) return;
    state = const UpdateState(UpdateStep.downloading);
    try {
      final file = update.fileFor(await _platform.abi());
      if (file == null) throw const FileSystemException('sin APK');
      final dir = await _platform.directory();
      await dir.create(recursive: true);
      // El nombre es el versionCode: Android borra los ya instalados al abrir (AppUpdate.kt)
      final apk = File('${dir.path}/${update.versionCode}.${file.sha256.substring(0, 8)}.apk');

      await _download(file, apk);
      if (!ref.mounted) return;
      state = UpdateState(UpdateStep.verifying, received: file.size, total: file.size);
      if (!await _platform.verify(apk.path, file.sha256)) {
        if (await apk.exists()) await apk.delete();
        _fail('El archivo llegó incompleto. Vuelve a intentarlo.');
        return;
      }
      _apk = apk.path;
      await install();
    } on DioException catch (e) {
      _fail(e.response == null
          ? 'Se cortó la conexión. Al reintentar sigue desde donde quedó.'
          : 'El servidor no pudo entregar la actualización. Inténtalo en unos minutos.');
    } on FileSystemException {
      _fail('No se pudo guardar la actualización. Revisa que el teléfono tenga espacio libre.');
    } catch (_) {
      _fail('No se pudo actualizar. Vuelve a intentarlo.');
    }
  }

  void _fail(String message) {
    if (ref.mounted) state = UpdateState(UpdateStep.failed, received: state.received, total: state.total, error: message);
  }

  Future<void> _download(UpdateFile file, File apk) async {
    var have = await apk.exists() ? await apk.length() : 0;
    if (have > file.size) {
      await apk.delete();
      have = 0;
    }
    state = UpdateState(UpdateStep.downloading, received: have, total: file.size);
    if (have == file.size) return;

    _cancel = CancelToken();
    final response = await ref.read(updateDioProvider).get<ResponseBody>(
          file.url,
          cancelToken: _cancel,
          options: Options(responseType: ResponseType.stream, headers: have > 0 ? {'Range': 'bytes=$have-'} : null),
        );
    // 200 = el servidor manda todo desde el inicio; 206 = continúa
    if (response.statusCode != 206) have = 0;
    final out = await apk.open(mode: have > 0 ? FileMode.append : FileMode.write);
    try {
      var shown = -1;
      await for (final chunk in response.data!.stream) {
        await out.writeFrom(chunk);
        have += chunk.length;
        final percent = have * 100 ~/ file.size;
        if (percent != shown && ref.mounted) {
          shown = percent;
          state = UpdateState(UpdateStep.downloading, received: have, total: file.size);
        }
      }
    } finally {
      await out.close();
    }
  }

  /// Abre el instalador de Android (o pide antes el permiso).
  Future<void> install() async {
    final apk = _apk;
    if (apk == null || !ref.mounted) return;
    final canInstall = await _platform.canInstall();
    if (!ref.mounted) return;
    if (!canInstall) {
      state = const UpdateState(UpdateStep.needsPermission);
      return;
    }
    state = const UpdateState(UpdateStep.ready);
    if (!await _platform.install(apk)) _fail('No se pudo abrir el instalador de Android. Vuelve a intentarlo.');
  }

  Future<void> openPermission() => _platform.openInstallSettings();

  Future<void> _resumeAfterPermission() async {
    if (await _platform.canInstall()) await install();
  }
}

final appUpdaterProvider = NotifierProvider<AppUpdater, UpdateState>(AppUpdater.new);
