<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use Throwable;

class BackupDatabase extends Command
{
    /**
     * Laravel filesystem disk that receives the uploaded backups.
     */
    private const DISK = 'backups';

    protected $signature = 'db:backup
                            {--no-offsite : Skip uploading the backup to the backups disk}';

    protected $description = 'Dump the current database (schema + data) to a gzipped .sql file and upload it to the backups disk';

    public function handle(): int
    {
        $backupDir = (string) config('db-backup.backup_path', storage_path('app/backups'));

        if (! $this->ensureDirectory($backupDir)) {
            return self::FAILURE;
        }

        $filename = 'backup_'.now()->format('Y-m-d_His').'.sql.gz';
        $localPath = $backupDir.DIRECTORY_SEPARATOR.$filename;
        $driver = DB::connection()->getDriverName();

        try {
            if ($driver === 'pgsql') {
                $this->writePostgresDump($localPath);
            } else {
                $this->writeDump($localPath);
            }
        } catch (Throwable $e) {
            $this->error('Backup failed: '.$e->getMessage());
            $this->removeLocal($localPath);

            return self::FAILURE;
        }

        if (! is_file($localPath) || filesize($localPath) === 0) {
            $this->removeLocal($localPath);
            $this->error('Backup failed: the dump was empty.');

            return self::FAILURE;
        }

        $this->info('Backup created: '.$localPath.' ('.$this->formatSize(filesize($localPath)).')');

        if (! $this->option('no-offsite')) {
            $this->upload($localPath, $filename);
            $this->prune();
        }

        $this->removeLocal($localPath);

        return self::SUCCESS;
    }

    /**
     * Dump a PostgreSQL database with pg_dump, then gzip the plain SQL output
     * to $localPath. Requires the postgresql-client package (pg_dump).
     */
    private function writePostgresDump(string $localPath): void
    {
        $connection = DB::connection()->getConfig();

        $host = $connection['host'] ?? '127.0.0.1';
        $port = $connection['port'] ?? 5432;
        $database = $connection['database'] ?? 'laravel';
        $username = $connection['username'] ?? 'postgres';
        $password = $connection['password'] ?? '';
        $pgDump = (string) config('db-backup.pg_dump_path', 'pg_dump');

        $plainPath = $localPath.'.partial.sql';

        $env = [];
        if ($password !== '') {
            $env['PGPASSWORD'] = $password;
        }

        $process = new Process([
            $pgDump,
            '--host', (string) $host,
            '--port', (string) $port,
            '--username', (string) $username,
            '--no-owner',
            '--no-acl',
            '--format=plain',
            '--clean',
            '--if-exists',
            '--file', $plainPath,
            (string) $database,
        ]);

        $process->setEnv($env);
        $process->setTimeout(600);

        try {
            $process->mustRun();
        } catch (ProcessFailedException $e) {
            @unlink($plainPath);
            throw new \RuntimeException('pg_dump failed: '.$e->getProcess()->getErrorOutput());
        }

        $in = @fopen($plainPath, 'rb');
        $out = gzopen($localPath, 'wb');

        if ($in === false || $out === false) {
            if (is_resource($in)) {
                fclose($in);
            }
            if (is_resource($out)) {
                gzclose($out);
            }
            @unlink($plainPath);
            @unlink($localPath);

            throw new \RuntimeException('could not gzip the pg_dump output');
        }

        try {
            while (! feof($in)) {
                gzwrite($out, fread($in, 65536));
            }
        } finally {
            fclose($in);
            gzclose($out);
            @unlink($plainPath);
        }
    }

    /**
     * Stream a gzip-compressed SQL dump (schema + data) to $localPath.
     */
    private function writeDump(string $localPath): void
    {
        $handle = gzopen($localPath, 'wb');

        if ($handle === false) {
            throw new \RuntimeException("could not open {$localPath} for writing");
        }

        try {
            gzwrite($handle, '-- Database backup (driver: '.DB::connection()->getDriverName().')'."\n");
            gzwrite($handle, '-- Generated: '.now()->toDateTimeString()."\n\n");

            foreach ($this->tables() as $table) {
                $this->dumpTable($handle, $table);
            }
        } finally {
            gzclose($handle);
        }
    }

