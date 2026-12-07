import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_exception.dart';
import '../../../core/widgets/async_views.dart';
import '../../../core/widgets/page_padding.dart';
import '../../../core/widgets/skeleton.dart';
import '../domain/models.dart';
import 'requisitions_screen.dart';

/// Nuevo requerimiento: solo la glosa y dónde se entrega; empresa, agencia,
/// colaborador, correo y cargo salen de su cuenta.
class NewRequisitionScreen extends ConsumerWidget {
  const NewRequisitionScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) => Scaffold(
        appBar: AppBar(title: const Text('Nuevo requerimiento')),
        body: ref.watch(requisitionOptionsProvider).whenSkeleton(
              loading: () => const SkeletonList(),
              error: (e, _) => ErrorView(error: e, onRetry: () => ref.invalidate(requisitionOptionsProvider)),
              data: (options) => _RequisitionForm(options: options),
            ),
      );
}

class _RequisitionForm extends ConsumerStatefulWidget {
  const _RequisitionForm({required this.options});

  final RequisitionOptions options;

  @override
  ConsumerState<_RequisitionForm> createState() => _RequisitionFormState();
}

class _RequisitionFormState extends ConsumerState<_RequisitionForm> {
  final _formKey = GlobalKey<FormState>();
  final _detail = TextEditingController();

  late RequisitionAgency? _agency = widget.options.agencies.firstOrNull;
  late String? _place = _placeOf(_agency);
  bool _sending = false;
  ApiException? _error;

  String? _placeOf(RequisitionAgency? agency) => widget.options.places.contains(agency?.place) ? agency?.place : null;

  @override
  void dispose() {
    _detail.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;
    setState(() {
      _sending = true;
      _error = null;
    });
    try {
      final created = await ref
          .read(requisitionRepositoryProvider)
          .create(detail: _detail.text.trim(), agency: _agency?.name, deliveryPlace: _place);
      if (!mounted) return;
      showSnack(context, '${created.code} registrado. Te avisaremos cuando lo revisen.');
      Navigator.of(context).pop(true);
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e);
    } finally {
      if (mounted) setState(() => _sending = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final o = widget.options;
    final theme = Theme.of(context);
    final address = _agency?.address;

    return Form(
      key: _formKey,
      child: ListView(
        padding: pagePadding(context),
        children: [
          Card(
            margin: EdgeInsets.zero,
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(children: [
                for (final (label, value) in [
                  ('Empresa', o.company),
                  if (o.agencies.length == 1) ('Agencia', _agency?.name),
                  ('Colaborador', o.name),
                  ('Correo', o.email),
                  ('Cargo', o.position),
                  ('Sede', address),
                ])
                  if ((value ?? '').isNotEmpty)
                    Padding(
                      padding: const EdgeInsets.symmetric(vertical: 3),
                      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                        SizedBox(
                          width: 96,
                          child: Text(label, style: theme.textTheme.bodySmall?.copyWith(color: theme.colorScheme.onSurfaceVariant)),
                        ),
                        Expanded(child: Text(value!)),
                      ]),
                    ),
              ]),
            ),
          ),
          if (o.agencies.length > 1) ...[
            const SizedBox(height: 16),
            DropdownButtonFormField<RequisitionAgency>(
              key: const Key('requisition-agency'),
              initialValue: _agency,
              isExpanded: true,
              decoration: InputDecoration(labelText: 'Agencia', errorText: _error?.fieldError('agency')),
              items: [
                for (final a in o.agencies) DropdownMenuItem(value: a, child: Text(a.name, overflow: TextOverflow.ellipsis)),
              ],
              onChanged: (a) => setState(() {
                _agency = a;
                _place = _placeOf(a);
              }),
            ),
          ],
          if (o.places.isNotEmpty) ...[
            const SizedBox(height: 16),
            DropdownButtonFormField<String>(
              // Al cambiar de agencia se vuelve a armar con su dirección
              key: ValueKey('requisition-place-${_agency?.name}'),
              initialValue: _place,
              isExpanded: true,
              decoration: InputDecoration(labelText: 'Lugar de entrega', errorText: _error?.fieldError('delivery_place')),
              items: [for (final p in o.places) DropdownMenuItem(value: p, child: Text(p, overflow: TextOverflow.ellipsis))],
              onChanged: (p) => setState(() => _place = p),
              validator: (p) => p == null ? 'Elige dónde se entrega' : null,
            ),
          ],
          const SizedBox(height: 16),
          TextFormField(
            key: const Key('requisition-detail'),
            controller: _detail,
            maxLines: 6,
            maxLength: 1000,
            textCapitalization: TextCapitalization.sentences,
            decoration: InputDecoration(
              labelText: '¿Qué necesitas?',
              hintText: 'Ej.: 4 llantas para el bus ABC-123',
              alignLabelWithHint: true,
              errorText: _error?.fieldError('detail'),
            ),
            validator: (v) => (v == null || v.trim().length < 5) ? 'Describe lo que necesitas (mínimo 5 caracteres)' : null,
          ),
          if (_error != null && _error!.fieldErrors.isEmpty) ...[
            const SizedBox(height: 12),
            Text(_error!.message, style: TextStyle(color: theme.colorScheme.error)),
          ],
          const SizedBox(height: 16),
          FilledButton(
            onPressed: _sending ? null : _submit,
            child: _sending
                ? const SizedBox.square(dimension: 22, child: CircularProgressIndicator(strokeWidth: 2.5))
                : const Text('Enviar requerimiento'),
          ),
        ],
      ),
    );
  }
}
