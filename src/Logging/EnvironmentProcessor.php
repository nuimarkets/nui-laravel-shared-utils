<?php

namespace NuiMarkets\LaravelSharedUtils\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Log Processor for environment info etc
 */
class EnvironmentProcessor implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $extraInfo = [
            'environment' => env('APP_ENV', 'testing'),
            'hostname' => gethostname(),
        ];

        if (! empty(env('GIT_COMMIT'))) {
            // Git info
            $extraInfo['git.commit'] = env('GIT_COMMIT');
            $extraInfo['git.branch'] = env('GIT_BRANCH');
            $extraInfo['git.tag'] = env('GIT_TAG');
        }

        // Add command-specific information if it's a console command
        if (app()->runningInConsole()) {
            global $argv;
            $extraInfo['command'] = $argv[1] ?? '';
        } else {
            // Add request-specific information only if in a web request context
            if (app()->bound('request') && request()) {
                $amzTraceId = request()->header('x-amzn-trace-id', '');
                preg_match('/Root=(1-[a-z0-9]+-[a-z0-9]+)/', $amzTraceId, $matches);

                $extraInfo = array_merge($extraInfo, [
                    'request.amz-trace-id' => $matches[1] ?? '',
                    // Resolved by the trusted-proxy middleware. The raw X-Forwarded-For
                    // header is client-controlled and may not even hold an IP.
                    'request.ip' => request()->ip() ?? '',
                    'request.method' => request()->method() ?? '',
                    'request.url' => request()->url() ?? '',
                    'request.path' => request()->path() ?? '',
                    'request.route' => request()->route()?->uri() ?? '',
                    'request.query' => self::redactCredentials(request()->getQueryString() ?? ''),
                    'request.user-agent' => request()->userAgent() ?? '',
                ]);
            }
        }

        return $record->with(extra: array_merge($record->extra, $extraInfo));
    }

    /**
     * Replace the value of each query parameter named like a credential, so a value
     * sent as `?token=` never reaches the logs. SensitiveDataProcessor cannot do it:
     * it matches field names, and this field is named `request.query`.
     */
    private static function redactCredentials(string $query): string
    {
        $pairs = explode('&', $query);

        foreach ($pairs as $i => $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if ($value === '') {
                continue;
            }

            // Match the name the application reads: PHP turns dots, spaces and an unclosed
            // `[` in a parameter name into underscores, so `api.key`, `api+key` and `api[key`
            // all arrive as `api_key`, while getQueryString() keeps them as `api.key`,
            // `api%20key` and `api%5Bkey`. Mapping every `[` over-redacts `api[key]` too.
            $nameLower = strtolower(strtr(rawurldecode($name), ['.' => '_', ' ' => '_', '[' => '_']));
            foreach (SensitiveDataProcessor::CREDENTIAL_KEYS as $credential) {
                if (str_contains($nameLower, $credential)) {
                    $pairs[$i] = $name.'=[REDACTED]';
                    break;
                }
            }
        }

        return implode('&', $pairs);
    }
}
