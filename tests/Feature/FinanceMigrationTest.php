<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/** Compras y tesorería: permisos por rol */
class FinanceMigrationTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    public function test_finance_permissions_follow_the_role_matrix(): void
    {
        $this->seedRoles();
        $acme = $this->makeTenant('acme');

        $this->assertTrue($this->makeUser(null, 'super_admin')->hasPermission('treasury.pay'));
        $this->assertTrue($this->makeUser($acme, 'super_admin')->hasPermission('attendance.view_all'));
        $this->assertTrue($this->makeUser($acme, 'company_admin')->hasPermission('treasury.pay'));
        $this->assertTrue($this->makeUser($acme, 'accountant')->hasPermission('treasury.pay'));
        $this->assertTrue($this->makeUser($acme, 'logistics')->hasPermission('purchasing.manage'));
        $this->assertFalse($this->makeUser($acme, 'logistics')->hasPermission('treasury.pay'));
        $this->assertFalse($this->makeUser($acme, 'hr_manager')->hasPermission('treasury.pay'));
        $this->assertTrue($this->makeUser($acme, 'hr_manager')->hasPermission('attendance.view_all'));
        $this->assertFalse($this->makeUser($acme, 'employee')->hasPermission('suppliers.view'));
    }
}
