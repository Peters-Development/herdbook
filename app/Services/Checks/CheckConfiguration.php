<?php

namespace App\Services\Checks;

use App\Enums\AlertLevel;
use App\Enums\CheckType;
use App\Models\Check;
use App\Models\Hostname;
use Closure;
use Illuminate\Validation\Rule;

/**
 * What a check may be configured as: the limits, the settings each type
 * takes and the shape of its target. The check form (CheckForm) and the
 * agent tools (WritesChecks) validate against the same rules.
 */
final class CheckConfiguration
{
    public const int MAX_NAME = 255;

    public const int MAX_TARGET = 500;

    public const int MAX_KEYWORD = 255;

    public const int MAX_THRESHOLD = 10;

    public const int MAX_WARN_DAYS = 90;

    public const int DEFAULT_WARN_DAYS = 14;

    /**
     * How often a check may run, in seconds (the form's choices).
     */
    public const array INTERVALS = [60, 120, 300, 900, 3600, 21600, 86400];

    private const string HOST = '(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*|\d{1,3}(?:\.\d{1,3}){3}|\[[0-9a-f:.]+\])';

    /**
     * The settings a type takes; the form shows only these.
     *
     * @return list<string>
     */
    public static function settingsFor(?CheckType $type): array
    {
        return match ($type) {
            CheckType::Http => ['expected_status', 'redirects_to', 'accept_any_certificate'],
            CheckType::Keyword => ['keyword', 'expected_status', 'accept_any_certificate'],
            CheckType::Tls => ['warn_days'],
            default => [],
        };
    }

    /**
     * Validation rules for a check as a whole, as it will be stored: the
     * same rules as the form's fields. $configuration gives the type and the
     * settings the rules depend on.
     *
     * @param  array<string, mixed>  $configuration
     * @return array<string, list<mixed>>
     */
    public static function rules(array $configuration): array
    {
        $type = self::type($configuration['type'] ?? null);
        $settings = is_array($configuration['settings'] ?? null) ? $configuration['settings'] : [];

        return [
            'type' => ['required', Rule::enum(CheckType::class)],
            'name' => ['nullable', 'string', 'max:'.self::MAX_NAME],
            'target' => ['required', 'string', 'max:'.self::MAX_TARGET, self::targetRule($type)],
            'settings' => ['nullable', 'array'],
            'settings.keyword' => [$type === CheckType::Keyword ? 'required' : 'nullable', 'string', 'max:'.self::MAX_KEYWORD],
            'settings.expected_status' => ['nullable', 'integer', 'between:100,599', self::redirectStatusRule($type, $settings['redirects_to'] ?? null)],
            'settings.redirects_to' => ['nullable', 'string', 'max:253', 'regex:'.self::redirectPattern()],
            'settings.accept_any_certificate' => ['nullable', 'boolean'],
            'settings.warn_days' => ['nullable', 'integer', 'between:1,'.self::MAX_WARN_DAYS],
            'interval_seconds' => ['required', 'integer', Rule::in(self::INTERVALS)],
            'failure_threshold' => ['required', 'integer', 'between:1,'.self::MAX_THRESHOLD],
            'success_threshold' => ['required', 'integer', 'between:1,'.self::MAX_THRESHOLD],
            'alert_level' => ['required', Rule::enum(AlertLevel::class)],
            'enabled' => ['required', 'boolean'],
        ];
    }

    /**
     * The messages of rules() that are Herdbook's own.
     *
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return ['settings.redirects_to.regex' => self::redirectMessage()];
    }

    public static function redirectPattern(): string
    {
        return '/^'.Hostname::NAME_PATTERN.'$/i';
    }

    public static function redirectMessage(): string
    {
        return __('Enter just the name, like example.com (no https:// or path).');
    }

    /**
     * "Must redirect to" as it is stored: lowercase, trimmed, null when empty.
     */
    public static function normalizeRedirect(?string $host): ?string
    {
        return filled($host) ? mb_strtolower(trim($host)) : null;
    }

    /**
     * A target of the shape $type expects.
     */
    public static function targetRule(?CheckType $type): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($type): void {
            $message = self::targetError($type, (string) $value);

            if ($message !== null) {
                $fail($message);
            }
        };
    }

    /**
     * A redirect ("Must redirect to") answers with a 3xx.
     */
    public static function redirectStatusRule(?CheckType $type, mixed $redirectsTo): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($type, $redirectsTo): void {
            if ($type === CheckType::Http && filled($redirectsTo) && filled($value) && ((int) $value < 300 || (int) $value > 399)) {
                $fail(__('A redirect has a status code from 300 to 399.'));
            }
        };
    }

    /**
     * $host as a target of $type; an http(s) URL is kept when the type is
     * HTTP and $current already is one.
     */
    public static function targetFor(CheckType $type, string $host, ?string $current = null): string
    {
        return match ($type) {
            CheckType::Http, CheckType::Keyword => $current !== null && preg_match('#^https?://#i', $current) ? $current : "https://{$host}/",
            CheckType::Tls => "{$host}:443",
            CheckType::Tcp => $current !== null && preg_match('/:\d+$/', $current) && ! str_contains($current, '://') ? $current : "{$host}:443",
            CheckType::Dns, CheckType::Ping => $host,
        };
    }

    public static function targetError(?CheckType $type, string $target): ?string
    {
        $host = '/^'.self::HOST.'$/i';
        $hostAndPort = '/^'.self::HOST.':\d{1,5}$/i';
        $hostWithOptionalPort = '/^'.self::HOST.'(?::\d{1,5})?$/i';

        $port = preg_match('/:(\d+)$/', $target, $matches) === 1 ? (int) $matches[1] : null;

        return match (true) {
            $port !== null && ($port < 1 || $port > 65535) && ! $type?->isHttp() => __('A port is between 1 and 65535.'),
            $type?->isHttp() && ! Check::isValidHttpTarget($target) => __('A full URL, starting with https:// or http://, with a valid port and no credentials.'),
            $type === CheckType::Tcp && ! preg_match($hostAndPort, $target) => __('Host and port, like db.example.com:3306.'),
            $type === CheckType::Tls && ! preg_match($hostWithOptionalPort, $target) => __('A name, optionally with a port, like app.example.com:443 (no https://).'),
            in_array($type, [CheckType::Dns, CheckType::Ping], true) && ! preg_match($host, $target) && filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false => __('Just a name or IP address, no port or path.'),
            default => null,
        };
    }

    public static function type(mixed $state): ?CheckType
    {
        return $state instanceof CheckType ? $state : CheckType::tryFrom((string) $state);
    }
}
