import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../core/config/app_config.dart';
import '../../../core/config/app_config_controller.dart';
import '../../../core/config/version_gate.dart';
import '../../../core/utils/semver.dart';
import '../../../core/widgets/brand_logo.dart';
import '../app_updater.dart';
import 'update_panel.dart';

/// Abre el enlace de descarga (tienda o APK) fuera de la app.
Future<void> openUpdateLink(BuildContext context, String url) async {
  final messenger = ScaffoldMessenger.maybeOf(context);
  var opened = false;
  try {
    opened = await launchUrl(Uri.parse(url), mode: LaunchMode.externalApplication);
  } catch (_) {
    opened = false;
  }
  if (!opened) {
    messenger?.showSnackBar(const SnackBar(content: Text('No se pudo abrir el enlace de descarga. Pídeselo a RRHH.')));
  }
}

/// La versión que esta app puede descargar e instalar ella misma, si es más nueva que la instalada.
final inAppUpdateProvider = Provider<AndroidUpdate?>((ref) {
  final update = ref.watch(appConfigProvider.select((s) => s.config.mobile.androidUpdate));
  if (update == null || ref.watch(appChannelProvider) != 'apk') return null;
  return Semver.isLower(ref.watch(appVersionProvider), update.version) ? update : null;
});

/// ¿Hay forma de actualizar desde aquí? (dentro de la app, por Google Play o con un enlace)
bool canUpdate(WidgetRef ref) =>
    ref.watch(inAppUpdateProvider) != null ||
    ref.watch(appChannelProvider) == 'play' ||
    ref.watch(appConfigProvider.select((s) => s.config.mobile.updateUrl)) != null;

/// Botón «Actualizar» del aviso y de Mi perfil.
Future<void> startUpdate(BuildContext context, WidgetRef ref) async {
  final update = ref.read(inAppUpdateProvider);
  if (update != null) {
    await showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      useRootNavigator: true,
      showDragHandle: true,
      builder: (_) => SafeArea(
        child: SingleChildScrollView(padding: const EdgeInsets.fromLTRB(24, 8, 24, 24), child: UpdatePanel(update: update)),
      ),
    );
    return;
  }
  await _updateFromStore(context, ref);
}

/// Google Play (con su propia pantalla de avance) o, si no se puede, el enlace del panel.
Future<void> _updateFromStore(BuildContext context, WidgetRef ref) async {
  final messenger = ScaffoldMessenger.maybeOf(context);
  final url = ref.read(appConfigProvider).config.mobile.updateUrl;
  if (ref.read(appChannelProvider) == 'play') {
    if (await ref.read(updatePlatformProvider).playUpdate()) return;
    if (url == null) {
      messenger?.showSnackBar(const SnackBar(content: Text('Google Play todavía no tiene la nueva versión. Inténtalo más tarde.')));
      return;
    }
  }
  if (url != null && context.mounted) await openUpdateLink(context, url);
}

/// App instalada desde Google Play: al abrirla pregunta a la tienda si hay una
/// versión más nueva y, si la hay, muestra la pantalla de actualización de Google.
class PlayUpdateListener extends ConsumerStatefulWidget {
  const PlayUpdateListener({super.key});

  @override
  ConsumerState<PlayUpdateListener> createState() => _PlayUpdateListenerState();
}

class _PlayUpdateListenerState extends ConsumerState<PlayUpdateListener> {
  @override
  void initState() {
    super.initState();
    if (ref.read(appChannelProvider) == 'play') unawaited(ref.read(updatePlatformProvider).playUpdate());
  }

  @override
  Widget build(BuildContext context) => const SizedBox.shrink();
}

/// Pantalla bloqueante: la versión instalada ya no está soportada
/// (`force_update` o un 426 APP_UPDATE_REQUIRED). No hay forma de seguir.
class UpdateScreen extends ConsumerStatefulWidget {
  const UpdateScreen({super.key});

  @override
  ConsumerState<UpdateScreen> createState() => _UpdateScreenState();
}

class _UpdateScreenState extends ConsumerState<UpdateScreen> {
  bool _checking = false;

  @override
  void initState() {
    super.initState();
    // Un 426 puede llegar antes que la configuración con los datos de la descarga
    Future.microtask(() {
      if (mounted) ref.read(appConfigProvider.notifier).refresh();
    });
  }

  /// Por si la empresa bajó la versión mínima: se vuelve a consultar.
  Future<void> _retry() async {
    setState(() => _checking = true);
    ref.read(serverUpdateRequiredProvider.notifier).clear();
    await ref.read(appConfigProvider.notifier).refresh();
    if (mounted) setState(() => _checking = false);
  }

