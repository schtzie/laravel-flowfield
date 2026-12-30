<?php

namespace Schtzie\FlowField\Tests\Feature;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Schtzie\FlowField\Support\FlowFieldBatch;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Tests\Fixtures\TestCustomer;
use Schtzie\FlowField\Tests\Fixtures\TestEntry;
use Schtzie\FlowField\Tests\TestCase;

class FailOpenAndBatchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        FlowFieldCache::resetMemoizedState();
        FlowFieldBatch::reset();
        $this->registerFailingCacheDriver();
    }

    protected function tearDown(): void
    {
        FlowFieldBatch::reset();
        FlowFieldCache::resetMemoizedState();

        parent::tearDown();
    }

    protected function registerFailingCacheDriver(): void
    {
        Cache::extend('failing', function (): Repository {
            $store = new class extends ArrayStore
            {
                public function get($key): mixed
                {
                    throw new RuntimeException('Cache read unavailable');
                }

                public function many(array $keys): array
                {
                    throw new RuntimeException('Cache read unavailable');
                }

                public function put($key, $value, $seconds): bool
                {
                    throw new RuntimeException('Cache write unavailable');
                }

                public function forever($key, $value): bool
                {
                    throw new RuntimeException('Cache forever unavailable');
                }

                public function forget($key): bool
                {
                    throw new RuntimeException('Cache forget unavailable');
                }
            };

            return Cache::repository($store);
        });

        config()->set('cache.stores.failing', ['driver' => 'failing']);
    }

    public function test_remember_falls_back_to_live_query_when_fail_open_enabled(): void
    {
        $customer = TestCustomer::create(['name' => 'Resilient']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id,
            'amount' => 175,
            'type' => 'invoice',
        ]));

        config([
            'flowfield.cache.store' => 'failing',
            'flowfield.tag_based' => false,
            'flowfield.fail_open' => true,
        ]);
        FlowFieldCache::resetMemoizedState();

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $message): bool => str_contains($message, 'remember'));

        $this->assertEquals(175, (float) $customer->balance);
    }

    public function test_remember_throws_when_fail_open_disabled(): void
    {
        $customer = TestCustomer::create(['name' => 'Strict']);

        config([
            'flowfield.cache.store' => 'failing',
            'flowfield.tag_based' => false,
            'flowfield.fail_open' => false,
        ]);
        FlowFieldCache::resetMemoizedState();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cache read unavailable');

        $customer->balance;
    }

    public function test_get_put_and_invalidate_swallow_errors_when_fail_open_enabled(): void
    {
        $customer = TestCustomer::create(['name' => 'Outage']);

        config([
            'flowfield.cache.store' => 'failing',
            'flowfield.tag_based' => false,
            'flowfield.fail_open' => true,
        ]);
        FlowFieldCache::resetMemoizedState();

        Log::shouldReceive('warning')->atLeast()->times(3);

        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
        FlowFieldCache::put($customer, 'balance', 99);
        FlowFieldCache::invalidate(TestCustomer::class, $customer->id, 'balance');
    }

    public function test_invalidate_all_and_invalidate_many_fail_open_set_failure_flag(): void
    {
        $c1 = TestCustomer::create(['name' => 'FailAll1']);
        $c2 = TestCustomer::create(['name' => 'FailAll2']);

        config([
            'flowfield.cache.store' => 'failing',
            'flowfield.fail_open' => true,
        ]);
        FlowFieldCache::resetMemoizedState();

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $message): bool => str_contains($message, 'invalidateAll'));
        FlowFieldCache::invalidateAll(TestCustomer::class, $c1->id);
        $this->assertTrue(FlowFieldCache::lastOperationFailed());

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $message): bool => str_contains($message, 'invalidateMany'));
        FlowFieldCache::invalidateMany(TestCustomer::class, [$c1->id, $c2->id]);
        $this->assertTrue(FlowFieldCache::lastOperationFailed());
    }

    public function test_flush_works_on_untagged_store_and_fail_open_handles_write_errors(): void
    {
        config([
            'flowfield.cache.store' => 'array',
            'flowfield.tag_based' => false,
            'flowfield.fail_open' => true,
        ]);
        FlowFieldCache::resetMemoizedState();

        Cache::store('array')->put('app:keep_untagged', 'alive', 3600);
        $customer = TestCustomer::create(['name' => 'UntaggedFlush']);
        FlowFieldCache::put($customer, 'balance', 42);
        FlowFieldCache::flush();
        $this->assertNull(FlowFieldCache::get($customer, 'balance'));
        $this->assertSame('alive', Cache::store('array')->get('app:keep_untagged'));

        config([
            'flowfield.cache.store' => 'failing',
            'flowfield.fail_open' => true,
        ]);
        FlowFieldCache::resetMemoizedState();
        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $message): bool => str_contains($message, 'flush'));
        FlowFieldCache::flush();
    }

    public function test_invalidate_many_deduplicates_and_clears_cached_records(): void
    {
        $c1 = TestCustomer::create(['name' => 'One']);
        $c2 = TestCustomer::create(['name' => 'Two']);

        TestEntry::withoutEvents(function () use ($c1, $c2): void {
            TestEntry::create(['customer_id' => $c1->id, 'amount' => 50, 'type' => 'invoice']);
            TestEntry::create(['customer_id' => $c2->id, 'amount' => 80, 'type' => 'invoice']);
        });

        $this->assertEquals(50, (float) $c1->balance);
        $this->assertEquals(80, (float) $c2->balance);

        FlowFieldCache::invalidateMany(TestCustomer::class, [$c1->id, (string) $c1->id, $c2->id]);
        FlowFieldCache::invalidateMany(\stdClass::class, [1, 2]);

        $this->assertNull(FlowFieldCache::get($c1, 'balance'));
        $this->assertNull(FlowFieldCache::get($c2, 'balance'));
    }

    public function test_batch_defer_deduplicates_invalidations_and_supports_nesting(): void
    {
        $customer = TestCustomer::create(['name' => 'Batch']);
        $flushed = [];

        FlowFieldBatch::defer(function () use ($customer): void {
            FlowFieldBatch::defer(function () use ($customer): void {
                TestEntry::create(['customer_id' => $customer->id, 'amount' => 10, 'type' => 'invoice']);
                TestEntry::create(['customer_id' => $customer->id, 'amount' => 20, 'type' => 'invoice']);
            });

            TestEntry::create(['customer_id' => $customer->id, 'amount' => 30, 'type' => 'invoice']);
        }, function (string $class, int|string $id) use (&$flushed): void {
            $flushed[] = "{$class}:{$id}";
        });

        $this->assertSame([TestCustomer::class.':'.$customer->id], $flushed);
        $this->assertFalse(FlowFieldBatch::isActive());
    }

    public function test_batch_defer_resets_state_when_callback_throws(): void
    {
        $customer = TestCustomer::create(['name' => 'ErrorBatch']);
        $this->assertEquals(0, (float) $customer->balance);

        try {
            FlowFieldBatch::defer(function () use ($customer): void {
                TestEntry::create(['customer_id' => $customer->id, 'amount' => 45, 'type' => 'invoice']);

                throw new RuntimeException('Mid-batch failure');
            });
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException) {
            // Expected failure
        }

        $this->assertFalse(FlowFieldBatch::isActive());
        $this->assertEquals(45, (float) $customer->fresh()->balance);
    }

    public function test_batch_record_invalidates_after_mass_query_update(): void
    {
        $customer = TestCustomer::create(['name' => 'MassUpdate']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id,
            'amount' => 100,
            'type' => 'invoice',
        ]));

        $this->assertEquals(100, (float) $customer->balance);

        FlowFieldBatch::defer(function () use ($customer): void {
            DB::table('test_entries')
                ->where('customer_id', $customer->id)
                ->update(['amount' => 250]);

            FlowFieldBatch::record(TestCustomer::class, $customer->id);
        });

        $this->assertEquals(250, (float) $customer->fresh()->balance);
    }

    public function test_batch_defer_inside_rolled_back_transaction_preserves_cache(): void
    {
        $customer = TestCustomer::create(['name' => 'TxBatch']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id,
            'amount' => 100,
            'type' => 'invoice',
        ]));

        $this->assertEquals(100, (float) $customer->balance);
        $cacheKey = FlowFieldCache::buildKey($customer, 'balance');

        try {
            DB::transaction(function () use ($customer): void {
                FlowFieldBatch::defer(function () use ($customer): void {
                    TestEntry::create(['customer_id' => $customer->id, 'amount' => 900, 'type' => 'invoice']);
                });

                throw new RuntimeException('Rollback transaction');
            });
        } catch (RuntimeException) {
            // Expected rollback
        }

        $this->assertEquals(100, (float) Cache::store('array')->get($cacheKey));
    }
}
