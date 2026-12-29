<?php

namespace App\Modules\Core\Models;

use App\Modules\Core\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Permiso extra de una persona en una empresa, además de los de su rol */
class UserPermissionGrant extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'user_id', 'permission_id', 'granted_by'];

    public function permission(): BelongsTo
    {
        return $this->belongsTo(Permission::class);
    }
}
