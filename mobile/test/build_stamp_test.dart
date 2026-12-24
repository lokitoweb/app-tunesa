import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:tunesa_mobile/core/providers.dart';
import 'package:tunesa_mobile/core/widgets/brand_logo.dart';
import 'package:tunesa_mobile/features/home/presentation/home_screen.dart';

void main() {
  test('la fecha de compilación se muestra como DD/MM/YYYY', () {
    expect(BuildStamp.label('2026-11-17'), 'Última actualización 17/11/2026');
    expect(BuildStamp.label('raro'), 'Última actualización raro');
  });

  for (final width in [320.0, 412.0]) {
    testWidgets('centrada entre el logo y la campana, sin desbordar ($width)', (tester) async {
      SharedPreferences.setMockInitialValues({});
      final prefs = await SharedPreferences.getInstance();
      tester.view.physicalSize = Size(width, 640);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.reset);
      await tester.pumpWidget(ProviderScope(
        overrides: [sharedPreferencesProvider.overrideWithValue(prefs)],
        child: MaterialApp(
          home: Scaffold(
            appBar: AppBar(
              titleSpacing: 0,
              title: const HomeTitle(buildDate: '2026-11-17'),
              actions: [IconButton(onPressed: () {}, icon: const Icon(Icons.notifications)), const SizedBox(width: 4)],
            ),
          ),
        ),
      ));
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull);

      final text = tester.getRect(find.text('Última actualización 17/11/2026'));
      final left = text.left - tester.getRect(find.byType(BrandLogo)).right;
      final right = tester.getRect(find.byIcon(Icons.notifications)).left - text.right;
      expect(left, greaterThanOrEqualTo(12));
      expect(left, moreOrLessEquals(right, epsilon: 0.5));
    });
  }
}
