<?php

namespace NuiMarkets\LaravelSharedUtils\Tests\Unit\Events;

use NuiMarkets\LaravelSharedUtils\Events\IntercomEvent;
use NuiMarkets\LaravelSharedUtils\Tests\TestCase;

class IntercomEventTest extends TestCase
{
    public function test_event_can_be_created_with_required_parameters(): void
    {
        $event = new IntercomEvent(
            'user-123',
            'product_viewed'
        );

        $this->assertEquals('user-123', $event->userId);
        $this->assertEquals('product_viewed', $event->event);
        $this->assertEquals([], $event->properties);
        $this->assertNull($event->tenantId);
    }

    public function test_event_can_be_created_with_all_parameters(): void
    {
        $properties = [
            'product_id' => 'prod-456',
            'category' => 'meat',
            'price' => 25.99,
        ];

        $event = new IntercomEvent(
            'user-123',
            'product_viewed',
            $properties,
            'tenant-789'
        );

        $this->assertEquals('user-123', $event->userId);
        $this->assertEquals('product_viewed', $event->event);
        $this->assertEquals($properties, $event->properties);
        $this->assertEquals('tenant-789', $event->tenantId);
    }

    public function test_event_records_when_it_was_fired_and_keeps_it_through_the_queue(): void
    {
        $before = time();
        $event = new IntercomEvent('user@example.com', 'logged_in');

        $this->assertGreaterThanOrEqual($before, $event->occurredAt);
        $this->assertLessThanOrEqual(time(), $event->occurredAt);
        $this->assertSame($event->occurredAt, unserialize(serialize($event))->occurredAt);
        $this->assertSame(1700000000, (new IntercomEvent('user@example.com', 'logged_in', [], null, 1700000000))->occurredAt);
    }

    public function test_an_event_queued_before_occurred_at_existed_unserializes_with_null(): void
    {
        $payload = serialize(new IntercomEvent('user@example.com', 'logged_in', [], null, 1700000000));
        // The shape of a payload written by the previous release: no occurredAt property.
        $old = preg_replace('/s:10:"occurredAt";i:1700000000;/', '', $payload, 1, $removed);
        $old = preg_replace('/^(O:\d+:"[^"]+":)(\d+)/', '${1}'.'4', $old);
        $this->assertSame(1, $removed);

        $event = unserialize($old);

        $this->assertInstanceOf(IntercomEvent::class, $event);
        $this->assertNull($event->occurredAt);
        $this->assertSame('user@example.com', $event->userId);
    }

    public function test_event_properties_can_be_empty_array(): void
    {
        $event = new IntercomEvent(
            'user-123',
            'user_logged_in',
            []
        );

        $this->assertEquals([], $event->properties);
    }

    public function test_event_properties_can_contain_nested_data(): void
    {
        $properties = [
            'product' => [
                'id' => 'prod-456',
                'name' => 'Premium Beef',
                'attributes' => [
                    'weight' => '2kg',
                    'grade' => 'A',
                ],
            ],
            'user_context' => [
                'referrer' => 'search',
                'session_duration' => 300,
            ],
        ];

        $event = new IntercomEvent(
            'user-123',
            'product_added_to_cart',
            $properties
        );

        $this->assertEquals($properties, $event->properties);
        $this->assertEquals('prod-456', $event->properties['product']['id']);
        $this->assertEquals('A', $event->properties['product']['attributes']['grade']);
    }

    public function test_event_can_be_serialized(): void
    {
        $event = new IntercomEvent(
            'user-123',
            'product_viewed',
            ['product_id' => 'prod-456'],
            'tenant-789'
        );

        $serialized = serialize($event);
        $unserialized = unserialize($serialized);

        $this->assertInstanceOf(IntercomEvent::class, $unserialized);
        $this->assertEquals('user-123', $unserialized->userId);
        $this->assertEquals('product_viewed', $unserialized->event);
        $this->assertEquals(['product_id' => 'prod-456'], $unserialized->properties);
        $this->assertEquals('tenant-789', $unserialized->tenantId);
    }
}
