<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Nightly backup and a weekly proof that it can be restored (Proposal §16 "backups, disaster recovery", §20).
 *
 * Each backup is a folder with the application database, the sign-in database, the uploaded files and a manifest. Every
 * file is compressed and encrypted with openssl under NDI_DATA_KEY, so it can be restored with standard tools even when
 * this application cannot run: docs/ndi-operations-guide.md has the commands. Needs pg_dump and psql (the scheduler image).
 */
class Backup
{
    private const CIPHER = 'openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -pass env:NDI_DATA_KEY';
    /** Lines a standard PostgreSQL 16 refuses: a per-column option found in this database, and a setting only newer servers have. */
    private const CLEAN = "LC_ALL=C sed -E -e '/^ALTER TABLE ONLY .* ALTER COLUMN .* SET \\(pg_attver=[0-9]+\\);$/d' -e '/^SET transaction_timeout = 0;$/d'";
    /** Roles belong to the server, not to a dump, and the dump's policies name this one. */
    private const PRELUDE = "DO \$\$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'ndi_web') THEN CREATE ROLE ndi_web NOLOGIN NOBYPASSRLS; END IF; END \$\$;\nGRANT ndi_web TO CURRENT_USER;\n";
    private const TEST_DATABASE = 'ndi_restore_test';
    private const KEEP_AT_LEAST = 3;

    public function create(): array
    {
        $root = $this->root();
        $keyId = EvidenceVault::current()[1];
        $folder = $root . '/' . now()->utc()->format('Ymd-His');
        if (!@mkdir("$folder.partial", 0700, true)) throw new RuntimeException("Cannot write to $root.");
        $main = config('database.connections.pgsql');

        // The counts and the dump come from one snapshot, so a restore can be compared row for row.
        DB::beginTransaction();
        try {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $snapshot = DB::scalar('SELECT pg_export_snapshot()');
            $inventory = self::inventory(DB::connection());
            $this->shell('{ printf %s "$PRELUDE"; pg_dump --no-password --snapshot="$SNAPSHOT" | ' . self::CLEAN . '; } | gzip | ' . self::CIPHER . ' -salt -out "$OUT"',
                $this->postgres($main) + ['PRELUDE' => self::PRELUDE, 'SNAPSHOT' => $snapshot, 'OUT' => "$folder.partial/database.sql.gz.enc"]);
        } finally {
            DB::rollBack();
        }
        $signIn = config('services.ndi_backup.keycloak');
        if (!empty($signIn['password'])) $this->shell('pg_dump --no-password | gzip | ' . self::CIPHER . ' -salt -out "$OUT"', $this->postgres($signIn) + ['OUT' => "$folder.partial/sign-in.sql.gz.enc"]);
        $this->shell('tar -cf - --exclude=storage/app/backups storage/app public/uploads | gzip | ' . self::CIPHER . ' -salt -out "$OUT"', ['OUT' => "$folder.partial/files.tar.gz.enc"]);

        $files = [];
        foreach (glob("$folder.partial/*.enc") as $path) $files[basename($path)] = ['bytes' => filesize($path), 'sha256' => hash_file('sha256', $path)];
        file_put_contents("$folder.partial/manifest.json", json_encode(['created_at' => now()->toIso8601String(), 'database' => $main['database'], 'key_id' => $keyId, 'files' => $files] + $inventory, JSON_PRETTY_PRINT));
        // Only a complete backup gets its final name, so a half-written one is never mistaken for a good one.
        rename("$folder.partial", $folder);
        return ['backup' => basename($folder), 'bytes' => array_sum(array_column($files, 'bytes')), 'removed' => $this->prune($root)];
    }

