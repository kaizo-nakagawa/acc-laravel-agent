<?php

namespace Acc\Agent\Tests;

use Acc\Agent\AgentServiceProvider;
use Illuminate\Support\Facades\File;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected string $spool;

    protected function getPackageProviders($app): array
    {
        return [AgentServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->spool = sys_get_temp_dir().'/acc-agent-test-'.getmypid().'-'.bin2hex(random_bytes(4));

        $app['config']->set('acc.endpoint', 'https://acc.test');
        $app['config']->set('acc.token', 'acc_test');
        $app['config']->set('acc.release', 'abc123');
        $app['config']->set('acc.spool_path', $this->spool);
        $app['config']->set('acc.send_errors_immediately', false);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->spool);

        parent::tearDown();
    }

    /**
     * @return list<array>
     */
    protected function spooled(): array
    {
        $lines = [];
        foreach (glob($this->spool.'/*') ?: [] as $file) {
            if (str_ends_with($file, '.lock')) {
                continue;
            }
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $lines[] = json_decode($line, true);
            }
        }

        return $lines;
    }
}
