<?php

namespace Icinga\Module\Pve;

/**
 * Proxmox VE API class
 *
 * Encapsulates the API communication with a Proxmox VE api endpoints
 * and provides functions for the import sources.
 *
 * @package Pve
 * @author  Nicolai Buchwitz <nb@tipi-net.de>
 */
class Api
{
    /**
     * @var CurlLoader curl loader instance for API calls.
     */
    private $curl;

    /**
     * @var string hostname of the API server
     */
    private $host;

    /**
     * @var integer port of the API server
     */
    private $port;

    /**
     * @var string authentification realm
     */
    private $realm;

    /**
     * @var string username
     */
    private $user;

    /**
     * @var int timestamp of last login
     */
    private $loginTimestamp = 0;

    /**
     * @var array login ticket
     */
    private $loginTicket;

    /**
     * @var string api token for login
     */
    private $loginToken;

    /**
     * Api constructor.
     *
     * @param string  $host
     * @param integer $port
     * @param string  $realm
     * @param string  $user
     */
    public function __construct($host, $port, $realm, $user)
    {
        $this->host = $host;
        $this->port = $port;
        $this->realm = $realm;
        $this->user = $user;
    }

    /**
     * @return CurlLoader
     */
    public function curl()
    {
        if ($this->curl === null) {
            $this->curl = new CurlLoader($this->host(), $this->port());
        }

        return $this->curl;
    }

    /**
     * @return string hostname
     */
    protected function host()
    {
        return $this->host;
    }

    /**
     * @return string api port
     */
    protected function port()
    {
        return $this->port;
    }

    /**
     * Builds our base url
     *
     * @return string complete api url
     */
    protected function makeLocation()
    {
        return sprintf("https://%s:%s/api2/json", $this->host(), $this->port());
    }

    /**
     * Checks if we have a valid ticket for authentication and if it is still valid
     *
     * @return bool
     */
    protected function hasValidTicket()
    {
        if ($this->loginTicket == null || $this->loginTimestamp >= (time() + 7200)) {
            $this->loginTimestamp = null;
            $this->curl()->forgetCookie();
            return false;
        } else {
            return true;
        }
    }

    protected function getQemuGuestAgentCommand($node, $vmid, $command)
    {
        // The generic POST endpoint needs VM.GuestAgent.Unrestricted on PVE 9, this one only VM.GuestAgent.Audit
        $data = $this->get(sprintf("/nodes/%s/qemu/%s/agent/%s", $node, $vmid, $command));

        if (isset($data['result']) && !isset($data['result']['error'])) {
            return $data['result'];
        } else {
            return [];
        }
    }

    public function hasQEMUGuestAgent($node, $vmid)
    {
        try {
            return count($this->getQemuGuestAgentCommand($node, $vmid, "info")) > 0;
        } catch (\Exception $e) {
            return false;
        }
    }

    public function getStorages($node = null)
    {
        $storages = [];

        $data = $this->get("/cluster/resources?type=storage");
        foreach ($data as $storage) {
            if ($node) {
                if ($node != $storage["node"]) {
                    continue;
                }
            }

            // provide sorted storage contents as list,
            // so it can be used easier with modifiers
            $contents = (array) explode(",", $storage["content"]);
            sort($contents);

            $storages[] = (object) [
                "name" => $storage["storage"],
                "storage_id" => str_replace("storage/", "", $storage["id"]),
                "content" => $contents,
                "shared" => (int) ($storage["shared"] ?? 0) === 1,
                "node" => $storage["node"],
                // "type" is always "storage"
                "type" => $storage["plugintype"] ?? $storage["type"],
                "capacity" => $storage["maxdisk"] ?? null,
            ];
        }

        // sort results by id in order to ensure that the import
        // check works correctly
        $id = array_column($storages, 'storage_id');
        array_multisort($id, SORT_ASC, $storages);

        return $storages;
    }

    public function getPools()
    {
        $pools = [];
        foreach ($this->get("/pools") as $pl) {
            $pools[] = (object) [
                "pool_id" => $pl['poolid'],
                "comment" => $pl['comment'] ?? "",
            ];
        }

        // to prevent false positive change checks, ensure import values are sorted
        $id = array_column($pools, 'pool_id');
        array_multisort($id, SORT_ASC, $pools);

        return $pools;
    }

