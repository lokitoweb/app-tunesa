<?php

use App\Modules\Core\Models\Permission;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Informe de pruebas Esolutionsnet, etapa 4: agencia del costo fijo (HAL-08), placa del gasto de caja chica (HAL-10)
 * y traslados de activos fijos entre sedes con su confirmación (HAL-11).
 */
return new class extends Migration
{
    private const PERMISSIONS = ['assets.manage', 'assets.receive'];

    public function up(): void
    {
        Schema::table('fixed_costs', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->comment('Agencia')->constrained()->nullOnDelete();
        });
        Schema::table('petty_cash_expenses', function (Blueprint $table) {
            $table->foreignId('vehicle_id')->nullable()->comment('Placa a la que corresponde el gasto')->constrained()->nullOnDelete();
        });
        Schema::table('fixed_assets', function (Blueprint $table) {
            $table->string('notes', 250)->nullable();
        });
        Schema::create('asset_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fixed_asset_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('to_branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->date('sent_at');
            $table->foreignId('employee_id')->nullable()->comment('Responsable en el destino')->constrained('users')->nullOnDelete();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 12)->default('pending')->comment('pending | received | cancelled');
            $table->foreignId('closed_by')->nullable()->comment('Quién confirmó la recepción o anuló')->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->string('notes', 250)->nullable();
            $table->string('closing_notes', 250)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
        });

        foreach (self::PERMISSIONS as $slug) {
            [$name, $group] = RolesAndPermissionsSeeder::PERMISSIONS[$slug];
            $id = Permission::updateOrCreate(['slug' => $slug], ['name' => $name, 'group' => $group])->id;
            foreach (RolesAndPermissionsSeeder::ROLES as $roleSlug => [, , $grants]) {
                if (in_array($slug, RolesAndPermissionsSeeder::expand($grants), true)) {
                    Role::whereNull('tenant_id')->where('slug', $roleSlug)->first()?->permissions()->syncWithoutDetaching([$id]);
                }
            }
        }
        // Los activos los lleva quien ya lleva el almacén: se copian los ajustes de cada empresa
        $overrides = DB::table('role_permission_overrides')->where('permission_id', Permission::where('slug', 'inventory.manage')->value('id'))->get(['tenant_id', 'role', 'granted']);
        $manage = Permission::where('slug', 'assets.manage')->value('id');
        foreach ($overrides as $o) {
            DB::table('role_permission_overrides')->insertOrIgnore(['tenant_id' => $o->tenant_id, 'role' => $o->role, 'permission_id' => $manage,
                'granted' => $o->granted, 'created_at' => now(), 'updated_at' => now()]);
        }
        User::forgetPermissionMemo();
    }

    public function down(): void
    {
        Permission::whereIn('slug', self::PERMISSIONS)->get()->each(function (Permission $p) {
            $p->roles()->detach();
            $p->delete();
        });
        Schema::dropIfExists('asset_transfers');
        Schema::table('fixed_assets', fn (Blueprint $table) => $table->dropColumn('notes'));
        Schema::table('petty_cash_expenses', fn (Blueprint $table) => $table->dropConstrainedForeignId('vehicle_id'));
        Schema::table('fixed_costs', fn (Blueprint $table) => $table->dropConstrainedForeignId('branch_id'));
    }
};
