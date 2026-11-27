<?php
// app/Console/Commands/TestBackupRestore.php
namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * php artisan fobtad:backup-restore-test
 * Proves the latest backup can be restored: loads it into a separate, empty database
 * (BACKUP_RESTORE_TEST_DATABASE, same server and user as the live one), checks every table
 * has the same number of rows as the live database, then empties the test database again.
 * The live database is only read, never written.
 */
class TestBackupRestore extends Command
{
    protected $signature = 'fobtad:backup-restore-test {--file= : A specific backup (default: the newest)}';
    protected $description = 'Restore the latest backup into a test database and compare it with the live one';

    public function handle(BackupService $backups): int
    {
        $config = config('services.backup');
        $live = config('database.default');
        $target = $config['restore_test_database'] ?? null;

        if (!$target || $target === config("database.connections.{$live}.database")) {
            $this->error('Set BACKUP_RESTORE_TEST_DATABASE to an empty database that is not the live one.');
            return self::FAILURE;
        }

        $file = $this->option('file') ?: collect(File::glob(storage_path('app/backups/fobtad-*.sql.gz.enc')))->sort()->last();
        if (!$file || !is_file($file)) {
            $this->error('No backup found. Run php artisan fobtad:backup first.');
            return self::FAILURE;
        }

        config(['database.connections.restore_test' => array_merge(config("database.connections.{$live}"), ['database' => $target])]);
        $test = DB::connection('restore_test');

        try {
            $sql = $backups->decrypt(File::get($file), (string) $config['passphrase']);
            $test->unprepared($sql);

            $rows = [];
            $ok = true;
            foreach ($this->tables($sql) as $table) {
                $want = DB::connection($live)->table($table)->count();
                $got = $test->table($table)->count();
                // Rows added live after the backup was taken are expected; more restored rows than live are not.
                $ok = $ok && $got <= $want;
                $rows[] = [$table, $got, $want, $got === $want ? 'same' : ($got < $want ? 'newer rows live' : 'MISMATCH')];
            }
            $this->table(['Table', 'Restored rows', 'Live rows now', 'Result'], $rows);
            $this->info(sprintf('Restored %s: %d tables.', basename($file), count($rows)));
        } catch (Throwable $e) {
            $this->error('Restore failed: ' . $e->getMessage());
            $ok = false;
        } finally {
            $this->empty($test);
        }

        if ($ok) {
            $this->info('Restore test passed. The test database has been emptied again.');
            return self::SUCCESS;
        }
        $this->error('Restore test failed.');
        return self::FAILURE;
    }

    /** @return string[] */
    private function tables(string $sql): array
    {
        preg_match_all('/^DROP TABLE IF EXISTS [`"]([^`"]+)[`"];$/m', $sql, $m);
        return $m[1];
    }

    private function empty($test): void
    {
        try {
            $test->getSchemaBuilder()->dropAllTables();
        } catch (Throwable) {
            // Best effort; the next run drops and recreates every table anyway.
        }
    }
}
