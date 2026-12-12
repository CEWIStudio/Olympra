<?php

namespace Tests\Feature;

use App\Http\Middleware\RefreshIdentity;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\User;
use App\Models\VmProvision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkspaceOverviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_overview_requires_authentication(): void
    {
        $this->getJson('/api/overview')->assertUnauthorized();
        $this->getJson('/api/overview/docker-counts')->assertUnauthorized();
    }

    public function test_active_tasks_include_vm_provisions_only_for_superusers(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $operator = User::factory()->create(['role' => 'operator']);
        foreach ([105 => ['running', 'ansible'], 106 => ['queued', 'queued'], 107 => ['succeeded', 'done'], 108 => ['failed', 'ansible']] as $vmid => [$state, $stage]) {
            VmProvision::create(['user_id' => $admin->id, 'cluster_key' => hash('sha256', 'test-cluster'),
                'vmid' => $vmid, 'plan' => ['name' => 'test-vm-'.$vmid], 'state' => $state, 'stage' => $stage]);
        }

        $this->withoutMiddleware(RefreshIdentity::class)->actingAs($admin)
            ->getJson('/api/overview')->assertOk()->assertJsonPath('counts.activeJobs', 2);
        $this->getJson('/api/overview?active=1')->assertOk()->assertJsonCount(2, 'provisions')
            ->assertJsonFragment(['vmid' => 105, 'stage' => 'ansible']);
        $this->actingAs($operator)->getJson('/api/overview')->assertOk()->assertJsonPath('counts.activeJobs', 0);
        $this->getJson('/api/overview?active=1')->assertOk()->assertJsonCount(0, 'provisions');
    }

    public function test_test_database_hosts_are_only_visible_to_superusers_and_cannot_host_stacks(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $operator = User::factory()->create(['role' => 'operator', 'groups' => ['test-team']]);
        $server = ManagedServer::create(['name' => 'Database Test', 'host' => '192.0.2.50', 'port' => 22,
            'ssh_user' => 'olympra-apps', 'database_host' => true, 'groups' => ['test-team'], 'subjects' => [$operator->subject],
            'coolify' => ['state' => 'ready', 'selfService' => true]]);

        $this->assertTrue($server->manageableBy($admin));
        $this->assertFalse($server->visibleTo($operator));
        $this->assertFalse($server->deployableBy($admin));
        $this->assertFalse($server->acceptsStacksFrom($admin));
    }

    public function test_overview_and_detail_agree_about_fresh_and_stale_hub_docker_without_leaking_extra_fields(): void
    {
        $this->freezeTime();
        Setting::saveCurrent([...Setting::current(), 'name' => 'DSEHub']);
        $admin = User::factory()->create(['subject' => 'local:test-admin', 'role' => 'admin']);
        $container = ['Names' => 'olympra-app', 'Image' => 'olympra', 'Status' => 'Up', 'Ports' => '', 'Command' => 'private-argument', 'Labels' => 'private-label'];
        $hub = ManagedServer::create(['name' => 'Olympra-hub', 'host' => 'host.docker.internal', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => [], 'subjects' => [],
            'snapshot' => ['observedAt' => now()->toIso8601String(), 'containers' => [$container, $container], 'systemDocker' => ['observedAt' => now()->toIso8601String(), 'containers' => [$container]]]]);
        $this->withoutMiddleware(RefreshIdentity::class)->actingAs($admin)->getJson('/api/overview')->assertOk()
            ->assertJsonPath('counts.containers', 1)->assertJsonPath('servers.0.containerCount', 1)
            ->assertJsonPath('servers.0.name', 'DSEHub-hub');
        $path = '/api/servers/'.$hub->id;
        $this->getJson($path)->assertOk()->assertJsonPath('containerCount', 1)->assertJsonPath('snapshot.systemDocker.stale', false)
            ->assertDontSee('private-argument')->assertDontSee('private-label');

        $hub->update(['snapshot' => [...$hub->snapshot, 'systemDocker' => [...$hub->snapshot['systemDocker'], 'observedAt' => now()->subMinutes(20)->toIso8601String()]]]);
        $this->getJson('/api/overview')->assertOk()->assertJsonPath('counts.containers', null)->assertJsonPath('counts.containerSourcesUnavailable', 1);
        $this->getJson($path)->assertOk()->assertJsonPath('containerCount', null)->assertJsonPath('snapshot.systemDocker.stale', true);
    }

    public function test_overview_shows_applications_on_assigned_servers_without_leaking_unassigned_servers(): void
    {
        Setting::saveCurrent(Setting::current());
        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@example.test', 'subject' => 'authentik:viewer', 'role' => 'viewer', 'groups' => ['team-a'], 'password' => 'long-test-password']);
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'subject' => 'authentik:other', 'role' => 'operator', 'password' => 'long-test-password']);
        $visible = ManagedServer::create(['name' => 'Visible', 'host' => 'visible.test', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => ['team-a'], 'subjects' => [], 'snapshot' => ['observedAt' => now()->toIso8601String(), 'containers' => [['Names' => 'one']]]]);
        $hidden = ManagedServer::create(['name' => 'Hidden', 'host' => 'hidden.test', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => ['team-b'], 'subjects' => []]);
        $own = Application::create(['server_id' => $visible->id, 'user_id' => $viewer->id, 'slug' => 'own', 'project' => 1, 'port' => 20080, 'container_port' => 8080, 'webhook_secret_hash' => 'private-webhook']);
        $foreign = Application::create(['server_id' => $visible->id, 'user_id' => $other->id, 'slug' => 'foreign', 'project' => 2, 'port' => 20081, 'container_port' => 8080]);
        foreach ([[$visible, $own, 'deploy'], [$visible, $foreign, 'deploy'], [$visible, null, 'inventory'], [$hidden, null, 'inventory']] as [$server,$app,$action]) {
            Deployment::create(['server_id' => $server->id, 'application_id' => $app?->id, 'user_id' => $other->id, 'action' => $action, 'state' => 'queued']);
        }
        $this->withoutMiddleware(RefreshIdentity::class)->actingAs($viewer)->getJson('/api/overview')
            ->assertOk()->assertJsonPath('counts.servers', 1)->assertJsonPath('counts.containers', 1)->assertJsonPath('counts.applications', 2)->assertJsonPath('counts.activeJobs', 3)
            ->assertJsonPath('counts.stacks', 0)->assertJsonPath('counts.jobs', 3)
            ->assertJsonCount(3, 'jobs')->assertJsonPath('servers.0.id', $visible->id)->assertJsonPath('applications.0.id', $own->id)
            ->assertDontSee('private-webhook')->assertDontSee('hidden.test');
        $this->getJson('/api/overview/docker-counts')->assertOk()->assertJsonCount(1, 'servers')
            ->assertJsonPath('servers.0.id', $visible->id)->assertJsonPath('counts.containers', 1);
        $this->getJson('/api/overview?summary=1')->assertOk()
            ->assertJsonPath('counts.activeJobs', 3)->assertJsonPath('jobs.0.server', 'Visible')
            ->assertJsonCount(1, 'servers')->assertJsonMissingPath('applications')
            ->assertJsonMissingPath('servers.0.containerCount')->assertDontSee('hidden.test');
        $this->travel(8)->minutes();
        $this->getJson('/api/overview/docker-counts')->assertOk()->assertJsonPath('servers.0.containerCount', null)
            ->assertJsonPath('counts.containerSourcesUnavailable', 1);
        $this->getJson('/api/servers/'.$visible->id)->assertOk()->assertJsonPath('snapshot.rootlessDockerStale', true)
            ->assertJsonPath('containerCount', null);
        $viewer->update(['role' => 'admin']);
        $this->getJson('/api/overview')->assertOk()->assertJsonPath('counts.servers', 2)->assertJsonPath('counts.applications', 2)->assertJsonPath('counts.activeJobs', 4);
    }
}
