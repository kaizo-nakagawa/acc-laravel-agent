<?php

namespace Acc\Agent;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

class Agent
{
    /**
     * Upper bounds in milliseconds of the route duration histogram. The last
     * bucket counts slower requests. ACC expects exactly these buckets.
     */
    public const DURATION_BUCKETS = [10, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10000];

    private const MAX_FRAMES = 50;

    private const BATCH_SIZE = 500;

    private bool $capturedError = false;

    public function __construct(
        private readonly Application $app,
        private readonly Spool $spool,
        private readonly Scrubber $scrubber,
        private readonly Transport $transport,
        private readonly array $config,
    ) {}

    public function enabled(): bool
    {
        return (bool) $this->config['enabled'] && ! empty($this->config['endpoint']) && ! empty($this->config['token']);
    }

    /**
     * Records an exception. Called from the exception handler for every
     * exception the application reports.
     */
    public function captureException(Throwable $e, string $level = 'error'): void
    {
        if (! $this->enabled() || ! $this->config['record']['errors']) {
            return;
        }

        try {
            $this->record('error', [
                'level' => $level,
                'exception' => [
                    'class' => $e::class,
                    'message' => Str::limit($e->getMessage(), 5000, ''),
                    'file' => $this->relativePath($e->getFile()),
                    'line' => $e->getLine(),
                    'trace' => $this->frames($e),
                ],
                'request' => $this->requestInfo(),
                'user' => $this->currentUser(),
                'runtime' => ['php' => PHP_VERSION, 'laravel' => $this->app->version()],
            ]);
            $this->capturedError = true;
        } catch (Throwable) {
            // Reporting must never break the application.
        }
    }

    /**
     * Records something a user did, such as `order.paid`.
     */
    public function activity(string $event, array $properties = [], mixed $user = null): void
    {
        if (! $this->enabled()) {
            return;
        }

        try {
            $request = $this->currentRequest();
            $this->record('activity', [
                'event' => $event,
                'user' => $user !== null ? $this->describeUser($user) : $this->currentUser(),
                'ip' => $request?->ip(),
                'properties' => $this->scrubber->scrub($properties),
            ]);
        } catch (Throwable) {
        }
    }

    /**
     * Notes one finished request. Hits are added up per route and hour when
     * acc:flush runs.
     */
    public function recordRoute(string $method, string $route, int $status, float $durationMs): void
    {
        if (! $this->enabled() || ! $this->config['record']['routes']) {
            return;
        }

        $this->spool->append(Spool::ROUTES, [
            'type' => 'route_hit',
            'm' => $method,
            'r' => $route,
            's' => $status,
            'd' => round($durationMs, 2),
            'h' => gmdate('Y-m-d\TH:00:00\Z'),
        ]);
    }

    /**
     * Whether this request recorded an error that should go out right away.
     */
    public function shouldSendNow(): bool
    {
        return $this->capturedError && $this->config['send_errors_immediately'];
    }

    /**
     * Sends everything waiting in the spool, plus a heartbeat when asked.
     * Returns how many events ACC accepted, or null when another flush is
     * already running.
     */
    public function flush(bool $heartbeat = false): ?int
    {
        if (! $this->enabled()) {
            return 0;
        }

        $accepted = null;
        $this->spool->exclusively(function () use ($heartbeat, &$accepted) {
            $accepted = $this->send($heartbeat);
        });
        $this->capturedError = false;

        return $accepted;
    }

    private function send(bool $heartbeat): int
    {
        $files = $this->spool->claim();
        $events = [];
        $hits = [];
        foreach ($files as $file) {
            foreach ($this->spool->read($file) as $line) {
                if (($line['type'] ?? null) === 'route_hit') {
                    $hits[] = $line;
                } else {
                    $events[] = $line;
                }
            }
        }
        array_push($events, ...$this->aggregateRoutes($hits));
        if ($heartbeat) {
            $events[] = $this->envelope('heartbeat', (new Health($this->app))->report());
        }

        $accepted = 0;
        $unsent = [];
        foreach (array_chunk($events, self::BATCH_SIZE) as $batch) {
            if ($unsent !== []) {
                array_push($unsent, ...array_filter($batch, fn ($e) => $e['type'] !== 'heartbeat'));

                continue;
            }

            $result = $this->transport->send($batch);
            if ($result === null) {
                array_push($unsent, ...array_filter($batch, fn ($e) => $e['type'] !== 'heartbeat'));
            } else {
                $accepted += $result;
            }
        }

        // Write what's left back before deleting the claimed files, so a crash
        // in between sends events twice rather than losing them.
        $this->spool->requeue($unsent);
        foreach ($files as $file) {
            @unlink($file);
        }

        return $accepted;
    }

