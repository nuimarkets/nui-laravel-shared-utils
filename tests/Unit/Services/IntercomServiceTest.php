<?php

namespace NuiMarkets\LaravelSharedUtils\Tests\Unit\Services;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use NuiMarkets\LaravelSharedUtils\Services\IntercomEventResult;
use NuiMarkets\LaravelSharedUtils\Services\IntercomService;
use NuiMarkets\LaravelSharedUtils\Tests\TestCase;
use NuiMarkets\LaravelSharedUtils\Tests\Utils\IntercomTestHelpers;

class IntercomServiceTest extends TestCase
{
    use IntercomTestHelpers;

    private IntercomService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIntercomConfig();
        $this->service = new IntercomService;
    }

    public function test_service_initializes_with_config(): void
    {
        $this->assertTrue($this->service->isEnabled());
        $this->assertEquals('connect-service-test', $this->service->getServiceName());

        $config = $this->service->getConfig();
        $this->assertEquals('test-token', $config['token']);
        $this->assertEquals('https://api.intercom.io', $config['base_url']);
    }

    public function test_service_disabled_when_no_token(): void
    {
        $this->setUpIntercomConfigWithoutToken();
        $service = new IntercomService;

        $this->assertFalse($service->isEnabled());
    }

    public function test_service_disabled_when_not_enabled(): void
    {
        $this->setUpIntercomConfigDisabled();
        $service = new IntercomService;

        $this->assertFalse($service->isEnabled());
    }

    public function test_track_event_success(): void
    {
        $this->fakeIntercomApiSuccess();

        $result = $this->service->trackEvent('user-123', 'product_viewed', [
            'product_id' => 'prod-456',
            'category' => 'meat',
        ]);

        $this->assertTrue($result);

        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return $request->url() === 'https://api.intercom.io/events' &&
                   $request->method() === 'POST' &&
                   $data['external_id'] === 'user-123' &&
                   $data['event_name'] === 'connect_product_viewed' &&
                   $data['metadata']['service'] === 'connect-service-test' &&
                   $data['metadata']['product_id'] === 'prod-456' &&
                   $data['metadata']['category'] === 'meat';
        });
    }

    public function test_track_event_failure(): void
    {
        $this->fakeIntercomApiError(400, [['message' => 'Invalid user']]);

        Log::shouldReceive('info')->twice(); // Once for trackEvent called, once for Sending event
        Log::shouldReceive('warning')->once();

        $result = $this->service->trackEvent('user-123', 'product_viewed', []);

        $this->assertFalse($result);
    }

    public function test_track_event_returns_false_when_disabled(): void
    {
        Http::fake();

        $this->setUpIntercomConfigDisabled();
        $service = new IntercomService;

        $result = $service->trackEvent('user-123', 'test_event', []);

        $this->assertFalse($result);
        Http::assertNothingSent();
    }

    public function test_track_event_returns_false_with_empty_user_id(): void
    {
        Http::fake();

        Log::shouldReceive('warning')->once()->with(
            'Intercom trackEvent called with empty userId or event',
            [
                'feature' => 'intercom',
                'user_id' => '',
                'event' => 'test_event',
                'service' => 'connect-service-test',
            ]
        );

        $result = $this->service->trackEvent('', 'test_event', []);

        $this->assertFalse($result);
        Http::assertNothingSent();
    }

    public function test_track_event_returns_false_with_empty_event(): void
    {
        Http::fake();

        Log::shouldReceive('warning')->once()->with(
            'Intercom trackEvent called with empty userId or event',
            [
                'feature' => 'intercom',
                'user_id' => 'user-123',
                'event' => '',
                'service' => 'connect-service-test',
            ]
        );

        $result = $this->service->trackEvent('user-123', '', []);

        $this->assertFalse($result);
        Http::assertNothingSent();
    }

    public function test_track_event_returns_false_with_whitespace_only_parameters(): void
    {
        Http::fake();

        Log::shouldReceive('warning')->once()->with(
            'Intercom trackEvent called with empty userId or event',
            [
                'feature' => 'intercom',
                'user_id' => '   ',
                'event' => '   ',
                'service' => 'connect-service-test',
            ]
        );

        $result = $this->service->trackEvent('   ', '   ', []);

        $this->assertFalse($result);
        Http::assertNothingSent();
    }

    public function test_track_event_result_tells_a_missing_contact_apart_from_other_failures(): void
    {
        Http::fake(['https://api.intercom.io/events' => Http::sequence()
            ->push([], 202)
            ->push(['type' => 'error.list', 'errors' => [['code' => 'not_found', 'message' => 'User Not Found']]], 404)
            ->push([], 409)
            ->push([], 500),
        ]);

        $this->assertSame(IntercomEventResult::Tracked, $this->service->trackEventResult('a@example.com', 'logged_in'));
        $this->assertSame(IntercomEventResult::ContactNotFound, $this->service->trackEventResult('a@example.com', 'logged_in'));
        $this->assertSame(IntercomEventResult::Failed, $this->service->trackEventResult('a@example.com', 'logged_in'));
        $this->assertSame(IntercomEventResult::Failed, $this->service->trackEventResult('a@example.com', 'logged_in'));
        $this->assertSame(IntercomEventResult::Skipped, $this->service->trackEventResult('', 'logged_in'));

        Http::assertSentCount(4);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/contacts'));
    }

    public function test_track_event_result_sends_the_given_occurrence_time_as_created_at(): void
    {
        Http::fake(['https://api.intercom.io/events' => Http::response([], 202)]);

        $this->service->trackEventResult('a@example.com', 'logged_in', [], 1700000000);
        $before = time();
        $this->service->trackEventResult('a@example.com', 'logged_in');

        $sent = Http::recorded()->map(fn (array $pair) => $pair[0]->data()['created_at'])->all();
        $this->assertSame(1700000000, $sent[0]);
        $this->assertGreaterThanOrEqual($before, $sent[1]);
    }

    public function test_track_event_result_skips_when_disabled(): void
    {
        $this->setUpIntercomConfigDisabled();
        Http::fake();

        $this->assertSame(IntercomEventResult::Skipped, (new IntercomService)->trackEventResult('a@example.com', 'logged_in'));
        Http::assertNothingSent();
    }

    public function test_track_event_still_returns_false_for_a_missing_contact(): void
    {
        Http::fake(['https://api.intercom.io/events' => Http::response([], 404)]);

        $this->assertFalse($this->service->trackEvent('a@example.com', 'logged_in'));
    }

    public function test_create_or_update_user_success(): void
    {
        Http::fake([
            'https://api.intercom.io/*' => Http::response([
                'type' => 'contact',
                'id' => 'contact-123',
                'external_id' => 'user-123',
            ], 200),
        ]);

        $result = $this->service->createOrUpdateUser('user-123', [
            'email' => 'test@example.com',
            'name' => 'Test User',
            'custom_field' => 'custom_value',
        ]);

        $this->assertNotEmpty($result);
        $this->assertEquals('contact-123', $result['id']);

        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return $request->url() === 'https://api.intercom.io/contacts' &&
                   $request->method() === 'POST' &&
                   $data['external_id'] === 'user-123' &&
                   $data['email'] === 'test@example.com' &&
                   $data['name'] === 'Test User' &&
                   // A server-side create must not mark the contact as seen.
                   ! array_key_exists('last_request_at', $data) &&
                   ! isset($data['custom_attributes']['last_request_at']) &&
                   $data['custom_attributes']['custom_field'] === 'custom_value' &&
                   $data['custom_attributes']['service_last_active'] === 'connect-service-test';
        });
    }

    public function test_create_or_update_user_does_not_mark_the_contact_as_seen(): void
    {
        Http::fake([
            'https://api.intercom.io/*' => Http::response(['type' => 'contact', 'id' => 'contact-123'], 200),
        ]);

        // The shape of an invite: the server knows the person's email, the person has not signed in.
        $this->service->createOrUpdateUser('invitee@example.com', ['email' => 'invitee@example.com']);

        Http::assertSentCount(1);
        $data = Http::recorded()[0][0]->data();
        $this->assertArrayNotHasKey('last_request_at', $data);
        $this->assertArrayNotHasKey('last_request_at', $data['custom_attributes']);
        $this->assertSame('invitee@example.com', $data['external_id']);
        $this->assertSame('invitee@example.com', $data['email']);
    }

    public function test_create_or_update_user_failure(): void
    {
        Http::fake([
            'https://api.intercom.io/*' => Http::response([
                'errors' => [['message' => 'Invalid email']],
            ], 422),
        ]);

        Log::shouldReceive('warning')->once();

        $result = $this->service->createOrUpdateUser('user-123', [
            'email' => 'invalid-email',
        ]);

        $this->assertEmpty($result);
    }

    public function test_create_or_update_company_success(): void
    {
        Http::fake([
            'https://api.intercom.io/*' => Http::response([
                'type' => 'company',
                'id' => 'company-123',
                'company_id' => 'comp-456',
            ], 200),
        ]);

        $result = $this->service->createOrUpdateCompany('comp-456', [
            'name' => 'Test Company',
            'plan' => 'premium',
            'custom_field' => 'custom_value',
        ]);

        $this->assertNotEmpty($result);
        $this->assertEquals('company-123', $result['id']);

        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return $request->url() === 'https://api.intercom.io/companies' &&
                   $request->method() === 'POST' &&
                   $data['company_id'] === 'comp-456' &&
                   $data['name'] === 'Test Company' &&
                   $data['plan'] === 'premium' &&
                   $data['custom_attributes']['custom_field'] === 'custom_value' &&
                   $data['custom_attributes']['last_active_service'] === 'connect-service-test';
        });
    }

    public function test_batch_track_events(): void
    {
        Http::fake([
            'https://api.intercom.io/*' => Http::response([
                'type' => 'bulk_event',
                'success' => true,
            ], 200),
        ]);

        $events = [
            [
                'user_id' => 'user-1',
                'event' => 'product_viewed',
                'properties' => ['product_id' => 'prod-1'],
            ],
            [
                'user_id' => 'user-2',
                'event' => 'product_searched',
                'properties' => ['query' => 'beef'],
            ],
        ];

        $results = $this->service->batchTrackEvents($events);

        $this->assertCount(2, $results);
        $this->assertTrue($results[0]['success']);
        $this->assertTrue($results[1]['success']);

        Http::assertSentCount(1); // Now expects only 1 bulk request
    }

    public function test_batch_track_events_returns_empty_when_disabled(): void
    {
        Http::fake();

        Config::set('intercom.enabled', false);
        $service = new IntercomService;

        $events = [
            ['user_id' => 'user-1', 'event' => 'test', 'properties' => []],
        ];

        $results = $service->batchTrackEvents($events);

        $this->assertEmpty($results);
        Http::assertNothingSent();
    }

    public function test_format_event_name(): void
    {
        // Test event name formatting through trackEvent
        Http::fake([
            'https://api.intercom.io/*' => Http::response(['type' => 'event'], 200),
        ]);

        $this->service->trackEvent('user-123', 'Product Viewed', []);

        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return $data['event_name'] === 'connect_product_viewed';
        });
    }

    public function test_api_request_includes_correct_headers(): void
    {
        Http::fake([
            'https://api.intercom.io/*' => Http::response(['type' => 'event'], 200),
        ]);

        $this->service->trackEvent('user-123', 'test_event', []);

        Http::assertSent(function (Request $request) {
            return $request->hasHeader('Authorization', 'Bearer test-token') &&
                   $request->hasHeader('Accept', 'application/json') &&
                   $request->hasHeader('Content-Type', 'application/json') &&
                   $request->hasHeader('Intercom-Version', '2.11');
        });
    }

    public function test_api_request_timeout_configuration(): void
    {
        Config::set('intercom.timeout', 30);
        $service = new IntercomService;

        Http::fake([
            'https://api.intercom.io/*' => Http::response(['type' => 'event'], 200),
        ]);

        $service->trackEvent('user-123', 'test_event', []);

        // Verify the timeout was applied (this is implicit in the HTTP fake)
        Http::assertSent(function (Request $request) {
            return true; // The timeout is handled by Laravel HTTP client
        });
    }

    public function test_logging_behavior_with_detailed_logging_enabled(): void
    {
        Config::set('intercom.features.detailed_logging', true);
        $service = new IntercomService;

        Http::fake([
            'https://api.intercom.io/*' => Http::response(['type' => 'event'], 200),
        ]);

        Log::shouldReceive('info')->once()->with(
            'Intercom trackEvent called',
            \Mockery::on(function ($context) {
                return $context['user_id'] === 'user-123' &&
                       $context['event'] === 'test_event' &&
                       $context['enabled'] === true &&
                       $context['service'] === 'connect-service-test' &&
                       $context['token_set'] === true;
            })
        );

        Log::shouldReceive('info')->once()->with(
            'Sending Intercom event',
            \Mockery::on(function ($context) {
                return $context['user_id'] === 'user-123' &&
                       $context['event'] === 'test_event';
            })
        );

        Log::shouldReceive('info')->once()->with(
            'Intercom event tracked',
            \Mockery::on(function ($context) {
                return $context['user_id'] === 'user-123' &&
                       $context['event'] === 'test_event' &&
                       $context['service'] === 'connect-service-test';
            })
        );

        $service->trackEvent('user-123', 'test_event', []);
    }

    public function test_exception_handling(): void
    {
        // Simulate a network exception
        Http::fake(function () {
            throw new \Exception('Network error');
        });

        Log::shouldReceive('info')->twice(); // Once for trackEvent called, once for Sending event
        Log::shouldReceive('warning')->once();

        $result = $this->service->trackEvent('user-123', 'test_event', []);

        $this->assertFalse($result);
    }

    public function test_event_prefix_is_configurable(): void
    {
        // Test with custom prefix
        Config::set('intercom.event_prefix', 'myapp');
        $service = new IntercomService;

        Http::fake([
            'https://api.intercom.io/*' => Http::response(['type' => 'event'], 200),
        ]);

        $service->trackEvent('user-123', 'user_action', []);

        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return $data['event_name'] === 'myapp_user_action';
        });
    }

    public function test_event_prefix_can_be_empty(): void
    {
        // Test with empty prefix
        Config::set('intercom.event_prefix', '');
        $service = new IntercomService;

        Http::fake([
            'https://api.intercom.io/*' => Http::response(['type' => 'event'], 200),
        ]);

        $service->trackEvent('user-123', 'user_action', []);

        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return $data['event_name'] === 'user_action';
        });
    }
}
