<?php

namespace Acc\Agent\Tests;

use Acc\Agent\Agent;
use Acc\Agent\Facades\Acc;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use RuntimeException;

class AgentTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->post('/orders', fn () => throw new RuntimeException('Order 1234 failed'))->name('orders.store');
        $router->get('/ok', fn () => 'ok')->name('ok');
    }

    public function test_reported_exceptions_are_spooled_without_secrets(): void
    {
        $this->withHeaders(['Authorization' => 'Bearer secret-token'])
            ->post('/orders?token=abc&page=2', ['password' => 'hunter2', 'item' => ['api_key' => 'k', 'qty' => 2]]);

        $errors = array_values(array_filter($this->spooled(), fn ($e) => $e['type'] === 'error'));
        $this->assertCount(1, $errors);
        $error = $errors[0];

        $this->assertSame(RuntimeException::class, $error['exception']['class']);
        $this->assertSame('Order 1234 failed', $error['exception']['message']);
        $this->assertSame('abc123', $error['release']);
        $this->assertSame('orders.store', $error['request']['route']);
        $this->assertStringEndsWith('AgentTest.php', $error['exception']['file']);
        $this->assertNotEmpty($error['exception']['trace']);
        $this->assertArrayNotHasKey('args', $error['exception']['trace'][0]);

        $json = json_encode($error);
        foreach (['hunter2', 'secret-token', '"k"', 'token=abc'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertSame(2, $error['request']['input']['item']['qty']);
    }

    public function test_flush_sends_gzipped_batches_and_empties_the_spool(): void
    {
        Http::fake(['acc.test/*' => Http::response(['accepted' => 2, 'rejected' => 0], 202)]);

        Acc::activity('order.paid', ['amount' => 10, 'card_number' => '4111']);
        Acc::captureException(new RuntimeException('boom'));

        $this->assertSame(2, Acc::flush());
        $this->assertSame([], $this->spooled());

        Http::assertSent(function (Request $request) {
            $events = json_decode(gzdecode($request->body()), true)['events'];

            return $request->url() === 'https://acc.test/api/ingest/v1/batch'
                && $request->hasHeader('Authorization', 'Bearer acc_test')
                && $request->hasHeader('Content-Encoding', 'gzip')
                && count($events) === 2
                && $events[0]['properties']['card_number'] === '[filtered]';
        });
    }

    public function test_events_wait_in_the_spool_while_acc_is_down(): void
    {
        Http::fakeSequence('acc.test/*')
            ->push('down', 503)
            ->push(['accepted' => 1], 202);

        Acc::activity('order.paid');

        $this->assertSame(0, Acc::flush());
        $this->assertCount(1, $this->spooled());

        $this->assertSame(1, Acc::flush());
        $this->assertSame([], $this->spooled());
        Http::assertSentCount(2);
    }

    public function test_route_hits_are_aggregated_per_route_and_hour(): void
    {
        $agent = $this->app->make(Agent::class);
        $agent->recordRoute('GET', 'orders.index', 200, 8);
        $agent->recordRoute('GET', 'orders.index', 500, 40);
        $agent->recordRoute('GET', 'orders.index', 200, 20000);
        $agent->recordRoute('POST', 'orders.store', 201, 120);

        Http::fake(['acc.test/*' => Http::response(['accepted' => 2], 202)]);
        $agent->flush();

        Http::assertSent(function (Request $request) {
            $events = collect(json_decode(gzdecode($request->body()), true)['events'])->keyBy('route');
            $index = $events['orders.index'];

            return $index['type'] === 'route_agg'
                && $index['hits'] === 3
                && $index['errors_5xx'] === 1
                && $index['duration_max_ms'] == 20000
                && $index['buckets'] === [1, 0, 1, 0, 0, 0, 0, 0, 0, 0, 1]
                && str_ends_with($index['ts'], ':00:00Z')
                && $events['orders.store']['buckets'][4] === 1;
        });
    }

    public function test_requests_are_recorded_by_route_name(): void
    {
        $this->get('/ok')->assertOk();

        $hits = array_values(array_filter($this->spooled(), fn ($e) => $e['type'] === 'route_hit'));
        $this->assertCount(1, $hits);
        $this->assertSame(['GET', 'ok', 200], [$hits[0]['m'], $hits[0]['r'], $hits[0]['s']]);
    }

    public function test_logins_are_recorded(): void
    {
        $user = new User;
        $user->forceFill(['id' => 7, 'name' => 'Budi']);

        event(new Login('web', $user, false));

        $activity = $this->spooled()[0];
        $this->assertSame('auth.login', $activity['event']);
        $this->assertSame(['id' => '7', 'name' => 'Budi'], $activity['user']);
    }

    public function test_the_heartbeat_reports_versions_and_checks(): void
    {
        Http::fake(['acc.test/*' => Http::response(['accepted' => 1], 202)]);

        Acc::flush(heartbeat: true);

        Http::assertSent(function (Request $request) {
            $event = json_decode(gzdecode($request->body()), true)['events'][0];

            return $event['type'] === 'heartbeat'
                && $event['php'] === PHP_VERSION
                && isset($event['checks']['cache']);
        });
    }

    public function test_nothing_is_recorded_without_a_token(): void
    {
        config(['acc.token' => null]);
        $this->app->forgetInstance(Agent::class);

        Acc::activity('order.paid');
        Acc::captureException(new RuntimeException('boom'));

        $this->assertSame([], $this->spooled());
    }
}
