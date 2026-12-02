<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class StackSafetyTest extends TestCase
{
    public function test_shared_host_compose_accepts_private_volumes_and_rejects_cross_stack_escape_options(): void
    {
        $valid = ['services' => ['web' => ['image' => 'nginx:alpine', 'ports' => ['20080:80'], 'volumes' => ['data:/data']]], 'volumes' => ['data' => null]];
        $this->assertTrue($this->validate($valid));
        foreach ([['privileged' => true], ['network_mode' => 'host'], ['pid' => 'host'], ['volumes' => ['/var/run/docker.sock:/var/run/docker.sock']], ['volumes' => ['/srv/other-stack:/data']], ['ports' => ['20081:80']], ['container_name' => 'other-stack'], ['networks' => ['other-stack']], ['cap_add' => ['SYS_ADMIN']]] as $unsafe) {
            $document = $valid;
            $document['services']['web'] = [...$document['services']['web'], ...$unsafe];
            $this->assertFalse($this->validate($document));
        }
        $document = $valid;
        $document['volumes']['data'] = ['external' => true];
        $this->assertFalse($this->validate($document));
        $document = $valid;
        $document['volumes']['data'] = ['name' => 'other-stack-data'];
        $this->assertFalse($this->validate($document));
        $document = $valid;
        $document['include'] = 'https://example.test/compose.yml';
        $this->assertFalse($this->validate($document));
    }

    public function test_repository_subdirectory_and_private_network_preserve_stack_isolation(): void
    {
        $valid = [
            'services' => ['web' => [
                'build' => './Site',
                'networks' => ['private'],
                'cap_drop' => ['ALL'],
                'security_opt' => ['no-new-privileges:true'],
            ]],
            'networks' => ['private' => ['internal' => true]],
        ];
        $this->assertTrue($this->validate($valid));
        foreach ([
            ['build' => '../Site'],
            ['build' => 'https://example.test/source'],
            ['networks' => ['foreign']],
            ['security_opt' => ['seccomp=unconfined']],
        ] as $override) {
            $document = $valid;
            $document['services']['web'] = array_replace($valid['services']['web'], $override);
            $this->assertFalse($this->validate($document));
        }
        $valid['networks']['private'] = ['external' => true];
        $this->assertFalse($this->validate($valid));
    }

    public function test_optional_profiles_keep_the_same_shared_host_checks(): void
    {
        $compose = ['services' => [
            'web' => ['image' => 'nginx:alpine'],
            'worker' => ['image' => 'busybox:stable', 'profiles' => ['pilot']],
        ]];
        $this->assertTrue($this->validate($compose));

        $compose['services']['worker']['network_mode'] = 'host';
        $this->assertFalse($this->validate($compose));
    }

    private function validate(array $data): bool
    {
        $python = getenv('OLYMPRA_TEST_PYTHON') ?: 'python';
        $environment = PHP_OS_FAMILY === 'Windows' ? ['PYTHONPATH' => base_path('../.tools/ansible-validation')] : [];
        $process = new Process([$python, resource_path('provisioning/validate-stack.py'), '20080'], null, $environment);
        $process->setInput(json_encode($data))->setTimeout(15)->run();
        $result = json_decode($process->getOutput(), true);
        $this->assertIsArray($result, $process->getErrorOutput());

        return $process->isSuccessful() && ($result['ok'] ?? false);
    }
}
