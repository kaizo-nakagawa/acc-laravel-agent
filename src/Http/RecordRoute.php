<?php

namespace Acc\Agent\Http;

use Acc\Agent\Agent;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Notes each request's route, status, and duration once the response is sent.
 */
class RecordRoute
{
    public function __construct(private readonly Agent $agent) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $route = $this->agent->routeName($request);
        if ($route === null) {
            return;
        }

        $start = $request->server('REQUEST_TIME_FLOAT') ?: (defined('LARAVEL_START') ? LARAVEL_START : microtime(true));

        $this->agent->recordRoute(
            $request->getMethod(),
            $route,
            $response->getStatusCode(),
            (microtime(true) - (float) $start) * 1000,
        );
    }
}
