<?php

namespace App\Filament\Resources\Checks\Schemas;

use App\Enums\AlertLevel;
use App\Enums\CheckType;
use App\Filament\Support\RequestedRecord;
use App\Models\Check;
use App\Models\Hostname;
use App\Models\Server;
use App\Services\Checks\CheckConfiguration;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class CheckForm
{
    /**
     * @return array<int, string>
     */
    public static function intervals(): array
    {
        // CheckConfiguration::INTERVALS, with their labels.
        return [
            60 => __('Every minute'),
            120 => __('Every 2 minutes'),
            300 => __('Every 5 minutes'),
            900 => __('Every 15 minutes'),
            3600 => __('Every hour'),
            21600 => __('Every 6 hours'),
            86400 => __('Every day'),
        ];
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('What to check'))
                    ->columns(2)
                    ->schema([
                        Select::make('type')
                            ->label(__('Type'))
                            ->options(CheckType::class)
                            ->default(CheckType::Http)
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (Set $set, Get $get, CheckType|string|null $state, string $operation): void {
                                $type = self::type($state);

                                if ($type === null) {
                                    return;
                                }

                                // On edit, a chosen interval and thresholds stay.
                                if ($operation === 'create') {
                                    $set('interval_seconds', $type->defaultInterval());
                                    $set('failure_threshold', $type->defaultFailureThreshold());
                                    $set('success_threshold', $type->defaultSuccessThreshold());
                                }

                                // The target in the shape the new type expects.
                                if (filled($get('target'))) {
                                    $set('target', CheckConfiguration::targetFor($type, Check::hostOf((string) $get('target')), (string) $get('target')));
                                } else {
                                    self::suggestTarget($set, $get);
                                }
                            }),
                        TextInput::make('name')
                            ->label(__('Name'))
                            ->placeholder(__('Default: type + host'))
                            ->maxLength(CheckConfiguration::MAX_NAME),
                        Select::make('hostname_id')
                            ->label(__('Hostname'))
                            ->relationship('hostname', 'fqdn')
                            ->searchable()
                            ->preload()
                            // "?hostname=12" from the "New check" button on a page.
                            ->default(fn (): ?int => RequestedRecord::id('hostname', Hostname::class))
                            ->requiredWithout('server_id')
                            ->live()
                            ->afterStateUpdated(function (Set $set, Get $get, string $operation): void {
                                self::suggestTarget($set, $get);

                                if ($operation === 'create') {
                                    $set('settings.accept_any_certificate', self::isLocal($get('hostname_id')));
                                }
                            })
                            ->rules([fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                if (filled($value) && filled($get('server_id'))) {
                                    $fail(__('Choose a hostname or a server, not both.'));
                                }
                            }]),
                        Select::make('server_id')
                            ->label(__('Or server'))
                            ->relationship('server', 'name')
                            ->searchable()
                            ->preload()
                            ->default(fn (): ?int => RequestedRecord::id('server', Server::class))
                            ->requiredWithout('hostname_id'),
                        TextInput::make('target')
                            ->label(__('Target'))
                            ->extraInputAttributes(['class' => 'fi-font-mono'])
                            ->required()
                            ->maxLength(CheckConfiguration::MAX_TARGET)
                            ->placeholder(fn (Get $get): string => self::targetPlaceholder($get('type')))
                            ->rules([fn (Get $get): Closure => CheckConfiguration::targetRule(self::type($get('type')))])
                            ->columnSpanFull(),
                        TextInput::make('settings.keyword')
                            ->label(__('Keyword'))
                            ->explain(__('Must appear on the page (not case-sensitive).'))
                            ->visible(fn (Get $get): bool => self::takes($get, 'keyword'))
                            ->required(fn (Get $get): bool => self::type($get('type')) === CheckType::Keyword)
                            ->maxLength(CheckConfiguration::MAX_KEYWORD),
                        TextInput::make('settings.expected_status')
                            ->label(__('Expected status code'))
                            ->placeholder(fn (Get $get): string => self::type($get('type')) === CheckType::Http && filled($get('settings.redirects_to')) ? __('Default: 300–399') : __('Default: 200–299'))
                            ->integer()
                            ->minValue(100)
                            ->maxValue(599)
                            ->rules([fn (Get $get): Closure => CheckConfiguration::redirectStatusRule(self::type($get('type')), $get('settings.redirects_to'))])
                            ->visible(fn (Get $get): bool => self::takes($get, 'expected_status')),
                        TextInput::make('settings.redirects_to')
                            ->label(__('Must redirect to'))
                            ->placeholder(__('Default: the page itself must work'))
                            ->explain(__('Checks that the redirect points to this name, instead of following it.'))
                            ->extraInputAttributes(['class' => 'fi-font-mono'])
                            ->maxLength(253)
                            ->regex(CheckConfiguration::redirectPattern())
                            ->validationMessages(['regex' => CheckConfiguration::redirectMessage()])
                            ->live(onBlur: true)
                            ->dehydrateStateUsing(fn (?string $state): ?string => CheckConfiguration::normalizeRedirect($state))
                            ->visible(fn (Get $get): bool => self::takes($get, 'redirects_to')),
                        Toggle::make('settings.accept_any_certificate')
                            ->label(__('Accept any certificate'))
                            // A new check of a local name: its certificate is one the host does not trust.
                            ->default(fn (): bool => self::isLocal(RequestedRecord::id('hostname', Hostname::class)))
                            ->explain(__("For a self-signed certificate or one of your own CA (such as Caddy's): the page must still answer, but the certificate is not verified."))
                            ->visible(fn (Get $get): bool => self::takes($get, 'accept_any_certificate'))
                            ->columnSpanFull(),
                        TextInput::make('settings.warn_days')
                            ->label(__('Start warning'))
                            ->suffix(__('days before expiry'))
                            ->integer()
                            ->minValue(1)
                            ->maxValue(CheckConfiguration::MAX_WARN_DAYS)
                            ->default(CheckConfiguration::DEFAULT_WARN_DAYS)
                            ->visible(fn (Get $get): bool => self::takes($get, 'warn_days')),
                    ]),
                Section::make(__('Behavior'))
                    ->columns(3)
                    ->schema([
                        Select::make('interval_seconds')
                            ->label(__('How often'))
                            ->options(self::intervals())
                            ->default(60)
                            ->required(),
                        TextInput::make('failure_threshold')
                            ->label(__('Down after'))
                            ->suffix(__('failed checks in a row'))
                            ->integer()
                            ->minValue(1)
                            ->maxValue(CheckConfiguration::MAX_THRESHOLD)
                            ->default(CheckType::Http->defaultFailureThreshold())
                            ->required(),
                        TextInput::make('success_threshold')
                            ->label(__('Up again after'))
                            ->suffix(__('successful checks in a row'))
                            ->integer()
                            ->minValue(1)
                            ->maxValue(CheckConfiguration::MAX_THRESHOLD)
                            ->default(CheckType::Http->defaultSuccessThreshold())
                            ->required(),
                        Select::make('alert_level')
                            ->label(__('Alert'))
                            ->options(AlertLevel::class)
                            ->default(AlertLevel::Normal)
                            ->required()
                            ->columnSpan(2),
                        Toggle::make('enabled')
                            ->label(__('Active'))
                            ->default(true)
                            ->inline(false),
                    ]),
            ]);
    }

    private static function type(mixed $state): ?CheckType
    {
        return CheckConfiguration::type($state);
    }

    /**
     * Whether the chosen type takes $setting: only those are shown, and so
     * only those are saved.
     */
    private static function takes(Get $get, string $setting): bool
    {
        return in_array($setting, CheckConfiguration::settingsFor(self::type($get('type'))), true);
    }

    /**
     * Whether hostname $id is only on the local network.
     */
    private static function isLocal(mixed $id): bool
    {
        return filled($id) && (bool) Hostname::query()->whereKey($id)->value('local_only');
    }

    /**
     * Fills the target from the chosen hostname while it is still empty.
     */
    private static function suggestTarget(Set $set, Get $get): void
    {
        $type = self::type($get('type'));
        $fqdn = Hostname::query()->whereKey($get('hostname_id'))->value('fqdn');

        if ($type === null || $fqdn === null || filled($get('target'))) {
            return;
        }

        $set('target', CheckConfiguration::targetFor($type, $fqdn));
    }

    private static function targetPlaceholder(mixed $type): string
    {
        return match (self::type($type)) {
            CheckType::Http, CheckType::Keyword => 'https://app.example.com/',
            CheckType::Tls => 'app.example.com:443',
            CheckType::Tcp => 'db.example.com:3306',
            CheckType::Dns => 'app.example.com',
            CheckType::Ping => '203.0.113.10',
            default => '',
        };
    }
}
