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
use Schtzie\FlowField\Benchmarks\Support\BenchOrder;
use Schtzie\FlowField\Benchmarks\Support\BenchOrderStrategyCustomer;
use Schtzie\FlowField\Benchmarks\Support\BenchOrg;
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
    'host::',
    'port::',
    'database::',
    'username::',
    'password::',
    'redis-host::',
    'redis-port::',
    'redis-db::',
    'redis-password::',
    'no-redis',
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
  --scale=SCALE          small (~33K) | medium (~2.27M) | 20m (~20.05M) (default: medium)
  --host=HOST            DB host (default: 127.0.0.1 / lerd container, or BENCH_DB_HOST)
  --port=PORT            DB port (defaults: mariadb=3307/3306, pgsql=5434/5432, or BENCH_DB_PORT)
  --database=NAME        Dedicated benchmark DB name (default: flowfield_bench or BENCH_DB_NAME)
  --username=USER        DB user (defaults: mariadb=root, pgsql=postgres, or BENCH_DB_USER)
  --password=PASS        DB password (default: lerd or BENCH_DB_PASS)
  --redis-host=HOST      Redis host (default: 127.0.0.1 / lerd-redis, or BENCH_REDIS_HOST)
  --redis-port=PORT      Redis port (default: 6380 / 6379, or BENCH_REDIS_PORT)
  --redis-db=DB          Redis logical DB index (default: 15 or BENCH_REDIS_DB)
  --redis-password=PASS  Redis password (default: none or BENCH_REDIS_PASS)
  --no-redis             Skip Redis cache driver scenarios
  --keep-db              Keep the benchmark database after the run finishes
  --help                 Show this help message

Examples (lerd local services):
  php benchmarks/run.php --driver=sqlite --scale=20m
  php benchmarks/run.php --driver=mariadb --scale=medium
  php benchmarks/run.php --driver=pgsql --scale=medium

USAGE;
    exit(0);
}

$driverCfg = BenchDriver::resolveConfig($opts);
$driverName = (string) $driverCfg['driver'];
$scaleName = (string) $driverCfg['scale_name'];
$sc = $driverCfg['scale'];
$redisCfg = $driverCfg['redis'];
$redisVersion = BenchDriver::probeRedis($redisCfg);
$hasRedis = $redisVersion !== null;

$tmpDir = __DIR__.'/tmp';
$sqlitePath = $tmpDir.'/bench.sqlite';
$fileCacheDir = $tmpDir.'/cache';

Metrics::removeDir($tmpDir);
mkdir($fileCacheDir, 0777, true);
if ($driverName === 'sqlite') {
    touch($sqlitePath);
}

BenchDriver::prepareDatabase($driverCfg);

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
$results = [
    'environment' => Metrics::environment(),
    'dataset' => [],
    'scenarios' => [],
    'explain_plans' => [],
    'disk_measurements' => [],
    'assertions' => [],
];

