<?php

namespace Tests\Feature\Mcp;

use App\Enums\AgentAccess;
use App\Enums\AlertLevel;
use App\Enums\CheckState;
use App\Enums\CheckType;
use App\Enums\ServerRole;
use App\Models\Check;
use App\Models\CheckEvent;
use App\Models\CheckResult;
use App\Models\Environment;
use App\Models\Hostname;
use App\Models\Incident;
use App\Models\Server;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Tests\Concerns\ActsAsAgent;
use Tests\TestCase;

class CheckReadToolsTest extends TestCase
{
    use ActsAsAgent, RefreshDatabase;

    private string $token;

    private Environment $production;

    private Server $server;

    private Hostname $hostname;

    protected function setUp(): void
    {
        parent::setUp();

        Date::setTestNow('2026-11-09 12:00:00');
        config(['herdbook.mcp.enabled' => true]);
        [, $this->token] = $this->agentToken(access: AgentAccess::Read);

        $this->production = Environment::factory()->create();
        $this->server = Server::factory()->create(['name' => 'app-1', 'public_ipv4' => '192.0.2.10', 'notes' => 'secret-note']);
        $this->production->servers()->attach($this->server, ['role' => ServerRole::App]);
        $this->hostname = Hostname::factory()->create(['environment_id' => $this->production->id]);
    }

    public function test_a_check_has_exactly_these_fields_with_its_addresses_masked(): void
    {
        $check = Check::factory()->forServer($this->server)->create([
            'target' => '192.0.2.10',
            'last_error' => 'No answer from 192.0.2.10',
            'last_checked_at' => '2026-11-09 11:59:00',
        ]);

        $found = $this->callToolSuccessfully($this->token, 'list_checks')['checks'][0];

        $this->assertSame([
            'id', 'name', 'type', 'target', 'enabled', 'alert_level', 'state', 'stale', 'interval_seconds', 'failure_threshold', 'success_threshold',
            'settings', 'last_checked_at', 'last_state_changed_at', 'last_response_ms', 'last_error', 'hostname', 'environment', 'server', 'projects',
            'watches_production', 'version', 'url',
        ], array_keys($found));
        $this->assertSame('Ping [adres van app-1]', $found['name']);
        $this->assertSame('[adres van app-1]', $found['target']);
        $this->assertSame('No answer from [adres van app-1]', $found['last_error']);
        $this->assertSame(['id' => $this->server->id, 'name' => 'app-1'], $found['server']);
        $this->assertSame([['id' => $this->production->project->id, 'name' => $this->production->project->name]], $found['projects']);
        $this->assertTrue($found['watches_production']);
        $this->assertSame('2026-11-09T12:59:00+01:00', $found['last_checked_at']);
        $this->assertSame($check->version(), $found['version']);

        $json = json_encode($found);
        $this->assertStringNotContainsString('192.0.2.10', $json);
        $this->assertStringNotContainsString('secret-note', $json);
    }

    public function test_a_hostname_check_shows_its_name_environment_and_settings(): void
    {
        Check::factory()->create([
            'hostname_id' => $this->hostname->id,
            'settings' => ['redirects_to' => 'www.example.com', 'accept_any_certificate' => true],
        ]);
        $staging = Hostname::factory()->create(['environment_id' => Environment::factory()->staging()->create()->id]);
        Check::factory()->ofType(CheckType::Tls, "{$staging->fqdn}:443")->create(['hostname_id' => $staging->id]);

        $found = collect($this->callToolSuccessfully($this->token, 'list_checks')['checks'])->keyBy('type');

        $this->assertSame("https://{$this->hostname->fqdn}/", $found['http']['target']);
        $this->assertSame(['id' => $this->hostname->id, 'fqdn' => $this->hostname->fqdn], $found['http']['hostname']);
        $this->assertSame(['id' => $this->hostname->environment_id, 'name' => 'Production', 'kind' => 'production'], $found['http']['environment']);
        $this->assertSame(['expected_status' => null, 'redirects_to' => 'www.example.com', 'accept_any_certificate' => true], $found['http']['settings']);
        $this->assertTrue($found['http']['watches_production']);

        $this->assertSame(['warn_days' => 14], $found['tls']['settings']);
        $this->assertFalse($found['tls']['watches_production']);
    }