    /**
     * @param  list<array>  $hits
     * @return list<array>
     */
    private function aggregateRoutes(array $hits): array
    {
        $routes = [];
        foreach ($hits as $hit) {
            $key = $hit['m'].' '.$hit['r'].' '.$hit['h'];
            $route = $routes[$key] ??= [
                'method' => $hit['m'],
                'route' => $hit['r'],
                'hour' => $hit['h'],
                'hits' => 0,
                'errors_5xx' => 0,
                'duration_sum_ms' => 0.0,
                'duration_max_ms' => 0.0,
                'buckets' => array_fill(0, count(self::DURATION_BUCKETS) + 1, 0),
            ];

            $route['hits']++;
            $route['errors_5xx'] += $hit['s'] >= 500 ? 1 : 0;
            $route['duration_sum_ms'] += $hit['d'];
            $route['duration_max_ms'] = max($route['duration_max_ms'], $hit['d']);
            $route['buckets'][$this->bucket($hit['d'])]++;
            $routes[$key] = $route;
        }

        return array_values(array_map(function (array $route) {
            $hour = $route['hour'];
            unset($route['hour']);

            return ['ts' => $hour] + $this->envelope('route_agg', $route);
        }, $routes));
    }

    private function bucket(float $ms): int
    {
        foreach (self::DURATION_BUCKETS as $i => $bound) {
            if ($ms <= $bound) {
                return $i;
            }
        }

        return count(self::DURATION_BUCKETS);
    }

    private function record(string $type, array $fields): void
    {
        $this->spool->append(Spool::EVENTS, $this->envelope($type, $fields));
    }

    private function envelope(string $type, array $fields): array
    {
        return [
            'type' => $type,
            'uuid' => (string) Str::uuid(),
            'ts' => now()->utc()->format('Y-m-d\TH:i:s.uP'),
            'release' => $this->config['release'] ? (string) $this->config['release'] : null,
        ] + $fields;
    }

    private function frames(Throwable $e): array
    {
        $frames = [];
        foreach (array_slice($e->getTrace(), 0, self::MAX_FRAMES) as $frame) {
            $file = isset($frame['file']) ? $this->relativePath($frame['file']) : null;
            $frames[] = array_filter([
                'file' => $file,
                'line' => $frame['line'] ?? null,
                'function' => $frame['function'] ?? null,
                'class' => $frame['class'] ?? null,
                'in_app' => $file !== null && ! str_starts_with($file, 'vendor/'),
            ], fn ($v) => $v !== null);
        }

        return $frames;
    }

    private function relativePath(string $file): string
    {
        $base = rtrim($this->app->basePath(), '/').'/';

        return str_starts_with($file, $base) ? substr($file, strlen($base)) : $file;
    }

    private function currentRequest(): ?Request
    {
        // Queue workers and commands carry a placeholder request, not a real one.
        $console = $this->app->runningInConsole() && ! $this->app->runningUnitTests();
        if ($console || ! $this->app->bound('request')) {
            return null;
        }

        return $this->app->make('request');
    }

    private function requestInfo(): ?array
    {
        $request = $this->currentRequest();
        if ($request === null) {
            return null;
        }

        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[$name] = $this->scrubber->sensitive($name) ? Scrubber::FILTERED : Str::limit(implode(', ', $values), 500);
        }

        return [
            'method' => $request->getMethod(),
            'url' => $this->scrubber->url($request->fullUrl()),
            'route' => $this->routeName($request),
            'headers' => $headers,
            'input' => $this->scrubber->scrub($request->except(array_keys($request->allFiles()))),
            'ip' => $request->ip(),
        ];
    }

    public function routeName(Request $request): ?string
    {
        $route = $request->route();
        if ($route === null || is_string($route)) {
            return null;
        }

        return $route->getName() ?? '/'.ltrim($route->uri(), '/');
    }

    private function currentUser(): ?array
    {
        try {
            if (! $this->app->bound('auth')) {
                return null;
            }
            $guard = $this->app->make('auth')->guard();
            if (method_exists($guard, 'hasUser') && ! $guard->hasUser()) {
                return null;
            }
            $user = $guard->user();
        } catch (Throwable) {
            return null;
        }

        return $user ? $this->describeUser($user) : null;
    }

    private function describeUser(mixed $user): array
    {
        if (is_scalar($user)) {
            return ['id' => (string) $user];
        }

        $id = method_exists($user, 'getAuthIdentifier') ? $user->getAuthIdentifier() : ($user->id ?? null);
        $name = data_get($user, $this->config['user_name_attribute']);

        return array_filter([
            'id' => $id !== null ? (string) $id : null,
            'name' => is_scalar($name) ? (string) $name : null,
        ], fn ($v) => $v !== null);
    }
}
