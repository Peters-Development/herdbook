<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\Concerns\GuardsChanges;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * What the tools that create and change the inventory (projects, their
 * environments, servers and hostnames) share: a create written once, a
 * change saved over the version the agent read, and a name that is taken
 * refused with the id of the record that has it, so the agent changes that
 * one instead. No tool deletes a record: a server or project retires by
 * its status, and unlink_server only takes away a link.
 */
trait WritesInventory
{
    use FindsRecords, WritesOnce;

    /**
     * The answer that there is no such record (from search_inventory).
     */
    abstract protected function notFound(mixed $id): Response;

    /**
     * The answer that someone changed it since the agent read it.
     */
    abstract protected function changedSince(): Response;

    /**
     * Required on a create; on a change only if given (it can't be cleared).
     *
     * @return list<string>
     */
    protected static function requiredOnCreate(bool $partial): array
    {
        return $partial ? ['sometimes', 'required'] : ['required'];
    }

    /**
     * Left out on a create for its default; on a change only if given (it
     * can't be cleared): a status, a kind, a switch.
     *
     * @return list<string>
     */
    protected static function givenOrDefault(bool $partial): array
    {
        return $partial ? ['sometimes', 'required'] : ['nullable'];
    }

    /**
     * What a create leaves out for the model's default.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected static function withoutNulls(array $attributes): array
    {
        return array_filter($attributes, fn (mixed $value): bool => $value !== null);
    }

    /**
     * JSON true and false, or the forms Laravel's boolean rule takes.
     */
    protected static function boolean(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * A value that is taken, refused with the record that has it.
     *
     * @param  Builder<Model>  $others  the records it may not share it with
     * @param  Closure(Model): string  $message
     */
    protected static function free(Builder $others, string $column, ?int $ignore, Closure $message): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($others, $column, $ignore, $message): void {
            $taken = (clone $others)->where($column, $value)->when($ignore, fn (Builder $query, int $id) => $query->whereKeyNot($id))->first();

            if ($taken !== null) {
                $fail($message($taken));
            }
        };
    }

    /**
     * Saves what $changes gives (on the locked row, which it sees) only if
     * nobody changed the record since the agent read it ($version).
     *
     * @param  Model&GuardsChanges  $record
     * @param  Closure(): array<string, mixed>  $changes
     * @param  Closure(): (Response|ResponseFactory)  $answer
     */
    protected function saveGuarded(Model $record, string $version, Closure $changes, Closure $answer): Response|ResponseFactory
    {
        return match (true) {
            $record->saveWhile(fn (): bool => true, $changes, $version) => $answer(),
            ! $record->exists => $this->notFound($record->getKey()),
            default => $this->changedSince(),
        };
    }

    /**
     * The id of a record that must be there, from search_inventory.
     *
     * @param  class-string<Model>  $model
     * @param  Closure(mixed): string  $missing
     */
    protected static function present(string $model, Closure $missing): Closure
    {
        return function (string $attribute, mixed $id, Closure $fail) use ($model, $missing): void {
            if (! $model::query()->whereKey((int) $id)->exists()) {
                $fail($missing($id));
            }
        };
    }

    protected function versionSchema(JsonSchema $schema): Type
    {
        return $this->versionSchemaFrom($schema, 'always needed.', 'search_inventory')->required();
    }

    /**
     * Where an agent finds an environment's id.
     */
    protected const string ENVIRONMENT_ID = 'The id of one of a project\'s environments in search_inventory (or an earlier answer).';

    protected function idSchema(JsonSchema $schema): Type
    {
        return $this->idSchemaFrom($schema, 'search_inventory');
    }

    /**
     * What a description tells an agent about a change.
     */
    protected static function changeSentence(): string
    {
        return 'Read it first with search_inventory and give its "version": the change is refused when someone changed it since. Give only what changes; what you leave out stays, and null clears what can be empty. ';
    }

    /**
     * What a description tells an agent about the fields it writes and
     * never reads.
     */
    protected static function hiddenSentence(string $fields): string
    {
        return $fields.' are never shown back, not even to you: "hidden_fields" in the answer names the ones that hold a value. Write real values, never a mask such as [address of app-1]. ';
    }
}
