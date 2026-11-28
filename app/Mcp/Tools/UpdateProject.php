<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WritesProjects;
use App\Models\Project;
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
 * A project changed, as its edit form does: only what the agent gives, and
 * only if nobody changed it since it read it.
 */
#[Name('update_project')]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
class UpdateProject extends Tool
{
    use WritesProjects;

    public function description(): string
    {
        return 'Change a project in Herdbook: its name, slug, type, status or repository URL. '
            .self::changeSentence()
            .'To retire a project, archive it (status archived): that pauses the checks of its hostnames (projects are not deleted). Its environments change with update_environment. '
            .self::projectSentence();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $this->idSchema($schema),
            'version' => $this->versionSchema($schema),
            ...$this->projectSchema($schema, partial: true),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $input = $this->validated($request, [
            'id' => $this->idRules(),
            'version' => $this->versionRules(required: true),
            ...$this->projectRules(partial: true),
        ]);
        $project = Project::query()->find((int) $input['id']);

        if ($project === null) {
            return $this->notFound($input['id']);
        }

        return $this->saveGuarded(
            $project,
            $input['version'],
            fn (): array => $this->projectAttributes(Arr::except($input, ['id', 'version']), $project),
            fn (): ResponseFactory => $this->projectAnswer($project),
        );
    }
}
