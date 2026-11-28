<?php

namespace App\Mcp\Tools\Concerns;

use App\Enums\EnvironmentKind;
use App\Enums\ServerRole;
use App\Mcp\Serializer;
use App\Models\Environment;
use App\Models\Server;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * What the tools for environments share: the fields of the environment
 * form an agent may write (not its notes), and the servers it runs on.
 */
trait WritesEnvironments
{
    use WritesInventory;

    /**
     * @return array<string, Type>
     */
    protected function environmentSchema(JsonSchema $schema, bool $partial): array
    {
        return [
            'name' => $schema->string()->max(255)->description('Its name, unique within its project, such as Production.'),
            'kind' => $schema->string()->enum(EnvironmentKind::class)->description('What it is: production counts for monitoring and the dashboard, the rest less.'.($partial ? '' : ' Default production.')),
            'deploy_method' => $schema->string()->max(255)->nullable()->description('How it is deployed, such as deploy.sh or GitHub Actions.'),
            'branch' => $schema->string()->max(255)->nullable()->description('The branch it runs.'),
            'path' => $schema->string()->max(255)->nullable()->description('Where it lives on its servers, such as /var/www/shop.'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function environmentRules(bool $partial): array
    {
        return [
            'name' => [...self::requiredOnCreate($partial), ...$this->plainTextRules(255)],
            'kind' => [...self::givenOrDefault($partial), 'string', Rule::enum(EnvironmentKind::class)],
            'deploy_method' => $this->plainTextRules(255),
            'branch' => $this->plainTextRules(255),
            'path' => $this->plainTextRules(255),
        ];
    }

    /**
     * The attributes the arguments set, refused when its project has an
     * environment of that name.
     *
     * @param  array<string, mixed>  $input  validated
     * @return array<string, mixed>
     */
    protected function environmentAttributes(array $input, int $projectId, ?Environment $current = null): array
    {
        $attributes = Arr::only($input, ['name', 'kind', 'deploy_method', 'branch', 'path']);

        if (array_key_exists('name', $attributes)) {
            self::assertValid($attributes, ['name' => [self::free(Environment::query()->where('project_id', $projectId), 'name', $current?->id, fn (Environment $environment): string => __('Its project has an environment named :name already (id :id): change that one with update_environment.', ['name' => $environment->name, 'id' => $environment->id]))]]);
        }

        return $attributes;
    }

    protected static function environmentIdSchema(JsonSchema $schema): Type
    {
        return $schema->integer()->min(1)->required()->description(self::ENVIRONMENT_ID);
    }

    protected static function serverIdSchema(JsonSchema $schema): Type
    {
        return $schema->integer()->min(1)->required()->description('The server, from search_inventory.');
    }

    /**
     * @return array<string, mixed>
     */
    protected function serverLinkRules(): array
    {
        return [
            'environment_id' => $this->idRules(),
            'server_id' => ['bail', ...$this->idRules(), self::present(Server::class, fn (mixed $id): string => __('No server has id :id. search_inventory finds the ids.', ['id' => $id]))],
            'role' => ['nullable', 'string', Rule::in(self::roles())],
        ];
    }

    /**
     * The roles a server can have in an environment (not dns, which comes
     * from a domain).
     *
     * @return list<string>
     */
    protected static function roles(): array
    {
        return array_keys(ServerRole::assignableOptions());
    }

    protected function notFound(mixed $id): Response
    {
        return Response::error(__('No environment has id :id. search_inventory finds them, in the environments of a project.', ['id' => $id]));
    }

    protected function changedSince(): Response
    {
        return Response::error(__('This environment changed since you read it. Read it again with search_inventory.'));
    }

    /**
     * The environment with its project and servers, and its "version".
     */
    protected function environmentAnswer(Environment $environment, bool $unchanged = false): ResponseFactory
    {
        $environment = Environment::query()->with(Serializer::ENVIRONMENT_RELATIONS)->findOrFail($environment->getKey());

        return Response::structured([
            'environment' => Serializer::environmentWithProject($environment),
            ...($unchanged ? ['unchanged' => true] : []),
        ]);
    }

    protected static function environmentSentence(): string
    {
        return 'Its notes are not yours to write: a person keeps them in Herdbook. '
            .'The answer has the environment with its project, the servers it runs on and their roles, and its "version".';
    }
}
