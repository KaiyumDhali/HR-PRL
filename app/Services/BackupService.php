<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/** Database backups kept on the private local disk. No shell strings, no passwords on the command line. */
class BackupService
{
    private const DIR = 'backups';

    public function disk()
    {
        return Storage::disk('local');
    }

    public function create(?string $conn = null): string
    {
        $conn ??= config('database.default');
        $cfg = config("database.connections.$conn");
        $stamp = now()->format('Y_m_d_His');
        $name = "db_backup_$stamp";
        $this->disk()->makeDirectory(self::DIR);
        $dir = $this->disk()->path(self::DIR);

        if ($cfg['driver'] === 'sqlite') {
            $db = $cfg['database'];
            abort_if($db === ':memory:' || ! is_file($db), 422, 'The SQLite database is not a file; nothing to back up.');
            $file = "$name.sqlite";
            // VACUUM INTO gives a consistent copy even while the app is writing.
            DB::connection($conn)->statement('VACUUM INTO '.DB::connection($conn)->getPdo()->quote("$dir/$file"));
        } elseif (in_array($cfg['driver'], ['mysql', 'mariadb'], true)) {
            $file = "$name.sql";
            $this->run(['mysqldump', '--single-transaction', '--routines', '-h', $cfg['host'], '-P', (string) $cfg['port'], '-u', $cfg['username'], $cfg['database']], ['MYSQL_PWD' => (string) $cfg['password']], "$dir/$file");
        } elseif ($cfg['driver'] === 'pgsql') {
            $file = "$name.sql";
            $this->run(['pg_dump', '-h', $cfg['host'], '-p', (string) $cfg['port'], '-U', $cfg['username'], '-d', $cfg['database']], ['PGPASSWORD' => (string) $cfg['password']], "$dir/$file");
        } else {
            abort(422, 'Backups are not supported for this database driver.');
        }

        return $file;
    }

    private function run(array $cmd, array $env, string $target): void
    {
        $p = new Process($cmd, null, $env);
        $p->setTimeout(600);
        $out = fopen($target, 'w');
        $p->run(function ($type, $buffer) use ($out) {
            if ($type === Process::OUT) {
                fwrite($out, $buffer);
            }
        });
        fclose($out);
        if (! $p->isSuccessful()) {
            @unlink($target);
            abort(500, 'The backup tool failed. Check that '.$cmd[0].' is installed on the server.');
        }
    }

    /** @return array<int,array{name:string,size:int,created:string}> */
    public function list(): array
    {
        $files = collect($this->disk()->files(self::DIR))->filter(fn ($f) => str_starts_with(basename($f), 'db_backup_'))
            ->map(fn ($f) => ['name' => basename($f), 'size' => $this->disk()->size($f), 'created' => date('Y-m-d H:i:s', $this->disk()->lastModified($f))])->sortByDesc('name')->values();

        return $files->all();
    }

    /** Only plain names that this service created; no path tricks. */
    public function path(string $name): string
    {
        abort_unless(preg_match('/^db_backup_\d{4}_\d{2}_\d{2}_\d{6}\.(sql|sqlite)$/', $name) === 1 && $this->disk()->exists(self::DIR.'/'.$name), 404);

        return self::DIR.'/'.$name;
    }

    public function prune(int $keep): int
    {
        $old = array_slice($this->list(), $keep);
        foreach ($old as $f) {
            $this->disk()->delete(self::DIR.'/'.$f['name']);
        }

        return count($old);
    }
}
