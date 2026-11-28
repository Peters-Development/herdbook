<?php

namespace Tests\Feature\Mcp;

use App\Enums\AgentAccess;
use App\Enums\AlertLevel;
use App\Enums\CheckType;
use App\Filament\Resources\Domains\Pages\ViewDomain;
use App\Filament\Resources\Domains\RelationManagers\HostnamesRelationManager;
use App\Filament\Resources\Hostnames\Pages\CreateHostname;
use App\Filament\Resources\Hostnames\Pages\EditHostname;
use App\Models\Check;
use App\Models\Domain;
use App\Models\Environment;
use App\Models\Hostname;
use App\Models\Server;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\ActsAsAgent;
use Tests\TestCase;

class HostnameToolsTest extends TestCase
{
    use ActsAsAgent, RefreshDatabase;

    private User $user;

    private string $token;

    private Domain $domain;

    private Environment $production;

    protected function setUp(): void
    {
        parent::setUp();

        Date::setTestNow('2026-11-09 12:00:00');
        config(['herdbook.mcp.enabled' => true]);
        $this->user = User::factory()->withAppAuthentication()->create(['name' => 'Ada']);
        [, $this->token] = $this->agentToken($this->user, AgentAccess::Write, name: 'deploy-agent');
        $this->domain = Domain::factory()->create(['name' => 'example.com']);
        $this->production = Environment::factory()->create();
        $this->production->servers()->attach(Server::factory()->create(['name' => 'app-1']), ['role' => 'app']);
    }

    public function test_a_hostname_goes_under_its_domain_and_points_at_an_environment(): void
    {
        $eu = Domain::factory()->create(['name' => 'eu.example.com']);

        $answer = $this->callToolSuccessfully($this->token, 'create_hostname', [
            'fqdn' => 'Shop.EU.example.com',
            'environment_id' => $this->production->id,
            'purpose' => 'website',
            'expected_ips' => ['203.0.113.7'],
        ]);

        $hostname = Hostname::query()->sole();
        $this->assertSame(['shop.eu.example.com', $eu->id, $this->production->id, 'website', ['203.0.113.7']], [$hostname->fqdn, $hostname->domain_id, $hostname->environment_id, $hostname->purpose, $hostname->expected_ips]);
        $this->assertSame(['shop.eu.example.com', 'eu.example.com', ['[adres]'], $hostname->version(), []], [$answer['hostname']['fqdn'], $answer['hostname']['domain'], $answer['hostname']['expected_ips'], $answer['hostname']['version'], $answer['checks']]);
        $this->assertSame([['id' => $this->production->servers->first()->id, 'name' => 'app-1', 'roles' => ['app']]], $answer['hostname']['servers']);
        $this->assertArrayNotHasKey('checks_created', $answer);
        $this->assertStringNotContainsString('203.0.113', json_encode($answer));

        $activity = Activity::query()->where('subject_type', 'hostname')->where('event', 'created')->sole();
        $this->assertSame('deploy-agent', $activity->properties['via']);
    }

    public function test_monitor_turns_on_the_default_checks_as_the_panel_does(): void
    {
        $answer = $this->callToolSuccessfully($this->token, 'create_hostname', ['fqdn' => 'shop.example.com', 'environment_id' => $this->production->id, 'monitor' => true]);

        $checks = Check::query()->orderBy('id')->get();
        $this->assertSame([CheckType::Http, CheckType::Tls, CheckType::Dns], $checks->pluck('type')->all());
        $this->assertSame(AlertLevel::Critical, $checks->first()->alert_level);
        $this->assertSame([3, 3], [$answer['checks_created'], count($answer['checks'])]);

        // Again on update: the types it has already stay as they are.
        $hostname = Hostname::query()->sole();
        $again = $this->update($hostname, ['monitor' => true]);
        $this->assertSame([0, 3], [$again['checks_created'], Check::query()->count()]);

        // A local name gets the HTTPS check only, a wildcard none.
        $local = $this->callToolSuccessfully($this->token, 'create_hostname', ['fqdn' => 'nas.example.com', 'local_only' => true, 'monitor' => true]);
        $this->assertSame(1, $local['checks_created']);
        $wildcard = $this->callToolSuccessfully($this->token, 'create_hostname', ['fqdn' => '*.example.com', 'monitor' => true]);
        $this->assertSame(0, $wildcard['checks_created']);
    }

