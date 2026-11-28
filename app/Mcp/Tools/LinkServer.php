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
 * An environment runs on a server, in a role: a row of "Runs on" in its
 * edit modal. Linked already in that role: nothing changes.
 */
#[Name('link_server')]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class LinkServer extends Tool
{
    use WritesEnvironments;

    public function description(): string
    {
        return 'Link a server to an environment of a project in Herdbook, in a role: the environment runs on it. A server can have several roles in one environment (one call each), and run several environments. '
            .'Linked already in that role, nothing changes and the answer says "unchanged": true. It needs no version: it only adds. unlink_server takes a link away. '
            .self::environmentSentence();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'environment_id' => self::environmentIdSchema($schema),
            'server_id' => self::serverIdSchema($schema),
            'role' => $schema->string()->enum(self::roles())->description('What it does for the environment. Default app.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $input = $this->validated($request, $this->serverLinkRules());
        $serverId = (int) $input['server_id'];
        $role = ServerRole::from($input['role'] ?? ServerRole::App->value);

        // On the locked environment: two calls at once link it once.
        $linked = DB::transaction(function () use ($input, $serverId, $role): ?array {
            $environment = Environment::locked((int) $input['environment_id']);

            if ($environment === null) {
                return null;
            }

            if ($environment->serverAssignments->contains(fn (EnvironmentServer $row): bool => $row->server_id === $serverId && $row->role === $role)) {
                return [$environment, true];
            }

            // Through Eloquent: the activity log has it, with the agent.
            $environment->serverAssignments()->create(['server_id' => $serverId, 'role' => $role]);

            return [$environment, false];
        }, attempts: 3);

        return $linked === null
            ? $this->notFound($input['environment_id'])
            : $this->environmentAnswer(...$linked);
    }
}
