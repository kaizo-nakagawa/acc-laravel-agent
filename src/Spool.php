<?php

namespace Acc\Agent;

/**
 * Keeps events on disk until acc:flush sends them, so recording never waits
 * on the network and nothing is lost while ACC is unreachable.
 *
 * Writers append one JSON line under an exclusive lock. A flush renames the
 * file first, so new events go to a fresh file, then takes the same lock on
 * the renamed file to wait out any writer that opened it just before.
 */
class Spool
{
    public const EVENTS = 'events.jsonl';

    public const ROUTES = 'routes.jsonl';

    public function __construct(
        private readonly string $path,
        private readonly int $maxBytes,
    ) {}

    public function append(string $file, array $line): bool
    {
        if (! $this->ensureDirectory()) {
            return false;
        }

        $target = $this->path.'/'.$file;
        clearstatcache(true, $target);
        if (is_file($target) && filesize($target) >= $this->maxBytes) {
            return false;
        }

        $json = json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($json === false) {
            return false;
        }

        $handle = @fopen($target, 'a');
        if ($handle === false) {
            return false;
        }

        try {
            flock($handle, LOCK_EX);
            fwrite($handle, $json."\n");
            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }

        return true;
    }

    /**
     * Moves the current spool files aside and returns every file waiting to be
     * sent, including ones an earlier flush could not send.
     *
     * @return list<string>
     */
    public function claim(): array
    {
        foreach ([self::EVENTS, self::ROUTES] as $file) {
            $source = $this->path.'/'.$file;
            if (is_file($source)) {
                @rename($source, $this->path.'/'.$file.'.'.bin2hex(random_bytes(6)).'.sending');
            }
        }

        $files = glob($this->path.'/*.sending') ?: [];
        sort($files);

        return $files;
    }

    /**
     * @return list<array>
     */
    public function read(string $file): array
    {
        $handle = @fopen($file, 'r');
        if ($handle === false) {
            return [];
        }

        $lines = [];
        try {
            flock($handle, LOCK_EX);
            while (($line = fgets($handle)) !== false) {
                $decoded = json_decode($line, true);
                if (is_array($decoded)) {
                    $lines[] = $decoded;
                }
            }
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }

        return $lines;
    }

    /**
     * Writes events that could not be sent back for the next flush.
     *
     * @param  list<array>  $events
     */
    public function requeue(array $events): void
    {
        if ($events === [] || ! $this->ensureDirectory()) {
            return;
        }

        $lines = array_map(fn (array $e) => json_encode($e, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $events);
        file_put_contents($this->path.'/retry.'.bin2hex(random_bytes(6)).'.sending', implode("\n", $lines)."\n", LOCK_EX);
    }

    /**
     * Runs $callback while holding the flush lock, unless another flush holds it.
     */
    public function exclusively(callable $callback): bool
    {
        if (! $this->ensureDirectory()) {
            return false;
        }

        $handle = @fopen($this->path.'/flush.lock', 'c');
        if ($handle === false || ! flock($handle, LOCK_EX | LOCK_NB)) {
            $handle && fclose($handle);

            return false;
        }

        try {
            $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        return true;
    }

    private function ensureDirectory(): bool
    {
        return is_dir($this->path) || @mkdir($this->path, 0775, true) || is_dir($this->path);
    }
}