    /** Restores the newest backup into a throwaway database on the same server and compares it with the manifest. */
    public function verify(): array
    {
        $folder = $this->newest() ?? throw new RuntimeException('There is no backup to test.');
        $manifest = json_decode((string) file_get_contents("$folder/manifest.json"), true);
        foreach ($manifest['files'] as $name => $file) {
            if (!is_file("$folder/$name") || !hash_equals($file['sha256'], hash_file('sha256', "$folder/$name"))) throw new RuntimeException("$name of backup " . basename($folder) . ' is missing or damaged.');
        }
        $main = config('database.connections.pgsql');
        $test = ['database' => self::TEST_DATABASE] + $main;
        $drop = fn () => DB::statement('DROP DATABASE IF EXISTS ' . self::TEST_DATABASE . ' WITH (FORCE)');
        $drop(); // left over from an interrupted test
        DB::statement('CREATE DATABASE ' . self::TEST_DATABASE . ' TEMPLATE template0');
        try {
            $this->shell(self::CIPHER . ' -d -in "$IN" | gunzip | psql --no-password --quiet --set ON_ERROR_STOP=1 --output /dev/null', $this->postgres($test) + ['IN' => "$folder/database.sql.gz.enc"]);
            config(['database.connections.ndi_restore_test' => $test]);
            $found = self::inventory(DB::connection('ndi_restore_test'));
            DB::purge('ndi_restore_test');
        } finally {
            $drop();
        }
        $different = [];
        foreach (['tables', 'objects'] as $part) foreach ($manifest[$part] as $name => $count) if (($found[$part][$name] ?? null) !== $count) $different[] = "$name: $count in the backup, " . ($found[$part][$name] ?? 'missing') . ' restored';
        if ($different) throw new RuntimeException('The restored database differs: ' . implode('; ', array_slice($different, 0, 10)));
        $this->shell(self::CIPHER . ' -d -in "$IN" | tar -tzf - > /dev/null', ['IN' => "$folder/files.tar.gz.enc"]);
        return ['backup' => basename($folder), 'tables' => count($manifest['tables']), 'rows' => array_sum($manifest['tables'])];
    }

    /** Row counts of every table, and how many policies, triggers, functions and indexes there are. */
    private static function inventory($connection): array
    {
        $tables = [];
        foreach ($connection->select("SELECT format('%I.%I', schemaname, tablename) AS name FROM pg_tables WHERE schemaname IN ('public','ndi') ORDER BY 1") as $t) $tables[$t->name] = (int) $connection->scalar("SELECT count(*) FROM $t->name");
        $objects = (array) $connection->selectOne("SELECT (SELECT count(*) FROM pg_policies WHERE schemaname = 'ndi') AS policies, (SELECT count(*) FROM pg_trigger WHERE NOT tgisinternal) AS triggers,
            (SELECT count(*) FROM pg_proc WHERE pronamespace = 'ndi'::regnamespace) AS functions, (SELECT count(*) FROM pg_indexes WHERE schemaname IN ('public','ndi')) AS indexes");
        return ['tables' => $tables, 'objects' => array_map('intval', $objects)];
    }

    private function prune(string $root): int
    {
        $limit = now()->utc()->subDays((int) Settings::get('backup_keep_days'))->format('Ymd-His');
        $removed = 0;
        foreach (array_slice(array_reverse($this->folders($root)), self::KEEP_AT_LEAST) as $folder) {
            if (basename($folder) >= $limit) continue;
            array_map('unlink', glob("$folder/*"));
            rmdir($folder);
            $removed++;
        }
        return $removed;
    }

    private function newest(): ?string
    {
        $folders = $this->folders($this->root());
        return end($folders) ?: null;
    }

    /** Complete backups, oldest first. */
    private function folders(string $root): array
    {
        $folders = array_values(array_filter(glob("$root/*", GLOB_ONLYDIR) ?: [], fn ($f) => preg_match('/^\d{8}-\d{6}$/', basename($f)) && is_file("$f/manifest.json")));
        sort($folders);
        return $folders;
    }

    private function root(): string
    {
        return rtrim((string) config('services.ndi_backup.path'), '/');
    }

    private function postgres(array $c): array
    {
        return ['PGHOST' => $c['host'], 'PGPORT' => (string) $c['port'], 'PGUSER' => $c['username'], 'PGPASSWORD' => (string) $c['password'], 'PGDATABASE' => $c['database']];
    }

    private function shell(string $script, array $environment): void
    {
        // Values reach the script only as environment variables, never as part of the command.
        $process = new Process(['bash', '-o', 'pipefail', '-c', $script], base_path(), $environment + ['NDI_DATA_KEY' => (string) config('services.ndi_data.key')], null, null);
        $process->run();
        if (!$process->isSuccessful()) throw new RuntimeException('Backup step failed: ' . mb_substr(trim($process->getErrorOutput()), 0, 400));
    }
}
