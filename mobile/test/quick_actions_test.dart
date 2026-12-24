import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:tunesa_mobile/core/providers.dart';
import 'package:tunesa_mobile/core/theme/app_theme.dart';
import 'package:tunesa_mobile/features/announcements/domain/models.dart';
import 'package:tunesa_mobile/features/announcements/presentation/announcement_providers.dart';
import 'package:tunesa_mobile/features/auth/domain/models.dart';
import 'package:tunesa_mobile/features/auth/presentation/auth_controller.dart';
import 'package:tunesa_mobile/features/company_docs/domain/models.dart';
import 'package:tunesa_mobile/features/company_docs/presentation/company_document_providers.dart';
import 'package:tunesa_mobile/features/home/presentation/quick_actions.dart';
import 'package:tunesa_mobile/features/requests/presentation/new_request_screen.dart';

class _Auth extends AuthController {
  _Auth(this.requisitions);

  final bool requisitions;

  @override
  AuthState build() => AuthState(
        status: AuthStatus.authenticated,
        user: AppUser.fromJson({
          'id': 1,
          'full_name': 'Ana Pérez',
          'first_name': 'Ana',
          'permissions': {'can_create_requisitions': requisitions},
        }),
      );
}

Future<void> _pump(WidgetTester tester, Widget home, {bool requisitions = true}) async {
  SharedPreferences.setMockInitialValues({});
  final prefs = await SharedPreferences.getInstance();
  tester.view.physicalSize = const Size(360, 780);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.reset);
  final router = GoRouter(routes: [
    GoRoute(path: '/', builder: (_, _) => home),
    GoRoute(path: '/overtime', builder: (_, _) => const Text('mis horas')),
    GoRoute(path: '/overtime/new', builder: (_, _) => const Text('pedir horas')),
  ]);
  await tester.pumpWidget(ProviderScope(
    overrides: [
      sharedPreferencesProvider.overrideWithValue(prefs),
      authControllerProvider.overrideWith(() => _Auth(requisitions)),
      announcementFeedProvider.overrideWith((ref) async => const AnnouncementFeed(items: [], unread: 0)),
      documentLibraryProvider.overrideWith((ref) async => const DocumentLibrary(documents: [], folders: [], pendingAcknowledgement: 0)),
    ],
    child: MaterialApp.router(theme: AppTheme.light(), routerConfig: router),
  ));
  await tester.pumpAndSettle();
}

void main() {
  testWidgets('Inicio: Horas extras ocupa el lugar de Documentos', (tester) async {
    await _pump(tester, const Scaffold(body: QuickActions()));
    expect(find.byKey(const Key('quick-Documentos')), findsNothing);
    await tester.tap(find.byKey(const Key('quick-Horas extras')));
    await tester.pumpAndSettle();
    expect(find.text('mis horas'), findsOneWidget);
  });

  testWidgets('Inicio: quien no pide requerimientos también ve Horas extras', (tester) async {
    await _pump(tester, const Scaffold(body: QuickActions()), requisitions: false);
    expect(find.byKey(const Key('quick-Requerimiento')), findsNothing);
    expect(find.byKey(const Key('quick-Horas extras')), findsOneWidget);
  });

  testWidgets('Permiso: Solicitar horas extras es un botón y abre su formulario', (tester) async {
    await _pump(tester, const NewRequestScreen());
    await tester.tap(find.byKey(const Key('leave-type-permission')));
    await tester.pumpAndSettle();
    await tester.tap(find.widgetWithText(FilledButton, 'Solicitar horas extras'));
    await tester.pumpAndSettle();
    expect(find.text('pedir horas'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });
}
