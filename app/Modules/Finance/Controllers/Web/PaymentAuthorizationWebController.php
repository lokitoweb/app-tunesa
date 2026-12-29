<?php

namespace App\Modules\Finance\Controllers\Web;

use App\Modules\Core\Controllers\Controller;
use App\Modules\Finance\Models\Signatory;
use App\Modules\Finance\Services\PaymentAuthorizations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Autorizar pagos desde la web: lo programado por Tesorería en todas las empresas donde la persona está designada,
 * en una sola lista. No necesita ver Tesorería; quién autoriza se designa en Apoderados y firmas.
 */
class PaymentAuthorizationWebController extends Controller
{
    public function __construct(private readonly PaymentAuthorizations $payments) {}

    public function index(Request $request): Response
    {
        abort_unless(Signatory::authorizableTenantIds($request->user()), 403, 'Solo la persona designada por la empresa autoriza pagos.');

        return Inertia::render('Finance/Pages/PaymentAuthorizations/Index', [
            'payments' => $this->payments->pending($request->user()),
            'total'    => PaymentAuthorizations::pendingQuery($request->user())->count(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer', 'distinct']], ['ids.required' => 'Marca al menos un pago.'])['ids'];
        $this->payments->authorize($request->user(), $ids, 'web');

        return back()->with('success', count($ids) === 1 ? 'Pago autorizado: tesorería ya puede pagarlo.' : count($ids) . ' pagos autorizados: tesorería ya puede pagarlos.');
    }
}
