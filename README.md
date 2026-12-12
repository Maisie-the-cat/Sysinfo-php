# System Information Dashboard

A lightweight PHP web dashboard showing system information on Linux:
OS/kernel/hostname/uptime, CPU model, logical CPUs and physical cores,
load averages (raw and per CPU), CPU usage, memory, disk usage for all
real mounts, and network interfaces with live RX/TX rates.

No database and **no external assets** — Chart.js/Font Awesome were
removed in favour of inline SVG icons and CSS doughnuts, so it works on
an offline LAN and makes no third-party requests. With JavaScript the
page refreshes live from a JSON endpoint; without it, you get the
server-rendered snapshot.

![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)
![Language: PHP](https://img.shields.io/badge/Language-PHP-blue.svg)

## ⚠️ Security: do not expose this publicly

The dashboard shows hostname, distro, kernel version, CPU, load, disk
and network details — useful reconnaissance for an attacker. There is
no authentication by default.

- Bind it to **localhost or your LAN only**, or put it behind
  web-server authentication / a reverse proxy with auth.
- Optionally enable the built-in HTTP Basic auth (below).
- Never port-forward it to the internet as-is.

## Requirements

- PHP **8.2 or higher, 64-bit** (older PHP is end-of-life)
- Linux with readable `/proc` and `/etc/os-release`
- Any web server (Apache, Nginx, PHP built-in server for local use)

## Installation

```bash
git clone https://github.com/Maisie-the-cat/Sysinfo-php.git
cd Sysinfo-php
php -S 127.0.0.1:8080   # local trial; then open http://127.0.0.1:8080
```

### Apache (localhost/LAN only)

```apache
<VirtualHost *:80>
    ServerName sysinfo.local
    DocumentRoot /path/to/Sysinfo-php
    <Directory /path/to/Sysinfo-php>
        AllowOverride None
        Require ip 127.0.0.1 192.168.0.0/16
        # Or authentication instead:
        # AuthType Basic
        # AuthName "System Information"
        # AuthUserFile /etc/apache2/.htpasswd-sysinfo
        # Require valid-user
    </Directory>
</VirtualHost>
```

### Nginx (localhost/LAN only)

```nginx
server {
    listen 80;
    server_name sysinfo.local;
    root /path/to/Sysinfo-php;
    index index.php;

    allow 127.0.0.1;
    allow 192.168.0.0/16;
    deny all;
    # Or: auth_basic "System Information";
    #     auth_basic_user_file /etc/nginx/.htpasswd-sysinfo;

    location / {
        try_files $uri $uri/ =404;
    }
    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php-fpm.sock;
    }
    location ~* \.(css|js|svg)$ {
        expires 7d;
        add_header Cache-Control "public, immutable";
    }
}
```

Enable OPcache in production (`opcache.enable=1`); the page itself is
sent with `Cache-Control: no-store`, static assets can be cached as above.

## Configuration (environment variables)

| Variable | Meaning |
|---|---|
| `SYSINFO_AUTH_USER` + `SYSINFO_AUTH_PASSWORD_HASH` | Enable HTTP Basic auth. Generate the hash with `php -r "echo password_hash('your-password', PASSWORD_DEFAULT), PHP_EOL;"` |
| `SYSINFO_DISK_PATHS` | Comma-separated mount points to report (default: auto-detect real filesystems) |
| `SYSINFO_EXCLUDE_INTERFACES` | Extra interface name prefixes to hide (virtual interfaces such as `veth*`, `wg*`, `tailscale*`, `tun*` are already filtered) |
| `SYSINFO_REFRESH_SECONDS` | Live-refresh interval, 2–3600 (default 5, `0` disables) |

Set them in your web server / PHP-FPM pool config (e.g. `SetEnv` in
Apache, `fastcgi_param` in Nginx, `env[...]` in FPM).

## Usage

- Open the dashboard URL; data refreshes automatically with JavaScript.
- Theme toggle (top right) is stored in `localStorage`, respects
  `prefers-color-scheme` on first visit, and `?theme=dark` / `?theme=light`
  still work. No session cookie is set.
- `index.php?format=json` returns the same data as JSON.

> **Breaking change:** the main file was renamed from `Index.php` to
> lowercase `index.php` so default directory-index settings work.
> Update any bookmarks/links to `Index.php`.

## File structure

```
Sysinfo-php/
├── index.php            # Dashboard, parsers, JSON endpoint
├── assets/
│   ├── css/style.css
│   ├── js/script.js     # Theme toggle + live refresh
│   └── favicon.svg
├── tests/run.php        # Parser unit tests (php tests/run.php)
├── .github/workflows/ci.yml
├── README.md
└── LICENSE
```

## How it works

PHP reads `/proc/cpuinfo` (x86 and ARM/Raspberry Pi), `/proc/stat`,
`/proc/meminfo`, `/proc/uptime`, `/proc/net/dev`, `/proc/mounts` and
`/etc/os-release`, with safe defaults if any are missing. Disk usage
matches `df` `Use%`. Security headers include a strict
Content-Security-Policy; all output is escaped. CPU usage and network
rates are calculated in the browser from counter deltas between JSON
refreshes.

## Tests / CI

```bash
php -l index.php
php tests/run.php
node --check assets/js/script.js
```

GitHub Actions runs lint, parser tests and a built-in-server smoke
test on PHP 8.2, 8.3 and 8.4.

## Troubleshooting

- **Missing values**: check the web-server user can read `/proc` and
  `/etc/os-release`; hardened containers may hide parts of `/proc`.
- **403 / directory listing**: make sure your server's directory index
  includes `index.php` (lowercase).
- **Auth prompt loop**: check both `SYSINFO_AUTH_*` variables reach PHP
  and the hash was generated with `password_hash()`.

## License

MIT — see [LICENSE](LICENSE).
