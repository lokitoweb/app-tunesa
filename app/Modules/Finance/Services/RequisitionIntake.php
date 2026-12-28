<?php

namespace App\Modules\Finance\Services;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\AuditLogger;
use App\Modules\Core\Services\TenantContext;
use App\Modules\Finance\Models\DocumentSequence;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Notifications\RequisitionPending;
use App\Modules\Finance\Notifications\RequisitionReviewed;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Registro de un requerimiento, igual desde el panel y desde la app: número, bitácora y avisos */
final class RequisitionIntake
{
    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    /** @param  null|callable(Requisition): void  $details  lo que se guarda junto con él (productos) */
    public function register(array $header, User $by, ?callable $details = null, string $via = 'panel'): Requisition
    {
        $requisition = DB::transaction(function () use ($header, $by, $details) {
            // RQ-[EMPRESA]-[SERIE]-[N]-[AÑO]: la serie es la de la agencia elegida (sisgere: seriereq de la
            // agencia) o, si no se eligió una sede del maestro, la de la sede de quien solicita (o su código)
            $branch = (filled($header['agency'] ?? null) ? Branch::where('name', $header['agency'])->first() : null)
                ?? $by->primaryBranch()->first() ?? $by->assignedBranch;
            $tenant = $this->context->get();
            $series = DocumentSequence::seriesFor($branch, $tenant);
            $year = (int) now()->year;
            [$number, $code] = DocumentSequence::next($tenant, 'RQ', $series, $year);
            $requisition = Requisition::create($header + [
                'series' => $series, 'number' => $number, 'code' => $code, 'year' => $year, 'stage' => 'requested', 'user_id' => $by->id,
            ]);
            if ($details) {
                $details($requisition);
            }

            return $requisition;
        });
        $this->audit->log('requisition.created', $requisition, ['code' => $requisition->code(), 'via' => $via]);
        // sisgere: "SU REQUERIMIENTO HA SIDO INGRESADO - LOGISTICA" a quien lo registra y al colaborador que lo pide
        self::notifyEach($requisition->interested(), new RequisitionReviewed($requisition));
        if ($requisition->stage === 'requested') { // un pago ya está en Tesorería: no hay nada que aprobar
            self::notifyEach($requisition->reviewersToNotify(), new RequisitionPending($requisition));
        }

        return $requisition;
    }

    /** Nombre, cargo y área del legajo de quien lo pide */
    public static function person(User $person): array
    {
        $department = $person->department()->withoutGlobalScopes()->value('name');

        return [
            'requested_by' => mb_substr($person->full_name, 0, 50), 'position' => $person->position ? mb_substr($person->position, 0, 100) : null,
            'area' => mb_substr((string) ($department ?: $person->position), 0, 50) ?: null,
        ];
    }

    /** Un fallo de correo con una persona no revierte lo guardado ni deja sin aviso a las demás */
    public static function notifyEach(iterable $people, RequisitionReviewed $notification): void
    {
        foreach ($people as $person) {
            rescue(fn () => $person->notify(clone $notification), report: true);
        }
    }

    /** Dirección de entrega con su agencia: dos sedes pueden llamarse igual («TERRAPUERTO») */
    public static function place(Branch $b): ?string
    {
        return filled($b->address) ? mb_substr("{$b->name} · {$b->address}", 0, 255) : null;
    }

    public static function addresses(int $tenantId): Collection
    {
        return Branch::where('tenant_id', $tenantId)->where('is_active', true)->orderBy('name')->get(['name', 'address'])
            ->map(fn (Branch $b) => ['agency' => $b->name, 'place' => self::place($b)])->filter(fn ($a) => $a['place'])->values();
    }
}
