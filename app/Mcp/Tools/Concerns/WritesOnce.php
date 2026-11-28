<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\AgentToken;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * A tool that adds a record, which a call tried again after its answer was
 * lost would add twice: the same call by the same agent within
 * REPEAT_MINUTES returns what the first wrote.
 */
trait WritesOnce
{
    use WritesTexts;

    /**
     * Writes what $write writes, unless this agent made the same call
     * moments ago: then the answer is what that one wrote ("unchanged"), as
     * a call tried again after its answer was lost would write it twice, and
     * an agent can delete little of what it wrote. The same call, not the same
     * record: someone may have changed what it wrote since. One call of an
     * agent at a time, so a call tried again while the first still writes
     * finds what that one wrote.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $records  where what it wrote still counts
     * @param  array<string, mixed>  $call  what makes it the same call: what it writes, as stored (compared exactly, not as MySQL compares text)
     * @param  Closure(): TModel  $write
     * @param  Closure(TModel, bool): ResponseFactory  $answer  the record, and whether it was there already
     */
    protected static function once(Builder $records, array $call, Closure $write, Closure $answer): Response|ResponseFactory
    {
        $key = self::callKey($records->getModel()->getTable(), $call);

        try {
            [$record, $unchanged] = Cache::lock('mcp-write:'.auth()->id().':'.AgentToken::current()?->getKey(), 30)
                ->betweenBlockedAttemptsSleepFor(50)
                ->block(10, function () use ($records, $key, $write): array {
                    $id = Cache::get($key);
                    $repeat = $id === null ? null : $records->whereKey($id)->first();

                    if ($repeat !== null) {
                        return [$repeat, true];
                    }

                    $record = $write();
                    self::rememberCall($key, $record->getKey());

                    return [$record, false];
                });
        } catch (LockTimeoutException) {
            return Response::error(__('Another call of this agent is still writing. Try again in a moment.'));
        }

        return $answer($record, $unchanged);
    }

    /**
     * What a description tells an agent about calling it again.
     *
     * @param  string  $what  what makes it the same
     */
    protected static function repeatSentence(string $what, string $again = ''): string
    {
        return 'Called again with the same '.$what.' within '.self::REPEAT_MINUTES.' minutes (its answer lost), it writes nothing and returns the first with "unchanged": true'.($again === '' ? '' : '; '.$again).'. ';
    }
}