    public function test_a_create_tried_again_writes_nothing_twice(): void
    {
        $arguments = ['fqdn' => 'shop.example.com', 'monitor' => true];

        $first = $this->callToolSuccessfully($this->token, 'create_hostname', $arguments);
        $again = $this->callToolSuccessfully($this->token, 'create_hostname', $arguments);

        $this->assertSame([1, 3, $first['hostname']['id'], true], [Hostname::query()->count(), Check::query()->count(), $again['hostname']['id'], $again['unchanged']]);
    }

    public function test_a_hostname_is_refused_as_the_form_refuses_it(): void
    {
        $existing = Hostname::factory()->create(['domain_id' => $this->domain->id, 'fqdn' => 'shop.example.com']);
        $refused = fn (array $arguments): string => $this->callToolError($this->token, 'create_hostname', ['fqdn' => 'api.example.com', ...$arguments]);

        $this->assertSame("fqdn: Er is al een hostname shop.example.com (id {$existing->id}): wijzig die met update_hostname.", $refused(['fqdn' => 'SHOP.example.com']));
        $this->assertSame('fqdn: Herdbook heeft geen domein waar shop.example.org onder valt. Vraag een persoon om eerst het domein toe te voegen.', $refused(['fqdn' => 'shop.example.org']));
        $this->assertSame('fqdn: Vul alleen de naam in, zoals app.example.com (zonder https:// of pad).', $refused(['fqdn' => 'https://api.example.com/']));
        $this->assertSame('redirects_to: Een naam kan niet naar zichzelf doorsturen.', $refused(['redirects_to' => 'API.example.com']));
        $this->assertSame('redirects_to: Vul alleen de naam in, zoals example.com (zonder https:// of pad).', $refused(['redirects_to' => 'https://example.com/']));
        $this->assertSame('environment_id: Geen omgeving heeft id 999. search_inventory vindt ze, bij de omgevingen van een project.', $refused(['environment_id' => 999]));
        $this->assertSame('Het veld expected_ips moet een geldig IP-adres zijn.', $refused(['expected_ips' => ['not-an-address']]));
        $this->assertStringContainsString('expected_ips: Dit bevat een masker', $refused(['expected_ips' => ['[adres van app-1]']]));
        $this->assertStringContainsString('purpose: Dit bevat een masker', $refused(['purpose' => '[adres van app-1]']));
        $this->assertStringContainsString('Onbekend argument: notes.', $refused(['notes' => 'Kept by hand.']));
        // Its checks would probe Herdbook's own host.
        Domain::factory()->create(['name' => 'dev.localhost']);
        $this->assertStringContainsString('fqdn: Een agent kan de host zelf', $refused(['fqdn' => 'app.dev.localhost']));

        $this->assertSame(1, Hostname::query()->count());
    }

    public function test_the_panel_and_an_agent_refuse_the_same_names_in_the_same_words(): void
    {
        $this->actingAs($this->user);

        foreach ([
            ['fqdn' => 'https://api.example.com/'],
            ['fqdn' => 'api.example.com', 'redirects_to' => 'API.example.com'],
            ['fqdn' => 'api.example.com', 'redirects_to' => 'https://example.com/'],
        ] as $case) {
            $field = array_key_last($case);
            $panel = Livewire::test(CreateHostname::class)
                ->fillForm(['domain_id' => $this->domain->id, ...$case])
                ->call('create')
                ->errors()
                ->first("data.{$field}");

            $this->assertNotEmpty($panel, json_encode($case));
            $this->assertSame("{$field}: {$panel}", $this->callToolError($this->token, 'create_hostname', $case), json_encode($case));
        }
    }