$resetAll = static function () use ($arrayStats, $fileStats, $redisStats, $fileCacheDir, $hasRedis): void {
    FlowFieldCache::resetMemoizedState();
    FlowFieldBatch::reset();
    $arrayStats->reset();
    $fileStats->reset();
    $redisStats->reset();
    Cache::store('bench_array')->flush();
    Cache::store('bench_file')->flush();
    if ($hasRedis) {
        Cache::store('bench_redis')->flush();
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
        echo "[redis] skipped (unavailable or --no-redis)\n";
    }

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

    Relation::morphMap([
        'bench_post' => BenchPost::class,
        'bench_video' => BenchVideo::class,
    ]);

    // -------------------------------------------------------------------------
    // Schema & Scenario 1: Complex Dataset Seeding
    // -------------------------------------------------------------------------
    $schema = Schema::connection('bench');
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

    $now = now()->toDateTimeString();
    $seedStart = Metrics::start();
    $db = DB::connection('bench');
    $db->disableQueryLog();

    BenchDriver::prepareBulkSeed($db, $driverName);
    BenchDriver::seedDataset($db, $driverName, $sc, $now);
    BenchDriver::finishBulkSeed($db, $driverName);
    $db->enableQueryLog();

    $totalSeedTarget = (int) $sc['orgs'] + (int) $sc['customers'] + (int) $sc['orders']
        + (int) $sc['lines'] + (int) $sc['items'] + (int) $sc['movements']
        + (int) $sc['posts'] + (int) $sc['videos'] + (int) $sc['comments']
        + (int) $sc['tags'] + ((int) $sc['customers'] * (int) $sc['pivots_per_cust'])
        + (int) $sc['projects'] + (int) $sc['tasks'] + (int) $sc['cycle'];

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
    $results['scenarios']['s01_seed'] = $seedMetrics + ['db_bytes' => $dbSizeAfterSeed];

    $totalActualRows = array_sum($results['dataset']);
    $results['dataset_total_rows'] = $totalActualRows;
    $assert('Dataset rows seeded', $totalActualRows === $totalSeedTarget && $results['dataset']['bench_lines'] === (int) $sc['lines'], "total={$totalActualRows} lines={$sc['lines']}");

    // Scenario 1b: unindexed vs composite-indexed orderByFlowField lookup/ofMany
    $unindexedLimit = (int) $sc['unindexed_limit'];
    $resetAll();
    $unindexedStart = Metrics::start();
    $unindexedRes = BenchCustomer::where('id', '<=', $unindexedLimit)->orderByFlowField('latest_entry_type', 'desc')->pluck('id')->all();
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
    $results['scenarios']['s01c_create_indexes_and_analyze'] = Metrics::stop($indexStart, 9);

    $resetAll();
    $indexedStart = Metrics::start();
    $indexedRes = BenchCustomer::where('id', '<=', $unindexedLimit)->orderByFlowField('latest_entry_type', 'desc')->pluck('id')->all();
    $indexedMetrics = Metrics::stop($indexedStart, $unindexedLimit);
    $indexedQ = Metrics::queryLogSummary('bench');
    $indexedPlan = BenchDriver::explain($db, $driverName, $db->getQueryLog()[0]['query'], $db->getQueryLog()[0]['bindings']);

    $results['scenarios']['s01b_lookup_orderby_unindexed'] = $unindexedMetrics + $unindexedQ;
    $results['scenarios']['s01b_lookup_orderby_indexed'] = $indexedMetrics + $indexedQ;
    $results['explain_plans']['lookup_orderby_unindexed'] = $unindexedPlan;
    $results['explain_plans']['lookup_orderby_indexed'] = $indexedPlan;
    $assert('Indexed vs unindexed lookup orderBy parity', $unindexedRes === $indexedRes);

    // -------------------------------------------------------------------------
    // Scenario 2: Cold vs Warm L2 (array tagged/untagged, file) vs L1 & Eviction
    // -------------------------------------------------------------------------
    $customers = BenchCustomer::orderBy('id')->limit(100)->get();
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
            default => $fileStats->toArray(),
        };

        $results['scenarios'][$mode['key']] = $res + Metrics::queryLogSummary('bench') + Metrics::percentiles($samples) + [
            'cache' => $stats,
            'l1_entries' => Metrics::l1Count(),
            'file_cache_before' => $fileBefore,
            'file_cache_after' => $fileAfter,
        ];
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
    $assert('Connection-scoped delimiter encoding', $encodedKey === 'ffbench:conn%3Aa:bench_customers:tenant%3A42:sum%251', $encodedKey);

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
    // Scenario 6: scopeWithFlowFields() N x F scaling curve (10, 50, 100)
    // -------------------------------------------------------------------------
    foreach ([10, 50, 100] as $limit) {
        $resetAll();
        $m = Metrics::start();
        $rows = BenchCustomer::query()->limit($limit)->withFlowFields('balance', 'entry_count', 'avg_entry', 'has_entries', 'latest_entry_type')->get();
        $results['scenarios']["s06_with_flow_fields_n{$limit}"] = Metrics::stop($m, $limit * 5) + Metrics::queryLogSummary('bench') + ['cache' => $arrayStats->toArray()];
        $assert("withFlowFields N={$limit} count", $rows->count() === $limit);
    }

    // Grouped calculateBatch() on BelongsToMany, HasManyThrough, and HasOneThrough (100 customers)
    $resetAll();
    $extDefs = BenchCustomer::getFlowFieldDefinitions();
    $extBatchSubset = [
        'tag_weight' => $extDefs['tag_weight'],
        'tag_count' => $extDefs['tag_count'],
        'task_points' => $extDefs['task_points'],
        'primary_task_points' => $extDefs['primary_task_points'],
    ];
    $m = Metrics::start();
    $extBatchRows = FlowFieldCalculator::calculateBatch($customers->all(), $extBatchSubset);
    $extBatchLog = $db->getQueryLog();
    $results['scenarios']['s06b_extended_batch_100'] = Metrics::stop($m, count($customers) * count($extBatchSubset)) + Metrics::queryLogSummary('bench');
    $noPivotLeak = true;
    foreach ($extBatchLog as $entry) {
        if (str_contains(strtolower($entry['query']), 'pivot_')) {
            $noPivotLeak = false;
        }
    }
    $assert('Extended calculateBatch (BTM/HMT/HOT) uses 3 grouped queries without pivot_', count($extBatchLog) === 3 && $noPivotLeak && count($extBatchRows) === count($customers), 'queries='.count($extBatchLog));

    // -------------------------------------------------------------------------
    // Scenario 7: scopeOrderByFlowField() across all relation types + EXPLAIN
    // -------------------------------------------------------------------------
    $orderCases = [
        'has_many_sum' => fn () => BenchCustomer::orderByFlowField('balance', 'desc')->limit(20)->get(),
        'has_many_doesnt_exist' => fn () => BenchCustomer::orderByFlowField('has_no_entries', 'desc')->limit(20)->get(),
        'has_many_distinct_sum' => fn () => BenchCustomer::orderByFlowField('distinct_amount_sum', 'desc')->limit(20)->get(),
        'morph_many_count' => fn () => BenchPost::orderByFlowField('comment_count', 'desc')->limit(20)->get(),
        'self_referencing_count' => fn () => BenchCustomer::orderByFlowField('referral_count', 'desc')->limit(20)->get(),
        'belongs_to_many_sum' => fn () => BenchCustomer::orderByFlowField('tag_weight', 'desc')->limit(20)->get(),
        'has_many_through_sum' => fn () => BenchCustomer::orderByFlowField('task_points', 'desc')->limit(20)->get(),
        'has_one_through_sum' => fn () => BenchCustomer::orderByFlowField('primary_task_points', 'desc')->limit(20)->get(),
        'lookup_of_many_latest' => fn () => BenchCustomer::orderByFlowField('latest_entry_type', 'desc')->limit(20)->get(),
        'lookup_of_many_max_col' => fn () => BenchCustomer::orderByFlowField('type_of_largest_entry', 'desc')->limit(20)->get(),
        'morph_lookup_of_many' => fn () => BenchPost::orderByFlowField('longest_comment_body', 'desc')->limit(20)->get(),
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
        $assert("orderByFlowField {$caseName}", $rows->count() === 20);
    }

    // Compare derived-table LEFT JOIN strategy against correlated subquery
    foreach ([
        'has_many_sum_join' => fn () => BenchCustomer::orderByFlowField('balance', 'desc')->limit(20)->get(),
        'has_many_doesnt_exist_join' => fn () => BenchCustomer::orderByFlowField('has_no_entries', 'desc')->limit(20)->get(),
        'has_many_distinct_sum_join' => fn () => BenchCustomer::orderByFlowField('distinct_amount_sum', 'desc')->limit(20)->get(),
        'morph_many_count_join' => fn () => BenchPost::orderByFlowField('comment_count', 'desc')->limit(20)->get(),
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
        $assert("orderByFlowField {$caseName}", $rows->count() === 20);
    }

    // Verify per-attribute and per-scope orderByStrategy overrides (scope > attribute > config)
    $overrideCases = [
        'has_many_sum_attr_join' => [
            'config' => 'subquery',
            'expect_join' => true,
            'fn' => fn () => BenchOrderStrategyCustomer::orderByFlowField('balance_join_attr', 'desc')->limit(20)->get(),
        ],
        'has_many_sum_attr_subquery' => [
            'config' => 'join',
            'expect_join' => false,
            'fn' => fn () => BenchOrderStrategyCustomer::orderByFlowField('balance_subquery_attr', 'desc')->limit(20)->get(),
        ],
        'has_many_sum_scope_join' => [
            'config' => 'subquery',
            'expect_join' => true,
            'fn' => fn () => BenchOrderStrategyCustomer::orderByFlowField('balance_subquery_attr', 'desc', 'join')->limit(20)->get(),
        ],
        'has_many_sum_scope_subquery' => [
            'config' => 'join',
            'expect_join' => false,
            'fn' => fn () => BenchOrderStrategyCustomer::orderByFlowField('balance_join_attr', 'desc', 'subquery')->limit(20)->get(),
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
            $rows->count() === 20 && $hasJoin === $spec['expect_join'] && $rows->pluck('id')->all() === $baselineOrderIds,
            'left_join='.($hasJoin ? 'yes' : 'no')." queries={$qSum['query_count']}"
        );
    }

    // Global config 'join' falls back to 'subquery' for non-join fields/relations
    config(['flowfield.order_by_strategy' => 'join']);
    $fallbackOk = true;
    $fallbackDetail = '';
    foreach (['latest_entry_type', 'tag_weight', 'task_points', 'primary_task_points'] as $nonJoinField) {
        $db->flushQueryLog();
        $rows = BenchCustomer::orderByFlowField($nonJoinField, 'desc')->limit(5)->get();
        $sql = strtolower($db->getQueryLog()[0]['query'] ?? '');
        if ($rows->count() !== 5 || str_contains($sql, 'left join')) {
            $fallbackOk = false;
            $fallbackDetail = "field={$nonJoinField}";
            break;
        }
    }
    $assert("Global order_by_strategy='join' falls back on non-join fields", $fallbackOk, $fallbackDetail);

    // Explicit invalid values and explicit 'join' on non-join targets throw InvalidArgumentException
    config(['flowfield.order_by_strategy' => 'subquery']);
    $throwsOk = true;
    $throwsFailed = '';
    $throwChecks = [
        'scope_typo' => fn () => BenchCustomer::orderByFlowField('balance', 'desc', 'joiin')->limit(1)->get(),
        'scope_join_lookup' => fn () => BenchCustomer::orderByFlowField('latest_entry_type', 'desc', 'join')->limit(1)->get(),
        'scope_join_btm' => fn () => BenchCustomer::orderByFlowField('tag_weight', 'desc', 'join')->limit(1)->get(),
        'scope_join_hmt' => fn () => BenchCustomer::orderByFlowField('task_points', 'desc', 'join')->limit(1)->get(),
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

    // Irrelevant column skip verification
    $resetAll();
    $l1 = BenchLine::first();
    $cTarget = BenchCustomer::find($l1->customer_id);
    $cTarget->balance;
    $arrayStats->reset();
    $l1->update(['notes' => 'note-change-'.mt_rand(1, 9999)]);
    $assert('Irrelevant column update skips invalidation', $arrayStats->tagFlush === 0 && $arrayStats->forget === 0, "tagFlush={$arrayStats->tagFlush}");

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
    $bulkCount = 100;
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
    $results['scenarios']['s10_mass_unbatched_100'] = Metrics::stop($m, $bulkCount) + Metrics::queryLogSummary('bench') + ['cache' => $arrayStats->toArray()];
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
    $results['scenarios']['s10_mass_batch_defer_100'] = Metrics::stop($m, $bulkCount) + Metrics::queryLogSummary('bench') + ['cache' => $arrayStats->toArray()];
    $assert('Batch defer deduplicates invalidations', $arrayStats->tagFlush <= 4, "tagFlush={$arrayStats->tagFlush}");
    $db->table('bench_lines')->whereIn('id', $createdIds)->delete();

    // DB::table()->update() + FlowFieldBatch::record()
    $resetAll();
    $targetIds = range(1, 20);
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
    $results['scenarios']['s10_mass_sql_plus_record_20'] = Metrics::stop($m, 20) + Metrics::queryLogSummary('bench') + ['cache' => $arrayStats->toArray()];

    // FlowFieldCache::invalidateMany()
    $resetAll();
    foreach ($targetIds as $tid) {
        BenchCustomer::find($tid)->balance;
    }
    $arrayStats->reset();
    $db->flushQueryLog();
    $m = Metrics::start();
    FlowFieldCache::invalidateMany(BenchCustomer::class, array_merge($targetIds, $targetIds));
    $results['scenarios']['s10_invalidate_many_20_dedup'] = Metrics::stop($m, 20) + Metrics::queryLogSummary('bench') + ['cache' => $arrayStats->toArray()];
    $assert('invalidateMany clears all 20 records once each', $arrayStats->tagFlush === 20, "tagFlush={$arrayStats->tagFlush}");

    // -------------------------------------------------------------------------
    // Scenario 11: fail_open true vs false + untagged flush() LogicException
    // -------------------------------------------------------------------------
    config(['flowfield.cache.store' => 'bench_fail', 'flowfield.tag_based' => false, 'flowfield.l1_cache' => false, 'flowfield.fail_open' => true]);
    $resetAll();
    $db->flushQueryLog();
    $m = Metrics::start();
    $foBal = null;
    for ($i = 0; $i < 20; $i++) {
        $foBal = BenchCustomer::find(1)->balance;
    }
    $results['scenarios']['s11_fail_open_true_20'] = Metrics::stop($m, 20) + Metrics::queryLogSummary('bench');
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
    $threwLogic = false;
    try {
        FlowFieldCache::flush();
    } catch (LogicException) {
        $threwLogic = true;
    }
    $assert('Untagged flush() throws LogicException even with fail_open', $threwLogic);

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
    $assert('flowfield:flush exits 0 and clears files', $exitFlush === 0 && $fileAfterFlush['files'] === 0, "files_after={$fileAfterFlush['files']}");

    // ttl:0 skip & --id=0 check
    $exitSkip = Artisan::call('flowfield:warm', ['model' => BenchCustomer::class, '--id' => '1', '--field' => 'live_balance']);
    $assert('flowfield:warm skips ttl:0 field', $exitSkip === 0 && FlowFieldCache::get(BenchCustomer::find(1), 'live_balance') === null);

    BenchDriver::insertZeroCustomer($db, $driverName, $now);
    $exitZero = Artisan::call('flowfield:warm', ['model' => BenchCustomer::class, '--id' => '0', '--field' => 'balance']);
    $exitZeroFlush = Artisan::call('flowfield:flush', ['model' => BenchCustomer::class, '--id' => '0']);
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
        $results['scenarios']['s13_redis_mass_unbatched_100'] = Metrics::stop($m, $bulkCount) + Metrics::queryLogSummary('bench') + ['cache' => $redisStats->toArray()];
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
        $results['scenarios']['s13_redis_mass_batch_defer_100'] = Metrics::stop($m, $bulkCount) + Metrics::queryLogSummary('bench') + ['cache' => $redisStats->toArray()];
        $assert('Redis batch defer deduplicates tag flushes', $redisStats->tagFlush <= 4, "tagFlush={$redisStats->tagFlush}");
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
    $lines[] = "Generated by `php benchmarks/run.php --driver={$driverName} --scale={$scaleName}`. All numbers below are real measured values from this run.";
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
    $lines[] = "| Scale Profile | `{$env['db_scale']}` |";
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
    $lines[] = '## Read Path Comparison (100 customers x 2 fields = 200 ops)';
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
    foreach ($readKeys as $k) {
        $r = $s[$k];
        $c = $r['cache'];
        $fc = $r['file_cache_after']['files'] > 0 ? "{$r['file_cache_after']['files']} files / ".$fmtBytes($r['file_cache_after']['bytes']) : '-';
        $lines[] = "| `{$k}` | {$r['wall_ms']} | {$r['user_cpu_ms']} | {$r['sys_cpu_ms']} | {$r['ops_per_sec']} | {$r['p50_ms']} | {$r['p95_ms']} | {$r['p99_ms']} | {$r['query_count']} | {$r['total_sql_ms']} | {$c['get']}/{$c['hit']}/{$c['miss']} | {$r['l1_entries']} | {$fc} |";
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
    $lines[] = '- **Unindexed vs composite-indexed `orderByFlowField(latest_entry_type)`**: '
        ."`{$s['s01b_lookup_orderby_unindexed']['wall_ms']} ms` ({$s['s01b_lookup_orderby_unindexed']['query_count']} queries, {$s['s01b_lookup_orderby_unindexed']['total_sql_ms']} ms SQL) vs "
        ."`{$s['s01b_lookup_orderby_indexed']['wall_ms']} ms` ({$s['s01b_lookup_orderby_indexed']['query_count']} queries, {$s['s01b_lookup_orderby_indexed']['total_sql_ms']} ms SQL).";
    $lines[] = '- **`orderByStrategy` precedence (`has_many_sum`, 20 rows)**: '
        ."config `subquery`: `{$s['s07_order_has_many_sum']['query_count']} queries / {$s['s07_order_has_many_sum']['total_sql_ms']} ms SQL / {$s['s07_order_has_many_sum']['wall_ms']} ms`; "
        ."config `join`: `{$s['s07_order_has_many_sum_join']['query_count']} queries / {$s['s07_order_has_many_sum_join']['total_sql_ms']} ms SQL / {$s['s07_order_has_many_sum_join']['wall_ms']} ms`; "
        ."attr `join` (over config `subquery`): `{$s['s07_order_has_many_sum_attr_join']['query_count']} queries / {$s['s07_order_has_many_sum_attr_join']['total_sql_ms']} ms SQL / {$s['s07_order_has_many_sum_attr_join']['wall_ms']} ms`; "
        ."attr `subquery` (over config `join`): `{$s['s07_order_has_many_sum_attr_subquery']['query_count']} queries / {$s['s07_order_has_many_sum_attr_subquery']['total_sql_ms']} ms SQL / {$s['s07_order_has_many_sum_attr_subquery']['wall_ms']} ms`; "
        ."scope `join` (over attr+config `subquery`): `{$s['s07_order_has_many_sum_scope_join']['query_count']} queries / {$s['s07_order_has_many_sum_scope_join']['total_sql_ms']} ms SQL / {$s['s07_order_has_many_sum_scope_join']['wall_ms']} ms`; "
        ."scope `subquery` (over attr+config `join`): `{$s['s07_order_has_many_sum_scope_subquery']['query_count']} queries / {$s['s07_order_has_many_sum_scope_subquery']['total_sql_ms']} ms SQL / {$s['s07_order_has_many_sum_scope_subquery']['wall_ms']} ms`.";
    $lines[] = '- **`auto_warm: false` vs `true` (7 writes)**: '
        ."`{$s['s08_writes_autowarm_off']['wall_ms']} ms` ({$s['s08_writes_autowarm_off']['query_count']} queries) vs "
        ."`{$s['s08_writes_autowarm_on']['wall_ms']} ms` ({$s['s08_writes_autowarm_on']['query_count']} queries).";
    $lines[] = '- **Multi-hop `max_invalidation_depth: 0` vs `5` (2 writes)**: '
        ."`{$s['s09_multihop_depth_0']['wall_ms']} ms` ({$s['s09_multihop_depth_0']['query_count']} queries) vs "
        ."`{$s['s09_multihop_depth_5']['wall_ms']} ms` ({$s['s09_multihop_depth_5']['query_count']} queries).";
    $lines[] = '- **Mass writes (100 rows): unbatched vs `FlowFieldBatch::defer()`**: '
        ."`{$s['s10_mass_unbatched_100']['wall_ms']} ms` ({$s['s10_mass_unbatched_100']['query_count']} queries, tag_flush={$s['s10_mass_unbatched_100']['cache']['tag_flush']}) vs "
        ."`{$s['s10_mass_batch_defer_100']['wall_ms']} ms` ({$s['s10_mass_batch_defer_100']['query_count']} queries, tag_flush={$s['s10_mass_batch_defer_100']['cache']['tag_flush']}).";
    $lines[] = '- **`scopeWithFlowFields()` scaling (5 fields)**: '
        ."N=10: `{$s['s06_with_flow_fields_n10']['query_count']} queries / {$s['s06_with_flow_fields_n10']['wall_ms']} ms`, "
        ."N=50: `{$s['s06_with_flow_fields_n50']['query_count']} queries / {$s['s06_with_flow_fields_n50']['wall_ms']} ms`, "
        ."N=100: `{$s['s06_with_flow_fields_n100']['query_count']} queries / {$s['s06_with_flow_fields_n100']['wall_ms']} ms`.";
    $lines[] = '- **Extended `calculateBatch()` (100 customers: BTM/HMT/HOT, 4 fields)**: '
        ."`{$s['s06b_extended_batch_100']['query_count']} queries / {$s['s06b_extended_batch_100']['wall_ms']} ms` ({$s['s06b_extended_batch_100']['total_sql_ms']} ms SQL).";
    $lines[] = "- **Artisan `flowfield:warm` / `flowfield:flush` ({$itemCount} items, file cache)**: "
        ."warm `{$s[$warmKey]['wall_ms']} ms` ({$s[$warmKey]['query_count']} queries, {$s[$warmKey]['file_cache_after']['files']} files, ".$fmtBytes($s[$warmKey]['file_cache_after']['bytes']).'), '
        ."flush `{$s[$flushKey]['wall_ms']} ms` ({$s[$flushKey]['query_count']} queries, {$s[$flushKey]['file_cache_after']['files']} files remaining).";
    if ($hasRedis) {
        $lines[] = '- **Redis mass writes (100 rows): unbatched vs `FlowFieldBatch::defer()`**: '
            ."`{$s['s13_redis_mass_unbatched_100']['wall_ms']} ms` ({$s['s13_redis_mass_unbatched_100']['query_count']} queries, tag_flush={$s['s13_redis_mass_unbatched_100']['cache']['tag_flush']}) vs "
            ."`{$s['s13_redis_mass_batch_defer_100']['wall_ms']} ms` ({$s['s13_redis_mass_batch_defer_100']['query_count']} queries, tag_flush={$s['s13_redis_mass_batch_defer_100']['cache']['tag_flush']}).";
        $lines[] = "- **Artisan `flowfield:warm` / `flowfield:flush` ({$itemCount} items, Redis cache)**: "
            ."warm `{$s['s13_redis_artisan_warm_items']['wall_ms']} ms` ({$s['s13_redis_artisan_warm_items']['query_count']} queries) vs "
            ."flush `{$s['s13_redis_artisan_flush_items']['wall_ms']} ms` ({$s['s13_redis_artisan_flush_items']['query_count']} queries, tag_flush={$s['s13_redis_artisan_flush_items']['cache']['tag_flush']}).";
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
    $lines[] = "> Report written to `benchmarks/PERFORMANCE_REPORT-{$driverName}.md` and `benchmarks/results-{$driverName}.json`. Temporary files and benchmark database (unless `--keep-db`) were cleaned up.";

    file_put_contents($reportFile, implode("\n", $lines)."\n");

    echo "BENCHMARK DONE ({$driverName}/{$scaleName}): exit=0 assertions={$assertions['passed']} passed / {$assertions['failed']} failed total_wall_ms={$results['total_run']['wall_ms']}\n";
} finally {
    if ($hasRedis) {
        try {
            Cache::store('bench_redis')->flush();
        } catch (Throwable) {
        }
    }
    Metrics::removeDir($tmpDir);
    $boot->tearDownBenchApp();
    BenchDriver::dropDatabase($driverCfg);
}

exit($assertions['failed'] > 0 ? 1 : 0);
