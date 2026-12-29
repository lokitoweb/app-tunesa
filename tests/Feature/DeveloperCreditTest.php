<?php

namespace Tests\Feature;

use App\Modules\Core\Models\TenantSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/** Marca y app › Créditos del desarrollador («Powered by …») */
class DeveloperCreditTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    public function test_super_admin_edits_the_credit_shown_on_login_and_panel(): void
    {
        $this->seedRoles();
        $tenant = $this->makeTenant('Empresa Uno');
        $admin = $this->makeUser($tenant, 'company_admin');
        $root = $this->makeUser(null, 'super_admin');
        TenantSetting::platform();
        $this->get('/login')->assertSee('Powered by')->assertSee('href="https://www.esolutionsnetperu.com/"', false)->assertSee('ESOLUTIONSNET');

        $data = ['tab' => 'marca', 'credit_label' => 'Desarrollado por', 'credit_name' => 'Otra Empresa', 'credit_url' => 'https://otra.example', 'credit_on_login' => '1', 'credit_on_panel' => '1'];
        $this->actingAs($root)->put('/settings/branding', $data)->assertSessionHasNoErrors();
        $this->put('/settings/branding', ['credit_url' => 'javascript:alert(1)'] + $data)->assertSessionHasErrors('credit_url');
        $this->put('/settings/branding', ['credit_name' => ''] + $data)->assertSessionHasErrors('credit_name');

        // La empresa lo ve, pero no lo edita
        $this->actingAs($admin)->get('/settings/branding')->assertSee('Desarrollado por')->assertSee('href="https://otra.example"', false)->assertDontSee('name="credit_name"', false);
        $this->put('/settings/branding', ['credit_name' => 'Cambiado'] + $data);
        $this->assertSame(['label' => 'Desarrollado por', 'name' => 'Otra Empresa', 'url' => 'https://otra.example'], TenantSetting::forTenant($tenant)->credit('panel'));

        // Sin página queda sin enlace; oculto en el login sigue en el menú
        $this->actingAs($root)->put('/settings/branding', ['credit_url' => '', 'credit_on_login' => '0'] + $data)->assertSessionHasNoErrors();
        $this->assertNull(TenantSetting::forTenant($tenant)->credit('login'));
        $this->assertNull(TenantSetting::forTenant($tenant)->credit('panel')['url']);
        auth()->logout();
        $this->get('/login')->assertDontSee('Otra Empresa');
    }
}
