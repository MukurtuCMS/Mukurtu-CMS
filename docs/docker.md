# Running Mukurtu CMS in a container

This is the reference for running the Mukurtu CMS container image: what it
needs, every setting you can change, and how to operate it. For *how the image
is built and why*, see [docker-build.md](docker-build.md).

> **Preview.** The container image is new in 4.0.12-r1. It has passed its automated
> tests and a full trial on a cloud server, but few sites run it yet, and the
> examples and settings may change in later releases; the release notes will say
> how. Mukurtu publishes feature updates monthly, each with a new image, and aims to
> publish a new image within 3 business days of a high or critical security advisory.
> A site gets those fixes only when you upgrade it to the new image. Not yet tested:
> HTTPS with a real domain, and mail through a real provider.
> Keep backups, and report problems in [GitHub issues](https://github.com/MukurtuCMS/Mukurtu-CMS/issues).

- [Quick start](#quick-start)
- [A production checklist](#a-production-checklist)
- [Images and tags](#images-and-tags)
- [What the container does](#what-the-container-does)
- [Settings (environment variables)](#settings-environment-variables)
- [Secrets](#secrets)
- [Volumes and permissions](#volumes-and-permissions)
- [Behind a reverse proxy](#behind-a-reverse-proxy)
- [Sizing memory](#sizing-memory)
- [Mail](#mail)
- [Upgrades and backups](#upgrades-and-backups)
- [Running commands](#running-commands)
- [Hosting many sites](#hosting-many-sites)
- [Hosting providers](#hosting-providers)
- [Reading the start-up log](#reading-the-start-up-log)
- [Troubleshooting](#troubleshooting)
- [Building the image yourself](#building-the-image-yourself)

## Quick start

You need Docker with the Compose plugin. To check, run `docker compose version`: it
prints a version number. If it doesn't, install the plugin; see Docker's
[Install Docker Engine](https://docs.docker.com/engine/install/). On Ubuntu, the
`docker.io` package doesn't include it; `apt-get install docker-compose-v2` adds it.

The ready-to-run examples are in [`examples/docker/`](../examples/docker). Get the ones
for the release you run, such as 4.0.12-r1:

```
git clone --depth 1 --filter=blob:none --sparse --branch 4.0.12-r1 https://github.com/MukurtuCMS/Mukurtu-CMS.git mukurtu-docker
cd mukurtu-docker && git sparse-checkout set examples/docker
```

(or download that release's source code as a ZIP from GitHub).

**Try it (two minutes).** The `minimal` example needs nothing prepared:

```
cd examples/docker/minimal
docker compose up -d
docker compose logs -f mukurtu
```

The first start installs Mukurtu into the empty database, which takes a few minutes; the
log ends with `[mukurtu] starting`. Then open `http://localhost:8080` and sign in as
`admin` with the password `Mukurtu-Test-1`. Use that exact address: `http://127.0.0.1:8080`
answers `400 Bad Request`, because the address is not in `MUKURTU_TRUSTED_HOSTS`. Its
passwords are throwaway.

**Run a site properly.** The `single-site` example keeps the passwords in secret files and
hardens the container. Copy it out of the download into a folder of its own first.
`/opt/mukurtu` suits a server (it needs `sudo` if you aren't `root`); on your own computer,
any folder works. That folder holds the site's settings, passwords and your own modules,
but no Mukurtu code, which is in the image. Keep it and back it up; you can delete the
download afterwards.

```
cp -r examples/docker/single-site /opt/mukurtu    # from the mukurtu-docker folder
cd /opt/mukurtu
./generate-secrets.sh        # creates .env and secrets/ with random passwords
# edit .env: the image version, the host name, the admin email
docker compose up -d
```

It prints the admin password. For a real site, put a reverse proxy that provides HTTPS in
front of port 8080 and set `MUKURTU_HOST` to the site's domain; see [Behind a reverse
proxy](#behind-a-reverse-proxy). To host several sites on one machine, use `multi-tenant`
([Hosting many sites](#hosting-many-sites)). The three examples are described in
[`examples/docker/README.md`](../examples/docker/README.md).

For step-by-step instructions on a hosting provider's server, see [Hosting
providers](#hosting-providers).

## A production checklist

A site that holds real community material needs more than a running container. Before
you go live, make sure each of these is in place. The image doesn't do them for you.

1. **Backups run automatically, are copied off the server, and you have restored
   one.** In the `single-site` example, `backup.sh` backs up everything and can run
   every night; see its [README](../examples/docker/single-site/README.md#backups). For
   other setups, back up the database, both volumes, the `custom` folder, and the
   `secrets` folder and `.env`; see [Upgrades and backups](#upgrades-and-backups). Keep copies
   somewhere other than the server: if the server or the hosting account is lost, so
   are the backups on it. A backup holds every restricted item and all the site's
   passwords, so keep copies only on encrypted storage, such as a Mac with FileVault
   turned on. Test one by restoring it into a second project ([Moving a site to another
   host](#moving-a-site-to-another-host)).
2. **Someone applies updates.** The image never updates itself. A security release
   protects the site only after someone changes `MUKURTU_IMAGE` and restarts it; see
   [Upgrades and backups](#upgrades-and-backups). To hear about releases, open the
   [Mukurtu CMS repository](https://github.com/MukurtuCMS/Mukurtu-CMS) on GitHub and
   click **Watch > Custom > Releases**. Drupal's own update instructions don't apply:
   the site can't change its own code, so a security fix for Drupal or Mukurtu always
   arrives as a new image. The server needs updates too: Ubuntu installs
   security updates automatically, and when you sign in and see `System restart
   required`, restart the server.
3. **The site uses HTTPS on its domain.** See [Behind a reverse
   proxy](#behind-a-reverse-proxy), or use the `multi-tenant` example, which gets
   certificates automatically ([Hosting many sites](#hosting-many-sites)).
4. **Only the ports you need are open.** Sign in to the server with an SSH key, not a
   password, and allow only SSH (22), HTTP (80), and HTTPS (443) in your hosting
   provider's firewall. Don't change `127.0.0.1:8080` in the `single-site` example to
   `8080:8080`: Docker opens published ports past the server's own firewall (`ufw`),
   so the site would be reachable without HTTPS.
5. **Mail works.** Request a password reset for your own account and check that the
   email arrives; see [Mail](#mail).
6. **The disk can't fill up unnoticed.** The `single-site` and `multi-tenant` examples
   keep at most 50 MB of log per container; if you write your own Compose file, copy
   their `logging` settings. Uploads keep growing, so set an alert for when the disk
   is 80% full. Most hosting providers offer one, such as DigitalOcean Monitoring.
7. **You'll know when the site is down.** Set up an uptime check that loads the home
   page and emails you when it fails. Most hosting providers offer one, or use an
   external service.
8. **Someone updates the modules and themes you added.** Code in the `custom` folders
   isn't covered by the image's security checks or by Mukurtu's image releases. Watch
   each project's page on Drupal.org for security releases, and replace its folder when
   one comes out; see [Adding modules and themes](#adding-modules-and-themes).

## Images and tags

Images are published to `ghcr.io/mukurtucms/mukurtu` for `linux/amd64` and
`linux/arm64`. There is one image. It includes `ffmpeg` and `poppler-utils`, which
Mukurtu uses for video thumbnails, PDF thumbnails and PDF text search (without them
Mukurtu skips those features silently), so every tag has them. There is no variant
without them, and no setting to turn them off.

| Tag | Example | Follows |
| --- | --- | --- |
| Exact release | `4.0.5` | Never changes. |
| Image revision | `4.0.5-r1` | Never changes. A new image of the same Mukurtu release. |
| Minor | `4.0` | New patch releases and revisions of 4.0. |
| Major | `4` | New minor, patch and revision releases of 4. |
| `latest` | `latest` | Everything newer. |

**Revisions.** `4.0.5-r1` is a new image of the same Mukurtu 4.0.5, published when
something under Mukurtu needs a fix (the base image, PHP, nginx, `ffmpeg`): the Mukurtu
code is unchanged, the platform is updated. `-r2`, `-r3` follow if needed. To take
the fix, change your tag from `4.0.5` to `4.0.5-r1`; the release notes say what
changed.

**A published tag never changes.** Nothing rebuilds it, so `4.0.5` is the same image
tomorrow as today. That is why revisions exist: a fix arrives as a new tag you move
to on purpose. `4.0` follows new patch releases and revisions, `4` also follows
new minor releases, and `latest` follows everything newer; each moves only forward,
so a backport never moves it back. Pre-releases (such as `4.0.0-rc`) have only
their exact tag and never become any of those. **Pin an exact tag in production**
and upgrade on purpose.

**Development images.** A maintainer can publish an image of any commit by hand
(`4.x-dev-<commit>`, never rebuilt, and `edge`, which moves to the newest). They are
for trying unreleased code, are not releases, and never become `latest`; do not run
them in production. The full tagging and publishing rules are in
[docker-build.md](docker-build.md#publishing-and-supply-chain).

## What the container does

- Serves Mukurtu with nginx and php-fpm on **port 8080** (plain HTTP). Put a
  reverse proxy that terminates HTTPS in front of it.
- Runs as **uid 1000** (user `mukurtu`), not root. The code is read-only to that
  user.
- On start it checks its settings, waits for the database, **installs Mukurtu if
  the database is empty**, applies database updates if the site already exists,
  then serves requests. The exact sequence is in
  [docker-build.md](docker-build.md#startup-supervision-and-health).
- Runs Drupal's cron itself, every hour by default.
- Logs to the container's standard output and error: `docker logs` shows nginx
  access and error logs, PHP errors, and cron output.
- Reports health through Docker's `HEALTHCHECK`.
- Stops cleanly on `SIGTERM` (`docker stop`), normally within a few seconds.

## Settings (environment variables)

Every setting is an environment variable. Nothing is edited inside the container,
and changing a setting needs no rebuild: run `docker compose up -d`, and the
container restarts with the new value.

In the Compose examples, a setting reaches the container only if it's listed under
`environment:` in `docker-compose.yml`. Adding one to `.env` isn't enough, unless
`.env.example` already lists it.

In the tables, **Required** means the container refuses to start without it, and a
blank default means "not set".

Values are checked at start-up, and a bad value stops the container with a
message that names the variable, for example `ERROR: MUKURTU_UPLOAD_MAX must be
a size such as 128M or 1G (got '100MB')`.

A *size* is a number followed by `K`, `M`, or `G` (`512M`). A *duration* is a
number followed by `s`, `m`, `h`, or `d` (`10s`).

### Required

| Variable | Default | Description |
| --- | --- | --- |
| `MUKURTU_DB_HOST` | | Host name of the MariaDB or MySQL server (`db` in the Compose examples). |
| `MUKURTU_DB_NAME` | | Database name. Create it as `utf8mb4` (see [Database](#database)). |
| `MUKURTU_DB_USER` | | Database user. It needs all privileges on that database. |
| `MUKURTU_DB_PASSWORD` | | Database password. Also accepts [`MUKURTU_DB_PASSWORD_FILE`](#secrets). |
| `MUKURTU_TRUSTED_HOSTS` | | The host names the site answers to, separated by commas: `example.org,www.example.org`. Drupal refuses any request with a different `Host` header, which blocks host-header attacks such as poisoned password-reset links. Entries match exactly, ignoring case, and `*.example.org` trusts every subdomain. |

When the site is installed for the first time, two more are required:
`MUKURTU_ADMIN_PASSWORD` and `MUKURTU_ADMIN_EMAIL` (below). There is deliberately
no default administrator password.

### Database

| Variable | Default | Description |
| --- | --- | --- |
| `MUKURTU_DB_PORT` | `3306` | Database port. |
| `MUKURTU_DB_PREFIX` | | Prefix for table names. Leave empty unless several sites share one database. |
| `MUKURTU_DB_WAIT_TIMEOUT` | `60` | Seconds to wait for the database to accept connections at start-up before giving up. Raise it on slow storage or if the database initialises on the same `up`. |

Create the database with the `utf8mb4` character set, as Drupal recommends, so
emoji and non-Latin scripts are stored correctly:

```sql
CREATE DATABASE mukurtu CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
```

The container connects over TCP with the character set `utf8mb4`. See
[docker-build.md](docker-build.md#hosting-examples) for the server settings the
Compose files use (`READ-COMMITTED`, row-based logging, `max_allowed_packet`).

### First install and updates

| Variable | Default | Description |
| --- | --- | --- |
| `MUKURTU_AUTO_INSTALL` | `true` | If the database is empty, install Mukurtu at start-up. Set `false` to install by hand (`docker exec <container> drush site:install mukurtu`). A database that has tables but no complete Drupal install is never installed over: the container stops with an error. |
| `MUKURTU_ADMIN_USER` | `admin` | User name of the first administrator. Used only at install. |
| `MUKURTU_ADMIN_PASSWORD` | | Password of the first administrator. Required for an install, no default. Also accepts [`MUKURTU_ADMIN_PASSWORD_FILE`](#secrets). Used only at install; change it later in Mukurtu. |
| `MUKURTU_ADMIN_EMAIL` | | Email address of the first administrator. Required for an install. |
| `MUKURTU_SITE_NAME` | `Mukurtu` | Site name. Used only at install; change it later in Mukurtu. |
| `MUKURTU_SITE_EMAIL` | the administrator's email | The address the site sends mail from. Used only at install. |
| `MUKURTU_LOCALE` | `en` | Language of the installed site (a Drupal language code). Used only at install. |
| `MUKURTU_RUN_UPDATES` | `true` | At every start of an installed site, run `drush updatedb` and `drush cache:rebuild`. A new image version contains new code, and this brings the database and caches in line with it. Set `false` only if you run updates yourself, in a controlled order. |

### Security and addressing

| Variable | Default | Description |
| --- | --- | --- |
| `MUKURTU_HASH_SALT` | generated once and kept in the private volume | Secret that signs one-time login links and image-style tokens. **Set it explicitly in production** (also accepts [`MUKURTU_HASH_SALT_FILE`](#secrets)). A generated salt lives in the private volume; if that volume is lost while the database is kept, the salt changes and previously issued image URLs stop validating. |
| `MUKURTU_REVERSE_PROXY` | `false` | Set `true` when the container is behind a reverse proxy, so Drupal reads the client address, scheme, and host from `X-Forwarded-*` headers. |
| `MUKURTU_REVERSE_PROXY_ADDRESSES` | | Required when `MUKURTU_REVERSE_PROXY=true`. The proxy's IP addresses or CIDR ranges, separated by commas (`172.28.0.0/24`). Those headers are trusted **only** from these addresses. |
| `MUKURTU_BASE_URL` | `https://` plus the first entry of `MUKURTU_TRUSTED_HOSTS` | The site's public address. Only command-line tools use it: cron, and `drush`, need it to write correct links in mail and output. |

### Files

| Variable | Default | Description |
| --- | --- | --- |
| `MUKURTU_FILE_TEMP_PATH` | `/tmp` | Where uploads are written before Drupal moves them into place. An upload is held here twice while it is processed (nginx buffers it, then PHP receives a copy), so size this for **twice** the largest upload. What backs this directory is your choice: a **tmpfs** is fast but counts against the container's memory limit, while a **size-capped volume** uses disk. The directory must be writable by uid 1000. |
| `MUKURTU_CONFIG_SYNC_DIR` | `/var/www/files/private/config-sync` | Drupal's configuration sync directory. Keep it outside the web root; the default is in the private volume. |
| `MUKURTU_UPLOAD_MAX` | `100M` | Largest upload. Sets PHP's `upload_max_filesize` and `post_max_size` and nginx's `client_max_body_size` together. Reverse proxies have limits of their own (nginx's default is 1M), so raise theirs too. See [Raising the upload limit](#raising-the-upload-limit). |

### Raising the upload limit

A larger upload needs more temporary space and memory, so change these settings
together. In the Compose examples, all three are in `.env`:

| Largest upload | `MUKURTU_UPLOAD_MAX` | `MUKURTU_TMP_SIZE` | `MUKURTU_MEM_LIMIT` |
| --- | --- | --- | --- |
| 100 MB (default) | `100M` | `256m` | `1g` |
| 500 MB | `500M` | `1g` | `2g` |
| 1 GB | `1G` | `2g` | `3g` |

`MUKURTU_TMP_SIZE` and `MUKURTU_MEM_LIMIT` belong to the Compose examples, not the
image: they set the size of the `/tmp` tmpfs and the container's memory limit. If
you don't use the examples, set those in your own deployment. The memory values
are estimates; see [Sizing memory](#sizing-memory).

### Cron

| Variable | Default | Description |
| --- | --- | --- |
| `MUKURTU_CRON` | `true` | Run Drupal's cron inside the container. Set `false` if you run `drush core:cron` from outside. |
| `MUKURTU_CRON_INTERVAL` | `3600` | Seconds between cron runs. A failing run is logged and tried again at the next interval. |

### PHP

| Variable | Default | Description |
| --- | --- | --- |
| `MUKURTU_PHP_MEMORY_LIMIT` | `512M` | Memory limit of one web request. Upstream recommends 512M. Memory used by `ffmpeg` and `pdftoppm` is *not* counted here; see [Sizing memory](#sizing-memory). Use `-1` for no limit. |
| `MUKURTU_PHP_CLI_MEMORY_LIMIT` | `1G` | Memory limit for command-line PHP: install, updates, cron, and `drush`. Larger than the web limit because the installer is memory hungry. |
| `MUKURTU_PHP_MAX_EXECUTION_TIME` | `120` | Seconds a web request may run. php-fpm also stops a request after this long, and nginx waits this long for an answer. |
| `MUKURTU_PHP_MAX_INPUT_VARS` | `3000` | PHP's `max_input_vars`. Mukurtu's larger forms need more than PHP's default of 1000. |
| `MUKURTU_PHP_TIMEZONE` | `UTC` | PHP's default time zone (`Pacific/Auckland`). Each user and the site have their own time zones in Drupal; this is only the fallback. |
| `MUKURTU_OPCACHE_MEMORY` | `128` | Megabytes for the compiled-code cache. Mukurtu's code fits comfortably; raise it only if the cache fills (visible with `opcache_get_status()`). |
| `MUKURTU_OPCACHE_MAX_FILES` | `20000` | Most files opcache will hold. Must exceed the number of PHP files the site loads. |
| `MUKURTU_APCU_MEMORY` | `32M` | Shared memory for APCu, which Drupal uses to cache bootstrap and discovery data. |

### php-fpm (how many requests run at once)

php-fpm runs the PHP for page requests in worker processes. These settings decide
how many exist, and so how much memory a busy site can use and how an idle site
behaves. See [Sizing memory](#sizing-memory).

| Variable | Default | Description |
| --- | --- | --- |
| `MUKURTU_FPM_PM` | `ondemand` | Process manager. `ondemand`: no workers while idle, started on demand (lowest idle memory, the right choice for hosting many sites). `dynamic`: keeps a few spare workers ready (faster first response). `static`: always runs `MUKURTU_FPM_MAX_CHILDREN` workers. |
| `MUKURTU_FPM_MAX_CHILDREN` | `4` | Most page requests PHP serves at once. The cap on a site's PHP memory. Requests beyond it wait. |
| `MUKURTU_FPM_PROCESS_IDLE_TIMEOUT` | `10s` | `ondemand` only: how long an idle worker lives before it exits. |
| `MUKURTU_FPM_START_SERVERS` | `2` | `dynamic` only: workers started at the beginning. |
| `MUKURTU_FPM_MIN_SPARE_SERVERS` | `1` | `dynamic` only: fewest idle workers kept. |
| `MUKURTU_FPM_MAX_SPARE_SERVERS` | `3` | `dynamic` only: most idle workers kept. |
| `MUKURTU_FPM_MAX_REQUESTS` | `500` | A worker exits and is replaced after this many requests, which bounds slow memory growth. `0` disables it. |
| `MUKURTU_FPM_FILES_MAX_CHILDREN` | `2` | Cap for the separate worker pool that serves **private file downloads** (`/system/files/*`). Drupal streams private files through PHP, so each download or video range request occupies a worker for as long as the client takes to receive it. A separate pool means a few large downloads cannot stop pages loading. Raise it for a site that serves a lot of private media, together with the container's memory limit. |

### nginx

| Variable | Default | Description |
| --- | --- | --- |
| `MUKURTU_NGINX_WORKER_PROCESSES` | `1` | nginx worker processes. One is plenty: nginx is not the bottleneck for a Drupal site, and each worker uses memory. |
| `MUKURTU_NGINX_WORKER_CONNECTIONS` | `1024` | Connections per nginx worker. |
| `MUKURTU_NGINX_ACCESS_LOG` | `true` | Write nginx's access log to the container log. Set `false` to log errors only, for example behind a proxy that already logs requests. |

### Mail

Mukurtu sends mail for password resets, notifications, and digests. Set
`MUKURTU_SMTP_HOST` and the container delivers through that server; see
[Mail](#mail).

| Variable | Default | Description |
| --- | --- | --- |
| `MUKURTU_SMTP_HOST` | | SMTP server. Not set: the site cannot send mail, and a warning is logged at start-up. |
| `MUKURTU_SMTP_PORT` | `587` | SMTP port. |
| `MUKURTU_SMTP_TLS` | `starttls` | `starttls` (usual for port 587), `tls` (usual for port 465), or `off` (only for a trusted local relay). |
| `MUKURTU_SMTP_USER` | | SMTP user name. Leave empty if the server needs no authentication. |
| `MUKURTU_SMTP_PASSWORD` | | SMTP password. Also accepts [`MUKURTU_SMTP_PASSWORD_FILE`](#secrets). |
| `MUKURTU_SMTP_FROM` | | Forces the envelope sender address. Many providers only accept mail from addresses they have verified. If empty, the address Drupal supplies is used. |

### Advanced

| Variable | Default | Description |
| --- | --- | --- |
| `MUKURTU_SETTINGS_FILE` | | Absolute path of a PHP file with your own Drupal settings (a Redis cache, `$config` overrides). Mount it **read-only**; see [Your own settings](#your-own-settings). If the path is not a readable file, or the PHP user can write to the file, the container stops with an error. |
| `MUKURTU_RUN_DIR` | `/run/mukurtu` | Where the rendered configuration is written. Change it only if `/run` is not usable; it should be on a tmpfs or other writable location. |

### Used by the Compose examples only

These are read by the example Compose files, not by the container.

| Variable | Default | Description |
| --- | --- | --- |
| `MUKURTU_IMAGE` | none: required | Which image to run, in `single-site` and `multi-tenant` (set in `.env`). Pin an exact version. The `minimal` example names its image in the file. |
| `MUKURTU_HOST` | | The site's host name, passed to `MUKURTU_TRUSTED_HOSTS`. |

The `multi-tenant` example also reads `ACME_EMAIL`
(the address Let's Encrypt can reach), `HTTP_PORT` and `HTTPS_PORT` (the host ports
Caddy listens on; the example's defaults are 8088 and 8443, use 80 and 443 in production), `DB_ROOT_PASSWORD`, and for each site
`SITE_x_HOST`, `SITE_x_DB_PASSWORD`, `SITE_x_ADMIN_PASSWORD` and `SITE_x_ADMIN_EMAIL`.
`multi-tenant/.env.example` lists them, and `generate-secrets.sh` fills in the passwords.

## Secrets

Four settings can be given as a file instead of a value, by adding `_FILE` to the
name and giving the path of the file:

| Setting | File form |
| --- | --- |
| `MUKURTU_DB_PASSWORD` | `MUKURTU_DB_PASSWORD_FILE` |
| `MUKURTU_ADMIN_PASSWORD` | `MUKURTU_ADMIN_PASSWORD_FILE` |
| `MUKURTU_HASH_SALT` | `MUKURTU_HASH_SALT_FILE` |
| `MUKURTU_SMTP_PASSWORD` | `MUKURTU_SMTP_PASSWORD_FILE` |

The file form is meant for Docker and Kubernetes secrets (mounted at
`/run/secrets/<name>`). If both forms are set, the file wins. A trailing newline in
the file is ignored. The file must be readable by uid 1000.

Prefer the file form. Anyone who can run `docker inspect` on the container sees
plain environment variables, including the database password.

## Volumes and permissions

| Path in the container | Holds | Notes |
| --- | --- | --- |
| `/var/www/files/public` | Public uploads and generated image styles | Served directly by nginx. |
| `/var/www/files/private` | Private files, the generated hash salt, and the configuration sync directory | **Required.** Mukurtu's access control depends on Drupal's private file system. |

Back up both, together with the database (see [Upgrades and
backups](#upgrades-and-backups)).

Both must be writable by **uid 1000**. A fresh named volume works without any
preparation. For a bind mount, make the host directory writable by that uid:

```
sudo chown -R 1000:1000 /srv/mukurtu/files
```

If a directory is not writable, the container stops at start-up with `ERROR:
/var/www/files/private is not writable by uid 1000`, naming the path.

The code and configuration in the image are read-only, so the container can run
with `read_only: true` provided `/tmp` and `/run` are writable (the Compose
examples mount tmpfs there).

## Behind a reverse proxy

Run a proxy that terminates HTTPS and forwards to port 8080 of the container
(Traefik, Caddy, nginx, a cloud load balancer). Then:

1. Set `MUKURTU_TRUSTED_HOSTS` to the public host name(s).
2. Set `MUKURTU_REVERSE_PROXY=true` and `MUKURTU_REVERSE_PROXY_ADDRESSES` to the
   proxy's address or range, so Drupal knows the real client address and that the
   site is served over HTTPS.
3. Set HSTS and Content-Security-Policy **at the proxy**. The container sets
   `X-Content-Type-Options` and `Referrer-Policy` itself, but only the proxy
   knows the site's real scheme and origins.
4. Make sure the proxy allows uploads as large as `MUKURTU_UPLOAD_MAX`, and does
   not buffer responses for `/system/files/` (large private downloads).

## Sizing memory

A site's memory comes from a few parts. The first three are mostly fixed; the last
two grow with traffic and uploads.

| Part | Roughly | Controlled by |
| --- | --- | --- |
| nginx and the supervising scripts | about 12 MB | `MUKURTU_NGINX_WORKER_PROCESSES` |
| opcache (compiled code), shared by all workers | most of the idle footprint, up to `MUKURTU_OPCACHE_MEMORY` | `MUKURTU_OPCACHE_MEMORY` |
| APCu, shared by all workers | up to `MUKURTU_APCU_MEMORY` | `MUKURTU_APCU_MEMORY` |
| One PHP worker | up to `MUKURTU_PHP_MEMORY_LIMIT` while serving a request | `MUKURTU_FPM_MAX_CHILDREN`, `MUKURTU_FPM_FILES_MAX_CHILDREN` |
| `ffmpeg` / `pdftoppm` | **not counted in `memory_limit`** | the size of the media |

The last row is the one that surprises people. Mukurtu runs `ffmpeg` (video
thumbnails) and `pdftoppm` (PDF thumbnails) *inside the upload request*. Their
memory belongs to the container, not to the PHP process, so a container memory
limit sized only for PHP can be exceeded and the container killed in the middle of
an upload. Leave headroom: the Compose examples give each site **1 GB**
(`MUKURTU_MEM_LIMIT`).

**Measured** on a freshly installed site (details and conditions in
[docker-build.md](docker-build.md#measured-footprint)): about **90 MB** when idle,
about **145 MB** with four PHP workers serving requests at once, and **160 MB** for
`ffmpeg` extracting a thumbnail from a 100 MB 1080p video. Those are floors: a site
with real content uses more per worker, up to `MUKURTU_PHP_MEMORY_LIMIT`. The 1 GB
limit covers the worst case, roughly: idle footprint, plus one worker at its limit
(512 MB), plus `ffmpeg` (160 MB or more), plus twice the uploaded file if
`MUKURTU_FILE_TEMP_PATH` is a tmpfs (about 960 MB for a 100 MB video).

To fit more sites on a host, lower `MUKURTU_FPM_MAX_CHILDREN` (a low-traffic site
rarely needs more than 2 or 3) and keep `MUKURTU_FPM_PM=ondemand`. To make a busy
site faster, raise `MUKURTU_FPM_MAX_CHILDREN` and the container's memory limit
together.

## Thumbnails, fonts, and image formats

Mukurtu makes thumbnails of PDFs with `pdftoppm` (poppler) and of videos with
`ffmpeg`. Both are always in the image. So that PDF thumbnails look right, the image
also carries:

- **poppler-data**: the character-encoding maps that poppler needs to draw PDFs
  that use CJK or other non-Latin text without embedding the font.
- **Liberation fonts** (with `fontconfig`): metric-compatible stand-ins for
  Helvetica, Times, and Courier. Many PDFs name those fonts without embedding them;
  without a stand-in, their text is blank in the thumbnail.

Image processing supports JPEG, PNG, WebP, and **AVIF**. The image also includes
the `maxminddb` PHP extension, which Mukurtu's optional GeoIP features use.

## Your own settings

Most sites need nothing beyond the environment variables. For anything else, such
as a Redis cache backend or extra `$config` overrides, write a PHP file and set
`MUKURTU_SETTINGS_FILE` to its path. It is included **last**, so it can override
anything the image sets:

```yaml
    environment:
      MUKURTU_SETTINGS_FILE: /etc/mukurtu/settings.php
    volumes:
      - ./settings.php:/etc/mukurtu/settings.php:ro
```

```php
<?php
// settings.php
$settings['cache']['default'] = 'cache.backend.redis';
```

This file runs in every request, so whoever can write it can run code in the site.
The container therefore refuses to start if the PHP user can write to it: mount it
read-only (`:ro`) and do not make it owned by uid 1000.

The image already sets these Drupal settings, which you can override the same way:

- `enable_html5_validation` is `FALSE`, so forms are validated by Drupal on the
  server and the Status report does not warn about Drupal 12's change of default.
- `deployment_identifier` is derived from the image's `composer.lock`, so caches
  of asset URLs are invalidated when you upgrade.

## Adding modules and themes

The image comes with Mukurtu and everything it needs. You can add custom modules,
contributed modules from Drupal.org, and sub-themes of Mukurtu's theme in one of two
ways:

| Way | Use it for | When you update Mukurtu |
| --- | --- | --- |
| [Custom folders](#custom-folders) | Custom modules, sub-themes, and contributed modules that don't need Composer libraries. | Change the image version, as usual. |
| [A site image](#a-site-image) | Contributed modules that need Composer libraries. | Rebuild your site image on the new version. |

You can use both at once. The configuration and content you create with these
modules are kept in the database and the file volumes, so they're kept through an
update either way.

The code isn't in the database, though, so it has to be there every time the container
starts. If a module or theme that's turned on is missing, the container stops before it
changes anything, and the log names what's missing:

```
ERROR: the site has modules or themes turned on whose code isn't in the container: module my_module. Nothing was changed. Put the code back in the custom folders or the site image (see "Adding modules and themes" in docs/docker.md), then start the container again.
```

Put the code back and start the container again. To remove a module for good,
uninstall it in Drupal first, then delete its code.

Drupal also reads the `.info.yml` file of every module and theme it finds, including
ones that aren't turned on. If it can't read one, for example because the `type:` line
is missing, the container stops before it changes anything, and the log gives Drupal's
reason and the file:

```
ERROR: Drupal can't read these modules' or themes' .info.yml files, so the site can't start: Missing required keys (type) in modules/custom/my_module/my_module.info.yml. Nothing was changed. Fix or remove each file (see "Adding modules and themes" in docs/docker.md), then start the container again.
```

The path is the one inside the site: `modules/custom` is the `custom/modules` folder
next to `docker-compose.yml`, and `themes/custom` is `custom/themes`. Fix the file, or
remove the module or theme, and start the container again.

### Custom folders

Each Compose example has a `custom` folder that is mounted, read-only, into the site:

| Folder next to `docker-compose.yml` | Folder in the site |
| --- | --- |
| `custom/modules` | `web/modules/custom` |
| `custom/themes` | `web/themes/custom` |

In the multi-tenant example, each site has its own pair, such as `custom/site_a/modules`.

To add a module or theme:

1. Put its folder in `custom/modules` or `custom/themes`. For example, a module
   named `my_module` goes in `custom/modules/my_module`, with
   `my_module.info.yml` directly inside it.
2. Make sure the container can read the files. It runs as uid 1000, so give everyone
   read access: `chmod -R a+rX custom`.
3. Restart the container: `docker compose restart mukurtu`.
4. Turn the module on in **Extend**, or with
   `docker compose exec mukurtu drush pm:install my_module`. Turn a theme on in
   **Appearance**.

Restart the container after every change to the code. The site keeps compiled PHP in
memory, and rebuilding Drupal's caches doesn't clear it.

A contributed module can go in `custom/modules` too, if it doesn't need Composer
libraries: download it from the release's page on Drupal.org (the `tar.gz` link, not
the `composer require` command) and unpack it there:

```
cd custom/modules
curl -fsSL https://ftp.drupal.org/files/projects/coffee-2.0.1.tar.gz | tar xz
```

To check whether a module needs Composer libraries, open its `composer.json`. If its `require` section lists only `drupal/` packages, or
the module has no `composer.json`, it works from the folder. Otherwise, use a
[site image](#a-site-image). If you put one in the folder anyway,
`drush pm:install --yes` answers Drupal's warning about the missing library for you
and turns the module on without it, so the module won't work.

Keep in mind:

- Back up the `custom` folder with the database and the volumes.
- Security updates for contributed modules in these folders are yours to watch. Check
  each module's page on Drupal.org, and replace the folder when a security release
  comes out.
- The code can't be changed from inside the container, so add and update modules
  in these folders, not through Drupal.

### A site image

Some contributed modules need PHP libraries that Composer installs into the image.
Those can't go in the custom folders. Instead, build your own image on top of the
official one, with
[`examples/docker/site-image`](../examples/docker/site-image):

1. Copy the `site-image` folder next to your Compose example.
2. List the modules in its `composer-packages.txt`, one per line, such as
   `drupal/address`.
3. Build it on the exact Mukurtu version you run, and give it a name of your own:

   ```
   docker build --build-arg MUKURTU_IMAGE=ghcr.io/mukurtucms/mukurtu:4.0.12-r1 -t my-mukurtu:4.0.12-r1 .
   ```

4. Set `MUKURTU_IMAGE=my-mukurtu:4.0.12-r1` in your example's `.env` (in the
   minimal example, change the `image:` line), and run `docker compose up -d`.
5. Turn the modules on in **Extend**.

Keep your own modules and themes in the custom folders; the site image only adds
Composer packages, which go in `web/modules/contrib` and `vendor`.

**To update Mukurtu**, build the site image again on the new version, with a new
name, then change `MUKURTU_IMAGE` and run `docker compose up -d`, as in
[Upgrades and backups](#upgrades-and-backups). Each build installs the newest
release of your listed modules that works with that Mukurtu version, so a rebuild
also picks up their security updates. Composer leaves the packages that Mukurtu
already includes alone, unless a module you added needs a different version; the
build log lists every package it installs or changes.

In testing, a site image with two modules was about 170 MB larger than the official
one. You build it yourself, so it's yours to keep current. Build it on a computer with internet access; the build
downloads the packages from Drupal.org and Packagist.

## Mail

The container includes a small mail relay (`msmtp`). Set `MUKURTU_SMTP_HOST`
(and the port, security mode, user, and password) and everything Mukurtu sends goes
through that server. Use a real mail provider; mail sent straight from a server
without the right DNS records (SPF, DKIM) is usually rejected or marked as spam.

If `MUKURTU_SMTP_HOST` is not set, the site cannot send mail at all, and the
container says so in its log at every start. Password resets and notifications will
not arrive.

## Upgrades and backups

**Back up first.** An upgrade changes the database in place, and databases are not
downgraded. If the upgrade fails, or you want to go back, the backup is the only
way. The steps for a backup are below.

**Upgrade** by changing the image tag and recreating the container. If you use a
[site image](#a-site-image), build it on the new version first, and use its name:

```
# edit MUKURTU_IMAGE in .env to the new version, then
docker compose pull mukurtu
docker compose up -d mukurtu
```

At start-up the container applies database updates and rebuilds caches
(`MUKURTU_RUN_UPDATES=true`), then serves requests. The pending updates are
listed in the log (`pending database updates:`, or `none`) just before they run. Some
releases queue work for cron, such as a full search reindex: search results can be
incomplete until cron has caught up, which on a large site takes several runs (every
hour by default; see `MUKURTU_CRON_INTERVAL`). Read the
release notes: some releases must be passed through rather than
skipped. To go back, restore the backup and run the previous tag; databases are
not downgraded.

The `single-site` example includes `backup.sh`, which makes all of the backup below
while the site runs and can run every night, and `restore.sh`; see its
[README](../examples/docker/single-site/README.md#backups). The steps here are what
they do, for other setups.

**Back up** three things together, taken at the same moment if you can (stop the
site first for a consistent copy: `docker compose stop mukurtu`):

1. The database: `docker compose exec db mariadb-dump --single-transaction -u root -p mukurtu > mukurtu.sql`
   (or `docker compose exec mukurtu drush sql:dump > mukurtu.sql`).
2. The `public` volume.
3. The `private` volume.
4. The `custom` folder, if you have [added modules or themes](#custom-folders).

Keep `MUKURTU_HASH_SALT` with the backup if you set it explicitly.

Copy a volume into an archive with a throwaway container. Compose names a volume
`<project>_<name>`; `docker volume ls` shows the exact names:

```
docker run --rm -v myproject_public:/data:ro -v "$PWD":/backup alpine tar czf /backup/public.tgz -C /data .
docker run --rm -v myproject_private:/data:ro -v "$PWD":/backup alpine tar czf /backup/private.tgz -C /data .
```

## Moving a site to another host

A backup restores onto a new host, or into a new project, the same way. The test
suite runs these steps against a real site.

To restore into a second project on the same host, to test a backup or to keep the
old site running, copy the example's folder and change two lines in the copy's
`docker-compose.yml`: `name:`, which sets the volume names, and the host port in
`ports:`. If you leave `name:` unchanged, the copy uses the original site's volumes.

1. Start only the database on the new host (`docker compose up -d db`), and wait for
   it to be healthy.
2. Load the dump: `docker compose exec -T db mariadb -u root -p mukurtu < mukurtu.sql`.
3. Unpack each archive into its (new, empty) volume, and give the files to uid 1000:

   ```
   docker run --rm -v myproject_public:/data -v "$PWD":/backup:ro alpine \
     sh -c 'tar xzf /backup/public.tgz -C /data && chown -R 1000:1000 /data'
   docker run --rm -v myproject_private:/data -v "$PWD":/backup:ro alpine \
     sh -c 'tar xzf /backup/private.tgz -C /data && chown -R 1000:1000 /data'
   ```

4. Use the **same** `MUKURTU_HASH_SALT` as the old site (or restore the private
   volume, which holds a generated salt). A different salt invalidates one-time login
   links and image-style URLs that were already issued.
5. Start the site: `docker compose up -d mukurtu`. The container finds the existing
   installation, does not install over it, and applies any pending database updates.

The database name, user, and password in the new `.env` need not match the old
ones; the dump carries no credentials. `MUKURTU_TRUSTED_HOSTS` must name the new
address.

A Mukurtu site that was **not** installed from this image (on a regular server) can
move in the same way, but the test suite does not cover that case, so try it on a
copy first: dump its database, archive its `sites/default/files`
into `public.tgz` and its private files directory into `private.tgz`, and restore as
above. Set the new site's `MUKURTU_HASH_SALT` to the old `hash_salt` from
`settings.php`.

## Running commands

`docker exec` runs a command in the running container with the right environment:

```
docker compose exec mukurtu drush status
docker compose exec mukurtu drush user:login          # one-time login link
docker compose exec mukurtu drush cache:rebuild
docker compose exec mukurtu drush sql:cli
```

You can also run a one-off container. It prepares the same configuration but does
not wait for the database, install, or update:

```
docker compose run --rm mukurtu drush status
```

## Hosting many sites

Run one container per site, from the same image, each with its own environment,
database, and volumes, behind one reverse proxy that routes by host name. (This is
not Drupal's "multisite" feature, which this image does not use: here every site is a
separate, standalone container.)

[`examples/docker/multi-tenant`](../examples/docker/multi-tenant)
shows two sites behind a **Caddy** proxy that routes each domain to its site and
obtains and renews the HTTPS certificates. The sites publish no ports on the host;
only Caddy listens on 80 and 443. Each site can be upgraded, restarted, and limited
separately, and one site's failure cannot reach another's data.

Adding a site means copying a `site_*` block, adding its database to the `db_init`
config, and adding its domain to the `caddyfile` config (three lines), then `docker
compose up -d`. Caddy reads a plain configuration file and does not need access to
the Docker socket, which is why the example uses it: a proxy that discovers
containers by label (such as Traefik) must mount the socket, and anything with
access to the socket controls the host.

To try the hosting example on your own machine, use names under `.localhost`
(`a.localhost`, `b.localhost`), `HTTP_PORT=8088`, and `HTTPS_PORT=8443`, and browse to
`https://a.localhost:8443`; Caddy signs those names with its own certificate
authority, so your browser will warn. See [Sizing memory](#sizing-memory) for fitting
more sites on a host, and [docker-build.md](docker-build.md#hosting-examples) for why
the examples are laid out this way.

## Hosting providers

Step-by-step instructions for running the `single-site` example on a specific
provider. They assume you have not used Docker or a cloud server before.

### DigitalOcean droplet

A droplet is a virtual server. These steps set up one site, which you open through
a secure connection from your own computer. Making it public on a domain with
HTTPS is the last step.

Some commands run **on your computer**, and some run **on the droplet**. When you
are connected to the droplet, the prompt shows its name, such as
`root@mukurtu-1:~#`. Each step says which one to use.

**1. Make an SSH key (on your computer, once).** A key signs you in to the droplet
without a password. If `ls ~/.ssh/id_ed25519.pub` shows a file, you already have
one; skip to step 2. Otherwise, run this and press Enter at each question:

```
ssh-keygen -t ed25519
```

**2. Create the droplet.** In the DigitalOcean control panel, click **Create >
Droplets**, then choose:

- **Region:** the one nearest the people who will use the site.
- **Image:** Ubuntu 24.04 (LTS).
- **Size:** Basic, Regular, 4 GB memory and 2 CPUs. The example limits each site to
  about 1.5 GB (the site and its database), so this leaves room to run a second
  copy when you test a backup.
- **Authentication:** SSH Key. Click **New SSH Key**, and paste the output of `cat
  ~/.ssh/id_ed25519.pub` from your computer.

Click **Create Droplet**. When it's ready, copy its IPv4 address, such as
`203.0.113.10`. The steps below call it `<droplet-ip>`.

A droplet is billed until you destroy it, even when it is powered off.

**3. Connect (on your computer).**

```
ssh root@<droplet-ip>
```

The first time, it asks whether you trust the host: type `yes`. The prompt changes to
the droplet's name. You can also use **Access > Launch Droplet Console** in the
control panel.

**4. Install Docker (on the droplet).**

```
apt-get update
apt-get install -y docker.io docker-compose-v2
docker compose version
```

The last command prints a version number. Ubuntu's `docker.io` package doesn't
include Compose, which is why the second package is needed.

**5. Get the example (on the droplet).**

```
git clone --depth 1 --filter=blob:none --sparse --branch 4.0.12-r1 https://github.com/MukurtuCMS/Mukurtu-CMS.git mukurtu-docker
cd mukurtu-docker && git sparse-checkout set examples/docker
cp -r examples/docker/single-site /opt/mukurtu
cd /opt/mukurtu
rm -rf /root/mukurtu-docker
```

Your site's folder is now `/opt/mukurtu`. It holds the site's settings and passwords;
Mukurtu itself runs from the image, so the download isn't needed any more. Run every
`docker compose` command from this folder; elsewhere, it fails with `no configuration
file provided`. To come back to it after you reconnect:

```
cd /opt/mukurtu
```

**6. Set up the site (on the droplet).**

```
./generate-secrets.sh
```

It prints the admin password. To see it again later, run `cat
secrets/admin_password.txt`. Then open the settings file:

```
nano .env
```

Change two lines, and leave the rest as they are:

- `MUKURTU_IMAGE=ghcr.io/mukurtucms/mukurtu:4.0.12-r1`, an exact version, so the site
  only changes when you upgrade it.
- `MUKURTU_ADMIN_EMAIL=`, your email address.

Press **Ctrl+O** and **Enter** to save, then **Ctrl+X** to close.

**7. Start the site (on the droplet).**

```
docker compose up -d
docker compose logs -f mukurtu
```

The first start installs Mukurtu, which takes a few minutes. When the log shows
`[mukurtu] starting`, press **Ctrl+C** to stop watching. The site keeps running.

**8. Open the site (on your computer).** The example only answers on the droplet
itself, so the site isn't public yet. Connect through SSH from a new terminal window
on your computer, not on the droplet:

```
ssh -L 8080:localhost:8080 root@<droplet-ip>
```

Leave that window open, and browse to `http://localhost:8080`. Sign in as `admin`
with the password from step 6. Before you can add media, even as admin, create a
community and a protocol, and make yourself a steward of the protocol.

**9. Back up every night.** Follow Backups in the [single-site
README](../examples/docker/single-site/README.md#backups): run `./backup.sh` once, add
the nightly `crontab` line, and copy the backups to your computer with `rsync`.
DigitalOcean's own droplet backups copy the whole disk while the site is running, so
they don't replace these.

**10. Mail.** DigitalOcean blocks the usual mail ports (25, 465, and 587) on droplets,
so password resets and notifications can't be sent through most mail providers. Choose
a provider that also accepts port 2525 and set `MUKURTU_SMTP_PORT` to `2525`, or ask
DigitalOcean support to unblock the ports. See [Mail](#mail) for the settings. Until
mail works, mail errors in the log are expected.

**11. Make the site public.** Point your domain's A record at `<droplet-ip>`, then put
a reverse proxy that provides HTTPS in front of the site; see [Behind a reverse
proxy](#behind-a-reverse-proxy), or use the `multi-tenant` example, which gets
certificates automatically ([Hosting many sites](#hosting-many-sites)). In the control
panel, add a **Cloud Firewall** that allows only SSH (22), HTTP (80), and HTTPS (443)
in.

**12. Before real use**, work through [A production
checklist](#a-production-checklist).

**When something goes wrong:**

| What you see | Why, and what to do |
| --- | --- |
| `unknown shorthand flag: 'd' in -d` | Compose isn't installed. Do step 4. |
| `no configuration file provided: not found` | You're in the wrong folder. `cd /opt/mukurtu` |
| `cd: ... No such file or directory` | The folder is somewhere else. On the droplet, `docker inspect mukurtu-mukurtu-1 --format '{{ index .Config.Labels "com.docker.compose.project.working_dir" }}'` prints it. |
| `Permission denied (publickey)` when you run `ssh`, `rsync`, or `scp` | You ran the command on the droplet. Type `exit`, and run it on your computer. |
| `bind: Address already in use` | Something on your computer already uses port 8080, such as an earlier connection. Close it, or use `ssh -L 8081:localhost:8080 root@<droplet-ip>` and browse to `http://localhost:8081`. |
| `400 Bad Request` | Browse to `http://localhost:8080`, not `http://127.0.0.1:8080`. |
| The browser can't connect | The connection from step 8 was closed. Open it again. |
| Mail errors in the log | Expected until mail is set up. See step 10. |

## Reading the start-up log

`docker compose logs` mixes the output of every container, and the lines are not in
time order across containers. A first start looks like this. Most of it is normal.

| Line (shortened) | Meaning |
| --- | --- |
| `WARNING: MUKURTU_SMTP_HOST is not set` | Expected until you configure mail. See [Mail](#mail). |
| `[mukurtu] generated a hash salt ...` | First start with no `MUKURTU_HASH_SALT`. Set one for production. |
| `[mukurtu] waiting for the database` / `database is reachable` | The boot sequence. |
| `[mukurtu] Installing Mukurtu ...` then `[notice] Performed install task: ...` | The install, about two minutes. |
| `You are about to: * DROP all tables in your 'mukurtu' database` | Drush's standard notice before an install. The database is empty, so nothing is dropped; the container only gets here for an empty database. |
| `[warning] The "block_content:00000000-0000-0000-0000-000000000000" block plugin was not found` | Printed by the Mukurtu profile's own install configuration (the landing page's layout refers to a block with a placeholder id). It is not caused by the container and does not stop the install. |
| `[mukurtu] installation finished`, `[mukurtu] starting` | Done; nginx and PHP are starting. |
| `NOTICE: fpm is running` / `ready to handle connections` | php-fpm is up. |
| `GET ... 499` in the access log | The browser gave up on a request, usually on a reload while the very first page was still being built. |
| `WARNING: [pool www] server reached max_children setting (4)` | All page workers were busy at once. On the **first** visit after a start this is normal: see below. If it keeps appearing under normal use, raise `MUKURTU_FPM_MAX_CHILDREN`. |
| `sendmail ...` or `mail was not sent: MUKURTU_SMTP_HOST is not set` | Mukurtu tried to send mail and no mail server is configured. |

Lines from the **database** container, such as `io_uring_queue_init() failed with EPERM
... falling back to libaio` and `/sys/fs/cgroup/memory.pressure not writable`, come
from MariaDB and your host's settings, not from Mukurtu. They are harmless.

**The first page after a start is slow.** Nothing is cached yet: PHP has not compiled
its code, Drupal has not built its caches, and the page's CSS and JavaScript bundles
are created on first use. Measured on a fresh install: about 6.6 s for the first
request, about 2.6 s after a restart, and under 0.01 s once cached. A browser asks
for the page and its assets at once, so on that first visit all four page workers can
be busy, which is what the `max_children` warning reports. The image does not warm
the site up on its own: doing so for every site at once after a host reboot would
create a burst of load, which is what the default settings avoid. If you want it
warmed, request the home page once after starting.

## Troubleshooting

| What you see | Meaning and fix |
| --- | --- |
| `ERROR: <VARIABLE> is required` | A required setting is missing. |
| `ERROR: <VARIABLE> must be ...` | The value is not valid. The message says what is expected and what was received. |
| `ERROR: MUKURTU_REVERSE_PROXY_ADDRESSES is required when MUKURTU_REVERSE_PROXY=true` | Say which addresses the proxy connects from. |
| `ERROR: database <host>:<port> not reachable after <n>s (last error: ...)` | The database did not accept connections. Check the host name, the network, and the credentials; the last error is included. Raise `MUKURTU_DB_WAIT_TIMEOUT` if it is merely slow. |
| `ERROR: database <name> contains tables but not a complete Drupal installation` | The container refuses to install over unknown data. Empty the database, or restore a backup. |
| `ERROR: MUKURTU_ADMIN_PASSWORD is required` | The database is empty and `MUKURTU_AUTO_INSTALL` is `true`; give the first administrator a password, or set `MUKURTU_AUTO_INSTALL=false`. |
| `ERROR: the site has modules or themes turned on whose code isn't in the container` | Put the code back in the custom folders or the site image. See [Adding modules and themes](#adding-modules-and-themes). |
| `ERROR: Drupal can't read these modules' or themes' .info.yml files` | A module's or theme's `.info.yml` file is incomplete or isn't valid YAML. The message names each file. Fix it or remove the module. See [Adding modules and themes](#adding-modules-and-themes). |
| `ERROR: <path> is not writable by uid 1000` | A volume or `MUKURTU_FILE_TEMP_PATH` cannot be written. See [Volumes and permissions](#volumes-and-permissions). |
| `WARNING: MUKURTU_SMTP_HOST is not set` | The site cannot send mail. See [Mail](#mail). |
| The first page after a start takes several seconds and the log warns about `max_children` | Normal on a cold start; see [Reading the start-up log](#reading-the-start-up-log). |
| `mail was not sent: MUKURTU_SMTP_HOST is not set` | Mukurtu tried to send mail. Set up [Mail](#mail). |
| Pages answer `400 Bad Request` | The `Host` header is not in `MUKURTU_TRUSTED_HOSTS`. |
| An upload says the file is too large | The file is over `MUKURTU_UPLOAD_MAX`. Use a smaller file, or see [Raising the upload limit](#raising-the-upload-limit). |
| An upload says "Oops, something went wrong" | A reverse proxy in front has a lower limit than `MUKURTU_UPLOAD_MAX`. Raise the proxy's limit. |
| A video upload kills the container | Out of memory: `ffmpeg` is outside PHP's limit. Raise the container's memory limit; see [Sizing memory](#sizing-memory). |
| The container shows `unhealthy` right after the first start | A fresh install takes a few minutes. The health check allows ten minutes before it counts failures. |
| Large downloads make other private downloads wait | The private file pool is full. Raise `MUKURTU_FPM_FILES_MAX_CHILDREN`. |

## Building the image yourself

The published images are built by `.github/workflows/docker-publish.yml`. To build one
from a checkout:

```
docker build --target runtime -t mukurtu:local .
```

The one build argument is `MUKURTU_TEMPLATE_VERSION`, the `mukurtu/mukurtu-template`
version the image is built on. The `Dockerfile` pins it with a default; override it with
`--build-arg MUKURTU_TEMPLATE_VERSION=...`. There are no other options: `ffmpeg` and
`poppler-utils` are always installed. (Build arguments decide what is *inside* the image;
the running container is configured with the `MUKURTU_*` variables above.)

`scripts/docker/test-*.sh` are the tests. Each builds what it needs and takes from seconds
to several minutes (the install tests perform real installations).
