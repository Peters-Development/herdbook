<?php

namespace App\Mcp\Tools;

use App\Mcp\HiddenValues;
use App\Mcp\Tools\Concerns\WritesChecks;
use App\Models\Check;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

/**
 * The one tool that deletes: a check is configuration, not a record of what
 * happened (the timeline of an incident keeps its own entries). Only a
 * paused check, in two deliberate steps (update_check pauses it), at the
 * version the agent read, and not while an unresolved incident counts on
 * it: monitoring decides by its checks whether the outage is over. As the
 * panel's delete, its results, roll-ups and status changes go with it.
 */
#[Name('delete_check')]
#[IsDestructive]
#[IsOpenWorld(false)]
class DeleteCheck extends Tool
{
    use WritesChecks;

    public function description(): string
    {
        return 'Delete a check from Herdbook, with its results and status changes. Only a paused check: pause it first with update_check (enabled false) and give the "version" of that answer. '
            .'Refused while an unresolved incident went into one of its status changes: resolve that first, or leave the check paused. '
            .'Called again after its answer was lost, it says there is no such check: it was deleted. Deleting can\'t be undone by an agent; a paused check no longer runs or alerts, so pausing is often enough. Ask the user before you delete.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $this->idSchema($schema),
            'version' => $this->versionSchema($schema, 'always needed.')->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $input = $this->validated($request, [
            'id' => $this->idRules(),
            'version' => $this->versionRules(required: true),
        ]);
        $id = (int) $input['id'];

        return DB::transaction(function () use ($id, $input): Response|ResponseFactory {
            $check = Check::locked($id);

            return match (true) {
                $check === null => $this->checkNotFound($id),
                $check->version() !== $input['version'] => $this->changedSince(),
                $check->enabled => Response::error(__('Only a paused check can be deleted: pause it first with update_check (enabled false), then delete it with the version of that answer.')),
                $check->events()->whereHas('incident', fn ($incident) => $incident->unresolved())->exists() => Response::error(__('An unresolved incident counts on this check: resolve the incident first, or leave the check paused.')),
                default => $this->delete($check),
            };
        }, attempts: 3);
    }

    private function delete(Check $check): ResponseFactory
    {
        $hidden = app(HiddenValues::class);
        $deleted = [
            'id' => $check->id,
            'name' => $hidden->mask($check->name),
            'type' => $check->type->value,
            'target' => $hidden->mask($check->target),
        ];

        // Through Eloquent: the activity log records who deleted it, through which agent.
        $check->delete();

        return Response::structured(['deleted' => $deleted]);
    }
}
