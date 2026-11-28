<?php

namespace App\Mcp\Tools\Concerns;

use App\Enums\AlertLevel;
use App\Enums\CheckType;
use App\Mcp\Serializer;
use App\Models\Check;
use App\Rules\NoAddressMasks;
use App\Services\Checks\CheckConfiguration;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * What the tools that create and change checks share: the arguments of a
 * check's configuration, and the configuration as a whole validated by the
 * rules of the check form (CheckConfiguration).
 */
trait WritesChecks
{
    use FindsCheck, WritesOnce;

    /**
     * How many other checks of its hostname or server an answer names.
     */
    private const int OTHER_CHECKS = 10;

    /**
     * What can change without the rest of the check being checked again.
     */
    private const array LOOSE_FIELDS = ['name', 'alert_level', 'enabled'];

    /**
     * The configuration a tool takes: what the form has, but its type and
     * what it belongs to (create_check takes those itself).
     *
     * @return array<string, Type>
     */
    protected function configurationSchema(JsonSchema $schema, bool $partial): array
    {
        $types = implode('; ', array_map(
            fn (CheckType $type): string => $type->value.': '.(CheckConfiguration::settingsFor($type) === [] ? 'none' : implode(', ', CheckConfiguration::settingsFor($type))),
            CheckType::cases(),
        ));

        return [
            'name' => $schema->string()->max(CheckConfiguration::MAX_NAME)->nullable()->description('Default: the type and the host of the target, such as "HTTP app.example.com"'.($partial ? '; null makes it that again.' : '.')),
            'target' => $schema->string()->max(CheckConfiguration::MAX_TARGET)->description('http and keyword: a full URL (https://app.example.com/, no credentials); tls: a name with an optional port (app.example.com:443); tcp: host and port (db.example.com:3306); dns: a name; ping: a name or IP address.'
                .($partial ? '' : ' Default for a hostname: the target its type takes for that name.')),
            'settings' => $schema->object([
                'keyword' => $schema->string()->max(CheckConfiguration::MAX_KEYWORD)->description('keyword: must appear on the page (not case-sensitive). Required for that type.'),
                'expected_status' => $schema->integer()->min(100)->max(599)->description('http, keyword: the status code it must answer with. Default 200-299, or 300-399 with redirects_to.'),
                'redirects_to' => $schema->string()->max(253)->description('http: the name it must redirect to (just the name, such as example.com), checked instead of following the redirect.'),
                'accept_any_certificate' => $schema->boolean()->description('http, keyword: don\'t verify the certificate (self-signed, or of a CA of your own). Default for a hostname only on the local network: true.'),
                'warn_days' => $schema->integer()->min(1)->max(CheckConfiguration::MAX_WARN_DAYS)->description('tls: days before expiry it starts to warn. Default '.CheckConfiguration::DEFAULT_WARN_DAYS.'.'),
            ])->description('The settings of its type ('.$types.').'
                .($partial ? ' Only those you give change; null clears one.' : '')),
            'interval_seconds' => $schema->integer()->enum(CheckConfiguration::INTERVALS)->description('How often it runs. Default: 21600 for tls, 300 for dns, 60 for the rest.'.($partial ? ' A check that is not up runs again within '.Check::RETRY_SECONDS.' seconds.' : '')),
            'failure_threshold' => $schema->integer()->min(1)->max(CheckConfiguration::MAX_THRESHOLD)->description('Down after this many failed runs in a row. Default 2 for tls and dns, 3 for the rest.'),
            'success_threshold' => $schema->integer()->min(1)->max(CheckConfiguration::MAX_THRESHOLD)->description('Up again after this many good runs in a row. Default 1 for tls and dns, 2 for the rest.'),
            'alert_level' => $schema->string()->enum(AlertLevel::class)->description('critical wakes someone up (Pushover with emergency priority); normal is a notification; silent is only shown in Herdbook.'.($partial ? '' : ' Default normal.')),
            'enabled' => $schema->boolean()->description('False pauses it: it doesn\'t run or alert, and a repeating emergency alarm of it stops.'.($partial ? '' : ' Default true.')),
        ];
    }

