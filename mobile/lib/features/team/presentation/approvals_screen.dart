import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_exception.dart';
import '../../../core/utils/formatters.dart';
import '../../../core/widgets/async_views.dart';
import '../../attendance/data/overtime_requests.dart';
import '../domain/models.dart';
import 'team_providers.dart';
import '../../../core/widgets/page_padding.dart';
import '../../../core/widgets/skeleton.dart';

/// Bandeja del supervisor / RRHH: solicitudes pendientes con aprobar y rechazar.
class ApprovalsScreen extends ConsumerWidget {
  const ApprovalsScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final approvals = ref.watch(approvalsProvider);
    // Solicitudes de horas extra por revisar: van primero, aparte de los permisos
    final overtime = ref.watch(overtimeApprovalsProvider).value ?? const <OvertimeRequest>[];

    return Scaffold(
      appBar: AppBar(title: const Text('Aprobaciones')),
      body: approvals.whenSkeleton(
        loading: () => const SkeletonList(trailing: true),
        error: (e, _) => ErrorView(error: e, onRetry: () => ref.invalidate(approvalsProvider)),
        data: (paged) {
          final list = paged.items;
          final controller = ref.read(approvalsProvider.notifier);
          return RefreshIndicator(
            onRefresh: () {
              ref.invalidate(overtimeApprovalsProvider);
              return ref.refresh(approvalsProvider.future);
            },
            child: list.isEmpty && overtime.isEmpty
                ? ListView(children: const [
                    SizedBox(height: 80),
                    EmptyView(icon: Icons.task_alt_rounded, message: 'No hay solicitudes pendientes de aprobación.'),
                  ])
                : NotificationListener<ScrollNotification>(
                    onNotification: (n) => loadMoreOnScroll(n, controller.loadMore),
                    child: ListView.builder(
                      padding: pagePadding(context),
                      itemCount: list.length + overtime.length + 2,
                      itemBuilder: (_, i) {
                        if (i == 0) {
                          return Padding(
                            padding: const EdgeInsets.only(bottom: 8),
                            child: Text('${paged.total + overtime.length} pendiente(s)', style: Theme.of(context).textTheme.labelLarge),
                          );
                        }
                        if (i <= overtime.length) return _OvertimeCard(key: ValueKey('ot-${overtime[i - 1].id}'), item: overtime[i - 1]);
                        final j = i - overtime.length;
                        if (j <= list.length) return _ApprovalCard(key: ValueKey(list[j - 1].id), item: list[j - 1]);
                        return LoadMoreFooter(
                          hasMore: paged.hasMore,
                          loading: paged.loadingMore,
                          error: paged.loadMoreError,
                          onLoadMore: () => controller.loadMore(retry: true),
                        );
                      },
                    ),
                  ),
          );
        },
      ),
    );
  }
}

class _ApprovalCard extends ConsumerStatefulWidget {
  const _ApprovalCard({super.key, required this.item});

  final ApprovalRequest item;

  @override
  ConsumerState<_ApprovalCard> createState() => _ApprovalCardState();
}

class _ApprovalCardState extends ConsumerState<_ApprovalCard> {
  bool _busy = false;

