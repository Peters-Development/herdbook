<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\Check;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Response;

/**
 * The tools that take one check by its id.
 */
trait FindsCheck
{
    use FindsRecords;

    protected function idSchema(JsonSchema $schema): Type
    {
        return $this->idSchemaFrom($schema, 'list_checks');
    }

    /**
     * The check with this id, or the answer that there is none.
     */
    protected function findCheck(int $id): Check|Response
    {
        return Check::query()->find($id) ?? $this->checkNotFound($id);
    }

    protected function checkNotFound(mixed $id): Response
    {
        return Response::error(__('There is no check with id :id. list_checks finds them.', ['id' => $id]));
    }
}
