<p align="center">
  <img src="frontend/public/brand/hfs-core-horizontal-dark.svg" alt="HFS Core" width="280">
</p>

<p align="center">
  <a href="#install"><b>Install</b></a>
  &nbsp;&nbsp;·&nbsp;&nbsp;
  <a href="#what-you-can-do"><b>Features</b></a>
  &nbsp;&nbsp;·&nbsp;&nbsp;
  <a href="#what-you-need"><b>Requirements</b></a>
  &nbsp;&nbsp;·&nbsp;&nbsp;
  <a href="#update"><b>Update</b></a>
</p>

<p align="center">
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-AGPL--3.0-35B87A?labelColor=1b2421" alt="License: AGPL-3.0"></a>
</p>

**HFS Core** is a self-hosted, open-source hosting control panel that runs on your own Linux server. Open it in your
browser to host websites and apps, manage databases and backups, configure SSL, and keep your server secure.

> **New here?** Try it on a spare server first, and always keep a copy of your backups somewhere other than the
> server itself.

## What you can do

<table>
<tr>
<td width="50%" valign="top">

**Host websites and apps**

Run PHP, Node.js and static sites. Deploy from GitHub, GitLab or Bitbucket, or install apps like WordPress, Nextcloud and n8n with one click.

</td>
<td width="50%" valign="top">

**Run Docker apps**

On a Docker server, deploy any image from Docker Hub or private registries, paste your own Compose file, or pick from ready-made apps.

</td>
</tr>
<tr>
<td width="50%" valign="top">

**Use your own domains**

Every site can have multiple domains with free HTTPS certificates from Let's Encrypt or custom / Cloudflare Origin certificates.

</td>
<td width="50%" valign="top">

**Manage databases**

Create MySQL, MariaDB, PostgreSQL and MongoDB databases, import and export them, and monitor slow queries.

</td>
</tr>
<tr>
<td width="50%" valign="top">

**Back up and restore**

Save sites and databases on a schedule to S3-compatible storage, Google Drive, FTP, SFTP or the server itself, and restore anytime.

</td>
<td width="50%" valign="top">

**Try changes safely**

Clone sites, or test changes on a WordPress staging copy before pushing them live.

</td>
</tr>
<tr>
<td width="50%" valign="top">

**Protect your server**

Isolated Linux system users per site, UFW firewall, Fail2ban brute-force protection, per-app Web Firewall, HTTP Basic Auth, and AI bot blocking.

</td>
<td width="50%" valign="top">

**See what's going on**

Live charts for CPU, memory, disk and I/O, logs, services, cron jobs, and full activity audit logs.

</td>
</tr>
<tr>
<td width="50%" valign="top">

**Work as a team**

Create users and assign fine-grained roles and permissions.

</td>
<td width="50%" valign="top">

**Multi-language interface**

English, Spanish, German, French, Portuguese, Japanese, Russian and Hindi.

</td>
</tr>
</table>

What you see in your panel depends on the stack you choose during installation.

## What you need

- A **fresh, empty server** with root access.
- **Ubuntu 22.04, 24.04 or 26.04** (x86_64; ARM should work too but test first).
- **Ports 80 and 443** open to the internet.

| | At least | Recommended |
|---|---|---|
| Websites and Node.js apps | 1–2 GB memory, 5 GB free disk space | 2–4 GB memory, plus space for sites, databases and backups |
| Docker apps | 2 GB memory, 20 GB free disk space | 4 GB memory, plus space for apps and data |

Every release includes a prebuilt frontend interface (`interface.tar.br` via GitHub Actions), so small servers (including **1 GB RAM VPS**) update in seconds without running `next build`.

See [Supported platforms](SUPPORTED_PLATFORMS.md) for OS and package details.

## Install

Log in to your server as `root` and run:

```bash
curl -fsSL https://raw.githubusercontent.com/hudafullstack/hfs-core/stable/install.sh \
  -o install.sh
sudo bash install.sh --stack=lemp
```

Available `--stack` options:

| Option | What you get |
|---|---|
| `--stack=lemp` | PHP, Node.js and static sites on Nginx *(recommended)* |
| `--stack=lamp` | PHP, Node.js and static sites on Apache |
| `--stack=ols` | PHP, Node.js and static sites on OpenLiteSpeed |
| `--stack=mern` | Node.js and static sites on Nginx (no PHP) |
| `--stack=docker` | Docker apps only |

- **Custom panel domain:** add `--domain=panel.example.com` (otherwise an IP-based HTTPS address is generated).
- **Preview plan only:** add `--dry-run` (or run `bash install.sh --help` for all options).
- **First login:** open the URL printed by the installer and create the first administrator account.

## Update

Open **Admin → Panel Update** in the panel. Hosted sites stay online during updates, the panel backs up its SQLite database first, downloads the prebuilt frontend interface (`interface.tar.br`), and rolls back automatically if anything fails.

## Central integration

HFS Core can optionally be connected to **HFS Central** for multi-server management, monitoring, migrations, and bulk updates. Until connected, it never contacts Central.

## License & Attribution

HFS Core is distributed under the [GNU Affero General Public License, version 3](LICENSE) (`AGPL-3.0-only`).

HFS Core is a modified version based on **ServerAvatar Core**, Copyright (C) 2026 ServerAvatar Cloud Technologies Private Limited. The ServerAvatar name and logos are not part of the license — see [TRADEMARKS.md](TRADEMARKS.md).
