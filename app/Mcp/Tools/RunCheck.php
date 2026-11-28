<?php

namespace App\Mcp\Tools;

use App\Jobs\RunChecks;
use App\Mcp\Serializer;
use App\Mcp\Tools\Concerns\FindsCheck;
use App\Mcp\Tools\Concerns\RequiresWriteAccess;
use App\Mcp\Tools\Concerns\ValidatesArguments;
use App\Models\Check;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Cache;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

/**
 * "Check now": a run of one check, queued on the checks queue rather than
 * run in the request as the panel does. Its result counts like any other,
 * so it can bring a check down or up; once a minute per check, as quick
 * runs in a row would count as failures in a row.
 */
#[Name('run_check')]
#[IsDestructive(false)]
#[IsOpenWorld]
class RunCheck extends Tool
{
    use FindsCheck, RequiresWriteAccess, ValidatesArguments;

    /**
     * How long a check waits before an agent can queue it again.
     */
    private const int SECONDS_BETWEEN = 60;

    public function description(): string
    {
        return 'Run an active check now, as "Check now" in the panel: for instance to see whether a fix worked. '
            .'It is queued and runs within seconds; read the result with get_check (last_checked_at, state, last_error). '
            .'Its result counts like any other: enough failures in a row bring it down and alert. At most once a minute per check.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $this->idSchema($schema),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $check = $this->findCheck((int) $this->validated($request, ['id' => $this->idRules()])['id']);

        if (! $check instanceof Check) {
            return $check;
        }

        if (! $check->enabled) {
            return Response::error(__('This check is paused: resume it with update_check (enabled true), and it runs within a minute.'));
        }

        if (! Cache::add('mcp-run-check:'.$check->id, true, self::SECONDS_BETWEEN)) {
            return Response::error(__('This check was queued to run less than a minute ago. Read the result with get_check.'));
        }

        RunChecks::dispatch([$check->id], force: true);

        return Response::structured([
            'queued' => true,
            'check' => Serializer::check($check->load(Serializer::CHECK_RELATIONS)),
        ]);
    }
}
