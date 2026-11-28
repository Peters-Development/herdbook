<?php

namespace App\Mcp\Tools;

use App\Enums\ServerRole;
use App\Mcp\Tools\Concerns\WritesEnvironments;
use App\Models\Environment;
use App\Models\EnvironmentServer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

/**
 * An environment no longer runs on a server (in a role, or at all): rows
 * of "Runs on" taken away. The server and the environment stay.
 */
#[Name('unlink_server')]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
class UnlinkServer extends Tool
{
    use WritesEnvironments;

    public function description(): string
    {
        return 'Take a server away from an environment of a project in Herdbook: the environment no longer runs on it, in one role or (without a role) at all. The server and the environment themselves stay: to retire a server, decommission it with update_server. '
            .'Not linked, nothing changes and the answer says "unchanged": true. '
            .self::environmentSentence();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'environment_id' => self::environmentIdSchema($schema),
            'server_id' => self::serverIdSchema($schema),
            'role' => $schema->string()->enum(self::roles())->description('Only this role. Leave it out to take away every role it has there.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $input = $this->validated($request, $this->serverLinkRules());
        $serverId = (int) $input['server_id'];
        $role = isset($input['role']) ? ServerRole::from($input['role']) : null;

        $unlinked = DB::transaction(function () use ($input, $serverId, $role): ?array {
            $environment = Environment::locked((int) $input['environment_id']);

            if ($environment === null) {
                return null;
            }

            $rows = $environment->serverAssignments->filter(fn (EnvironmentServer $row): bool => $row->server_id === $serverId && ($role === null || $row->role === $role));

            // One by one, through Eloquent: the activity log has each.
            $rows->each->delete();

            return [$environment, $rows->isEmpty()];
        }, attempts: 3);

        return $unlinked === null
            ? $this->notFound($input['environment_id'])
            : $this->environmentAnswer(...$unlinked);
    }
}
