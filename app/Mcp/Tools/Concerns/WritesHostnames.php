<?php

namespace App\Mcp\Tools\Concerns;

use App\Mcp\Serializer;
use App\Models\Check;
use App\Models\Environment;
use App\Models\Hostname;
use App\Rules\NoAddressMasks;
use App\Rules\ReachableHost;
use App\Services\Checks\DefaultChecks;
use App\Services\Inventory\HostnameRules;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * What create_hostname and update_hostname share: the fields of the
 * hostname form (not its notes, which an agent never reads), its domain
 * found from its name, and "Turn on monitoring" (DefaultChecks).
 */
trait WritesHostnames
{
    use WritesInventory;

    /**
     * How many checks of the hostname an answer names.
     */
    private const int CHECKS_NAMED = 10;

    /**
     * How many expected addresses a hostname takes.
     */
    private const int MAX_EXPECTED_IPS = 20;

    /**
     * @return array<string, Type>
     */
    protected function hostnameSchema(JsonSchema $schema, bool $partial): array
    {
        return [
            'fqdn' => $schema->string()->max(HostnameRules::MAX_NAME)->description('The name, such as shop.example.com, or a wildcard (*.example.com). Its domain must be in Herdbook: the hostname goes under it.'),
            'environment_id' => $schema->integer()->min(1)->nullable()->description('The environment it points at. '.self::ENVIRONMENT_ID),
            'purpose' => $schema->string()->max(255)->nullable()->description('What it is for, such as website, admin, api or mail.'),
            'redirects_to' => $schema->string()->max(HostnameRules::MAX_NAME)->nullable()->description('Only if this name sends visitors elsewhere, such as www to the name without www: that name. Monitoring then checks the redirect.'),
            'behind_proxy' => $schema->boolean()->description('It is behind a proxy (Cloudflare): its DNS record doesn\'t point at the server itself, and monitoring doesn\'t check its DNS.'.($partial ? '' : ' Default false.')),
            'local_only' => $schema->boolean()->description('Only on the local network: in local DNS, with a certificate of its own CA. A name under a local domain is always local.'.($partial ? '' : ' Default false.')),
            'expected_ips' => $schema->array()->items($schema->string())->max(self::MAX_EXPECTED_IPS)->nullable()->description('The addresses its DNS check expects, when they are not those of its environment\'s servers. Shown back masked.'.($partial ? ' A list replaces the one there is, so give them all (you can\'t keep the masked ones by sending them back); an empty one clears it.' : '')),
            'monitor' => $schema->boolean()->description('True turns on monitoring, as "Turn on monitoring" in the panel: checks for HTTPS (or its redirect), its certificate and, without a proxy, its DNS; a local name gets the HTTPS check only, a wildcard none. An outage of a production site that doesn\'t redirect alerts as critical. Checks of a type it has already stay as they are. False changes nothing: pause a check with update_check.'),
        ];
    }

    /**
     * The arguments, each on its own; the name under its domain, and not
     * taken, is checked by hostnameAttributes().
     *
     * @return array<string, mixed>
     */
    protected function hostnameRules(bool $partial): array
    {
        return [
            'fqdn' => ['bail', ...self::requiredOnCreate($partial), 'string', 'max:'.HostnameRules::MAX_NAME, new NoAddressMasks, self::matches(HostnameRules::namePattern(), HostnameRules::nameMessage()), new ReachableHost(__('An agent cannot add the host itself, a name without a dot or a link-local address. Ask a person to add it in Herdbook.'))],
            'environment_id' => ['bail', 'nullable', 'numeric', 'integer', self::present(Environment::class, fn (mixed $id): string => __('No environment has id :id. search_inventory finds them, in the environments of a project.', ['id' => $id]))],
            'purpose' => $this->plainTextRules(255),
            'redirects_to' => ['bail', 'nullable', 'string', 'max:'.HostnameRules::MAX_NAME, new NoAddressMasks, self::matches(HostnameRules::redirectPattern(), HostnameRules::redirectMessage())],
            'behind_proxy' => [...self::givenOrDefault($partial), 'boolean'],
            'local_only' => [...self::givenOrDefault($partial), 'boolean'],
            'expected_ips' => ['bail', 'nullable', 'list', 'max:'.self::MAX_EXPECTED_IPS],
            'expected_ips.*' => ['bail', 'required', 'string', new NoAddressMasks, 'ip', 'distinct'],
            'monitor' => ['nullable', 'boolean'],
        ];
    }

