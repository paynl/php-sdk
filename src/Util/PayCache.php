<?php

declare(strict_types=1);

namespace PayNL\Sdk\Util;

class PayCache
{
    private const MAC_LENGTH = 32;

    private string $cacheDir;
    private string $signingKey;
    private int $defaultTtl;
    private bool $enabled = true;

    /**
     * @param string|null $cacheDir
     * @param integer     $defaultTtl
     * @param string|null $secret     Required to share entries across requests.
     */
    public function __construct(?string $cacheDir = null, int $defaultTtl = 600, ?string $secret = null)
    {
        if ($secret === '') {
            $this->enabled = false;
            return;
        }

        $this->cacheDir = $cacheDir ?? sys_get_temp_dir() . '/cache_pay_phpsdk_' . hash_hmac('sha256', __DIR__, $secret ?? '');
        if ($secret === null) {
            static $localSecret;
            $secret = $localSecret ??= random_bytes(32);
        }

        $this->signingKey = hash_hmac('sha256', 'paynl-sdk-cache-v1', $secret, true);
        $this->defaultTtl = $defaultTtl;

        if (!is_dir($this->cacheDir)) {
            if (!@mkdir($this->cacheDir, 0700, true) && !is_dir($this->cacheDir)) {
                $this->enabled = false;
                return;
            }
        }

        if (
            is_link($this->cacheDir)
            || (@fileperms($this->cacheDir) & 0777) !== 0700
            || (function_exists('posix_geteuid') && fileowner($this->cacheDir) !== posix_geteuid())
            || !is_writable($this->cacheDir)
        ) {
            $this->enabled = false;
        }
    }

    /**
     * @param string        $key
     * @param callable|null $callback
     * @param integer|null  $ttl
     * @return mixed|null
     */
    public function get(string $key, ?callable $callback = null, ?int $ttl = null): mixed
    {
        if (!$this->enabled) {
            return $callback ? $callback() : null;
        }

        $file = $this->getCacheFile($key);

        if (!is_link($file) && is_file($file)) {
            $data = $this->readEntry($key, $file);
            if (isset($data['expires'], $data['value']) && $data['expires'] >= time()) {
                return $data['value'];
            }

            # Cache expired or invalid
            @unlink($file);
        }

        if ($callback !== null) {
            $value = $callback();
            $this->set($key, $value, $ttl);
            return $value;
        }

        return null;
    }

    /**
     * @param string       $key
     * @param mixed        $value
     * @param integer|null $ttl
     * @return void
     */
    public function set(string $key, mixed $value, ?int $ttl = null): void
    {
        if (!$this->enabled) {
            return;
        }

        $ttl = $ttl ?? $this->defaultTtl;
        $file = $this->getCacheFile($key);

        $data = [
            'expires' => time() + $ttl,
            'value' => $value
        ];

        $payload = serialize($data);
        $entry = $this->sign($key, $payload) . $payload;
        $temp = @tempnam($this->cacheDir, 'pay_');
        if ($temp !== false && (@file_put_contents($temp, $entry) !== strlen($entry) || !@rename($temp, $file))) {
            @unlink($temp);
        }
    }

    /**
     * @param string $key
     * @param string $file
     * @return array|null
     */
    private function readEntry(string $key, string $file): ?array
    {
        $entry = @file_get_contents($file);
        if ($entry === false || strlen($entry) <= self::MAC_LENGTH) {
            return null;
        }

        $payload = substr($entry, self::MAC_LENGTH);
        if (!hash_equals($this->sign($key, $payload), substr($entry, 0, self::MAC_LENGTH))) {
            return null;
        }

        $data = @unserialize($payload);
        return is_array($data) ? $data : null;
    }

    /**
     * @param string $key
     * @param string $payload
     * @return string
     */
    private function sign(string $key, string $payload): string
    {
        return hash_hmac('sha256', hash('sha256', $key, true) . $payload, $this->signingKey, true);
    }

    /**
     * @param string $key
     * @return void
     */
    public function delete(string $key): void
    {
        if (!$this->enabled) {
            return;
        }

        $file = $this->getCacheFile($key);
        if (file_exists($file)) {
            @unlink($file);
        }
    }

    /**
     * @return void
     */
    public function clear(): void
    {
        if (!$this->enabled) {
            return;
        }

        foreach (glob($this->cacheDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
    }

    /**
     * @param string $key
     * @return string
     */
    private function getCacheFile(string $key): string
    {
        return $this->cacheDir . '/' . md5($key) . '.cache';
    }

    /**
     * @return boolean
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }
}
