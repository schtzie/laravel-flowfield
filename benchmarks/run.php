<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';
require __DIR__.'/Support/BenchDriver.php';
require __DIR__.'/Support/BenchModels.php';
require __DIR__.'/Support/InstrumentedCache.php';
require __DIR__.'/Support/Metrics.php';

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Schtzie\FlowField\Attributes\FlowField;
use Schtzie\FlowField\Benchmarks\Support\BenchComment;
use Schtzie\FlowField\Benchmarks\Support\BenchCustomer;
use Schtzie\FlowField\Benchmarks\Support\BenchCycleNode;
use Schtzie\FlowField\Benchmarks\Support\BenchDriver;
use Schtzie\FlowField\Benchmarks\Support\BenchItem;
use Schtzie\FlowField\Benchmarks\Support\BenchLine;
use Schtzie\FlowField\Benchmarks\Support\BenchMorphPivotPost;
use Schtzie\FlowField\Benchmarks\Support\BenchOrder;
use Schtzie\FlowField\Benchmarks\Support\BenchOrderStrategyCustomer;
use Schtzie\FlowField\Benchmarks\Support\BenchOrg;
use Schtzie\FlowField\Benchmarks\Support\BenchPivotTag;
use Schtzie\FlowField\Benchmarks\Support\BenchPost;
use Schtzie\FlowField\Benchmarks\Support\BenchVideo;
use Schtzie\FlowField\Benchmarks\Support\CacheStats;
use Schtzie\FlowField\Benchmarks\Support\FailingStore;
use Schtzie\FlowField\Benchmarks\Support\InstrumentedStore;
use Schtzie\FlowField\Benchmarks\Support\InstrumentedTaggedStore;
use Schtzie\FlowField\Benchmarks\Support\Metrics;
use Schtzie\FlowField\FlowFieldServiceProvider;
use Schtzie\FlowField\Support\FlowFieldBatch;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Support\FlowFieldCalculator;
use Schtzie\FlowField\Support\FlowFieldDefinition;

$opts = getopt('', [
    'driver::',
    'scale::',
    'concurrency::',
    'host::',
    'port::',
    'database::',
    'seed-db::',
    'seed-dir::',
    'fresh-seed',
    'username::',
    'password::',
    'redis-host::',
    'redis-port::',
    'redis-db::',
    'redis-password::',
    'no-redis',
    'dynamodb-endpoint::',
    'dynamodb-table::',
    'dynamodb-region::',
    'dynamodb-key::',
    'dynamodb-secret::',
    'no-dynamodb',
    'mongodb-dsn::',
    'mongodb-database::',
    'mongodb-collection::',
    'no-mongodb',
    'keep-db',
    'help',
]);

if (array_key_exists('help', $opts)) {
    echo <<<'USAGE'
Laravel FlowField Benchmark Harness

Usage:
  php benchmarks/run.php [options]

Options:
  --driver=DRIVER        sqlite | mariadb | pgsql (default: sqlite)
  --scale=SCALE          Workload scale run against the cached 20m dataset: small | medium | 20m (default: medium)
  --concurrency=N        Concurrent worker processes for Scenario 14 read benchmark (default: 1, or BENCH_CONCURRENCY)
  --seed-dir=PATH        Persistent 20m seed cache directory (default: benchmarks/datasets, gitignored)
  --seed-db=NAME         Persistent 20m DB name for MariaDB/PostgreSQL (default: flowfield_bench_seed_20m)
  --fresh-seed           Rebuild the cached 20m dataset from scratch
  --host=HOST            DB host (default: 127.0.0.1 / lerd container, or BENCH_DB_HOST)
  --port=PORT            DB port (defaults: mariadb=3307/3306, pgsql=5434/5432, or BENCH_DB_PORT)
  --database=NAME        Alias for --seed-db
  --username=USER        DB user (defaults: mariadb=root, pgsql=postgres, or BENCH_DB_USER)
  --password=PASS        DB password (default: lerd or BENCH_DB_PASS)
  --redis-host=HOST      Redis host (default: 127.0.0.1 / lerd-redis, or BENCH_REDIS_HOST)
  --redis-port=PORT      Redis port (default: 6380 / 6379, or BENCH_REDIS_PORT)
  --redis-db=DB          Redis logical DB index (default: 15 or BENCH_REDIS_DB)
  --redis-password=PASS  Redis password (default: none or BENCH_REDIS_PASS)
  --no-redis             Explicitly skip Redis (Redis is required by default)
  --dynamodb-endpoint=URL DynamoDB Local endpoint (or BENCH_DYNAMODB_ENDPOINT)
  --dynamodb-table=NAME  DynamoDB cache table (default: flowfield_bench_cache)
  --dynamodb-region=REG  DynamoDB region (default: us-east-1)
  --dynamodb-key=KEY     DynamoDB dummy access key (default: FLOWFIELDLOCAL)
  --dynamodb-secret=SEC  DynamoDB dummy secret key (default: FLOWFIELDSECRET)
  --no-dynamodb          Skip DynamoDB cache driver scenarios
  --mongodb-dsn=URI      MongoDB DSN (or BENCH_MONGODB_DSN)
  --mongodb-database=DB  MongoDB database (default: flowfield_bench_cache)
  --mongodb-collection=C MongoDB cache collection (default: cache)
  --no-mongodb           Skip MongoDB cache driver scenarios
  --keep-db              Kept for compatibility; cached 20m seed databases are always preserved
  --help                 Show this help message

Examples (lerd local services):
  php benchmarks/run.php --driver=sqlite --scale=medium
  php benchmarks/run.php --driver=mariadb --scale=medium
  php benchmarks/run.php --driver=pgsql --scale=medium
  php benchmarks/run.php --driver=sqlite --scale=small --fresh-seed

USAGE;
    exit(0);
}

$driverCfg = BenchDriver::resolveConfig($opts);
$driverName = (string) $driverCfg['driver'];
$scaleName = (string) $driverCfg['scale_name'];
$seedProfile = (string) $driverCfg['seed_profile'];
$sc = $driverCfg['scale'];
$wl = $driverCfg['workload'];
$concurrency = (int) $driverCfg['concurrency'];
if ($concurrency > 1 && ! function_exists('pcntl_fork')) {
    fwrite(STDERR, "[concurrency] ERROR: --concurrency={$concurrency} requires ext-pcntl (pcntl_fork).\n");
    exit(1);
}
$redisCfg = $driverCfg['redis'];
$redisVersion = BenchDriver::probeRedis($redisCfg);
$hasRedis = $redisVersion !== null;
if (($redisCfg['enabled'] ?? false) && ! $hasRedis) {
    $extNote = extension_loaded('redis') ? '' : ' (ext-redis is not loaded)';
    fwrite(
        STDERR,
        "[redis] ERROR: Redis is required for benchmarks but {$redisCfg['host']}:{$redisCfg['port']}/db{$redisCfg['database']} is unavailable{$extNote}.\n"
        ."Start Redis (or pass --redis-host/--redis-port/--redis-db), or pass --no-redis to skip Redis explicitly.\n"
    );
    exit(1);
}
$dynamoCfg = $driverCfg['dynamodb'];
$hasDynamoDb = BenchDriver::probeDynamoDb($dynamoCfg);
$mongoCfg = $driverCfg['mongodb'];
$hasMongoDb = BenchDriver::probeMongoDb($mongoCfg);

$seedDir = (string) $driverCfg['seed_dir'];
$seedSqlitePath = BenchDriver::seedSqlitePath($driverCfg);
$seedManifestPath = BenchDriver::seedManifestPath($driverCfg);
if (! is_dir($seedDir)) {
    mkdir($seedDir, 0777, true);
}

$tmpDir = __DIR__.'/tmp';
$sqlitePath = $tmpDir.'/bench.sqlite';
$fileCacheDir = $tmpDir.'/cache';

Metrics::removeDir($tmpDir);
mkdir($fileCacheDir, 0777, true);

$cachedManifest = BenchDriver::loadValidManifest($driverCfg);
$seedCacheHit = $cachedManifest !== null;
$seedLoadMs = 0.0;

if ($driverName === 'sqlite') {
    if ($seedCacheHit) {
        $cpStart = hrtime(true);
        if (! copy($seedSqlitePath, $sqlitePath)) {
            throw new RuntimeException("Failed to copy cached SQLite seed from {$seedSqlitePath} to {$sqlitePath}");
        }
        $seedLoadMs = round((hrtime(true) - $cpStart) / 1_000_000, 3);
        echo "[seed-cache] HIT sqlite -> copied {$seedSqlitePath} ({$seedLoadMs} ms)\n";
    } else {
        touch($sqlitePath);
        echo "[seed-cache] MISS sqlite -> building {$seedProfile} dataset at {$seedSqlitePath}\n";
    }
} elseif ($seedCacheHit) {
    echo "[seed-cache] HIT {$driverName} -> reusing persistent database {$driverCfg['database']}\n";
} else {
    echo "[seed-cache] MISS {$driverName} -> building persistent {$seedProfile} database {$driverCfg['database']}\n";
    BenchDriver::prepareDatabase($driverCfg);
}

$boot = new class('benchmark') extends OrchestraTestCase
{
    public string $sqlitePath = '';

    public string $fileCacheDir = '';

    /** @var array<string, mixed> */
    public array $driverCfg = [];

    protected function getPackageProviders($app): array
    {
        return [FlowFieldServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'bench');
        $app['config']->set('database.connections.bench', BenchDriver::laravelConnectionConfig($this->driverCfg, $this->sqlitePath));
        $app['config']->set('database.redis', BenchDriver::laravelRedisConfig($this->driverCfg['redis']));

        $app['config']->set('cache.default', 'bench_array');
        $app['config']->set('flowfield.cache.store', 'bench_array');
        $app['config']->set('flowfield.cache.prefix', 'ffbench');
        $app['config']->set('flowfield.cache.ttl', null);
        $app['config']->set('flowfield.auto_warm', false);
        $app['config']->set('flowfield.tag_based', true);
        $app['config']->set('flowfield.fail_open', false);
        $app['config']->set('flowfield.max_invalidation_depth', 5);
        $app['config']->set('flowfield.l1_cache', true);
        $app['config']->set('flowfield.l1_max_entries', 500);
        $app['config']->set('logging.default', 'null');
    }

    /**
     * @param  array<string, mixed>  $driverCfg
     */
    public function bootBenchApp(array $driverCfg, string $sqlitePath, string $fileCacheDir): void
    {
        $this->driverCfg = $driverCfg;
        $this->sqlitePath = $sqlitePath;
        $this->fileCacheDir = $fileCacheDir;
        $this->setUp();
    }

    public function tearDownBenchApp(): void
    {
        DB::disconnect('bench');
    }
};

$assertions = ['passed' => 0, 'failed' => 0, 'checks' => []];
$assert = static function (string $name, bool $ok, string $detail = '') use (&$assertions): void {
    if ($ok) {
        $assertions['passed']++;
        $assertions['checks'][] = ['name' => $name, 'status' => 'PASS', 'detail' => $detail];
    } else {
        $assertions['failed']++;
        $assertions['checks'][] = ['name' => $name, 'status' => 'FAIL', 'detail' => $detail];
        fwrite(STDERR, "ASSERT FAIL: {$name} {$detail}\n");
    }
};

$arrayStats = new CacheStats;
$fileStats = new CacheStats;
$redisStats = new CacheStats;
$dynamodbStats = new CacheStats;
$mongodbStats = new CacheStats;
$results = [
    'environment' => Metrics::environment(),
    'dataset' => [],
    'scenarios' => [],
    'explain_plans' => [],
    'disk_measurements' => [],
    'assertions' => [],
];

$resetAll = static function () use ($arrayStats, $fileStats, $redisStats, $dynamodbStats, $mongodbStats, $fileCacheDir, $hasRedis, $hasDynamoDb, $hasMongoDb): void {
    FlowFieldCache::resetMemoizedState();
    FlowFieldBatch::reset();
    $arrayStats->reset();
    $fileStats->reset();
    $redisStats->reset();
    $dynamodbStats->reset();
    $mongodbStats->reset();
    Cache::store('bench_array')->flush();
    Cache::store('bench_file')->flush();
    if ($hasRedis) {
        Cache::store('bench_redis')->flush();
    }
    if ($hasDynamoDb && config('flowfield.cache.store') === 'bench_dynamodb') {
        // Never call DynamoDbStore::flush(); rotate the root epoch only when DynamoDB is active.
        FlowFieldCache::flush();
        $dynamodbStats->reset();
    }
    if ($hasMongoDb && config('flowfield.cache.store') === 'bench_mongodb') {
        try {
            Cache::store('bench_mongodb')->flush();
        } catch (Throwable) {
        }
        $mongodbStats->reset();
    }
    $arrayStats->reset();
    $fileStats->reset();
    $redisStats->reset();
    DB::connection('bench')->flushQueryLog();
    DB::connection('bench')->enableQueryLog();
    if (! is_dir($fileCacheDir)) {
        mkdir($fileCacheDir, 0777, true);
    }
};

$totalStart = Metrics::start();

