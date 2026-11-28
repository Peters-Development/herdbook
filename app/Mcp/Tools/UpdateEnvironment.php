<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WritesEnvironments;
use App\Models\Environment;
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
 * An environment changed, as its edit modal does: only what the agent
 * gives, and only if nobody changed it (its servers included) since.
 */
#[Name('update_environment')]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
class UpdateEnvironment extends Tool
{
    use WritesEnvironments;

    public function description(): string
    {
        return 'Change an environment of a project in Herdbook: its name, kind, how it is deployed, its branch or path. Not its project. The servers it runs on change with link_server and unlink_server. '
            .self::changeSentence()
            .self::environmentSentence();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => self::environmentIdSchema($schema),
            'version' => $this->versionSchema($schema),
            ...$this->environmentSchema($schema, partial: true),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $input = $this->validated($request, [
            'id' => $this->idRules(),
            'version' => $this->versionRules(required: true),
            ...$this->environmentRules(partial: true),
        ]);
        $environment = Environment::query()->find((int) $input['id']);

        if ($environment === null) {
            return $this->notFound($input['id']);
        }

        return $this->saveGuarded(
            $environment,
            $input['version'],
            fn (): array => $this->environmentAttributes(Arr::except($input, ['id', 'version']), $environment->project_id, $environment),
            fn (): ResponseFactory => $this->environmentAnswer($environment),
        );
    }
}
