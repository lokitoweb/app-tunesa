import '../../../core/network/api_client.dart';
import '../../../core/network/api_endpoints.dart';
import '../../../core/utils/paged.dart';
import '../domain/models.dart';

class RequisitionRepository {
  RequisitionRepository(this._api);

  final ApiClient _api;

  Future<Paged<Requisition>> list({int page = 1}) async =>
      Paged.fromJson(await _api.get(ApiEndpoints.requisitions, query: {'page': page}), Requisition.fromJson);

  Future<RequisitionOptions> options() async {
    final json = await _api.get(ApiEndpoints.requisitionOptions);
    return RequisitionOptions.fromJson(Map<String, dynamic>.from(json['data'] as Map));
  }

  /// Registra el requerimiento y devuelve el que le tocó (con su número).
  Future<Requisition> create({required String detail, String? agency, String? deliveryPlace}) async {
    final json = await _api.post(ApiEndpoints.requisitions, data: {
      'detail': detail,
      'agency': agency,
      'delivery_place': deliveryPlace,
    });
    return Requisition.fromJson(Map<String, dynamic>.from(json['data'] as Map));
  }
}
