# php-virt-manager

[![CI](https://github.com/spidero/php-virt-manager/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/spidero/php-virt-manager/actions/workflows/ci.yml)
[![Docker image](https://img.shields.io/badge/image-ghcr.io-blue?logo=docker)](https://github.com/spidero/php-virt-manager/pkgs/container/php-virt-manager)

Web panel for libvirt/KVM written in PHP (Smarty 5, Bootstrap 5).

Manage virtual machines on your existing libvirt hosts from the browser: a
dashboard with live charts and usage history, graphical and text consoles,
machines from cloud images with cloud-init or from ISO (BIOS/UEFI, Secure
Boot, TPM), import from VMware, VirtualBox and Hyper-V (OVA, VMDK, VHDX),
live device changes, snapshots and full backups with schedules, networks and
storage pools, host device passthrough, tags, users with roles and quotas,
LDAP / Active Directory login, notifications (ntfy, Slack, Teams, e-mail),
Prometheus metrics and a REST API - deployable with one script on nginx or as
a Docker container (`ghcr.io/spidero/php-virt-manager`). Five looks with
light and dark modes; interface in English, German, Norwegian, Polish,
Spanish and Ukrainian.

**Contents:** [Quick start with Docker](#quick-start-with-docker) ·
[Features](#features) · [Screenshots](#screenshots) ·
[Requirements](#requirements-without-docker) · [Deployment](#deployment) ·
[Configuration](#configuration) · [Users and roles](#users-and-roles) ·
[LDAP](#ldap--active-directory-login) · [Backups](#backups) ·
[Import](#import) · [Notifications](#notifications) ·
[Prometheus metrics](#prometheus-metrics) · [Cloud images](#cloud-images) ·
[REST API](#rest-api) · [Console](#console) · [Development](#development) ·
[Security notes](#security-notes)

![A new machine from a cloud image in under a minute: form, background task, machine page, console](.github/screenshots/demo.gif)

*A new machine from a cloud image: the form, the background task (sped up), the machine page and the browser console.*

## Quick start with Docker

The panel ships as a ready image:
[`ghcr.io/spidero/php-virt-manager`](https://github.com/spidero/php-virt-manager/pkgs/container/php-virt-manager)
(linux/amd64, nginx + php-fpm + websockify/noVNC in one container). It runs on
the KVM host itself and manages that host's libvirt.

**Host requirements:** Linux with KVM and libvirt running (`libvirtd` or
`virtqemud`, socket in `/var/run/libvirt`), Docker with the Compose plugin.
Optional, on the host: `ovmf` for UEFI machines, `swtpm` for the emulated TPM,
the NFS client (`nfs-common`) for NFS storage pools, `open-iscsi` for iSCSI
pools, the libvirt ZFS/RBD storage drivers for those pools, `virtiofsd` for
shared folders, IOMMU (VT-d/AMD-Vi) for PCI passthrough.

**Access to libvirt (required, once):** the panel runs as uid 33 (`www-data`)
and libvirt checks access with polkit, which allows members of the `libvirt`
group - by the groups of that uid on the **host**. Add it on the host:

```sh
sudo usermod -aG libvirt $(id -nu 33)    # usually www-data
```

Without it the panel shows `authentication unavailable: no polkit agent
available` (see [Troubleshooting](#troubleshooting)).

### 1. Start

With `docker run`:

```sh
docker run -d --name php-virt-manager \
  --network host \
  --restart unless-stopped \
  -e TZ=Europe/Warsaw \
  -e HTTPS_PORT=9443 \
  -e HTTP_PORT=9080 \
  -e WS_PORT=6081 \
  -e PVM_USER=admin \
  -e PVM_PASSWORD=change-me \
  -v /var/run/libvirt:/var/run/libvirt \
  -v pvm-data:/app/data \
  -v pvm-ssl:/etc/nginx/ssl \
  ghcr.io/spidero/php-virt-manager:latest
```

or with Compose, using [`docker-compose.yml`](docker-compose.yml) from this
repository (edit the `environment:` section first):

```sh
curl -O https://raw.githubusercontent.com/spidero/php-virt-manager/master/docker-compose.yml
docker compose up -d
```

### 2. Log in

Open `https://<host>:9443/` (self-signed certificate - accept the browser
warning, or mount your own, see below) and log in as `PVM_USER` /
`PVM_PASSWORD`. Without `PVM_PASSWORD` a random password is generated and
printed once in the log:

```sh
docker logs php-virt-manager 2>&1 | grep login    # Compose: docker compose logs | grep login
```

The first administrator is created on the first start and stored in the
`pvm-data` volume; change the password and add further users in the panel.
When `PVM_PASSWORD` (or `PVM_PASSWORD_HASH`) is set, it is applied to the
`PVM_USER` account on every start, overwriting a password changed in the panel -
handy to recover access; remove the variable to manage the password in the panel.
Without it a password stored in the volume stays, and a random one printed in
the log applies only to a fresh volume.

### Ports

The container uses **host networking** (`--network host`), so there is no
`-p` mapping: VNC consoles of the machines listen on the host's `127.0.0.1`
and the container must reach them. The ports are set with environment
variables and opened directly on the host:

| Variable     | Default | Listens on        | Purpose                               |
|--------------|---------|-------------------|---------------------------------------|
| `HTTPS_PORT` | `9443`  | all interfaces    | the panel (open it in the firewall)   |
| `HTTP_PORT`  | `9080`  | all interfaces    | redirects to HTTPS                    |
| `WS_PORT`    | `6081`  | `127.0.0.1` only  | websockify for the consoles (nginx proxies it, do not expose) |
| -            | `7100-7999` | `127.0.0.1` only | text consoles of the machines (one port per machine, opened by QEMU) |

Choose ports that are free on the host (`ss -tlnp`).

### Configuration

| Variable            | Default          | Description                              |
|---------------------|------------------|------------------------------------------|
| `LIBVIRT_URI`       | `qemu:///system` | libvirt connection                       |
| `PVM_USER`          | `admin`          | first administrator (created on first start) |
| `PVM_PASSWORD`      | random           | its password (or `PVM_PASSWORD_HASH`, a `password_hash()` bcrypt hash); applied on every start when set |
| `PVM_READONLY`      | `0`              | `1` = view only                          |
| `PVM_CLOUD_CATALOG_URL` | GitHub list  | cloud image catalog to synchronize from (see [Cloud image catalog](#cloud-image-catalog)) |
| `PVM_CLOUD_CATALOG_SYNC` | `1`         | `0` = no automatic daily synchronization |
| `PVM_UPDATE_CHECK`  | `1`              | `0` = no daily check for a newer release (see [Updates](#update)) |
| `TZ`                | `UTC`            | time zone (logs, snapshot schedules)     |
| `HTTPS_PORT`, `HTTP_PORT`, `WS_PORT` | see [Ports](#ports) | |

| Volume                    | Contents                                               |
|---------------------------|--------------------------------------------------------|
| `/var/run/libvirt` (bind) | host libvirt socket; the container joins its group automatically |
| `/app/data`               | user database (with the usage history of the charts), action log, login lock data, console tokens, temporary downloads and uploads, backups (`data/backups`) |
| `/app/data/backups` (optional) | machine backups on their own disk or NFS share, e.g. `-v /srv/pvm-backups:/app/data/backups` |
| `/etc/nginx/ssl`          | `cert.pem`, `key.pem` - a self-signed pair is generated if missing |

Your own certificate: put `cert.pem` (full chain) and `key.pem` into a host
directory and mount it instead of the volume, e.g.
`-v /etc/php-virt-manager/ssl:/etc/nginx/ssl:ro`.

### Update

```sh
docker pull ghcr.io/spidero/php-virt-manager:latest
docker rm -f php-virt-manager && docker run ...       # same command as above
# Compose: docker compose pull && docker compose up -d
```

Users, logs and the certificate stay in the volumes.

The panel checks once a day whether a newer release exists - it reads
[`version.json`](version.json) from GitHub (only the IP address of the server
is visible to GitHub) - and shows it to administrators in the footer and on
the dashboard; *check for updates* in the footer checks at once.
`$update_check = false` (`PVM_UPDATE_CHECK=0`) turns it off. A release tag
must match `version.json`, CI refuses it otherwise.

### Versions

| Tag      | Built from                                           |
|----------|------------------------------------------------------|
| `latest` | every push to `master` and every release tag         |
| `2.4.0`  | release tag `v2.4.0` (pin it to stay on a version)   |

Images are published by CI after the tests pass. A release is made by pushing
a tag after updating `version.json` (`git tag v2.4.1 && git push origin v2.4.1`); an existing tag can be
rebuilt from Actions → CI → Run workflow. To build the image from source:
`docker compose up -d --build`.

### Troubleshooting

The first lines of `docker logs php-virt-manager` show the version (release,
`master` or `dev` for a local build), the commit and the PHP version - include
them in bug reports.

- `WARNING: /var/run/libvirt/libvirt-sock not found` - libvirt is not running
  on the host or the socket is not mounted (`-v /var/run/libvirt:/var/run/libvirt`).
- `Cannot connect to qemu:///system: authentication unavailable: no polkit agent
  available` - libvirt on the host checks access with polkit, which allows
  members of the `libvirt` group. The panel runs as uid 33 (`www-data` in
  the container), and polkit checks the host's groups of that uid, so add it on
  the host: `sudo usermod -aG libvirt $(id -nu 33)` (usually `www-data`).
- the panel does not open - check `docker logs php-virt-manager`, whether the
  port is free and allowed in the firewall.
- the console does not connect - the machine needs a VNC graphics device; the
  container must run with `--network host`.
- the text console stays empty - press Enter for a login prompt; only one
  client can be connected at a time; the guest needs a console on `ttyS0`.
- a machine from a Debian 12 cloud image comes up as `localhost` without a
  network - it was created before the cloud-init CD-ROM moved to virtio-scsi
  (the Debian 12 cloud kernel has no SATA driver); create it again.
- a snapshot of a running UEFI machine fails - libvirt supports internal
  snapshots of UEFI machines only when they are shut off.

## Features

**Overview**

- dashboard: machine table with state, guest IPs and live CPU, memory and
  disk use; live charts of host CPU and memory; host details (CPU model,
  memory)
- starred machines in the menu, a machine page with live charts (CPU,
  memory, disk and network throughput), disks, interfaces and screen preview
- usage history: `bin/cron.php` records machine and host usage every minute;
  the charts switch between live, 1 h, 6 h, 24 h, 7 and 30 days (minute
  values kept 48 h, hourly averages and maxima 90 days, see `$stats_history*`
  in `config-default.php`), also `GET /domains/{name}/history` in the API
- tags on machines (e.g. `web`, `production`, `team-a`): shown in the
  machine table, which filters by a tag; set on the machine page or with the
  API (`PUT /domains/{name}/tags`, `GET /domains?tag=`)
- five looks chosen in the profile (Classic, Graphite, Amber, Terminal, Neon;
  default `$ui_theme` in `config.php`), each in a light and a dark mode
  (system preference or the icon in the menu); interface in English, German,
  Norwegian (bokmål), Polish, Spanish and Ukrainian

**Machines**

- power actions: start, shutdown, reboot, pause/resume, force stop, hard
  reset, save state to disk (restored by the next start)
- editing: maximum and current memory (balloon, changed live), CPU topology
  (sockets, cores, threads) and model, current vCPUs (hot-plug) and pinning to
  host CPUs (both live), CD/DVD medium, boot order, rename
- disks: add a new one or attach an existing volume (virtio, SCSI or SATA bus,
  cache mode), grow (also while running), detach (optionally deleting the
  file), I/O limits (MB/s, IOPS); network interfaces also get bandwidth limits
  - limits change live; network interfaces: add, switch network (live) or model, detach -
  devices are hot-plugged into running machines
- network interfaces connect to a libvirt network, a host bridge (machine in
  the LAN) or directly to a host interface (macvtap) - in both wizards and
  on the edit page; host bridges and interfaces are listed for local
  connections
- firmware (BIOS, UEFI, UEFI with Secure Boot) and the emulated TPM of an
  existing machine (shut off)
- title and description of a machine (shown in the machine table and on its
  page, also in the API)
- hardware: video model, sound, watchdog, virtio-rng, VNC password (passed to
  the browser console automatically), shared host folders (virtiofs, for
  administrators)
- XML definition editor for administrators (checked against the libvirt
  schema)
- host device passthrough for administrators: USB (by vendor and product,
  also live) and PCI devices (next start, needs IOMMU)
- migration to another hypervisor for administrators (live for a running
  machine, optionally copying the disks; the definition for a shut off one)
  as a background job with progress, checked first on the destination: free
  memory, networks and host bridges, storage pools for the disk files, the
  processor (vendor and model with the host CPU passed through) and a machine
  of the same name - errors stop it unless overridden, warnings are shown
- cloning in the background with a choice per disk (copy, share the same
  file, leave out) and deleting machines with a choice of disks; disks used
  by other machines are protected
- snapshots: create, revert, delete; automatic snapshots hourly, daily or
  weekly with retention (keep the newest N)

**Consoles**

- graphical console (noVNC) with key combinations (Ctrl+Alt+Del,
  Ctrl+Alt+F1...), full screen and "type text" (sends text as key presses,
  e.g. a password - a shared clipboard needs an agent in the guest), SPICE to
  VNC switch
- text (serial) console in the browser (xterm.js)

**New machines**

- from cloud images with cloud-init: Ubuntu, Debian, AlmaLinux, Rocky Linux
  out of the box, an editable catalog synchronized from GitHub; user with SSH
  keys (saved keys selectable) and/or password, sudo with or without a
  password, hostname, disk size, static IP address with gateway and DNS, and
  your own `#cloud-config` or script added to it - ready to log in within a
  minute
- from ISO (any pool; ISO images can be downloaded from a URL in the
  background), by importing an existing disk, or by network boot (PXE);
  BIOS or UEFI with optional Secure Boot, emulated TPM 2.0; operating system
  profiles fill in recommended values - Windows 10/11/Server get Hyper-V
  enlightenments, a local time clock and either the virtio-win drivers ISO as
  a second CD-ROM (virtio disk and NIC) or a SATA disk and e1000e NIC

**Backups and import**

- backups: full copies of a machine (definition and disks) to the backup
  directory, also of running machines (disks frozen for the copy, consistent
  with the QEMU guest agent), on demand or on a schedule with retention;
  restored as a new machine, also after the original was deleted
- import from VMware, VirtualBox or Hyper-V: an OVA (memory, vCPUs, disks
  and firmware from the OVF) or a disk image (VMDK, VHDX, VHD, VDI, qcow2,
  raw) - uploaded in the browser, downloaded from a URL or taken from a
  storage pool; disks are converted to qcow2, Windows gets SATA disks and an
  e1000e network card so it boots without virtio drivers

**Storage and networks**

- storage pools: create (directory, NFS share, existing LVM volume group,
  iSCSI target, whole disk, ZFS pool, Ceph RBD - only the types the
  hypervisor supports are offered), remove (files are kept), start/stop, autostart, refresh; volumes: create,
  grow, copy or move to another pool (in the background), delete - volumes in
  use are protected; downloaded cloud images can be moved to another pool from
  the catalog page
- networks: create (NAT, routed, isolated) and delete, start/stop, autostart,
  DHCP range and static IP addresses per MAC (changed live), DHCP leases

**Administration**

- users with roles (admin, operator, auditor, viewer, localadmin, user),
  machine owners and quotas per hypervisor (machines, vCPUs, memory, disk),
  personal SSH keys, LDAP / Active Directory login with roles from groups,
  login lockout, CSRF protection, read-only connections
- several hypervisors (local or `qemu+ssh://`) switchable in the menu; added,
  tested and removed by administrators on the *Connections* page (or fixed in
  `config.php`)
- *Cluster* page (with more than one hypervisor): a tile per host (online,
  machines, CPU and memory use, memory assigned to running machines, storage
  pools) and one table of the machines of all hypervisors, filtered by tag
- evacuating a host for maintenance: a plan sends every running machine
  (optionally also shut off ones) to the host with the most free memory that
  passes the migration checks; after confirmation the migrations run one after
  another as background jobs, machines without a suitable host stay
- REST API with per-user tokens (same permissions as the user's role)
- background task queue with progress bars, action log with rotation

**Monitoring**

- notifications to ntfy, Slack/Mattermost, Microsoft Teams, Discord, any
  JSON webhook or e-mail (SMTP): failed background tasks and schedules,
  crashed machines, low space in storage pools or the backup directory, new
  releases
- Prometheus metrics (`metrics.php`): hosts, machines (CPU, memory, disk and
  network counters, state, tags), storage pools, backups and background jobs

## Screenshots

Each screenshot shows another of the five looks (chosen per user in the
profile, all with a light and a dark mode).

| | |
|---|---|
| ![Dashboard](.github/screenshots/hypervisor.png) | ![Machine details](.github/screenshots/vm-details-dark.png) |
| **Dashboard** (Classic) - machine table with live CPU, memory and disk use, tags with a filter, host charts | **Machine page** (Graphite, dark) - actions, live charts, disks, interfaces, snapshots, backups |
| ![Browser console](.github/screenshots/console.png) | ![Text console](.github/screenshots/text-console.png) |
| **Console** - noVNC with key combinations and "type text" | **Text console** - the serial port in the browser |
| ![Editing a machine](.github/screenshots/edit.png) | ![Cloud images](.github/screenshots/cloud.png) |
| **Editing** (Amber) - title, disks, interfaces, host devices, memory and CPU topology | **Cloud images** - a new machine with cloud-init, static address and own `#cloud-config` |
| ![Backups](.github/screenshots/backups.png) | ![Import](.github/screenshots/import.png) |
| **Backups** (Neon, dark) - restore as a new machine, also of deleted machines | **Import** - OVA, VMDK, VHDX and other disk images from VMware, VirtualBox or Hyper-V |
| ![Users and roles](.github/screenshots/users.png) | ![Notifications](.github/screenshots/notifications.png) |
| **Users** (Amber, dark) - roles, LDAP accounts, quotas | **Notifications** (Graphite) - ntfy, Slack, Teams, Discord, JSON webhooks, e-mail |
| ![Networks](.github/screenshots/networks.png) | ![Cloud image catalog](.github/screenshots/catalog.png) |
| **Networks** (Terminal, dark) - NAT/routed/isolated networks, DHCP range, static addresses, leases | **Catalog** (Graphite) of cloud images, synchronized from GitHub |
| ![Background tasks](.github/screenshots/jobs.png) | ![Action log](.github/screenshots/action-log.png) |
| **Background tasks** (Classic, dark) with progress | **Action log** - who did what and when |

![Looks](.github/screenshots/looks.png)

**Looks** - Graphite, Amber (dark), Terminal (dark) and Neon on the dashboard.

## Requirements (without Docker)

- PHP >= 8.2 with the libvirt and SQLite extensions (Debian/Ubuntu:
  `php-libvirt-php`, `php-sqlite3`); `php-ldap` for LDAP login
- `qemu-utils` (`qemu-img`) for importing VHDX images
- composer
- access to the libvirt socket (the PHP user must be in the `libvirt` group)
- for the browser console: nginx, websockify and noVNC (see Deployment)
- for cloud images: `xorriso` (or `genisoimage`), `virsh` (`libvirt-clients`)
  and the PHP curl extension; `virsh` is also used for renaming, network
  updates and saved states, `virt-xml-validate` (`libvirt-clients`) by the XML
  editor
- on the KVM host, for the matching features: `ovmf` (UEFI), `swtpm` (TPM),
  `nfs-common` (NFS pools), IOMMU enabled (PCI passthrough)

## Development setup

The built-in server runs as your user, which must be in the `libvirt` group
(`sudo usermod -aG libvirt $USER`, then log in again) to manage
`qemu:///system`.

```sh
composer install
mkdir -p templates_c configs cache
cp config-default.php config.php
php -r 'echo password_hash("your-password", PASSWORD_DEFAULT), PHP_EOL;'
# paste the hash into $auth_password_hash in config.php - this account becomes
# the first administrator, further users are managed in the panel
# (lost the password later? put a new hash there and run: php bin/set-password.php)
php -d extension=libvirt-php -S 127.0.0.1:8099
# background jobs (image downloads, clones), snapshot schedules and cleanup;
# on a server this runs every minute from systemd/Docker, here keep it running:
php -d extension=libvirt-php bin/cron.php --loop
```

The built-in server is for development only; the browser console is not
available there.

### Enabling the libvirt extension

On Ubuntu the module and its ini file are in separate packages:

```sh
sudo apt install php-libvirt-php php8.5-libvirt-php    # use your PHP version
sudo phpenmod libvirt-php
```

If `php-libvirt-php` is not available, enable the module manually:

```sh
echo "extension=libvirt-php.so" | sudo tee /etc/php/8.5/mods-available/libvirt.ini
sudo phpenmod libvirt
```

## Deployment

### nginx on the host

```sh
sudo deploy/install.sh
```

The nginx configuration also routes `api.php/v1/...` (PATH_INFO) and passes the
`Authorization` header. The script installs nginx, php-fpm, websockify and noVNC, copies the panel to
`/var/www/php-virt-manager`, creates `config.php` with a random password
(printed at the end), a self-signed TLS certificate, a dedicated php-fpm pool
running with the `libvirt` group (and adds `www-data` to that group, which
polkit requires), a systemd unit for websockify and a systemd
timer running `bin/cron.php` every minute (background jobs, snapshot schedules,
usage history, log rotation).

Defaults: HTTPS on port 8443 (HTTP 8090 redirects), websockify on
127.0.0.1:6080. Override with environment variables `APP_DIR`, `HTTPS_PORT`,
`HTTP_PORT`, `WS_PORT`, `PHP_VERSION`. Re-running the script updates the
application and keeps `config.php`, the certificate and `data/`.

### Docker

See [Quick start with Docker](#quick-start-with-docker) above.

### Apache

`.htaccess` blocks internal files and directories (requires
`AllowOverride All`). The browser console needs a websocket proxy and is
supported only with the nginx configuration from `deploy/`.

## Configuration

See `config-default.php`: time zone (default: the system zone), libvirt
connections (`$connections`, each can be read-only), first administrator,
login lockout (`$login_max_attempts`, `$login_lock_seconds`), LDAP login
(`$ldap_*`), default look (`$ui_theme`), data directory, backup directory
(`$backup_dir`), notifications (`$notify_space_percent`, SMTP `$smtp_*`),
action log rotation, usage history (`$stats_history*`), console settings, the
update check and the cloud image catalog (`$cloud_catalog_url`,
`$cloud_catalog_auto_sync`, `$cloud_images`). Older `config.php` files keep
working: missing settings get their defaults.

### Remote hypervisors

Administrators add connections such as `qemu+ssh://root@kvm2.example.com/system`
on the *Connections* page (*Test* checks them with `virsh`). SSH connections
use the key of the panel user: `www-data` on a host install, inside the
container for Docker (mount a key, e.g. `-v /srv/pvm-ssh:/var/www/.ssh:ro`
with `id_ed25519` and `known_hosts`); `?no_verify=1` in the URI skips the host
key check. Consoles work only for local connections.

### Users and roles

| Role         | Permissions |
|--------------|-------------|
| `user`       | only the machines they own: power actions, snapshots, consoles, editing; creates new machines (wizard, cloud images, clones of own machines) within the quotas, saved SSH keys |
| `localadmin` | like `user`, and may also delete the machines they own |
| `viewer`     | read-only access to all machines, storage and networks, starring machines |
| `auditor`    | like `viewer`, plus the action log and the list of users (read-only) |
| `operator`   | power actions, snapshots, consoles, creating, editing and cloning all machines, saved SSH keys |
| `admin`      | everything, including deleting machines, the XML editor, host device passthrough, storage pools and networks, the cloud image catalog, users, owners, quotas and the action log |

**Owners.** A machine created by a `user` or `localadmin` becomes theirs; an
administrator assigns or changes the owner on the machine page (*Owner*).
Machines of other users look like missing ones to them (also in the API).
Ownership follows a rename or a migration and goes away with the machine.

**Quotas** are set per user on the *Users* page: number of machines, vCPUs
(maximum), memory (MB, maximum) and disk (GB, capacity of the disks, without
CD-ROMs). They apply to each hypervisor separately; an empty field means no
limit. Creating, cloning, changing resources, adding or growing disks is
refused when it would exceed a quota. Quotas apply only to the roles `user`
and `localadmin`.

### LDAP / Active Directory login

Needs the PHP ldap extension (`php-ldap`, included in the Docker image and
installed by `deploy/install.sh`). Enable it with the `$ldap_*` settings in
`config.php`:

```php
$ldap_enabled = true;
$ldap_uri = 'ldaps://ldap.example.com';
$ldap_bind_dn = 'cn=pvm,ou=services,dc=example,dc=com';  // empty = anonymous search
$ldap_bind_password = '...';
$ldap_base_dn = 'ou=people,dc=example,dc=com';
$ldap_user_filter = '(uid={username})';    // Active Directory: '(sAMAccountName={username})'
$ldap_group_roles = [
    'cn=pvm-admins,ou=groups,dc=example,dc=com' => 'admin',
    'cn=pvm-operators,ou=groups,dc=example,dc=com' => 'operator',
];
$ldap_default_role = '';                   // role for users in none of the groups, '' = no access
```

- Accounts created in the panel with a local password always log in locally
  (keep at least one local administrator). Any other username is looked up in
  the directory with the service account, then the password is checked by a
  bind as that user.
- On the first successful login the panel creates the account (marked *LDAP*
  on the *Users* page); administrators can also create LDAP accounts in
  advance, e.g. to assign machines. The password is never stored in the panel.
- Groups are read from `memberOf` (`$ldap_group_attribute`) and, when
  `$ldap_group_filter` is set (e.g. `(member={dn})` or `(memberUid={username})`),
  from a group search under `$ldap_group_base_dn`.
- With `$ldap_group_roles` set, the role is updated on every login from the
  first matching group, users in none of them get `$ldap_default_role`. With an
  empty mapping new accounts get `$ldap_default_role` and administrators set
  the role in the panel.
- Use `ldaps://` or `$ldap_starttls = true`; on `ldap://` passwords travel in
  clear text. A server error is written to the action log and is not counted as
  a failed login. API tokens of an LDAP account keep working until they are
  revoked or the account is deleted in the panel.

## Backups

A backup is a directory `$backup_dir/<connection>/<machine>/<date>/` with the
definition (`domain.xml`), the disks (`vda.qcow2`, ...) and `manifest.json`.
Disks are read through libvirt (`virsh vol-download`), so remote hypervisors
and the Docker image work the same way.

- **Running machines keep running.** Their disks get a temporary external
  snapshot for the duration of the copy, then it is merged back
  (`virsh blockcommit --pivot`). With the QEMU guest agent in the machine the
  file systems are frozen first (*consistent*), otherwise the copy is like
  after a power cut (*crash-consistent*).
- **Where:** `$backup_dir` in `config.php` (default `data/backups`). Backups
  are full copies - use a separate disk or an NFS share. Docker: mount it, e.g.
  `-v /srv/pvm-backups:/app/data/backups`.
- **Schedules:** on the machine page (*Backups* section) hourly, daily or
  weekly with the number of backups to keep; manual backups are never removed
  automatically.
- **Restore:** on the *Backups* page, also for machines deleted since. The
  backup becomes a new machine with new MAC addresses in the chosen storage
  pool; CD/DVD images that no longer exist are ejected. UEFI variables and TPM
  state are not part of a backup.
- Not supported: network disks (RBD, iSCSI URLs) and disks with a backing file.

## Import

*+ Import (OVA, VMDK...)* in the menu (roles operator and admin) or
`POST /import` in the API.

- The file type is recognized by its content: an OVA is unpacked (only the
  OVF and the disks it lists), its OVF gives memory, vCPUs, the disk order,
  Windows or not, and UEFI; fields filled in the form take precedence.
- Disks are uploaded to the storage pool and copied into
  `<name>-disk<N>.qcow2`; libvirt converts VMDK, VHD and VDI on the
  hypervisor (remote hosts work too). VHDX is converted with `qemu-img` on the
  panel host first (`qemu-utils`, included in the Docker image).
- Browser uploads go through nginx without buffering (`deploy/nginx.conf.in`)
  into `data/tmp`, limited to 256 GB by the php-fpm pool; for very large files
  copy them into a pool directory and choose *File in a storage pool* (VHDX
  this way is not supported, libvirt does not recognize it).

## Notifications

Administrators add channels on the *Notifications* page and choose the
events for each; *Test* sends a message at once.

| Channel | Address |
|---------|---------|
| ntfy | topic URL, e.g. `https://ntfy.sh/my-topic` (title and priority as headers) |
| Slack, Mattermost, Discord | incoming webhook URL |
| Microsoft Teams | URL of a *Post to a channel when a webhook request is received* workflow (Adaptive Card) |
| JSON | any URL; receives `{"event", "title", "message", "host", "time"}` |
| E-mail | addresses separated by commas; SMTP server in `config.php` (`$smtp_host`, `$smtp_port`, `$smtp_security` = `starttls`/`ssl`/`none`, `$smtp_user`, `$smtp_password`, `$smtp_from`) |

Failed background tasks and schedules are sent when they happen. Crashed
machines (all connections), free space below `$notify_space_percent` (default
10 %) in a storage pool or the backup directory, and a new release are checked
by `bin/cron.php` every minute; each is reported once and again only after it
was cleared and comes back. Delivery problems are shown on the page and in the
action log.

## Prometheus metrics

`metrics.php` serves the metrics of all connections in the Prometheus text
format. It needs an API token (profile → API tokens) of a role that sees the
hosts (viewer or higher):

```yaml
scrape_configs:
  - job_name: php-virt-manager
    scheme: https
    metrics_path: /metrics.php
    authorization: {type: Bearer, credentials: pvm_...}
    tls_config: {insecure_skip_verify: true}   # self-signed certificate
    static_configs: [{targets: ['panel.example.com:8443']}]
```

| Metric | Labels |
|--------|--------|
| `pvm_up`, `pvm_host_cpus`, `pvm_host_memory_bytes`, `pvm_host_cpu_usage_percent` | `conn` (`type` for memory) |
| `pvm_domain_info` (tags), `pvm_domain_state`, `pvm_domain_running`, `pvm_domain_vcpus`, `pvm_domain_memory_bytes`, `pvm_domain_memory_used_bytes` | `conn`, `domain` |
| `pvm_domain_cpu_seconds_total`, `pvm_domain_disk_read_bytes_total`, `pvm_domain_disk_written_bytes_total`, `pvm_domain_network_receive_bytes_total`, `pvm_domain_network_transmit_bytes_total` (running machines) | `conn`, `domain` |
| `pvm_pool_capacity_bytes`, `pvm_pool_allocation_bytes`, `pvm_pool_available_bytes` | `conn`, `pool` |
| `pvm_backups`, `pvm_backup_last_timestamp_seconds`, `pvm_backup_size_bytes` | `conn`, `domain` |
| `pvm_jobs` | `status` |

Example: CPU use of a machine in % of one core -
`rate(pvm_domain_cpu_seconds_total{domain="web-01"}[5m]) * 100`; machines
without a backup in the last 2 days -
`time() - pvm_backup_last_timestamp_seconds > 172800`.

## Cloud images

Base images are downloaded by an administrator (Cloud images page) into a
storage pool as `cloud-<name>.qcow2`. A new machine gets a full copy of the
image grown to the requested size and a small `<name>-seed.iso` with the
cloud-init configuration (NoCloud); the ISO is deleted together with the
machine.

Under *Network address and additional cloud-init configuration* in the form
(or the API fields `ip`, `gateway`, `dns`, `user_data`):

- a static address (`192.168.122.50/24`, IPv4 or IPv6) goes into a
  `network-config` (version 2) for the first Ethernet interface, empty means
  DHCP;
- additional configuration is a `#cloud-config` document or a script starting
  with `#!`. It is sent as a second part of the user-data: lists such as
  `packages`, `runcmd` and `write_files` are appended to the panel's, settings
  made by the panel (user, hostname, guest agent) are kept.

### Cloud image catalog

The list of images lives in [`cloud-images.json`](cloud-images.json):

```json
{"version": 1, "images": [
  {"key": "debian-13", "label": "Debian 13", "url": "https://cloud.debian.org/.../debian-13-genericcloud-amd64.qcow2"}
]}
```

The panel starts with the copy shipped with it and synchronizes from
`$cloud_catalog_url` (default: the same file on GitHub,
`https://raw.githubusercontent.com/spidero/php-virt-manager/master/cloud-images.json`)
with the *Synchronize now* button and once a day from `bin/cron.php`
(`$cloud_catalog_auto_sync = false` turns that off). Point the URL to your
own file (a fork, a gist, an internal server - `https://` only) to manage
the list centrally.

Administrators edit the catalog on *Cloud images → Edit catalog*: add own
images, change the name or URL, disable entries. Synchronization only adds
new images and updates entries that were not edited in the panel - nothing
is removed; entries from the list can be disabled, own entries also deleted.
A disabled image that is already downloaded stays usable in the wizard.
Fixed entries can still be added in `config.php` (`$cloud_images`, same
format as before).

Files are copied into pools with `virsh vol-upload`, because the web server
cannot write to pool directories and `libvirt_stream_send()` of libvirt-php
0.5.x sends corrupted data.

## REST API

JSON API with personal tokens (created in the profile, same permissions as
the user's role): machines, power actions (including reset and saving the
state), snapshots, cloning and machines from cloud images as background
jobs, saved SSH keys, networks and pools.

```sh
curl -H "Authorization: Bearer pvm_..." https://panel.example.com:8443/api.php/v1/domains
```

- Guide with examples (curl, shell, Python, Ansible): [doc/api.md](doc/api.md)
- OpenAPI 3.1 specification: [doc/openapi.yaml](doc/openapi.yaml)

## Console

The console works for machines with VNC graphics. Machines using SPICE show a
"switch to VNC" action which rewrites the persistent definition (SPICE agent
channel and USB redirection are removed); the change takes effect after the
machine is shut down and started again. Each console opening creates a
one-hour token; the websocket proxy additionally requires a logged in session.

A toolbar above the console (and the machine page) sends key combinations
such as Ctrl+Alt+Del or Ctrl+Alt+F2 without disconnecting.

The **text console** is a serial terminal in the browser
([xterm.js](https://xtermjs.org/), MIT, bundled in `assets/vendor/xterm`):
the machine's serial port listens on `127.0.0.1:7100-7999` (one port per
machine, assigned by the panel) and websockify forwards it with the same
tokens. Machines created from cloud images have it; for others enable it on
the edit page (after a restart). Notes: only one client can be connected at
a time, `virsh console` does not work for such a machine (it needs a pty
serial port), and local users of the host can reach the port, like the VNC
port of a machine.

## Development

```sh
composer install
vendor/bin/phpstan analyse
vendor/bin/phpunit
php bin/i18n-strings.php de     # untranslated strings of a language
```

Translations live in `lang/<code>.php` (English source strings as keys); a new
language is added to `LANGUAGES` in `lib/i18n.php`. Tests check that every
language is complete and keeps the `%s`/`%d` placeholders.

`composer install` also copies the Bootstrap CSS to `assets/css/` (the
`vendor/` directory is not served).

`stubs/libvirt.stub.php` declares the libvirt extension API for static
analysis. CI (GitHub Actions) runs lint, PHPStan, PHPUnit, a translation check and a
Docker image build; once they pass, pushes to `master` and `v*` tags publish
the image to `ghcr.io`.

## Security notes

- The panel controls machines on `qemu:///system`; use HTTPS and a strong
  password, do not expose it to untrusted networks.
- VNC and the text consoles listen on 127.0.0.1 only; remote access goes
  through the authenticated websocket proxy. Local users of the host can reach
  these ports.
- The XML editor and host device passthrough are limited to administrators:
  both can give a machine access to host resources.
- LDAP: use `ldaps://` or `$ldap_starttls`, otherwise passwords travel in clear
  text to the directory server; keep at least one local administrator.
- API tokens act with the role of their owner - also for `metrics.php`; give
  Prometheus a token of a `viewer` account.
- Backups contain full disk copies: keep `$backup_dir` readable only by the
  panel user (the default `data/backups` is), and protect NFS shares used
  for it.
- Import accepts uploads up to 256 GB on `import.php` only (operators and
  administrators); other pages keep the nginx default limit.
- Report vulnerabilities privately, see [SECURITY.md](.github/SECURITY.md).

## Contributing and contact

Ideas, bug reports and questions are welcome on GitHub - the panel shows the
same links in a box on the dashboard:

- [suggest a feature](https://github.com/spidero/php-virt-manager/issues/new?template=feature_request.yml)
- [report a bug](https://github.com/spidero/php-virt-manager/issues/new?template=bug_report.yml)
- [report a security issue privately](https://github.com/spidero/php-virt-manager/security/advisories/new)
- pull requests: see [CONTRIBUTING.md](.github/CONTRIBUTING.md)
- support the project: [GitHub Sponsors](https://github.com/sponsors/spidero)
  (a voluntary donation to the author)

## License

php-virt-manager is free software: you can redistribute it and/or modify it
under the terms of the GNU General Public License as published by the Free
Software Foundation, either version 3 of the License, or (at your option) any
later version. See [LICENSE](LICENSE).
