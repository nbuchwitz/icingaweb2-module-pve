# Configuration

## Create Proxmox VE user

The module needs a Proxmox VE user with at least the following permissions:

- `VM.Audit`
- `Pool.Audit`
- `Sys.Audit`
- `Datastore.Audit` (only for storages)
- `SDN.Audit` (only for the bridges in `Host Networks`)
- `VM.GuestAgent.Audit` (only for guest agent data, `VM.Monitor` on PVE 8 and older)

### Create an API token

An API token is the recommended way to log in:

1. Create the role `IcingaImport` (on PVE 8 and older with `VM.Monitor` instead of `VM.GuestAgent.Audit`):
   ```
   pveum roleadd IcingaImport
   pveum rolemod IcingaImport --privs VM.Audit,Pool.Audit,Sys.Audit,Datastore.Audit,SDN.Audit,VM.GuestAgent.Audit
   ```
2. Create the user:
   ```
   pveum useradd icinga@pve --comment "Icinga Director import"
   ```
3. Create an API token and save the secret (`value`), it is only shown once:
   ```
   pveum user token add icinga@pve director
   ```
4. Assign the role to the user and the token:
   ```
   pveum acl modify / --roles IcingaImport --users 'icinga@pve'
   pveum acl modify / --roles IcingaImport --tokens 'icinga@pve!director'
   ```

Both need the role. If permissions are missing, PVE returns empty or incomplete lists instead of an error.

Use the following settings in the import source:

| setting | value |
|---------|-------|
| Realm | `Proxmox VE authentication server` |
| Authentication Type | `API Token` |
| Username | `icinga` (without the realm) |
| API Token | `director=<SECRET>` |

To use a password instead, set it with `pveum passwd icinga@pve`, assign the role only to the user and select `Password` as authentication type. Users with two-factor authentication need a token.

## Create an import source

### General

![Import source configuration for a node](screenshot/import-nodes.png)

These steps are the same for all object types. The sections below describe the settings and fields of each type.

1. Create a new import source in Director
2. Select `Proxmox Virtual Environment (PVE)` in the `Source Type` list
3. Enter the connection details in the section `Server configuration`

### Nodes (object type `Host Systems`)

- Choose `Host Systems` in the `Object Type` list
- Set the `Key column name` (usually `name`)

Imported fields (`*` marks optional ones):

| name | type | description | example |
|------|------|-------------|---------|
| `name` | string | Name of the node as shown in the PVE UI | `pve01` |
| `cpu` | integer | Number of CPU threads | `32` |
| `memory` | integer | Memory in bytes | `135030501376` |

### Node network interfaces (object type `Host Networks`)

- Choose `Host Networks` in the `Object Type` list
- Set the `Key column name` to `id`

The import fails if a node is offline, so that a sync does not remove its interfaces. Bridges are missing without the permission `SDN.Audit`.

Each row is one interface. Apart from `id` and `node`, the fields are those of the [PVE API](https://pve.proxmox.com/pve-docs/api-viewer/index.html#/nodes/{node}/network) and only present if set. The most important ones are:

| name | type | description | example |
|------|------|-------------|---------|
| `id` | string | Unique identifier of the node / interface combination | `pve01/vmbr0` |
| `node` | string | Name of the node | `pve01` |
| `iface` | string | Name of the interface | `vmbr0` |
| `type` | string | Type of the interface | `bridge` |
| `cidr` \* | string | IPv4 address with prefix length | `192.168.42.10/24` |
| `cidr6` \* | string | IPv6 address with prefix length | `2001:db8::10/64` |
| `gateway` \* | string | IPv4 default gateway | `192.168.42.1` |
| `bridge_ports` \* | string | Ports of the bridge, separated by space | `eno1 eno2` |
| `bridge_vids` \* | string | VLANs allowed on a VLAN aware bridge | `2-4094` |
| `slaves` \* | string | Interfaces of the bond, separated by space | `eno1 eno2` |
| `vlan-id` \* | string | VLAN tag | `42` |
| `vlan-raw-device` \* | string | Raw device of the VLAN interface | `vmbr0` |

### Virtual Machines / LXC Container (object type `Virtual Machines`)

- Choose `Virtual Machines` in the `Object Type` list
- Set the `Key column name` (usually `vm_id` or `vm_name`)

Imported fields (`*` marks optional ones):

| name | type | description | example |
|------|------|-------------|---------|
| `vm_id` | integer | Unique ID of the VM or container | `123` |
| `vm_name` | string | Name of the VM or container | `srv-db01` |
| `vm_pool` | string | Assigned resource pool (empty if none) | `Web servers` |
| `vm_type` | string | `qemu` for VMs, `lxc` for containers | `qemu` |
| `vm_host` | string | Node of the VM or container | `pve10` |
| `hardware_cpu` | integer | Number of assigned CPU cores | `4` |
| `hardware_memory` | integer | Assigned memory in bytes | `34359738368` |
| `tags` | string | Tags, separated by semicolon (empty if none) | `web;production` |
| `guest_network` \* | object | MAC and IP addresses by interface. VMs need a running QEMU guest agent and the option `Fetch Guest Agent data` | <pre>{<br />&emsp;ens18: {<br />&emsp;&emsp;hwaddr: "aa:bb:cc:dd:ee:ff",<br />&emsp;&emsp;ipv4: [<br />&emsp;&emsp;&emsp;"192.168.42.42/24"<br />&emsp;&emsp;],<br />&emsp;&emsp;ipv6: [<br />&emsp;&emsp;&emsp;"fe80::5c11:45ff:fe05:2ca3/64"<br />&emsp;&emsp;]<br />&emsp;}<br />}</pre> |
| `vm_ha` \* | bool | Whether the VM or container is managed by the HA service. Needs the option `Fetch VM HA state` | `true` |
| `description` \* | string | Description of the VM or container. Needs the option `Fetch VM configuration` | `Web server for customer ACME corp.` |
| `os_type` \* | string | Operating system type of the VM or container. Needs the option `Fetch VM configuration` | `win10` |

The options need additional requests for each VM or container, which can be slow in larger environments.

### Storage (object type `Storages`)

- Choose `Storages` in the `Object Type` list
- Set the `Key column name` (usually `storage_id`)

Imported fields (`*` marks optional ones):

| name | type | description | example |
|------|------|-------------|---------|
| `storage_id` | string | Unique identifier of the node / storage combination | `pve10/rpool` |
| `node` | string | Name of the node | `pve10` |
| `name` | string | Name of the storage as shown in the PVE UI | `rpool` |
| `capacity` | integer | Capacity of the storage in bytes (empty if the storage is not available) | `8057125208064` |
| `content` | list | Allowed content types, sorted by name | `["backup", "images", "iso"]` |
| `shared` | bool | Whether the storage is shared across the cluster | `true` |
| `type` | string | Storage type | `zfspool` |

### Resource Pools (object type `Pools`)

- Choose `Pools` in the `Object Type` list
- Set the `Key column name` (usually `pool_id`)

Imported fields (`*` marks optional ones):

| name | type | description | example |
|------|------|-------------|---------|
| `pool_id` | string | Name of the pool as shown in the PVE UI | `Web servers` |
| `comment` | string | Comment of the pool | `Pool contains all customer webservers` |
