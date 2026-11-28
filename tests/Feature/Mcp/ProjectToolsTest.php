<?php

namespace Tests\Feature\Mcp;

use App\Enums\AgentAccess;
use App\Enums\CheckType;
use App\Enums\EnvironmentKind;
use App\Enums\ProjectStatus;
use App\Enums\ServerRole;
use App\Filament\Resources\Projects\Pages\EditProject;
use App\Filament\Resources\Projects\Pages\ViewProject;
use App\Filament\Resources\Projects\RelationManagers\EnvironmentsRelationManager;
use App\Models\Check;
use App\Models\Environment;
use App\Models\EnvironmentServer;
use App\Models\Hostname;
use App\Models\Project;
use App\Models\Server;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\ActsAsAgent;
use Tests\TestCase;

class ProjectToolsTest extends TestCase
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
    }

    public function test_a_project_is_created_with_a_slug_from_its_name_and_its_repository_hidden(): void
    {
        $answer = $this->callToolSuccessfully($this->token, 'create_project', ['name' => 'Acme Shop', 'type' => 'client_project', 'repository_url' => 'https://github.com/acme/shop']);

        $project = Project::query()->sole();
        $this->assertSame(['Acme Shop', 'acme-shop', 'https://github.com/acme/shop', ProjectStatus::Active], [$project->name, $project->slug, $project->repository_url, $project->status]);
        $this->assertSame(['acme-shop', 'client_project', 'active', [], ['repository_url'], $project->version()], [
            $answer['project']['slug'], $answer['project']['type'], $answer['project']['status'], $answer['project']['environments'], $answer['project']['hidden_fields'], $answer['project']['version'],
        ]);
        $this->assertStringNotContainsString('github.com', json_encode($answer));

        // search_inventory finds it by its git remote now.
        $found = $this->callToolSuccessfully($this->token, 'search_inventory', ['query' => 'git@github.com:acme/shop.git', 'type' => 'projects']);
        $this->assertSame($project->id, $found['projects'][0]['id']);

        $activity = Activity::query()->where('subject_type', 'project')->where('event', 'created')->sole();
        $this->assertSame('deploy-agent', $activity->properties['via']);
    }

    public function test_a_create_tried_again_writes_nothing_twice_and_a_taken_slug_names_its_project(): void
    {
        $first = $this->callToolSuccessfully($this->token, 'create_project', ['name' => 'Shop']);
        $again = $this->callToolSuccessfully($this->token, 'create_project', ['name' => 'Shop']);
        $this->assertSame([1, $first['project']['id'], true], [Project::query()->count(), $again['project']['id'], $again['unchanged']]);

        $this->assertSame(
            "Er is al een project met de slug shop (id {$first['project']['id']}): wijzig dat met update_project.",
            $this->callToolError($this->token, 'create_project', ['name' => 'Shop', 'type' => 'website']),
        );
    }

    public function test_a_project_is_refused_as_the_form_refuses_it(): void
    {
        $refused = fn (array $arguments): string => $this->callToolError($this->token, 'create_project', ['name' => 'Shop', ...$arguments]);

        $this->assertStringContainsString('slug', $refused(['slug' => 'acme shop']));
        $this->assertStringContainsString('slug', $refused(['name' => '!!!']));
        $this->assertStringContainsString('status', $refused(['status' => 'deleted']));
        $this->assertStringContainsString('repository_url', $refused(['repository_url' => 'git@github.com:acme/shop.git']));
        $this->assertStringContainsString('repository_url', $refused(['repository_url' => 'https://x-access-token:ghp_'.str_repeat('a', 36).'@github.com/acme/shop']));
        $this->assertStringContainsString('Onbekend argument: notes.', $refused(['notes' => 'Kept by hand.']));
        $this->assertStringContainsString('Onbekend argument: client_id.', $refused(['client_id' => 1]));

        $this->assertSame(0, Project::query()->count());
    }

    public function test_archiving_pauses_the_checks_of_its_hostnames_and_is_version_guarded(): void
    {
        $project = Project::factory()->create(['name' => 'Shop', 'notes' => 'Kept by hand.']);
        $hostname = Hostname::factory()->create(['environment_id' => Environment::factory()->for($project)->create()->id]);
        $check = Check::factory()->ofType(CheckType::Http, "https://{$hostname->fqdn}/")->create(['hostname_id' => $hostname->id]);
        $version = $project->version();

        $answer = $this->callToolSuccessfully($this->token, 'update_project', ['id' => $project->id, 'version' => $version, 'status' => 'archived', 'repository_url' => 'https://github.com/acme/shop']);

        $project->refresh();
        $this->assertSame([ProjectStatus::Archived, 'Kept by hand.', false], [$project->status, $project->notes, $check->refresh()->enabled]);
        $this->assertSame($project->version(), $answer['project']['version']);

        // The version it read is gone.
        $this->assertSame(
            'Dit project is gewijzigd sinds je het las. Lees het opnieuw met search_inventory.',
            $this->callToolError($this->token, 'update_project', ['id' => $project->id, 'version' => $version, 'status' => 'active']),
        );
        $this->assertSame(ProjectStatus::Archived, $project->refresh()->status);

        $this->callToolSuccessfully($this->token, 'update_project', ['id' => $project->id, 'version' => $project->version(), 'repository_url' => null]);
        $this->assertNull($project->refresh()->repository_url);
    }

    public function test_the_edit_form_does_not_save_over_a_change_an_agent_made_since_it_opened(): void
    {
        $project = Project::factory()->create(['name' => 'Shop']);
        $this->actingAs($this->user);
        $form = Livewire::test(EditProject::class, ['record' => $project->getRouteKey()]);

        $this->callToolSuccessfully($this->token, 'update_project', ['id' => $project->id, 'version' => $project->version(), 'status' => 'maintenance']);

        $form->fillForm(['name' => 'Store'])->call('save')->assertNotified('Dit project is intussen gewijzigd.');
        $this->assertSame(['Shop', ProjectStatus::Maintenance], [$project->refresh()->name, $project->status]);
    }

    public function test_an_environment_is_created_changed_and_its_name_is_unique_within_its_project(): void
    {
        $project = Project::factory()->create(['name' => 'Shop']);

        $answer = $this->callToolSuccessfully($this->token, 'create_environment', ['project_id' => $project->id, 'name' => 'Staging', 'kind' => 'staging', 'branch' => 'develop', 'deploy_method' => 'rsync to 203.0.113.7']);

        $environment = Environment::query()->sole();
        $this->assertSame(['Staging', EnvironmentKind::Staging, 'develop'], [$environment->name, $environment->kind, $environment->branch]);
        $this->assertSame(
            ['id' => $environment->id, 'name' => 'Staging', 'kind' => 'staging', 'deploy_method' => 'rsync to [adres]', 'branch' => 'develop', 'path' => null, 'servers' => [], 'version' => $environment->version(), 'project' => ['id' => $project->id, 'name' => 'Shop']],
            array_diff_key($answer['environment'], ['url' => 0]),
        );

        $again = $this->callToolSuccessfully($this->token, 'create_environment', ['project_id' => $project->id, 'name' => 'Staging', 'kind' => 'staging', 'branch' => 'develop', 'deploy_method' => 'rsync to 203.0.113.7']);
        $this->assertTrue($again['unchanged']);
        $this->assertSame(
            "name: Het project heeft al een omgeving met de naam Staging (id {$environment->id}): wijzig die met update_environment.",
            $this->callToolError($this->token, 'create_environment', ['project_id' => $project->id, 'name' => 'Staging']),
        );
        // Another project may have one of that name.
        $this->callToolSuccessfully($this->token, 'create_environment', ['project_id' => Project::factory()->create()->id, 'name' => 'Staging']);

        $changed = $this->callToolSuccessfully($this->token, 'update_environment', ['id' => $environment->id, 'version' => $environment->version(), 'name' => 'Acceptance', 'branch' => null]);
        $environment->refresh();
        $this->assertSame(['Acceptance', null, 'rsync to 203.0.113.7'], [$environment->name, $environment->branch, $environment->deploy_method]);
        $this->assertSame($environment->version(), $changed['environment']['version']);

        $this->assertStringContainsString('Onbekend argument: project_id.', $this->callToolError($this->token, 'update_environment', ['id' => $environment->id, 'version' => $environment->version(), 'project_id' => 1]));
        $this->assertSame('project_id: Geen project heeft id 999. search_inventory vindt de id\'s.', $this->callToolError($this->token, 'create_environment', ['project_id' => 999, 'name' => 'Production']));
    }

    public function test_a_server_is_linked_in_a_role_once_and_unlinked(): void
    {
        $environment = Environment::factory()->create();
        $server = Server::factory()->create(['name' => 'app-1']);
        $version = $environment->version();

        $linked = $this->callToolSuccessfully($this->token, 'link_server', ['environment_id' => $environment->id, 'server_id' => $server->id]);
        $this->assertSame([['id' => $server->id, 'name' => 'app-1', 'roles' => ['app']]], $linked['environment']['servers']);
        $this->assertArrayNotHasKey('unchanged', $linked);

        $again = $this->callToolSuccessfully($this->token, 'link_server', ['environment_id' => $environment->id, 'server_id' => $server->id, 'role' => 'app']);
        $this->assertTrue($again['unchanged']);
        $this->callToolSuccessfully($this->token, 'link_server', ['environment_id' => $environment->id, 'server_id' => $server->id, 'role' => 'database']);
        $this->assertSame(2, EnvironmentServer::query()->count());

        // Linking changes its version: a change over the one read before is refused.
        $this->assertStringContainsString('Deze omgeving is gewijzigd', $this->callToolError($this->token, 'update_environment', ['id' => $environment->id, 'version' => $version, 'name' => 'Live']));

        $activity = Activity::query()->where('subject_type', 'environment_server')->where('event', 'created')->first();
        $this->assertSame('deploy-agent', $activity->properties['via']);

        $unlinked = $this->callToolSuccessfully($this->token, 'unlink_server', ['environment_id' => $environment->id, 'server_id' => $server->id, 'role' => 'database']);
        $this->assertSame(['app'], $unlinked['environment']['servers'][0]['roles']);
        $this->callToolSuccessfully($this->token, 'unlink_server', ['environment_id' => $environment->id, 'server_id' => $server->id]);
        $this->assertTrue($this->callToolSuccessfully($this->token, 'unlink_server', ['environment_id' => $environment->id, 'server_id' => $server->id])['unchanged']);
        $this->assertSame([0, 1], [EnvironmentServer::query()->count(), Server::query()->count()]);
        $this->assertSame(2, Activity::query()->where('subject_type', 'environment_server')->where('event', 'deleted')->count());

        $this->assertStringContainsString('role', $this->callToolError($this->token, 'link_server', ['environment_id' => $environment->id, 'server_id' => $server->id, 'role' => ServerRole::Dns->value]));
        $this->assertSame('server_id: Geen server heeft id 999. search_inventory vindt de id\'s.', $this->callToolError($this->token, 'link_server', ['environment_id' => $environment->id, 'server_id' => 999]));
        $this->assertSame('Geen omgeving heeft id 999. search_inventory vindt ze, bij de omgevingen van een project.', $this->callToolError($this->token, 'link_server', ['environment_id' => 999, 'server_id' => $server->id]));
    }

    public function test_the_edit_modal_does_not_drop_a_server_an_agent_linked_since_it_opened(): void
    {
        $environment = Environment::factory()->create();
        $server = Server::factory()->create();
        $this->actingAs($this->user);
        $modal = Livewire::test(EnvironmentsRelationManager::class, ['ownerRecord' => $environment->project, 'pageClass' => ViewProject::class])
            ->mountAction(TestAction::make('edit')->table($environment));

        $this->callToolSuccessfully($this->token, 'link_server', ['environment_id' => $environment->id, 'server_id' => $server->id]);

        $modal->fillForm(['branch' => 'main'])->callMountedAction()->assertNotified('Deze omgeving is intussen gewijzigd.');
        $this->assertSame([null, 1], [$environment->refresh()->branch, $environment->serverAssignments()->count()]);

        // Opened again, it saves, and keeps the server.
        Livewire::test(EnvironmentsRelationManager::class, ['ownerRecord' => $environment->project, 'pageClass' => ViewProject::class])
            ->callAction(TestAction::make('edit')->table($environment), ['branch' => 'main'])
            ->assertHasNoFormErrors();
        $this->assertSame(['main', 1], [$environment->refresh()->branch, $environment->serverAssignments()->count()]);
    }

    public function test_a_read_token_sees_and_calls_no_inventory_write_tool(): void
    {
        [, $reader] = $this->agentToken(access: AgentAccess::Read);
        $tools = array_column($this->mcp($reader, 'tools/list')->json('result.tools'), 'name');

        foreach (['create_project', 'update_project', 'create_environment', 'update_environment', 'link_server', 'unlink_server', 'create_server', 'update_server', 'create_hostname', 'update_hostname'] as $tool) {
            $this->assertNotContains($tool, $tools);
            $this->callTool($reader, $tool, ['name' => 'app-1'])->assertJsonPath('error.code', -32602);
        }

        $this->assertSame([0, 0], [Server::query()->count(), Project::query()->count()]);
    }

    public function test_the_inventory_tools_say_what_they_do(): void
    {
        $tools = collect($this->mcp($this->token, 'tools/list')->json('result.tools'))->keyBy('name');
        $hints = fn (string $tool): array => array_intersect_key($tools[$tool]['annotations'], ['readOnlyHint' => 0, 'destructiveHint' => 0, 'idempotentHint' => 0, 'openWorldHint' => 0]);

        foreach (['project' => 'name', 'environment' => 'name', 'server' => 'name', 'hostname' => 'fqdn'] as $kind => $required) {
            $this->assertSame(['destructiveHint' => false, 'openWorldHint' => false], $hints("create_{$kind}"));
            $this->assertSame(['destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false], $hints("update_{$kind}"));
            $this->assertContains($required, $tools["create_{$kind}"]['inputSchema']['required']);
            $this->assertEqualsCanonicalizing(['id', 'version'], $tools["update_{$kind}"]['inputSchema']['required']);
        }

        $this->assertEqualsCanonicalizing(['project_id', 'name'], $tools['create_environment']['inputSchema']['required']);
        $this->assertSame(['destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false], $hints('link_server'));
        $this->assertSame(['destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false], $hints('unlink_server'));
        $this->assertNotContains('dns', $tools['link_server']['inputSchema']['properties']['role']['enum']);
    }

    public function test_the_defaults_of_the_forms_and_records_that_are_gone(): void
    {
        $project = $this->callToolSuccessfully($this->token, 'create_project', ['name' => 'Shop'])['project'];
        $environment = $this->callToolSuccessfully($this->token, 'create_environment', ['project_id' => $project['id'], 'name' => 'Live'])['environment'];
        $this->assertSame(['product', 'active', 'production'], [$project['type'], $project['status'], $environment['kind']]);

        $this->assertSame('Geen project heeft id 999. search_inventory vindt de id\'s.', $this->callToolError($this->token, 'update_project', ['id' => 999, 'version' => 'x']));
        $this->assertSame('Geen omgeving heeft id 999. search_inventory vindt ze, bij de omgevingen van een project.', $this->callToolError($this->token, 'update_environment', ['id' => 999, 'version' => 'x']));
        $this->assertSame('Geen omgeving heeft id 999. search_inventory vindt ze, bij de omgevingen van een project.', $this->callToolError($this->token, 'unlink_server', ['environment_id' => 999, 'server_id' => Server::factory()->create()->id]));
    }

    public function test_a_slug_made_from_a_long_or_empty_name_is_refused_before_it_is_stored(): void
    {
        $this->assertStringContainsString('slug', $this->callToolError($this->token, 'create_project', ['name' => str_repeat('щ', 255)]));
        $this->assertStringContainsString('slug', $this->callToolError($this->token, 'create_project', ['name' => '!!!']));
        $this->callToolSuccessfully($this->token, 'create_project', ['name' => '!!!', 'slug' => 'bangs']);
        $this->assertSame(1, Project::query()->count());
    }

    public function test_a_deploy_hook_with_its_token_never_reaches_an_agent(): void
    {
        $environment = Environment::factory()->create(['deploy_method' => 'curl https://forge.example.com/deploy?token=Xr4k9QzT2mPv7LwB8nYc3HdF6jKs1AeG', 'path' => '/var/www/shop']);

        $found = $this->callToolSuccessfully($this->token, 'search_inventory', ['type' => 'projects']);

        $this->assertSame(['[tekst verborgen]', '/var/www/shop'], [$found['projects'][0]['environments'][0]['deploy_method'], $found['projects'][0]['environments'][0]['path']]);
        $this->assertStringNotContainsString('Xr4k9Q', json_encode($found));
        $this->assertSame($environment->id, $found['projects'][0]['environments'][0]['id']);
    }
}
