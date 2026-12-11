<?php

namespace Acc\Agent\Http;

use Acc\Agent\RemoteConfig;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the maintenance mode and redirect switched on in ACC. Visiting any
 * page with ?acc_bypass=<secret> from ACC sets a cookie that lets the team
 * through both.
 */
class ApplyControl
{
    public const BYPASS_PARAM = 'acc_bypass';

    public const BYPASS_COOKIE = 'acc_bypass';

    public function __construct(private RemoteConfig $config) {}

    public function handle(Request $request, Closure $next): Response
    {
        $config = $this->config->get();
        $maintenance = $config['maintenance'] ?? [];
        $redirect = $config['redirect'] ?? [];
        $active = ! empty($maintenance['enabled']) || ! empty($redirect['enabled']);

        if (! $active || $this->excepted($request)) {
            return $next($request);
        }

        $hash = (string) ($maintenance['bypass_hash'] ?? '');
        if ($hash !== '' && $request->query->has(self::BYPASS_PARAM)) {
            return $this->grantBypass($request, $hash);
        }
        if ($hash !== '' && hash_equals($hash, (string) $request->cookies->get(self::BYPASS_COOKIE))) {
            return $next($request);
        }

        if (! empty($redirect['enabled']) && ! empty($redirect['url'])) {
            $status = in_array((int) ($redirect['status'] ?? 302), [302, 307], true) ? (int) $redirect['status'] : 302;

            return new RedirectResponse($redirect['url'], $status);
        }

        return $this->maintenance($request, $maintenance);
    }

    private function excepted(Request $request): bool
    {
        foreach ((array) config('acc.control.except', []) as $pattern) {
            if ($request->is($pattern)) {
                return true;
            }
        }

        return false;
    }

    private function grantBypass(Request $request, string $hash): Response
    {
        $given = (string) $request->query(self::BYPASS_PARAM);
        $query = $request->query->all();
        unset($query[self::BYPASS_PARAM]);
        $target = $request->url().($query ? '?'.http_build_query($query) : '');

        $response = new RedirectResponse($target);
        if (hash_equals($hash, hash('sha256', $given))) {
            $response->headers->setCookie(new Cookie(
                self::BYPASS_COOKIE, $hash, now()->addHours(12), '/', null, $request->isSecure(), true, false, Cookie::SAMESITE_LAX,
            ));
        }

        return $response;
    }

    private function maintenance(Request $request, array $maintenance): Response
    {
        $message = trim((string) ($maintenance['message'] ?? '')) ?: 'Aplikasi sedang dalam pemeliharaan. Silakan kembali beberapa saat lagi.';
        $retryAfter = max(0, (int) ($maintenance['retry_after'] ?? 60));
        $headers = ['Retry-After' => (string) $retryAfter, 'Cache-Control' => 'no-store'];

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 503, $headers);
        }

        if (view()->exists('acc::maintenance')) {
            return response()->view('acc::maintenance', ['message' => $message, 'retryAfter' => $retryAfter], 503, $headers);
        }

        return response($this->page($message), 503, $headers + ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    private function page(string $message): string
    {
        $name = e(config('app.name'));
        $message = nl2br(e($message));

        return <<<HTML
            <!DOCTYPE html>
            <html lang="id">
            <head>
                <meta charset="utf-8">
                <meta name="viewport" content="width=device-width, initial-scale=1">
                <title>{$name} · Pemeliharaan</title>
                <style>
                    :root { color-scheme: light dark; font-family: system-ui, sans-serif; }
                    body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: Canvas; color: CanvasText; }
                    main { max-width: 32rem; padding: 2rem; text-align: center; }
                    h1 { font-size: 1.5rem; margin: 0 0 .75rem; }
                    p { margin: 0; line-height: 1.6; opacity: .75; }
                </style>
            </head>
            <body>
                <main>
                    <h1>{$name} sedang dalam pemeliharaan</h1>
                    <p>{$message}</p>
                </main>
            </body>
            </html>
            HTML;
    }
}
