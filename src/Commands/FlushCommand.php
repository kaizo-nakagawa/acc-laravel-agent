<?php

namespace Acc\Agent\Commands;

use Acc\Agent\Agent;
use Acc\Agent\Transport;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository;
use Throwable;

class FlushCommand extends Command
{
    protected $signature = 'acc:flush {--no-heartbeat : Send only the waiting events}';

    protected $description = 'Send waiting events, a heartbeat, and refresh the config from ACC';

    public function handle(Agent $agent, Transport $transport, Repository $cache): int
    {
        if (! $agent->enabled()) {
            $this->components->warn('ACC agent is off: set ACC_ENDPOINT and ACC_TOKEN.');

            return self::SUCCESS;
        }

        $accepted = $agent->flush(! $this->option('no-heartbeat'));
        if ($accepted === null) {
            $this->components->info('Another flush is running.');
        } else {
            $this->components->info("ACC accepted {$accepted} events.");
        }

        $this->refreshConfig($transport, $cache);

        return self::SUCCESS;
    }

    /**
     * Keeps ACC's config in the cache, so the application keeps the last known
     * settings while ACC is down.
     */
    private function refreshConfig(Transport $transport, Repository $cache): void
    {
        try {
            [$config, $etag] = $transport->config($cache->get('acc:config_etag'));
            if ($config !== null) {
                $cache->forever('acc:config', $config);
                $cache->forever('acc:config_etag', $etag);
            }
        } catch (Throwable $e) {
            $this->components->warn('Could not refresh the config: '.$e->getMessage());
        }
    }
}
