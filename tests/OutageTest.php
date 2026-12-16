<?php

namespace Acc\Agent\Tests;

use Acc\Agent\Facades\Acc;
use Illuminate\Support\Facades\Http;

class OutageTest extends TestCase
{
    public function test_the_spool_stays_within_its_limit_during_a_long_outage(): void
    {
        config(['acc.spool_max_bytes' => 5000]);
        $this->app->forgetInstance(\Acc\Agent\Spool::class);
        $this->app->forgetInstance(\Acc\Agent\Agent::class);
        Http::fake(['acc.test/*' => Http::response('down', 503)]);

        for ($minute = 0; $minute < 30; $minute++) {
            for ($i = 0; $i < 20; $i++) {
                Acc::activity('order.paid', ['minute' => $minute, 'i' => $i]);
            }
            Acc::flush();
        }

        $bytes = array_sum(array_map('filesize', glob($this->spool.'/*.sending') ?: []));
        $this->assertLessThanOrEqual(5000, $bytes);
        $this->assertGreaterThan(0, $bytes);
    }

    public function test_a_failed_heartbeat_is_not_kept_for_retry(): void
    {
        Http::fake(['acc.test/*' => Http::response('down', 503)]);

        // More than one batch (500 events), so the heartbeat lands in a later one.
        for ($i = 0; $i < 501; $i++) {
            Acc::activity('order.paid', ['i' => $i]);
        }
        Acc::flush(heartbeat: true);

        $types = array_unique(array_column($this->spooled(), 'type'));
        $this->assertSame(['activity'], array_values($types));
    }
}