try {
    $boot->bootBenchApp($driverCfg, $sqlitePath, $fileCacheDir);
    $results['environment']['db_driver'] = $driverName;
    $results['environment']['db_scale'] = $scaleName;
    $results['environment']['db_server_version'] = BenchDriver::serverVersion(DB::connection('bench'), $driverName);
    if ($driverName !== 'sqlite') {
        $results['environment']['db_host'] = $driverCfg['host'];
        $results['environment']['db_port'] = $driverCfg['port'];
        $results['environment']['db_name'] = $driverCfg['database'];
    }
    $results['environment']['redis_enabled'] = $hasRedis;
    if ($hasRedis) {
        $results['environment']['redis_version'] = $redisVersion;
        $results['environment']['redis_host'] = $redisCfg['host'];
        $results['environment']['redis_port'] = $redisCfg['port'];
        $results['environment']['redis_db'] = $redisCfg['database'];
        echo "[redis] connected to {$redisCfg['host']}:{$redisCfg['port']}/db{$redisCfg['database']} (Redis {$redisVersion})\n";
    } else {
        echo "[redis] skipped (--no-redis)\n";
    }

    $results['environment']['dynamodb_enabled'] = $hasDynamoDb;
    $results['environment']['mongodb_enabled'] = $hasMongoDb;
    $results['environment']['concurrency'] = $concurrency;
    echo "[concurrency] workers={$concurrency}".($concurrency > 1 ? " (pcntl_fork enabled for s14_concurrent_reads)\n" : " (sequential)\n");
    echo $hasDynamoDb
        ? "[dynamodb] connected to {$dynamoCfg['endpoint']} (table={$dynamoCfg['table']})\n"
        : "[dynamodb] skipped (unavailable, SDK missing, or --no-dynamodb)\n";
    echo $hasMongoDb
        ? "[mongodb] connected to {$mongoCfg['dsn']} (db={$mongoCfg['database']})\n"
        : "[mongodb] skipped (unavailable, ext-mongodb/package missing, or --no-mongodb)\n";

    Cache::extend('bench_array_drv', function () use ($arrayStats): Repository {
        return Cache::repository(new InstrumentedTaggedStore(new ArrayStore, $arrayStats));
    });
    Cache::extend('bench_file_drv', function () use ($fileStats, $fileCacheDir): Repository {
        return Cache::repository(new InstrumentedStore(new FileStore(new Filesystem, $fileCacheDir), $fileStats));
    });
    Cache::extend('bench_fail_drv', function (): Repository {
        return Cache::repository(new FailingStore);
    });

    config()->set('cache.stores.bench_array', ['driver' => 'bench_array_drv']);
    config()->set('cache.stores.bench_file', ['driver' => 'bench_file_drv']);
    config()->set('cache.stores.bench_fail', ['driver' => 'bench_fail_drv']);

    if ($hasRedis) {
        config()->set('cache.stores.bench_redis_raw', [
            'driver' => 'redis',
            'connection' => 'bench',
            'lock_connection' => 'bench',
        ]);
        Cache::extend('bench_redis_drv', function () use ($redisStats): Repository {
            $rawStore = Cache::store('bench_redis_raw')->getStore();

            return Cache::repository(new InstrumentedTaggedStore($rawStore, $redisStats));
        });
        config()->set('cache.stores.bench_redis', ['driver' => 'bench_redis_drv']);
    }

    if ($hasDynamoDb) {
        config()->set('cache.stores.bench_dynamodb_raw', [
            'driver' => 'dynamodb',
            'key' => $dynamoCfg['key'],
            'secret' => $dynamoCfg['secret'],
            'region' => $dynamoCfg['region'],
            'endpoint' => $dynamoCfg['endpoint'],
            'table' => $dynamoCfg['table'],
            'prefix' => '',
        ]);
        Cache::extend('bench_dynamodb_drv', function () use ($dynamodbStats): Repository {
            $rawStore = Cache::store('bench_dynamodb_raw')->getStore();

            return Cache::repository(new InstrumentedStore($rawStore, $dynamodbStats));
        });
        config()->set('cache.stores.bench_dynamodb', ['driver' => 'bench_dynamodb_drv']);
    }

    if ($hasMongoDb) {
        config()->set('database.connections.bench_mongodb', [
            'driver' => 'mongodb',
            'dsn' => $mongoCfg['dsn'],
            'database' => $mongoCfg['database'],
        ]);
        config()->set('cache.stores.bench_mongodb_raw', [
            'driver' => 'mongodb',
            'connection' => 'bench_mongodb',
            'collection' => $mongoCfg['collection'],
            'prefix' => '',
        ]);
        Cache::extend('bench_mongodb_drv', function () use ($mongodbStats): Repository {
            $rawStore = Cache::store('bench_mongodb_raw')->getStore();

            return Cache::repository(new InstrumentedStore($rawStore, $mongodbStats));
        });
        config()->set('cache.stores.bench_mongodb', ['driver' => 'bench_mongodb_drv']);
    }

    Relation::morphMap([
        'bench_post' => BenchPost::class,
        'bench_video' => BenchVideo::class,
    ]);

    // -------------------------------------------------------------------------
    // Schema & Scenario 1: Persistent 20m Dataset Seed Cache + Index Setup
    // -------------------------------------------------------------------------
    $schema = Schema::connection('bench');
    $db = DB::connection('bench');
    $now = now()->toDateTimeString();
    $totalSeedTarget = BenchDriver::expectedTotalRows($sc);
    $unindexedLimit = (int) $wl['unindexed_limit'];

    if (! $seedCacheHit) {
        $schema->create('bench_orgs', function (Blueprint $t): void {
            $t->id();
            $t->string('name');
            $t->timestamps();
        });
        $schema->create('bench_customers', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('org_id')->constrained('bench_orgs');
            $t->unsignedBigInteger('referred_by_id')->nullable()->index();
            $t->string('name');
            $t->timestamps();
        });
        $schema->create('bench_orders', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('customer_id')->constrained('bench_customers');
            $t->string('order_no');
            $t->timestamps();
        });
        $schema->create('bench_lines', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('order_id')->constrained('bench_orders');
            $t->foreignId('customer_id')->constrained('bench_customers');
            $t->string('type');
            $t->string('reference');
            $t->decimal('amount', 12, 2);
            $t->timestamp('voided_at')->nullable();
            $t->string('notes')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('bench_items', function (Blueprint $t): void {
            $t->id();
            $t->string('sku')->unique();
            $t->string('name');
            $t->timestamps();
        });
        $schema->create('bench_stock_movements', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('item_id')->constrained('bench_items');
            $t->string('movement_type');
            $t->decimal('quantity', 12, 2);
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('bench_posts', function (Blueprint $t): void {
            $t->id();
            $t->string('title');
            $t->timestamps();
        });
        $schema->create('bench_videos', function (Blueprint $t): void {
            $t->id();
            $t->string('title');
            $t->timestamps();
        });
        $schema->create('bench_comments', function (Blueprint $t): void {
            $t->id();
            $t->string('commentable_type');
            $t->unsignedBigInteger('commentable_id');
            $t->string('body');
            $t->integer('length');
            $t->timestamps();
        });
        $schema->create('bench_tags', function (Blueprint $t): void {
            $t->id();
            $t->string('label');
            $t->integer('weight');
        });
        $schema->create('bench_customer_tag', function (Blueprint $t): void {
            $t->foreignId('customer_id')->constrained('bench_customers');
            $t->foreignId('tag_id')->constrained('bench_tags');
        });
        $schema->create('bench_projects', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('customer_id')->constrained('bench_customers');
            $t->string('name');
            $t->timestamps();
        });
        $schema->create('bench_tasks', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('project_id')->constrained('bench_projects');
            $t->integer('points');
            $t->timestamps();
        });
        $schema->create('bench_cycle_nodes', function (Blueprint $t): void {
            $t->id();
            $t->string('name');
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->timestamps();
        });

        $seedStart = Metrics::start();
        $db->disableQueryLog();

        BenchDriver::prepareBulkSeed($db, $driverName);
        BenchDriver::seedDataset($db, $driverName, $sc, $now);
        BenchDriver::finishBulkSeed($db, $driverName);
        $db->enableQueryLog();

        $seedMetrics = Metrics::stop($seedStart, $totalSeedTarget);
        $dbSizeAfterSeed = BenchDriver::databaseSizeBytes($db, $driverCfg, $sqlitePath);
        $results['dataset'] = [
            'bench_orgs' => $db->table('bench_orgs')->count(),
            'bench_customers' => $db->table('bench_customers')->count(),
            'bench_orders' => $db->table('bench_orders')->count(),
            'bench_lines' => $db->table('bench_lines')->count(),
            'bench_items' => $db->table('bench_items')->count(),
            'bench_stock_movements' => $db->table('bench_stock_movements')->count(),
            'bench_posts' => $db->table('bench_posts')->count(),
            'bench_videos' => $db->table('bench_videos')->count(),
            'bench_comments' => $db->table('bench_comments')->count(),
            'bench_tags' => $db->table('bench_tags')->count(),
            'bench_customer_tag' => $db->table('bench_customer_tag')->count(),
            'bench_projects' => $db->table('bench_projects')->count(),
            'bench_tasks' => $db->table('bench_tasks')->count(),
            'bench_cycle_nodes' => $db->table('bench_cycle_nodes')->count(),
        ];
        $results['disk_measurements']['db_after_seed_bytes'] = $dbSizeAfterSeed;
        $results['scenarios']['s01_seed'] = $seedMetrics + ['db_bytes' => $dbSizeAfterSeed, 'cache_hit' => false];

        $totalActualRows = array_sum($results['dataset']);
        $results['dataset_total_rows'] = $totalActualRows;
        $assert('Dataset rows seeded', $totalActualRows === $totalSeedTarget && $results['dataset']['bench_lines'] === (int) $sc['lines'], "total={$totalActualRows} lines={$sc['lines']}");

        // Scenario 1b: unindexed baseline measured once during initial 20m build
        $resetAll();
        $unindexedStart = Metrics::start();
        $unindexedRes = BenchCustomer::where('id', '<=', $unindexedLimit)->orderByFlowField('latest_entry_type', 'desc')->orderBy('id')->pluck('id')->all();
        $unindexedMetrics = Metrics::stop($unindexedStart, $unindexedLimit);
        $unindexedQ = Metrics::queryLogSummary('bench');
        $unindexedPlan = BenchDriver::explain($db, $driverName, $db->getQueryLog()[0]['query'], $db->getQueryLog()[0]['bindings']);

        $indexStart = Metrics::start();
        if ($driverName === 'sqlite') {
            $db->statement('PRAGMA journal_mode = MEMORY');
            $db->statement('PRAGMA synchronous = OFF');
        }
        $schema->table('bench_lines', function (Blueprint $t): void {
            $t->index(['customer_id', 'deleted_at', 'id'], 'idx_bench_lines_cust_del_id');
            $t->index(['customer_id', 'deleted_at', 'amount', 'id'], 'idx_bench_lines_cust_del_amt_id');
            $t->index(['order_id', 'deleted_at'], 'idx_bench_lines_order_del');
        });
        echo "[index] bench_lines indexes built\n";
        $schema->table('bench_orders', function (Blueprint $t): void {
            $t->index('customer_id', 'idx_bench_orders_customer');
        });
        $schema->table('bench_stock_movements', function (Blueprint $t): void {
            $t->index(['item_id', 'deleted_at', 'movement_type'], 'idx_bench_stock_item_del_type');
        });
        echo "[index] bench_orders & bench_stock_movements indexes built\n";
        $schema->table('bench_comments', function (Blueprint $t): void {
            $t->index(['commentable_type', 'commentable_id', 'length', 'id'], 'idx_bench_comments_morph_len_id');
        });
        $schema->table('bench_customer_tag', function (Blueprint $t): void {
            $t->index(['customer_id', 'tag_id'], 'idx_bench_customer_tag_pair');
        });
        $schema->table('bench_projects', function (Blueprint $t): void {
            $t->index('customer_id', 'idx_bench_projects_customer');
        });
        $schema->table('bench_tasks', function (Blueprint $t): void {
            $t->index('project_id', 'idx_bench_tasks_project');
        });
        BenchDriver::analyzeTables($db, $driverName);
        if ($driverName === 'sqlite') {
            $db->statement('PRAGMA journal_mode = WAL');
            $db->statement('PRAGMA synchronous = NORMAL');
        }
        echo "[index] all indexes + ANALYZE done\n";
        $indexMetrics = Metrics::stop($indexStart, 9);
        $results['scenarios']['s01c_create_indexes_and_analyze'] = $indexMetrics + ['cache_hit' => false];

        $resetAll();
        $indexedStart = Metrics::start();
        $indexedRes = BenchCustomer::where('id', '<=', $unindexedLimit)->orderByFlowField('latest_entry_type', 'desc')->orderBy('id')->pluck('id')->all();
        $indexedMetrics = Metrics::stop($indexedStart, $unindexedLimit);
        $indexedQ = Metrics::queryLogSummary('bench');
        $indexedPlan = BenchDriver::explain($db, $driverName, $db->getQueryLog()[0]['query'], $db->getQueryLog()[0]['bindings']);

        $results['scenarios']['s01b_lookup_orderby_unindexed'] = $unindexedMetrics + $unindexedQ + ['cached_from_seed_build' => false];
        $results['scenarios']['s01b_lookup_orderby_indexed'] = $indexedMetrics + $indexedQ;
        $results['explain_plans']['lookup_orderby_unindexed'] = $unindexedPlan;
        $results['explain_plans']['lookup_orderby_indexed'] = $indexedPlan;
        $assert('Indexed vs unindexed lookup orderBy parity', $unindexedRes === $indexedRes);

        // Persist 20m dataset + manifest so subsequent runs skip seeding and indexing.
        if ($driverName === 'sqlite') {
            $db->statement('PRAGMA wal_checkpoint(TRUNCATE)');
            if (! copy($sqlitePath, $seedSqlitePath)) {
                throw new RuntimeException("Failed to persist SQLite seed cache to {$seedSqlitePath}");
            }
            $dbIndexedBytes = filesize($seedSqlitePath) ?: 0;
        } else {
            $dbIndexedBytes = BenchDriver::databaseSizeBytes($db, $driverCfg, $sqlitePath);
        }

        $manifestPayload = [
            'seed_profile' => $seedProfile,
            'driver' => $driverName,
            'database' => $driverCfg['database'],
            'sqlite_file' => $driverName === 'sqlite' ? basename($seedSqlitePath) : null,
            'schema_hash' => BenchDriver::seedSchemaHash($sc),
            'created_at' => now()->toIso8601String(),
            'dataset' => $results['dataset'],
            'dataset_total_rows' => $totalActualRows,
            'seed_wall_ms' => $seedMetrics['wall_ms'],
            'index_wall_ms' => $indexMetrics['wall_ms'],
            'db_after_seed_bytes' => $dbSizeAfterSeed,
            'db_indexed_bytes' => $dbIndexedBytes,
            's01b_unindexed' => [
                'limit' => $unindexedLimit,
                'ids' => $unindexedRes,
                'metrics' => $unindexedMetrics + $unindexedQ,
                'explain' => $unindexedPlan,
            ],
        ];
        file_put_contents($seedManifestPath, json_encode($manifestPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        echo "[seed-cache] SAVED {$seedManifestPath}\n";
    } else {
        // Clean up any leftover id=0 row from a previously interrupted Artisan test run.
        $db->table('bench_customers')->where('id', 0)->delete();
        $db->enableQueryLog();

        $results['dataset'] = $cachedManifest['dataset'];
        $results['dataset_total_rows'] = (int) $cachedManifest['dataset_total_rows'];
        $results['disk_measurements']['db_after_seed_bytes'] = (int) ($cachedManifest['db_after_seed_bytes'] ?? BenchDriver::databaseSizeBytes($db, $driverCfg, $sqlitePath));
        $results['scenarios']['s01_seed'] = [
            'ops' => $results['dataset_total_rows'],
            'wall_ms' => $seedLoadMs,
            'user_cpu_ms' => 0.0,
            'sys_cpu_ms' => 0.0,
            'ops_per_sec' => $seedLoadMs > 0 ? round($results['dataset_total_rows'] / ($seedLoadMs / 1000), 2) : 0.0,
            'mem_peak_bytes' => memory_get_peak_usage(true),
            'db_bytes' => $results['disk_measurements']['db_after_seed_bytes'],
            'cache_hit' => true,
            'seed_source' => $driverName === 'sqlite' ? $seedSqlitePath : "db:{$driverCfg['database']}",
        ];
        $results['scenarios']['s01c_create_indexes_and_analyze'] = [
            'ops' => 9,
            'wall_ms' => 0.0,
            'user_cpu_ms' => 0.0,
            'sys_cpu_ms' => 0.0,
            'mem_peak_bytes' => memory_get_peak_usage(true),
            'cache_hit' => true,
        ];

        $totalActualRows = $results['dataset_total_rows'];
        $verifyLines = $db->table('bench_lines')->count();
        $assert('Cached 20m dataset verified', $totalActualRows === $totalSeedTarget && $verifyLines === (int) $sc['lines'], "total={$totalActualRows} lines={$verifyLines}");

        $resetAll();
        $indexedStart = Metrics::start();
        $indexedRes = BenchCustomer::where('id', '<=', $unindexedLimit)->orderByFlowField('latest_entry_type', 'desc')->orderBy('id')->pluck('id')->all();
        $indexedMetrics = Metrics::stop($indexedStart, $unindexedLimit);
        $indexedQ = Metrics::queryLogSummary('bench');
        $indexedPlan = BenchDriver::explain($db, $driverName, $db->getQueryLog()[0]['query'], $db->getQueryLog()[0]['bindings']);

        $cachedUnindexed = $cachedManifest['s01b_unindexed'] ?? null;
        if (is_array($cachedUnindexed) && isset($cachedUnindexed['metrics'])) {
            $results['scenarios']['s01b_lookup_orderby_unindexed'] = $cachedUnindexed['metrics'] + ['cached_from_seed_build' => true];
            $results['explain_plans']['lookup_orderby_unindexed'] = $cachedUnindexed['explain'] ?? [];
        }
        $results['scenarios']['s01b_lookup_orderby_indexed'] = $indexedMetrics + $indexedQ;
        $results['explain_plans']['lookup_orderby_indexed'] = $indexedPlan;

        if (is_array($cachedUnindexed) && ($cachedUnindexed['limit'] ?? -1) === $unindexedLimit && isset($cachedUnindexed['ids'])) {
            $assert('Indexed vs cached unindexed lookup orderBy parity', $cachedUnindexed['ids'] === $indexedRes);
        } else {
            $assert('Indexed lookup orderBy returned expected rows', count($indexedRes) === $unindexedLimit, "limit={$unindexedLimit}");
        }
    }

    $results['environment']['seed_profile'] = $seedProfile;
    $results['environment']['seed_cache_hit'] = $seedCacheHit;
    $results['environment']['workload_scale'] = $scaleName;
    $results['environment']['seed_cache_path'] = $driverName === 'sqlite' ? $seedSqlitePath : $seedManifestPath;
    $results['workload'] = $wl;

    // -------------------------------------------------------------------------
    // Scenario 2: Cold vs Warm L2 (array tagged/untagged, file) vs L1 & Eviction
    // -------------------------------------------------------------------------
    $readCustCount = (int) $wl['read_customers'];
    $customers = BenchCustomer::orderBy('id')->limit($readCustCount)->get();
    $readModes = [
        ['key' => 's02_cold_array_tagged', 'store' => 'bench_array', 'tag_based' => true, 'l1' => false, 'warm_first' => false],
        ['key' => 's02_warm_l2_array_tagged', 'store' => 'bench_array', 'tag_based' => true, 'l1' => false, 'warm_first' => true],
        ['key' => 's02_warm_l2_array_untagged', 'store' => 'bench_array', 'tag_based' => false, 'l1' => false, 'warm_first' => true],
        ['key' => 's02_cold_file_untagged', 'store' => 'bench_file', 'tag_based' => false, 'l1' => false, 'warm_first' => false],
        ['key' => 's02_warm_l2_file_untagged', 'store' => 'bench_file', 'tag_based' => false, 'l1' => false, 'warm_first' => true],
        ['key' => 's02_warm_l1_array_tagged', 'store' => 'bench_array', 'tag_based' => true, 'l1' => true, 'warm_first' => true],
        ['key' => 's02_warm_l1_file_untagged', 'store' => 'bench_file', 'tag_based' => false, 'l1' => true, 'warm_first' => true],
    ];
    if ($hasRedis) {
        $readModes[] = ['key' => 's02_cold_redis_tagged', 'store' => 'bench_redis', 'tag_based' => true, 'l1' => false, 'warm_first' => false];
        $readModes[] = ['key' => 's02_warm_l2_redis_tagged', 'store' => 'bench_redis', 'tag_based' => true, 'l1' => false, 'warm_first' => true];
        $readModes[] = ['key' => 's02_warm_l2_redis_untagged', 'store' => 'bench_redis', 'tag_based' => false, 'l1' => false, 'warm_first' => true];
        $readModes[] = ['key' => 's02_warm_l1_redis_tagged', 'store' => 'bench_redis', 'tag_based' => true, 'l1' => true, 'warm_first' => true];
    }
    if ($hasDynamoDb) {
        $readModes[] = ['key' => 's02_cold_dynamodb', 'store' => 'bench_dynamodb', 'tag_based' => false, 'l1' => false, 'warm_first' => false];
        $readModes[] = ['key' => 's02_warm_l2_dynamodb', 'store' => 'bench_dynamodb', 'tag_based' => false, 'l1' => false, 'warm_first' => true];
    }
    if ($hasMongoDb) {
        $readModes[] = ['key' => 's02_cold_mongodb', 'store' => 'bench_mongodb', 'tag_based' => false, 'l1' => false, 'warm_first' => false];
        $readModes[] = ['key' => 's02_warm_l2_mongodb', 'store' => 'bench_mongodb', 'tag_based' => false, 'l1' => false, 'warm_first' => true];
    }

    foreach ($readModes as $mode) {
        config([
            'flowfield.cache.store' => $mode['store'],
            'flowfield.tag_based' => $mode['tag_based'],
            'flowfield.l1_cache' => $mode['l1'],
            'flowfield.l1_max_entries' => 500,
        ]);
        $resetAll();

        if ($mode['warm_first']) {
            foreach ($customers as $c) {
                $c->balance;
                $c->entry_count;
            }
            $arrayStats->reset();
            $fileStats->reset();
            $redisStats->reset();
            $dynamodbStats->reset();
            $mongodbStats->reset();
            $db->flushQueryLog();
        }

        $samples = [];
        $fileBefore = $mode['store'] === 'bench_file' ? Metrics::dirStats($fileCacheDir) : ['bytes' => 0, 'files' => 0];
        $m = Metrics::start();
        foreach ($customers as $c) {
            $t0 = hrtime(true);
            $c->balance;
            $c->entry_count;
            $samples[] = (hrtime(true) - $t0) / 1_000_000;
        }
        $res = Metrics::stop($m, count($customers) * 2);
        $fileAfter = $mode['store'] === 'bench_file' ? Metrics::dirStats($fileCacheDir) : ['bytes' => 0, 'files' => 0];
        $stats = match ($mode['store']) {
            'bench_array' => $arrayStats->toArray(),
            'bench_redis' => $redisStats->toArray(),
            'bench_dynamodb' => $dynamodbStats->toArray(),
            'bench_mongodb' => $mongodbStats->toArray(),
            default => $fileStats->toArray(),
        };

        $results['scenarios'][$mode['key']] = $res + Metrics::queryLogSummary('bench') + Metrics::percentiles($samples) + [
            'cache' => $stats,
            'l1_entries' => Metrics::l1Count(),
            'file_cache_before' => $fileBefore,
            'file_cache_after' => $fileAfter,
        ];
    }

    // Scenario 2b: >100-model warmBatch(onlyMissing: true) chunking check (205 customers x 2 fields)
    $chunkCustomers = BenchCustomer::orderBy('id')->limit(205)->get();
    $chunkStores = ['bench_array' => $arrayStats, 'bench_file' => $fileStats];
    if ($hasRedis) {
        $chunkStores['bench_redis'] = $redisStats;
    }
    if ($hasDynamoDb) {
        $chunkStores['bench_dynamodb'] = $dynamodbStats;
    }
    if ($hasMongoDb) {
        $chunkStores['bench_mongodb'] = $mongodbStats;
    }
    foreach ($chunkStores as $storeName => $storeStats) {
        config([
            'flowfield.cache.store' => $storeName,
            'flowfield.cache.batch_size' => 100,
            'flowfield.l1_cache' => false,
        ]);
        $resetAll();
        FlowFieldCache::warmBatch($chunkCustomers, ['balance', 'entry_count'], false);
        FlowFieldCache::flushL1();
        $storeStats->reset();
        $db->flushQueryLog();
        $m = Metrics::start();
        FlowFieldCache::warmBatch($chunkCustomers, ['balance', 'entry_count'], true);
        $resChunk = Metrics::stop($m, count($chunkCustomers) * 2) + Metrics::queryLogSummary('bench') + ['cache' => $storeStats->toArray()];
        $results['scenarios']["s02b_warm_batch_205_{$storeName}"] = $resChunk;
        $assert("205-model warmBatch(onlyMissing) on {$storeName} uses 0 SQL", $resChunk['query_count'] === 0, "queries={$resChunk['query_count']}");
        $assert("205-model warmBatch(onlyMissing) on {$storeName} chunks 8 many() calls / 616 keys", $storeStats->manyCalls === 8 && $storeStats->manyKeys === 616 && $storeStats->manyHits === 616 && $storeStats->manyMisses === 0, json_encode($storeStats->toArray()));
    }

    // L1 eviction pressure check (l1_max_entries = 20 across 200 reads)
    config(['flowfield.cache.store' => 'bench_array', 'flowfield.tag_based' => true, 'flowfield.l1_cache' => true, 'flowfield.l1_max_entries' => 20]);
    $resetAll();
    foreach ($customers as $c) {
        $c->balance;
    }
    $l1AfterPressure = Metrics::l1Count();
    $results['scenarios']['s02_l1_eviction_pressure'] = ['l1_entries_after_100_writes' => $l1AfterPressure, 'l1_max_entries' => 20];
    $assert('L1 max_entries bound enforced', $l1AfterPressure === 20, "entries={$l1AfterPressure}");

    // -------------------------------------------------------------------------
    // Scenario 3: All 7 methods, distinct, all where operators, cacheKey, ttl:0
    // -------------------------------------------------------------------------
    config(['flowfield.cache.store' => 'bench_array', 'flowfield.tag_based' => true, 'flowfield.l1_cache' => true, 'flowfield.l1_max_entries' => 500]);
    $resetAll();
    $c1 = BenchCustomer::find(1);
    $fields = [
        'balance', 'custom_key_balance', 'live_balance', 'short_ttl_balance',
        'entry_count', 'avg_entry', 'avg_alias_entry', 'distinct_amount_sum', 'distinct_amount_avg',
        'min_entry', 'max_entry', 'has_entries', 'has_no_entries',
        'distinct_type_count', 'positive_balance', 'large_entry_count',
        'small_entry_count', 'upto_entry_count', 'non_zero_count',
        'non_credit_count', 'invoice_like_count', 'mid_range_count',
        'not_in_type_count', 'not_between_amount_count', 'date_created_count',
        'active_entry_count', 'voided_total', 'invoice_or_fee_count',
    ];

    $m = Metrics::start();
    $vals = [];
    foreach ($fields as $f) {
        $vals[$f] = $c1->{$f};
    }
    $s3Cold = Metrics::stop($m, count($fields)) + Metrics::queryLogSummary('bench') + ['cache' => $arrayStats->toArray()];

    // Verify exact values against direct SQL
    $expectedSum = (float) $db->table('bench_lines')->where('customer_id', 1)->whereNull('deleted_at')->sum('amount');
    $expectedCount = (int) $db->table('bench_lines')->where('customer_id', 1)->whereNull('deleted_at')->count();
    $expectedDistinct = (int) $db->table('bench_lines')->where('customer_id', 1)->whereNull('deleted_at')->distinct()->count('type');
    $expectedDistinctSum = (float) $db->table('bench_lines')->where('customer_id', 1)->whereNull('deleted_at')->distinct()->sum('amount');
    $expectedDistinctAvg = (float) $db->table('bench_lines')->where('customer_id', 1)->whereNull('deleted_at')->distinct()->avg('amount');
    $expectedNotIn = (int) $db->table('bench_lines')->where('customer_id', 1)->whereNull('deleted_at')->whereNotIn('type', ['credit'])->count();
    $expectedNotBetween = (int) $db->table('bench_lines')->where('customer_id', 1)->whereNull('deleted_at')->whereNotBetween('amount', [100, 999])->count();
    $expectedDate = (int) $db->table('bench_lines')->where('customer_id', 1)->whereNull('deleted_at')->whereDate('created_at', '>=', '2020-01-01')->count();
    $assert('All 7 methods sum exact', abs((float) $vals['balance'] - $expectedSum) < 0.01, "got={$vals['balance']} exp={$expectedSum}");
    $assert('All 7 methods count exact', (int) $vals['entry_count'] === $expectedCount);
    $assert('Distinct count exact', (int) $vals['distinct_type_count'] === $expectedDistinct);
    $assert('Exists boolean true', $vals['has_entries'] === true);
    $assert('doesnt_exist boolean false', $vals['has_no_entries'] === false);
    $assert('average alias matches avg', abs((float) $vals['avg_alias_entry'] - (float) $vals['avg_entry']) < 0.001);
    $assert('Distinct sum exact', abs((float) $vals['distinct_amount_sum'] - $expectedDistinctSum) < 0.01, "got={$vals['distinct_amount_sum']} exp={$expectedDistinctSum}");
    $assert('Distinct avg exact', abs((float) $vals['distinct_amount_avg'] - $expectedDistinctAvg) < 0.01, "got={$vals['distinct_amount_avg']} exp={$expectedDistinctAvg}");
    $assert('not_in filter exact', (int) $vals['not_in_type_count'] === $expectedNotIn);
    $assert('not_between filter exact', (int) $vals['not_between_amount_count'] === $expectedNotBetween);
    $assert('date filter exact', (int) $vals['date_created_count'] === $expectedDate);
    $assert('Custom cacheKey matches balance', abs((float) $vals['custom_key_balance'] - $expectedSum) < 0.01);

    $db->flushQueryLog();
    $arrayStats->reset();
    $m = Metrics::start();
    $live1 = $c1->live_balance;
    $live2 = $c1->live_balance;
    $liveQ = Metrics::queryLogSummary('bench');
    $liveQueries = $liveQ['query_count'];
    $s3Live = Metrics::stop($m, 2) + $liveQ + ['cache' => $arrayStats->toArray()];
    $assert('ttl:0 bypasses cache on every read', $liveQueries === 2 && abs((float) $live1 - $expectedSum) < 0.01 && abs((float) $live2 - $expectedSum) < 0.01, "queries={$liveQueries}");

    $customKey = FlowFieldCache::buildKey($c1, 'bal');
    $assert('Custom cacheKey stored in cache', FlowFieldCache::get($c1, 'bal') !== null, "key={$customKey}");

    $encodedKey = FlowFieldCache::buildKeyFromParts(BenchCustomer::class, 'tenant:42', 'sum%1', 'conn:a');
    $assert(
        'Connection-scoped delimiter encoding',
        preg_match('/^ffbench:e[0-9a-f]{16}:conn%3Aa:bench_customers:tenant%3A42:e[0-9a-f]{16}:sum%251$/', $encodedKey) === 1,
        $encodedKey
    );

    $results['scenarios']['s03_all_methods_cold'] = $s3Cold;
    $results['scenarios']['s03_ttl_zero_bypass'] = $s3Live;

    // -------------------------------------------------------------------------
    // Scenario 4: ofMany on HasOneOrMany and MorphOneOrMany (+ morphMap)
    // -------------------------------------------------------------------------
    $resetAll();
    $post = BenchPost::find(1);
    $video = BenchVideo::find(1);

    $m = Metrics::start();
    $ofManyResults = [
        'cust_latest' => $c1->latest_entry_type,
        'cust_oldest' => $c1->oldest_entry_type,
        'cust_max' => $c1->max_entry_amount,
        'cust_min' => $c1->min_entry_amount,
        'cust_largest_type' => $c1->type_of_largest_entry,
        'cust_latest_invoice_amt' => $c1->latest_invoice_amount,
        'post_latest' => $post->latest_comment_body,
        'post_oldest' => $post->oldest_comment_body,
        'post_longest' => $post->longest_comment_body,
        'post_short_latest' => $post->short_latest_comment,
        'video_latest' => $video->latest_comment_body,
    ];
    $results['scenarios']['s04_of_many_has_and_morph'] = Metrics::stop($m, count($ofManyResults)) + Metrics::queryLogSummary('bench') + ['cache' => $arrayStats->toArray()];

    $expectedPostLatest = $db->table('bench_comments')->where('commentable_type', 'bench_post')->where('commentable_id', 1)->orderByDesc('id')->value('body');
    $expectedPostLongest = $db->table('bench_comments')->where('commentable_type', 'bench_post')->where('commentable_id', 1)->orderByDesc('length')->orderByDesc('id')->value('body');
    $expectedPostShortLatest = $db->table('bench_comments')->where('commentable_type', 'bench_post')->where('commentable_id', 1)->where('length', '<', 30)->orderByDesc('id')->value('body');
    $expectedCustLatestInv = $db->table('bench_lines')->where('customer_id', 1)->whereNull('deleted_at')->where('type', 'invoice')->orderByDesc('id')->value('amount');

    $assert('Morph ofMany latest isolated', $ofManyResults['post_latest'] === $expectedPostLatest);
    $assert('Morph ofMany longest exact', $ofManyResults['post_longest'] === $expectedPostLongest);
    $assert('Morph ofMany + where exact', $ofManyResults['post_short_latest'] === $expectedPostShortLatest);
    $assert('HasMany ofMany + where exact', abs((float) $ofManyResults['cust_latest_invoice_amt'] - (float) $expectedCustLatestInv) < 0.01);
    $assert('Morph video isolated from post', str_starts_with((string) $ofManyResults['video_latest'], 'V-'));

    // -------------------------------------------------------------------------
    // Scenario 5: getFlowFieldValues() bulk read vs individual attribute access
    // -------------------------------------------------------------------------
    $bulkFields = ['balance', 'entry_count', 'avg_entry', 'min_entry', 'max_entry', 'has_entries', 'distinct_type_count', 'positive_balance', 'voided_total', 'latest_entry_type'];
    $resetAll();
    $m = Metrics::start();
    foreach ($customers as $c) {
        $c->getFlowFieldValues(...$bulkFields);
    }
    $results['scenarios']['s05_bulk_get_values_cold'] = Metrics::stop($m, count($customers) * count($bulkFields)) + Metrics::queryLogSummary('bench') + ['cache' => $arrayStats->toArray()];

    $db->flushQueryLog();
    $arrayStats->reset();
    $m = Metrics::start();
    foreach ($customers as $c) {
        $c->getFlowFieldValues(...$bulkFields);
    }
    $results['scenarios']['s05_bulk_get_values_warm_l1'] = Metrics::stop($m, count($customers) * count($bulkFields)) + Metrics::queryLogSummary('bench') + ['cache' => $arrayStats->toArray()];

    $resetAll();
    $m = Metrics::start();
    foreach ($customers as $c) {
        foreach ($bulkFields as $f) {
            $c->{$f};
        }
    }
    $results['scenarios']['s05_individual_access_cold'] = Metrics::stop($m, count($customers) * count($bulkFields)) + Metrics::queryLogSummary('bench') + ['cache' => $arrayStats->toArray()];

    // -------------------------------------------------------------------------
    // Scenario 6: scopeWithFlowFields() N x F scaling curve (per --scale workload)
    // -------------------------------------------------------------------------
    $withLimits = $wl['with_flow_fields_limits'];
    foreach ($withLimits as $limit) {
        $resetAll();
        $m = Metrics::start();
        $rows = BenchCustomer::query()->limit($limit)->withFlowFields('balance', 'entry_count', 'avg_entry', 'has_entries', 'latest_entry_type')->get();
        $results['scenarios']["s06_with_flow_fields_n{$limit}"] = Metrics::stop($m, $limit * 5) + Metrics::queryLogSummary('bench') + ['cache' => $arrayStats->toArray()];
        $assert("withFlowFields N={$limit} count", $rows->count() === $limit);
    }

    // Grouped calculateBatch() on BelongsToMany, HasManyThrough, and HasOneThrough
    $extCustCount = (int) $wl['ext_batch_customers'];
    $extCustomers = BenchCustomer::orderBy('id')->limit($extCustCount)->get();
    $extBatchKey = "s06b_extended_batch_{$extCustCount}";
    $resetAll();
    $extDefs = BenchCustomer::getFlowFieldDefinitions();
    $extBatchSubset = [
        'tag_weight' => $extDefs['tag_weight'],
        'tag_count' => $extDefs['tag_count'],
        'task_points' => $extDefs['task_points'],
        'primary_task_points' => $extDefs['primary_task_points'],
    ];
    $m = Metrics::start();
    $extBatchRows = FlowFieldCalculator::calculateBatch($extCustomers->all(), $extBatchSubset);
    $extBatchLog = $db->getQueryLog();
    $results['scenarios'][$extBatchKey] = Metrics::stop($m, $extCustomers->count() * count($extBatchSubset)) + Metrics::queryLogSummary('bench');
    $noPivotLeak = true;
    foreach ($extBatchLog as $entry) {
        if (str_contains(strtolower($entry['query']), 'pivot_')) {
            $noPivotLeak = false;
        }
    }
    $assert('Extended calculateBatch (BTM/HMT/HOT) uses 3 grouped queries without pivot_', count($extBatchLog) === 3 && $noPivotLeak && count($extBatchRows) === $extCustomers->count(), 'queries='.count($extBatchLog));

    // -------------------------------------------------------------------------
    // Scenario 7: scopeOrderByFlowField() across all relation types + EXPLAIN
    // -------------------------------------------------------------------------
    $orderLimit = (int) $wl['order_limit'];
    $orderCases = [
        'has_many_sum' => fn () => BenchCustomer::orderByFlowField('balance', 'desc')->limit($orderLimit)->get(),
        'has_many_doesnt_exist' => fn () => BenchCustomer::orderByFlowField('has_no_entries', 'desc')->limit($orderLimit)->get(),
        'has_many_distinct_sum' => fn () => BenchCustomer::orderByFlowField('distinct_amount_sum', 'desc')->limit($orderLimit)->get(),
        'morph_many_count' => fn () => BenchPost::orderByFlowField('comment_count', 'desc')->limit($orderLimit)->get(),
        'self_referencing_count' => fn () => BenchCustomer::orderByFlowField('referral_count', 'desc')->limit($orderLimit)->get(),
        'belongs_to_many_sum' => fn () => BenchCustomer::orderByFlowField('tag_weight', 'desc')->limit($orderLimit)->get(),
        'has_many_through_sum' => fn () => BenchCustomer::orderByFlowField('task_points', 'desc')->limit($orderLimit)->get(),
        'has_one_through_sum' => fn () => BenchCustomer::orderByFlowField('primary_task_points', 'desc')->limit($orderLimit)->get(),
        'lookup_of_many_latest' => fn () => BenchCustomer::orderByFlowField('latest_entry_type', 'desc')->limit($orderLimit)->get(),
        'lookup_of_many_max_col' => fn () => BenchCustomer::orderByFlowField('type_of_largest_entry', 'desc')->limit($orderLimit)->get(),
        'morph_lookup_of_many' => fn () => BenchPost::orderByFlowField('longest_comment_body', 'desc')->limit($orderLimit)->get(),
    ];

    $baselineOrderIds = [];
    foreach ($orderCases as $caseName => $fn) {
        $resetAll();
        $m = Metrics::start();
        $rows = $fn();
        $qLog = $db->getQueryLog();
        $qSum = Metrics::queryLogSummary('bench');
        $plan = [];
        if (! empty($qLog)) {
            $plan = BenchDriver::explain($db, $driverName, $qLog[0]['query'], $qLog[0]['bindings']);
        }
        if ($caseName === 'has_many_sum') {
            $baselineOrderIds = $rows->pluck('id')->all();
        }
        $results['scenarios']["s07_order_{$caseName}"] = Metrics::stop($m, $rows->count()) + $qSum;
        $results['explain_plans'][$caseName] = $plan;
        $assert("orderByFlowField {$caseName}", $rows->count() === $orderLimit);
    }

    // Compare derived-table LEFT JOIN strategy against correlated subquery
    foreach ([
        'has_many_sum_join' => fn () => BenchCustomer::orderByFlowField('balance', 'desc')->limit($orderLimit)->get(),
        'has_many_doesnt_exist_join' => fn () => BenchCustomer::orderByFlowField('has_no_entries', 'desc')->limit($orderLimit)->get(),
        'has_many_distinct_sum_join' => fn () => BenchCustomer::orderByFlowField('distinct_amount_sum', 'desc')->limit($orderLimit)->get(),
        'morph_many_count_join' => fn () => BenchPost::orderByFlowField('comment_count', 'desc')->limit($orderLimit)->get(),
    ] as $caseName => $fn) {
        config(['flowfield.order_by_strategy' => 'join']);
        $resetAll();
        $m = Metrics::start();
        $rows = $fn();
        $qLog = $db->getQueryLog();
        $qSum = Metrics::queryLogSummary('bench');
        $plan = ! empty($qLog) ? BenchDriver::explain($db, $driverName, $qLog[0]['query'], $qLog[0]['bindings']) : [];
        $results['scenarios']["s07_order_{$caseName}"] = Metrics::stop($m, $rows->count()) + $qSum;
        $results['explain_plans'][$caseName] = $plan;
        $assert("orderByFlowField {$caseName}", $rows->count() === $orderLimit);
    }

    // Verify per-attribute and per-scope orderByStrategy overrides (scope > attribute > config)
    $overrideCases = [
        'has_many_sum_attr_join' => [
            'config' => 'subquery',
            'expect_join' => true,
            'fn' => fn () => BenchOrderStrategyCustomer::orderByFlowField('balance_join_attr', 'desc')->limit($orderLimit)->get(),
        ],
        'has_many_sum_attr_subquery' => [
            'config' => 'join',
            'expect_join' => false,
            'fn' => fn () => BenchOrderStrategyCustomer::orderByFlowField('balance_subquery_attr', 'desc')->limit($orderLimit)->get(),
        ],
        'has_many_sum_scope_join' => [
            'config' => 'subquery',
            'expect_join' => true,
            'fn' => fn () => BenchOrderStrategyCustomer::orderByFlowField('balance_subquery_attr', 'desc', 'join')->limit($orderLimit)->get(),
        ],
        'has_many_sum_scope_subquery' => [
            'config' => 'join',
            'expect_join' => false,
            'fn' => fn () => BenchOrderStrategyCustomer::orderByFlowField('balance_join_attr', 'desc', 'subquery')->limit($orderLimit)->get(),
        ],
    ];
    foreach ($overrideCases as $caseName => $spec) {
        config(['flowfield.order_by_strategy' => $spec['config']]);
        $resetAll();
        $m = Metrics::start();
        $rows = ($spec['fn'])();
        $qLog = $db->getQueryLog();
        $qSum = Metrics::queryLogSummary('bench');
        $sql = strtolower($qLog[0]['query'] ?? '');
        $hasJoin = str_contains($sql, 'left join');
        $plan = ! empty($qLog) ? BenchDriver::explain($db, $driverName, $qLog[0]['query'], $qLog[0]['bindings']) : [];
        $results['scenarios']["s07_order_{$caseName}"] = Metrics::stop($m, $rows->count()) + $qSum;
        $results['explain_plans'][$caseName] = $plan;
        $assert(
            "orderByStrategy {$caseName} precedence and parity",
            $rows->count() === $orderLimit && $hasJoin === $spec['expect_join'] && $rows->pluck('id')->all() === $baselineOrderIds,
            'left_join='.($hasJoin ? 'yes' : 'no')." queries={$qSum['query_count']}"
        );
    }

    // Global config 'join' supports aggregate relations (including BelongsToMany/Through)
    // and falls back to 'subquery' for lookup/ofMany fields.
    config(['flowfield.order_by_strategy' => 'join']);
    $fallbackOk = true;
    $fallbackDetail = '';
    foreach (['latest_entry_type'] as $nonJoinField) {
        $db->flushQueryLog();
        $rows = BenchCustomer::orderByFlowField($nonJoinField, 'desc')->limit(5)->get();
        $sql = strtolower($db->getQueryLog()[0]['query'] ?? '');
        if ($rows->count() !== 5 || str_contains($sql, 'left join')) {
            $fallbackOk = false;
            $fallbackDetail = "field={$nonJoinField}";
            break;
        }
    }
    foreach (['tag_weight', 'task_points', 'primary_task_points'] as $extendedJoinField) {
        $db->flushQueryLog();
        $rows = BenchCustomer::orderByFlowField($extendedJoinField, 'desc')->limit(5)->get();
        $sql = strtolower($db->getQueryLog()[0]['query'] ?? '');
        if ($rows->count() !== 5 || ! str_contains($sql, 'left join')) {
            $fallbackOk = false;
            $fallbackDetail = "field={$extendedJoinField}";
            break;
        }
    }
    $assert("Global order_by_strategy='join' uses join on extended relations and falls back on lookup", $fallbackOk, $fallbackDetail);

    // Explicit invalid values and explicit 'join' on lookup/ofMany throw InvalidArgumentException
    config(['flowfield.order_by_strategy' => 'subquery']);
    $throwsOk = true;
    $throwsFailed = '';
    $throwChecks = [
        'scope_typo' => fn () => BenchCustomer::orderByFlowField('balance', 'desc', 'joiin')->limit(1)->get(),
        'scope_join_lookup' => fn () => BenchCustomer::orderByFlowField('latest_entry_type', 'desc', 'join')->limit(1)->get(),
        'attr_typo' => fn () => FlowFieldDefinition::fromAttribute('x', new FlowField(method: 'sum', relation: 'directLines', column: 'amount', orderByStrategy: 'joiin')),
        'attr_join_lookup' => fn () => FlowFieldDefinition::fromAttribute('x', new FlowField(method: 'lookup', relation: 'directLines', column: 'type', ofMany: 'latest', orderByStrategy: 'join')),
    ];
    foreach ($throwChecks as $label => $call) {
        $threw = false;
        try {
            $call();
        } catch (InvalidArgumentException) {
            $threw = true;
        }
        if (! $threw) {
            $throwsOk = false;
            $throwsFailed = $label;
            break;
        }
    }
    $assert('orderByStrategy rejects typos and explicit join on non-join fields', $throwsOk, $throwsFailed);
    config(['flowfield.order_by_strategy' => 'subquery']);

    // -------------------------------------------------------------------------
    // Scenario 8: Write/invalidation paths, auto_warm, transactions, SoftDeletes
    // -------------------------------------------------------------------------
    foreach ([false, true] as $autoWarm) {
        config(['flowfield.auto_warm' => $autoWarm, 'flowfield.cache.store' => 'bench_array', 'flowfield.tag_based' => true]);
        $resetAll();
        $cust = BenchCustomer::find(1);
        $order = BenchOrder::where('customer_id', 1)->first();
        $beforeBal = (float) $cust->balance;
        $arrayStats->reset();
        $db->flushQueryLog();

        $m = Metrics::start();
        $newLine = BenchLine::create([
            'order_id' => $order->id, 'customer_id' => 1, 'type' => 'invoice',
            'reference' => 'INV-BENCH-NEW', 'amount' => 123.45, 'notes' => 'initial',
        ]);
        $newLine->update(['notes' => 'irrelevant edit']); // skipped
        $newLine->update(['amount' => 200.00]); // relevant
        $newLine->delete(); // soft delete
        $newLine->restore(); // restore
        $newLine->update(['customer_id' => 2]); // FK reassign
        $newLine->forceDelete();

        $key = 's08_writes_autowarm_'.($autoWarm ? 'on' : 'off');
        $results['scenarios'][$key] = Metrics::stop($m, 7) + Metrics::queryLogSummary('bench') + ['cache' => $arrayStats->toArray()];
        $assert('Writes auto_warm='.($autoWarm ? 'on' : 'off').' restored exact balance', abs((float) $cust->fresh()->balance - $beforeBal) < 0.01);
    }

    // Morph reassignment with morphMap alias
    config(['flowfield.auto_warm' => false]);
    $resetAll();
    $p2 = BenchPost::find(2);
    $v2 = BenchVideo::find(2);
    $p2Count = (int) $p2->comment_count;
    $v2Count = (int) $v2->comment_count;
    $comment = BenchComment::create([
        'commentable_type' => 'bench_post', 'commentable_id' => 2,
        'body' => 'Morph alias move', 'length' => 16,
    ]);
    $assert('morphMap create invalidates post', (int) $p2->fresh()->comment_count === $p2Count + 1);
    $comment->update(['commentable_type' => 'bench_video', 'commentable_id' => 2]);
    $assert('morphMap reassign invalidates old post & new video', (int) $p2->fresh()->comment_count === $p2Count && (int) $v2->fresh()->comment_count === $v2Count + 1);
    $comment->delete();

    // Irrelevant column skip verification (restore notes so persistent seed DB stays clean)
    $resetAll();
    $l1 = BenchLine::first();
    $origNotes = $l1->notes;
    $cTarget = BenchCustomer::find($l1->customer_id);
    $cTarget->balance;
    $arrayStats->reset();
    $l1->update(['notes' => 'note-change-'.mt_rand(1, 9999)]);
    $assert('Irrelevant column update skips invalidation', $arrayStats->tagFlush === 0 && $arrayStats->forget === 0, "tagFlush={$arrayStats->tagFlush}");
    $l1->update(['notes' => $origNotes]);

    // DB::transaction rollback preserves cache (even with auto_warm: true)
    config(['flowfield.auto_warm' => true]);
    $resetAll();
    $custTx = BenchCustomer::find(3);
    $origTxBal = (float) $custTx->balance;
    $orderTx = BenchOrder::where('customer_id', 3)->first();
    try {
        DB::connection('bench')->transaction(function () use ($orderTx): void {
            BenchLine::create([
                'order_id' => $orderTx->id, 'customer_id' => 3, 'type' => 'invoice',
                'reference' => 'INV-ROLLBACK', 'amount' => 99999,
            ]);
            throw new RuntimeException('Rollback bench');
        });
    } catch (RuntimeException) {
    }
    $assert('Transaction rollback preserves cache with auto_warm', abs((float) FlowFieldCache::get($custTx, 'balance') - $origTxBal) < 0.01);
    config(['flowfield.auto_warm' => false]);

    // Scenario 8b: Relationship write helpers (version-guarded for Laravel 10-13)
    $resetAll();
    $rwCust1 = BenchCustomer::find(1);
    $rwCust2 = BenchCustomer::find(2);
    $rwOrder1 = BenchOrder::where('customer_id', 1)->first();
    $rwBal1 = (float) $rwCust1->balance;
    $rwBal2 = (float) $rwCust2->balance;
    $arrayStats->reset();
    $db->flushQueryLog();
    $rwOps = 0;

    $m = Metrics::start();
    $rwLine = $rwCust1->directLines()->firstOrCreate(
        ['reference' => 'INV-BENCH-RW'],
        ['order_id' => $rwOrder1->id, 'type' => 'invoice', 'amount' => 10.00]
    );
    $rwOps++;
    $rwCust1->directLines()->updateOrCreate(
        ['reference' => 'INV-BENCH-RW'],
        ['order_id' => $rwOrder1->id, 'type' => 'invoice', 'amount' => 25.00]
    );
    $rwOps++;
    $expectedDelta = 25.00;
    if (method_exists(HasOneOrMany::class, 'incrementOrCreate')) {
        $rwCust1->directLines()->incrementOrCreate(['reference' => 'INV-BENCH-RW'], 'amount', 10, 5);
        $expectedDelta += 5.00;
        $rwOps++;
    }
    $rwLine->refresh();
    $rwLine->increment('amount', 10);
    $expectedDelta += 10.00;
    $rwOps++;
    $rwLine->decrement('amount', 4);
    $expectedDelta -= 4.00;
    $rwOps++;
    if (method_exists(Model::class, 'incrementEach')) {
        $rwLine->incrementEach(['amount' => 6]);
        $rwLine->decrementEach(['amount' => 2]);
        $expectedDelta += 4.00;
        $rwOps += 2;
    }
    $rwLine->customer()->associate($rwCust2)->save();
    $rwOps++;
    $rwCust2AfterAssoc = (float) $rwCust2->fresh()->balance;
    $rwCust1AfterAssoc = (float) $rwCust1->fresh()->balance;
    $rwLine->customer()->associate($rwCust1)->save();
    $rwOps++;
    $rwCust1AfterBack = (float) $rwCust1->fresh()->balance;
    $rwLine->forceDelete();
    $rwOps++;

    $results['scenarios']['s08b_relationship_writes'] = Metrics::stop($m, $rwOps) + Metrics::queryLogSummary('bench') + ['cache' => $arrayStats->toArray()];
    $assert(
        'Relationship write helpers invalidate parents (associate/counters/upserts)',
        abs($rwCust1AfterAssoc - $rwBal1) < 0.01
            && abs($rwCust2AfterAssoc - ($rwBal2 + $expectedDelta)) < 0.01
            && abs($rwCust1AfterBack - ($rwBal1 + $expectedDelta)) < 0.01
            && abs((float) $rwCust1->fresh()->balance - $rwBal1) < 0.01,
        "delta={$expectedDelta}"
    );

    // Scenario 8c: Custom MorphPivot attach/sync(deferred)/detach (covers MorphPivot::$morphClass fallback)
    $schema->dropIfExists('bench_taggables');
    $schema->create('bench_taggables', function (Blueprint $t): void {
        $t->foreignId('tag_id')->constrained('bench_tags');
        $t->morphs('taggable');
        $t->integer('score')->default(1);
        $t->timestamps();
    });
    $resetAll();
    $mpPost = BenchMorphPivotPost::find(1);
    $mpTagA = BenchPivotTag::find(1);
    $mpTagB = BenchPivotTag::find(2);
    $mpPostBefore = (int) $mpPost->pivot_tag_count;
    $mpTagABefore = (int) $mpTagA->pivot_post_count;
    $mpTagBBefore = (int) $mpTagB->pivot_post_count;
    $arrayStats->reset();
    $db->flushQueryLog();

    $m = Metrics::start();
    $mpPost->tags()->attach($mpTagA->id, ['score' => 3]);
    $mpAfterAttachPost = (int) $mpPost->fresh()->pivot_tag_count;
    $mpAfterAttachTagA = (int) $mpTagA->fresh()->pivot_post_count;
    FlowFieldBatch::defer(function () use ($mpPost, $mpTagB): void {
        $mpPost->tags()->sync([$mpTagB->id => ['score' => 9]]);
    });
    $mpAfterSyncTagA = (int) $mpTagA->fresh()->pivot_post_count;
    $mpAfterSyncTagB = (int) $mpTagB->fresh()->pivot_post_count;
    $mpPost->tags()->detach($mpTagB->id);
    $mpAfterDetachPost = (int) $mpPost->fresh()->pivot_tag_count;
    $mpAfterDetachTagB = (int) $mpTagB->fresh()->pivot_post_count;

    $results['scenarios']['s08c_morph_pivot_writes'] = Metrics::stop($m, 3) + Metrics::queryLogSummary('bench') + ['cache' => $arrayStats->toArray()];
    $schema->dropIfExists('bench_taggables');
    $assert(
        'Custom MorphPivot attach/sync/detach invalidates morph and tag parents',
        $mpAfterAttachPost === $mpPostBefore + 1
            && $mpAfterAttachTagA === $mpTagABefore + 1
            && $mpAfterSyncTagA === $mpTagABefore
            && $mpAfterSyncTagB === $mpTagBBefore + 1
            && $mpAfterDetachPost === $mpPostBefore
            && $mpAfterDetachTagB === $mpTagBBefore
    );

    // -------------------------------------------------------------------------
    // Scenario 9: Multi-hop (4-level Line -> Order -> Customer -> Org) & Cycle
    // -------------------------------------------------------------------------
    foreach ([0, 5] as $maxDepth) {
        config(['flowfield.max_invalidation_depth' => $maxDepth]);
        $resetAll();
        $org = BenchOrg::find(1);
        $cust = BenchCustomer::where('org_id', 1)->first();
        $order = BenchOrder::where('customer_id', $cust->id)->first();
        $origOrderCount = (int) $org->order_count;
        $origOrderTotal = (float) $order->total_amount;

        $db->flushQueryLog();
        $arrayStats->reset();
        $m = Metrics::start();
        $newOrder = BenchOrder::create(['customer_id' => $cust->id, 'order_no' => "ORD-MH-{$maxDepth}"]);
        $mhLine = BenchLine::create([
            'order_id' => $newOrder->id, 'customer_id' => $cust->id,
            'type' => 'invoice', 'reference' => "INV-MH-{$maxDepth}", 'amount' => 55,
        ]);
        $results['scenarios']["s09_multihop_depth_{$maxDepth}"] = Metrics::stop($m, 2) + Metrics::queryLogSummary('bench') + ['cache' => $arrayStats->toArray()];

        $freshOrgCount = (int) $org->fresh()->order_count;
        if ($maxDepth === 0) {
            $assert('max_invalidation_depth=0 skips grandparent Org', $freshOrgCount === $origOrderCount, "got={$freshOrgCount} orig={$origOrderCount}");
        } else {
            $assert('max_invalidation_depth=5 invalidates grandparent Org', $freshOrgCount === $origOrderCount + 1, "got={$freshOrgCount} exp=".($origOrderCount + 1));
        }

        $mhLine->forceDelete();
        $newOrder->forceDelete();
    }

    // Cycle A <-> B termination
    config(['flowfield.max_invalidation_depth' => 5]);
    $resetAll();
    $n1 = BenchCycleNode::find(1);
    $n2 = BenchCycleNode::find(2);
    $m = Metrics::start();
    $n2->update(['parent_id' => $n1->id]);
    $n1->update(['parent_id' => $n2->id]);
    $results['scenarios']['s09_cycle_guard'] = Metrics::stop($m, 2) + Metrics::queryLogSummary('bench');
    $assert('Cycle guard A<->B terminates', (int) $n1->fresh()->child_count === 1 && (int) $n2->fresh()->child_count === 1);
    $n1->update(['parent_id' => null]);
    $n2->update(['parent_id' => null]);

    // -------------------------------------------------------------------------
    // Scenario 10: Mass writes (unbatched vs defer vs DB::table+record vs invalidateMany)
    // -------------------------------------------------------------------------
    $bulkCount = (int) $wl['bulk_writes'];
    $sqlTargetCount = (int) $wl['sql_record_customers'];
    $failOpenReads = (int) $wl['fail_open_reads'];
    $massUnbatchedKey = "s10_mass_unbatched_{$bulkCount}";
    $massDeferKey = "s10_mass_batch_defer_{$bulkCount}";
    $massSqlKey = "s10_mass_sql_plus_record_{$sqlTargetCount}";
    $invManyKey = "s10_invalidate_many_{$sqlTargetCount}_dedup";
    $failOpenKey = "s11_fail_open_true_{$failOpenReads}";
    $redisUnbatchedKey = "s13_redis_mass_unbatched_{$bulkCount}";
    $redisDeferKey = "s13_redis_mass_batch_defer_{$bulkCount}";
    $orderForBulk = BenchOrder::where('customer_id', 10)->first();

    // Unbatched
    $resetAll();
    $cBulk = BenchCustomer::find(10);
    $cBulk->balance;
    $orderForBulk->total_amount;
    $arrayStats->reset();
    $db->flushQueryLog();
    $m = Metrics::start();
    $createdIds = [];
    for ($i = 0; $i < $bulkCount; $i++) {
        $createdIds[] = BenchLine::create([
            'order_id' => $orderForBulk->id, 'customer_id' => 10,
            'type' => 'fee', 'reference' => "FEE-UB-{$i}", 'amount' => 1,
        ])->id;
    }
    $results['scenarios'][$massUnbatchedKey] = Metrics::stop($m, $bulkCount) + Metrics::queryLogSummary('bench') + ['cache' => $arrayStats->toArray()];
    $db->table('bench_lines')->whereIn('id', $createdIds)->delete();

    // FlowFieldBatch::defer() nested
    $resetAll();
    $cBulk->balance;
    $orderForBulk->total_amount;
    $arrayStats->reset();
    $db->flushQueryLog();
    $m = Metrics::start();
    $createdIds = [];
    FlowFieldBatch::defer(function () use ($bulkCount, $orderForBulk, &$createdIds): void {
        FlowFieldBatch::defer(function () use ($bulkCount, $orderForBulk, &$createdIds): void {
            for ($i = 0; $i < $bulkCount; $i++) {
                $createdIds[] = BenchLine::create([
                    'order_id' => $orderForBulk->id, 'customer_id' => 10,
                    'type' => 'fee', 'reference' => "FEE-BD-{$i}", 'amount' => 1,
                ])->id;
            }
        });
    });
    $results['scenarios'][$massDeferKey] = Metrics::stop($m, $bulkCount) + Metrics::queryLogSummary('bench') + ['cache' => $arrayStats->toArray()];
    $assert('Batch defer deduplicates invalidations', $arrayStats->tagFlush <= 4, "tagFlush={$arrayStats->tagFlush}");
    $db->table('bench_lines')->whereIn('id', $createdIds)->delete();

    // DB::table()->update() + FlowFieldBatch::record()
    $resetAll();
    $targetIds = range(1, $sqlTargetCount);
    foreach ($targetIds as $tid) {
        BenchCustomer::find($tid)->balance;
    }
    $arrayStats->reset();
    $db->flushQueryLog();
    $m = Metrics::start();
    FlowFieldBatch::defer(function () use ($db, $targetIds): void {
        $db->table('bench_lines')->whereIn('customer_id', $targetIds)->update(['notes' => 'bulk-sql']);
        foreach ($targetIds as $tid) {
            FlowFieldBatch::record(BenchCustomer::class, $tid);
        }
    });
    $results['scenarios'][$massSqlKey] = Metrics::stop($m, $sqlTargetCount) + Metrics::queryLogSummary('bench') + ['cache' => $arrayStats->toArray()];

    // FlowFieldCache::invalidateMany()
    $resetAll();
    foreach ($targetIds as $tid) {
        BenchCustomer::find($tid)->balance;
    }
    $arrayStats->reset();
    $db->flushQueryLog();
    $m = Metrics::start();
    FlowFieldCache::invalidateMany(BenchCustomer::class, array_merge($targetIds, $targetIds));
    $results['scenarios'][$invManyKey] = Metrics::stop($m, $sqlTargetCount) + Metrics::queryLogSummary('bench') + ['cache' => $arrayStats->toArray()];
    $assert("invalidateMany rotates epoch for all {$sqlTargetCount} records once each", $arrayStats->forever === $sqlTargetCount && $arrayStats->tagFlush === 0, "forever={$arrayStats->forever} tagFlush={$arrayStats->tagFlush}");

    // -------------------------------------------------------------------------
    // Scenario 11: fail_open true vs false + untagged flush() LogicException
    // -------------------------------------------------------------------------
    config(['flowfield.cache.store' => 'bench_fail', 'flowfield.tag_based' => false, 'flowfield.l1_cache' => false, 'flowfield.fail_open' => true]);
    $resetAll();
    $db->flushQueryLog();
    $m = Metrics::start();
    $foBal = null;
    for ($i = 0; $i < $failOpenReads; $i++) {
        $foBal = BenchCustomer::find(1)->balance;
    }
    $results['scenarios'][$failOpenKey] = Metrics::stop($m, $failOpenReads) + Metrics::queryLogSummary('bench');
    $assert('fail_open=true returns live SQL balance', abs((float) $foBal - $expectedSum) < 0.01);

    config(['flowfield.fail_open' => false]);
    FlowFieldCache::resetMemoizedState();
    $threwOutage = false;
    try {
        BenchCustomer::find(1)->balance;
    } catch (RuntimeException) {
        $threwOutage = true;
    }
    $assert('fail_open=false propagates cache exception', $threwOutage);

    config(['flowfield.cache.store' => 'bench_file', 'flowfield.tag_based' => false, 'flowfield.fail_open' => true]);
    FlowFieldCache::resetMemoizedState();
    $fileFlushOk = true;
    try {
        FlowFieldCache::flush();
    } catch (Throwable) {
        $fileFlushOk = false;
    }
    $assert('Epoch flush() succeeds on bench_file without LogicException', $fileFlushOk);

    // -------------------------------------------------------------------------
    // Scenario 12: Artisan flowfield:warm & flowfield:flush (+ --id=0 & ttl:0)
    // -------------------------------------------------------------------------
    config(['flowfield.cache.store' => 'bench_file', 'flowfield.tag_based' => false, 'flowfield.fail_open' => false, 'flowfield.l1_cache' => false]);
    $resetAll();
    $fileBeforeWarm = Metrics::dirStats($fileCacheDir);
    $m = Metrics::start();
    $itemCount = (int) $sc['items'];
    $warmKey = 's12_artisan_warm_items';
    $flushKey = 's12_artisan_flush_items';
    $exitWarm = Artisan::call('flowfield:warm', ['model' => BenchItem::class]);
    $fileAfterWarm = Metrics::dirStats($fileCacheDir);
    $results['scenarios'][$warmKey] = Metrics::stop($m, $itemCount) + Metrics::queryLogSummary('bench') + [
        'exit_code' => $exitWarm,
        'cache' => $fileStats->toArray(),
        'file_cache_before' => $fileBeforeWarm,
        'file_cache_after' => $fileAfterWarm,
    ];
    $assert('flowfield:warm exits 0', $exitWarm === 0);

    $firstItem = BenchItem::query()->orderBy('id')->first();
    $warmCheckOk = $firstItem !== null && FlowFieldCache::get($firstItem, 'inventory_qty') !== null;

    $fileStats->reset();
    $db->flushQueryLog();
    $m = Metrics::start();
    $exitFlush = Artisan::call('flowfield:flush', ['model' => BenchItem::class]);
    $fileAfterFlush = Metrics::dirStats($fileCacheDir);
    $results['scenarios'][$flushKey] = Metrics::stop($m, $itemCount) + Metrics::queryLogSummary('bench') + [
        'exit_code' => $exitFlush,
        'cache' => $fileStats->toArray(),
        'file_cache_before' => $fileAfterWarm,
        'file_cache_after' => $fileAfterFlush,
    ];
    $flushedReadIsNull = $firstItem !== null && FlowFieldCache::get($firstItem, 'inventory_qty') === null;
    $assert(
        'flowfield:flush exits 0 and rotates entity epochs without store flush',
        $exitFlush === 0 && $warmCheckOk && $flushedReadIsNull && $fileStats->forever === $itemCount && $fileStats->flush === 0,
        "forever={$fileStats->forever} flush={$fileStats->flush} files_after={$fileAfterFlush['files']}"
    );

    // ttl:0 skip & --id=0 check
    $exitSkip = Artisan::call('flowfield:warm', ['model' => BenchCustomer::class, '--id' => '1', '--field' => 'live_balance']);
    $assert('flowfield:warm skips ttl:0 field', $exitSkip === 0 && FlowFieldCache::get(BenchCustomer::find(1), 'live_balance') === null);

    BenchDriver::insertZeroCustomer($db, $driverName, $now);
    $exitZero = Artisan::call('flowfield:warm', ['model' => BenchCustomer::class, '--id' => '0', '--field' => 'balance']);
    $exitZeroFlush = Artisan::call('flowfield:flush', ['model' => BenchCustomer::class, '--id' => '0']);
    $db->table('bench_customers')->where('id', 0)->delete();
    $assert('Artisan --id=0 works on warm and flush', $exitZero === 0 && $exitZeroFlush === 0);

    // -------------------------------------------------------------------------
    // Scenario 13: Real Redis 7 tagged cache verification & benchmarks
    // -------------------------------------------------------------------------
    if ($hasRedis) {
        config([
            'flowfield.cache.store' => 'bench_redis',
            'flowfield.tag_based' => true,
            'flowfield.fail_open' => false,
            'flowfield.l1_cache' => false,
        ]);
        $resetAll();

        // Single-field tagged invalidation on real Redis
        $rc = BenchCustomer::find(1);
        $rBal = $rc->balance;
        $rCnt = $rc->entry_count;
        $rc->flushFlowFields('balance');
        $balAfter = FlowFieldCache::get($rc, 'balance');
        $cntAfter = FlowFieldCache::get($rc, 'entry_count');
        $assert(
            'Redis tagged single-field flush preserves sibling field',
            $balAfter === null && $cntAfter !== null && (int) $cntAfter === (int) $rCnt && abs((float) $rBal - $expectedSum) < 0.01,
            'bal='.($balAfter === null ? 'null' : $balAfter).' cnt='.($cntAfter === null ? 'null' : $cntAfter)
        );

        // Root-tag flush preserves unrelated app keys in the same Redis DB
        Cache::store('bench_redis')->forever('unrelated:keep', 'alive');
        FlowFieldCache::flush();
        $unrelated = Cache::store('bench_redis')->get('unrelated:keep');
        $cntAfterRootFlush = FlowFieldCache::get($rc, 'entry_count');
        $assert(
            'Redis root-tag flush preserves unrelated key',
            $unrelated === 'alive' && $cntAfterRootFlush === null,
            'unrelated='.var_export($unrelated, true).' cnt='.var_export($cntAfterRootFlush, true)
        );

        // Mass writes unbatched vs FlowFieldBatch::defer() on real Redis
        $resetAll();
        $redisOrder = BenchOrder::where('customer_id', 10)->first();
        $redisCreatedIds = [];
        $m = Metrics::start();
        for ($i = 0; $i < $bulkCount; $i++) {
            $redisCreatedIds[] = BenchLine::create([
                'order_id' => $redisOrder->id, 'customer_id' => 10,
                'type' => 'fee', 'reference' => "FEE-RU-{$i}", 'amount' => 1,
            ])->id;
        }
        $results['scenarios'][$redisUnbatchedKey] = Metrics::stop($m, $bulkCount) + Metrics::queryLogSummary('bench') + ['cache' => $redisStats->toArray()];
        $db->table('bench_lines')->whereIn('id', $redisCreatedIds)->delete();

        $resetAll();
        $redisCreatedIds = [];
        $m = Metrics::start();
        FlowFieldBatch::defer(function () use (&$redisCreatedIds, $redisOrder, $bulkCount): void {
            FlowFieldBatch::defer(function () use (&$redisCreatedIds, $redisOrder, $bulkCount): void {
                for ($i = 0; $i < $bulkCount; $i++) {
                    $redisCreatedIds[] = BenchLine::create([
                        'order_id' => $redisOrder->id, 'customer_id' => 10,
                        'type' => 'fee', 'reference' => "FEE-RD-{$i}", 'amount' => 1,
                    ])->id;
                }
            });
        });
        $results['scenarios'][$redisDeferKey] = Metrics::stop($m, $bulkCount) + Metrics::queryLogSummary('bench') + ['cache' => $redisStats->toArray()];
        $assert('Redis batch defer deduplicates epoch rotations', $redisStats->forever <= 4 && $redisStats->tagFlush === 0, "forever={$redisStats->forever} tagFlush={$redisStats->tagFlush}");
        $db->table('bench_lines')->whereIn('id', $redisCreatedIds)->delete();

        // Artisan warm/flush on real Redis
        $resetAll();
        $m = Metrics::start();
        $exitRWarm = Artisan::call('flowfield:warm', ['model' => BenchItem::class]);
        $results['scenarios']['s13_redis_artisan_warm_items'] = Metrics::stop($m, $itemCount) + Metrics::queryLogSummary('bench') + [
            'exit_code' => $exitRWarm,
            'cache' => $redisStats->toArray(),
        ];
        $assert('Redis flowfield:warm exits 0', $exitRWarm === 0);

        $redisStats->reset();
        $db->flushQueryLog();
        $m = Metrics::start();
        $exitRFlush = Artisan::call('flowfield:flush', ['model' => BenchItem::class]);
        $results['scenarios']['s13_redis_artisan_flush_items'] = Metrics::stop($m, $itemCount) + Metrics::queryLogSummary('bench') + [
            'exit_code' => $exitRFlush,
            'cache' => $redisStats->toArray(),
        ];
        $assert('Redis flowfield:flush exits 0', $exitRFlush === 0);
    }

    // -------------------------------------------------------------------------
    // Scenario 14: Concurrent shared-cache read benchmark (opt-in via --concurrency > 1)
    // -------------------------------------------------------------------------
    if ($concurrency > 1) {
        $concStore = $hasRedis ? 'bench_redis' : 'bench_file';
        config([
            'flowfield.cache.store' => $concStore,
            'flowfield.tag_based' => false,
            'flowfield.l1_cache' => false,
            'flowfield.fail_open' => false,
        ]);
        $resetAll();

        // Warm target records once before forking so workers contend on shared L2 reads.
        $concCustomers = BenchCustomer::orderBy('id')->limit($readCustCount)->get();
        $concCustomerIds = $concCustomers->pluck('id')->all();
        FlowFieldCache::warmBatch($concCustomers, ['balance', 'entry_count'], false);

        // Precompute exact expected values before forking so children verify numeric parity.
        $expectedConcValues = [];
        foreach ($concCustomers as $cc) {
            $expectedConcValues[$cc->id] = [
                'balance' => (float) FlowFieldCache::get($cc, 'balance'),
                'entry_count' => (int) FlowFieldCache::get($cc, 'entry_count'),
            ];
        }
        FlowFieldCache::resetMemoizedState();

        // Close shared DB & Redis sockets before fork so children never share file descriptors.
        $db->disconnect();
        if ($hasRedis) {
            app('redis')->purge('bench');
            Cache::forgetDriver('bench_redis');
            Cache::forgetDriver('bench_redis_raw');
        }

        $workerFiles = [];
        $childPids = [];
        $concStart = hrtime(true);

        for ($w = 0; $w < $concurrency; $w++) {
            $workerFile = $tmpDir."/conc-worker-{$w}.json";
            $workerFiles[] = $workerFile;
            $pid = pcntl_fork();

            if ($pid === -1) {
                throw new RuntimeException("pcntl_fork() failed for worker {$w}.");
            }

            if ($pid === 0) {
                $workerErrors = 0;
                $workerSamples = [];
                $workerSqlCount = 0;
                $wt0 = hrtime(true);

                try {
                    FlowFieldCache::resetMemoizedState();
                    $workerDb = DB::connection('bench');
                    $workerDb->enableQueryLog();
                    $workerDb->flushQueryLog();
                    $workerModels = BenchCustomer::whereIn('id', $concCustomerIds)->orderBy('id')->get();
                    $workerDb->flushQueryLog();

                    foreach ($workerModels as $wm) {
                        $t0 = hrtime(true);
                        $bal = $wm->balance;
                        $cnt = $wm->entry_count;
                        $workerSamples[] = (hrtime(true) - $t0) / 1_000_000;
                        $expected = $expectedConcValues[$wm->id] ?? null;
                        if ($expected === null
                            || $bal === null
                            || $cnt === null
                            || abs((float) $bal - $expected['balance']) > 0.0001
                            || (int) $cnt !== $expected['entry_count']
                        ) {
                            $workerErrors++;
                        }
                    }

                    $workerSqlCount = count($workerDb->getQueryLog());
                } catch (Throwable) {
                    $workerErrors++;
                }

                $workerWallMs = round((hrtime(true) - $wt0) / 1_000_000, 3);
                file_put_contents($workerFile, json_encode([
                    'worker' => $w,
                    'ops' => count($concCustomerIds) * 2,
                    'wall_ms' => $workerWallMs,
                    'sql_queries' => $workerSqlCount,
                    'errors' => $workerErrors,
                    'samples_ms' => $workerSamples,
                ]));
                exit($workerErrors > 0 ? 1 : 0);
            }

            $childPids[] = $pid;
        }

        $childFailures = 0;
        foreach ($childPids as $cpid) {
            $status = 0;
            pcntl_waitpid($cpid, $status);
            if (! pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
                $childFailures++;
            }
        }
        $concWallMs = round((hrtime(true) - $concStart) / 1_000_000, 3);

        $allSamples = [];
        $totalOps = 0;
        $totalErrors = $childFailures;
        $totalSql = 0;
        foreach ($workerFiles as $wf) {
            if (! is_file($wf)) {
                $totalErrors++;

                continue;
            }
            $wd = json_decode((string) file_get_contents($wf), true);
            @unlink($wf);
            if (! is_array($wd)) {
                $totalErrors++;

                continue;
            }
            $totalOps += (int) ($wd['ops'] ?? 0);
            $totalErrors += (int) ($wd['errors'] ?? 0);
            $totalSql += (int) ($wd['sql_queries'] ?? 0);
            foreach (($wd['samples_ms'] ?? []) as $smp) {
                $allSamples[] = (float) $smp;
            }
        }

        $results['scenarios']['s14_concurrent_reads'] = [
            'store' => $concStore,
            'workers' => $concurrency,
            'ops' => $totalOps,
            'wall_ms' => $concWallMs,
            'user_cpu_ms' => 0.0,
            'sys_cpu_ms' => 0.0,
            'ops_per_sec' => $concWallMs > 0 ? round($totalOps / ($concWallMs / 1000), 2) : 0.0,
            'mem_peak_bytes' => memory_get_peak_usage(true),
            'query_count' => $totalSql,
            'total_sql_ms' => 0.0,
            'max_query_ms' => 0.0,
            'errors' => $totalErrors,
        ] + Metrics::percentiles($allSamples);

        $assert(
            "Concurrent warm L2 reads ({$concurrency} workers on {$concStore}) succeed with 0 errors and 0 SQL",
            $totalErrors === 0 && $totalSql === 0,
            "workers={$concurrency} ops={$totalOps} errors={$totalErrors} sql={$totalSql} wall_ms={$concWallMs}"
        );
    }

    $results['disk_measurements']['db_final_bytes'] = BenchDriver::databaseSizeBytes($db, $driverCfg, $sqlitePath);
    $results['total_run'] = Metrics::stop($totalStart, 1);
    $results['assertions'] = $assertions;

    $resultsFile = __DIR__."/results-{$driverName}.json";
    $reportFile = __DIR__."/PERFORMANCE_REPORT-{$driverName}.md";
    file_put_contents($resultsFile, json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    // Write PERFORMANCE_REPORT-{driver}.md
    $env = $results['environment'];
    $s = $results['scenarios'];
    $fmtBytes = static fn (int $b): string => $b >= 1_048_576
        ? round($b / 1_048_576, 2).' MB'
        : round($b / 1024, 2).' KB';

    $lines = [];
    $lines[] = "# Laravel FlowField Performance Report ({$driverName} / {$scaleName})";
    $lines[] = '';
    $lines[] = "Generated by `php benchmarks/run.php --driver={$driverName} --scale={$scaleName}".($concurrency > 1 ? " --concurrency={$concurrency}" : '').'`. All numbers below are real measured values from this run.';
    $lines[] = '';
    $lines[] = '## Environment';
    $lines[] = '';
    $lines[] = '| Metric | Value |';
    $lines[] = '|---|---|';
    $lines[] = "| Database Driver | `{$env['db_driver']}` (`{$env['db_server_version']}`) |";
    if ($env['redis_enabled'] ?? false) {
        $lines[] = "| Redis Cache Driver | `phpredis` (`Redis {$env['redis_version']}` at `{$env['redis_host']}:{$env['redis_port']}/db{$env['redis_db']}`) |";
    } else {
        $lines[] = '| Redis Cache Driver | `disabled / unavailable` |';
    }
    $lines[] = ($env['dynamodb_enabled'] ?? false)
        ? "| DynamoDB Cache Driver | `enabled` (`{$dynamoCfg['endpoint']}` table `{$dynamoCfg['table']}`; local emulator measures driver/chunking overhead, not AWS RTT) |"
        : '| DynamoDB Cache Driver | `skipped (unavailable or --no-dynamodb)` |';
    $lines[] = ($env['mongodb_enabled'] ?? false)
        ? "| MongoDB Cache Driver | `enabled` (`{$mongoCfg['dsn']}` db `{$mongoCfg['database']}`; local server measures driver/chunking overhead, not cloud RTT) |"
        : '| MongoDB Cache Driver | `skipped (unavailable or --no-mongodb)` |';
    $lines[] = "| Seed Dataset Profile | `{$seedProfile}` (`".($seedCacheHit ? 'cache hit' : 'built & saved').'`) |';
    $lines[] = "| Workload Scale Profile | `{$env['db_scale']}` |";
    $lines[] = "| Concurrency | `{$env['concurrency']}` |";
    $lines[] = "| PHP | `{$env['php_version']}` |";
    $lines[] = "| OS / Arch | `{$env['os']} / {$env['arch']}` |";
    $lines[] = "| CPU Cores | `{$env['cpu_cores']}` |";
    $lines[] = '| RAM | '.(is_int($env['ram_bytes']) ? $fmtBytes($env['ram_bytes']) : $env['ram_bytes']).' |';
    $lines[] = "| Laravel | `{$env['laravel_version']}` |";
    $lines[] = '| OPcache (CLI) | `'.($env['opcache_enabled'] ? 'enabled' : 'disabled').'` (`opcache.enable_cli='.($env['opcache_enable_cli'] ? '1' : '0').'`) |';
    $lines[] = "| Memory Limit | `{$env['memory_limit']}` |";
    $lines[] = '| Total Rows | `'.number_format($results['dataset_total_rows']).'` |';
    $lines[] = '| Database Size (seeded / final) | '.$fmtBytes($results['disk_measurements']['db_after_seed_bytes']).' / '.$fmtBytes($results['disk_measurements']['db_final_bytes']).' |';
    $totalLoggedQueries = 0;
    foreach ($s as $scenarioData) {
        if (isset($scenarioData['query_count']) && is_int($scenarioData['query_count'])) {
            $totalLoggedQueries += $scenarioData['query_count'];
        }
    }
    $lines[] = '| Total SQL Queries Logged (measured scenarios) | `'.number_format($totalLoggedQueries).'` |';
    $lines[] = "| Total Runtime | `{$results['total_run']['wall_ms']} ms` |";
    $lines[] = '';
    $lines[] = '## Dataset Row Counts';
    $lines[] = '';
    $lines[] = '| Table | Rows |';
    $lines[] = '|---|---:|';
    foreach ($results['dataset'] as $tbl => $cnt) {
        $lines[] = "| `{$tbl}` | {$cnt} |";
    }
    $lines[] = '';
    $lines[] = "## Functional Verification ({$assertions['passed']} passed, {$assertions['failed']} failed)";
    $lines[] = '';
    $lines[] = '| Check | Status | Detail |';
    $lines[] = '|---|---|---|';
    foreach ($assertions['checks'] as $chk) {
        $detail = str_replace('|', '/', $chk['detail']);
        $lines[] = "| {$chk['name']} | {$chk['status']} | {$detail} |";
    }
    $lines[] = '';
    $lines[] = '## Read Path Comparison ('.$readCustCount.' customers x 2 fields = '.($readCustCount * 2).' ops)';
    $lines[] = '';
    $lines[] = '| Scenario | Wall (ms) | User CPU (ms) | Sys CPU (ms) | Ops/sec | p50 (ms) | p95 (ms) | p99 (ms) | Queries | SQL (ms) | Cache get/hit/miss | L1 | File Cache |';
    $lines[] = '|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---|---:|---|';
    $readKeys = [
        's02_cold_array_tagged',
        's02_warm_l2_array_tagged',
        's02_warm_l2_array_untagged',
        's02_cold_file_untagged',
        's02_warm_l2_file_untagged',
        's02_warm_l1_array_tagged',
        's02_warm_l1_file_untagged',
    ];
    if ($hasRedis) {
        $readKeys[] = 's02_cold_redis_tagged';
        $readKeys[] = 's02_warm_l2_redis_tagged';
        $readKeys[] = 's02_warm_l2_redis_untagged';
        $readKeys[] = 's02_warm_l1_redis_tagged';
    }
    if ($hasDynamoDb) {
        $readKeys[] = 's02_cold_dynamodb';
        $readKeys[] = 's02_warm_l2_dynamodb';
    }
    if ($hasMongoDb) {
        $readKeys[] = 's02_cold_mongodb';
        $readKeys[] = 's02_warm_l2_mongodb';
    }
    foreach ($readKeys as $k) {
        $r = $s[$k];
        $c = $r['cache'];
        $fc = $r['file_cache_after']['files'] > 0 ? "{$r['file_cache_after']['files']} files / ".$fmtBytes($r['file_cache_after']['bytes']) : '-';
        $lines[] = "| `{$k}` | {$r['wall_ms']} | {$r['user_cpu_ms']} | {$r['sys_cpu_ms']} | {$r['ops_per_sec']} | {$r['p50_ms']} | {$r['p95_ms']} | {$r['p99_ms']} | {$r['query_count']} | {$r['total_sql_ms']} | {$c['get']}/{$c['hit']}/{$c['miss']} (many {$c['many_calls']}/{$c['many_keys']}/{$c['many_hits']}/{$c['many_misses']}) | {$r['l1_entries']} | {$fc} |";
    }
    $lines[] = '';
    $lines[] = '## All Scenario Benchmarks';
    $lines[] = '';
    $lines[] = '| Scenario | Ops | Wall (ms) | User CPU (ms) | Sys CPU (ms) | Peak RAM | Queries | SQL (ms) | Max SQL (ms) |';
    $lines[] = '|---|---:|---:|---:|---:|---:|---:|---:|---:|';
    foreach ($s as $k => $r) {
        if (! isset($r['wall_ms'])) {
            continue;
        }
        $qc = $r['query_count'] ?? '-';
        $sq = $r['total_sql_ms'] ?? '-';
        $mq = $r['max_query_ms'] ?? '-';
        $lines[] = "| `{$k}` | {$r['ops']} | {$r['wall_ms']} | {$r['user_cpu_ms']} | {$r['sys_cpu_ms']} | ".$fmtBytes((int) $r['mem_peak_bytes'])." | {$qc} | {$sq} | {$mq} |";
    }
    $lines[] = '';
    $lines[] = '## Side-by-Side Comparisons';
    $lines[] = '';
    if (isset($s['s01b_lookup_orderby_unindexed'])) {
        $unidxNote = ($s['s01b_lookup_orderby_unindexed']['cached_from_seed_build'] ?? false) ? ' [from initial seed build]' : '';
        $lines[] = '- **Unindexed vs composite-indexed `orderByFlowField(latest_entry_type)`**: '
            ."`{$s['s01b_lookup_orderby_unindexed']['wall_ms']} ms` ({$s['s01b_lookup_orderby_unindexed']['query_count']} queries, {$s['s01b_lookup_orderby_unindexed']['total_sql_ms']} ms SQL){$unidxNote} vs "
            ."`{$s['s01b_lookup_orderby_indexed']['wall_ms']} ms` ({$s['s01b_lookup_orderby_indexed']['query_count']} queries, {$s['s01b_lookup_orderby_indexed']['total_sql_ms']} ms SQL).";
    }
    $lines[] = "- **`orderByStrategy` precedence (`has_many_sum`, {$orderLimit} rows)**: "
        ."config `subquery`: `{$s['s07_order_has_many_sum']['query_count']} queries / {$s['s07_order_has_many_sum']['total_sql_ms']} ms SQL / {$s['s07_order_has_many_sum']['wall_ms']} ms`; "
        ."config `join`: `{$s['s07_order_has_many_sum_join']['query_count']} queries / {$s['s07_order_has_many_sum_join']['total_sql_ms']} ms SQL / {$s['s07_order_has_many_sum_join']['wall_ms']} ms`; "
        ."attr `join` (over config `subquery`): `{$s['s07_order_has_many_sum_attr_join']['query_count']} queries / {$s['s07_order_has_many_sum_attr_join']['total_sql_ms']} ms SQL / {$s['s07_order_has_many_sum_attr_join']['wall_ms']} ms`; "
        ."attr `subquery` (over config `join`): `{$s['s07_order_has_many_sum_attr_subquery']['query_count']} queries / {$s['s07_order_has_many_sum_attr_subquery']['total_sql_ms']} ms SQL / {$s['s07_order_has_many_sum_attr_subquery']['wall_ms']} ms`; "
        ."scope `join` (over attr+config `subquery`): `{$s['s07_order_has_many_sum_scope_join']['query_count']} queries / {$s['s07_order_has_many_sum_scope_join']['total_sql_ms']} ms SQL / {$s['s07_order_has_many_sum_scope_join']['wall_ms']} ms`; "
        ."scope `subquery` (over attr+config `join`): `{$s['s07_order_has_many_sum_scope_subquery']['query_count']} queries / {$s['s07_order_has_many_sum_scope_subquery']['total_sql_ms']} ms SQL / {$s['s07_order_has_many_sum_scope_subquery']['wall_ms']} ms`.";
    $lines[] = '- **`auto_warm: false` vs `true` (7 writes)**: '
        ."`{$s['s08_writes_autowarm_off']['wall_ms']} ms` ({$s['s08_writes_autowarm_off']['query_count']} queries) vs "
        ."`{$s['s08_writes_autowarm_on']['wall_ms']} ms` ({$s['s08_writes_autowarm_on']['query_count']} queries).";
    $lines[] = '- **Relationship write helpers (`s08b_relationship_writes`)**: '
        ."`{$s['s08b_relationship_writes']['ops']} ops / {$s['s08b_relationship_writes']['query_count']} queries / {$s['s08b_relationship_writes']['wall_ms']} ms`.";
    $lines[] = '- **Custom `MorphPivot` attach/sync/detach (`s08c_morph_pivot_writes`)**: '
        ."`{$s['s08c_morph_pivot_writes']['ops']} ops / {$s['s08c_morph_pivot_writes']['query_count']} queries / {$s['s08c_morph_pivot_writes']['wall_ms']} ms` (tag_flush={$s['s08c_morph_pivot_writes']['cache']['tag_flush']}).";
    $lines[] = '- **Multi-hop `max_invalidation_depth: 0` vs `5` (2 writes)**: '
        ."`{$s['s09_multihop_depth_0']['wall_ms']} ms` ({$s['s09_multihop_depth_0']['query_count']} queries) vs "
        ."`{$s['s09_multihop_depth_5']['wall_ms']} ms` ({$s['s09_multihop_depth_5']['query_count']} queries).";
    $lines[] = "- **Mass writes ({$bulkCount} rows): unbatched vs `FlowFieldBatch::defer()`**: "
        ."`{$s[$massUnbatchedKey]['wall_ms']} ms` ({$s[$massUnbatchedKey]['query_count']} queries, tag_flush={$s[$massUnbatchedKey]['cache']['tag_flush']}) vs "
        ."`{$s[$massDeferKey]['wall_ms']} ms` ({$s[$massDeferKey]['query_count']} queries, tag_flush={$s[$massDeferKey]['cache']['tag_flush']}).";
    $withParts = [];
    foreach ($withLimits as $limit) {
        $wk = "s06_with_flow_fields_n{$limit}";
        $withParts[] = "N={$limit}: `{$s[$wk]['query_count']} queries / {$s[$wk]['wall_ms']} ms`";
    }
    $lines[] = '- **`scopeWithFlowFields()` scaling (5 fields)**: '.implode(', ', $withParts).'.';
    $lines[] = "- **Extended `calculateBatch()` ({$extCustCount} customers: BTM/HMT/HOT, 4 fields)**: "
        ."`{$s[$extBatchKey]['query_count']} queries / {$s[$extBatchKey]['wall_ms']} ms` ({$s[$extBatchKey]['total_sql_ms']} ms SQL).";
    $lines[] = "- **Artisan `flowfield:warm` / `flowfield:flush` ({$itemCount} items, file cache)**: "
        ."warm `{$s[$warmKey]['wall_ms']} ms` ({$s[$warmKey]['query_count']} queries, {$s[$warmKey]['file_cache_after']['files']} files, ".$fmtBytes($s[$warmKey]['file_cache_after']['bytes']).'), '
        ."flush `{$s[$flushKey]['wall_ms']} ms` ({$s[$flushKey]['query_count']} queries, {$s[$flushKey]['file_cache_after']['files']} files remaining).";
    if ($hasRedis) {
        $lines[] = "- **Redis mass writes ({$bulkCount} rows): unbatched vs `FlowFieldBatch::defer()`**: "
            ."`{$s[$redisUnbatchedKey]['wall_ms']} ms` ({$s[$redisUnbatchedKey]['query_count']} queries, tag_flush={$s[$redisUnbatchedKey]['cache']['tag_flush']}) vs "
            ."`{$s[$redisDeferKey]['wall_ms']} ms` ({$s[$redisDeferKey]['query_count']} queries, tag_flush={$s[$redisDeferKey]['cache']['tag_flush']}).";
        $lines[] = "- **Artisan `flowfield:warm` / `flowfield:flush` ({$itemCount} items, Redis cache)**: "
            ."warm `{$s['s13_redis_artisan_warm_items']['wall_ms']} ms` ({$s['s13_redis_artisan_warm_items']['query_count']} queries) vs "
            ."flush `{$s['s13_redis_artisan_flush_items']['wall_ms']} ms` ({$s['s13_redis_artisan_flush_items']['query_count']} queries, tag_flush={$s['s13_redis_artisan_flush_items']['cache']['tag_flush']}).";
    }
    if (isset($s['s14_concurrent_reads'])) {
        $cr = $s['s14_concurrent_reads'];
        $lines[] = "- **Concurrent warm L2 reads (`s14_concurrent_reads`, {$cr['workers']} workers on `{$cr['store']}`)**: "
            ."`{$cr['ops']} ops / {$cr['wall_ms']} ms` (`{$cr['ops_per_sec']} ops/s`, `p50={$cr['p50_ms']} ms`, `p95={$cr['p95_ms']} ms`, `p99={$cr['p99_ms']} ms`, `{$cr['query_count']} SQL`, `{$cr['errors']} errors`).";
    }
    $lines[] = '';
    $lines[] = '## EXPLAIN Output (orderByFlowField)';
    $lines[] = '';
    foreach ($results['explain_plans'] as $planName => $rows) {
        $lines[] = "### `{$planName}`";
        $lines[] = '```text';
        foreach ($rows as $row) {
            $lines[] = is_string($row) ? $row : ($row->detail ?? json_encode($row));
        }
        $lines[] = '```';
    }
    $lines[] = '';
    $lines[] = "> Report written to `benchmarks/PERFORMANCE_REPORT-{$driverName}.md` and `benchmarks/results-{$driverName}.json`. Cached `{$seedProfile}` seed artifacts live in `{$seedDir}` (gitignored); temporary files in `benchmarks/tmp/` were cleaned up.";

    file_put_contents($reportFile, implode("\n", $lines)."\n");

    echo "BENCHMARK DONE ({$driverName}/{$scaleName}, concurrency={$concurrency} on {$seedProfile} seed, cache=".($seedCacheHit ? 'HIT' : 'MISS')."): exit=0 assertions={$assertions['passed']} passed / {$assertions['failed']} failed total_wall_ms={$results['total_run']['wall_ms']}\n";
} finally {
    if ($hasRedis) {
        try {
            Cache::store('bench_redis')->flush();
        } catch (Throwable) {
        }
    }
    if ($hasMongoDb) {
        try {
            Cache::store('bench_mongodb')->flush();
        } catch (Throwable) {
        }
    }
    Metrics::removeDir($tmpDir);
    $boot->tearDownBenchApp();
}

exit($assertions['failed'] > 0 ? 1 : 0);
