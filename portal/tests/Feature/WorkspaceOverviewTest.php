<?php

namespace Tests\Feature;

use App\Http\Middleware\RefreshIdentity;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\ManagedServer;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkspaceOverviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_overview_requires_authentication(): void
    {
        $this->getJson('/api/overview')->assertUnauthorized();
    }

    public function test_overview_shows_applications_on_assigned_servers_without_leaking_unassigned_servers(): void
    {
        Setting::saveCurrent(Setting::current());
        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@example.test', 'subject' => 'authentik:viewer', 'role' => 'viewer', 'groups' => ['team-a'], 'password' => 'long-test-password']);
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'subject' => 'authentik:other', 'role' => 'operator', 'password' => 'long-test-password']);
        $visible = ManagedServer::create(['name' => 'Visible', 'host' => 'visible.test', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => ['team-a'], 'subjects' => [], 'snapshot' => ['containers' => [['name' => 'one']]]]);
        $hidden = ManagedServer::create(['name' => 'Hidden', 'host' => 'hidden.test', 'port' => 22, 'ssh_user' => 'olympra-apps', 'groups' => ['team-b'], 'subjects' => []]);
        $own = Application::create(['server_id' => $visible->id, 'user_id' => $viewer->id, 'slug' => 'own', 'project' => 1, 'port' => 20080, 'container_port' => 8080, 'webhook_secret_hash' => 'private-webhook']);
        $foreign = Application::create(['server_id' => $visible->id, 'user_id' => $other->id, 'slug' => 'foreign', 'project' => 2, 'port' => 20081, 'container_port' => 8080]);
        foreach ([[$visible, $own, 'deploy'], [$visible, $foreign, 'deploy'], [$visible, null, 'inventory'], [$hidden, null, 'inventory']] as [$server,$app,$action]) {
            Deployment::create(['server_id' => $server->id, 'application_id' => $app?->id, 'user_id' => $other->id, 'action' => $action, 'state' => 'queued']);
        }
        $this->withoutMiddleware(RefreshIdentity::class)->actingAs($viewer)->getJson('/api/overview')
            ->assertOk()->assertJsonPath('counts.servers', 1)->assertJsonPath('counts.containers', 1)->assertJsonPath('counts.applications', 2)->assertJsonPath('counts.activeJobs', 3)
            ->assertJsonCount(3, 'jobs')->assertJsonPath('servers.0.id', $visible->id)->assertJsonPath('applications.0.id', $own->id)
            ->assertDontSee('private-webhook')->assertDontSee('hidden.test');
        $viewer->update(['role' => 'admin']);
        $this->getJson('/api/overview')->assertOk()->assertJsonPath('counts.servers', 2)->assertJsonPath('counts.applications', 2)->assertJsonPath('counts.activeJobs', 4);
    }
}
