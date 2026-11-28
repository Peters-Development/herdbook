<?php

namespace App\Filament\Resources\Hostnames\Pages;

use App\Filament\Resources\Concerns\GuardsConcurrentEdits;
use App\Filament\Resources\Hostnames\HostnameResource;
use App\Filament\Support\ChangedMeanwhile;
use App\Filament\Support\DeleteConsequences;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditHostname extends EditRecord
{
    use GuardsConcurrentEdits;

    protected static string $resource = HostnameResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteConsequences::hostname(),
        ];
    }

    /**
     * Agents change hostnames too (update_hostname), and so does its domain
     * (a local domain makes its names local).
     */
    protected function changedMeanwhile(): void
    {
        ChangedMeanwhile::notify(__('This hostname was changed meanwhile.'));
    }

    /**
     * A name under a local domain is made local as it is saved.
     *
     * @return list<string>
     */
    protected function refreshedOnSave(): array
    {
        return ['local_only'];
    }
}
