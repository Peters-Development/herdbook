<?php

namespace App\Mcp\Tools;

use App\Enums\ProjectType;
use App\Mcp\Tools\Concerns\WritesProjects;
use App\Models\Project;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

/**
 * A new project, as "New project" in the panel, with what an agent may
 * write of it.
 */
#[Name('create_project')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreateProject extends Tool
{
    use WritesProjects;

    public function description(): string
    {
        return 'Add a project (an application or site) to Herdbook. Search for it first with search_inventory (by its name or the git remote of its repository): if it is there, change it with update_project. '
            .'Then add its environments with create_environment. '
            .self::repeatSentence('arguments')
            .self::projectSentence();
    }

    public function schema(JsonSchema $schema): array
    {
        $fields = $this->projectSchema($schema, partial: false);
        $fields['name'] = $fields['name']->required();

        return $fields;
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $input = $this->validated($request, $this->projectRules(partial: false));
        // The form's defaults: a slug from the name, a product of your own.
        $input['slug'] ??= Str::slug($input['name']);
        $input['type'] ??= ProjectType::Product->value;

        return self::once(
            Project::query(),
            $input,
            // Inside: a call tried again finds its project before its slug is found taken.
            fn (): Project => Project::query()->create(self::withoutNulls($this->projectAttributes($input))),
            fn (Project $project, bool $unchanged): ResponseFactory => $this->projectAnswer($project, $unchanged),
        );
    }
}
