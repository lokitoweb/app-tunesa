import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_client.dart';
import '../../../core/network/api_endpoints.dart';
import '../../../core/providers.dart';
import '../../../core/utils/formatters.dart';
import '../../../core/utils/json_num.dart';

/// Solicitud de horas extra (día, de qué hora a qué hora y motivo). La revisa la jefatura; si la
/// aprueba, se pagan las horas que se marquen ese día hasta lo aprobado.
class OvertimeRequest {
  const OvertimeRequest({
    required this.id,
    required this.workDate,
    required this.startTime,
    required this.endTime,
    required this.hours,
    required this.reason,
    required this.status,
    this.reviewNotes,
    this.reviewer,
    this.employeeName,
    this.employeeCode,
  });

  final int id;
  final DateTime workDate;
  final String startTime;
  final String endTime;
  final double hours;
  final String reason;

  /// pending | approved | rejected | cancelled
  final String status;
  final String? reviewNotes;
  final String? reviewer;

  /// Solo en la bandeja de la jefatura
  final String? employeeName;
  final String? employeeCode;

  bool get isPending => status == 'pending';

  factory OvertimeRequest.fromJson(Map<String, dynamic> json) {
    final employee = json['employee'] as Map?;
    return OvertimeRequest(
      id: asInt(json['id']) ?? 0,
      workDate: DateTime.parse(json['work_date'] as String),
      startTime: json['start_time']?.toString() ?? '',
      endTime: json['end_time']?.toString() ?? '',
      hours: asDouble(json['hours']) ?? 0,
      reason: json['reason']?.toString() ?? '',
      status: json['status']?.toString() ?? 'pending',
      reviewNotes: json['review_notes']?.toString(),
      reviewer: json['reviewer']?.toString(),
      employeeName: employee?['name']?.toString(),
      employeeCode: employee?['employee_code']?.toString(),
    );
  }
}

class OvertimeRequestRepository {
  OvertimeRequestRepository(this._api);

  final ApiClient _api;

  static List<OvertimeRequest> _list(Map<String, dynamic> json) =>
      ((json['data'] as List?) ?? const []).map((e) => OvertimeRequest.fromJson(Map<String, dynamic>.from(e as Map))).toList();

  Future<List<OvertimeRequest>> mine({required int month, required int year}) async =>
      _list(await _api.get(ApiEndpoints.overtimeRequests, query: {'month': month, 'year': year}));

  Future<void> create({required DateTime date, required String start, required String end, required String reason}) =>
      _api.post(ApiEndpoints.overtimeRequests, data: {'work_date': Fmt.apiDate(date), 'start_time': start, 'end_time': end, 'reason': reason});

  Future<void> cancel(int id) => _api.post(ApiEndpoints.cancelOvertimeRequest(id));

  /// Jefatura: por revisar de su equipo
  Future<List<OvertimeRequest>> pendingApprovals() async => _list(await _api.get(ApiEndpoints.overtimeApprovals));

  /// El backend exige el motivo al rechazar
  Future<void> review(int id, {required bool approve, String? notes}) => _api.post(
        approve ? ApiEndpoints.approveOvertimeRequest(id) : ApiEndpoints.rejectOvertimeRequest(id),
        data: {if (notes != null && notes.trim().isNotEmpty) 'notes': notes.trim()},
      );
}

final overtimeRequestRepositoryProvider = Provider<OvertimeRequestRepository>((ref) => OvertimeRequestRepository(ref.watch(apiClientProvider)));

/// Mis solicitudes de horas extra por mes: (mes, año).
final myOvertimeRequestsProvider = FutureProvider.autoDispose.family<List<OvertimeRequest>, (int, int)>(
  (ref, period) => ref.watch(overtimeRequestRepositoryProvider).mine(month: period.$1, year: period.$2),
);

/// Bandeja de la jefatura: solicitudes de horas extra por revisar.
final overtimeApprovalsProvider = FutureProvider.autoDispose<List<OvertimeRequest>>(
  (ref) => ref.watch(overtimeRequestRepositoryProvider).pendingApprovals(),
);
