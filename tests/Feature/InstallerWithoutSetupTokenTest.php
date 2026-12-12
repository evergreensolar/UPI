<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectIfInstalled;
use App\Models\User;
use App\Support\InstallationManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * By default the setup page asks only for the database and administrator
 * details; the private file token is an opt-in (INSTALLER_REQUIRE_SETUP_TOKEN).
 */
class InstallerWithoutSetupTokenTest extends TestCase
{
    use RefreshDatabase;

    private InstallationManager $installer;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'installer.require_setup_token' => false,
            'installer.setup_lock_path' => storage_path('framework/testing/installer-lock'),
            'installer.in_progress_path' => storage_path('framework/testing/installer-progress'),
            'installer.setup_token_path' => storage_path('framework/testing/installer-token'),
        ]);
        @unlink(config('installer.installed_path'));
        @unlink(config('installer.setup_token_path'));
        $this->installer = app(InstallationManager::class);
    }

    protected function tearDown(): void
    {
        @unlink(config('installer.setup_lock_path'));
        @unlink(config('installer.in_progress_path'));
        @unlink(config('installer.setup_token_path'));
        parent::tearDown();
    }

    public function test_the_token_is_off_by_default(): void
    {
        putenv('INSTALLER_REQUIRE_SETUP_TOKEN');
        unset($_ENV['INSTALLER_REQUIRE_SETUP_TOKEN'], $_SERVER['INSTALLER_REQUIRE_SETUP_TOKEN']);
        try {
            $config = require base_path('config/installer.php');
            $this->assertFalse($config['require_setup_token']);
        } finally {
            putenv('INSTALLER_REQUIRE_SETUP_TOKEN=true');
            $_ENV['INSTALLER_REQUIRE_SETUP_TOKEN'] = $_SERVER['INSTALLER_REQUIRE_SETUP_TOKEN'] = 'true';
        }
    }

    public function test_a_fresh_installation_is_authorised_without_a_token(): void
    {
        $this->assertFalse($this->installer->isInstalled());
        $this->assertTrue($this->installer->validSetupToken(null));
        $this->assertTrue($this->installer->validSetupToken(''));
        $this->assertTrue($this->installer->consumeSetupToken(null));
    }

    public function test_setup_cannot_be_reopened_once_installed(): void
    {
        User::create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'password123', 'role' => 'admin']);

        $this->assertTrue($this->installer->isInstalled());
        $this->assertFalse($this->installer->validSetupToken(null));
        $this->assertFalse($this->installer->consumeSetupToken(null));
    }

    public function test_turning_the_token_on_requires_the_private_token_again(): void
    {
        config(['installer.require_setup_token' => true]);

        $this->assertTrue($this->installer->requiresSetupToken());
        $this->assertFalse($this->installer->validSetupToken(null));
        $this->assertFalse($this->installer->validSetupToken(str_repeat('a', 64)));
    }

    public function test_the_database_page_hides_the_token_field(): void
    {
        $html = view('install.database', ['detectedAppUrl' => 'https://shop.example.org', 'errors' => new \Illuminate\Support\ViewErrorBag])->render();
        $this->assertStringNotContainsString('name="setup_token"', $html);
        $this->assertStringContainsString('name="db_password"', $html);

        config(['installer.require_setup_token' => true]);
        $html = view('install.database', ['detectedAppUrl' => 'https://shop.example.org', 'errors' => new \Illuminate\Support\ViewErrorBag])->render();
        $this->assertStringContainsString('name="setup_token"', $html);
    }
    public function test_the_database_step_works_without_a_token_field(): void
    {
        // Regression: the form has no token field in this mode, so the request
        // must not be rejected for a missing token.
        $installer = Mockery::mock(InstallationManager::class)->makePartial();
        $installer->shouldReceive('verifyServerReadiness')->andReturn(['ready' => true, 'message' => '']);
        $installer->shouldReceive('allRequirementsPassed')->andReturn(true);
        $installer->shouldReceive('testDatabaseConnection')->once()->andThrow(new RuntimeException('no database here'));
        $this->app->instance(InstallationManager::class, $installer);

        $this->withoutMiddleware(RedirectIfInstalled::class)
            ->from(route('install.database'))
            ->post(route('install.database.save'), [
                'db_connection' => 'mysql', 'db_host' => '127.0.0.1', 'db_port' => 3306,
                'db_database' => 'gateway', 'db_username' => 'gateway', 'db_password' => 'x',
                'app_url' => 'https://gateway.example', 'app_name' => 'Gateway', 'license_acceptance' => '1',
            ])
            ->assertRedirect(route('install.database'))
            ->assertSessionDoesntHaveErrors('setup_token')
            ->assertSessionHasErrors('db_host'); // it got past the token check to the database test
    }
}
