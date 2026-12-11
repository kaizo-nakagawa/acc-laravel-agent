<?php

namespace Acc\Agent\Commands;

use Illuminate\Console\Command;

class InstallCommand extends Command
{
    protected $signature = 'acc:install';

    protected $description = 'Publish the ACC agent config and show the remaining setup steps';

    public function handle(): int
    {
        $this->callSilently('vendor:publish', ['--tag' => 'acc-config']);
        $this->components->info('Published config/acc.php.');

        $this->components->bulletList([
            'Add to .env: ACC_ENDPOINT=https://acc.example.co.id and ACC_TOKEN=acc_… (from the application page in ACC).',
            'Optionally set ACC_RELEASE to the deployed commit SHA or tag.',
            'Make sure the scheduler runs (php artisan schedule:work, or cron with schedule:run): acc:flush runs every minute and acc:sync-config every 30 seconds.',
            'Run php artisan acc:test to check the connection.',
        ]);

        return self::SUCCESS;
    }
}
