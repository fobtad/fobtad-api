<?php
// app/Services/BackupService.php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Database backups: a full SQL dump, gzipped, then encrypted with a passphrase that only
 * the team holds (BACKUP_PASSPHRASE). Without the passphrase a backup file is unreadable,
 * so copies can be kept off the server (e.g. emailed) without exposing patient data.
 *
 * File format: "FBK1" | salt (16) | iv (12) | tag (16) | AES-256-GCM ciphertext of the gzip.
 */
class BackupService
{
    public const MAGIC = 'FBK1';
    public const END_MARKER = '-- FOBTAD backup complete';
    private const KDF_ROUNDS = 200000;

    /** Dump every table of the default connection as SQL statements. */
    public function dump(): string
    {
        $pdo = DB::connection()->getPdo();
        $driver = DB::connection()->getDriverName();
        $out = ['-- FOBTAD database backup ' . now()->toIso8601String(), ''];

        if ($driver === 'mysql' || $driver === 'mariadb') {
            $out[] = 'SET NAMES utf8mb4;';
            $out[] = 'SET FOREIGN_KEY_CHECKS=0;';
            $tables = array_map(fn($r) => array_values((array) $r)[0], DB::select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'"));
            foreach ($tables as $table) {
                $create = array_values((array) DB::selectOne("SHOW CREATE TABLE `{$table}`"))[1];
                $out[] = '';
                $out[] = "DROP TABLE IF EXISTS `{$table}`;";
                $out[] = $create . ';';
                $this->rows($pdo, $table, '`', $out);
            }
            $out[] = 'SET FOREIGN_KEY_CHECKS=1;';
        } elseif ($driver === 'sqlite') {
            $tables = DB::select("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'");
            foreach ($tables as $t) {
                $out[] = '';
                $out[] = "DROP TABLE IF EXISTS \"{$t->name}\";";
                $out[] = $t->sql . ';';
                $this->rows($pdo, $t->name, '"', $out);
            }
        } else {
            throw new RuntimeException("Backups don't support the {$driver} database driver.");
        }

        $out[] = '';
        $out[] = self::END_MARKER;

        return implode("\n", $out) . "\n";
    }

    /** INSERT statements for one table, 100 rows each. */
    private function rows(\PDO $pdo, string $table, string $q, array &$out): void
    {
        $batch = [];
        $columns = null;
        foreach ($pdo->query("SELECT * FROM {$q}{$table}{$q}", \PDO::FETCH_ASSOC) as $row) {
            $columns ??= implode(', ', array_map(fn($c) => $q . $c . $q, array_keys($row)));
            $batch[] = '(' . implode(', ', array_map(
                fn($v) => $v === null ? 'NULL' : (is_int($v) || is_float($v) ? (string) $v : $pdo->quote((string) $v)),
                $row,
            )) . ')';
            if (count($batch) === 100) {
                $out[] = "INSERT INTO {$q}{$table}{$q} ({$columns}) VALUES\n" . implode(",\n", $batch) . ';';
                $batch = [];
            }
        }
        if ($batch) {
            $out[] = "INSERT INTO {$q}{$table}{$q} ({$columns}) VALUES\n" . implode(",\n", $batch) . ';';
        }
    }

    public function encrypt(string $sql, string $passphrase): string
    {
        $this->checkPassphrase($passphrase);
        $salt = random_bytes(16);
        $iv = random_bytes(12);
        $key = hash_pbkdf2('sha256', $passphrase, $salt, self::KDF_ROUNDS, 32, true);
        $cipher = openssl_encrypt(gzencode($sql, 9), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new RuntimeException('Encryption failed.');
        }

        return self::MAGIC . $salt . $iv . $tag . $cipher;
    }

    public function decrypt(string $file, string $passphrase): string
    {
        if (strlen($file) < 48 || substr($file, 0, 4) !== self::MAGIC) {
            throw new RuntimeException('This is not a FOBTAD backup file.');
        }
        $salt = substr($file, 4, 16);
        $iv = substr($file, 20, 12);
        $tag = substr($file, 32, 16);
        $key = hash_pbkdf2('sha256', $passphrase, $salt, self::KDF_ROUNDS, 32, true);
        $gz = openssl_decrypt(substr($file, 48), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($gz === false) {
            throw new RuntimeException('Wrong passphrase, or the file is damaged.');
        }
        $sql = gzdecode($gz);
        if ($sql === false || !str_contains($sql, self::END_MARKER)) {
            throw new RuntimeException('The backup is incomplete.');
        }

        return $sql;
    }

    public function checkPassphrase(?string $passphrase): void
    {
        if (strlen((string) $passphrase) < 20) {
            throw new RuntimeException('BACKUP_PASSPHRASE must be set and at least 20 characters long.');
        }
    }
}