  Future<void> _approve() async {
    if (widget.item.request.requiresPayChoice) {
      final withPay = await showDialog<bool>(
        context: context,
        builder: (_) => _PayChoiceDialog(employeeName: widget.item.employeeName, typeLabel: widget.item.request.typeLabel),
      );
      if (withPay == null) return;
      await _review(approve: true, withPay: withPay);
      return;
    }
    final ok = await showDialog<bool>(
      context: context,
      builder: (c) => AlertDialog(
        title: const Text('Aprobar solicitud'),
        content: Text('¿Aprobar la solicitud de ${widget.item.employeeName}?'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(c, false), child: const Text('Volver')),
          FilledButton(onPressed: () => Navigator.pop(c, true), child: const Text('Aprobar')),
        ],
      ),
    );
    if (ok != true) return;
    await _review(approve: true);
  }

  Future<void> _reject() async {
    final reason = await showDialog<String>(
      context: context,
      builder: (_) => _RejectDialog(employeeName: widget.item.employeeName),
    );
    if (reason == null) return;
    await _review(approve: false, notes: reason);
  }

  Future<void> _review({required bool approve, String? notes, bool? withPay}) async {
    setState(() => _busy = true);
    try {
      await ref.read(approvalsProvider.notifier).review(widget.item.id, approve: approve, notes: notes, withPay: withPay);
      if (mounted) showSnack(context, approve ? 'Solicitud aprobada.' : 'Solicitud rechazada.');
    } on ApiException catch (e) {
      if (mounted) {
        showSnack(context, e.isForbidden && e.code == 'INSUFFICIENT_PERMISSION' ? 'No tienes permiso para revisar solicitudes.' : e.message,
            error: true);
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final item = widget.item;
    final r = item.request;
    final theme = Theme.of(context);
    final range = r.startDate == r.endDate ? Fmt.date(r.startDate) : '${Fmt.date(r.startDate)} al ${Fmt.date(r.endDate)}';
    final hours = r.startTime != null ? ' · ${Fmt.clock(r.startTime)} – ${Fmt.clock(r.endTime)}' : '';
    final days = r.days == r.days.roundToDouble() ? r.days.toInt().toString() : r.days.toString();

    return Card(
      margin: const EdgeInsets.only(bottom: 12),
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Row(children: [
            const Icon(Icons.person_outline_rounded, size: 20),
            const SizedBox(width: 6),
            Expanded(
              child: Text(
                item.employeeCode != null ? '${item.employeeName} · ${item.employeeCode}' : item.employeeName,
                style: theme.textTheme.titleMedium,
              ),
            ),
          ]),
          const SizedBox(height: 6),
          Text(r.typeLabel, style: theme.textTheme.titleSmall),
          Text('$range$hours · $days día(s)'),
          const SizedBox(height: 8),
          Text(r.reason, maxLines: 4, overflow: TextOverflow.ellipsis),
          if (r.hasAttachment) ...[
            const SizedBox(height: 6),
            Row(children: [
              Icon(Icons.attach_file_rounded, size: 16, color: theme.colorScheme.outline),
              const SizedBox(width: 4),
              Text('Con sustento adjunto (revísalo en la web)', style: theme.textTheme.bodySmall),
            ]),
          ],
          if (item.createdAt != null) ...[
            const SizedBox(height: 6),
            Text('Enviada el ${Fmt.date(item.createdAt)}', style: theme.textTheme.bodySmall),
          ],
          const SizedBox(height: 12),
          if (_busy)
            const Align(
              alignment: Alignment.centerRight,
              child: SizedBox.square(dimension: 28, child: CircularProgressIndicator(strokeWidth: 3)),
            )
          else
            Row(mainAxisAlignment: MainAxisAlignment.end, children: [
              OutlinedButton.icon(
                style: OutlinedButton.styleFrom(foregroundColor: theme.colorScheme.error),
                onPressed: _reject,
                icon: const Icon(Icons.close_rounded),
                label: const Text('Rechazar'),
              ),
              const SizedBox(width: 8),
              FilledButton.icon(onPressed: _approve, icon: const Icon(Icons.check_rounded), label: const Text('Aprobar')),
            ]),
        ]),
      ),
    );
  }
}

/// Pide el motivo del rechazo (obligatorio en el backend, máx. 1000 caracteres).
/// Aprobar un permiso: con o sin goce, sin opción marcada por defecto (decisión de la empresa).
class _PayChoiceDialog extends StatefulWidget {
  const _PayChoiceDialog({required this.employeeName, required this.typeLabel});

  final String employeeName;
  final String typeLabel;

  @override
  State<_PayChoiceDialog> createState() => _PayChoiceDialogState();
}

class _PayChoiceDialogState extends State<_PayChoiceDialog> {
  bool? _withPay;

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: const Text('Aprobar solicitud'),
      content: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
        Text('${widget.typeLabel} de ${widget.employeeName}. Elige cómo se trata:'),
        const SizedBox(height: 12),
        SegmentedButton<bool>(
          segments: const [
            ButtonSegment(value: true, label: Text('Con goce')),
            ButtonSegment(value: false, label: Text('Sin goce')),
          ],
          selected: {?_withPay},
          emptySelectionAllowed: true,
          showSelectedIcon: false,
          onSelectionChanged: (s) => setState(() => _withPay = s.isEmpty ? null : s.first),
        ),
        const SizedBox(height: 8),
        Text('Las horas del permiso no se suman como trabajadas.', style: Theme.of(context).textTheme.bodySmall),
      ]),
      actions: [
        TextButton(onPressed: () => Navigator.pop(context), child: const Text('Volver')),
        FilledButton(onPressed: _withPay == null ? null : () => Navigator.pop(context, _withPay), child: const Text('Aprobar')),
      ],
    );
  }
}

class _RejectDialog extends StatefulWidget {
  const _RejectDialog({required this.employeeName});

