<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WritesServers;
use App\Models\Server;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

/**
 * A new server, as "New server" in the panel, with what an agent may
 * write of it.
 */
#[Name('create_server')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreateServer extends Tool
{
    use WritesServers;

    public function description(): string
    {
        return 'Add a server (a VPS or other machine) to Herdbook. Search for it first with search_inventory (by its name, `hostname -f` or address): if it is there, change it with update_server. '
            .'Then link it to the environments it runs with link_server. '
            .self::repeatSentence('arguments')
            .self::serverSentence();
    }

    public function schema(JsonSchema $schema): array
    {
        $fields = $this->serverSchema($schema, partial: false);
        $fields['name'] = $fields['name']->required();

        return $fields;
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $input = $this->validated($request, $this->serverRules(partial: false));

        return self::once(
            Server::query(),
            $input,
            // Inside: a call tried again finds its server before its name is found taken.
            fn (): Server => Server::query()->create(self::withoutNulls($this->serverAttributes($input))),
            fn (Server $server, bool $unchanged): ResponseFactory => $this->serverAnswer($server, $unchanged),
        );
    }
}
