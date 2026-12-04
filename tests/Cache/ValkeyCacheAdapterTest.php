<?php

declare(strict_types=1);

namespace SybaseORM\Tests\Cache;

use PHPUnit\Framework\TestCase;
use Predis\ClientInterface;
use SybaseORM\Cache\ValkeyCacheAdapter;

final class ValkeyCacheAdapterTest extends TestCase
{
    public function testGetReturnsNullWhenKeyMissing(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('__call')
            ->with('get', ['sybase_orm:user:1'])
            ->willReturn(null);

        $adapter = new ValkeyCacheAdapter($client);
        $this->assertNull($adapter->get('user:1'));
    }

    public function testGetDecodesJsonPayload(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('__call')
            ->with('get', ['app:k1'])
            ->willReturn('{"id":42,"name":"Ana"}');

        $adapter = new ValkeyCacheAdapter($client, 'app:');
        $this->assertSame(['id' => 42, 'name' => 'Ana'], $adapter->get('k1'));
    }

    public function testPutUsesSetexWithTtlAndSetWithoutTtl(): void
    {
        $calls = [];
        $client = $this->createMock(ClientInterface::class);
        $client->method('__call')
            ->willReturnCallback(function (string $method, array $args) use (&$calls): mixed {
                $calls[] = [$method, $args];

                return 'OK';
            });

        $adapter = new ValkeyCacheAdapter($client, 'p:');
        $adapter->put('a', ['x' => 1], 120);
        $adapter->put('b', ['y' => 2]);

        $this->assertSame([
            ['setex', ['p:a', 120, '{"x":1}']],
            ['set', ['p:b', '{"y":2}']],
        ], $calls);
    }

    public function testDeleteHasAndClear(): void
    {
        $calls = [];
        $client = $this->createMock(ClientInterface::class);
        $client->method('__call')
            ->willReturnCallback(function (string $method, array $args) use (&$calls): mixed {
                $calls[] = [$method, $args];

                return match ($method) {
                    'exists' => 1,
                    'scan' => ['0', ['p:k1', 'p:k2']],
                    default => 1,
                };
            });

        $adapter = new ValkeyCacheAdapter($client, 'p:');

        $this->assertTrue($adapter->has('k1'));
        $adapter->delete('k1');
        $adapter->clear();

        $this->assertSame([
            ['exists', ['p:k1']],
            ['del', [['p:k1']]],
            ['scan', [0, ['MATCH' => 'p:*', 'COUNT' => 1000]]],
            ['del', [['p:k1', 'p:k2']]],
        ], $calls);
    }
}
