<?php

declare(strict_types=1);

namespace Schtzie\FlowField\Benchmarks\Support;

use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use PDO;

class BenchDriver
{
    /**
     * Canonical dataset profile persisted in benchmarks/datasets/ and reused across runs.
     */
    public const SEED_PROFILE = '20m';

    /**
     * Schema version hashed into the cached seed manifest so layout changes trigger a rebuild.
     */
    private const SEED_SCHEMA_VERSION = 'v1';

    /**
     * @return array<string, int>
     */
    public static function seedCounts(): array
    {
        return [
            'orgs' => 200,
            'customers' => 5_000,
            'orders' => 200_000,
            'lines' => 10_000_000,
            'items' => 1_000,
            'movements' => 5_000_000,
            'posts' => 5_000,
            'videos' => 5_000,
            'comments' => 3_000_000,
            'tags' => 500,
            'pivots_per_cust' => 5,
            'projects' => 5_000,
            'tasks' => 1_800_000,
            'cycle' => 20,
            'line_chunk' => 1_000_000,
            'move_chunk' => 1_000_000,
            'comment_chunk' => 1_000_000,
            'task_chunk' => 900_000,
        ];
    }

    /**
     * @param  array<string, int>  $counts
     */
    public static function seedSchemaHash(array $counts): string
    {
        return hash('sha256', self::SEED_SCHEMA_VERSION.':'.json_encode($counts));
    }