    private function getVmConfigData($host, $vmid)
    {
        $url = sprintf("/nodes/%s/%s/config", $host, $vmid);
        $config = $this->get($url);

        return array(
            "description" => trim(stripslashes($config['description'] ?? "")),
            "os_type" => trim(stripslashes($config['ostype'] ?? "")),
        );
    }

    public function getVMs($guestAgent = false, $config = false, $ha = false)
    {
        $vms = [];

        foreach ($this->get("/cluster/resources?type=vm") as $el) {
            // filter VM templates
            if (($el['template'] ?? 0) === 1) {
                continue;
            }

            $vm = [
                "vm_id" => $el['vmid'],
                "vm_host" => $el['node'],
                // missing if the status is unknown, e.g. on an offline node
                "vm_name" => $el['name'] ?? null,
                "vm_type" => $el['type'],
                "hardware_cpu" => isset($el['maxcpu']) ? (int) $el['maxcpu'] : null,
                "hardware_memory" => isset($el['maxmem']) ? (int) $el['maxmem'] : null,
                "tags" => $el['tags'] ?? "",
            ];

            if (isset($el['pool'])) {
                $vm['vm_pool'] = $el['pool'];
            }

            // initialize guest agent variable
            if ($guestAgent) {
                $vm['guest_agent'] = false;
            }

            if ($ha) {
                // fetch HA state if enabled in configuration
                $url = sprintf("/nodes/%s/%s/status/current", $el['node'], $el['id']);
                $status = $this->get($url);
                $vm['vm_ha'] = $status['ha']['managed'] === 1;
            }

            $interfaces = [];
            switch ($el['type']) {
                case "qemu":
                    if ($config) {
                        $vm = $vm + $this->getVmConfigData($el['node'], $el['id']);
                    }

                    if ($guestAgent) {
                        $hasAgent = $this->hasQEMUGuestAgent($el['node'], $el['vmid']);

                        if ($hasAgent) {
                            $network = $this->getQemuGuestAgentCommand(
                                $vm['vm_host'],
                                $vm['vm_id'],
                                'network-get-interfaces'
                            );


                            foreach ($network as $row) {
                                // skip loopback interface
                                if (preg_match('/^(lo|Loopback).*/', $row['name'])) {
                                    continue;
                                }

                                $ipv4 = [];
                                $ipv6 = [];
                                $ips = $row['ip-addresses'] ?? array();
                                foreach ($ips as $ip) {
                                    if ($ip['ip-address-type'] === 'ipv4') {
                                        $ipv4[] = sprintf("%s/%s", $ip['ip-address'], $ip['prefix']);
                                    } else {
                                        $ipv6[] = sprintf("%s/%s", $ip['ip-address'], $ip['prefix']);
                                    }
                                }

                                $interfaces[$row['name']] = [
                                'hwaddr' => $row['hardware-address'] ?? "",
                                'ipv4' => $ipv4,
                                'ipv6' => $ipv6
                                ];
                            }
                        }

                        $vm['guest_network'] = $interfaces;
                        $vm['guest_agent'] = $hasAgent;
                    }
                    break;
                case "lxc":
                    $url = sprintf("/nodes/%s/%s/config", $el['node'], $el['id']);

                    // get network interfaces

                    foreach ($this->get($url) as $key => $val) {
                        if ($key == "description" and $config) {
                            $vm['description'] = trim(stripslashes($val));
                        } elseif ($key == "ostype" and $config) {
                            $vm['os_type'] = $val;
                        } elseif (preg_match('/^net.*/', $key)) {
                            $interface = ['ip' => [], 'ip6' => [], 'hwaddr' => 'N/A'];

                            // @todo: better way of doing this?
                            foreach (explode(',', $val) as $part) {
                                $elem = explode('=', $part);

                                // ignore interfaces with dynamic configuration
                                if (in_array(
                                    $elem['0'],
                                    ['ip', 'ip6']
                                ) && in_array($elem[1], ['dhcp', 'auto', 'manual'])
                                ) {
                                    continue;
                                }

                                $interface[$elem[0]] = $elem[1];
                            }

                            // filter empty interfaces (eg. dynamic)
                            if (empty($interface['ip']) && empty($interface['ip6'])) {
                                continue;
                            }

                            $interfaces[$interface['name']] = [
                            'hwaddr' => $interface['hwaddr'],
                            'ipv4' => $interface['ip'],
                            'ipv6' => $interface['ip6'],
                            ];
                        }
                    }
                    break;
            }

            ksort($interfaces, SORT_NATURAL);
            $vm['guest_network'] = $interfaces;

            $vms[] = (object) $vm;
        }

        return $vms;
    }

