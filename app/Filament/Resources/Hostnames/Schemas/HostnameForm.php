<?php

namespace App\Filament\Resources\Hostnames\Schemas;

use App\Models\Domain;
use App\Models\Environment;
use App\Models\Hostname;
use App\Rules\NoCredentials;
use App\Rules\NoSecretMaterial;
use App\Services\Inventory\HostnameRules;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class HostnameForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components(self::components());
    }

    /**
     * Shared with the hostnames relation manager of a domain, where the
     * domain is fixed ($domain) and not a field.
     *
     * @return array<int, mixed>
     */
    public static function components(?Domain $domain = null): array
    {
        return [
            ...($domain === null ? [
                Select::make('domain_id')
                    ->label(__('Domain'))
                    ->relationship('domain', 'name')
                    ->searchable()
                    ->preload()
                    ->required()
                    ->live(),
            ] : []),
            TextInput::make('fqdn')
                ->label(__('Hostname'))
                ->extraInputAttributes(['class' => 'fi-font-mono'])
                ->placeholder($domain ? "app.{$domain->name}" : 'app.example.com')
                ->required()
                ->maxLength(HostnameRules::MAX_NAME)
                ->unique(ignoreRecord: true)
                // A name, not a URL: a wildcard is allowed, a scheme or path is not.
                ->regex(HostnameRules::namePattern())
                ->validationMessages(['regex' => HostnameRules::nameMessage()])
                ->rules([fn (Get $get): Closure => HostnameRules::domainRule($domain?->name ?? Domain::query()->whereKey($get('domain_id'))->value('name'))]),
            // All environments as "Project · Environment": searching finds a project
            // by name, and there is no cut-off at 50 (a few hundred at most).
            Select::make('environment_id')
                ->label(__('Points to environment'))
                ->options(fn (): array => Environment::query()
                    ->with('project')
                    ->get()
                    ->sortBy(fn (Environment $environment): string => mb_strtolower($environment->full_name))
                    ->mapWithKeys(fn (Environment $environment): array => [$environment->id => $environment->full_name])
                    ->all())
                ->searchable()
                ->exists('environments', 'id'),
            TextInput::make('purpose')
                ->label(__('Purpose'))
                ->placeholder('website, admin, api, mail')
                ->maxLength(255)
                ->rules([new NoSecretMaterial, new NoCredentials]),
            TextInput::make('redirects_to')
                ->label(__('Redirects to'))
                ->extraInputAttributes(['class' => 'fi-font-mono'])
                ->placeholder($domain->name ?? 'example.com')
                ->explain(__('Only if this name sends visitors elsewhere, like www to the name without www. Monitoring then checks the redirect.'))
                ->maxLength(HostnameRules::MAX_NAME)
                ->datalist(fn (): array => Hostname::query()->where('fqdn', 'not like', '*.%')->orderBy('fqdn')->pluck('fqdn')->all())
                ->regex(HostnameRules::redirectPattern())
                ->validationMessages(['regex' => HostnameRules::redirectMessage()])
                ->rules([fn (Get $get): Closure => HostnameRules::notItselfRule($get('fqdn'))]),
            Toggle::make('behind_proxy')
                ->label(__('Behind a proxy (Cloudflare)'))
                ->explain(__('The DNS record then does not point to the server itself.'))
                ->inline(false),
            // Under a local domain every name is local (Hostname::booted()).
            Toggle::make('local_only')
                ->label(__('Only on the local network'))
                ->explain(__("Only in your local DNS, with a self-signed certificate or one of your own CA (such as Caddy's). Turning on monitoring then creates just a page check that accepts its certificate."))
                ->hidden(fn (Get $get): bool => $domain?->local_only ?? (filled($get('domain_id')) && (bool) Domain::query()->whereKey($get('domain_id'))->value('local_only')))
                ->inline(false),
            TagsInput::make('expected_ips')
                ->label(__('Expected IP addresses'))
                ->placeholder(__("Default: those of the environment's servers"))
                ->nestedRecursiveRules(['ip'])
                ->columnSpanFull(),
            Textarea::make('notes')
                ->label(__('Notes'))
                ->rows(2)->maxLength(10000)
                ->rules([new NoSecretMaterial])
                ->columnSpanFull(),
        ];
    }
}
