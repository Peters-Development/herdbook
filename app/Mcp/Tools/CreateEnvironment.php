<?php

namespace App\Mcp\Tools;

use App\Enums\EnvironmentKind;
use App\Mcp\Tools\Concerns\WritesEnvironments;
use App\Models\Environment;
use App\Models\Project;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

/**
 * A new environment of a project, as "New environment" on its page.
 */
#[Name('create_environment')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreateEnvironment extends Tool
{
    use WritesEnvironments;

    public function description(): string
    {
        return 'Add an environment (production, staging, ...) to a project in Herdbook. search_inventory shows a project\'s environments: if it is there, change it with update_environment. '
            .'Then link the servers it runs on with link_server. '
            .self::repeatSentence('arguments')
            .self::environmentSentence();
    }

    public function schema(JsonSchema $schema): array
    {
        $fields = $this->environmentSchema($schema, partial: false);
        $fields['name'] = $fields['name']->required();

        return [
            'project_id' => $schema->integer()->min(1)->required()->description('The project, from search_inventory.'),
            ...$fields,
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $input = $this->validated($request, [
            'project_id' => ['bail', ...$this->idRules(), self::present(Project::class, fn (mixed $id): string => __('No project has id :ids. search_inventory finds the ids.', ['ids' => $id]))],
            ...$this->environmentRules(partial: false),
        ]);
        $projectId = (int) $input['project_id'];
        // The form's default.
        $input['kind'] ??= EnvironmentKind::Production->value;

        return self::once(
            Environment::query(),
            $input,
            // Inside: a call tried again finds its environment before its name is found taken.
            fn (): Environment => Environment::query()->create([
                'project_id' => $projectId,
                ...self::withoutNulls($this->environmentAttributes($input, $projectId)),
            ]),
            fn (Environment $environment, bool $unchanged): ResponseFactory => $this->environmentAnswer($environment, $unchanged),
        );
    }
}
