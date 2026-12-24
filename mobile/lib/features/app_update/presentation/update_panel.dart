import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/config/app_config.dart';
import '../../../core/config/app_config_controller.dart';
import '../../../core/config/version_gate.dart';
import '../app_updater.dart';

/// Ícono, versión, novedades, avance y botón de la actualización. Lo comparten la pantalla
/// obligatoria (UpdateScreen) y la hoja del aviso opcional.
class UpdatePanel extends ConsumerWidget {
  const UpdatePanel({super.key, required this.update, this.required = false});

  final AndroidUpdate update;
  final bool required;

  static String _mb(int bytes) => (bytes / (1024 * 1024)).toStringAsFixed(1);

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final state = ref.watch(appUpdaterProvider);
    final updater = ref.read(appUpdaterProvider.notifier);
    final installed = ref.watch(appVersionProvider);
    final notes = (ref.watch(appConfigProvider.select((s) => s.config.mobile.updateNotes)) ?? '')
        .split('\n')
        .map((l) => l.trim().replaceFirst(RegExp(r'^[-•*]\s*'), ''))
        .where((l) => l.isNotEmpty)
        .toList();
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final muted = theme.textTheme.bodyMedium?.copyWith(color: scheme.onSurfaceVariant);

    return Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Center(child: _Badge(state: state)),
      const SizedBox(height: 24),
      Text(
        switch (state.step) {
          UpdateStep.idle => required ? 'Actualiza para continuar' : 'Nueva versión disponible',
          UpdateStep.downloading => 'Descargando la actualización',
          UpdateStep.verifying => 'Comprobando el archivo',
          UpdateStep.needsPermission => 'Falta un permiso',
          UpdateStep.ready => 'Lista para instalar',
          UpdateStep.failed => 'No se completó la actualización',
        },
        textAlign: TextAlign.center,
        style: theme.textTheme.headlineSmall?.copyWith(fontWeight: FontWeight.w800),
      ),
      const SizedBox(height: 8),
      Text(
        switch (state.step) {
          UpdateStep.idle => 'Tienes la $installed. La ${update.version} se instala aquí mismo y no pierdes tus datos.',
          UpdateStep.downloading => 'Mantén la app abierta. Si se corta la señal, sigue desde donde quedó.',
          UpdateStep.verifying => 'Un momento, ya casi está.',
          UpdateStep.needsPermission =>
            'Android pide permiso para instalar la actualización. Toca «Dar permiso», activa «Permitir de esta fuente» y vuelve a la app.',
          UpdateStep.ready => 'Toca «Instalar» en el mensaje de Android. Al terminar, vuelve a abrir la app.',
          UpdateStep.failed => state.error ?? 'Vuelve a intentarlo.',
        },
        textAlign: TextAlign.center,
        style: muted,
      ),
      if (state.busy) ...[
        const SizedBox(height: 24),
        TweenAnimationBuilder<double>(
          tween: Tween(end: state.progress),
          duration: const Duration(milliseconds: 300),
          builder: (_, value, _) => ClipRRect(
            borderRadius: BorderRadius.circular(8),
            child: LinearProgressIndicator(
              value: state.step == UpdateStep.verifying ? null : value,
              minHeight: 10,
              backgroundColor: scheme.primary.withValues(alpha: 0.12),
              semanticsLabel: 'Avance de la descarga',
            ),
          ),
        ),
        const SizedBox(height: 8),
        if (state.total > 0)
          Text('${_mb(state.received)} de ${_mb(state.total)} MB', textAlign: TextAlign.center, style: theme.textTheme.bodySmall),
      ],
      if (state.step == UpdateStep.idle && notes.isNotEmpty) ...[
        const SizedBox(height: 20),
        Container(
          padding: const EdgeInsets.all(16),
          decoration: BoxDecoration(
            color: scheme.primary.withValues(alpha: 0.06),
            borderRadius: BorderRadius.circular(16),
          ),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text('Novedades', style: theme.textTheme.titleSmall?.copyWith(fontWeight: FontWeight.w800)),
            for (final note in notes)
              Padding(
                padding: const EdgeInsets.only(top: 8),
                child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Icon(Icons.check_circle_rounded, size: 18, color: scheme.primary),
                  const SizedBox(width: 8),
                  Expanded(child: Text(note, style: theme.textTheme.bodyMedium)),
                ]),
              ),
          ]),
        ),
      ],
      if (!state.busy) ...[
        const SizedBox(height: 28),
        FilledButton.icon(
          key: const Key('update-action'),
          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(54)),
          onPressed: switch (state.step) {
            UpdateStep.needsPermission => updater.openPermission,
            UpdateStep.ready => updater.install,
            _ => () => updater.start(update),
          },
          icon: Icon(switch (state.step) {
            UpdateStep.needsPermission => Icons.lock_open_rounded,
            UpdateStep.ready => Icons.install_mobile_rounded,
            UpdateStep.failed => Icons.refresh_rounded,
            _ => Icons.download_rounded,
          }),
          label: Text(switch (state.step) {
            UpdateStep.needsPermission => 'Dar permiso',
            UpdateStep.ready => 'Instalar',
            UpdateStep.failed => 'Reintentar',
            _ => 'Actualizar',
          }),
        ),
      ],
    ]);
  }
}

/// Círculo con el porcentaje mientras descarga y un ícono en los demás pasos.
class _Badge extends StatelessWidget {
  const _Badge({required this.state});

  final UpdateState state;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final failed = state.step == UpdateStep.failed;
    final color = failed ? theme.colorScheme.error : theme.colorScheme.primary;

    return Container(
      width: 112,
      height: 112,
      alignment: Alignment.center,
      decoration: BoxDecoration(shape: BoxShape.circle, color: color.withValues(alpha: 0.12)),
      child: state.step == UpdateStep.downloading
          ? Text('${state.percent} %', style: theme.textTheme.headlineMedium?.copyWith(fontWeight: FontWeight.w800, color: color))
          : Icon(
              switch (state.step) {
                UpdateStep.failed => Icons.cloud_off_rounded,
                UpdateStep.needsPermission => Icons.verified_user_rounded,
                UpdateStep.verifying || UpdateStep.ready => Icons.check_rounded,
                _ => Icons.rocket_launch_rounded,
              },
              size: 52,
              color: color,
            ),
    );
  }
}