    public function test_an_update_changes_only_what_it_gives_and_its_checks_follow(): void
    {
        $hostname = Hostname::factory()->create(['domain_id' => $this->domain->id, 'fqdn' => 'shop.example.com', 'notes' => 'Kept by hand.', 'purpose' => 'website']);
        $http = Check::factory()->ofType(CheckType::Http, 'https://shop.example.com/')->create(['hostname_id' => $hostname->id]);

        $answer = $this->update($hostname, ['fqdn' => 'store.example.com', 'environment_id' => $this->production->id, 'behind_proxy' => true]);

        $hostname->refresh();
        $this->assertSame(['store.example.com', $this->production->id, true, 'website', 'Kept by hand.'], [$hostname->fqdn, $hostname->environment_id, $hostname->behind_proxy, $hostname->purpose, $hostname->notes]);
        $this->assertSame('https://store.example.com/', $http->refresh()->target);
        $this->assertSame([$hostname->version(), 'https://store.example.com/'], [$answer['hostname']['version'], $answer['checks'][0]['target']]);
        $this->assertArrayNotHasKey('checks_created', $answer);

        $this->update($hostname, ['environment_id' => null, 'purpose' => null, 'expected_ips' => []]);
        $this->assertSame([null, null, null], [$hostname->refresh()->environment_id, $hostname->purpose, $hostname->expected_ips]);

        // Renamed so that its redirect would point at itself.
        $hostname->update(['redirects_to' => 'example.com']);
        $this->assertStringContainsString('redirects_to: Een naam kan niet naar zichzelf doorsturen.', $this->callToolError($this->token, 'update_hostname', ['id' => $hostname->id, 'version' => $hostname->version(), 'fqdn' => 'example.com']));
    }

    public function test_an_update_over_a_change_made_meanwhile_is_refused(): void
    {
        $hostname = Hostname::factory()->create(['domain_id' => $this->domain->id, 'fqdn' => 'shop.example.com']);
        $version = $hostname->version();
        $hostname->update(['notes' => 'Changed by hand.']);

        $this->assertSame(
            'Deze hostname is gewijzigd sinds je hem las. Lees hem opnieuw met search_inventory.',
            $this->callToolError($this->token, 'update_hostname', ['id' => $hostname->id, 'version' => $version, 'purpose' => 'api']),
        );
        $this->assertNull($hostname->refresh()->purpose);
        $this->assertSame('Geen hostname heeft id 999. search_inventory vindt de id\'s.', $this->callToolError($this->token, 'update_hostname', ['id' => 999, 'version' => $version]));
    }

    public function test_the_edit_page_and_modal_do_not_save_over_a_change_an_agent_made_since_they_opened(): void
    {
        $hostname = Hostname::factory()->create(['domain_id' => $this->domain->id, 'fqdn' => 'shop.example.com']);
        $this->actingAs($this->user);
        $page = Livewire::test(EditHostname::class, ['record' => $hostname->getRouteKey()]);
        $modal = Livewire::test(HostnamesRelationManager::class, ['ownerRecord' => $this->domain, 'pageClass' => ViewDomain::class])
            ->mountAction(TestAction::make('edit')->table($hostname));

        $this->update($hostname, ['purpose' => 'api']);

        $page->fillForm(['purpose' => 'website'])->call('save')->assertNotified('Deze hostname is intussen gewijzigd.');
        $modal->fillForm(['purpose' => 'admin'])->callMountedAction()->assertNotified('Deze hostname is intussen gewijzigd.');
        $this->assertSame('api', $hostname->refresh()->purpose);

        Livewire::test(HostnamesRelationManager::class, ['ownerRecord' => $this->domain, 'pageClass' => ViewDomain::class])
            ->callAction(TestAction::make('edit')->table($hostname), ['purpose' => 'admin'])
            ->assertHasNoFormErrors();
        $this->assertSame('admin', $hostname->refresh()->purpose);
    }

