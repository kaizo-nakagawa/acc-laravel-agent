<?php

namespace Acc\Agent\Commands;

use Acc\Agent\Agent;
use Illuminate\Console\Command;
use RuntimeException;

class TestCommand extends Command
{
    protected $signature = 'acc:test';

    protected $description = 'Send a test error and activity to ACC';

    public function handle(Agent $agent): int
    {
        if (! $agent->enabled()) {
            $this->components->error('Set ACC_ENDPOINT and ACC_TOKEN in .env first.');

            return self::FAILURE;
        }

        $agent->captureException(new RuntimeException('ACC agent test error from '.config('app.name')), 'info');
        $agent->activity('acc.test', ['sent_by' => 'acc:test']);

        $accepted = $agent->flush(heartbeat: true);
        if (! $accepted) {
            $this->components->error('ACC accepted nothing. Check the endpoint, the token, and the log.');

            return self::FAILURE;
        }

        $this->components->info("ACC accepted {$accepted} events. Look for the test error on the application's Errors tab.");

        return self::SUCCESS;
    }
}
