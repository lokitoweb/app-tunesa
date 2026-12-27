<?php

namespace App\Modules\Finance\Models;

use App\Modules\Core\Models\Concerns\BelongsToTenant;
use App\Modules\Core\Models\Department;
use App\Modules\Core\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Quién autoriza la caja chica importada de un área de la empresa (sin área = todas) */
class PettyCashApprover extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'department_id', 'user_id'];

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** Puede ser de otra empresa del grupo con acceso a esta */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withoutGlobalScopes()->whereNull('users.deleted_at');
    }
}