    public function test_the_list_comes_worst_first_and_filters(): void
    {
        $up = Check::factory()->create(['hostname_id' => $this->hostname->id, 'name' => 'A up', 'state' => CheckState::Up]);
        $down = Check::factory()->critical()->create(['hostname_id' => $this->hostname->id, 'name' => 'B down', 'state' => CheckState::Down]);
        $paused = Check::factory()->create(['hostname_id' => $this->hostname->id, 'name' => 'C paused', 'state' => CheckState::Down, 'enabled' => false]);
        $ping = Check::factory()->forServer($this->server)->create(['name' => 'D ping', 'state' => CheckState::Up]);
        $elsewhere = Check::factory()->create(['name' => 'E elsewhere', 'state' => CheckState::Up]);

        $ids = fn (array $arguments = []): array => array_column($this->callToolSuccessfully($this->token, 'list_checks', $arguments)['checks'], 'id');

        $this->assertSame([$down->id, $up->id, $ping->id, $elsewhere->id, $paused->id], $ids());
        $this->assertSame([$down->id, $up->id, $ping->id, $paused->id], $ids(['project_ids' => [$this->production->project_id]]));
        $this->assertSame([$ping->id], $ids(['server_ids' => [$this->server->id]]));
        $this->assertSame([$down->id, $up->id, $paused->id], $ids(['hostname' => $this->hostname->fqdn]));
        $this->assertSame([$down->id, $paused->id], $ids(['state' => 'down']));
        $this->assertSame([$down->id], $ids(['state' => 'down', 'enabled' => true]));
        $this->assertSame([$paused->id], $ids(['enabled' => false]));
        $this->assertSame([$down->id], $ids(['alert_level' => AlertLevel::Critical->value]));
        $this->assertSame([$ping->id], $ids(['type' => 'ping']));
        $this->assertSame([], $ids(['hostname' => '%']));

        $limited = $this->callToolSuccessfully($this->token, 'list_checks', ['limit' => 2]);
        $this->assertSame([[$down->id, $up->id], true], [array_column($limited['checks'], 'id'), $limited['more']]);
    }

    public function test_the_filters_are_validated(): void
    {
        $this->assertSame('project_ids: Geen project heeft id 999. search_inventory vindt de id\'s.', $this->callToolError($this->token, 'list_checks', ['project_ids' => [999]]));
        $this->assertStringContainsString('state', $this->callToolError($this->token, 'list_checks', ['state' => 'broken']));
        $this->assertStringContainsString('Onbekend argument: target.', $this->callToolError($this->token, 'list_checks', ['target' => '192.0.2']));
    }

    public function test_one_check_with_its_status_changes_and_uptime(): void
    {
        $check = Check::factory()->forServer($this->server)->create();
        $incident = Incident::factory()->create();
        CheckEvent::query()->create(['check_id' => $check->id, 'from_state' => 'up', 'to_state' => 'down', 'occurred_at' => '2026-11-09 10:00:00', 'error' => 'Timeout to 192.0.2.10', 'incident_id' => $incident->id]);
        CheckEvent::query()->create(['check_id' => $check->id, 'from_state' => 'down', 'to_state' => 'up', 'occurred_at' => '2026-11-09 10:05:00']);
        foreach ([true, true, true, false] as $ok) {
            CheckResult::query()->create(['check_id' => $check->id, 'checked_at' => '2026-11-09 10:00:00', 'ok' => $ok]);
        }

        $found = $this->callToolSuccessfully($this->token, 'get_check', ['id' => $check->id]);

        $this->assertSame([
            ['occurred_at' => '2026-11-09T11:05:00+01:00', 'from_state' => 'down', 'to_state' => 'up', 'error' => null, 'incident_id' => null],
            ['occurred_at' => '2026-11-09T11:00:00+01:00', 'from_state' => 'up', 'to_state' => 'down', 'error' => 'Timeout to [adres van app-1]', 'incident_id' => $incident->id],
        ], $found['events']);
        $this->assertFalse($found['more_events']);
        $this->assertSame(['last_24_hours' => 75, 'last_7_days' => null, 'last_30_days' => null], $found['uptime']);
        $this->assertArrayNotHasKey('dns_expects', $found);
    }

    public function test_a_dns_check_shows_the_addresses_it_expects_masked(): void
    {
        $check = Check::factory()->ofType(CheckType::Dns, $this->hostname->fqdn)->create(['hostname_id' => $this->hostname->id]);

        $found = $this->callToolSuccessfully($this->token, 'get_check', ['id' => $check->id]);

        $this->assertSame(['[adres van app-1]'], $found['dns_expects']);
    }

    public function test_a_check_that_is_not_there(): void
    {
        $this->assertSame('Er is geen check met id 999. list_checks vindt ze.', $this->callToolError($this->token, 'get_check', ['id' => 999]));
    }

    public function test_the_read_tools_say_they_read(): void
    {
        $tools = collect($this->mcp($this->token, 'tools/list')->json('result.tools'))->keyBy('name');

        foreach (['list_checks', 'get_check'] as $name) {
            $this->assertTrue($tools[$name]['annotations']['readOnlyHint'], $name);
        }
    }
}