  final String employeeName;

  @override
  State<_RejectDialog> createState() => _RejectDialogState();
}

class _RejectDialogState extends State<_RejectDialog> {
  final _formKey = GlobalKey<FormState>();
  final _reason = TextEditingController();

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  void _submit() {
    if (_formKey.currentState?.validate() ?? false) Navigator.pop(context, _reason.text.trim());
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: const Text('Rechazar solicitud'),
      content: Form(
        key: _formKey,
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text('${widget.employeeName} verá este motivo.'),
          const SizedBox(height: 12),
          TextFormField(
            controller: _reason,
            autofocus: true,
            maxLines: 3,
            maxLength: 1000,
            textCapitalization: TextCapitalization.sentences,
            decoration: const InputDecoration(labelText: 'Motivo del rechazo', border: OutlineInputBorder()),
            validator: (v) => (v == null || v.trim().isEmpty) ? 'Escribe el motivo' : null,
          ),
        ]),
      ),
      actions: [
        TextButton(onPressed: () => Navigator.pop(context), child: const Text('Volver')),
        FilledButton(onPressed: _submit, child: const Text('Rechazar')),
      ],
    );
  }
}

/// Solicitud de horas extra de alguien del equipo: aprobar o rechazar (con motivo).
class _OvertimeCard extends ConsumerStatefulWidget {
  const _OvertimeCard({super.key, required this.item});

  final OvertimeRequest item;

  @override
  ConsumerState<_OvertimeCard> createState() => _OvertimeCardState();
}

class _OvertimeCardState extends ConsumerState<_OvertimeCard> {
  bool _busy = false;

  String get _name => widget.item.employeeName ?? 'Colaborador';

  Future<void> _approve() async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (c) => AlertDialog(
        title: const Text('Aprobar horas extra'),
        content: Text('¿Aprobar las horas extra de $_name? Se pagan las que marque ese día, hasta lo aprobado.'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(c, false), child: const Text('Volver')),
          FilledButton(onPressed: () => Navigator.pop(c, true), child: const Text('Aprobar')),
        ],
      ),
    );
    if (ok == true) await _review(approve: true);
  }

  Future<void> _reject() async {
    final reason = await showDialog<String>(context: context, builder: (_) => _RejectDialog(employeeName: _name));
    if (reason != null) await _review(approve: false, notes: reason);
  }

  Future<void> _review({required bool approve, String? notes}) async {
    setState(() => _busy = true);
    try {
      await ref.read(overtimeRequestRepositoryProvider).review(widget.item.id, approve: approve, notes: notes);
      ref.invalidate(overtimeApprovalsProvider);
      if (mounted) showSnack(context, approve ? 'Horas extra aprobadas.' : 'Horas extra rechazadas.');
    } on ApiException catch (e) {
      if (mounted) showSnack(context, e.message, error: true);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final r = widget.item;
    final theme = Theme.of(context);
    final hours = r.hours.toStringAsFixed(2).replaceFirst(RegExp(r'\.?0+$'), '');

    return Card(
      margin: const EdgeInsets.only(bottom: 12),
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Row(children: [
            const Icon(Icons.person_outline_rounded, size: 20),
            const SizedBox(width: 6),
            Expanded(child: Text(r.employeeCode != null ? '$_name · ${r.employeeCode}' : _name, style: theme.textTheme.titleMedium)),
          ]),
          const SizedBox(height: 6),
          Text('Solicitud de horas extras', style: theme.textTheme.titleSmall),
          Text('${Fmt.date(r.workDate)} · ${Fmt.clock(r.startTime)} – ${Fmt.clock(r.endTime)} · $hours h'),
          const SizedBox(height: 8),
          Text(r.reason, maxLines: 4, overflow: TextOverflow.ellipsis),
          const SizedBox(height: 12),
          if (_busy)
            const Align(alignment: Alignment.centerRight, child: SizedBox.square(dimension: 28, child: CircularProgressIndicator(strokeWidth: 3)))
          else
            Row(mainAxisAlignment: MainAxisAlignment.end, children: [
              OutlinedButton.icon(
                style: OutlinedButton.styleFrom(foregroundColor: theme.colorScheme.error),
                onPressed: _reject,
                icon: const Icon(Icons.close_rounded),
                label: const Text('Rechazar'),
              ),
              const SizedBox(width: 8),
              FilledButton.icon(onPressed: _approve, icon: const Icon(Icons.check_rounded), label: const Text('Aprobar')),
            ]),
        ]),
      ),
    );
  }
}