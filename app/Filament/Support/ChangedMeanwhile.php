<?php

namespace App\Filament\Support;

use Filament\Actions\EditAction;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;

/**
 * A form or modal that refused to save over a change made since it was
 * opened (GuardsChanges): it says so, and the person reloads.
 */
final class ChangedMeanwhile
{
    public static function notify(string $title): void
    {
        Notification::make()
            ->warning()
            ->title($title)
            ->body(__('Yours was not saved: copy what you typed, then reload the page to see the change.'))
            ->persistent()
            ->send();
    }

    /**
     * The form of an edit modal that guard() guards: with the version it
     * was filled at, as a hidden field that is never saved.
     *
     * @param  array<int, mixed>  $components
     * @return array<int, mixed>
     */
    public static function guardedSchema(array $components): array
    {
        return [...$components, Hidden::make('filled_version')->dehydrated(false)];
    }

    /**
     * An edit modal (of a relation manager) that doesn't undo a change made
     * since it opened, as GuardsConcurrentEdits does for an edit page: the
     * record's version() as the modal was filled, compared on the locked row
     * before anything is saved, its repeaters included, inside the action's
     * transaction. The modal stays open, with what was typed. For a record
     * whose model uses GuardsChanges, in a form built with guardedSchema()
     * (without it, every save is refused). A deadlock with an agent's save
     * at the same moment (see GuardsChanges::locked()) is not caught here,
     * as the edit pages catch it: nothing is saved, and the panel reports
     * an error.
     */
    public static function guard(EditAction $action, string $title): EditAction
    {
        return $action
            // Before the repeaters fill: version() loads the links they fill from.
            ->mutateRecordDataUsing(fn (array $data, Model $record): array => [...$data, 'filled_version' => $record->version()])
            ->before(function (EditAction $action, Model $record) use ($title): void {
                if ($record::locked($record->getKey())?->version() === ($action->getRawData()['filled_version'] ?? null)) {
                    return;
                }

                self::notify($title);
                $action->halt();
            });
    }
}
