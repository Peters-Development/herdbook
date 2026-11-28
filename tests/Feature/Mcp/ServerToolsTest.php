<?php

namespace Tests\Feature\Mcp;

use App\Enums\AgentAccess;
use App\Enums\CheckType;
use App\Enums\ProviderKind;
use App\Enums\ServerStatus;
use App\Filament\Resources\Servers\Pages\EditServer;
use App\Models\Check;
use App\Models\Provider;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\ActsAsAgent;
use Tests\TestCase;

class ServerToolsTest extends TestCase
{
    use ActsAsAgent, RefreshDatabase;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        Date::setTestNow('2026-11-09 12:00:00');
        config(['herdbook.mcp.enabled' => true]);
        $this->user = User::factory()->withAppAuthentication()->create(['name' => 'Ada']);
        [, $this->token] = $this->agentToken($this->user, AgentAccess::Write, name: 'deploy-agent');
        Provider::factory()->create(['name' => 'Hetzner']);
    }

    public function test_a_server_is_created_with_its_addresses_which_never_come_back(): void
    {
        $answer = $this->callToolSuccessfully($this->token, 'create_server', [
            'name' => 'app-1',
            'provider' => 'hetzner',
            'provider_hostname' => 'static.7.113.0.203.clients.example',
            'os_name' => 'Ubuntu',
            'os_version' => '24.04',
            'public_ipv4' => '203.0.113.7',
            'tailscale_ip' => '100.64.0.9',
        ]);

        $server = Server::query()->sole();
        $this->assertSame(
            ['app-1', ServerStatus::Active, 'Hetzner', 'static.7.113.0.203.clients.example', '203.0.113.7', '100.64.0.9', 'Ubuntu 24.04'],
            [$server->name, $server->status, $server->provider->name, $server->provider_hostname, $server->public_ipv4, $server->tailscale_ip, $server->operating_system],
        );
        $this->assertSame(['id' => $server->id, 'name' => 'app-1', 'status' => 'active', 'os' => 'Ubuntu 24.04', 'provider' => 'Hetzner'], array_slice($answer['server'], 0, 5));
        $this->assertSame(['provider_hostname', 'public_ipv4', 'tailscale_ip'], $answer['server']['hidden_fields']);
        $this->assertSame($server->version(), $answer['server']['version']);

        $content = json_encode($answer);
        foreach (['203.0.113', '100.64', 'static.7'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $content);
        }

        $activity = Activity::query()->where('subject_type', 'server')->where('event', 'created')->sole();
        $this->assertSame(['deploy-agent', $this->user->id], [$activity->properties['via'], $activity->causer_id]);
    }

    public function test_a_create_tried_again_writes_nothing_twice(): void
    {
        $first = $this->callToolSuccessfully($this->token, 'create_server', ['name' => 'app-1']);
        $again = $this->callToolSuccessfully($this->token, 'create_server', ['name' => 'app-1']);

        $this->assertSame([1, $first['server']['id'], true], [Server::query()->count(), $again['server']['id'], $again['unchanged']]);
    }

    public function test_a_name_that_is_taken_names_the_server_that_has_it(): void
    {
        $existing = Server::factory()->create(['name' => 'app-1']);
        $other = Server::factory()->create(['name' => 'app-2']);

        $this->assertSame(
            "name: Er is al een server met de naam app-1 (id {$existing->id}): wijzig die met update_server.",
            $this->callToolError($this->token, 'create_server', ['name' => 'app-1']),
        );
        $this->assertStringContainsString("(id {$existing->id})", $this->callToolError($this->token, 'update_server', ['id' => $other->id, 'version' => $other->version(), 'name' => 'app-1']));
        $this->assertSame(2, Server::query()->count());
    }

    public function test_a_server_is_refused_as_the_form_refuses_it(): void
    {
        $refused = fn (array $arguments): string => $this->callToolError($this->token, 'create_server', ['name' => 'app-1', ...$arguments]);

        $this->assertStringContainsString('public_ipv4', $refused(['public_ipv4' => '2001:db8::1']));
        $this->assertStringContainsString('public_ipv6', $refused(['public_ipv6' => '203.0.113.7']));
        $this->assertStringContainsString('os_version', $refused(['os_version' => str_repeat('1', 21)]));
        $this->assertStringContainsString('status', $refused(['status' => 'retired']));
        $this->assertStringContainsString('name', $this->callToolError($this->token, 'create_server', []));
        $this->assertSame('Geen hostingprovider heet Acme. Herdbook kent: Hetzner.', $refused(['provider' => 'Acme']));
        $this->assertStringContainsString('Onbekend argument: notes.', $refused(['notes' => 'root password is in the vault']));
        $this->assertStringContainsString('Onbekend argument: ssh_user.', $refused(['ssh_user' => 'root']));

        // A registrar is no place to rent a server.
        Provider::factory()->registrar()->create(['name' => 'Registrar']);
        $this->assertStringContainsString('Geen hostingprovider heet Registrar', $refused(['provider' => 'Registrar']));

        $this->assertSame(0, Server::query()->count());
    }

    public function test_an_address_is_never_a_mask_or_the_host_itself(): void
    {
        $refused = fn (string $column, string $address): string => $this->callToolError($this->token, 'create_server', ['name' => 'app-1', $column => $address]);

        $this->assertStringContainsString('public_ipv4: Dit bevat een masker', $refused('public_ipv4', '[adres van app-2]'));
        $this->assertStringContainsString('provider_hostname: Dit bevat een masker', $refused('provider_hostname', '[adres van app-2]'));

        foreach (['public_ipv4' => '127.0.0.1', 'private_ip' => '169.254.169.254', 'public_ipv6' => '::1', 'tailscale_ip' => '::ffff:127.0.0.1'] as $column => $address) {
            $this->assertSame("{$column}: Een agent kan het adres van de host zelf of een link-local adres niet invullen. Vraag een persoon om het in Herdbook in te vullen.", $refused($column, $address));
        }

        $this->callToolSuccessfully($this->token, 'create_server', ['name' => 'app-1', 'private_ip' => '10.0.0.5']);
    }

    public function test_an_update_changes_only_what_it_gives(): void
    {
        $server = Server::factory()->create(['name' => 'app-1', 'public_ipv4' => '203.0.113.7', 'private_ip' => '10.0.0.5', 'notes' => 'Kept by hand.', 'ssh_user' => 'deploy']);

        $answer = $this->update($server, ['os_version' => '26.04', 'private_ip' => null, 'provider' => 'Hetzner']);

        $server->refresh();
        $this->assertSame(['26.04', '203.0.113.7', null, 'Kept by hand.', 'deploy', 'Hetzner'], [$server->os_version, $server->public_ipv4, $server->private_ip, $server->notes, $server->ssh_user, $server->provider->name]);
        $this->assertSame([$server->version(), ['public_ipv4']], [$answer['server']['version'], $answer['server']['hidden_fields']]);

        $activity = Activity::query()->where('subject_type', 'server')->where('event', 'updated')->sole();
        $this->assertSame('deploy-agent', $activity->properties['via']);

        $this->update($server, ['provider' => null]);
        $this->assertNull($server->refresh()->provider_id);
    }

    public function test_an_update_over_a_change_made_meanwhile_is_refused(): void
    {
        $server = Server::factory()->create(['name' => 'app-1']);
        $version = $server->version();

        // A person changes its notes, which an agent never reads.
        $server->update(['notes' => 'Changed by hand.']);

        $this->assertSame(
            'Deze server is gewijzigd sinds je hem las. Lees hem opnieuw met search_inventory.',
            $this->callToolError($this->token, 'update_server', ['id' => $server->id, 'version' => $version, 'name' => 'app-2']),
        );
        $this->assertSame('app-1', $server->refresh()->name);
        $this->assertStringContainsString('version', $this->callToolError($this->token, 'update_server', ['id' => $server->id, 'name' => 'app-2']));
        $this->assertSame('Geen server heeft id 999. search_inventory vindt de id\'s.', $this->callToolError($this->token, 'update_server', ['id' => 999, 'version' => $version]));
    }

    public function test_decommissioning_pauses_its_checks_and_a_new_address_moves_them(): void
    {
        $server = Server::factory()->create(['name' => 'app-1', 'public_ipv4' => '203.0.113.7']);
        $ping = Check::factory()->ofType(CheckType::Ping, '203.0.113.7')->create(['server_id' => $server->id]);

        $this->update($server, ['public_ipv4' => '203.0.113.8']);
        $this->assertSame('203.0.113.8', $ping->refresh()->target);

        $this->update($server, ['status' => 'decommissioned']);
        $this->assertSame([ServerStatus::Decommissioned, false], [$server->refresh()->status, $ping->refresh()->enabled]);
    }

    public function test_the_edit_form_does_not_save_over_a_change_an_agent_made_since_it_opened(): void
    {
        $server = Server::factory()->create(['name' => 'app-1', 'os_version' => '24.04']);
        $this->actingAs($this->user);
        $form = Livewire::test(EditServer::class, ['record' => $server->getRouteKey()]);

        $this->update($server, ['os_version' => '26.04']);

        $form->fillForm(['name' => 'app-2'])
            ->call('save')
            ->assertNotified('Deze server is intussen gewijzigd.');
        $server->refresh();
        $this->assertSame(['app-1', '26.04'], [$server->name, $server->os_version]);

        // Read again, it saves.
        Livewire::test(EditServer::class, ['record' => $server->getRouteKey()])
            ->fillForm(['name' => 'app-2'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('app-2', $server->refresh()->name);
    }

    public function test_a_provider_the_server_has_that_no_longer_offers_hosting_stays_valid(): void
    {
        $former = Provider::factory()->create(['name' => 'Former', 'kinds' => [ProviderKind::Hosting->value]]);
        $server = Server::factory()->create(['provider_id' => $former->id]);
        $former->update(['kinds' => [ProviderKind::Registrar->value]]);

        $this->update($server, ['provider' => 'Former', 'os_name' => 'Debian']);

        $this->assertSame([$former->id, 'Debian'], [$server->refresh()->provider_id, $server->os_name]);
    }

    public function test_a_dependency_changed_in_another_tab_changes_its_version(): void
    {
        $server = Server::factory()->create(['name' => 'app-1']);
        $version = $server->version();

        $server->dependencies()->create(['depends_on_id' => Server::factory()->create()->id, 'kind' => 'NFS']);

        $this->assertNotSame($version, $server->fresh()->version());
        $this->assertStringContainsString('Deze server is gewijzigd', $this->callToolError($this->token, 'update_server', ['id' => $server->id, 'version' => $version, 'os_version' => '26.04']));
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function update(Server $server, array $changes): array
    {
        return $this->callToolSuccessfully($this->token, 'update_server', ['id' => $server->id, 'version' => $server->fresh()->version(), ...$changes]);
    }
}
