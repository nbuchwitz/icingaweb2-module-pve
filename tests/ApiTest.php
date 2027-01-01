<?php

namespace Icinga\Module\Pve\Tests;

use PHPUnit\Framework\TestCase;

class ApiTest extends TestCase
{
    private const STORAGES = 'get /cluster/resources/?type=storage';
    private const VMS = 'get /cluster/resources?type=vm';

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

    private function vm(array $values = []): array
    {
        return $values + [
            'id' => 'qemu/100',
            'vmid' => 100,
            'node' => 'pve1',
            'type' => 'qemu',
            'name' => 'web',
            'template' => 0,
            'maxcpu' => 2,
            'maxmem' => 1024,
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

    public function testOfflineNodeHasNoResources()
    {
        $api = new FakeApi(['get /nodes' => [
            ['node' => 'pve2', 'status' => 'offline'],
            ['node' => 'pve1', 'status' => 'online', 'maxcpu' => 8, 'maxmem' => 1024],
        ]]);

        $this->assertEquals([
            (object) ['name' => 'pve1', 'cpu' => 8, 'memory' => 1024],
            (object) ['name' => 'pve2', 'cpu' => null, 'memory' => null],
        ], $api->getNodes());
    }

    public function testVmWithUnknownStatus()
    {
        $api = new FakeApi([self::VMS => [
            ['id' => 'qemu/100', 'vmid' => 100, 'node' => 'pve2', 'type' => 'qemu', 'status' => 'unknown'],
        ]]);

        $vms = $api->getVMs();

        $this->assertSame(100, $vms[0]->vm_id);
        $this->assertNull($vms[0]->vm_name);
        $this->assertNull($vms[0]->hardware_cpu);
        $this->assertNull($vms[0]->hardware_memory);
    }

    public function testStorageTypeIsPluginType()
    {
        $api = new FakeApi([self::STORAGES => [
            $this->storage(['storage' => 'rpool', 'plugintype' => 'zfspool']),
        ]]);

        $this->assertSame('zfspool', $api->getStorages()[0]->type);
    }
}
