<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Setting;
use App\Models\User;
use App\Services\PlaybookPublisher;
use App\Services\PlaybookSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PlaybookPublicationTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'ephemeral-write-token-fixture';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Setting::saveCurrent([...Setting::current(), 'gitlabUrl' => 'https://gitlab.example.test',
            'ansible' => [...PlaybookSource::defaults(), 'source' => 'gitlab', 'projectId' => 42, 'ref' => 'main', 'token' => 'persistent-read-token-fixture']]);
    }

    private function actor(string $role = 'admin'): User
    {
        return User::factory()->create(['subject' => 'local:'.Str::uuid(), 'role' => $role, 'managed_locally' => true, 'local_login_enabled' => true]);
    }

    private function fakeGitlab(bool $empty = false, array $existing = [], string $head = '', int $commitStatus = 201): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $head = $head ?: str_repeat('a', 40);
        Http::fake(function (Request $request) use ($empty, $existing, $head, $commitStatus) {
            $this->assertTrue($request->hasHeader('PRIVATE-TOKEN', self::TOKEN));
            $this->assertStringStartsWith('https://gitlab.example.test/api/v4/projects/42', $request->url());
            if ($request->method() === 'POST') {
                return Http::response(['id' => str_repeat('b', 40), 'message' => self::TOKEN], $commitStatus);
            }
            if ($request->method() === 'HEAD') {
                $this->assertSame($head, $request['ref']);
                $path = rawurldecode(explode('/repository/files/', parse_url($request->url(), PHP_URL_PATH))[1]);

                return array_key_exists($path, $existing)
                    ? Http::response('', 200, ['X-Gitlab-Content-Sha256' => hash('sha256', $existing[$path])])
                    : Http::response('', 404);
            }
            if (str_contains($request->url(), '/repository/branches/')) {
                return Http::response(['commit' => ['id' => $head]]);
            }

            return Http::response(['id' => 42, 'path_with_namespace' => 'ict/ansible', 'empty_repo' => $empty]);
        });
    }

    private function preview(): array
    {
        return $this->postJson('/api/ansible/publish/preview', ['writeToken' => self::TOKEN])->assertOk()->json();
    }

    private function publish(array $plan): TestResponse
    {
        return $this->postJson('/api/ansible/publish', ['writeToken' => self::TOKEN, 'digest' => $plan['digest'], 'confirm' => true]);
    }

    public function test_only_super_users_can_publish_and_confirmation_is_required(): void
    {
        $this->postJson('/api/ansible/publish/preview', ['writeToken' => self::TOKEN])->assertUnauthorized();
        $this->postJson('/api/ansible/publish', ['writeToken' => self::TOKEN])->assertUnauthorized();
        foreach (['operator', 'viewer'] as $role) {
            $this->actingAs($this->actor($role));
            $this->postJson('/api/ansible/publish/preview', ['writeToken' => self::TOKEN])->assertForbidden();
            $this->publish(['digest' => str_repeat('a', 64)])->assertForbidden();
        }
        $this->actingAs($this->actor());
        $this->postJson('/api/ansible/publish/preview', [])->assertUnprocessable();
        $this->postJson('/api/ansible/publish/preview', ['writeToken' => "bad\r\ntoken"])->assertUnprocessable();
        $this->postJson('/api/ansible/publish', ['writeToken' => self::TOKEN, 'digest' => str_repeat('a', 64)])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_empty_project_is_initialized_with_one_create_only_commit_and_no_stored_write_token(): void
    {
        $this->actingAs($this->actor());
        $this->fakeGitlab(empty: true);
        $plan = $this->preview();
        $this->assertTrue($plan['empty']);
        $this->assertCount(16, $plan['files']);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
        $response = $this->publish($plan)->assertOk()->assertJsonPath('created', 16)->assertJsonPath('commit', str_repeat('b', 40));
        $files = app(PlaybookPublisher::class)->files();
        Http::assertSent(function (Request $request) use ($files): bool {
            if ($request->method() !== 'POST') {
                return false;
            }
            $this->assertSame('main', $request['branch']);
            $this->assertStringContainsString('[skip ci]', $request['commit_message']);
            $this->assertArrayNotHasKey('force', $request->data());
            foreach ($request['actions'] as $action) {
                $this->assertSame('create', $action['action']);
                $this->assertSame($files[$action['file_path']], base64_decode($action['content'], true));
            }

            return true;
        });
        $this->assertSame('persistent-read-token-fixture', Setting::current()['ansible']['token']);
        $this->assertStringNotContainsString(self::TOKEN, $response->getContent());
        $this->assertStringNotContainsString(self::TOKEN, json_encode(Setting::current()));
        $this->assertStringNotContainsString(self::TOKEN, AuditEvent::all()->toJson());
        $this->assertDatabaseHas('audit_events', ['action' => 'ansible.playbooks.published']);
    }

    public function test_identical_files_are_skipped_and_repeating_publication_is_a_no_op(): void
    {
        $this->actingAs($this->actor());
        $this->fakeGitlab(existing: app(PlaybookPublisher::class)->files());
        $plan = $this->preview();
        $this->assertSame(['same'], array_values(array_unique(array_column($plan['files'], 'state'))));
        $this->publish($plan)->assertOk()->assertJsonPath('created', 0);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    public function test_a_conflict_blocks_the_entire_publication(): void
    {
        $this->actingAs($this->actor());
        $this->fakeGitlab(existing: ['managed-access.yml' => 'our custom playbook']);
        $plan = $this->preview();
        $this->assertFalse($plan['canPublish']);
        $this->publish($plan)->assertConflict();
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    public function test_a_changed_branch_invalidates_the_preview(): void
    {
        $this->actingAs($this->actor());
        $this->fakeGitlab();
        $plan = $this->preview();
        $this->fakeGitlab(head: str_repeat('c', 40));
        $this->publish($plan)->assertConflict();
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    public function test_partial_existing_files_only_create_missing_paths(): void
    {
        $this->actingAs($this->actor());
        $this->fakeGitlab(existing: ['managed-access.yml' => app(PlaybookPublisher::class)->files()['managed-access.yml']]);
        $this->publish($this->preview())->assertOk()->assertJsonPath('created', 15);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && ! in_array('managed-access.yml', array_column($request['actions'], 'file_path'), true));
    }

    public function test_rejected_commits_are_not_retried_and_do_not_leak_provider_responses(): void
    {
        $this->actingAs($this->actor());
        $this->fakeGitlab(empty: true, commitStatus: 403);
        $response = $this->publish($this->preview())->assertStatus(502);
        $this->assertStringNotContainsString(self::TOKEN, $response->getContent());
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
        $this->assertDatabaseMissing('audit_events', ['action' => 'ansible.playbooks.published']);
    }

    public function test_missing_branch_and_redirect_are_not_treated_as_empty_repository(): void
    {
        $this->actingAs($this->actor());
        Http::fake(['*/repository/branches/*' => Http::response([], 404), '*' => Http::response(['id' => 42, 'empty_repo' => false])]);
        $this->postJson('/api/ansible/publish/preview', ['writeToken' => self::TOKEN])->assertUnprocessable();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://other.example.test'])]);
        $this->postJson('/api/ansible/publish/preview', ['writeToken' => self::TOKEN])->assertStatus(502);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'other.example.test') || $request->method() === 'POST');
    }

    public function test_bundled_mode_custom_paths_and_missing_local_files_fail_before_network_access(): void
    {
        $this->actingAs($this->actor());
        $settings = Setting::current();
        Setting::saveCurrent([...$settings, 'ansible' => [...$settings['ansible'], 'source' => 'bundled']]);
        $this->postJson('/api/ansible/publish/preview', ['writeToken' => self::TOKEN])->assertUnprocessable();
        Setting::saveCurrent([...$settings, 'ansible' => [...$settings['ansible'], 'accessPlaybook' => 'custom.yml']]);
        $this->postJson('/api/ansible/publish/preview', ['writeToken' => self::TOKEN])->assertUnprocessable();
        Setting::saveCurrent($settings);
        config(['olympra.ansible_directory' => sys_get_temp_dir().'/olympra-does-not-exist-'.Str::uuid()]);
        $this->postJson('/api/ansible/publish/preview', ['writeToken' => self::TOKEN])->assertStatus(503);
        Http::assertNothingSent();
    }
}
