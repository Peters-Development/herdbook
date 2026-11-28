<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Filament\Resources\Concerns\GuardsConcurrentEdits;
use App\Filament\Resources\Servers\ServerResource;
use App\Filament\Support\ChangedMeanwhile;
use App\Filament\Support\DeleteConsequences;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditServer extends EditRecord
{
    use GuardsConcurrentEdits;

    protected static string $resource = ServerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteConsequences::server(),
        ];
    }

    /**
     * Agents change servers too (update_server).
     */
    protected function changedMeanwhile(): void
    {
        ChangedMeanwhile::notify(__('This server was changed meanwhile.'));
    }
}
