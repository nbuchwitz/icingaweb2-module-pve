<?php

namespace Icinga\Module\Pve\Tests;

use PHPUnit\Framework\TestCase;

class ApiTest extends TestCase
{
    private const STORAGES = 'get /cluster/resources/?type=storage';

    private function storage(array $values): array
    {
        return $values + [
            'id' => 'storage/pve1/' . $values['storage'],
            'node' => 'pve1',
            'type' => 'storage',
            'plugintype' => 'dir',
            'content' => 'vztmpl,iso',
            'shared' => 0,
        ];
    }

    public function testStorageWithoutMaxdiskHasNoCapacity()
    {
        $api = new FakeApi([self::STORAGES => [
            $this->storage(['storage' => 'nfs', 'status' => 'unknown']),
            $this->storage(['storage' => 'local', 'maxdisk' => 1024]),
        ]]);

        $storages = $api->getStorages();

        $this->assertSame(['pve1/local', 'pve1/nfs'], array_column($storages, 'storage_id'));
        $this->assertSame(1024, $storages[0]->capacity);
        $this->assertNull($storages[1]->capacity);
        $this->assertSame(['iso', 'vztmpl'], $storages[0]->content);
    }
}
