<?php

namespace Acc\Agent;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Log;
use Throwable;

class Transport
{
    public function __construct(
        private readonly Factory $http,
        private readonly array $config,
    ) {}

    /**
     * Sends one batch. Returns how many events ACC accepted, or null when the
     * batch should be sent again later. A batch ACC can never accept (such
     * as a malformed one) is dropped, and counts as zero.
     *
     * @param  list<array>  $events
     */
    public function send(array $events): ?int
    {
        if ($events === []) {
            return 0;
        }

        $body = gzencode(json_encode(['events' => $events], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));

        try {
            $response = $this->http
                ->withToken((string) $this->config['token'])
                ->withHeaders(['Content-Encoding' => 'gzip', 'Accept' => 'application/json'])
                ->timeout((int) $this->config['timeout'])
                ->withBody($body, 'application/json')
                ->post($this->config['endpoint'].'/api/ingest/v1/batch');
        } catch (Throwable $e) {
            Log::debug('ACC agent could not reach ACC.', ['error' => $e->getMessage()]);

            return null;
        }

        if ($response->successful()) {
            if ($response->json('rejected', 0) > 0) {
                Log::warning('ACC rejected some events.', ['errors' => $response->json('errors')]);
            }

            return (int) $response->json('accepted', 0);
        }

        // A wrong token, throttling, and server errors may all clear up, so
        // keep the events. Anything else won't succeed on a second try.
        if (in_array($response->status(), [401, 408, 429], true) || $response->serverError()) {
            Log::debug('ACC agent will retry.', ['status' => $response->status()]);

            return null;
        }

        Log::warning('ACC refused a batch.', ['status' => $response->status(), 'body' => mb_substr($response->body(), 0, 500)]);

        return 0;
    }

    /**
     * Fetches the agent's config, or null when it hasn't changed since $etag.
     *
     * @return array{0: ?array, 1: ?string}
     */
    public function config(?string $etag): array
    {
        $response = $this->http
            ->withToken((string) $this->config['token'])
            ->withHeaders(array_filter(['If-None-Match' => $etag, 'Accept' => 'application/json']))
            ->timeout((int) $this->config['timeout'])
            ->get($this->config['endpoint'].'/api/ingest/v1/config');

        if ($response->status() === 304) {
            return [null, $etag];
        }
        $response->throw();

        return [$response->json(), $response->header('ETag') ?: null];
    }
}
