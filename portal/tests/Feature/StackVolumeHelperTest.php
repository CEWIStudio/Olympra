<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class StackVolumeHelperTest extends TestCase
{
    public function test_real_archive_transfer_preserves_data_and_rejects_traversal_checksums_and_overwrites(): void
    {
        $process = new Process([getenv('OLYMPRA_TEST_PYTHON') ?: 'python', base_path('tests/Fixtures/stack-volume-probe.py'), resource_path('provisioning/stack-volumes.py')]);
        $process->setTimeout(30)->run();
        $this->assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput());
        $this->assertStringContainsString('Ran 5 tests', $process->getErrorOutput());
    }
}
