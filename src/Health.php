<?php

namespace Acc\Agent;

use Illuminate\Contracts\Foundation\Application;
use Throwable;

/**
 * Checks the services the application depends on, for the heartbeat.
 */
class Health
{
    public function __construct(private readonly Application $app) {}

    public function report(): array
    {
        return [
            'php' => PHP_VERSION,
            'laravel' => $this->app->version(),
            'checks' => array_filter([
                'database' => $this->check(fn () => $this->app->make('db')->connection()->getPdo()),
                'cache' => $this->check(function () {
                    $cache = $this->app->make('cache')->store();
                    $cache->put('acc:health', 1, 60);
                    if ($cache->get('acc:health') !== 1) {
                        throw new \RuntimeException('read back a different value');
                    }
                }),
                'queue_size' => $this->queueSize(),
                'disk_free_percent' => $this->diskFree(),
            ], fn ($v) => $v !== null),
        ];
    }

    private function check(callable $probe): string
    {
        try {
            $probe();

            return 'ok';
        } catch (Throwable $e) {
            return 'error: '.mb_substr($e->getMessage(), 0, 200);
        }
    }

    private function queueSize(): ?int
    {
        try {
            $connection = $this->app->make('queue')->connection();

            return $connection instanceof \Illuminate\Queue\SyncQueue ? null : $connection->size();
        } catch (Throwable) {
            return null;
        }
    }

    private function diskFree(): ?float
    {
        $path = $this->app->storagePath();
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);

        return $total && $free !== false ? round($free / $total * 100, 1) : null;
    }
}
