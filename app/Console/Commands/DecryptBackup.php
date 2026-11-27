<?php
// app/Console/Commands/DecryptBackup.php
namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;
use Throwable;

/**
 * php artisan fobtad:backup-decrypt path/to/fobtad-....sql.gz.enc
 * Turns a backup back into a plain .sql file to restore (phpMyAdmin → Import, or the mysql client).
 * Asks for the passphrase when BACKUP_PASSPHRASE isn't set, e.g. on a laptop.
 */
class DecryptBackup extends Command
{
    protected $signature = 'fobtad:backup-decrypt {file : The .sql.gz.enc backup} {--out= : Where to write the .sql (default: next to the backup)}';
    protected $description = 'Decrypt a FOBTAD backup into a .sql file for restoring';

    public function handle(BackupService $backups): int
    {
        $file = $this->argument('file');
        if (!is_file($file)) {
            $this->error("No file at {$file}");
            return self::FAILURE;
        }

        $passphrase = config('services.backup.passphrase') ?: $this->secret('Backup passphrase');
        $out = $this->option('out') ?: preg_replace('/\.gz\.enc$/', '', $file);
        if ($out === $file) {
            $out .= '.sql';
        }

        try {
            $sql = $backups->decrypt(file_get_contents($file), (string) $passphrase);
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        file_put_contents($out, $sql);
        @chmod($out, 0600);
        $tables = substr_count($sql, "\nDROP TABLE IF EXISTS ");
        $this->info("Wrote {$out} ({$tables} tables). It holds personal data: delete it once restored.");

        return self::SUCCESS;
    }
}
