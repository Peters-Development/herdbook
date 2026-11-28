<?php

namespace App\Filament\Resources\Checks\Pages;

use App\Filament\Resources\Checks\CheckResource;
use App\Filament\Resources\Concerns\GuardsConcurrentEdits;
use App\Filament\Support\ChangedMeanwhile;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditCheck extends EditRecord
{
    use GuardsConcurrentEdits;

    protected static string $resource = CheckResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }

    /**
     * Agents change checks too, and so do Pause, Resume and the hostname a
     * check follows (its redirect, "Only on the local network").
     */
    protected function changedMeanwhile(): void
    {
        ChangedMeanwhile::notify(__('This check was changed meanwhile.'));
    }

    /**
     * A blank name is made from the type and target as it is saved.
     *
     * @return list<string>
     */
    protected function refreshedOnSave(): array
    {
        return ['name'];
    }
}
