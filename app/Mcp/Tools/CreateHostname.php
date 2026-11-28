<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WritesHostnames;
use App\Models\Hostname;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

/**
 * A new hostname, as "New hostname" in the panel, under the domain its
 * name belongs to; with "Turn on monitoring" if the agent asks.
 */
#[Name('create_hostname')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreateHostname extends Tool
{
    use WritesHostnames;

    public function description(): string
    {
        return 'Add a hostname (a name such as shop.example.com) to Herdbook, under its domain, which must be in Herdbook already. Search for it first with search_inventory: if it is there, change it with update_hostname. '
            .'Point it at the environment it serves (environment_id): the servers of that environment serve it. '
            .'monitor true also creates its checks, as "Turn on monitoring" does; without it, it has none (create_check adds one). '
            .self::repeatSentence('arguments')
            .self::hostnameSentence();
    }

    public function schema(JsonSchema $schema): array
    {
        $fields = $this->hostnameSchema($schema, partial: false);
        $fields['fqdn'] = $fields['fqdn']->required();

        return $fields;
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $input = $this->validated($request, $this->hostnameRules(partial: false));
        $created = null;

        return self::once(
            Hostname::query(),
            $input,
            // Inside: a call tried again finds its hostname before its name is
            // found taken. With its checks or not at all, so it never finds half.
            function () use ($input, &$created): Hostname {
                return DB::transaction(function () use ($input, &$created): Hostname {
                    $hostname = Hostname::query()->create(self::withoutNulls($this->hostnameAttributes(Arr::except($input, ['monitor']))));
                    $created = self::monitor($hostname, $input);

                    return $hostname;
                });
            },
            // A call tried again: its checks, not how many the first created.
            function (Hostname $hostname, bool $unchanged) use (&$created): ResponseFactory {
                return $this->hostnameAnswer($hostname, $created, $unchanged);
            },
        );
    }
}
