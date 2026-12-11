import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_exception.dart';
import '../../../core/utils/formatters.dart';
import '../../../core/widgets/async_views.dart';
import '../../../core/widgets/page_padding.dart';
import '../../../core/widgets/picker_field.dart';
import '../data/overtime_requests.dart';

/// Solicitud de horas extra: día, hora de inicio y fin (el total se calcula solo) y motivo obligatorio.
/// Va aparte del permiso por horas, que es solo para salir antes de la hora.
class OvertimeRequestScreen extends ConsumerStatefulWidget {
  const OvertimeRequestScreen({super.key});

  /// Mismo mínimo que el backend (OvertimeRequest::REASON_MIN)
  static const reasonMin = 10;

  @override
  ConsumerState<OvertimeRequestScreen> createState() => _OvertimeRequestScreenState();
}

class _OvertimeRequestScreenState extends ConsumerState<OvertimeRequestScreen> {
  final _formKey = GlobalKey<FormState>();
  final _reason = TextEditingController();
  DateTime _date = DateUtils.dateOnly(DateTime.now());
  TimeOfDay? _start;
  TimeOfDay? _end;
  bool _sending = false;
  ApiException? _error;

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  static int _minutes(TimeOfDay t) => t.hour * 60 + t.minute;

  static String _hhmm(TimeOfDay t) => '${t.hour.toString().padLeft(2, '0')}:${t.minute.toString().padLeft(2, '0')}';

  /// Total en horas o null si falta una hora o el rango no es válido
  int? get _totalMinutes {
    final (s, e) = (_start, _end);
    if (s == null || e == null || _minutes(e) <= _minutes(s)) return null;
    return _minutes(e) - _minutes(s);
  }

  static String _duration(int minutes) {
    final h = minutes ~/ 60, m = minutes % 60;
    return m == 0 ? '$h h' : (h == 0 ? '$m min' : '$h h $m min');
  }

  Future<void> _pickDate() async {
    final today = DateUtils.dateOnly(DateTime.now());
    final picked = await showDatePicker(
      context: context,
      initialDate: _date,
      firstDate: today.subtract(const Duration(days: 30)),
      lastDate: today.add(const Duration(days: 30)),
      helpText: 'Día de las horas extra',
    );
    if (picked != null) setState(() => _date = picked);
  }

  Future<void> _pickTime(bool start) async {
    final time = await showTimePicker(context: context, initialTime: (start ? _start : _end) ?? TimeOfDay.now());
    if (time != null) setState(() => start ? _start = time : _end = time);
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;
    if (_start == null || _end == null) {
      showSnack(context, 'Indica la hora de inicio y de fin.', error: true);
      return;
    }
    if (_totalMinutes == null) {
      showSnack(context, 'La hora de fin debe ser posterior a la hora de inicio.', error: true);
      return;
    }
    setState(() {
      _sending = true;
      _error = null;
    });
    try {
      await ref.read(overtimeRequestRepositoryProvider).create(date: _date, start: _hhmm(_start!), end: _hhmm(_end!), reason: _reason.text.trim());
      ref.invalidate(myOvertimeRequestsProvider);
      if (!mounted) return;
      showSnack(context, 'Solicitud enviada. Te avisaremos cuando tu jefatura la revise.');
      Navigator.of(context).pop(true);
    } on ApiException catch (e) {
      setState(() => _error = e);
    } finally {
      if (mounted) setState(() => _sending = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final total = _totalMinutes;
    final invalidRange = _start != null && _end != null && total == null;
    final fieldError = _error?.fieldError('work_date') ?? _error?.fieldError('start_time') ?? _error?.fieldError('end_time');

    return Scaffold(
      appBar: AppBar(title: const Text('Solicitud de horas extras')),
      body: Form(
        key: _formKey,
        child: ListView(padding: pagePadding(context), children: [
          PickerField(label: 'Fecha', icon: Icons.event_outlined, value: Fmt.date(_date), placeholder: 'Elegir día', onTap: _pickDate),
          const SizedBox(height: 12),
          Row(children: [
            Expanded(
              child: PickerField(
                key: const Key('overtime-start'),
                label: 'Hora de inicio',
                icon: Icons.schedule,
                value: _start == null ? null : Fmt.clock(_hhmm(_start!)),
                placeholder: '--:--',
                onTap: () => _pickTime(true),
              ),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: PickerField(
                key: const Key('overtime-end'),
                label: 'Hora de fin',
                icon: Icons.schedule,
                value: _end == null ? null : Fmt.clock(_hhmm(_end!)),
                placeholder: '--:--',
                onTap: () => _pickTime(false),
              ),
            ),
          ]),
          const SizedBox(height: 8),
          // Total: se calcula solo, no se edita
          InputDecorator(
            decoration: InputDecoration(labelText: 'Total de horas', errorText: invalidRange ? 'La hora de fin debe ser posterior a la de inicio' : null),
            child: Text(total == null ? '—' : _duration(total), key: const Key('overtime-total'), style: theme.textTheme.titleMedium),
          ),
          if (fieldError != null) ...[
            const SizedBox(height: 8),
            Text(fieldError, style: TextStyle(color: theme.colorScheme.error)),
          ],
          const SizedBox(height: 12),
          TextFormField(
            controller: _reason,
            maxLines: 4,
            maxLength: 1000,
            textCapitalization: TextCapitalization.sentences,
            decoration: InputDecoration(labelText: 'Motivo', alignLabelWithHint: true, errorText: _error?.fieldError('reason')),
            validator: (v) {
              final text = v?.trim() ?? '';
              if (text.isEmpty) return 'El motivo es obligatorio';
              if (text.length < OvertimeRequestScreen.reasonMin) return 'Mínimo ${OvertimeRequestScreen.reasonMin} caracteres';
              return null;
            },
          ),
          Text('Tu jefatura la revisa. Si la aprueba, se pagan las horas que marques ese día, hasta lo aprobado.',
              style: theme.textTheme.bodySmall?.copyWith(color: theme.colorScheme.onSurfaceVariant)),
          if (_error != null && _error!.fieldErrors.isEmpty) ...[
            const SizedBox(height: 12),
            Text(_error!.message, style: TextStyle(color: theme.colorScheme.error)),
          ],
          const SizedBox(height: 24),
          FilledButton(
            key: const Key('overtime-submit'),
            onPressed: _sending ? null : _submit,
            child: _sending
                ? const SizedBox.square(dimension: 22, child: CircularProgressIndicator(strokeWidth: 2.5))
                : const Text('Enviar solicitud'),
          ),
        ]),
      ),
    );
  }
}
