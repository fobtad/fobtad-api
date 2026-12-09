<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeployPageTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/fobtad-deploy-' . uniqid();
        mkdir($this->dir);
        $this->app->useEnvironmentPath($this->dir);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '/.env');
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function key(string $value): void
    {
        file_put_contents($this->dir . '/.env', "APP_NAME=FOBTAD\nDEPLOY_KEY={$value}\n");
    }

    public function test_form_shows(): void
    {
        $this->get('/api/deploy')->assertOk()->assertSee('Run deploy');
    }

    public function test_switched_off_without_a_long_key(): void
    {
        $this->key('short');
        $this->post('/api/deploy', ['key' => 'short'])->assertStatus(503)->assertSee('switched off');
    }

    public function test_wrong_key_is_refused(): void
    {
        $this->key(str_repeat('a', 40));
        $this->post('/api/deploy', ['key' => str_repeat('b', 40)])->assertForbidden()->assertDontSee('php artisan migrate');
    }

    public function test_right_key_runs_the_steps(): void
    {
        $this->key(str_repeat('k', 40));
        $this->post('/api/deploy', ['key' => str_repeat('k', 40)])->assertOk()
            ->assertSee('php artisan config:clear')->assertSee('php artisan migrate')->assertSee('Done');
    }

    public function test_old_open_routes_are_gone(): void
    {
        $this->get('/api/run-migrate?key=fobtad2026')->assertNotFound();
        $this->get('/api/clear-cache')->assertNotFound();
    }

    public function test_clear_bookings_needs_delete_typed_and_preview_changes_nothing(): void
    {
        $this->key(str_repeat('k', 40));
        $hospital = \App\Models\Hospital::create(['name' => 'H', 'email' => 'h@t.test', 'phone' => '1', 'address' => 'Lagos', 'status' => 'active']);
        $patient = \App\Models\Patient::create(['first_name' => 'P', 'last_name' => 'A', 'email' => 'p@t.test', 'phone' => '01', 'password' => 'x']);
        \App\Models\Booking::create(['patient_id' => $patient->id, 'hospital_id' => $hospital->id, 'type' => 'emergency', 'pickup_address' => 'VI', 'fare' => 1000, 'status' => 'pending']);

        $this->post('/api/deploy', ['key' => str_repeat('k', 40), 'task' => 'bookings-preview'])->assertOk()->assertSee('Bookings (all)');
        $this->post('/api/deploy', ['key' => str_repeat('k', 40), 'task' => 'bookings-clear', 'confirm' => 'yes'])->assertStatus(422);
        $this->post('/api/deploy', ['key' => str_repeat('k', 40), 'task' => 'rm -rf'])->assertStatus(422);
        $this->assertEquals(1, \App\Models\Booking::count());
        $this->post('/api/deploy', ['key' => str_repeat('b', 40), 'task' => 'bookings-clear', 'confirm' => 'DELETE'])->assertForbidden();
        $this->assertEquals(1, \App\Models\Booking::count());
    }
}
