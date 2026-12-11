<?php

namespace Acc\Agent;

use Illuminate\Contracts\Cache\Repository;

/**
 * ACC's config for this environment, kept in the cache so the application
 * keeps the last known settings, including maintenance, while ACC is down.
 */
class RemoteConfig
{
    public const KEY = 'acc:config';

    public const ETAG_KEY = 'acc:config_etag';

    public function __construct(private Transport $transport, private Repository $cache) {}

    /**
     * Downloads the config when it changed, and reports whether it did.
     */
    public function refresh(): bool
    {
        [$config, $etag] = $this->transport->config($this->cache->get(self::ETAG_KEY));
        if ($config === null) {
            return false;
        }

        $this->cache->forever(self::KEY, $config);
        $this->cache->forever(self::ETAG_KEY, $etag);

        return true;
    }

    public function get(): array
    {
        $config = $this->cache->get(self::KEY);

        return is_array($config) ? $config : [];
    }
}
