<?php

namespace App\Console\Commands;

use App\Services\License\LicenseService;
use Illuminate\Console\Command;

class LicenseCheck extends Command
{
    protected $signature = 'xpos:license {--refresh : Contact the license server now} {--forget : Delete the local license cache}';

    protected $description = 'Show / refresh the license status of this installation';

    public function handle(LicenseService $license): int
    {
        if ($this->option('forget')) {
            $license->forgetCache();
            $this->info('License cache removed.');
        }

        $state = $license->state((bool) $this->option('refresh'));

        $this->table(['Field', 'Value'], collect([
            'valid' => $state['valid'] ? 'yes' : 'NO',
            'code' => $state['code'],
            'message' => $state['message'],
            'domain' => $license->domain(),
            'instance' => $license->instanceId(),
        ] + collect($state['payload'] ?? [])->map(fn ($v) => is_array($v) ? json_encode($v) : (string) $v)->all())
            ->map(fn ($v, $k) => [$k, $v])->values()->all());

        return $state['valid'] ? self::SUCCESS : self::FAILURE;
    }
}
