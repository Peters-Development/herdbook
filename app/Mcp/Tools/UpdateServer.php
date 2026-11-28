<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WritesServers;
use App\Models\Server;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

/**
 * A server changed, as its edit form does, with what an agent may write of
 * it: only what it gives, and only if nobody changed it since it read it.
 */
#[Name('update_server')]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
class UpdateServer extends Tool
{
    use WritesServers;

    public function description(): string
    {
        return 'Change a server in Herdbook: its name, status, provider, provider hostname, operating system or addresses. '
            .self::changeSentence()
            .'To retire a server, set its status to decommissioned: that pauses its checks (servers are not deleted). A changed address moves the checks that probe the old one to the new one. '
            .self::serverSentence();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $this->idSchema($schema),
            'version' => $this->versionSchema($schema),
            ...$this->serverSchema($schema, partial: true),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $input = $this->validated($request, [
            'id' => $this->idRules(),
            'version' => $this->versionRules(required: true),
            ...$this->serverRules(partial: true),
        ]);
        $server = Server::query()->find((int) $input['id']);

        if ($server === null) {
            return $this->notFound($input['id']);
        }

        return $this->saveGuarded(
            $server,
            $input['version'],
            // On the locked row: a name taken meanwhile, the provider it has now.
            fn (): array => $this->serverAttributes(Arr::except($input, ['id', 'version']), $server),
            fn (): ResponseFactory => $this->serverAnswer($server),
        );
    }
}
