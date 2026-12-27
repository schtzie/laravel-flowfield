<?php

namespace Schtzie\FlowField\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Schtzie\FlowField\Tests\Fixtures\TestCustomer;
use Schtzie\FlowField\Tests\Fixtures\TestEntry;
use Schtzie\FlowField\Tests\TestCase;

class WarmCommandTest extends TestCase
{
    public function test_warm_command_for_specific_model_and_id(): void
    {
        $customer = TestCustomer::create(['name' => 'Test']);
        TestEntry::withoutEvents(function () use ($customer) {
            TestEntry::create(['customer_id' => $customer->id, 'amount' => 100, 'type' => 'invoice']);
        });

        $this->artisan('flowfield:warm', [
            'model' => TestCustomer::class,
            '--id' => $customer->id,
        ])->assertSuccessful();

        $cacheKey = "flowfield:testing:test_customers:{$customer->id}:balance";
        $this->assertNotNull(Cache::store('array')->get($cacheKey));
    }

    public function test_warm_command_for_specific_field(): void
    {
        $customer = TestCustomer::create(['name' => 'Test']);
        TestEntry::withoutEvents(function () use ($customer) {
            TestEntry::create(['customer_id' => $customer->id, 'amount' => 100, 'type' => 'invoice']);
        });

        $this->artisan('flowfield:warm', [
            'model' => TestCustomer::class,
            '--id' => $customer->id,
            '--field' => 'balance',
        ])->assertSuccessful();

        $balanceKey = "flowfield:testing:test_customers:{$customer->id}:balance";
        $countKey = "flowfield:testing:test_customers:{$customer->id}:entry_count";

        $this->assertNotNull(Cache::store('array')->get($balanceKey));
        $this->assertNull(Cache::store('array')->get($countKey));
    }

    public function test_warm_command_for_all_records_of_model(): void
    {
        $customer1 = TestCustomer::create(['name' => 'Customer 1']);
        $customer2 = TestCustomer::create(['name' => 'Customer 2']);

        TestEntry::withoutEvents(function () use ($customer1, $customer2) {
            TestEntry::create(['customer_id' => $customer1->id, 'amount' => 100, 'type' => 'invoice']);
            TestEntry::create(['customer_id' => $customer2->id, 'amount' => 200, 'type' => 'invoice']);
        });

        $this->artisan('flowfield:warm', [
            'model' => TestCustomer::class,
        ])->assertSuccessful();

        $this->assertNotNull(Cache::store('array')->get("flowfield:testing:test_customers:{$customer1->id}:balance"));
        $this->assertNotNull(Cache::store('array')->get("flowfield:testing:test_customers:{$customer2->id}:balance"));
    }

    public function test_warm_command_fails_for_invalid_model(): void
    {
        $this->artisan('flowfield:warm', [
            'model' => 'App\\Models\\NonExistent',
        ])->assertFailed();
    }

    public function test_warm_command_fails_for_invalid_id(): void
    {
        $this->artisan('flowfield:warm', [
            'model' => TestCustomer::class,
            '--id' => 99999,
        ])->assertFailed();
    }

    public function test_warm_command_requires_model_when_using_id(): void
    {
        $this->artisan('flowfield:warm', [
            '--id' => 1,
        ])->assertFailed();
    }

    public function test_warm_command_fails_for_unknown_field(): void
    {
        $customer = TestCustomer::create(['name' => 'Test']);

        $this->artisan('flowfield:warm', [
            'model' => TestCustomer::class,
            '--id' => $customer->id,
            '--field' => 'does_not_exist',
        ])->assertFailed();
    }

    public function test_warm_command_accepts_id_zero(): void
    {
        TestCustomer::create(['id' => 0, 'name' => 'Zero']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => 0, 'amount' => 42, 'type' => 'invoice',
        ]));

        $this->artisan('flowfield:warm', [
            'model' => TestCustomer::class,
            '--id' => '0',
        ])->assertSuccessful();

        $this->assertEquals(42, (float) Cache::store('array')->get('flowfield:testing:test_customers:0:balance'));
    }

    public function test_warm_command_skips_no_cache_field(): void
    {
        $customer = TestCustomer::create(['name' => 'Live']);

        $this->artisan('flowfield:warm', [
            'model' => TestCustomer::class,
            '--id' => $customer->id,
            '--field' => 'live_balance',
        ])->assertSuccessful();

        $this->assertNull(Cache::store('array')->get("flowfield:testing:test_customers:{$customer->id}:live_balance"));
    }

    public function test_warm_command_skips_field_when_global_ttl_is_zero(): void
    {
        config(['flowfield.cache.ttl' => 0]);
        $customer = TestCustomer::create(['name' => 'GlobalZeroWarm']);

        $this->artisan('flowfield:warm', [
            'model' => TestCustomer::class,
            '--id' => $customer->id,
            '--field' => 'balance',
        ])
            ->expectsOutput("Skipped no-cache FlowField 'balance' (ttl: 0) on ".TestCustomer::class.'.')
            ->assertSuccessful();

        $this->assertNull(Cache::store('array')->get("flowfield:testing:test_customers:{$customer->id}:balance"));
    }

    public function test_warm_command_with_missing_models_directory_succeeds(): void
    {
        $originalAppPath = $this->app->path();
        $tmpAppPath = sys_get_temp_dir().'/flowfield_warm_empty_'.uniqid();
        mkdir($tmpAppPath, 0777, true);

        try {
            $this->app->useAppPath($tmpAppPath);

            $this->artisan('flowfield:warm')
                ->expectsOutput('No models with HasFlowFields trait found.')
                ->assertSuccessful();
        } finally {
            $this->app->useAppPath($originalAppPath);
            rmdir($tmpAppPath);
        }
    }

    public function test_warm_command_discovers_and_warms_app_models(): void
    {
        $customer = TestCustomer::create(['name' => 'WarmDiscovered']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id, 'amount' => 90, 'type' => 'invoice',
        ]));

        $originalAppPath = $this->app->path();
        $tmpAppPath = sys_get_temp_dir().'/flowfield_discover_warm_'.uniqid();
        $modelsDir = $tmpAppPath.'/Models';
        mkdir($modelsDir, 0777, true);

        $className = 'DiscoveredWarmCustomer'.uniqid();
        $modelFile = $modelsDir."/{$className}.php";

        file_put_contents(
            $modelFile,
            "<?php\nnamespace App\\Models;\nclass {$className} extends \\".TestCustomer::class." {}\n"
        );
        require_once $modelFile;

        try {
            $this->app->useAppPath($tmpAppPath);

            $this->artisan('flowfield:warm')
                ->assertSuccessful();

            $this->assertEquals(90, (float) Cache::store('array')->get("flowfield:testing:test_customers:{$customer->id}:balance"));
        } finally {
            $this->app->useAppPath($originalAppPath);
            @unlink($modelFile);
            @rmdir($modelsDir);
            @rmdir($tmpAppPath);
        }
    }
}
