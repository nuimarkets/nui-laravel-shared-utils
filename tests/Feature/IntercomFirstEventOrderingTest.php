<?php

namespace NuiMarkets\LaravelSharedUtils\Tests\Feature;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use NuiMarkets\LaravelSharedUtils\Events\IntercomEvent;
use NuiMarkets\LaravelSharedUtils\Listeners\IntercomListener;
use NuiMarkets\LaravelSharedUtils\Services\IntercomService;
use NuiMarkets\LaravelSharedUtils\Tests\TestCase;
use NuiMarkets\LaravelSharedUtils\Tests\Utils\IntercomTestHelpers;

/**
 * The sign-in of a user new to Intercom, through a real FIFO queue and worker.
 *
 * The consuming service fires the login event and then queues the contact create in the
 * same request, so one worker runs the event first, while the contact does not exist.
 */
class IntercomFirstEventOrderingTest extends TestCase
{
    use IntercomTestHelpers;

    private const EMAIL = 'first.login@example.com';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIntercomConfig(['contact_retry_delay' => 0]);
        $this->app->singleton(IntercomService::class);

        config(['queue.default' => 'database', 'queue.connections.database' => [
            'driver' => 'database',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
        ]]);
        Schema::create('jobs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });

        Event::listen(IntercomEvent::class, IntercomListener::class);
    }

    public function test_the_first_event_of_a_new_user_lands_after_their_contact_is_created(): void
    {
        $contactExists = false;
        Http::fake(function (Request $request) use (&$contactExists) {
            if (str_ends_with($request->url(), '/contacts')) {
                $contactExists = true;

                return Http::response(['type' => 'contact', 'id' => 'contact-1'], 200);
            }

            return $contactExists
                ? Http::response([], 202)
                : Http::response(['type' => 'error.list', 'errors' => [['code' => 'not_found', 'message' => 'User Not Found']]], 404);
        });

        // The consuming service's order: event first, then the contact create.
        event(new IntercomEvent(self::EMAIL, 'logged_in'));
        CreateIntercomContactAfterLogin::dispatch(self::EMAIL);

        // --tries=1 as the worker default: the listener's own tries must carry the retry.
        $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1])
            ->assertExitCode(0);

        $sent = Http::recorded()->map(fn (array $pair) => [
            parse_url($pair[0]->url(), PHP_URL_PATH),
            $pair[1]->status(),
        ])->all();

        $this->assertSame([
            ['/events', 404],
            ['/contacts', 200],
            ['/events', 202],
        ], $sent);
        $this->assertSame(0, \DB::table('jobs')->count());
        $this->assertSame(0, \DB::table('failed_jobs')->count());
    }
}

/**
 * Stands in for the consuming service's contact sync job (connect-auth SyncIntercomContact).
 */
class CreateIntercomContactAfterLogin implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(public string $email) {}

    public function handle(IntercomService $intercom): void
    {
        $intercom->createOrUpdateUser($this->email, ['email' => $this->email]);
    }
}
