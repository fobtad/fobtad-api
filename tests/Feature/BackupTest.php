<?php

namespace Tests\Feature;

use App\Mail\BackupMail;
use App\Models\Patient;
use App\Services\BackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class BackupTest extends TestCase
{
    use RefreshDatabase;

    private const PASS = 'correct horse battery staple 42';
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('app/backups');
        File::deleteDirectory($this->dir);
        config(['services.backup' => ['passphrase' => self::PASS, 'email' => 'owner@fobtad.test', 'keep_days' => 14]]);
        Patient::create([
            'first_name' => "O'Brien", 'last_name' => 'Ade', 'email' => 'p@test.test',
            'phone' => '+2340000000001', 'password' => Hash::make('secret123'), 'allergies' => 'Penicillin',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_backup_is_encrypted_emailed_and_restores_the_data(): void
    {
        Mail::fake();

        $this->artisan('fobtad:backup')->assertSuccessful();

        $files = File::glob("{$this->dir}/fobtad-*.sql.gz.enc");
        $this->assertCount(1, $files);
        $raw = File::get($files[0]);
        $this->assertStringNotContainsString('Penicillin', $raw);
        $this->assertStringNotContainsString('Penicillin', @gzdecode(substr($raw, 48)) ?: '');
        Mail::assertSent(BackupMail::class, fn($m) => $m->hasTo('owner@fobtad.test'));
        $this->assertStringContainsString(' OK ', File::get("{$this->dir}/last-run.txt"));

        // Restore: wipe the patient, run the decrypted SQL, and the row is back intact.
        $sql = app(BackupService::class)->decrypt($raw, self::PASS);
        DB::table('patients')->delete();
        $this->assertSame(0, DB::table('patients')->count());
        DB::unprepared($sql);
        $this->assertSame("O'Brien", DB::table('patients')->value('first_name'));
        $this->assertSame('Penicillin', DB::table('patients')->value('allergies'));
    }

    public function test_wrong_passphrase_cannot_open_a_backup(): void
    {
        $data = app(BackupService::class)->encrypt('x' . BackupService::END_MARKER, self::PASS);
        $this->expectExceptionMessage('Wrong passphrase');
        app(BackupService::class)->decrypt($data, 'not the right passphrase at all');
    }

    public function test_old_backups_are_pruned_and_a_missing_passphrase_fails_loudly(): void
    {
        Mail::fake();
        File::ensureDirectoryExists($this->dir);
        File::put("{$this->dir}/fobtad-old.sql.gz.enc", 'old');
        touch("{$this->dir}/fobtad-old.sql.gz.enc", now()->subDays(20)->getTimestamp());

        $this->artisan('fobtad:backup')->assertSuccessful();
        $this->assertFileDoesNotExist("{$this->dir}/fobtad-old.sql.gz.enc");

        config(['services.backup.passphrase' => '']);
        $this->artisan('fobtad:backup')->assertFailed();
        $this->assertStringContainsString('FAILED', File::get("{$this->dir}/last-run.txt"));
    }

    public function test_restore_test_loads_the_backup_into_a_separate_database(): void
    {
        Mail::fake();
        $this->artisan('fobtad:backup')->assertSuccessful();

        $testDb = storage_path('framework/testing/restore-test.sqlite');
        File::ensureDirectoryExists(dirname($testDb));
        File::put($testDb, '');
        config(['services.backup.restore_test_database' => $testDb]);

        $this->artisan('fobtad:backup-restore-test')
            ->expectsOutputToContain('Restore test passed')
            ->assertSuccessful();

        // Live data untouched, test database emptied again.
        $this->assertSame(1, DB::table('patients')->count());
        config(['database.connections.check' => ['driver' => 'sqlite', 'database' => $testDb]]);
        $this->assertSame([], DB::connection('check')->getSchemaBuilder()->getTableListing());
        File::delete($testDb);
    }

    public function test_restore_test_refuses_to_target_the_live_database(): void
    {
        config(['services.backup.restore_test_database' => config('database.connections.' . config('database.default') . '.database')]);
        $this->artisan('fobtad:backup-restore-test')->assertFailed();
    }

    public function test_decrypt_command_writes_a_restorable_sql_file(): void
    {
        Mail::fake();
        $this->artisan('fobtad:backup')->assertSuccessful();
        $file = File::glob("{$this->dir}/fobtad-*.sql.gz.enc")[0];

        $this->artisan('fobtad:backup-decrypt', ['file' => $file])->assertSuccessful();
        $sql = File::get(preg_replace('/\.gz\.enc$/', '', $file));
        $this->assertStringContainsString('Penicillin', $sql);
    }
}
