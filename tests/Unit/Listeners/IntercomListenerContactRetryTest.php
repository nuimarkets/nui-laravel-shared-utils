<?php

namespace NuiMarkets\LaravelSharedUtils\Tests\Unit\Listeners;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use NuiMarkets\LaravelSharedUtils\Events\IntercomEvent;
use NuiMarkets\LaravelSharedUtils\Listeners\IntercomListener;
use NuiMarkets\LaravelSharedUtils\Services\IntercomService;
use NuiMarkets\LaravelSharedUtils\Tests\TestCase;
use NuiMarkets\LaravelSharedUtils\Tests\Utils\IntercomTestHelpers;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A user's first event can reach Intercom before their contact is created. The listener
 * retries such an event once, later, and never creates the contact itself.
 */
class IntercomListenerContactRetryTest extends TestCase
{
    use IntercomTestHelpers;

    private const EMAIL = 'new.user@example.com';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIntercomConfig();
        $this->app->instance(IntercomService::class, new IntercomService);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_an_event_for_a_contact_not_created_yet_is_released_once_and_lands_on_the_retry(): void
    {
        Http::fake([
            'https://api.intercom.io/events' => Http::sequence()
                ->push(['type' => 'error.list', 'errors' => [['code' => 'not_found', 'message' => 'User Not Found']]], 404)
                ->push([], 202),
        ]);

        Log::spy();

        $first = $this->queuedListener(attempts: 1);
        $first->job->shouldReceive('release')->once()->with(10);
        $first->handle($this->loginEvent());

        // A released first attempt is a normal retry, not a failure: it logs the retry and
        // stops there, without the failure warning.
        Log::shouldHaveReceived('info')
            ->with('Intercom contact not found, retrying the event once', Mockery::any())->once();
        Log::shouldNotHaveReceived('warning', ['Intercom event tracking failed', Mockery::any()]);

        $retry = $this->queuedListener(attempts: 2);
        $retry->job->shouldNotReceive('release');
        $retry->handle($this->loginEvent());

        $this->assertSame(['/events', '/events'], $this->sentPaths());
    }

    public function test_the_retry_sends_the_time_the_event_happened_not_the_time_of_the_retry(): void
    {
        Http::fake([
            'https://api.intercom.io/events' => Http::sequence()->push([], 404)->push([], 202),
        ]);
        // Fired well before either send, as a queued event is.
        $event = new IntercomEvent(self::EMAIL, 'logged_in', [], null, 1700000000);

        $first = $this->queuedListener(attempts: 1);
        $first->job->shouldReceive('release')->once()->with(10);
        $first->handle($event);

        $retry = $this->queuedListener(attempts: 2);
        $retry->job->shouldNotReceive('release');
        $retry->handle($event);

        $createdAt = Http::recorded()->map(fn (array $pair) => $pair[0]->data()['created_at'])->all();
        $this->assertSame([1700000000, 1700000000], $createdAt);
    }

    public function test_a_second_404_is_not_retried_again(): void
    {
        Http::fake(['https://api.intercom.io/*' => Http::response([], 404)]);
        Log::spy();

        $retry = $this->queuedListener(attempts: 2);
        $retry->job->shouldNotReceive('release');
        $retry->handle($this->loginEvent());

        $this->assertSame(['/events'], $this->sentPaths());
        Log::shouldHaveReceived('warning')->with('Intercom event tracking failed', Mockery::type('array'))->once();
    }

    #[DataProvider('statusesThatAreNotContactNotFound')]
    public function test_an_error_other_than_404_is_not_retried(int $status): void
    {
        Http::fake(['https://api.intercom.io/*' => Http::response([], $status)]);

        $listener = $this->queuedListener(attempts: 1);
        $listener->job->shouldNotReceive('release');
        $listener->handle($this->loginEvent());

        $this->assertSame(['/events'], $this->sentPaths());
    }

    public static function statusesThatAreNotContactNotFound(): array
    {
        return [
            '400 bad request' => [400],
            '401 unauthorized' => [401],
            '409 conflict' => [409],
            '422 unprocessable' => [422],
            '429 rate limited' => [429],
            '500 server error' => [500],
        ];
    }

    public function test_a_request_that_throws_is_not_retried(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection timed out'));

        $listener = $this->queuedListener(attempts: 1);
        $listener->job->shouldNotReceive('release');
        $listener->handle($this->loginEvent());

        Http::assertNothingSent();
    }

    public function test_an_event_keyed_by_a_non_email_id_is_not_retried(): void
    {
        Http::fake(['https://api.intercom.io/*' => Http::response([], 404)]);

        $listener = $this->queuedListener(attempts: 1);
        $listener->job->shouldNotReceive('release');
        $listener->handle(new IntercomEvent('0b6f2a4e-6a43-4a3c-9a39-0d7e4f9d2c11', 'logged_in'));

        $this->assertSame(['/events'], $this->sentPaths());
    }

    public function test_a_synchronous_run_logs_the_404_and_does_not_retry(): void
    {
        Http::fake(['https://api.intercom.io/*' => Http::response([], 404)]);
        Log::spy();

        (new IntercomListener)->handle($this->loginEvent());

        $this->assertSame(['/events'], $this->sentPaths());
        Log::shouldHaveReceived('warning')->with('Intercom event tracking failed', Mockery::type('array'))->once();
    }

    public function test_a_run_on_the_sync_queue_driver_logs_the_404_and_does_not_retry(): void
    {
        config(['queue.default' => 'sync']);
        Event::listen(IntercomEvent::class, IntercomListener::class);
        Http::fake(['https://api.intercom.io/*' => Http::response([], 404)]);
        Log::spy();

        event($this->loginEvent());

        $this->assertSame(['/events'], $this->sentPaths());
        Log::shouldHaveReceived('warning')->with('Intercom event tracking failed', Mockery::type('array'))->once();
        Log::shouldNotHaveReceived('info', ['Intercom contact not found, retrying the event once', Mockery::any()]);
    }

    public function test_the_retry_delay_comes_from_config(): void
    {
        config(['intercom.contact_retry_delay' => 3]);
        Http::fake(['https://api.intercom.io/*' => Http::response([], 404)]);

        $listener = $this->queuedListener(attempts: 1);
        $listener->job->shouldReceive('release')->once()->with(3);
        $listener->handle($this->loginEvent());

        $this->assertSame(['/events'], $this->sentPaths());
    }

    public function test_the_listener_is_queued_with_two_tries(): void
    {
        Queue::fake();
        Event::listen(IntercomEvent::class, IntercomListener::class);

        event($this->loginEvent());

        Queue::assertPushed(
            CallQueuedListener::class,
            fn (CallQueuedListener $job) => $job->class === IntercomListener::class && $job->tries === 2
        );
    }

    private function loginEvent(): IntercomEvent
    {
        return new IntercomEvent(self::EMAIL, 'logged_in', ['email' => self::EMAIL]);
    }

    /**
     * A listener as the queue worker hands it over: with a job that reports its attempt count.
     */
    private function queuedListener(int $attempts): IntercomListener
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('attempts')->andReturn($attempts);

        return (new IntercomListener)->setJob($job);
    }

    /**
     * Paths of the Intercom requests sent, in order. A listener that created contacts would
     * show a /contacts entry here.
     *
     * @return list<string>
     */
    private function sentPaths(): array
    {
        return array_map(
            fn (array $pair) => parse_url($pair[0]->url(), PHP_URL_PATH),
            Http::recorded(fn (Request $request) => true)->all()
        );
    }
}
