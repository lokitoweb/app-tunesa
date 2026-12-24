<?php

namespace Tests\Feature;

use App\Modules\Core\Console\SyncAppVersion;
use App\Modules\Core\Models\AppRelease;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/** Actualización de la app desde este servidor: descarga del Release, plazo obligatorio y canales */
class AppReleaseTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Storage::fake('public');
    }

    private function version(int $run): string
    {
        preg_match('/^version:\s*(\d+\.\d+)\./m', file_get_contents(base_path('mobile/pubspec.yaml')), $m);

        return "{$m[1]}.{$run}";
    }

    private function fakeGithub(int $run, ?string $sha = null, int $releaseStatus = 200): void
    {
        $v    = $this->version($run);
        $file = fn (string $n) => ['name' => $n, 'url' => "https://api.github.com/asset/{$n}", 'browser_download_url' => "https://github.com/dl/{$n}"];
        Http::fake([
            'api.github.com/repos/*/actions/workflows/*/runs*' => Http::response(['workflow_runs' => [['id' => $run, 'run_number' => $run]]]),
            'api.github.com/repos/*/artifacts'                 => Http::response(['artifacts' => [['name' => 'tunesa-apk-prod-release']]]),
            'api.github.com/repos/*/releases/tags/*'           => Http::response(['assets' => [$file('update.json'), $file('arm64.apk'), $file('universal.apk')]], $releaseStatus),
            'github.com/dl/update.json'                        => Http::response(['version' => $v, 'version_code' => 2000 + $run, 'files' => [
                'arm64-v8a' => ['name' => 'arm64.apk', 'sha256' => $sha ?? hash('sha256', 'APK-ARM')],
                'universal' => ['name' => 'universal.apk', 'sha256' => hash('sha256', 'APK-UNI')],
            ]]),
            'github.com/dl/arm64.apk'                          => Http::response('APK-ARM'),
            'github.com/dl/universal.apk'                      => Http::response('APK-UNI'),
            '*'                                                => Http::response([]),
        ]);
    }

    private function release(string $version, int $code, $publishedAt = null): AppRelease
    {
        return AppRelease::create(['version' => $version, 'version_code' => $code, 'published_at' => $publishedAt ?? now(), 'files' => [
            'universal' => ['path' => "app-releases/app-{$version}-universal.apk", 'size' => 7, 'sha256' => str_repeat('a', 64)],
        ]]);
    }

    public function test_a_new_build_is_downloaded_checked_and_offered_to_the_app(): void
    {
        $this->fakeGithub(171);
        $this->artisan('app:sync-version')->assertSuccessful();

        $v = $this->version(171);
        Storage::disk('public')->assertExists("app-releases/app-{$v}-arm64-v8a.apk");
        $this->assertSame($v, TenantSetting::forTenant(null)->latest_version);

        $this->getJson('/api/v1/app/config')->assertOk()
            ->assertJsonPath('data.mobile.android_update.version', $v)
            ->assertJsonPath('data.mobile.android_update.version_code', 2171)
            ->assertJsonPath('data.mobile.android_update.files.arm64-v8a.sha256', hash('sha256', 'APK-ARM'))
            ->assertJsonPath('data.mobile.android_update.files.universal.size', 7)
            ->assertJsonPath('data.mobile.update_url', route('app.download'))
            ->assertJsonPath('data.mobile.force_update', false);

        $this->get('/app/descargar')->assertRedirectContains("app-{$v}-universal.apk");
    }

    public function test_a_file_that_does_not_match_its_hash_is_discarded_and_not_announced(): void
    {
        $this->fakeGithub(171, sha: str_repeat('0', 64));
        $this->artisan('app:sync-version')->assertSuccessful();

        $this->assertSame(0, AppRelease::count());
        $this->assertSame([], Storage::disk('public')->files('app-releases'));
        $this->assertNull(TenantSetting::forTenant(null)->latest_version);
        $this->assertTrue(Cache::has(SyncAppVersion::PAUSED));
        $this->get('/app/descargar')->assertNotFound();
    }

    public function test_a_github_failure_is_retried_later(): void
    {
        $this->fakeGithub(171, releaseStatus: 503);
        $this->artisan('app:sync-version')->assertSuccessful();
        $this->assertNull(TenantSetting::forTenant(null)->latest_version);
    }

    public function test_a_build_without_release_is_just_announced(): void
    {
        $this->fakeGithub(170, releaseStatus: 404);
        $this->artisan('app:sync-version')->assertSuccessful();
        $this->assertSame($this->version(170), TenantSetting::forTenant(null)->latest_version);
        $this->assertSame(0, AppRelease::count());
    }

    public function test_only_the_last_files_are_kept(): void
    {
        foreach ([1, 2, 3, 4] as $n) {
            $this->release("1.6.{$n}", 2000 + $n);
            Storage::disk('public')->put("app-releases/app-1.6.{$n}-universal.apk", 'x');
        }
        AppRelease::pruneFiles();

        Storage::disk('public')->assertMissing('app-releases/app-1.6.1-universal.apk');
        $this->assertCount(3, Storage::disk('public')->files('app-releases'));
    }

    public function test_the_deadline_blocks_old_apk_installs_but_never_store_installs(): void
    {
        $acme = $this->makeTenant('acme');
        $emp  = $this->makeUser($acme, 'employee');
        app(TenantContext::class)->clear();
        $this->release('1.6.171', 2171, now()->subHours(30));
        $this->release('1.6.180', 2180, now()->subHours(2));
        $call = fn (string $v, array $h = []) => $this->actingIn($emp, $acme)->withHeaders(['X-App-Version' => $v] + $h)->getJson('/api/attendance/today');

        // De fábrica no obliga
        $call('1.6.100')->assertOk();

        TenantSetting::editableRowFor(null)->fill(['update_deadline_hours' => 24])->save();
        $call('1.6.100')->assertStatus(426)->assertJsonPath('data.min_supported_version', '1.6.171');
        $call('1.6.171')->assertOk();   // la 1.6.180 todavía está en plazo
        $call('1.6.100', ['X-App-Channel' => 'play'])->assertOk();
        $call('1.6.100', ['X-App-Channel' => 'ios'])->assertOk();

        TenantSetting::editableRowFor(null)->fill(['update_deadline_hours' => 0])->save();
        $call('1.6.171', ['X-App-Channel' => 'apk'])->assertStatus(426)->assertJsonPath('data.min_supported_version', '1.6.180');

        // Una empresa puede quedar fuera
        TenantSetting::editableRowFor($acme)->fill(['update_deadline_hours' => -1])->save();
        $call('1.6.100', ['X-App-Channel' => 'apk'])->assertOk();
    }

    public function test_store_installs_only_follow_the_manual_minimum(): void
    {
        $this->release('1.6.180', 2180);
        TenantSetting::editableRowFor(null)->fill(['latest_version' => '1.6.180', 'update_deadline_hours' => 0])->save();

        $this->withHeader('X-App-Channel', 'play')->getJson('/api/v1/app/config')
            ->assertJsonPath('data.mobile.android_update', null)
            ->assertJsonPath('data.mobile.latest_version', null)
            ->assertJsonPath('data.mobile.force_update', false);

        TenantSetting::editableRowFor(null)->fill(['force_update' => true, 'min_supported_version' => '1.6.50'])->save();
        $this->withHeader('X-App-Channel', 'play')->getJson('/api/v1/app/config')
            ->assertJsonPath('data.mobile.force_update', true)
            ->assertJsonPath('data.mobile.min_supported_version', '1.6.50');
    }

    public function test_the_panel_shows_the_release_and_saves_the_policy(): void
    {
        $admin = $this->makeUser(null, 'super_admin');
        $acme  = $this->makeTenant('acme');
        $this->makeUser($acme, 'employee')->forceFill(['app_version' => '1.6.180'])->save();
        $this->makeUser($acme, 'employee')->forceFill(['app_version' => '1.6.100'])->save();
        app(TenantContext::class)->clear();
        $this->release('1.6.180', 2180);

        $this->actingAs($admin)->get('/settings/branding?tab=app')->assertOk()
            ->assertSee('Versión 1.6.180 lista para descargar')->assertSee('1 de 2 colaboradores');

        $this->put('/settings/branding', ['tab' => 'app', 'update_deadline_hours' => 5])->assertSessionHasErrors('update_deadline_hours');
        $this->put('/settings/branding', ['tab' => 'app', 'update_deadline_hours' => 24, 'update_notes' => "Horas extras\nMás rápida"])->assertSessionHasNoErrors();
        $row = TenantSetting::platform();
        $this->assertSame(24, $row->update_deadline_hours);
        $this->getJson('/api/v1/app/config')->assertJsonPath('data.mobile.update_notes', $row->update_notes);
    }
}