    public function test_its_purpose_and_redirect_read_masked_and_local_only_moves_its_checks_along(): void
    {
        $hostname = Hostname::factory()->create(['domain_id' => $this->domain->id, 'fqdn' => 'www.example.com', 'redirects_to' => 'example.com', 'purpose' => 'proxy for 203.0.113.7']);
        $http = Check::factory()->ofType(CheckType::Http, 'https://www.example.com/')->create(['hostname_id' => $hostname->id]);

        $answer = $this->update($hostname, ['local_only' => true]);

        $this->assertSame(['proxy for [adres]', 'example.com', true], [$answer['hostname']['purpose'], $answer['hostname']['redirects_to'], $answer['hostname']['local_only']]);
        $this->assertTrue($http->refresh()->acceptsAnyCertificate());
    }

    public function test_a_name_keeps_its_domain_while_it_belongs_to_it_and_a_local_domain_may_be_one_label(): void
    {
        $eu = Domain::factory()->create(['name' => 'eu.example.com']);
        // Put under example.com by a person, while eu.example.com is there too.
        $hostname = Hostname::factory()->create(['domain_id' => $this->domain->id, 'fqdn' => 'shop.eu.example.com']);

        $this->update($hostname, ['fqdn' => 'store.eu.example.com']);
        $this->assertSame($this->domain->id, $hostname->refresh()->domain_id);

        $other = Domain::factory()->create(['name' => 'example.org']);
        $this->update($hostname, ['fqdn' => 'store.example.org']);
        $this->assertSame($other->id, $hostname->refresh()->domain_id);

        $internal = Domain::factory()->create(['name' => 'internal', 'local_only' => true]);
        $answer = $this->callToolSuccessfully($this->token, 'create_hostname', ['fqdn' => 'nas.internal']);
        $this->assertSame(['internal', true], [$answer['hostname']['domain'], $answer['hostname']['local_only']]);
        $this->assertSame($internal->id, Hostname::query()->where('fqdn', 'nas.internal')->value('domain_id'));
        $this->assertNotSame($eu->id, $hostname->domain_id);
    }

    public function test_monitor_on_an_update_runs_only_after_its_save(): void
    {
        $hostname = Hostname::factory()->create(['domain_id' => $this->domain->id, 'fqdn' => 'shop.example.com']);
        $version = $hostname->version();
        $hostname->update(['purpose' => 'website']);

        $this->assertStringContainsString('Deze hostname is gewijzigd', $this->callToolError($this->token, 'update_hostname', ['id' => $hostname->id, 'version' => $version, 'monitor' => true]));
        $this->assertSame(0, Check::query()->count());

        $this->assertSame(3, $this->update($hostname, ['monitor' => true])['checks_created']);
    }

    public function test_a_purpose_holding_a_credential_is_hidden_from_agents_and_refused_in_the_panel(): void
    {
        $token = 'Bearer Xr4k9QzT2mPv7LwB8nYc3HdF6jKs1AeG';
        Hostname::factory()->create(['domain_id' => $this->domain->id, 'fqdn' => 'shop.example.com', 'purpose' => "api, {$token}"]);

        $found = $this->callToolSuccessfully($this->token, 'search_inventory', ['type' => 'hostnames']);
        $this->assertSame('[tekst verborgen]', $found['hostnames'][0]['purpose']);
        $this->assertStringNotContainsString('Xr4k9Q', json_encode($found));

        $this->actingAs($this->user);
        Livewire::test(CreateHostname::class)
            ->fillForm(['domain_id' => $this->domain->id, 'fqdn' => 'api.example.com', 'purpose' => $token])
            ->call('create')
            ->assertHasFormErrors(['purpose']);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function update(Hostname $hostname, array $changes): array
    {
        return $this->callToolSuccessfully($this->token, 'update_hostname', ['id' => $hostname->id, 'version' => $hostname->fresh()->version(), ...$changes]);
    }
}
