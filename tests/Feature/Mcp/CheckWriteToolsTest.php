<?php

namespace Tests\Feature\Mcp;

use App\Enums\AgentAccess;
use App\Enums\AlertLevel;
use App\Enums\CheckState;
use App\Enums\CheckType;
use App\Filament\Resources\Checks\Pages\CreateCheck;
use App\Filament\Resources\Checks\Pages\EditCheck;
use App\Filament\Resources\Checks\Schemas\CheckForm;
use App\Jobs\RunChecks;
use App\Models\Check;
use App\Models\CheckEvent;
use App\Models\CheckResult;
use App\Models\Hostname;
use App\Models\Incident;
use App\Models\Server;
use App\Models\User;
use App\Services\Checks\CheckConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\ActsAsAgent;
use Tests\TestCase;

class CheckWriteToolsTest extends TestCase
{
    use ActsAsAgent, RefreshDatabase;

    private User $user;

    private string $token;

    private Hostname $hostname;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        Date::setTestNow('2026-11-09 12:00:00');
        config(['herdbook.mcp.enabled' => true]);
        $this->user = User::factory()->withAppAuthentication()->create(['name' => 'Ada']);
        [, $this->token] = $this->agentToken($this->user, AgentAccess::Write, name: 'deploy-agent');
        $this->hostname = Hostname::factory()->create(['fqdn' => 'shop.example.com']);
        $this->server = Server::factory()->create(['name' => 'app-1', 'public_ipv4' => '192.0.2.10']);
    }

    public function test_a_check_is_created_with_the_defaults_of_the_form(): void
    {
        $answer = $this->callToolSuccessfully($this->token, 'create_check', ['type' => 'tls', 'hostname_id' => $this->hostname->id]);

        $check = Check::query()->sole();
        $this->assertSame(
            [CheckType::Tls, 'shop.example.com:443', 'Certificaat shop.example.com', 21600, 2, 1, AlertLevel::Normal, true, ['warn_days' => 14], null, CheckState::Unknown],
            [$check->type, $check->target, $check->name, $check->interval_seconds, $check->failure_threshold, $check->success_threshold, $check->alert_level, $check->enabled, $check->settings, $check->next_check_at, $check->state],
        );
        $this->assertSame([$check->id, $check->version()], [$answer['check']['id'], $answer['check']['version']]);
        $this->assertSame([], $answer['other_checks']);

        $activity = Activity::query()->where('subject_type', 'check')->where('event', 'created')->sole();
        $this->assertSame(['deploy-agent', $this->user->id], [$activity->properties['via'], $activity->causer_id]);
    }

    public function test_a_check_of_a_local_name_accepts_any_certificate_and_a_server_check_needs_a_target(): void
    {
        $local = Hostname::factory()->create(['local_only' => true]);

        $this->callToolSuccessfully($this->token, 'create_check', ['type' => 'http', 'hostname_id' => $local->id]);
        $this->assertSame(['accept_any_certificate' => true], Check::query()->sole()->settings);

        $this->assertSame('Het veld target is verplicht.', $this->callToolError($this->token, 'create_check', ['type' => 'ping', 'server_id' => $this->server->id]));

        $answer = $this->callToolSuccessfully($this->token, 'create_check', ['type' => 'ping', 'server_id' => $this->server->id, 'target' => '192.0.2.10', 'alert_level' => 'critical', 'interval_seconds' => 300]);
        $this->assertSame(['Ping [adres van app-1]', '[adres van app-1]', 'critical', 300], [$answer['check']['name'], $answer['check']['target'], $answer['check']['alert_level'], $answer['check']['interval_seconds']]);
        $this->assertSame('192.0.2.10', Check::query()->latest('id')->first()->target);
    }

    public function test_settings_are_stored_as_the_form_stores_them(): void
    {
        $this->callToolSuccessfully($this->token, 'create_check', [
            'type' => 'http',
            'hostname_id' => $this->hostname->id,
            'settings' => ['redirects_to' => ' WWW.Example.com ', 'expected_status' => '301', 'accept_any_certificate' => false],
        ]);

        $this->assertSame(['expected_status' => 301, 'redirects_to' => 'www.example.com'], Check::query()->sole()->settings);
    }

    public function test_a_new_check_is_refused_as_the_form_refuses_it(): void
    {
        $refused = fn (array $arguments): string => $this->callToolError($this->token, 'create_check', ['type' => 'http', 'hostname_id' => $this->hostname->id, ...$arguments]);

        $this->assertSame('hostname_id: Kies een hostname óf een server, niet allebei.', $refused(['server_id' => $this->server->id]));
        $this->assertStringContainsString('hostname_id', $this->callToolError($this->token, 'create_check', ['type' => 'http']));
        $this->assertSame('hostname_id: Geen hostname heeft id 999. search_inventory vindt de id\'s.', $this->callToolError($this->token, 'create_check', ['type' => 'http', 'hostname_id' => 999]));
        $this->assertStringContainsString('settings.keyword', $refused(['type' => 'keyword']));
        $this->assertSame('settings: Een doorverwijzing heeft een code van 300 tot en met 399.', $refused(['settings' => ['redirects_to' => 'www.example.com', 'expected_status' => 200]]));
        $this->assertSame('settings: Geen instelling van een http-check: keyword, warn_days. Die heeft: expected_status, redirects_to, accept_any_certificate.', $refused(['settings' => ['keyword' => 'Shop', 'warn_days' => 7]]));
        $this->assertSame('settings: Een ping-check heeft geen instellingen.', $this->callToolError($this->token, 'create_check', ['type' => 'ping', 'server_id' => $this->server->id, 'target' => 'app-1.example.com', 'settings' => ['warn_days' => 7]]));
        $this->assertStringContainsString('settings: Vul alleen de naam in', $refused(['settings' => ['redirects_to' => 'https://www.example.com/']]));
        $this->assertStringContainsString('interval_seconds', $refused(['interval_seconds' => 30]));
        $this->assertStringContainsString('failure_threshold', $refused(['failure_threshold' => 11]));
        $this->assertStringContainsString('target: ', $refused(['target' => 'https://admin:hunter2@shop.example.com/']));
        $this->assertStringContainsString('target: Dit bevat een masker', $refused(['target' => 'https://[adres van app-1]/']));
        $this->assertStringContainsString('name: Dit bevat een masker', $refused(['name' => 'Ping [adres van app-1]']));
        $this->assertStringContainsString('Onbekend argument: state.', $refused(['state' => 'up']));

        $this->assertSame(0, Check::query()->count());
    }

    public function test_the_panel_and_an_agent_refuse_the_same_targets_in_the_same_words(): void
    {
        $this->actingAs($this->user);

        foreach ([
            ['type' => 'tcp', 'target' => 'db.example.com'],
            ['type' => 'tls', 'target' => 'https://shop.example.com/'],
            ['type' => 'ping', 'target' => 'shop.example.com:80'],
            ['type' => 'http', 'target' => 'shop.example.com'],
            ['type' => 'tcp', 'target' => 'db.example.com:70000'],
        ] as $case) {
            $panel = Livewire::test(CreateCheck::class)
                ->fillForm(['type' => $case['type'], 'server_id' => $this->server->id, 'target' => $case['target']])
                ->call('create')
                ->errors()
                ->first('data.target');

            $agent = $this->callToolError($this->token, 'create_check', ['type' => $case['type'], 'server_id' => $this->server->id, 'target' => $case['target']]);

            $this->assertNotEmpty($panel, json_encode($case));
            $this->assertSame("target: {$panel}", $agent, json_encode($case));
        }
    }

    public function test_the_form_offers_the_intervals_an_agent_may_choose(): void
    {
        $this->assertSame(CheckConfiguration::INTERVALS, array_keys(CheckForm::intervals()));
    }

    public function test_a_create_tried_again_writes_nothing_twice(): void
    {
        $arguments = ['type' => 'http', 'hostname_id' => $this->hostname->id];

        $first = $this->callToolSuccessfully($this->token, 'create_check', $arguments);
        $again = $this->callToolSuccessfully($this->token, 'create_check', $arguments);

        $this->assertSame(1, Check::query()->count());
        $this->assertSame($first['check']['id'], $again['check']['id']);
        $this->assertTrue($again['unchanged']);
    }

    public function test_an_update_changes_only_what_it_gives(): void
    {
        $check = Check::factory()->create(['hostname_id' => $this->hostname->id, 'settings' => ['redirects_to' => 'www.example.com', 'accept_any_certificate' => true], 'next_check_at' => '2026-11-09 12:05:00']);

        $answer = $this->update($check, ['alert_level' => 'critical', 'failure_threshold' => 5, 'settings' => ['accept_any_certificate' => null, 'expected_status' => 308]]);

        $check->refresh();
        $this->assertSame([AlertLevel::Critical, 5, 2, ['redirects_to' => 'www.example.com', 'expected_status' => 308], 'HTTP shop.example.com'], [$check->alert_level, $check->failure_threshold, $check->success_threshold, $check->settings, $check->name]);
        // Changed settings run at the next dispatch, as in the form.
        $this->assertNull($check->next_check_at);
        $this->assertSame($check->version(), $answer['check']['version']);

        $activity = Activity::query()->where('subject_type', 'check')->where('event', 'updated')->sole();
        $this->assertSame('deploy-agent', $activity->properties['via']);
        $this->assertSame('critical', $activity->attribute_changes['attributes']['alert_level']);
    }

    public function test_a_name_cleared_is_made_from_the_type_and_target_again(): void
    {
        $check = Check::factory()->create(['hostname_id' => $this->hostname->id, 'name' => 'Shop']);

        $this->update($check, ['name' => null, 'target' => 'https://shop.example.com/health']);

        $this->assertSame(['HTTP shop.example.com', 'https://shop.example.com/health'], [$check->refresh()->name, $check->target]);
    }

    public function test_pausing_and_resuming_behave_as_in_the_panel(): void
    {
        $check = Check::factory()->create(['hostname_id' => $this->hostname->id, 'state' => CheckState::Down, 'next_check_at' => '2026-11-09 12:05:00']);

        $this->update($check, ['enabled' => false]);
        $this->assertSame([false, CheckState::Down], [$check->refresh()->enabled, $check->state]);

        $check->forceFill(['next_check_at' => '2026-11-09 12:05:00'])->save();
        $this->update($check, ['enabled' => true]);
        $this->assertTrue($check->refresh()->enabled);
        $this->assertNull($check->next_check_at);
    }

    public function test_an_update_is_checked_as_a_whole(): void
    {
        $check = Check::factory()->create(['hostname_id' => $this->hostname->id, 'settings' => ['redirects_to' => 'www.example.com']]);
        $refused = fn (array $changes): string => $this->callToolError($this->token, 'update_check', ['id' => $check->id, 'version' => $check->version(), ...$changes]);

        // The status given against the redirect that is stored.
        $this->assertSame('settings: Een doorverwijzing heeft een code van 300 tot en met 399.', $refused(['settings' => ['expected_status' => 200]]));
        $this->assertStringContainsString('target: ', $refused(['target' => 'shop.example.com:443']));
        $this->assertSame('Het veld target is verplicht.', $refused(['target' => null]));
        $this->assertSame('Het veld enabled is verplicht.', $refused(['enabled' => null]));
        $this->assertStringContainsString('Onbekend argument: type.', $refused(['type' => 'tls']));
        $this->assertSame('Het veld version is verplicht.', $this->callToolError($this->token, 'update_check', ['id' => $check->id, 'enabled' => false]));

        $this->assertTrue($check->refresh()->enabled);
        $this->assertSame(['redirects_to' => 'www.example.com'], $check->settings);
    }

    public function test_a_check_set_up_before_todays_rules_can_still_be_paused_and_keeps_its_settings(): void
    {
        $check = Check::factory()->create(['hostname_id' => $this->hostname->id, 'interval_seconds' => 45, 'settings' => ['expected_status' => null, 'accept_any_certificate' => false], 'next_check_at' => '2026-11-09 12:05:00']);

        $this->update($check, ['enabled' => false, 'alert_level' => 'silent']);

        $check->refresh();
        $this->assertSame([false, AlertLevel::Silent, 45, ['expected_status' => null, 'accept_any_certificate' => false]], [$check->enabled, $check->alert_level, $check->interval_seconds, $check->settings]);

        // Changing what the rules are about checks the whole.
        $this->assertStringContainsString('interval_seconds', $this->callToolError($this->token, 'update_check', ['id' => $check->id, 'version' => $check->version(), 'failure_threshold' => 4]));
    }

    public function test_an_update_leaves_the_stored_settings_alone_when_it_doesnt_give_them(): void
    {
        $check = Check::factory()->create(['hostname_id' => $this->hostname->id, 'settings' => ['expected_status' => null, 'accept_any_certificate' => false]]);
        $check->forceFill(['next_check_at' => '2026-11-09 12:05:00'])->save();

        $this->update($check, ['interval_seconds' => 300]);

        $check->refresh();
        $this->assertSame([300, ['expected_status' => null, 'accept_any_certificate' => false], '2026-11-09 12:05:00'], [$check->interval_seconds, $check->settings, $check->next_check_at->toDateTimeString()]);
    }

    public function test_masks_and_the_host_itself_are_refused_in_updates_and_settings(): void
    {
        $check = Check::factory()->create(['hostname_id' => $this->hostname->id]);
        $refused = fn (array $changes): string => $this->callToolError($this->token, 'update_check', ['id' => $check->id, 'version' => $check->version(), ...$changes]);

        $this->assertStringContainsString('Dit bevat een masker', $refused(['target' => 'https://[adres van app-1]/']));
        $this->assertStringContainsString('Dit bevat een masker', $refused(['settings' => ['redirects_to' => '[adres van app-1]']]));
        $this->assertStringContainsString('Dit bevat een masker', $this->callToolError($this->token, 'create_check', ['type' => 'keyword', 'hostname_id' => $this->hostname->id, 'settings' => ['keyword' => '[adres van app-1]']]));

        foreach (['http://169.254.169.254/latest/meta-data/', 'http://127.0.0.1:8080/', 'http://[::1]/', 'http://localhost/', 'http://app.localhost/', 'http://vaultwarden/', 'http://127.1/', 'http://2130706433/', 'http://0177.0.0.1/', 'http://0x7f.0.0.1/', 'http://[::ffff:127.0.0.1]/', 'http://[::ffff:a9fe:a9fe]/', 'http://[fe80::1]/'] as $target) {
            $this->assertStringContainsString('Een agent kan de host zelf', $refused(['target' => $target]), $target);
        }

        $this->assertSame('https://shop.example.com/', $check->refresh()->target);

        // An address on the network, and an IPv6 one, are fine.
        $this->update($check, ['target' => 'http://192.0.2.10/']);
        $this->update($check, ['target' => 'http://[2001:db8::7]/']);
        $this->assertSame('http://[2001:db8::7]/', $check->refresh()->target);
    }

    public function test_each_answer_has_the_version_the_next_call_needs(): void
    {
        $local = Hostname::factory()->create(['local_only' => true]);

        $created = $this->callToolSuccessfully($this->token, 'create_check', ['type' => 'keyword', 'hostname_id' => $local->id, 'settings' => ['keyword' => 'Shop']]);
        $changed = $this->callToolSuccessfully($this->token, 'update_check', ['id' => $created['check']['id'], 'version' => $created['check']['version'], 'settings' => ['expected_status' => 200]]);
        $paused = $this->callToolSuccessfully($this->token, 'update_check', ['id' => $created['check']['id'], 'version' => $changed['check']['version'], 'enabled' => false, 'settings' => null]);
        $this->callToolSuccessfully($this->token, 'delete_check', ['id' => $created['check']['id'], 'version' => $paused['check']['version']]);

        $this->assertSame(0, Check::query()->count());
    }

    public function test_null_on_create_means_the_default(): void
    {
        $this->callToolSuccessfully($this->token, 'create_check', ['type' => 'dns', 'hostname_id' => $this->hostname->id, 'interval_seconds' => null, 'alert_level' => null, 'enabled' => null, 'target' => null, 'name' => null]);

        $check = Check::query()->sole();
        $this->assertSame([300, AlertLevel::Normal, true, 'shop.example.com', 'DNS shop.example.com'], [$check->interval_seconds, $check->alert_level, $check->enabled, $check->target, $check->name]);
    }

    public function test_an_update_over_a_change_made_since_it_was_read_is_refused(): void
    {
        $check = Check::factory()->create(['hostname_id' => $this->hostname->id]);
        $read = $this->callToolSuccessfully($this->token, 'get_check', ['id' => $check->id])['version'];

        // A person pauses it in the panel meanwhile.
        $check->update(['enabled' => false]);

        $this->assertSame('Deze check is gewijzigd sinds je hem las. Lees hem opnieuw met get_check.', $this->callToolError($this->token, 'update_check', ['id' => $check->id, 'version' => $read, 'enabled' => true]));
        $this->assertFalse($check->refresh()->enabled);

        // What monitoring changes (its state) is not a change of the check.
        $read = $check->version();
        $check->forceFill(['state' => CheckState::Up, 'last_checked_at' => now()])->save();
        $this->callToolSuccessfully($this->token, 'update_check', ['id' => $check->id, 'version' => $read, 'enabled' => true]);
    }

    public function test_an_edit_form_left_open_does_not_undo_what_an_agent_did_meanwhile(): void
    {
        $this->actingAs($this->user);
        $check = Check::factory()->create(['hostname_id' => $this->hostname->id]);

        $form = Livewire::test(EditCheck::class, ['record' => $check->getRouteKey()]);
        $this->update($check, ['alert_level' => 'critical']);

        $form->fillForm(['name' => 'By hand'])
            ->call('save')
            ->assertNotified('Deze check is intussen gewijzigd.');

        $this->assertSame([AlertLevel::Critical, 'HTTP shop.example.com'], [$check->refresh()->alert_level, $check->name]);

        Livewire::test(EditCheck::class, ['record' => $check->getRouteKey()])
            ->fillForm(['name' => ''])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSchemaStateSet(['name' => 'HTTP shop.example.com']);
    }

    public function test_run_check_queues_a_forced_run_once_a_minute(): void
    {
        Queue::fake();
        $check = Check::factory()->create(['hostname_id' => $this->hostname->id]);

        $answer = $this->callToolSuccessfully($this->token, 'run_check', ['id' => $check->id]);

        $this->assertTrue($answer['queued']);
        Queue::assertPushedOn('checks', RunChecks::class, fn (RunChecks $job): bool => $job->checkIds === [$check->id] && $job->force);

        $this->assertSame('Deze check is minder dan een minuut geleden al ingepland. Lees het resultaat met get_check.', $this->callToolError($this->token, 'run_check', ['id' => $check->id]));

        Date::setTestNow('2026-11-09 12:01:01');
        $this->callToolSuccessfully($this->token, 'run_check', ['id' => $check->id]);
        Queue::assertPushed(RunChecks::class, 2);

        $check->update(['enabled' => false]);
        Date::setTestNow('2026-11-09 12:03:00');
        $this->assertStringContainsString('Deze check is gepauzeerd', $this->callToolError($this->token, 'run_check', ['id' => $check->id]));
        Queue::assertPushed(RunChecks::class, 2);
    }

    public function test_only_a_paused_check_is_deleted_at_the_version_read(): void
    {
        $check = Check::factory()->create(['hostname_id' => $this->hostname->id]);
        CheckResult::query()->create(['check_id' => $check->id, 'checked_at' => now(), 'ok' => true]);

        $this->assertStringContainsString('Alleen een gepauzeerde check kan worden verwijderd', $this->callToolError($this->token, 'delete_check', ['id' => $check->id, 'version' => $check->version()]));

        $paused = $this->update($check, ['enabled' => false])['check']['version'];
        $check->update(['alert_level' => AlertLevel::Silent]);
        $this->assertSame('Deze check is gewijzigd sinds je hem las. Lees hem opnieuw met get_check.', $this->callToolError($this->token, 'delete_check', ['id' => $check->id, 'version' => $paused]));
        $this->assertSame(1, Check::query()->count());

        $answer = $this->callToolSuccessfully($this->token, 'delete_check', ['id' => $check->id, 'version' => $check->refresh()->version()]);

        $this->assertSame(['id' => $check->id, 'name' => 'HTTP shop.example.com', 'type' => 'http', 'target' => 'https://shop.example.com/'], $answer['deleted']);
        $this->assertSame([0, 0], [Check::query()->count(), CheckResult::query()->count()]);
        $activity = Activity::query()->where('subject_type', 'check')->where('event', 'deleted')->sole();
        $this->assertSame(['deploy-agent', 'HTTP shop.example.com'], [$activity->properties['via'], $activity->properties['label']]);

        $this->assertSame("Er is geen check met id {$check->id}. list_checks vindt ze.", $this->callToolError($this->token, 'delete_check', ['id' => $check->id, 'version' => $paused]));
    }

    public function test_a_check_an_unresolved_incident_counts_on_is_not_deleted(): void
    {
        $check = Check::factory()->create(['hostname_id' => $this->hostname->id, 'enabled' => false]);
        $incident = Incident::factory()->create();
        CheckEvent::query()->create(['check_id' => $check->id, 'from_state' => 'up', 'to_state' => 'down', 'occurred_at' => now(), 'incident_id' => $incident->id]);

        $this->assertSame('Een onopgelost incident rekent op deze check: los het incident eerst op, of laat de check gepauzeerd.', $this->callToolError($this->token, 'delete_check', ['id' => $check->id, 'version' => $check->version()]));

        // Resolved, the incident keeps its own timeline; the status change goes with the check, as in the panel.
        $incident->update(['status' => 'resolved', 'resolved_at' => now()]);
        $this->callToolSuccessfully($this->token, 'delete_check', ['id' => $check->id, 'version' => $check->version()]);

        $this->assertSame([0, 1], [CheckEvent::query()->count(), Incident::query()->count()]);
    }

    public function test_a_read_token_sees_and_calls_no_check_write_tool(): void
    {
        [, $reader] = $this->agentToken(access: AgentAccess::Read);
        $check = Check::factory()->create(['hostname_id' => $this->hostname->id, 'enabled' => false]);

        $tools = array_column($this->mcp($reader, 'tools/list')->json('result.tools'), 'name');

        foreach (['create_check', 'update_check', 'run_check', 'delete_check'] as $tool) {
            $this->assertNotContains($tool, $tools);
            $this->callTool($reader, $tool, ['id' => $check->id, 'version' => $check->version(), 'type' => 'http', 'hostname_id' => $this->hostname->id])->assertJsonPath('error.code', -32602);
        }

        $this->assertSame(1, Check::query()->count());
    }

    public function test_the_write_tools_say_what_they_do(): void
    {
        $tools = collect($this->mcp($this->token, 'tools/list')->json('result.tools'))->keyBy('name');
        $hints = fn (string $tool): array => array_intersect_key($tools[$tool]['annotations'], ['readOnlyHint' => 0, 'destructiveHint' => 0, 'idempotentHint' => 0, 'openWorldHint' => 0]);

        $this->assertSame(['destructiveHint' => false, 'openWorldHint' => false], $hints('create_check'));
        $this->assertSame(['destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false], $hints('update_check'));
        $this->assertSame(['destructiveHint' => false, 'openWorldHint' => true], $hints('run_check'));
        $this->assertSame(['destructiveHint' => true, 'openWorldHint' => false], $hints('delete_check'));
        $this->assertSame(['type'], $tools['create_check']['inputSchema']['required']);
        $this->assertEqualsCanonicalizing(['id', 'version'], $tools['update_check']['inputSchema']['required']);
        $this->assertEqualsCanonicalizing(['id', 'version'], $tools['delete_check']['inputSchema']['required']);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function update(Check $check, array $changes): array
    {
        return $this->callToolSuccessfully($this->token, 'update_check', ['id' => $check->id, 'version' => $check->fresh()->version(), ...$changes]);
    }
}
