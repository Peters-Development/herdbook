<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WritesChecks;
use App\Models\Check;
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
 * A check changed, as its edit form in the panel does, and paused or
 * resumed as Pause and Resume do. Only what the agent gives changes, and
 * only if nobody changed it since the agent read it (its version); the
 * result as a whole is checked by the form's rules, on the row as it is
 * when it is saved.
 */
#[Name('update_check')]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
class UpdateCheck extends Tool
{
    use WritesChecks;

    public function description(): string
    {
        return 'Change a check in Herdbook: pause or resume it (enabled), its alert level, name, target, interval, thresholds or settings. Not its type, hostname or server: create another check for that. '
            .'Read it first with get_check or list_checks and give its "version": the change is refused when someone changed it since. '
            .'Give only what changes; what you leave out stays. A changed target, settings or a resumed check runs within a minute. '
            .'To delete a check, pause it first (enabled false), then use delete_check. '
            .self::answerSentence();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $this->idSchema($schema),
            'version' => $this->versionSchema($schema, 'always needed.')->required(),
            ...$this->configurationSchema($schema, partial: true),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $input = $this->validated($request, [
            'id' => $this->idRules(),
            'version' => $this->versionRules(required: true),
            ...$this->configurationRules(partial: true),
        ]);
        $check = $this->findCheck((int) $input['id']);

        // No settings given: none to change, nor a reason to check the whole.
        if (array_key_exists('settings', $input) && blank($input['settings'])) {
            unset($input['settings']);
        }

        if (! $check instanceof Check) {
            return $check;
        }

        // On the locked row: the configuration as it is then, with the changes.
        $updated = $check->saveWhile(fn (): bool => true, function () use ($check, $input): array {
            $current = Arr::only($check->attributesToArray(), Check::versionedAttributes());
            $given = array_keys(Arr::except($input, ['id', 'version']));
            $configuration = self::configuration($input, $current);

            // Pausing, resuming, an alert level or a name: as Pause and Resume
            // do, without asking the rest of a check set up before today's rules.
            $validated = array_diff($given, self::LOOSE_FIELDS) === []
                ? $this->assertFields($configuration, $given)
                : $this->assertConfiguration($configuration, $input['settings'] ?? []);

            // Only what was given: stored settings left alone stay as they are.
            return Arr::only($validated, $given);
        }, $input['version']);

        return match (true) {
            $updated => $this->answer($check),
            ! $check->exists => $this->checkNotFound($check->getKey()),
            default => $this->changedSince(),
        };
    }
}
