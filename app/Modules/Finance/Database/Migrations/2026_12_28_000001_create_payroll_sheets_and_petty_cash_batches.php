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
 * Informe de pruebas funcionales Esolutionsnet, etapa 2.
 * HAL-02: hoja de planilla por periodo y concepto (borrador → cortada → pagos generados), con quién y cuándo.
 * HAL-06: cada importación de caja chica es un lote que autoriza el responsable de su área; lo registrado antes
 * queda autorizado, así que ningún saldo cambia.
 */
return new class extends Migration
{
    /** Permiso nuevo => el que ya hacía esa tarea: los ajustes de cada empresa se copian y nadie pierde ni gana acceso */
    private const PERMISSIONS = ['payroll.cut' => 'payroll.payments', 'petty_cash.authorize' => 'requisitions.approve'];

    public function up(): void
    {
        Schema::create('payroll_sheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->char('period', 7)->comment('YYYY-MM');
            $table->string('concept', 20);
            $table->unsignedSmallInteger('number')->comment('N.º de corte del periodo y concepto');
            $table->string('status', 10)->default('draft')->comment('draft | cut | generated');
            $table->unsignedInteger('version')->default(1)->comment('Cambia al guardar: nadie pisa lo que otro editó');
            $table->foreignId('saved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cut_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cut_at')->nullable();
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'period', 'concept', 'number']);
        });
        Schema::create('payroll_sheet_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_sheet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('amount', 12, 2)->default(0);
            $table->foreignId('requisition_id')->nullable()->constrained()->nullOnDelete();

            $table->unique(['payroll_sheet_id', 'employee_id']);
        });

        Schema::create('petty_cash_approvers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->nullable()->comment('null = todas las áreas')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'department_id', 'user_id']);
        });
        Schema::create('petty_cash_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('cash_box', 30);
            $table->string('file_name', 150)->nullable();
            $table->string('status', 12)->default('pending')->comment('pending | authorized | rejected');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('reason', 255)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
        });
        Schema::table('petty_cash_expenses', function (Blueprint $table) {
            $table->foreignId('petty_cash_batch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('review_status', 12)->default('authorized')->comment('pending | authorized | rejected; solo lo autorizado cuenta en saldos');
        });

        foreach (self::PERMISSIONS as $slug => $source) {
            [$name, $group] = RolesAndPermissionsSeeder::PERMISSIONS[$slug];
            $id = Permission::updateOrCreate(['slug' => $slug], ['name' => $name, 'group' => $group])->id;
            foreach (RolesAndPermissionsSeeder::ROLES as $roleSlug => [, , $grants]) {
                if (in_array($slug, RolesAndPermissionsSeeder::expand($grants), true)) {
                    Role::whereNull('tenant_id')->where('slug', $roleSlug)->first()?->permissions()->syncWithoutDetaching([$id]);
                }
            }
            $overrides = DB::table('role_permission_overrides')->where('permission_id', Permission::where('slug', $source)->value('id'))->get(['tenant_id', 'role', 'granted']);
            foreach ($overrides as $o) {
                DB::table('role_permission_overrides')->insertOrIgnore(['tenant_id' => $o->tenant_id, 'role' => $o->role, 'permission_id' => $id,
                    'granted' => $o->granted, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        User::forgetPermissionMemo();
    }

    public function down(): void
    {
        Permission::whereIn('slug', array_keys(self::PERMISSIONS))->get()->each(function (Permission $p) {
            $p->roles()->detach();
            $p->delete();
        });
        Schema::table('petty_cash_expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('petty_cash_batch_id');
            $table->dropColumn('review_status');
        });
        Schema::dropIfExists('petty_cash_batches');
        Schema::dropIfExists('petty_cash_approvers');
        Schema::dropIfExists('payroll_sheet_rows');
        Schema::dropIfExists('payroll_sheets');
    }
};