    /**
     * @return array<int, string>
     */
    private function tables(): array
    {
        $driver = DB::connection()->getDriverName();

        if (in_array($driver, ['sqlite', 'libsql', 'turso'], true)) {
            $rows = DB::select(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
            );

            return array_map(static fn ($row) => (string) $row->name, $rows);
        }

        if ($driver === 'pgsql') {
            $rows = DB::select(
                "SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE' ORDER BY table_name"
            );

            return array_map(static fn ($row) => (string) $row->table_name, $rows);
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $rows = DB::select('SHOW TABLES');

            return array_map(static fn ($row) => (string) array_values((array) $row)[0], $rows);
        }

        throw new \RuntimeException("Unsupported database driver for backup: {$driver}");
    }

    private function dumpTable($handle, string $table): void
    {
        $quoted = $this->quoteIdentifier($table);

        gzwrite($handle, "-- Table: {$table}\n");
        gzwrite($handle, 'DROP TABLE IF EXISTS '.$quoted.";\n");

        $createSql = $this->createStatement($table);

        if (is_string($createSql) && $createSql !== '') {
            gzwrite($handle, rtrim($createSql, " \t\n\r;").";\n");
        }

        foreach (DB::select('SELECT * FROM '.$quoted) as $row) {
            $data = (array) $row;
            $columns = array_map(fn ($column) => $this->quoteIdentifier((string) $column), array_keys($data));
            $values = array_map(fn ($value) => $this->quoteValue($value), array_values($data));

            gzwrite(
                $handle,
                'INSERT INTO '.$quoted.' ('.implode(', ', $columns).') VALUES ('.implode(', ', $values).");\n"
            );
        }

        gzwrite($handle, "\n");
    }

    private function createStatement(string $table): ?string
    {
        $driver = DB::connection()->getDriverName();

        if (in_array($driver, ['sqlite', 'libsql', 'turso'], true)) {
            $row = DB::selectOne('SELECT sql FROM sqlite_master WHERE type = ? AND name = ?', ['table', $table]);

            return $row?->sql ?? null;
        }

        return null;
    }

    private function upload(string $localPath, string $filename): void
    {
        $stream = @fopen($localPath, 'rb');

        if ($stream === false) {
            $this->warn('Upload skipped: could not open the backup file.');

            return;
        }

        try {
            $uploaded = Storage::disk(self::DISK)->put($filename, $stream);
        } catch (Throwable $e) {
            $this->warn('Upload failed: '.$e->getMessage());

            return;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if (! $uploaded) {
            $this->warn("Upload failed: could not upload {$filename} to disk \"".self::DISK.'".');

            return;
        }

        $this->info('Backup uploaded: '.self::DISK.':'.$filename);
    }

    /**
     * Keep only the newest DB_BACKUP_KEEP_LAST backups on the backups disk.
     */
    private function prune(): void
    {
        $keep = (int) config('db-backup.keep_last', 10);

        if ($keep < 1) {
            return;
        }

        try {
            $disk = Storage::disk(self::DISK);

            $files = array_values(array_filter(
                $disk->files(),
                static fn ($path) => str_ends_with($path, '.sql.gz')
            ));
        } catch (Throwable $e) {
            $this->warn('Prune skipped: '.$e->getMessage());

            return;
        }

        if (count($files) <= $keep) {
            return;
        }

        rsort($files);

        $toDelete = array_slice($files, $keep);

        foreach ($toDelete as $file) {
            try {
                $disk->delete($file);
            } catch (Throwable $e) {
                $this->warn("Could not delete old backup {$file}: ".$e->getMessage());
            }
        }

        $this->line('Pruned '.count($toDelete).' old backup(s); kept '.$keep.' latest.');
    }

    private function ensureDirectory(string $dir): bool
    {
        if (is_dir($dir)) {
            return true;
        }

        if (! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            $this->error("Failed to create backup directory: {$dir}");

            return false;
        }

        return true;
    }

    private function removeLocal(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    private function quoteValue(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return "'".str_replace("'", "''", (string) $value)."'";
    }

    private function formatSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];

        foreach ($units as $unit) {
            if ($bytes < 1024) {
                return round($bytes, 2).' '.$unit;
            }

            $bytes /= 1024;
        }

        return round($bytes, 2).' TB';
    }
}
