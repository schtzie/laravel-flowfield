<?php

namespace Schtzie\FlowField\Benchmarks\Support;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Schtzie\FlowField\Support\FlowFieldCache;

class Metrics
{
    /**
     * @return array{wall_ns: int, user_us: int, sys_us: int, mem_bytes: int, peak_bytes: int}
     */
    public static function start(): array
    {
        $ru = getrusage();

        return [
            'wall_ns' => hrtime(true),
            'user_us' => ($ru['ru_utime.tv_sec'] * 1_000_000) + $ru['ru_utime.tv_usec'],
            'sys_us' => ($ru['ru_stime.tv_sec'] * 1_000_000) + $ru['ru_stime.tv_usec'],
            'mem_bytes' => memory_get_usage(true),
            'peak_bytes' => memory_get_peak_usage(true),
        ];
    }

    /**
     * @param  array{wall_ns: int, user_us: int, sys_us: int, mem_bytes: int, peak_bytes: int}  $start
     * @param  int  $ops
     * @return array<string, int|float>
     */
    public static function stop(array $start, int $ops = 1): array
    {
        $wallNs = hrtime(true) - $start['wall_ns'];
        $ru = getrusage();
        $userUs = (($ru['ru_utime.tv_sec'] * 1_000_000) + $ru['ru_utime.tv_usec']) - $start['user_us'];
        $sysUs = (($ru['ru_stime.tv_sec'] * 1_000_000) + $ru['ru_stime.tv_usec']) - $start['sys_us'];
        $memAfter = memory_get_usage(true);
        $peakAfter = memory_get_peak_usage(true);
        $wallMs = $wallNs / 1_000_000;

        return [
            'ops' => $ops,
            'wall_ms' => round($wallMs, 3),
            'user_cpu_ms' => round($userUs / 1000, 3),
            'sys_cpu_ms' => round($sysUs / 1000, 3),
            'ops_per_sec' => $wallMs > 0 ? round($ops / ($wallMs / 1000), 2) : 0.0,
            'mem_before_bytes' => $start['mem_bytes'],
            'mem_after_bytes' => $memAfter,
            'mem_delta_bytes' => $memAfter - $start['mem_bytes'],
            'mem_peak_bytes' => $peakAfter,
        ];
    }

    /**
     * @param  array<int, float>  $samplesMs
     * @return array{p50_ms: float, p95_ms: float, p99_ms: float, min_ms: float, max_ms: float}
     */
    public static function percentiles(array $samplesMs): array
    {
        if (empty($samplesMs)) {
            return ['p50_ms' => 0.0, 'p95_ms' => 0.0, 'p99_ms' => 0.0, 'min_ms' => 0.0, 'max_ms' => 0.0];
        }

        sort($samplesMs);
        $n = count($samplesMs);
        $pick = static function (float $p) use ($samplesMs, $n): float {
            $idx = (int) min($n - 1, max(0, ceil(($p / 100) * $n) - 1));

            return round($samplesMs[$idx], 4);
        };

        return [
            'p50_ms' => $pick(50),
            'p95_ms' => $pick(95),
            'p99_ms' => $pick(99),
            'min_ms' => round($samplesMs[0], 4),
            'max_ms' => round($samplesMs[$n - 1], 4),
        ];
    }

    /**
     * @return array{query_count: int, total_sql_ms: float, max_query_ms: float}
     */
    public static function queryLogSummary(string $connection = 'bench'): array
    {
        $log = DB::connection($connection)->getQueryLog();
        $total = 0.0;
        $max = 0.0;

        foreach ($log as $entry) {
            $t = (float) ($entry['time'] ?? 0);
            $total += $t;
            if ($t > $max) {
                $max = $t;
            }
        }

        return [
            'query_count' => count($log),
            'total_sql_ms' => round($total, 3),
            'max_query_ms' => round($max, 3),
        ];
    }

    /**
     * @return array{bytes: int, files: int}
     */
    public static function dirStats(string $path): array
    {
        if (! is_dir($path)) {
            return ['bytes' => 0, 'files' => 0];
        }

        $bytes = 0;
        $files = 0;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($it as $file) {
            if ($file->isFile()) {
                $bytes += $file->getSize();
                $files++;
            }
        }

        return ['bytes' => $bytes, 'files' => $files];
    }

    public static function removeDir(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($it as $item) {
            if ($item->isDir()) {
                @rmdir($item->getRealPath());
            } else {
                @unlink($item->getRealPath());
            }
        }

        @rmdir($path);
    }

    public static function l1Count(): int
    {
        $prop = new \ReflectionProperty(FlowFieldCache::class, 'l1Cache');

        return count($prop->getValue());
    }

    /**
     * @return array<string, mixed>
     */
    public static function environment(): array
    {
        $opcache = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
        $cpuCores = trim((string) @shell_exec('sysctl -n hw.ncpu 2>/dev/null || nproc 2>/dev/null'));
        $ramBytes = trim((string) @shell_exec('sysctl -n hw.memsize 2>/dev/null'));
        if ($ramBytes === '' && is_readable('/proc/meminfo')) {
            $memInfo = (string) file_get_contents('/proc/meminfo');
            if (preg_match('/MemTotal:\s+(\d+)\s+kB/i', $memInfo, $m)) {
                $ramBytes = (string) ((int) $m[1] * 1024);
            }
        }

        return [
            'php_version' => PHP_VERSION,
            'os' => PHP_OS_FAMILY.' ('.php_uname('s').' '.php_uname('r').')',
            'arch' => php_uname('m'),
            'cpu_cores' => $cpuCores !== '' ? (int) $cpuCores : 'not measured',
            'ram_bytes' => $ramBytes !== '' ? (int) $ramBytes : 'not measured',
            'laravel_version' => Application::VERSION,
            'sqlite_version' => \SQLite3::version()['versionString'],
            'opcache_enabled' => is_array($opcache) ? (bool) ($opcache['opcache_enabled'] ?? false) : false,
            'opcache_enable_cli' => (bool) ini_get('opcache.enable_cli'),
            'memory_limit' => (string) ini_get('memory_limit'),
        ];
    }
}