    public function getNodes()
    {
        $nodes = [];

        foreach ($this->get("/nodes") as $el) {
            $node = [
                "name" => $el['node'],
                // missing if the node is offline
                "cpu" => isset($el['maxcpu']) ? (int) $el['maxcpu'] : null,
                "memory" => isset($el['maxmem']) ? (int) $el['maxmem'] : null,
            ];

            $nodes[] = (object) $node;
        }

        // to prevent false positive change checks, ensure import values are sorted
        $id = array_column($nodes, 'name');
        array_multisort($id, SORT_ASC, $nodes);

        return $nodes;
    }

    /**
     * Network interfaces of all nodes, as returned by PVE
     *
     * Fails if a node is offline. Without its interfaces, a sync could remove them.
     */
    public function getNodeNetworks()
    {
        $interfaces = [];

        foreach ($this->get("/nodes") as $node) {
            foreach ($this->get(sprintf("/nodes/%s/network", $node['node'])) as $el) {
                $interfaces[] = (object) ([
                    "id" => $node['node'] . "/" . $el['iface'],
                    "node" => $node['node'],
                ] + $el);
            }
        }

        // to prevent false positive change checks, ensure import values are sorted
        $id = array_column($interfaces, 'id');
        array_multisort($id, SORT_ASC, $interfaces);

        return $interfaces;
    }

    /**
     * Prepare request headers
     *
     * This will add the login token if present to the headers
     */
    private function getHeaders()
    {
        $headers = [];

        if ($this->loginToken) {
            $headers["Authorization"] = "PVEAPIToken=" . $this->user . "@" . $this->realm . "!" . $this->loginToken;
        } else {
            $headers["CSRFPreventionToken"] = $this->loginTicket['CSRFPreventionToken'];
        }

        return $headers;
    }

    protected function get($url, $body = array())
    {
        return $this->request("get", $url, $body);
    }

    protected function post($url, $body = array())
    {
        return $this->request("post", $url, $body);
    }

    protected function request($method, $url, $body = array(), $additionalHeaders = array())
    {
        if (!$this->loginToken and !$this->hasValidTicket()) {
            return;
        }

        $headers = $this->getHeaders() + $additionalHeaders;

        $url = $this->makeLocation() . $url;
        switch ($method) {
            case "get":
                return $this->curl()->get($url, $body, $headers)['data'];
            case "post":
                return $this->curl()->post($url, $body, $headers)['data'];
        }
    }

    /**
     * Log in with an API token
     *
     * @param string $token TOKEN_ID=TOKEN_SECRET
     */
    public function loginWithToken(#[\SensitiveParameter] $token)
    {
        $this->loginToken = trim($token);
    }

    /**
     * Log in to PVE API with password (legacy)
     *
     * This will retrieve a session ticket and pass it with subsequent requests
     */
    public function loginWithPassword(#[\SensitiveParameter] $password)
    {
        if ($this->hasValidTicket()) {
            return;
        }

        $body = http_build_query(
            [
                "realm" => $this->realm,
                "username" => $this->user,
                "password" => $password
            ]
        );

        $url = $this->makeLocation() . "/access/ticket";
        $result = $this->curl()->post($url, $body);
        unset($body);

        if (isset($result['data'])) {
            $this->loginTimestamp = time();
            $this->loginTicket = $result['data'];

            $this->curl()->addCookie("PVEAuthCookie", $this->loginTicket['ticket']);
        }
    }

    /**
     * Logout, destroy our session
     */
    public function logout()
    {
        $this->loginTimestamp = null;
        $this->loginTicket = null;
        $this->curl()->forgetCookie();
    }
}
