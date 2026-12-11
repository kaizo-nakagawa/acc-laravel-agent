<?php

namespace Acc\Agent\Tests;

use Acc\Agent\RemoteConfig;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class ControlTest extends TestCase
{
    private const SECRET = 'team-secret';

    protected function defineRoutes($router): void
    {
        $router->get('/', fn () => 'home');
        $router->get('/orders', fn () => 'orders');
        $router->get('/up', fn () => 'up');
    }

    private function control(array $maintenance = [], array $redirect = []): void
    {
        Cache::forever(RemoteConfig::KEY, [
            'version' => 2,
            'maintenance' => $maintenance + [
                'enabled' => false, 'message' => '', 'retry_after' => 60, 'bypass_hash' => hash('sha256', self::SECRET),
            ],
            'redirect' => $redirect + ['enabled' => false, 'url' => '', 'status' => 302],
        ]);
    }

    public function test_requests_pass_when_nothing_is_switched_on(): void
    {
        $this->get('/orders')->assertOk()->assertSee('orders');

        $this->control();
        $this->get('/orders')->assertOk();
    }

    public function test_maintenance_answers_503_with_the_message(): void
    {
        $this->control(['enabled' => true, 'message' => 'Upgrade database', 'retry_after' => 120]);

        $this->get('/orders')->assertStatus(503)->assertHeader('Retry-After', '120')->assertSee('Upgrade database');
        $this->getJson('/orders')->assertStatus(503)->assertJson(['message' => 'Upgrade database']);
    }

    public function test_the_bypass_link_lets_the_team_through(): void
    {
        $this->control(['enabled' => true]);

        $this->get('/orders?acc_bypass=wrong&page=2')->assertRedirect('http://localhost/orders?page=2')->assertCookieMissing('acc_bypass');

        $response = $this->get('/orders?acc_bypass='.self::SECRET)->assertRedirect('http://localhost/orders');
        $cookie = $response->getCookie('acc_bypass', false);
        $this->assertSame(hash('sha256', self::SECRET), $cookie->getValue());

        $this->withUnencryptedCookie('acc_bypass', $cookie->getValue())->get('/orders')->assertOk();
    }

    public function test_redirects_send_visitors_to_the_new_url(): void
    {
        $this->control(redirect: ['enabled' => true, 'url' => 'https://new.example.com', 'status' => 307]);

        $this->get('/orders')->assertStatus(307)->assertHeader('Location', 'https://new.example.com');
    }

    public function test_excepted_paths_are_never_blocked(): void
    {
        config()->set('acc.control.except', ['up']);
        $this->control(['enabled' => true]);

        $this->get('/up')->assertOk();
        $this->get('/')->assertStatus(503);
    }

    public function test_sync_config_caches_the_config_until_it_changes(): void
    {
        Http::fakeSequence('acc.test/api/ingest/v1/config')
            ->push(['version' => 3, 'maintenance' => ['enabled' => true]], 200, ['ETag' => '"v3"'])
            ->push('', 304);

        $this->artisan('acc:sync-config')->assertSuccessful();
        $this->assertTrue(Cache::get(RemoteConfig::KEY)['maintenance']['enabled']);

        $this->artisan('acc:sync-config')->assertSuccessful();
        Http::assertSent(fn (Request $request) => $request->hasHeader('If-None-Match', '"v3"'));
        $this->assertSame(3, Cache::get(RemoteConfig::KEY)['version']);
    }

    public function test_the_last_config_stays_while_acc_is_down(): void
    {
        $this->control(['enabled' => true]);
        Http::fake(['acc.test/*' => Http::response('', 500)]);

        $this->artisan('acc:sync-config')->assertSuccessful();
        $this->get('/orders')->assertStatus(503);
    }
}
