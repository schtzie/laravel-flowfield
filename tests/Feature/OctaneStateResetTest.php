<?php

namespace Schtzie\FlowField\Tests\Feature;

use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Cache;
use ReflectionClass;
use ReflectionMethod;
use Schtzie\FlowField\Listeners\ResetFlowFieldState;
use Schtzie\FlowField\Support\FlowFieldBatch;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Tests\Fixtures\TestCustomer;
use Schtzie\FlowField\Tests\Fixtures\TestEntry;
use Schtzie\FlowField\Tests\TestCase;

class OctaneStateResetTest extends TestCase
{
    public function test_flush_l1_clears_values_but_keeps_trait_cache_warm(): void
    {
        config(['flowfield.l1_cache' => true]);
        FlowFieldCache::resetMemoizedState();

        $customer = TestCustomer::create(['name' => 'Octane']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id,
            'amount' => 150,
            'type' => 'invoice',
        ]));

        $this->assertEquals(150, (float) $customer->balance);
        $this->assertTrue(FlowFieldCache::usesFlowFields(TestCustomer::class));
        $this->assertTrue(FlowFieldCache::usesInvalidatesFlowFields(TestEntry::class));

        $reflection = new ReflectionClass(FlowFieldCache::class);
        $l1Prop = $reflection->getProperty('l1Cache');
        $l1RootEpochsProp = $reflection->getProperty('l1RootEpochs');
        $l1EntityEpochsProp = $reflection->getProperty('l1EntityEpochs');
        $traitProp = $reflection->getProperty('usesFlowFieldsCache');
        $invTraitProp = $reflection->getProperty('usesInvalidatesFlowFieldsCache');

        $this->assertNotEmpty($l1Prop->getValue());
        $this->assertNotEmpty($l1RootEpochsProp->getValue());
        $this->assertNotEmpty($l1EntityEpochsProp->getValue());
        $this->assertArrayHasKey(TestCustomer::class, $traitProp->getValue());
        $this->assertArrayHasKey(TestEntry::class, $invTraitProp->getValue());

        FlowFieldCache::flushL1();

        $this->assertSame([], $l1Prop->getValue());
        $this->assertSame([], $l1RootEpochsProp->getValue());
        $this->assertSame([], $l1EntityEpochsProp->getValue());
        $this->assertArrayHasKey(TestCustomer::class, $traitProp->getValue());
        $this->assertArrayHasKey(TestEntry::class, $invTraitProp->getValue());

        FlowFieldCache::resetMemoizedState();

        $this->assertSame([], $invTraitProp->getValue());
    }

    public function test_reset_listener_clears_l1_batch_and_pending_retrieved_fallback_without_stacking(): void
    {
        config(['flowfield.l1_cache' => true]);
        FlowFieldCache::resetMemoizedState();
        FlowFieldBatch::reset();

        $customer = TestCustomer::create(['name' => 'Worker']);
        TestEntry::withoutEvents(fn () => TestEntry::create([
            'customer_id' => $customer->id,
            'amount' => 80,
            'type' => 'invoice',
        ]));

        $this->assertEquals(80, (float) $customer->balance);

        // Simulate an active batch buffer left open on an aborted request.
        $batchRef = new ReflectionClass(FlowFieldBatch::class);
        $batchRef->getProperty('depth')->setValue(null, 2);
        $batchRef->getProperty('pending')->setValue(null, ['k' => ['class' => TestCustomer::class, 'id' => 1, 'connection' => null, 'db' => null]]);
        $batchRef->getProperty('flusher')->setValue(null, static function (): void {});

        // Simulate a Laravel 10 retrieved fallback registered on a dedicated dispatcher.
        $register = new ReflectionMethod(TestCustomer::class, 'registerRetrievedFallback');
        $originalDispatcher = TestCustomer::getEventDispatcher();
        $dispatcher = new Dispatcher($this->app);
        $eventName = 'eloquent.retrieved: '.TestCustomer::class;

        try {
            TestCustomer::setEventDispatcher($dispatcher);
            $register->invoke($customer, TestCustomer::class, ['balance']);
            $this->assertCount(1, $dispatcher->getListeners($eventName));

            (new ResetFlowFieldState)->handle();

            $cacheRef = new ReflectionClass(FlowFieldCache::class);
            $this->assertSame([], $cacheRef->getProperty('l1Cache')->getValue());
            $this->assertFalse(FlowFieldBatch::isActive());
            $this->assertSame([], $batchRef->getProperty('pending')->getValue());
            $this->assertNull($batchRef->getProperty('flusher')->getValue());

            // Pending fallback is cleared so a plain find() does not recompute FlowFields.
            $cacheKey = FlowFieldCache::buildKey($customer, 'balance');
            Cache::store('array')->forget($cacheKey);
            TestCustomer::find($customer->id);
            $this->assertNull(Cache::store('array')->get($cacheKey));

            // Re-registering on the next request updates pending fields without stacking a second listener.
            $register->invoke($customer, TestCustomer::class, ['balance']);
            $this->assertCount(1, $dispatcher->getListeners($eventName));
            TestCustomer::find($customer->id);
            $this->assertNotNull(Cache::store('array')->get($cacheKey));
        } finally {
            TestCustomer::setEventDispatcher($originalDispatcher);
        }
    }
}
