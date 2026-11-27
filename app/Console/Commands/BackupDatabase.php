<?php
// app/Console/Commands/BackupDatabase.php
namespace App\Console\Commands;

use App\Mail\BackupMail;
use App\Services\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * php artisan fobtad:backup — run nightly from a cPanel cron job.
 * Saves an encrypted backup in storage/app/backups, checks it opens, keeps the last
 * BACKUP_KEEP_DAYS days, and emails a copy to BACKUP_EMAIL so one survives losing the server.
 */
class BackupDatabase extends Command
{
    protected $signature = 'fobtad:backup';
    protected $description = 'Make an encrypted database backup, keep it on the server and email a copy';

    private const EMAIL_LIMIT = 20 * 1024 * 1024;

    public function handle(BackupService $backups): int
    {
        $config = config('services.backup');
        $dir = storage_path('app/backups');

        try {
            $backups->checkPassphrase($config['passphrase']);
            File::ensureDirectoryExists($dir, 0700);

            $sql = $backups->dump();
            $data = $backups->encrypt($sql, $config['passphrase']);

            // Prove the file opens before trusting it.
            if ($backups->decrypt($data, $config['passphrase']) !== $sql) {
                throw new \RuntimeException('The backup did not read back correctly.');
            }

            $name = 'fobtad-' . now()->format('Y-m-d-His') . '.sql.gz.enc';
            $path = "{$dir}/{$name}";
            File::put($path, $data);
            chmod($path, 0600);

            $this->prune($dir, (int) $config['keep_days']);

            $size = strlen($data);
            $emailed = false;
            if ($config['email'] && $size <= self::EMAIL_LIMIT) {
                Mail::to($config['email'])->send(new BackupMail($path, $name, $size));
                $emailed = true;
            }

            $summary = sprintf('Backup %s saved (%s KB)%s.', $name, number_format($size / 1024, 1), $emailed ? " and emailed to {$config['email']}" : '');
            File::put("{$dir}/last-run.txt", now()->toIso8601String() . " OK {$summary}\n");
            $this->info($summary);
            if ($config['email'] && !$emailed) {
                $this->warn('Too large to email; download it from the server instead.');
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            Log::error('Database backup failed: ' . $e->getMessage());
            File::ensureDirectoryExists($dir, 0700);
            File::put("{$dir}/last-run.txt", now()->toIso8601String() . ' FAILED ' . $e->getMessage() . "\n");
            $this->error('Backup failed: ' . $e->getMessage());

            return self::FAILURE;
        }
    }

    private function prune(string $dir, int $keepDays): void
    {
        $cutoff = now()->subDays(max($keepDays, 1))->getTimestamp();
        foreach (File::glob("{$dir}/fobtad-*.sql.gz.enc") as $file) {
            if (File::lastModified($file) < $cutoff) {
                File::delete($file);
            }
        }
    }
}
