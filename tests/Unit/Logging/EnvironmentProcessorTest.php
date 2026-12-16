<?php

namespace NuiMarkets\LaravelSharedUtils\Tests\Unit\Logging;

use Illuminate\Http\Request;
use NuiMarkets\LaravelSharedUtils\Logging\EnvironmentProcessor;
use NuiMarkets\LaravelSharedUtils\Tests\TestCase;
use NuiMarkets\LaravelSharedUtils\Tests\Utils\LoggingTestHelpers;
use PHPUnit\Framework\Attributes\DataProvider;

class EnvironmentProcessorTest extends TestCase
{
    use LoggingTestHelpers;

    private array $trustedProxies;

    private int $trustedHeaderSet;

    private \ReflectionProperty $consoleFlag;

    private mixed $consoleFlagValue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->trustedProxies = Request::getTrustedProxies();
        $this->trustedHeaderSet = Request::getTrustedHeaderSet();

        // The processor only reads the request outside the console, and PHPUnit is the console.
        $this->consoleFlag = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $this->consoleFlagValue = $this->consoleFlag->getValue($this->app);
        $this->consoleFlag->setValue($this->app, false);
    }

    protected function tearDown(): void
    {
        $this->consoleFlag->setValue($this->app, $this->consoleFlagValue);
        Request::setTrustedProxies($this->trustedProxies, $this->trustedHeaderSet);
        parent::tearDown();
    }

    private function processWith(string $xff, array $trustedProxies): array
    {
        $request = Request::create('/api/orders', 'GET', [], [], [], [
            'REMOTE_ADDR' => '10.0.1.20',
            'HTTP_X_FORWARDED_FOR' => $xff,
        ]);
        Request::setTrustedProxies($trustedProxies, Request::HEADER_X_FORWARDED_FOR);
        $this->app->instance('request', $request);

        return (new EnvironmentProcessor)($this->createMonolog3Record())->extra;
    }

    public function test_request_ip_is_not_taken_from_a_spoofed_forwarded_header()
    {
        $extra = $this->processWith('string', ['10.0.1.20']);

        $this->assertSame('10.0.1.20', $extra['request.ip']);
    }

    public function test_request_ip_is_the_resolved_client_not_the_leftmost_entry()
    {
        $extra = $this->processWith('198.51.100.9, 203.0.113.42', ['10.0.1.20']);

        $this->assertSame('203.0.113.42', $extra['request.ip']);
    }

    public function test_request_ip_ignores_the_header_when_the_caller_is_not_trusted()
    {
        $extra = $this->processWith('203.0.113.42', []);

        $this->assertSame('10.0.1.20', $extra['request.ip']);
    }

    public function test_console_records_carry_no_request_fields()
    {
        $this->consoleFlag->setValue($this->app, true);

        $extra = $this->processWith('203.0.113.42', ['10.0.1.20']);

        $this->assertArrayNotHasKey('request.ip', $extra);
    }

    private function queryFor(string $uri): string
    {
        $this->app->instance('request', Request::create($uri, 'GET'));

        return (new EnvironmentProcessor)($this->createMonolog3Record())->extra['request.query'];
    }

    public function test_a_token_in_the_query_string_is_redacted_and_the_other_parameters_kept()
    {
        $query = $this->queryFor('/?action=clear-cache&token=s3cr3t-value');

        $this->assertSame('action=clear-cache&token=[REDACTED]', $query);
    }

    public static function credentialParameters(): array
    {
        return [
            'access_token' => ['/?access_token=s3cr3t-value&page=2', 'access_token=[REDACTED]&page=2'],
            'upper case name' => ['/?TOKEN=s3cr3t-value', 'TOKEN=[REDACTED]'],
            'password' => ['/?password=s3cr3t-value', 'password=[REDACTED]'],
            'api_key' => ['/?api_key=s3cr3t-value', 'api_key=[REDACTED]'],
            'array parameter' => ['/?token[]=s3cr3t-value', 'token%5B0%5D=[REDACTED]'],
            'percent-encoded name' => ['/?%74oken=s3cr3t-value', 'token=[REDACTED]'],
            'nested name' => ['/?filter[token]=s3cr3t-value', 'filter%5Btoken%5D=[REDACTED]'],
            'dotted alias PHP reads as api_key' => ['/?api.key=s3cr3t-value', 'api.key=[REDACTED]'],
            'space alias PHP reads as api_key' => ['/?api+key=s3cr3t-value', 'api%20key=[REDACTED]'],
            'unclosed bracket alias PHP reads as api_key' => ['/?api[key=s3cr3t-value', 'api%5Bkey=[REDACTED]'],
            'two credentials in one query' => ['/?token=s3cr3t-value&password=s3cr3t-value', 'password=[REDACTED]&token=[REDACTED]'],
            'camelCase apiKey' => ['/?apiKey=s3cr3t-value', 'apiKey=[REDACTED]'],
            'hyphenated api-key' => ['/?api-key=s3cr3t-value', 'api-key=[REDACTED]'],
            'x-api-key' => ['/?x-api-key=s3cr3t-value', 'x-api-key=[REDACTED]'],
        ];
    }

    #[DataProvider('credentialParameters')]
    public function test_credential_parameters_are_redacted_whatever_their_spelling(string $uri, string $expected)
    {
        $query = $this->queryFor($uri);

        $this->assertSame($expected, $query);
        $this->assertStringNotContainsString('s3cr3t-value', $query);
    }

    public function test_a_query_without_credentials_is_logged_unchanged()
    {
        $this->assertSame('include=items&page=2', $this->queryFor('/?page=2&include=items'));
        $this->assertSame('', $this->queryFor('/'));
    }

    public function test_an_empty_credential_value_stays_visible()
    {
        // Nothing to leak, and an empty token is worth seeing when a call is refused.
        $this->assertSame('token=', $this->queryFor('/?token'));
        $this->assertSame('action=clear-cache&token=', $this->queryFor('/?action=clear-cache&token='));
    }
}