    /**
     * @param  array<string, mixed>  $opts
     * @return array<string, mixed>
     */
    public static function resolveConfig(array $opts): array
    {
        $driver = strtolower((string) ($opts['driver'] ?? 'sqlite'));
        $scale = strtolower((string) ($opts['scale'] ?? 'medium'));

        $workloads = [
            'small' => [
                'read_customers' => 25,
                'order_limit' => 10,
                'unindexed_limit' => 5,
                'with_flow_fields_limits' => [5, 10, 25],
                'ext_batch_customers' => 25,
                'bulk_writes' => 20,
                'sql_record_customers' => 5,
                'fail_open_reads' => 5,
            ],
            'medium' => [
                'read_customers' => 100,
                'order_limit' => 20,
                'unindexed_limit' => 10,
                'with_flow_fields_limits' => [10, 50, 100],
                'ext_batch_customers' => 100,
                'bulk_writes' => 100,
                'sql_record_customers' => 20,
                'fail_open_reads' => 20,
            ],
            '20m' => [
                'read_customers' => 250,
                'order_limit' => 50,
                'unindexed_limit' => 5,
                'with_flow_fields_limits' => [25, 100, 250],
                'ext_batch_customers' => 250,
                'bulk_writes' => 250,
                'sql_record_customers' => 50,
                'fail_open_reads' => 50,
            ],
        ];

        if (! isset($workloads[$scale])) {
            throw new InvalidArgumentException("Unsupported --scale '{$scale}'. Use: small, medium, or 20m.");
        }

        if (! in_array($driver, ['sqlite', 'mariadb', 'pgsql'], true)) {
            throw new InvalidArgumentException("Unsupported --driver '{$driver}'. Use: sqlite, mariadb, or pgsql.");
        }

        $seedCounts = self::seedCounts();
        $inContainer = file_exists('/.dockerenv') || file_exists('/run/.containerenv') || PHP_OS_FAMILY === 'Linux';
        $defaultMariaHost = $inContainer ? 'lerd-mariadb-12-3' : '127.0.0.1';
        $defaultMariaPort = $inContainer ? 3306 : 3307;
        $defaultPgsqlHost = $inContainer ? 'lerd-postgres-18' : '127.0.0.1';
        $defaultPgsqlPort = $inContainer ? 5432 : 5434;
        $defaultRedisHost = $inContainer ? 'lerd-redis' : '127.0.0.1';
        $defaultRedisPort = $inContainer ? 6379 : 6380;

        $seedDir = rtrim((string) ($opts['seed-dir'] ?? dirname(__DIR__).'/datasets'), '/');
        $database = (string) ($opts['seed-db'] ?? $opts['database'] ?? getenv('BENCH_SEED_DB_NAME') ?: getenv('BENCH_DB_NAME') ?: 'flowfield_bench_seed_20m');
        $freshSeed = array_key_exists('fresh-seed', $opts);
        $keepDb = true;
        $redisPassEnv = getenv('BENCH_REDIS_PASS');
        $redisPassword = $opts['redis-password'] ?? ($redisPassEnv !== false && $redisPassEnv !== '' ? $redisPassEnv : null);
        $redis = [
            'enabled' => ! array_key_exists('no-redis', $opts),
            'host' => (string) ($opts['redis-host'] ?? getenv('BENCH_REDIS_HOST') ?: $defaultRedisHost),
            'port' => (int) ($opts['redis-port'] ?? getenv('BENCH_REDIS_PORT') ?: $defaultRedisPort),
            'database' => (int) ($opts['redis-db'] ?? getenv('BENCH_REDIS_DB') ?: 15),
            'password' => $redisPassword !== null && $redisPassword !== '' ? (string) $redisPassword : null,
        ];
        $concurrencyRaw = $opts['concurrency'] ?? getenv('BENCH_CONCURRENCY');
        if ($concurrencyRaw === false || $concurrencyRaw === null || $concurrencyRaw === '') {
            $concurrency = 1;
        } elseif (! is_numeric($concurrencyRaw) || (string) (int) $concurrencyRaw !== trim((string) $concurrencyRaw) || (int) $concurrencyRaw < 1) {
            throw new InvalidArgumentException("Invalid --concurrency '{$concurrencyRaw}'. Expected an integer >= 1.");
        } else {
            $concurrency = (int) $concurrencyRaw;
        }

        $base = match ($driver) {
            'sqlite' => [
                'driver' => 'sqlite',
                'laravel_driver' => 'sqlite',
                'scale_name' => $scale,
                'seed_profile' => self::SEED_PROFILE,
                'scale' => $seedCounts,
                'workload' => $workloads[$scale],
                'seed_dir' => $seedDir,
                'fresh_seed' => $freshSeed,
                'host' => null,
                'port' => null,
                'database' => null,
                'username' => null,
                'password' => null,
                'keep_db' => $keepDb,
            ],
            'mariadb' => [
                'driver' => 'mariadb',
                'laravel_driver' => 'mysql',
                'scale_name' => $scale,
                'seed_profile' => self::SEED_PROFILE,
                'scale' => $seedCounts,
                'workload' => $workloads[$scale],
                'seed_dir' => $seedDir,
                'fresh_seed' => $freshSeed,
                'host' => (string) ($opts['host'] ?? getenv('BENCH_DB_HOST') ?: $defaultMariaHost),
                'port' => (int) ($opts['port'] ?? getenv('BENCH_DB_PORT') ?: $defaultMariaPort),
                'database' => $database,
                'username' => (string) ($opts['username'] ?? getenv('BENCH_DB_USER') ?: 'root'),
                'password' => (string) ($opts['password'] ?? getenv('BENCH_DB_PASS') ?: 'lerd'),
                'keep_db' => $keepDb,
            ],
            'pgsql' => [
                'driver' => 'pgsql',
                'laravel_driver' => 'pgsql',
                'scale_name' => $scale,
                'seed_profile' => self::SEED_PROFILE,
                'scale' => $seedCounts,
                'workload' => $workloads[$scale],
                'seed_dir' => $seedDir,
                'fresh_seed' => $freshSeed,
                'host' => (string) ($opts['host'] ?? getenv('BENCH_DB_HOST') ?: $defaultPgsqlHost),
                'port' => (int) ($opts['port'] ?? getenv('BENCH_DB_PORT') ?: $defaultPgsqlPort),
                'database' => $database,
                'username' => (string) ($opts['username'] ?? getenv('BENCH_DB_USER') ?: 'postgres'),
                'password' => (string) ($opts['password'] ?? getenv('BENCH_DB_PASS') ?: 'lerd'),
                'keep_db' => $keepDb,
            ],
        };

        $base['redis'] = $redis;
        $base['concurrency'] = $concurrency;
        $dynamodbEndpoint = (string) ($opts['dynamodb-endpoint'] ?? getenv('BENCH_DYNAMODB_ENDPOINT') ?: '');
        $base['dynamodb'] = [
            'enabled' => ! array_key_exists('no-dynamodb', $opts) && $dynamodbEndpoint !== '',
            'endpoint' => $dynamodbEndpoint,
            'table' => (string) ($opts['dynamodb-table'] ?? getenv('BENCH_DYNAMODB_TABLE') ?: 'flowfield_bench_cache'),
            'region' => (string) ($opts['dynamodb-region'] ?? getenv('BENCH_DYNAMODB_REGION') ?: 'us-east-1'),
            'key' => (string) ($opts['dynamodb-key'] ?? getenv('BENCH_DYNAMODB_KEY') ?: 'FLOWFIELDLOCAL'),
            'secret' => (string) ($opts['dynamodb-secret'] ?? getenv('BENCH_DYNAMODB_SECRET') ?: 'FLOWFIELDSECRET'),
        ];
        $mongodbDsn = (string) ($opts['mongodb-dsn'] ?? getenv('BENCH_MONGODB_DSN') ?: '');
        $base['mongodb'] = [
            'enabled' => ! array_key_exists('no-mongodb', $opts) && $mongodbDsn !== '',
            'dsn' => $mongodbDsn,
            'database' => (string) ($opts['mongodb-database'] ?? getenv('BENCH_MONGODB_DATABASE') ?: 'flowfield_bench_cache'),
            'collection' => (string) ($opts['mongodb-collection'] ?? getenv('BENCH_MONGODB_COLLECTION') ?: 'cache'),
        ];

        return $base;
    }

