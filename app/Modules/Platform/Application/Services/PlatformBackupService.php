<?php

namespace App\Modules\Platform\Application\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

class PlatformBackupService
{
    public function getStorageDir(): string
    {
        $dir = storage_path('app/private/backups');
        if (!File::isDirectory($dir)) {
            File::makeDirectory($dir, 0750, true);
        }

        $htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!File::exists($htaccess)) {
            File::put($htaccess, "Deny from all\n");
        }

        return $dir;
    }

    public function getConfig(): array
    {
        $configPath = $this->getStorageDir() . DIRECTORY_SEPARATOR . 'config.json';
        $defaults = [
            'auto_backup_enabled' => true,
            'schedule_time' => '02:00',
            'retention_days' => 14,
            'encrypt_backups' => false,
        ];

        if (!File::exists($configPath)) {
            return $defaults;
        }

        $decoded = json_decode((string) File::get($configPath), true);
        if (!is_array($decoded)) {
            return $defaults;
        }

        return array_merge($defaults, $decoded);
    }

    public function updateConfig(array $input): array
    {
        $current = $this->getConfig();
        $next = [
            'auto_backup_enabled' => isset($input['auto_backup_enabled'])
                ? (bool) $input['auto_backup_enabled']
                : $current['auto_backup_enabled'],
            'schedule_time' => isset($input['schedule_time']) && preg_match('/^\d{2}:\d{2}$/', (string) $input['schedule_time'])
                ? (string) $input['schedule_time']
                : $current['schedule_time'],
            'retention_days' => isset($input['retention_days'])
                ? max(1, min(365, (int) $input['retention_days']))
                : $current['retention_days'],
            'encrypt_backups' => isset($input['encrypt_backups'])
                ? (bool) $input['encrypt_backups']
                : $current['encrypt_backups'],
        ];

        $configPath = $this->getStorageDir() . DIRECTORY_SEPARATOR . 'config.json';
        File::put($configPath, json_encode($next, JSON_PRETTY_PRINT));

        return $next;
    }

    public function getOverview(): array
    {
        $backups = DB::table('platform_backups as pb')
            ->leftJoin('users as u', 'u.id', '=', 'pb.created_by')
            ->select([
                'pb.id',
                'pb.filename',
                'pb.disk',
                'pb.type',
                'pb.status',
                'pb.size_bytes',
                'pb.checksum_sha256',
                'pb.is_encrypted',
                'pb.tables_count',
                'pb.notes',
                'pb.error_message',
                'pb.verified_at',
                'pb.created_at',
                'u.name as created_by_name',
                'u.email as created_by_email',
            ])
            ->orderByDesc('pb.created_at')
            ->limit(100)
            ->get();

        $completedBackups = $backups->where('status', 'completed');
        $latest = $completedBackups->first();

        return [
            'backups' => $backups->values(),
            'config' => $this->getConfig(),
            'stats' => [
                'total_backups' => $backups->count(),
                'completed_backups' => $completedBackups->count(),
                'failed_backups' => $backups->where('status', 'failed')->count(),
                'total_size_bytes' => (int) $completedBackups->sum('size_bytes'),
                'last_backup_at' => $latest?->created_at,
                'last_backup_filename' => $latest?->filename,
                'last_backup_checksum' => $latest?->checksum_sha256,
            ],
        ];
    }

    public function createBackup(string $type = 'manual', ?int $userId = null, ?string $notes = null): object
    {
        $config = $this->getConfig();
        $encrypt = (bool) $config['encrypt_backups'];
        $dir = $this->getStorageDir();
        $timestamp = now()->format('Y-m-d_His');
        $baseName = "salampos_backup_{$type}_{$timestamp}";
        $rawSqlPath = $dir . DIRECTORY_SEPARATOR . "{$baseName}.sql";
        $finalFilename = $encrypt ? "{$baseName}.sql.gz.enc" : "{$baseName}.sql.gz";
        $finalPath = $dir . DIRECTORY_SEPARATOR . $finalFilename;

        $tablesCount = 0;

        try {
            $connectionName = config('database.default');
            $dbConfig = config("database.connections.{$connectionName}", []);
            $driver = $dbConfig['driver'] ?? 'mysql';

            if ($driver === 'mysql' || $driver === 'mariadb') {
                $tablesCount = count(DB::select('SHOW TABLES'));
                $this->dumpMysqlDatabase($dbConfig, $rawSqlPath);
            } elseif ($driver === 'sqlite') {
                $dbPath = $dbConfig['database'] ?? '';
                if ($dbPath && $dbPath !== ':memory:' && File::exists($dbPath)) {
                    File::copy($dbPath, $rawSqlPath);
                } else {
                    File::put($rawSqlPath, "-- SQLite in-memory snapshot at " . now()->toIso8601String() . "\n");
                }
                $tablesCount = count(DB::select("SELECT name FROM sqlite_master WHERE type='table'"));
            } else {
                throw new RuntimeException("Driver database '{$driver}' belum didukung untuk backup otomatis.");
            }

            $gzPath = $dir . DIRECTORY_SEPARATOR . "{$baseName}.sql.gz";
            $this->compressFileGzip($rawSqlPath, $gzPath);
            File::delete($rawSqlPath);

            if ($encrypt) {
                $this->encryptFileAes256($gzPath, $finalPath);
                File::delete($gzPath);
            }

            $sizeBytes = File::size($finalPath);
            $checksum = hash_file('sha256', $finalPath);

            $id = DB::table('platform_backups')->insertGetId([
                'filename' => $finalFilename,
                'disk' => 'local',
                'path' => $finalPath,
                'type' => in_array($type, ['manual', 'scheduled', 'pre_restore'], true) ? $type : 'manual',
                'status' => 'completed',
                'size_bytes' => $sizeBytes,
                'checksum_sha256' => $checksum,
                'is_encrypted' => $encrypt,
                'tables_count' => $tablesCount,
                'notes' => $notes ? mb_substr($notes, 0, 255) : null,
                'created_by' => $userId,
                'verified_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->pruneExpiredBackups((int) $config['retention_days']);

            return DB::table('platform_backups')->where('id', $id)->first();
        } catch (\Throwable $e) {
            if (File::exists($rawSqlPath)) {
                File::delete($rawSqlPath);
            }

            $id = DB::table('platform_backups')->insertGetId([
                'filename' => $finalFilename,
                'disk' => 'local',
                'path' => $finalPath,
                'type' => in_array($type, ['manual', 'scheduled', 'pre_restore'], true) ? $type : 'manual',
                'status' => 'failed',
                'size_bytes' => 0,
                'checksum_sha256' => null,
                'is_encrypted' => $encrypt,
                'tables_count' => $tablesCount,
                'notes' => $notes ? mb_substr($notes, 0, 255) : null,
                'error_message' => mb_substr($e->getMessage(), 0, 1000),
                'created_by' => $userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            throw new RuntimeException('Gagal membuat backup database: ' . $e->getMessage(), 0, $e);
        }
    }

    public function verifyBackup(int $id): array
    {
        $record = DB::table('platform_backups')->where('id', $id)->first();
        if (!$record) {
            throw new RuntimeException('Data backup tidak ditemukan.');
        }

        if ($record->status !== 'completed' || !File::exists($record->path)) {
            return [
                'id' => $record->id,
                'filename' => $record->filename,
                'valid' => false,
                'reason' => 'File backup tidak ditemukan di penyimpanan server.',
                'expected_checksum' => $record->checksum_sha256,
                'actual_checksum' => null,
            ];
        }

        $actualChecksum = hash_file('sha256', $record->path);
        $isValid = hash_equals((string) $record->checksum_sha256, (string) $actualChecksum);

        if ($isValid) {
            DB::table('platform_backups')->where('id', $id)->update([
                'verified_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return [
            'id' => $record->id,
            'filename' => $record->filename,
            'valid' => $isValid,
            'reason' => $isValid ? 'Integritas SHA-256 terverifikasi utuh.' : 'Checksum tidak cocok! File kemungkinan rusak atau dimodifikasi.',
            'expected_checksum' => $record->checksum_sha256,
            'actual_checksum' => $actualChecksum,
            'size_bytes' => File::size($record->path),
        ];
    }

    public function deleteBackup(int $id): ?object
    {
        $record = DB::table('platform_backups')->where('id', $id)->first();
        if (!$record) {
            return null;
        }

        if ($record->path && File::exists($record->path)) {
            File::delete($record->path);
        }

        DB::table('platform_backups')->where('id', $id)->delete();

        return $record;
    }

    public function pruneExpiredBackups(int $retentionDays): int
    {
        $cutoff = now()->subDays(max(1, $retentionDays));

        // Selalu pertahankan minimal 3 backup terakhir yang berhasil
        $keepIds = DB::table('platform_backups')
            ->where('status', 'completed')
            ->orderByDesc('created_at')
            ->limit(3)
            ->pluck('id')
            ->all();

        $expired = DB::table('platform_backups')
            ->where('created_at', '<', $cutoff)
            ->whereNotIn('id', $keepIds)
            ->get();

        $deletedCount = 0;
        foreach ($expired as $item) {
            if ($item->path && File::exists($item->path)) {
                File::delete($item->path);
            }
            DB::table('platform_backups')->where('id', $item->id)->delete();
            $deletedCount++;
        }

        return $deletedCount;
    }

    private function dumpMysqlDatabase(array $dbConfig, string $outputPath): void
    {
        $mysqldump = $this->resolveMysqldumpBinary();
        $host = $dbConfig['host'] ?? '127.0.0.1';
        $port = (string) ($dbConfig['port'] ?? '3306');
        $database = $dbConfig['database'] ?? '';
        $username = $dbConfig['username'] ?? 'root';
        $password = (string) ($dbConfig['password'] ?? '');

        if ($database === '') {
            throw new RuntimeException('Nama database belum dikonfigurasi.');
        }

        // Gunakan defaults-extra-file sementara agar password tidak terekspos di argumen CLI
        $cnfPath = tempnam(sys_get_temp_dir(), 'sp_my_');
        if ($cnfPath === false) {
            throw new RuntimeException('Gagal membuat file konfigurasi sementara mysqldump.');
        }

        $escapedPassword = str_replace(['\\', '"'], ['\\\\', '\\"'], $password);
        $cnfContent = "[client]\n"
            . "host={$host}\n"
            . "port={$port}\n"
            . "user={$username}\n"
            . "password=\"{$escapedPassword}\"\n";

        file_put_contents($cnfPath, $cnfContent);
        @chmod($cnfPath, 0600);

        try {
            $cmd = sprintf(
                '%s --defaults-extra-file=%s --single-transaction --routines --triggers --quick --result-file=%s %s',
                escapeshellarg($mysqldump),
                escapeshellarg($cnfPath),
                escapeshellarg($outputPath),
                escapeshellarg($database)
            );

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $process = proc_open($cmd, $descriptors, $pipes);
            if (!is_resource($process)) {
                throw new RuntimeException('Tidak dapat menjalankan proses mysqldump.');
            }

            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            $exitCode = proc_close($process);
            if ($exitCode !== 0 || !File::exists($outputPath) || File::size($outputPath) === 0) {
                throw new RuntimeException(trim($stderr ?: $stdout ?: "mysqldump keluar dengan kode {$exitCode}"));
            }
        } finally {
            if (file_exists($cnfPath)) {
                @unlink($cnfPath);
            }
        }
    }

    private function resolveMysqldumpBinary(): string
    {
        $configured = env('MYSQLDUMP_PATH');
        if ($configured && file_exists($configured)) {
            return $configured;
        }

        $laragonBins = glob('C:\\laragon\\bin\\mysql\\*\\bin\\mysqldump.exe') ?: [];
        if (!empty($laragonBins)) {
            return $laragonBins[0];
        }

        return 'mysqldump';
    }

    private function compressFileGzip(string $sourcePath, string $destPath): void
    {
        $in = fopen($sourcePath, 'rb');
        $out = gzopen($destPath, 'wb6');
        if (!$in || !$out) {
            if ($in) {
                fclose($in);
            }
            if ($out) {
                gzclose($out);
            }
            throw new RuntimeException('Gagal mengompresi file backup ke format GZIP.');
        }

        while (!feof($in)) {
            gzwrite($out, (string) fread($in, 1024 * 512));
        }

        fclose($in);
        gzclose($out);
    }

    private function encryptFileAes256(string $sourcePath, string $destPath): void
    {
        $rawKey = (string) config('app.key');
        if (str_starts_with($rawKey, 'base64:')) {
            $key = base64_decode(substr($rawKey, 7), true) ?: hash('sha256', $rawKey, true);
        } else {
            $key = hash('sha256', $rawKey, true);
        }

        $iv = random_bytes(16);
        $plaintext = (string) File::get($sourcePath);
        $ciphertext = openssl_encrypt($plaintext, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        if ($ciphertext === false) {
            throw new RuntimeException('Gagal mengenkripsi file backup (AES-256-CBC).');
        }

        $hmac = hash_hmac('sha256', $iv . $ciphertext, $key, true);
        File::put($destPath, $iv . $hmac . $ciphertext);
    }
}
