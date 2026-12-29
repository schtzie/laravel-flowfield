<?php

namespace Schtzie\FlowField\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Tests\Fixtures\TestCustomer;
use Schtzie\FlowField\Tests\Fixtures\TestEntry;
use Schtzie\FlowField\Tests\TestCase;

class FlushCommandTest extends TestCase
{
    public function test_flush_command_for_specific_model_and_id(): void
    {
        $customer = TestCustomer::create(['name' => 'Test']);
        TestEntry::withoutEvents(function () use ($customer) {
            TestEntry::create(['customer_id' => $customer->id, 'amount' => 100, 'type' => 'invoice']);
        });

        $customer->calcFlowFields();

        $cacheKey = FlowFieldCache::buildKey($customer, 'balance');
        $this->assertNotNull(Cache::store('array')->get($cacheKey));

        $this->artisan('flowfield:flush', [
            'model' => TestCustomer::class,
            '--id' => $customer->id,
        ])->assertSuccessful();

        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
        $this->assertNull(Cache::store('array')->get(FlowFieldCache::buildKey($customer, 'balance')));
    }

    public function test_flush_command_for_all_records_of_model(): void
    {
        $customer1 = TestCustomer::create(['name' => 'Customer 1']);
        $customer2 = TestCustomer::create(['name' => 'Customer 2']);

        TestEntry::withoutEvents(function () use ($customer1, $customer2) {
            TestEntry::create(['customer_id' => $customer1->id, 'amount' => 100, 'type' => 'invoice']);
            TestEntry::create(['customer_id' => $customer2->id, 'amount' => 200, 'type' => 'invoice']);
        });

        $customer1->calcFlowFields();
        $customer2->calcFlowFields();

        $this->artisan('flowfield:flush', [
            'model' => TestCustomer::class,
        ])->assertSuccessful();

        $this->assertNull(FlowFieldCache::get($customer1, 'balance'));
        $this->assertNull(FlowFieldCache::get($customer2, 'balance'));
    }

    public function test_flush_command_accepts_id_zero(): void
    {
        $customer = TestCustomer::create(['id' => 0, 'name' => 'Zero']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => 0, 'amount' => 10, 'type' => 'invoice',
        ]));

        $customer->calcFlowFields('balance');
        $cacheKey = FlowFieldCache::buildKey($customer, 'balance');
        $this->assertNotNull(Cache::store('array')->get($cacheKey));

        $this->artisan('flowfield:flush', [
            'model' => TestCustomer::class,
            '--id' => '0',
        ])->assertSuccessful();

        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
        $this->assertNull(Cache::store('array')->get(FlowFieldCache::buildKey($customer, 'balance')));
    }

    public function test_flush_command_fails_for_invalid_model(): void
    {
        $this->artisan('flowfield:flush', [
            'model' => 'App\\Models\\NonExistent',
        ])->assertFailed();
    }

    public function test_flush_command_requires_model_when_using_id(): void
    {
        $this->artisan('flowfield:flush', [
            '--id' => 1,
        ])->assertFailed();
    }

    public function test_flush_command_fails_for_non_model_and_non_flowfield_model(): void
    {
        $this->artisan('flowfield:flush', [
            'model' => \stdClass::class,
        ])->assertFailed();

        $this->artisan('flowfield:flush', [
            'model' => TestEntry::class,
        ])->assertFailed();
    }

    public function test_flush_command_with_missing_models_directory_succeeds(): void
    {
        $originalAppPath = $this->app->path();
        $tmpAppPath = sys_get_temp_dir().'/flowfield_empty_app_'.uniqid();
        mkdir($tmpAppPath, 0777, true);

        try {
            $this->app->useAppPath($tmpAppPath);

            $this->artisan('flowfield:flush')
                ->expectsOutput('No models with HasFlowFields trait found.')
                ->assertSuccessful();
        } finally {
            $this->app->useAppPath($originalAppPath);
            rmdir($tmpAppPath);
        }
    }

    public function test_flush_command_discovers_and_flushes_app_models(): void
    {
        $customer = TestCustomer::create(['name' => 'Discovered']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id, 'amount' => 75, 'type' => 'invoice',
        ]));
        $customer->calcFlowFields('balance');

        $originalAppPath = $this->app->path();
        $tmpAppPath = sys_get_temp_dir().'/flowfield_discover_flush_'.uniqid();
        $modelsDir = $tmpAppPath.'/Models';
        mkdir($modelsDir, 0777, true);

        $className = 'DiscoveredFlushCustomer'.uniqid();
        $missingFile = $modelsDir.'/MissingClassFile.php';
        $modelFile = $modelsDir."/{$className}.php";

        file_put_contents($missingFile, "<?php\n");
        file_put_contents(
            $modelFile,
            "<?php\nnamespace App\\Models;\nclass {$className} extends \\".TestCustomer::class." {}\n"
        );
        require_once $modelFile;

        try {
            $this->app->useAppPath($tmpAppPath);

            $this->artisan('flowfield:flush')
                ->expectsOutput('All FlowField caches flushed.')
                ->assertSuccessful();

            $this->assertNull(FlowFieldCache::get($customer, 'balance'));
        } finally {
            $this->app->useAppPath($originalAppPath);
            @unlink($missingFile);
            @unlink($modelFile);
            @rmdir($modelsDir);
            @rmdir($tmpAppPath);
        }
    }
}
