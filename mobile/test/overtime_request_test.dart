import 'package:flutter_test/flutter_test.dart';
import 'package:tunesa_mobile/core/push/push_options.dart';
import 'package:tunesa_mobile/features/attendance/data/overtime_requests.dart';
import 'package:tunesa_mobile/features/notifications/domain/models.dart';

/// Solicitud de horas extra (informe QA 10/12/2026): lectura de la API y a dónde llevan sus avisos.
void main() {
  test('lee la solicitud y el colaborador de la bandeja', () {
    final r = OvertimeRequest.fromJson({
      'id': 7, 'work_date': '2026-12-10', 'start_time': '18:00', 'end_time': '20:00', 'hours': '2.00',
      'reason': 'Cierre de inventario mensual', 'status': 'pending',
      'employee': {'id': 3, 'name': 'Rosa Quispe', 'employee_code': 'E-01'},
    });
    expect([r.id, r.hours, r.startTime, r.endTime, r.isPending, r.employeeName], [7, 2.0, '18:00', '20:00', true, 'Rosa Quispe']);
    expect(r.workDate, DateTime(2026, 12, 10));
  });

  test('los avisos llevan a la bandeja del jefe o a Mis horas extra', () {
    expect(AppNotification.routeFor('overtime.request_submitted'), '/approvals');
    expect(AppNotification.routeFor('overtime.request_approved'), '/overtime');
    expect(AppNotification.routeFor('overtime.approved'), '/overtime');
    expect(pushRouteFor({'screen': 'overtime'}), '/overtime');
  });
}
