<?php

namespace App\Mcp\Tools;

use App\Enums\AlertLevel;
use App\Enums\CheckType;
use App\Mcp\Tools\Concerns\WritesChecks;
use App\Models\Check;
use App\Models\Hostname;
use App\Models\Server;
use App\Services\Checks\CheckConfiguration;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

/**
 * A new check, as "New check" in the panel: with the form's defaults and
 * rules. It runs at the next dispatch (within a minute).
 */
#[Name('create_check')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreateCheck extends Tool
{
    use WritesChecks;

    public function description(): string
    {
        return 'Create a check in Herdbook (uptime monitoring): for a hostname (hostname_id) or a server (server_id), from search_inventory; one of them, not both. '
            .'Types: http (a page answers), keyword (a page holds a word), tls (the certificate is valid and not about to expire), tcp (a port accepts connections), dns (the name points at the servers Herdbook expects) and ping. '
            .'What you leave out gets the defaults of the form in the panel: a hostname\'s target follows from its name, the interval and thresholds from the type. '
            .'It runs within a minute; read it again with get_check to see the result. '
            .'Check first with list_checks (the same hostname or server) whether it is there already, and if so change that one with update_check. '
            .self::repeatSentence('check (the defaults filled in)').self::answerSentence();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->enum(CheckType::class)->required(),
            'hostname_id' => $schema->integer()->min(1)->description('The hostname it checks, from search_inventory. Or server_id.'),
            'server_id' => $schema->integer()->min(1)->description('The server it checks, from search_inventory. Or hostname_id; a server needs a target.'),
            ...$this->configurationSchema($schema, partial: false),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $input = $this->validated($request, [
            'type' => ['required', Rule::enum(CheckType::class)],
            'hostname_id' => ['bail', 'nullable', 'numeric', 'integer', 'required_without:server_id', $this->owner(Hostname::class, fn (mixed $id): string => __('No hostname has id :id. search_inventory finds the ids.', ['id' => $id]))],
            'server_id' => ['bail', 'nullable', 'numeric', 'integer', 'required_without:hostname_id', $this->owner(Server::class, fn (mixed $id): string => __('No server has id :id. search_inventory finds the ids.', ['id' => $id]))],
            ...$this->configurationRules(partial: false),
        ], function (Validator $validator): void {
            if (filled($validator->getValue('hostname_id')) && filled($validator->getValue('server_id'))) {
                $validator->errors()->add('hostname_id', __('Choose a hostname or a server, not both.'));
            }
        });

        // Null is left out, as a blank string is: the default (a name too).
        $input = array_filter($input, fn (mixed $value): bool => $value !== null);
        $configuration = $this->assertConfiguration(self::configuration($input, $this->defaults($input)), $input['settings'] ?? []);

        return self::once(
            Check::query(),
            $configuration,
            fn (): Check => Check::query()->create($configuration),
            fn (Check $check, bool $unchanged): ResponseFactory => $this->answer($check, $unchanged),
        );
    }

    /**
     * What the form starts with: the type's interval and thresholds, the
     * target of a hostname for that type, and for a hostname only on the
     * local network a certificate that isn't verified.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function defaults(array $input): array
    {
        $type = CheckType::from($input['type']);
        $hostname = isset($input['hostname_id']) ? Hostname::query()->find((int) $input['hostname_id']) : null;

        return [
            'type' => $type->value,
            'hostname_id' => $hostname?->id,
            'server_id' => isset($input['server_id']) ? (int) $input['server_id'] : null,
            'name' => null,
            'target' => $hostname === null ? null : CheckConfiguration::targetFor($type, $hostname->fqdn),
            'interval_seconds' => $type->defaultInterval(),
            'failure_threshold' => $type->defaultFailureThreshold(),
            'success_threshold' => $type->defaultSuccessThreshold(),
            'alert_level' => AlertLevel::Normal->value,
            'enabled' => true,
            'settings' => array_filter([
                'accept_any_certificate' => $type->isHttp() && $hostname?->local_only,
                'warn_days' => $type === CheckType::Tls ? CheckConfiguration::DEFAULT_WARN_DAYS : null,
            ]),
        ];
    }

    /**
     * A hostname or server that is there.
     *
     * @param  class-string<Hostname|Server>  $model
     * @param  Closure(mixed): string  $missing
     */
    private function owner(string $model, Closure $missing): Closure
    {
        return function (string $attribute, mixed $id, Closure $fail) use ($model, $missing): void {
            if (! $model::query()->whereKey((int) $id)->exists()) {
                $fail($missing($id));
            }
        };
    }
}
