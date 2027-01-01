<?php

namespace Icinga\Module\Pve\Tests;

use PHPUnit\Framework\TestCase;

class ApiTest extends TestCase
{
    private const STORAGES = 'get /cluster/resources?type=storage';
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

    public function testGuestAgentNetwork()
    {
        $api = new FakeApi([
            self::VMS => [$this->vm()],
            'get /nodes/pve1/qemu/100/agent/info' => ['result' => ['version' => '9.0']],
            'get /nodes/pve1/qemu/100/agent/network-get-interfaces' => ['result' => [
                ['name' => 'lo'],
                ['name' => 'ens18', 'hardware-address' => 'aa:bb', 'ip-addresses' => [
                    ['ip-address-type' => 'ipv4', 'ip-address' => '192.0.2.1', 'prefix' => 24],
                    ['ip-address-type' => 'ipv6', 'ip-address' => '2001:db8::1', 'prefix' => 64],
                ]],
            ]],
        ]);

        $vm = $api->getVMs(true)[0];

        $this->assertTrue($vm->guest_agent);
        $this->assertSame([
            'ens18' => ['hwaddr' => 'aa:bb', 'ipv4' => ['192.0.2.1/24'], 'ipv6' => ['2001:db8::1/64']],
        ], $vm->guest_network);
    }

    public function testGuestAgentNotAvailable()
    {
        $vm = (new FakeApi([self::VMS => [$this->vm()]]))->getVMs(true)[0];

        $this->assertFalse($vm->guest_agent);
        $this->assertSame([], $vm->guest_network);
    }

    public function testNestedPools()
    {
        $api = new FakeApi(['get /pools' => [
            ['poolid' => 'web/internal', 'comment' => 'Intranet'],
            ['poolid' => 'web'],
        ]]);

        $this->assertEquals([
            (object) ['pool_id' => 'web', 'comment' => ''],
            (object) ['pool_id' => 'web/internal', 'comment' => 'Intranet'],
        ], $api->getPools());
    }

    public function testContainerConfig()
    {
        $api = new FakeApi([
            self::VMS => [$this->vm(['id' => 'lxc/101', 'vmid' => 101, 'type' => 'lxc'])],
            'get /nodes/pve1/lxc/101/config' => [
                'description' => "Web server\n",
                'ostype' => 'debian',
                'net0' => 'name=eth0,bridge=vmbr0,hwaddr=AA:BB,ip=192.0.2.2/24,ip6=auto,type=veth',
            ],
        ]);

        $vm = $api->getVMs(false, true)[0];

        $this->assertSame('Web server', $vm->description);
        $this->assertSame('debian', $vm->os_type);
        $this->assertSame(['192.0.2.2/24'], $vm->guest_network['eth0']['ipv4']);
    }

    public function testNodeNetworks()
    {
        $api = new FakeApi([
            'get /nodes' => [['node' => 'pve2'], ['node' => 'pve1']],
            'get /nodes/pve1/network' => [
                ['iface' => 'vmbr0', 'type' => 'bridge', 'bridge_ports' => 'eno1'],
                ['iface' => 'eno1', 'type' => 'eth'],
            ],
            'get /nodes/pve2/network' => [
                ['iface' => 'vmbr0.5', 'type' => 'vlan', 'vlan-id' => 5],
            ],
        ]);

        $this->assertEquals([
            (object) ['id' => 'pve1/eno1', 'node' => 'pve1', 'iface' => 'eno1', 'type' => 'eth'],
            (object) [
                'id' => 'pve1/vmbr0',
                'node' => 'pve1',
                'iface' => 'vmbr0',
                'type' => 'bridge',
                'bridge_ports' => 'eno1',
            ],
            (object) ['id' => 'pve2/vmbr0.5', 'node' => 'pve2', 'iface' => 'vmbr0.5', 'type' => 'vlan', 'vlan-id' => 5],
        ], $api->getNodeNetworks());
    }

    public function testNodeNetworksFailIfNodeIsOffline()
    {
        $api = new FakeApi([
            'get /nodes' => [['node' => 'pve1', 'status' => 'offline']],
            'get /nodes/pve1/network' => [],
        ]);

        $this->expectExceptionMessage('Node pve1 is offline');
        $api->getNodeNetworks();
    }

    public function testImportsFailWithoutData()
    {
        // data is null for HTTP 500
        $calls = [
            [['get /nodes' => null], 'getNodes', []],
            [['get /nodes' => [['node' => 'pve1']], 'get /nodes/pve1/network' => null], 'getNodeNetworks', []],
            [['get /pools' => null], 'getPools', []],
            [[self::STORAGES => null], 'getStorages', []],
            [[self::VMS => null], 'getVMs', []],
            [[self::VMS => [$this->vm()], 'get /nodes/pve1/qemu/100/config' => null], 'getVMs', [false, true]],
            [
                [self::VMS => [$this->vm()], 'get /nodes/pve1/qemu/100/status/current' => null],
                'getVMs',
                [false, false, true],
            ],
        ];

        foreach ($calls as [$responses, $method, $arguments]) {
            try {
                (new FakeApi($responses))->$method(...$arguments);
                $this->fail("$method did not fail");
            } catch (\RuntimeException $e) {
                $this->assertStringStartsWith('PVE returned no data for ', $e->getMessage());
            }
        }
    }

    public function testContainerInterfacesWithoutStaticAddress()
    {
        $api = new FakeApi([
            self::VMS => [$this->vm(['id' => 'lxc/101', 'vmid' => 101, 'type' => 'lxc'])],
            'get /nodes/pve1/lxc/101/config' => [
                'net0' => 'name=eth0,bridge=vmbr0,hwaddr=AA:BB,ip=manual,ip6=2001:db8::2/64,type=veth',
                'net1' => 'name=eth1,bridge=vmbr0,hwaddr=AA:CC,ip=manual,ip6=manual,type=veth',
                'net2' => 'name=eth2,bridge=vmbr0,hwaddr=AA:DD,ip=dhcp,ip6=auto,type=veth',
            ],
        ]);

        $this->assertSame([
            'eth0' => ['hwaddr' => 'AA:BB', 'ipv4' => [], 'ipv6' => ['2001:db8::2/64']],
        ], $api->getVMs()[0]->guest_network);
    }
}
