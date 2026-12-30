<?php

declare(strict_types=1);

namespace Tests\Unit\Util;

use PayNL\Sdk\Model\Pay\PayOrder;
use PayNL\Sdk\Util\PayCache;
use PHPUnit\Framework\TestCase;

final class PayCacheTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/paynl-cache-test-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cacheDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->cacheDir)) {
            rmdir($this->cacheDir);
        }
    }

    private function invokeMethod(object $object, string $method, array $args = []): mixed
    {
        $refClass = new \ReflectionClass($object);
        $refMethod = $refClass->getMethod($method);

        return $refMethod->invokeArgs($object, $args);
    }

    public function testIsEnabledIsTrueByDefault(): void
    {
        $cache = new PayCache($this->cacheDir, 600);

        $this->assertTrue($cache->isEnabled());
        $this->assertSame(0700, fileperms($this->cacheDir) & 0777);
    }

    public function testGetCacheFileBuildsExpectedPath(): void
    {
        $key      = 'my-cache-key';

        $cache = new PayCache($this->cacheDir, 600);

        /** @var string $file */
        $file = $this->invokeMethod($cache, 'getCacheFile', [$key]);

        $expected = $this->cacheDir . '/' . md5($key) . '.cache';

        $this->assertSame($expected, $file);
    }

    public function testSignedOrderCanBeReadWithTheSameSecretOnly(): void
    {
        $order = (new PayOrder())->setId('3729920694Xb647c');
        $cache = new PayCache($this->cacheDir, secret: 'test-secret');
        $cache->set('order', $order);

        $this->assertEquals($order, (new PayCache($this->cacheDir, secret: 'test-secret'))->get('order'));
        $this->assertNull((new PayCache($this->cacheDir, secret: 'different-secret'))->get('order'));
    }

    public function testUnsignedObjectIsNeverDeserialized(): void
    {
        $cache = new PayCache($this->cacheDir, secret: 'test-secret');
        $file = $this->cacheDir . '/' . md5('order') . '.cache';
        file_put_contents($file, serialize(['expires' => time() + 60, 'value' => new CacheWakeupProbe()]));

        $this->assertSame('fresh', $cache->get('order', fn() => 'fresh'));
        $this->assertSame('fresh', $cache->get('order'));
    }

    public function testCopiedAndModifiedEntriesAreRejected(): void
    {
        $cache = new PayCache($this->cacheDir, secret: 'test-secret');
        $cache->set('order', 'pending');
        $file = $this->cacheDir . '/' . md5('order') . '.cache';
        copy($file, $this->cacheDir . '/' . md5('other') . '.cache');
        $this->assertNull($cache->get('other'));

        file_put_contents($file, str_replace('pending', 'changed', file_get_contents($file)));
        $this->assertNull($cache->get('order'));
    }

    public function testUnsafeDirectoryAndEmptySecretBypassCache(): void
    {
        $this->assertFalse((new PayCache($this->cacheDir, secret: ''))->isEnabled());
        mkdir($this->cacheDir, 0700);
        chmod($this->cacheDir, 0755);
        $cache = new PayCache($this->cacheDir, secret: 'test-secret');
        $this->assertFalse($cache->isEnabled());
        $this->assertSame('fresh', $cache->get('order', fn() => 'fresh'));
    }
}

final class CacheWakeupProbe
{
    public function __wakeup(): void
    {
        throw new \LogicException('Unsigned cache data was deserialized.');
    }
}
