import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:tunesa_mobile/core/push/push_options.dart';
import 'package:tunesa_mobile/core/theme/app_theme.dart';
import 'package:tunesa_mobile/features/notifications/domain/models.dart';
import 'package:tunesa_mobile/features/requisitions/data/requisition_repository.dart';
import 'package:tunesa_mobile/features/requisitions/domain/models.dart';
import 'package:tunesa_mobile/features/requisitions/presentation/new_requisition_screen.dart';
import 'package:tunesa_mobile/features/requisitions/presentation/requisitions_screen.dart';

class _FakeRepository implements RequisitionRepository {
  final sent = <(String, String?, String?)>[];

  @override
  Future<RequisitionOptions> options() async => RequisitionOptions.fromJson({
        'company': 'Turismo Negreiros',
        'name': 'Ana Ruiz',
        'email': 'ana@tn.test',
        'position': 'COUNTER',
        'agencies': [
          {'name': 'AG. PIURA', 'address': 'TERRAPUERTO', 'place': 'AG. PIURA · TERRAPUERTO'},
          {'name': 'AG. TRUJILLO', 'address': 'Prol. César Vallejo 1390, Urb. Andrés Rázuri, La Libertad - Trujillo', 'place': 'AG. TRUJILLO · Prol. César Vallejo 1390'},
        ],
        'places': ['AG. PIURA · TERRAPUERTO', 'AG. TRUJILLO · Prol. César Vallejo 1390'],
      });

  @override
  Future<Requisition> create({required String detail, String? agency, String? deliveryPlace}) async {
    sent.add((detail, agency, deliveryPlace));
    return Requisition.fromJson({'id': 1, 'code': 'RQ-TN-TRUX01-000001-2026', 'detail': detail});
  }

  @override
  dynamic noSuchMethod(Invocation invocation) => super.noSuchMethod(invocation);
}

void main() {
  testWidgets('solo se escribe la glosa: la agencia trae su lugar de entrega', (tester) async {
    tester.view.physicalSize = const Size(360, 780);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final repo = _FakeRepository();

    await tester.pumpWidget(ProviderScope(
      overrides: [requisitionRepositoryProvider.overrideWithValue(repo)],
      child: MaterialApp(
        theme: AppTheme.light(),
        home: Builder(
          builder: (context) => Scaffold(
            body: TextButton(
              onPressed: () => Navigator.of(context).push(MaterialPageRoute<bool>(builder: (_) => const NewRequisitionScreen())),
              child: const Text('abrir'),
            ),
          ),
        ),
      ),
    ));
    await tester.tap(find.text('abrir'));
    await tester.pumpAndSettle();
    expect(find.text('COUNTER'), findsOneWidget);
    expect(find.text('Turismo Negreiros'), findsOneWidget);

    await tester.tap(find.byKey(const Key('requisition-agency')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('AG. TRUJILLO').last);
    await tester.pumpAndSettle();

    final send = find.text('Enviar requerimiento');
    await tester.scrollUntilVisible(send, 100, scrollable: find.byType(Scrollable).first);
    await tester.tap(send);
    await tester.pumpAndSettle();
    expect(repo.sent, isEmpty, reason: 'sin glosa no se envía');

    await tester.enterText(find.byKey(const Key('requisition-detail')), 'Dos sillas para el counter');
    await tester.pumpAndSettle();
    await tester.scrollUntilVisible(send, 100, scrollable: find.byType(Scrollable).first);
    await tester.tap(send);
    await tester.pumpAndSettle();
    expect(repo.sent, [('Dos sillas para el counter', 'AG. TRUJILLO', 'AG. TRUJILLO · Prol. César Vallejo 1390')]);
    expect(tester.takeException(), isNull);
  });

  test('el aviso abre mis requerimientos; el de aprobar se atiende en el panel', () {
    expect(AppNotification.routeFor('requisition.approved'), '/requisitions');
    expect(AppNotification.routeFor('requisition.pending'), isNull);
    expect(pushRouteFor({'type': 'requisition.rejected', 'screen': 'requisitions'}), '/requisitions');
    expect(pushRouteFor({'type': 'requisition.pending', 'screen': 'requisitions'}), '/notifications');
  });
}