    /**
     * The arguments of the configuration, each on its own; the result as a
     * whole is checked by assertConfiguration(). $partial: a change, in
     * which only the name and settings can be cleared.
     *
     * @return array<string, mixed>
     */
    protected function configurationRules(bool $partial): array
    {
        $given = $partial ? ['sometimes', 'required'] : ['nullable'];

        return [
            'name' => $this->plainTextRules(CheckConfiguration::MAX_NAME),
            'target' => ['bail', ...$given, 'string', 'max:'.CheckConfiguration::MAX_TARGET, new NoAddressMasks, self::reachableTarget()],
            'settings' => ['bail', 'nullable', 'array'],
            'settings.keyword' => $this->plainTextRules(CheckConfiguration::MAX_KEYWORD),
            'settings.expected_status' => ['nullable', 'numeric', 'integer'],
            'settings.redirects_to' => ['bail', 'nullable', 'string', new NoAddressMasks],
            'settings.accept_any_certificate' => ['nullable', 'boolean'],
            'settings.warn_days' => ['nullable', 'numeric', 'integer'],
            // Numeric first: Laravel's integer rule takes JSON true for 1.
            'interval_seconds' => [...$given, 'numeric', 'integer'],
            'failure_threshold' => [...$given, 'numeric', 'integer'],
            'success_threshold' => [...$given, 'numeric', 'integer'],
            'alert_level' => [...$given, 'string'],
            'enabled' => [...$given, 'boolean'],
        ];
    }

    /**
     * The configuration as it will be stored: what is given over $current
     * (the stored one, or the defaults of a new check), with the settings
     * the type takes, merged key by key, and what is cleared left out.
     *
     * @param  array<string, mixed>  $input  validated
     * @param  array<string, mixed>  $current  its type, target, settings, ...
     * @return array<string, mixed>
     */
    protected static function configuration(array $input, array $current): array
    {
        $configuration = [...$current, ...Arr::only($input, ['name', 'target', 'interval_seconds', 'failure_threshold', 'success_threshold', 'alert_level', 'enabled'])];

        foreach (['interval_seconds', 'failure_threshold', 'success_threshold'] as $field) {
            if (is_numeric($configuration[$field] ?? null)) {
                $configuration[$field] = (int) $configuration[$field];
            }
        }

        if (is_string($configuration['enabled'] ?? null) || is_int($configuration['enabled'] ?? null)) {
            $configuration['enabled'] = filter_var($configuration['enabled'], FILTER_VALIDATE_BOOLEAN);
        }

        $settings = $input['settings'] ?? [];

        // As the form's input: a name typed with spaces or capitals.
        if (is_string($settings['redirects_to'] ?? null)) {
            $settings['redirects_to'] = CheckConfiguration::normalizeRedirect($settings['redirects_to']);
        }

        if (isset($settings['accept_any_certificate'])) {
            $settings['accept_any_certificate'] = filter_var($settings['accept_any_certificate'], FILTER_VALIDATE_BOOLEAN);
        }

        $configuration['settings'] = [...($current['settings'] ?? []), ...$settings];

        return $configuration;
    }

    /**
     * Refused unless the configuration as a whole passes the form's rules;
     * the settings as they are stored (normalized, empty ones left out:
     * null when none are left).
     *
     * @param  array<string, mixed>  $configuration  configuration()
     * @param  array<string, mixed>  $given  the settings the agent gave (unknown ones are refused, stored ones of another type dropped)
     * @return array<string, mixed>
     */
    protected function assertConfiguration(array $configuration, array $given = []): array
    {
        $type = CheckConfiguration::type($configuration['type'] ?? null);
        $known = CheckConfiguration::settingsFor($type);
        $unknown = array_diff(array_keys($given), $known);

        if ($type !== null && $unknown !== []) {
            throw self::named(ValidationException::withMessages(['settings' => $known === []
                ? __('A :type check takes no settings.', ['type' => $type->value])
                : __('Not a setting of a :type check: :unknown. It takes: :known.', ['type' => $type->value, 'unknown' => implode(', ', $unknown), 'known' => implode(', ', $known)])]));
        }

        $settings = array_filter(
            Arr::only($configuration['settings'] ?? [], $known),
            fn (mixed $value): bool => $value !== null && $value !== '' && $value !== false,
        );
        $configuration['settings'] = $settings;

        $rules = CheckConfiguration::rules($configuration);
        $validator = Validator::make($configuration, $rules, CheckConfiguration::messages(), array_combine(array_keys($rules), array_keys($rules)));

        if ($validator->fails()) {
            throw self::named(new ValidationException($validator));
        }

        foreach (['expected_status', 'warn_days'] as $key) {
            if (array_key_exists($key, $settings)) {
                $settings[$key] = (int) $settings[$key];
            }
        }

        return [...$configuration, 'settings' => $settings === [] ? null : $settings];
    }

