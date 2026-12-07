<?php

namespace App\Modules\Finance\Models;

use App\Modules\Core\Models\Concerns\BelongsToTenant;
use App\Modules\Core\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Apoderado / gerente de la empresa. Validar requerimientos (can_approve) y autorizar pagos (can_authorize,
 * desde el panel o la app) se hace en el sistema; en el papel de compras y pagos (solicitud de cotización,
 * OC/OS y OP) firma solo el representante legal. La firma escaneada es un archivo privado.
 */
class Signatory extends Model
{
    use BelongsToTenant;

    public const DISK = 'private';

    protected $fillable = ['tenant_id', 'user_id', 'position', 'signature_path', 'can_authorize', 'can_approve', 'is_legal_representative', 'is_active'];

    protected $casts = ['can_authorize' => 'boolean', 'can_approve' => 'boolean', 'is_legal_representative' => 'boolean', 'is_active' => 'boolean'];

    /** Puede ser de otra empresa del grupo con acceso a esta (Acceso a varias empresas) */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withoutGlobalScopes()->whereNull('users.deleted_at');
    }

    /** Apoderado activo del usuario en la empresa actual */
    public static function activeFor(?int $userId): ?self
    {
        return $userId ? static::where('user_id', $userId)->where('is_active', true)->first() : null;
    }

    /** Representante legal vigente de la empresa: el único que firma los documentos de compras y pagos */
    public static function legalFor(?int $tenantId): ?self
    {
        return static::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('is_active', true)->where('is_legal_representative', true)->with('user')->first();
    }

    /** ¿Puede autorizar órdenes de pago? */
    public static function canAuthorize(User $user): bool
    {
        return (bool) static::activeFor($user->id)?->can_authorize;
    }

    /** Firma como data URI para estamparla en un PDF (Dompdf no lee el disco privado) */
    public function signatureDataUri(): ?string
    {
        $disk = \Illuminate\Support\Facades\Storage::disk(self::DISK);
        if (! $this->signature_path || ! $disk->exists($this->signature_path)) {
            return null;
        }

        return 'data:' . $disk->mimeType($this->signature_path) . ';base64,' . base64_encode($disk->get($this->signature_path));
    }
}
