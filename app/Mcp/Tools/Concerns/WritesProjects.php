<?php

namespace App\Mcp\Tools\Concerns;

use App\Enums\ProjectStatus;
use App\Enums\ProjectType;
use App\Mcp\Serializer;
use App\Models\Project;
use App\Rules\NoAddressMasks;
use App\Rules\NoCredentials;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * What create_project and update_project share: the fields of the project
 * form an agent may write (not its client, description, stack, notes,
 * whether it is on the status screen or needs monitoring).
 */
trait WritesProjects
{
    use WritesInventory;

    /**
     * @return array<string, Type>
     */
    protected function projectSchema(JsonSchema $schema, bool $partial): array
    {
        return [
            'name' => $schema->string()->max(255)->description('Its name, such as Acme Shop.'),
            'slug' => $schema->string()->max(255)->description('Letters, digits, - and _, unique; search_inventory also finds a project without a repository by its slug as the name of the repository.'.($partial ? '' : ' Default: made from the name.')),
            'type' => $schema->string()->enum(ProjectType::class)->description('product (your own), client_project, website or internal.'.($partial ? '' : ' Default product.')),
            'status' => $schema->string()->enum(ProjectStatus::class)->description('active, maintenance (only kept running) or archived (retired: the checks of its hostnames are paused; making it active again doesn\'t resume them).'.($partial ? '' : ' Default active.')),
            'repository_url' => $schema->string()->max(255)->nullable()->description('Its git repository as an https URL, without credentials, such as https://github.com/acme/shop: search_inventory then finds it by any form of its git remote.'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function projectRules(bool $partial): array
    {
        return [
            'name' => [...self::requiredOnCreate($partial), ...$this->plainTextRules(255)],
            'slug' => ['bail', ...self::givenOrDefault($partial), 'string', 'max:255', 'alpha_dash'],
            'type' => [...self::givenOrDefault($partial), 'string', Rule::enum(ProjectType::class)],
            'status' => [...self::givenOrDefault($partial), 'string', Rule::enum(ProjectStatus::class)],
            'repository_url' => ['bail', 'nullable', 'string', 'max:255', new NoAddressMasks, new NoCredentials, 'url:https,http,ssh,git'],
        ];
    }

    /**
     * The attributes the arguments set, refused when the slug is taken.
     *
     * @param  array<string, mixed>  $input  validated
     * @return array<string, mixed>
     */
    protected function projectAttributes(array $input, ?Project $current = null): array
    {
        $attributes = Arr::only($input, ['name', 'slug', 'type', 'status', 'repository_url']);

        if (array_key_exists('slug', $attributes)) {
            self::assertValid($attributes, ['slug' => ['required', 'max:255', 'alpha_dash', self::free(Project::query(), 'slug', $current?->id, fn (Project $project): string => __('There is a project with slug :slug already (id :id): change that one with update_project.', ['slug' => $project->slug, 'id' => $project->id]))]]);
        }

        return $attributes;
    }

    protected function projectAnswer(Project $project, bool $unchanged = false): ResponseFactory
    {
        $project = Project::query()->with(Serializer::PROJECT_RELATIONS)->findOrFail($project->getKey());

        return Response::structured([
            'project' => Serializer::project($project),
            ...($unchanged ? ['unchanged' => true] : []),
        ]);
    }

    protected static function projectSentence(): string
    {
        return self::hiddenSentence('Its repository URL')
            .'Its client, description, stack, notes, place on the status screen and whether it needs monitoring are not yours to write: a person keeps them in Herdbook. '
            .'The answer has the project as search_inventory shows it, with its "version" and its environments (each with a "version" of its own).';
    }

    protected function notFound(mixed $id): Response
    {
        return Response::error(__('No project has id :ids. search_inventory finds the ids.', ['ids' => $id]));
    }

    protected function changedSince(): Response
    {
        return Response::error(__('This project changed since you read it. Read it again with search_inventory.'));
    }
}
