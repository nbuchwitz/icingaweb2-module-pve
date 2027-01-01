# Installation

## Requirements

* Icinga Web 2 (&gt;= 2.13)
* Icinga Director (&gt;= 1.11)
* PHP (&gt;= 8.2) with the `curl` extension

## Installation from .tar.gz

Download the latest version and extract it to a folder named `pve`
in one of your Icinga Web 2 module path directories.

For example with this script:
```sh
ICINGAWEB_MODULEPATH="/usr/share/icingaweb2/modules"
REPO_URL="https://github.com/nbuchwitz/icingaweb2-module-pve"
TARGET_DIR="${ICINGAWEB_MODULEPATH}/pve"
MODULE_VERSION="0.2.0"
URL="${REPO_URL}/archive/v${MODULE_VERSION}.tar.gz"
install -d -m 0755 "${TARGET_DIR}"
wget -q -O - "$URL" | tar xfz - -C "${TARGET_DIR}" --strip-components 1
```

## Installation from GIT repository

Clone the repository to one of your Icinga Web 2 module path directories:

```sh
ICINGAWEB_MODULEPATH="/usr/share/icingaweb2/modules"
REPO_URL="https://github.com/nbuchwitz/icingaweb2-module-pve"
TARGET_DIR="${ICINGAWEB_MODULEPATH}/pve"
git clone "${REPO_URL}" "${TARGET_DIR}"
```

## Enable the newly installed module

Enable the `pve` module either on the CLI by running

```sh
icingacli module enable pve
```

Or go to your Icinga Web 2 frontend, choose `Configuration` -&gt; `Modules`, choose the `pve` module and `enable` it.

## Configuration

See [Configuration](02-Configuration.md).