    /**
     * The attributes the arguments set over $current (the stored ones, or
     * none for a new hostname): its domain from its name, refused when no
     * domain in Herdbook holds it, the name is taken, or it would redirect
     * to itself.
     *
     * @param  array<string, mixed>  $input  validated
     * @return array<string, mixed>
     */
    protected function hostnameAttributes(array $input, ?Hostname $current = null): array
    {
        $attributes = Arr::only($input, ['fqdn', 'environment_id', 'purpose', 'redirects_to', 'behind_proxy', 'local_only', 'expected_ips']);

        foreach (['behind_proxy', 'local_only'] as $switch) {
            if (array_key_exists($switch, $attributes)) {
                $attributes[$switch] = self::boolean($attributes[$switch]);
            }
        }

        if (array_key_exists('environment_id', $attributes) && $attributes['environment_id'] !== null) {
            $attributes['environment_id'] = (int) $attributes['environment_id'];
        }

        if (array_key_exists('expected_ips', $attributes)) {
            $attributes['expected_ips'] = blank($attributes['expected_ips']) ? null : array_values($attributes['expected_ips']);
        }

        // As the model stores them: lowercase, trimmed.
        foreach (['fqdn', 'redirects_to'] as $name) {
            if (filled($attributes[$name] ?? null)) {
                $attributes[$name] = mb_strtolower(trim($attributes[$name]));
            }
        }

        if (array_key_exists('fqdn', $attributes)) {
            $domain = HostnameRules::domainFor($attributes['fqdn'], $current?->domain);

            if ($domain === null) {
                throw self::named(ValidationException::withMessages(['fqdn' => __('No domain in Herdbook holds :fqdn. Ask a person to add its domain first.', ['fqdn' => $attributes['fqdn']])]));
            }

            $attributes['domain_id'] = $domain->id;
            self::assertValid($attributes, ['fqdn' => [self::free(Hostname::query(), 'fqdn', $current?->id, fn (Hostname $hostname): string => __('There is a hostname :fqdn already (id :id): change that one with update_hostname.', ['fqdn' => $hostname->fqdn, 'id' => $hostname->id]))]]);
        }

        // The name and its redirect as they will be, when either changes.
        $redirect = array_key_exists('redirects_to', $attributes) ? $attributes['redirects_to'] : $current?->redirects_to;

        if (filled($redirect) && (array_key_exists('fqdn', $attributes) || array_key_exists('redirects_to', $attributes))) {
            self::assertValid(['redirects_to' => $redirect], ['redirects_to' => [HostnameRules::notItselfRule($attributes['fqdn'] ?? $current?->fqdn)]]);
        }

        return $attributes;
    }

    /**
     * "Turn on monitoring" when the agent asks for it: how many checks it
     * created (null: it didn't ask).
     *
     * @param  array<string, mixed>  $input  validated
     */
    protected static function monitor(Hostname $hostname, array $input): ?int
    {
        return isset($input['monitor']) && self::boolean($input['monitor'])
            ? app(DefaultChecks::class)->createFor($hostname)
            : null;
    }

    /**
     * The hostname as search_inventory shows it, with its "version", its
     * checks ("checks"), and how many checks monitor created.
     */
    protected function hostnameAnswer(Hostname $hostname, ?int $created = null, bool $unchanged = false): ResponseFactory
    {
        $hostname = Hostname::query()->with(Serializer::HOSTNAME_RELATIONS)->findOrFail($hostname->getKey());
        $checks = Check::query()->where('hostname_id', $hostname->id)->with(Serializer::CHECK_RELATIONS)->worstFirst()->limit(self::CHECKS_NAMED)->get();

        return Response::structured([
            'hostname' => Serializer::hostname($hostname),
            'checks' => $checks->map(Serializer::check(...))->all(),
            ...($created === null ? [] : ['checks_created' => $created]),
            ...($unchanged ? ['unchanged' => true] : []),
        ]);
    }

    /**
     * A value that matches $pattern, or $message.
     */
    private static function matches(string $pattern, string $message): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($pattern, $message): void {
            if (preg_match($pattern, (string) $value) !== 1) {
                $fail($message);
            }
        };
    }

    protected static function hostnameSentence(): string
    {
        return 'Its notes are not yours to write: a person keeps them in Herdbook. '
            .'The answer has the hostname as search_inventory shows it, with its "version", and in "checks" up to '.self::CHECKS_NAMED.' of its checks.';
    }

    protected function notFound(mixed $id): Response
    {
        return Response::error(__('No hostname has id :id. search_inventory finds the ids.', ['id' => $id]));
    }

    protected function changedSince(): Response
    {
        return Response::error(__('This hostname changed since you read it. Read it again with search_inventory.'));
    }
}
