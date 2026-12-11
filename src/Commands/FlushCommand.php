<?php

namespace Acc\Agent\Commands;

use Acc\Agent\Agent;
use Illuminate\Console\Command;

class FlushCommand extends Command
{
    protected $signature = 'acc:flush {--no-heartbeat : Send only the waiting events}';

    protected $description = 'Send waiting events and a heartbeat to ACC';

    public function handle(Agent $agent): int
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

        return self::SUCCESS;
    }
}