    /**
     * Refused unless these fields of the configuration pass the form's rules.
     *
     * @param  array<string, mixed>  $configuration  configuration()
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    protected function assertFields(array $configuration, array $fields): array
    {
        $rules = array_intersect_key(CheckConfiguration::rules($configuration), array_flip($fields));
        $validator = Validator::make($configuration, $rules, [], array_combine(array_keys($rules), array_keys($rules)));

        if ($validator->fails()) {
            throw self::named(new ValidationException($validator));
        }

        return $configuration;
    }

    /**
     * Not Herdbook's own host, its containers or a cloud's metadata service:
     * an agent can't use a check to look at what only the host reaches
     * there. Refused: localhost, a name without a dot (a container such as
     * "app" or "vaultwarden"), an address in a form other than the usual
     * one (127.1, 2130706433, 0x7f.0.0.1), and a loopback, unspecified or
     * link-local address, also mapped into IPv6. A name that resolves to
     * one gets through: names are not resolved here.
     */
    protected static function reachableTarget(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! self::isReachableHost(mb_strtolower(Check::hostOf((string) $value)))) {
                $fail(__('An agent cannot check the host itself, a name without a dot or a link-local address. Ask a person to set up this check in Herdbook.'));
            }
        };
    }

    private static function isReachableHost(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = (string) inet_pton($host);

            // ::ffff:127.0.0.1 and ::127.0.0.1 are IPv4 addresses.
            if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff") || (str_starts_with($packed, str_repeat("\0", 12)) && $packed !== str_repeat("\0", 15)."\1")) {
                return self::isReachableHost((string) inet_ntop(substr($packed, 12)));
            }

            return ! in_array($packed, [str_repeat("\0", 16), str_repeat("\0", 15)."\1"], true)
                && ! (ord($packed[0]) === 0xFE && (ord($packed[1]) & 0xC0) === 0x80);
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return preg_match('/^(127|0|169\.254)\./', $host) !== 1;
        }

        return str_contains($host, '.')
            && $host !== 'localhost' && ! str_ends_with($host, '.localhost')
            // Numbers in another form than four decimal ones: an address.
            && preg_match('/^(0x[0-9a-f]+|\d+)(\.(0x[0-9a-f]*|\d*))*$/i', $host) !== 1;
    }

    /**
     * The check as stored, with its "version"; in "other_checks" the other
     * checks of its hostname or server, so a duplicate shows.
     */
    protected function answer(Check $check, bool $unchanged = false): ResponseFactory
    {
        // As stored: MySQL keeps the keys of JSON in an order of its own, which version() covers.
        $check->refresh()->load(Serializer::CHECK_RELATIONS);

        $others = Check::query()
            ->whereKeyNot($check->getKey())
            ->when($check->hostname_id, fn ($query, int $id) => $query->where('hostname_id', $id), fn ($query) => $query->where('server_id', $check->server_id))
            ->with(Serializer::CHECK_RELATIONS)
            ->worstFirst()
            ->limit(self::OTHER_CHECKS)
            ->get();

        return Response::structured([
            'check' => Serializer::check($check),
            'other_checks' => $others->map(Serializer::check(...))->all(),
            ...($unchanged ? ['unchanged' => true] : []),
        ]);
    }

    /**
     * Changed by someone else since the agent read it.
     */
    protected function changedSince(): Response
    {
        return Response::error(__('This check changed since you read it. Read it again with get_check.'));
    }

    protected function versionSchema(JsonSchema $schema, string $when): Type
    {
        return $this->versionSchemaFrom($schema, $when, 'get_check, list_checks');
    }

    /**
     * What a description tells an agent about the answer.
     */
    protected static function answerSentence(): string
    {
        return 'The answer has the check as stored, with its "version", and in "other_checks" up to '.self::OTHER_CHECKS.' other checks of the same hostname or server.';
    }
}
