import '../../../core/utils/json_num.dart';

/// Requerimiento de compra o servicio (se aprueba en el panel web).
class Requisition {
  const Requisition({
    required this.id,
    required this.code,
    required this.detail,
    required this.stage,
    required this.stageLabel,
    this.agency,
    this.deliveryPlace,
    this.requestedAt,
    this.reviewedBy,
    this.notes,
  });

  final int id;
  final String code;
  final String detail;
  final String stage;
  final String stageLabel;
  final String? agency;
  final String? deliveryPlace;
  final DateTime? requestedAt;
  final String? reviewedBy;
  final String? notes;

  /// Color del chip: pendiente, rechazado, anulado o ya aprobado (en compra o pagado).
  String get chipStatus => switch (stage) {
        'requested' => 'pending',
        'rejected' => 'rejected',
        'cancelled' => 'cancelled',
        _ => 'approved',
      };

  factory Requisition.fromJson(Map<String, dynamic> json) => Requisition(
        id: asInt(json['id'])!,
        code: json['code']?.toString() ?? '',
        detail: json['detail']?.toString() ?? '',
        stage: json['stage']?.toString() ?? 'requested',
        stageLabel: json['stage_label']?.toString() ?? '',
        agency: json['agency'] as String?,
        deliveryPlace: json['delivery_place'] as String?,
        requestedAt: DateTime.tryParse(json['requested_at']?.toString() ?? ''),
        reviewedBy: json['reviewed_by'] as String?,
        notes: json['notes'] as String?,
      );
}

/// Agencia del colaborador y su dirección de entrega.
typedef RequisitionAgency = ({String name, String? address, String? place});

/// Lo que el servidor ya sabe de quien pide: solo falta la glosa.
class RequisitionOptions {
  const RequisitionOptions({this.company, this.name, this.email, this.position, this.agencies = const [], this.places = const []});

  final String? company;
  final String? name;
  final String? email;
  final String? position;
  final List<RequisitionAgency> agencies;
  final List<String> places;

  factory RequisitionOptions.fromJson(Map<String, dynamic> json) => RequisitionOptions(
        company: json['company'] as String?,
        name: json['name'] as String?,
        email: json['email'] as String?,
        position: json['position'] as String?,
        agencies: [
          for (final a in (json['agencies'] as List? ?? const []).cast<Map>())
            (name: a['name'].toString(), address: a['address'] as String?, place: a['place'] as String?),
        ],
        // Sin repetidos: un desplegable no admite dos opciones iguales
        places: {for (final p in json['places'] as List? ?? const []) p.toString()}.toList(),
      );
}
