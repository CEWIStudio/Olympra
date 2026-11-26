<?php

namespace Tests\Feature;

use App\Services\GitHubRepository;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class GitHubRepositoryTest extends TestCase
{
    public function test_it_reads_the_pinned_build_file_and_registers_a_read_only_deploy_key(): void
    {
        $url = 'https://api.github.com/repos/CEWIStudio/AgentOS';
        $sha = str_repeat('a', 40);
        Http::preventStrayRequests();
        Http::fake([
            $url => Http::response(['id' => 100, 'full_name' => 'CEWIStudio/AgentOS']),
            $url.'/commits/main' => Http::response(['sha' => $sha]),
            $url.'/contents/Site/Dockerfile?ref='.$sha => Http::response([
                'type' => 'file', 'encoding' => 'base64', 'content' => base64_encode('FROM python:3.12'),
            ]),
            $url.'/keys' => Http::response(['id' => 123], 201),
        ]);
        $repository = new GitHubRepository('CEWIStudio/AgentOS', 'fixture-token');

        $this->assertSame($sha, $repository->commit(100, 'main'));
        $this->assertSame('FROM python:3.12', $repository->file(100, 'Site/Dockerfile', $sha));
        $this->assertSame(123, $repository->createDeployKey(100, 'Olympra fixture', 'ssh-ed25519 fixture'));
        Http::assertSent(fn (Request $request) => $request->url() === $url.'/keys'
            && $request->method() === 'POST' && $request['read_only'] === true);
    }

    public function test_pinned_archive_download_does_not_forward_the_repository_token(): void
    {
        $api = 'https://api.github.com/repos/CEWIStudio/AgentOS';
        $sha = str_repeat('a', 40);
        $download = 'https://codeload.github.com/CEWIStudio/AgentOS/legacy.tar.gz/'.$sha.'?token=temporary';
        $expected = gzencode('source fixture');
        Http::preventStrayRequests();
        Http::fake([
            $api => Http::response(['id' => 100, 'full_name' => 'CEWIStudio/AgentOS']),
            $api.'/tarball/'.$sha => Http::response('', 302, ['Location' => $download]),
            $download => Http::response($expected),
        ]);

        $this->assertSame($expected, (new GitHubRepository('CEWIStudio/AgentOS', 'fixture-token'))->archive(100, $sha));
        Http::assertSent(fn (Request $request) => $request->url() === $download && ! $request->hasHeader('Authorization'));
    }

    public function test_archive_rejects_redirects_to_another_host(): void
    {
        $api = 'https://api.github.com/repos/CEWIStudio/AgentOS';
        $sha = str_repeat('a', 40);
        Http::preventStrayRequests();
        Http::fake([
            $api => Http::response(['id' => 100, 'full_name' => 'CEWIStudio/AgentOS']),
            $api.'/tarball/'.$sha => Http::response('', 302, ['Location' => 'https://codeload.github.com.example.test/archive']),
        ]);

        try {
            (new GitHubRepository('CEWIStudio/AgentOS', 'fixture-token'))->archive(100, $sha);
            $this->fail('Onvertrouwde archieflocatie werd geaccepteerd.');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame(422, $error->getStatusCode());
        }
        Http::assertSentCount(2);
    }
}
