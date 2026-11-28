<?php

namespace App\Mcp\Tools\Concerns;

use App\Enums\ProviderKind;
use App\Enums\ServerStatus;
use App\Mcp\Serializer;
use App\Models\Provider;
use App\Models\Server;
use App\Rules\NoAddressMasks;
use App\Rules\ReachableHost;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * What create_server and update_server share: the fields of a server an
 * agent may write (not its notes, SSH details, costs or contract, which it
 * never reads either), with the limits of the server form.
 */
trait WritesServers
{
    use WritesInventory;

    /**
     * How many hosting providers a refusal names.
     */
    private const int PROVIDERS_NAMED = 20;

    /**
     * @return array<string, Type>
     */
    protected function serverSchema(JsonSchema $schema, bool $partial): array
    {
        $address = fn (string $what): Type => $schema->string()->max(45)->nullable()->description($what);

        return [
            'name' => $schema->string()->max(255)->description('Its name in Herdbook, unique, such as app-1 (the first label of `hostname -f`).'),
            'status' => $schema->string()->enum(ServerStatus::class)->description('active, maintenance (in use, being worked on) or decommissioned (retired: its checks are paused).'.($partial ? '' : ' Default active.')),
            'provider' => $schema->string()->max(255)->nullable()->description('The hosting provider it is rented from, by its name in Herdbook. Leave it out for a machine of your own.'),
            'provider_hostname' => $schema->string()->max(255)->nullable()->description('Its name at the provider, such as srv1234.provider.example.'),
            'os_name' => $schema->string()->max(255)->nullable()->description('Its operating system, such as Ubuntu.'),
            'os_version' => $schema->string()->max(20)->nullable()->description('The version of it, such as 24.04.'),
            'public_ipv4' => $address('Its public IPv4 address.'),
            'public_ipv6' => $address('Its public IPv6 address.'),
            'private_ip' => $address('Its address on a private network (WireGuard, LAN).'),
            'tailscale_ip' => $address('Its Tailscale address.'),
        ];
    }

    /**
     * The arguments, each on its own.
     *
     * @return array<string, mixed>
     */
    protected function serverRules(bool $partial): array
    {
        $address = fn (string $format): array => ['bail', 'nullable', 'string', new NoAddressMasks, $format, new ReachableHost(__('An agent cannot enter the address of the host itself or a link-local address. Ask a person to enter it in Herdbook.'))];

        return [
            'name' => [...self::requiredOnCreate($partial), ...$this->plainTextRules(255)],
            'status' => [...self::givenOrDefault($partial), 'string', Rule::enum(ServerStatus::class)],
            'provider' => ['bail', 'nullable', 'string', 'max:255'],
            'provider_hostname' => $this->plainTextRules(255),
            'os_name' => $this->plainTextRules(255),
            'os_version' => $this->plainTextRules(20),
            'public_ipv4' => $address('ipv4'),
            'public_ipv6' => $address('ipv6'),
            'private_ip' => $address('ip'),
            'tailscale_ip' => $address('ip'),
        ];
    }

    /**
     * The attributes the arguments set: the provider by its name, the
     * rest as given (null clears). Refused when the name is taken.
     *
     * @param  array<string, mixed>  $input  validated
     * @return array<string, mixed>
     */
    protected function serverAttributes(array $input, ?Server $current = null): array
    {
        $attributes = Arr::only($input, ['name', 'status', 'provider_hostname', 'os_name', 'os_version', ...Server::ADDRESSES]);

        if (array_key_exists('provider', $input)) {
            $attributes['provider_id'] = $input['provider'] === null ? null : $this->hostingProvider((string) $input['provider'], $current)->id;
        }

        if (array_key_exists('name', $attributes)) {
            self::assertValid($attributes, ['name' => [self::free(Server::query(), 'name', $current?->id, fn (Server $server): string => __('There is a server named :name already (id :id): change that one with update_server.', ['name' => $server->name, 'id' => $server->id]))]]);
        }

        return $attributes;
    }

    /**
     * A provider of hosting, by its name (not case-sensitive), as the form
     * offers them: also the server's own when it no longer offers hosting.
     */
    private function hostingProvider(string $name, ?Server $current): Provider
    {
        $providers = Provider::query()->offering(ProviderKind::Hosting, $current?->provider_id)->orderBy('name')->get(['id', 'name']);
        $provider = $providers->first(fn (Provider $provider): bool => mb_strtolower($provider->name) === mb_strtolower(trim($name)));

        if ($provider === null) {
            throw self::named(ValidationException::withMessages(['provider' => $providers->isEmpty()
                ? __('Herdbook knows no hosting providers: leave the provider out, or ask a person to add it.')
                : __('No hosting provider is named :name. Herdbook knows: :names.', ['name' => Str::limit($name, 100), 'names' => $providers->take(self::PROVIDERS_NAMED)->pluck('name')->implode(', ')])]));
        }

        return $provider;
    }

    protected function serverAnswer(Server $server, bool $unchanged = false): ResponseFactory
    {
        $server = Server::query()->with(Serializer::SERVER_RELATIONS)->withLastDoneOfEachTask()->findOrFail($server->getKey());

        return Response::structured([
            'server' => Serializer::server($server),
            ...($unchanged ? ['unchanged' => true] : []),
        ]);
    }

    protected static function serverSentence(): string
    {
        return self::hiddenSentence('Its addresses and provider hostname')
            .'Its notes, network, SSH details, plan, location, specifications, backups, costs, contract and dependencies are not yours to write: a person keeps them in Herdbook. '
            .'The answer has the server as search_inventory shows it, with its "version".';
    }

    protected function notFound(mixed $id): Response
    {
        return Response::error(__('No server has id :id. search_inventory finds the ids.', ['id' => $id]));
    }

    protected function changedSince(): Response
    {
        return Response::error(__('This server changed since you read it. Read it again with search_inventory.'));
    }
}
