<?php

namespace Tests\Feature\Concerns;

use App\Modules\Core\Models\User;
use App\Modules\Finance\Models\PayrollSheet;
use Illuminate\Testing\TestResponse;

/** Hoja de planilla en las pruebas: cortar (lo enviado o el borrador guardado) y generar los pagos del último corte */
trait CutsPayroll
{
    private function sheets(User $user, string $period, string $concept)
    {
        return PayrollSheet::withoutGlobalScopes()->where(['tenant_id' => $user->tenant_id, 'period' => $period, 'concept' => $concept])->orderByDesc('number');
    }

    private function cutSheet(User $user, string $period, ?array $rows = null, string $concept = 'HABERES', string $url = '/payroll-payments/sheets/cut'): TestResponse
    {
        $draft = $this->sheets($user, $period, $concept)->where('status', 'draft')->first();

        return $this->actingAs($user)->post($url, ['period' => $period, 'concept' => $concept, 'version' => $draft?->version ?? 0,
            'rows' => $rows ?? $draft->rows->map->only(['employee_id', 'amount'])->all()]);
    }

    private function generateSheet(User $user, string $period, string $concept = 'HABERES', array $extra = []): TestResponse
    {
        return $this->actingAs($user)->post('/payroll-payments/sheets/' . $this->sheets($user, $period, $concept)->where('status', 'cut')->firstOrFail()->id . '/generate', $extra);
    }
}
