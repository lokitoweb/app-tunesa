<?php

namespace App\Modules\Finance\Controllers\Api;

use App\Modules\Core\Controllers\Controller;
use App\Modules\Finance\Models\Signatory;
use App\Modules\Finance\Services\PaymentAuthorizations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Firma APP": la persona designada ve las órdenes de pago programadas de todas sus empresas y las
 * autoriza desde la app. Misma lista y regla que el panel (PaymentAuthorizations).
 */
class PaymentAuthorizationController extends Controller
{
    public function __construct(private readonly PaymentAuthorizations $payments) {}

    public function index(Request $request): JsonResponse
    {
        $companies = Signatory::authorizableTenantIds($request->user());
        abort_unless($companies, 403, 'Solo la persona designada por la empresa autoriza pagos.');

        $pending = $this->payments->pending($request->user());
        if (count($companies) > 1) {
            // La app instalada muestra el detalle: con varias empresas, de cuál es cada pago va delante
            $pending = $pending->map(fn (array $p) => ['detail' => trim("{$p['company']} · {$p['detail']}", ' ·')] + $p);
        }

        return response()->json(['success' => true, 'data' => $pending]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        abort_unless(Signatory::authorizableTenantIds($request->user()), 403, 'Solo la persona designada por la empresa autoriza pagos.');
        $this->payments->authorize($request->user(), [$id], 'app');

        return response()->json(['success' => true, 'message' => 'Pago autorizado: tesorería ya puede pagarlo.']);
    }
}
