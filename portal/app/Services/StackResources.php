<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Setting;
use Illuminate\Support\Facades\Validator;

class StackResources
{
    public function policy(): array
    {
        return Setting::current()['coolify']['resourcePolicy'] ?? ['memoryMiB' => 8192, 'cpus' => 4, 'pids' => 1024];
    }

    public function validate(array $input, ?array $maximum = null): array
    {
        $max = $maximum ?? $this->policy();
        $data = Validator::make($input, ['memoryMiB' => 'required|integer|min:128|max:'.min(65536, $max['memoryMiB']),
            'cpus' => 'required|numeric|min:0.1|max:'.min(32, $max['cpus']), 'pids' => 'required|integer|min:32|max:'.min(4096, $max['pids'])])->validate();
        abort_unless(is_finite((float) $data['cpus']), 422);

        return ['memoryMiB' => (int) $data['memoryMiB'], 'cpus' => (float) $data['cpus'], 'pids' => (int) $data['pids']];
    }

    public function native(Application $app): array
    {
        if (empty($app->provider_data['resources']) || $app->provider_data['buildPack'] !== 'dockerfile') {
            return [];
        }
        $limits = $this->validate($app->provider_data['resources']);

        return ['limits_memory' => $limits['memoryMiB'].'m', 'limits_memory_swap' => $limits['memoryMiB'].'m',
            'limits_cpus' => (string) $limits['cpus'], 'custom_docker_run_options' => '--pids-limit='.$limits['pids']];
    }

    public function environment(Application $app): array
    {
        $data = ['OLYMPRA_PORT' => (string) $app->port, 'OLYMPRA_CONTAINER_PORT' => (string) $app->container_port];
        if (! empty($app->provider_data['resources'])) {
            $limits = $this->validate($app->provider_data['resources']);
            $parts = app(StackCatalog::class)->allocations($app->provider_data['catalog'] ?? null, $app->provider_data['databaseMode'] ?? 'none', $limits);
            foreach ($parts as $service => $values) {
                foreach ($values as $key => $value) {
                    $data['OLYMPRA_'.strtoupper($service).'_'.strtoupper($key)] = (string) $value;
                }
            }
        }

        return $data;
    }
}
