<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WritesHostnames;
use App\Models\Hostname;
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
 * A hostname changed, as its edit form does: only what the agent gives,
 * and only if nobody changed it since it read it. Its checks follow, as
 * they do for a person (Hostname::booted()).
 */
#[Name('update_hostname')]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
class UpdateHostname extends Tool
{
    use WritesHostnames;

    public function description(): string
    {
        return 'Change a hostname in Herdbook: its name, the environment it points at, its purpose, redirect, proxy, whether it is local, or the addresses its DNS check expects; or turn on its monitoring (monitor true). '
            .self::changeSentence()
            .'Its checks follow, as in the panel: a new name moves them to it (a wildcard pauses them), a new redirect changes what its redirect check expects, and a local name\'s HTTPS checks accept any certificate. '
            .self::hostnameSentence();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $this->idSchema($schema),
            'version' => $this->versionSchema($schema),
            ...$this->hostnameSchema($schema, partial: true),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $input = $this->validated($request, [
            'id' => $this->idRules(),
            'version' => $this->versionRules(required: true),
            ...$this->hostnameRules(partial: true),
        ]);
        $hostname = Hostname::query()->find((int) $input['id']);

        if ($hostname === null) {
            return $this->notFound($input['id']);
        }

        return $this->saveGuarded(
            $hostname,
            $input['version'],
            // On the locked row: a name taken meanwhile, the redirect it has now.
            fn (): array => $this->hostnameAttributes(Arr::except($input, ['id', 'version', 'monitor']), $hostname),
            fn (): ResponseFactory => $this->hostnameAnswer($hostname, self::monitor($hostname, $input)),
        );
    }
}
