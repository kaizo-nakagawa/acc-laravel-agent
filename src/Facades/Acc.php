<?php

namespace Acc\Agent\Facades;

use Acc\Agent\Agent;
use Illuminate\Support\Facades\Facade;

/**
 * @method static void activity(string $event, array $properties = [], mixed $user = null)
 * @method static void captureException(\Throwable $e, string $level = 'error')
 * @method static int|null flush(bool $heartbeat = false)
 *
 * @see Agent
 */
class Acc extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Agent::class;
    }
}