  @override
  Widget build(BuildContext context) {
    final config = ref.watch(appConfigProvider.select((s) => s.config));
    final update = ref.watch(inAppUpdateProvider);
    final busy = ref.watch(appUpdaterProvider.select((s) => s.busy));
    final contact = config.contact;
    final help = [?contact.phone, ?contact.email].join(' · ');
    final theme = Theme.of(context);

    return PopScope(
      canPop: false,
      child: Scaffold(
        body: SafeArea(
          child: Center(
            child: SingleChildScrollView(
              padding: const EdgeInsets.all(24),
              child: ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 440),
                child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                  const BrandLogo(height: 56),
                  const SizedBox(height: 32),
                  if (update != null) UpdatePanel(update: update, required: true) else _StoreUpdate(onUpdate: () => _updateFromStore(context, ref)),
                  if (!busy) ...[
                    const SizedBox(height: 8),
                    TextButton(onPressed: _checking ? null : _retry, child: const Text('Ya actualicé, volver a revisar')),
                  ],
                  if (help.isNotEmpty) ...[
                    const SizedBox(height: 16),
                    SelectableText(
                      '¿Necesitas ayuda? $help',
                      textAlign: TextAlign.center,
                      style: theme.textTheme.bodySmall?.copyWith(color: theme.colorScheme.onSurfaceVariant),
                    ),
                  ],
                ]),
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// Actualización obligatoria sin descarga propia: Google Play, iPhone o un enlace del panel.
class _StoreUpdate extends ConsumerWidget {
  const _StoreUpdate({required this.onUpdate});

  final VoidCallback onUpdate;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final possible = canUpdate(ref);

    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Icon(Icons.system_update_rounded, size: 72, color: scheme.primary),
      const SizedBox(height: 20),
      Text('Actualiza para continuar',
          textAlign: TextAlign.center, style: theme.textTheme.headlineSmall?.copyWith(fontWeight: FontWeight.w800)),
      const SizedBox(height: 8),
      Text(
        possible
            ? 'Tu versión (${ref.watch(appVersionProvider)}) ya no es compatible. Instala la nueva para seguir.'
            : 'Tu versión (${ref.watch(appVersionProvider)}) ya no es compatible. Pide la nueva a RR. HH.',
        textAlign: TextAlign.center,
        style: theme.textTheme.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
      ),
      if (possible) ...[
        const SizedBox(height: 28),
        FilledButton.icon(
          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(54)),
          onPressed: onUpdate,
          icon: const Icon(Icons.download_rounded),
          label: const Text('Actualizar'),
        ),
      ],
    ]);
  }
}

/// Aviso descartable (una vez por arranque) cuando hay una versión más nueva.
class UpdateBanner extends ConsumerWidget {
  const UpdateBanner({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final level = ref.watch(updateLevelProvider);
    final dismissed = ref.watch(updateBannerDismissedProvider);
    if (level != UpdateLevel.optional || dismissed) return const SizedBox.shrink();

    final latest = ref.watch(appConfigProvider.select((s) => s.config.mobile.latestVersion));
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final dark = theme.brightness == Brightness.dark;

    // Tarjeta flotante bajo la barra de estado: ícono, título, versión y botón
    return SafeArea(
      bottom: false,
      child: Container(
        key: const Key('update-banner'),
        margin: const EdgeInsets.fromLTRB(12, 8, 12, 4),
        padding: const EdgeInsets.fromLTRB(12, 10, 4, 10),
        decoration: BoxDecoration(
          color: dark ? scheme.surfaceContainerHigh : Colors.white,
          borderRadius: BorderRadius.circular(14),
          border: Border.all(color: scheme.primary.withValues(alpha: dark ? 0.35 : 0.18)),
          boxShadow: dark ? null : [BoxShadow(color: scheme.primary.withValues(alpha: 0.12), blurRadius: 16, offset: const Offset(0, 6))],
        ),
        child: Row(children: [
          Container(
            width: 40,
            height: 40,
            decoration: BoxDecoration(color: scheme.primary.withValues(alpha: 0.12), borderRadius: BorderRadius.circular(10)),
            child: Icon(Icons.rocket_launch_rounded, color: scheme.primary, size: 22),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisSize: MainAxisSize.min, children: [
              Text('Nueva versión disponible', style: theme.textTheme.titleSmall?.copyWith(fontWeight: FontWeight.w800)),
              const SizedBox(height: 2),
              Text(
                latest == null ? 'Incluye mejoras y correcciones.' : 'Versión $latest con mejoras y correcciones.',
                style: theme.textTheme.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
              ),
            ]),
          ),
          if (canUpdate(ref)) ...[
            const SizedBox(width: 8),
            FilledButton(
              style: FilledButton.styleFrom(
                visualDensity: VisualDensity.compact,
                padding: const EdgeInsets.symmetric(horizontal: 14),
                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
              ),
              onPressed: () => startUpdate(context, ref),
              child: const Text('Actualizar'),
            ),
          ],
          IconButton(
            tooltip: 'Ahora no',
            visualDensity: VisualDensity.compact,
            icon: Icon(Icons.close_rounded, color: scheme.onSurfaceVariant, size: 20),
            onPressed: () => ref.read(updateBannerDismissedProvider.notifier).dismiss(),
          ),
        ]),
      ),
    );
  }
}
