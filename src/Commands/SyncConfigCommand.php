<?php

namespace Acc\Agent\Commands;

use Acc\Agent\Agent;
use Acc\Agent\RemoteConfig;
use Illuminate\Console\Command;
use Throwable;

class SyncConfigCommand extends Command
{
    protected $signature = 'acc:sync-config';

    protected $description = 'Download the maintenance and redirect settings from ACC when they changed';

    public function handle(Agent $agent, RemoteConfig $config): int
    {
        if (! $agent->enabled()) {
            return self::SUCCESS;
        }

        try {
            $changed = $config->refresh();
        } catch (Throwable $e) {
            $this->components->warn('Could not refresh the config, keeping the last one: '.$e->getMessage());

            return self::SUCCESS;
        }

        if ($changed) {
            $this->components->info('Config updated.');
        }

        return self::SUCCESS;
    }
}