    /**
     * @param  array<string, mixed>  $cfg
     */
    public static function seedSqlitePath(array $cfg): string
    {
        return $cfg['seed_dir'].'/seed-'.self::SEED_PROFILE.'.sqlite';
    }

    /**
     * @param  array<string, mixed>  $cfg
     */
    public static function seedManifestPath(array $cfg): string
    {
        return $cfg['seed_dir'].'/seed-'.self::SEED_PROFILE.'-'.$cfg['driver'].'.json';
    }

    /**
     * @param  array<string, mixed>  $cfg
     */
    public static function databaseExists(array $cfg): bool
    {
        if ($cfg['driver'] === 'sqlite') {
            $path = self::seedSqlitePath($cfg);

            return is_file($path) && (filesize($path) ?: 0) > 0;
        }

        $dbName = (string) $cfg['database'];

        if ($cfg['driver'] === 'mariadb') {
            $pdo = new PDO(
                "mysql:host={$cfg['host']};port={$cfg['port']};charset=utf8mb4",
                (string) $cfg['username'],
                (string) $cfg['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            $stmt = $pdo->prepare('SELECT SCHEMA_NAME FROM information_schema.schemata WHERE schema_name = ?');
            $stmt->execute([$dbName]);

            return $stmt->fetchColumn() !== false;
        }

        $pdo = new PDO(
            "pgsql:host={$cfg['host']};port={$cfg['port']};dbname=postgres",
            (string) $cfg['username'],
            (string) $cfg['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $stmt = $pdo->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
        $stmt->execute([$dbName]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @return array<string, mixed>|null
     */
    public static function loadValidManifest(array $cfg): ?array
    {
        if ($cfg['fresh_seed'] ?? false) {
            return null;
        }

        $manifestPath = self::seedManifestPath($cfg);
        if (! is_file($manifestPath)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($manifestPath), true);
        if (! is_array($data)) {
            return null;
        }

        if (($data['schema_hash'] ?? '') !== self::seedSchemaHash($cfg['scale'])) {
            return null;
        }

        if ($cfg['driver'] !== 'sqlite' && ($data['database'] ?? '') !== $cfg['database']) {
            return null;
        }

        if (! self::databaseExists($cfg)) {
            return null;
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $sc
     */
    public static function expectedTotalRows(array $sc): int
    {
        return (int) $sc['orgs'] + (int) $sc['customers'] + (int) $sc['orders']
            + (int) $sc['lines'] + (int) $sc['items'] + (int) $sc['movements']
            + (int) $sc['posts'] + (int) $sc['videos'] + (int) $sc['comments']
            + (int) $sc['tags'] + ((int) $sc['customers'] * (int) $sc['pivots_per_cust'])
            + (int) $sc['projects'] + (int) $sc['tasks'] + (int) $sc['cycle'];
    }

    /**
     * @param  array<string, mixed>  $cfg
     */
    public static function prepareDatabase(array $cfg): void
    {
        if ($cfg['driver'] === 'sqlite') {
            return;
        }

        $dbName = preg_replace('/[^A-Za-z0-9_]/', '', (string) $cfg['database']);
        if ($dbName === '' || $dbName !== $cfg['database']) {
            throw new InvalidArgumentException("Invalid database name: {$cfg['database']}");
        }

        if ($cfg['driver'] === 'mariadb') {
            $pdo = new PDO(
                "mysql:host={$cfg['host']};port={$cfg['port']};charset=utf8mb4",
                (string) $cfg['username'],
                (string) $cfg['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            $pdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
            $pdo->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

            return;
        }

        $pdo = new PDO(
            "pgsql:host={$cfg['host']};port={$cfg['port']};dbname=postgres",
            (string) $cfg['username'],
            (string) $cfg['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $pdo->exec("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '{$dbName}' AND pid <> pg_backend_pid()");
        $pdo->exec("DROP DATABASE IF EXISTS \"{$dbName}\"");
        $pdo->exec("CREATE DATABASE \"{$dbName}\"");
    }

    /**
     * @param  array<string, mixed>  $cfg
     */
    public static function dropDatabase(array $cfg): void
    {
        if ($cfg['driver'] === 'sqlite' || $cfg['keep_db']) {
            return;
        }

        $dbName = (string) $cfg['database'];

        if ($cfg['driver'] === 'mariadb') {
            $pdo = new PDO(
                "mysql:host={$cfg['host']};port={$cfg['port']};charset=utf8mb4",
                (string) $cfg['username'],
                (string) $cfg['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            $pdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");

            return;
        }

        $pdo = new PDO(
            "pgsql:host={$cfg['host']};port={$cfg['port']};dbname=postgres",
            (string) $cfg['username'],
            (string) $cfg['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $pdo->exec("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '{$dbName}' AND pid <> pg_backend_pid()");
        $pdo->exec("DROP DATABASE IF EXISTS \"{$dbName}\"");
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @return array<string, mixed>
     */
    public static function laravelConnectionConfig(array $cfg, string $sqlitePath): array
    {
        return match ($cfg['driver']) {
            'sqlite' => [
                'driver' => 'sqlite',
                'database' => $sqlitePath,
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'mariadb' => [
                'driver' => 'mysql',
                'host' => $cfg['host'],
                'port' => $cfg['port'],
                'database' => $cfg['database'],
                'username' => $cfg['username'],
                'password' => $cfg['password'],
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
                'engine' => 'InnoDB',
            ],
            'pgsql' => [
                'driver' => 'pgsql',
                'host' => $cfg['host'],
                'port' => $cfg['port'],
                'database' => $cfg['database'],
                'username' => $cfg['username'],
                'password' => $cfg['password'],
                'charset' => 'utf8',
                'prefix' => '',
                'schema' => 'public',
                'sslmode' => 'prefer',
            ],
        };
    }

    public static function serverVersion(ConnectionInterface $db, string $driver): string
    {
        return match ($driver) {
            'sqlite' => \SQLite3::version()['versionString'],
            'mariadb' => (string) ($db->selectOne('SELECT VERSION() AS v')->v ?? 'unknown'),
            'pgsql' => (string) ($db->selectOne('SHOW server_version')->server_version ?? 'unknown'),
        };
    }

    public static function databaseSizeBytes(ConnectionInterface $db, array $cfg, string $sqlitePath): int
    {
        return match ($cfg['driver']) {
            'sqlite' => filesize($sqlitePath) ?: 0,
            'mariadb' => (int) ($db->selectOne(
                'SELECT COALESCE(SUM(data_length + index_length), 0) AS bytes FROM information_schema.tables WHERE table_schema = ?',
                [$cfg['database']]
            )->bytes ?? 0),
            'pgsql' => (int) ($db->selectOne('SELECT pg_database_size(current_database()) AS bytes')->bytes ?? 0),
        };
    }

    /**
     * @param  array<int, mixed>  $bindings
     * @return array<int, string>
     */
    public static function explain(ConnectionInterface $db, string $driver, string $sql, array $bindings): array
    {
        if ($driver === 'sqlite') {
            $rows = $db->select('EXPLAIN QUERY PLAN '.$sql, $bindings);

            return array_map(static fn ($r): string => (string) ($r->detail ?? json_encode($r)), $rows);
        }

        if ($driver === 'pgsql') {
            $rows = $db->select('EXPLAIN '.$sql, $bindings);

            return array_map(static fn ($r): string => (string) ($r->{'QUERY PLAN'} ?? json_encode($r)), $rows);
        }

        $rows = $db->select('EXPLAIN '.$sql, $bindings);

        return array_map(static fn ($r): string => json_encode($r, JSON_UNESCAPED_SLASHES), $rows);
    }

    public static function prepareBulkSeed(ConnectionInterface $db, string $driver): void
    {
        if ($driver === 'sqlite') {
            $db->statement('PRAGMA journal_mode = MEMORY');
            $db->statement('PRAGMA synchronous = OFF');
            $db->statement('PRAGMA locking_mode = EXCLUSIVE');
            $db->statement('PRAGMA temp_store = MEMORY');
            $db->statement('PRAGMA cache_size = -256000');
        } elseif ($driver === 'mariadb') {
            $db->statement('SET SESSION max_recursive_iterations = 1000005');
            $db->statement('SET SESSION foreign_key_checks = 0');
            $db->statement('SET SESSION unique_checks = 0');
        } elseif ($driver === 'pgsql') {
            $db->statement('SET synchronous_commit = OFF');
        }
    }

    public static function finishBulkSeed(ConnectionInterface $db, string $driver): void
    {
        if ($driver === 'sqlite') {
            $db->statement('PRAGMA locking_mode = NORMAL');
            $db->statement('PRAGMA journal_mode = WAL');
            $db->statement('PRAGMA synchronous = NORMAL');
        } elseif ($driver === 'mariadb') {
            $db->statement('SET SESSION foreign_key_checks = 1');
            $db->statement('SET SESSION unique_checks = 1');
        } elseif ($driver === 'pgsql') {
            $db->statement('SET synchronous_commit = ON');
            foreach ([
                'bench_orgs', 'bench_customers', 'bench_orders', 'bench_lines',
                'bench_items', 'bench_stock_movements', 'bench_posts', 'bench_videos',
                'bench_comments', 'bench_tags', 'bench_projects', 'bench_tasks', 'bench_cycle_nodes',
            ] as $tbl) {
                $db->statement("SELECT setval(pg_get_serial_sequence('{$tbl}', 'id'), COALESCE((SELECT MAX(id) FROM {$tbl}), 1), true)");
            }
        }
    }

    public static function analyzeTables(ConnectionInterface $db, string $driver): void
    {
        if ($driver === 'sqlite' || $driver === 'pgsql') {
            $db->statement('ANALYZE');

            return;
        }

        $tables = [
            'bench_orgs', 'bench_customers', 'bench_orders', 'bench_lines',
            'bench_items', 'bench_stock_movements', 'bench_posts', 'bench_videos',
            'bench_comments', 'bench_tags', 'bench_customer_tag', 'bench_projects',
            'bench_tasks', 'bench_cycle_nodes',
        ];
        $db->statement('ANALYZE TABLE '.implode(', ', $tables));
    }

    public static function seedDataset(ConnectionInterface $db, string $driver, array $sc, string $now): void
    {
        $chunked = static function (string $label, int $total, int $chunkSize, callable $fn) use ($db): void {
            $t0 = hrtime(true);
            for ($start = 1; $start <= $total; $start += $chunkSize) {
                $end = min($total, $start + $chunkSize - 1);
                $fn($db, $start, $end);
            }
            $ms = round((hrtime(true) - $t0) / 1_000_000, 1);
            echo "[seed] {$label}: ".number_format($total)." rows ({$ms} ms)\n";
        };

        $seqFrom = static fn (int $s, int $e): string => match ($driver) {
            'pgsql' => "generate_series({$s}, {$e}) AS g(i)",
            default => "(WITH RECURSIVE seq(i) AS (SELECT {$s} UNION ALL SELECT i + 1 FROM seq WHERE i < {$e}) SELECT i FROM seq) AS g",
        };

        $concat = static fn (string $a, string $b): string => $driver === 'mariadb' ? "CONCAT({$a}, {$b})" : "{$a} || {$b}";
        $pad = static fn (string $expr, int $width): string => match ($driver) {
            'sqlite' => "printf('%0{$width}d', {$expr})",
            'mariadb' => "LPAD({$expr}, {$width}, '0')",
            'pgsql' => "LPAD({$expr}::text, {$width}, '0')",
        };

        $orgs = (int) $sc['orgs'];
        $custs = (int) $sc['customers'];
        $orders = (int) $sc['orders'];
        $lines = (int) $sc['lines'];
        $items = (int) $sc['items'];
        $moves = (int) $sc['movements'];
        $posts = (int) $sc['posts'];
        $videos = (int) $sc['videos'];
        $comments = (int) $sc['comments'];
        $tags = (int) $sc['tags'];
        $pivPerCust = (int) $sc['pivots_per_cust'];
        $projects = (int) $sc['projects'];
        $tasks = (int) $sc['tasks'];
        $cycle = (int) $sc['cycle'];

        $db->transaction(function () use (
            $db, $driver, $now, $sc, $chunked, $seqFrom, $concat, $pad,
            $orgs, $custs, $orders, $lines, $items, $moves, $posts, $videos,
            $comments, $tags, $pivPerCust, $projects, $tasks, $cycle
        ): void {
            $chunked('bench_orgs', $orgs, $orgs, static function ($db, int $s, int $e) use ($now, $seqFrom, $concat): void {
                $db->statement("INSERT INTO bench_orgs (id, name, created_at, updated_at) SELECT i, {$concat("'Org '", 'i')}, '{$now}', '{$now}' FROM {$seqFrom($s, $e)}");
            });

            $chunked('bench_customers', $custs, $custs, static function ($db, int $s, int $e) use ($now, $seqFrom, $concat, $orgs): void {
                $db->statement("
                    INSERT INTO bench_customers (id, org_id, referred_by_id, name, created_at, updated_at)
                    SELECT i, ((i - 1) % {$orgs}) + 1, CASE WHEN i > {$orgs} THEN ((i - 1) % {$orgs}) + 1 ELSE NULL END, {$concat("'Customer '", 'i')}, '{$now}', '{$now}'
                    FROM {$seqFrom($s, $e)}
                ");
            });

            $chunked('bench_orders', $orders, $orders, static function ($db, int $s, int $e) use ($now, $seqFrom, $concat, $pad, $custs): void {
                $db->statement("
                    INSERT INTO bench_orders (id, customer_id, order_no, created_at, updated_at)
                    SELECT i, ((i - 1) % {$custs}) + 1, {$concat("'ORD-'", $pad('i', 7))}, '{$now}', '{$now}'
                    FROM {$seqFrom($s, $e)}
                ");
            });

            $chunked('bench_lines', $lines, (int) $sc['line_chunk'], static function ($db, int $s, int $e) use ($driver, $now, $seqFrom, $concat, $pad, $orders, $custs): void {
                $refInv = $concat("'INV-'", $pad('i', 8));
                $refGen = $concat("'REF-'", $pad('i', 8));
                $note = $concat("'n'", 'i');
                $tsVal = $driver === 'pgsql' ? "'{$now}'::timestamp" : "'{$now}'";
                $nullTs = $driver === 'pgsql' ? 'NULL::timestamp' : 'NULL';
                $db->statement("
                    INSERT INTO bench_lines (id, order_id, customer_id, type, reference, amount, voided_at, notes, created_at, updated_at, deleted_at)
                    SELECT
                        i,
                        ((i - 1) % {$orders}) + 1,
                        (((i - 1) % {$orders}) % {$custs}) + 1,
                        CASE i % 4 WHEN 0 THEN 'invoice' WHEN 1 THEN 'credit' WHEN 2 THEN 'payment' ELSE 'fee' END,
                        CASE i % 4 WHEN 0 THEN {$refInv} ELSE {$refGen} END,
                        CASE i % 4
                            WHEN 0 THEN 25 + ((i * 37) % 1476)
                            WHEN 1 THEN -(10 + ((i * 29) % 391))
                            WHEN 2 THEN -(50 + ((i * 41) % 851))
                            ELSE 5 + ((i * 17) % 116)
                        END,
                        CASE WHEN i % 15 = 0 THEN {$tsVal} ELSE {$nullTs} END,
                        {$note},
                        {$tsVal},
                        {$tsVal},
                        {$nullTs}
                    FROM {$seqFrom($s, $e)}
                ");
            });

            $chunked('bench_items', $items, $items, static function ($db, int $s, int $e) use ($now, $seqFrom, $concat, $pad): void {
                $db->statement("
                    INSERT INTO bench_items (id, sku, name, created_at, updated_at)
                    SELECT i, {$concat("'SKU-'", $pad('i', 5))}, {$concat("'Item '", 'i')}, '{$now}', '{$now}'
                    FROM {$seqFrom($s, $e)}
                ");
            });

            $chunked('bench_stock_movements', $moves, (int) $sc['move_chunk'], static function ($db, int $s, int $e) use ($now, $seqFrom, $items): void {
                $db->statement("
                    INSERT INTO bench_stock_movements (id, item_id, movement_type, quantity, created_at, updated_at, deleted_at)
                    SELECT
                        i,
                        ((i - 1) % {$items}) + 1,
                        CASE i % 3 WHEN 0 THEN 'purchase' WHEN 1 THEN 'sale' ELSE 'adjustment' END,
                        CASE i % 3 WHEN 1 THEN -(1 + ((i * 13) % 20)) ELSE 1 + ((i * 19) % 50) END,
                        '{$now}',
                        '{$now}',
                        NULL
                    FROM {$seqFrom($s, $e)}
                ");
            });

            $chunked('bench_posts', $posts, $posts, static function ($db, int $s, int $e) use ($now, $seqFrom, $concat): void {
                $db->statement("INSERT INTO bench_posts (id, title, created_at, updated_at) SELECT i, {$concat("'Post '", 'i')}, '{$now}', '{$now}' FROM {$seqFrom($s, $e)}");
            });

            $chunked('bench_videos', $videos, $videos, static function ($db, int $s, int $e) use ($now, $seqFrom, $concat): void {
                $db->statement("INSERT INTO bench_videos (id, title, created_at, updated_at) SELECT i, {$concat("'Video '", 'i')}, '{$now}', '{$now}' FROM {$seqFrom($s, $e)}");
            });

            $chunked('bench_comments', $comments, (int) $sc['comment_chunk'], static function ($db, int $s, int $e) use ($now, $seqFrom, $concat, $posts): void {
                $body = $concat($concat("CASE WHEN i % 2 = 1 THEN 'P' ELSE 'V' END", "'-'"), 'i');
                $halfIdx = 'CAST((i - 1) / 2 AS '.($db->getDriverName() === 'mysql' ? 'UNSIGNED' : 'INTEGER').')';
                $db->statement("
                    INSERT INTO bench_comments (id, commentable_type, commentable_id, body, length, created_at, updated_at)
                    SELECT
                        i,
                        CASE WHEN i % 2 = 1 THEN 'bench_post' ELSE 'bench_video' END,
                        ({$halfIdx} % {$posts}) + 1,
                        {$body},
                        5 + ((i * 23) % 116),
                        '{$now}',
                        '{$now}'
                    FROM {$seqFrom($s, $e)}
                ");
            });

            $chunked('bench_tags', $tags, $tags, static function ($db, int $s, int $e) use ($seqFrom, $concat): void {
                $db->statement("INSERT INTO bench_tags (id, label, weight) SELECT i, {$concat("'tag-'", 'i')}, i * 2 FROM {$seqFrom($s, $e)}");
            });

            $maxK = $pivPerCust - 1;
            if ($driver === 'pgsql') {
                $db->statement("
                    INSERT INTO bench_customer_tag (customer_id, tag_id)
                    SELECT c, ((c + n * 17) % {$tags}) + 1
                    FROM generate_series(1, {$custs}) AS cust(c), generate_series(0, {$maxK}) AS k(n)
                ");
            } else {
                $db->statement("
                    INSERT INTO bench_customer_tag (customer_id, tag_id)
                    WITH RECURSIVE
                        cust(c) AS (SELECT 1 UNION ALL SELECT c + 1 FROM cust WHERE c < {$custs}),
                        k(n) AS (SELECT 0 UNION ALL SELECT n + 1 FROM k WHERE n < {$maxK})
                    SELECT c, ((c + n * 17) % {$tags}) + 1 FROM cust, k
                ");
            }
            echo '[seed] bench_customer_tag: '.number_format($custs * $pivPerCust)." rows\n";

            $chunked('bench_projects', $projects, $projects, static function ($db, int $s, int $e) use ($now, $seqFrom, $concat): void {
                $db->statement("INSERT INTO bench_projects (id, customer_id, name, created_at, updated_at) SELECT i, i, {$concat("'Project '", 'i')}, '{$now}', '{$now}' FROM {$seqFrom($s, $e)}");
            });

            $chunked('bench_tasks', $tasks, (int) $sc['task_chunk'], static function ($db, int $s, int $e) use ($now, $seqFrom, $projects): void {
                $db->statement("
                    INSERT INTO bench_tasks (id, project_id, points, created_at, updated_at)
                    SELECT i, ((i - 1) % {$projects}) + 1, 1 + ((i * 7) % 13), '{$now}', '{$now}'
                    FROM {$seqFrom($s, $e)}
                ");
            });

            $chunked('bench_cycle_nodes', $cycle, $cycle, static function ($db, int $s, int $e) use ($now, $seqFrom, $concat): void {
                $db->statement("INSERT INTO bench_cycle_nodes (id, name, parent_id, created_at, updated_at) SELECT i, {$concat("'Node '", 'i')}, NULL, '{$now}', '{$now}' FROM {$seqFrom($s, $e)}");
            });
        });
    }

    public static function insertZeroCustomer(ConnectionInterface $db, string $driver, string $now): void
    {
        if ($driver === 'mariadb') {
            $db->statement("SET SESSION sql_mode = CONCAT(@@sql_mode, ',NO_AUTO_VALUE_ON_ZERO')");
        }

        $db->table('bench_customers')->insert([
            'id' => 0, 'org_id' => 1, 'name' => 'Zero', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /**
     * Check whether ext-redis is loaded and the target Redis server responds to PING.
     *
     * @param  array<string, mixed>  $redisCfg
     */
    public static function probeRedis(array $redisCfg): ?string
    {
        if (! ($redisCfg['enabled'] ?? false) || ! extension_loaded('redis')) {
            return null;
        }

        try {
            $client = new \Redis;
            if (! @$client->connect((string) $redisCfg['host'], (int) $redisCfg['port'], 1.5)) {
                return null;
            }
            if (($redisCfg['password'] ?? null) !== null) {
                $client->auth((string) $redisCfg['password']);
            }
            $client->select((int) $redisCfg['database']);
            $info = $client->info('server');
            $version = is_array($info) ? (string) ($info['redis_version'] ?? 'unknown') : 'unknown';
            $client->close();

            return $version;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Check whether aws/aws-sdk-php is installed and the configured DynamoDB endpoint accepts connections.
     *
     * @param  array<string, mixed>  $cfg
     */
    public static function probeDynamoDb(array $cfg): bool
    {
        if (! ($cfg['enabled'] ?? false) || ! class_exists('Aws\\DynamoDb\\DynamoDbClient')) {
            return false;
        }

        $parts = parse_url((string) $cfg['endpoint']);
        $host = $parts['host'] ?? '';
        $port = $parts['port'] ?? 8000;

        if ($host === '') {
            return false;
        }

        $fp = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 1.0);
        if (! is_resource($fp)) {
            return false;
        }
        fclose($fp);

        return true;
    }

    /**
     * Check whether ext-mongodb and mongodb/laravel-mongodb are available and MongoDB responds to ping.
     *
     * @param  array<string, mixed>  $cfg
     */
    public static function probeMongoDb(array $cfg): bool
    {
        if (! ($cfg['enabled'] ?? false)
            || ! extension_loaded('mongodb')
            || ! class_exists('MongoDB\\Laravel\\Cache\\MongoStore')
        ) {
            return false;
        }

        $parts = parse_url((string) $cfg['dsn']);
        $host = $parts['host'] ?? '';
        $port = $parts['port'] ?? 27017;

        if ($host === '') {
            return false;
        }

        $fp = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 1.0);
        if (! is_resource($fp)) {
            return false;
        }
        fclose($fp);

        return true;
    }

    /**
     * @param  array<string, mixed>  $redisCfg
     * @return array<string, mixed>
     */
    public static function laravelRedisConfig(array $redisCfg): array
    {
        return [
            'client' => 'phpredis',
            'options' => [
                'prefix' => 'ffbench_redis:',
            ],
            'bench' => [
                'host' => $redisCfg['host'],
                'port' => $redisCfg['port'],
                'database' => $redisCfg['database'],
                'password' => $redisCfg['password'],
            ],
        ];
    }
}
