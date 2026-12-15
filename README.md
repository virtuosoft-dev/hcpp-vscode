# hcpp-vscode

A [hestiacp-pluginable](https://github.com/virtuosoft-dev/hestiacp-pluginable) 2.x plugin that gives every HestiaCP user with shell access a browser VSCode IDE ([coder/code-server](https://github.com/coder/code-server)) for their websites, with a launcher icon on the Websites list and on each Edit Web page.

The IDE is served under the control panel's own web domain, on its normal HTTPS port:

```
https://cp200.dev.cc/vscode/<user>/          e.g. https://cp200.dev.cc/vscode/testuser/
```

It therefore uses the certificate that the panel domain already has (its Let's Encrypt certificate or the shared WebScale wildcard), needs no DNS records, no per-user Hestia domains and no per-user certificates — and the same URL pattern works on any number of servers because the hostname is the panel you are already logged into.

## Requirements

* HestiaCP 1.9 or newer with [Pluginable](https://github.com/virtuosoft-dev/hestiacp-pluginable) 2.x installed in `/etc/hestiacp/hooks`
* [HCPP-NodeApp](https://github.com/virtuosoft-dev/hcpp-nodeapp) (NVM, NodeJS and PM2 are used to run the IDE as the user)
* The control panel's host name (the hostname the admin signs in to the panel with, e.g. `cp200.dev.cc`) must be a Hestia **web domain** on the server; the plugin adds its nginx locations to that domain's `nginx.ssl.conf_*` / `nginx.conf_*` include files.

## Installation

```
cd /usr/local/hestia/plugins
sudo git clone https://github.com/virtuosoft-dev/hcpp-vscode vscode
cd vscode
sudo ./install
sudo touch /usr/local/hestia/data/hcpp/installed/vscode
```

Then save the plugin as admin (Server -> Configure -> Plugins -> Save) or log out and in again. The install script:

* installs Xdebug for the PHP versions actually present on the server (from `v-list-sys-php`) and writes one `php<ver>xdbg-fpm` profile per version plus the matching Hestia template `PHP-<ver>_xdbg.tpl`
* downloads the latest [coder/code-server](https://github.com/coder/code-server) release into `/opt/code-server`
* provisions the IDE locations, the user files and the panel include for every existing bash-shell user

The plugin is updated through Pluginable; its `update` script re-runs the (idempotent) install. A manual install/upgrade is the same command as above.

## What it creates

For each non-admin user whose shell is `bash`, on first provision:

* one set of nginx locations per user inside the panel domain's include file
  (`/home/<panel-owner>/conf/web/<panel-domain>/nginx.ssl.conf_vscode` and `nginx.conf_vscode`):
  `location = /vscode/<user>/__auth` (the token check), `location = /vscode/<user>` (301 to the trailing slash) and `location ^~ /vscode/<user>/` (auth_request gate + reverse proxy to the IDE socket, prefix stripped)
* `/home/<user>/web/vscode-ide/vscode.config.js` (a PM2 app named `vscode | <user>`) and `code-server.yaml`
* `/run/vscode/<user>/` (tokens, IDE unix socket) with a `/usr/lib/tmpfiles.d/hcpp-vscode-<user>.conf` entry
* `/usr/local/hestia/data/hcpp/vscode/<user>.json` (state, root only)

code-server runs as the user through that user's PM2, so it appears in the **NodeJS Apps** list (Restart, Stop, Start and Log work there) and cannot touch other users' homes or processes. It is not `pm2 save`d: it is started lazily from the launcher and stays stopped after an idle exit instead of respawning. Its HTTP listener is a unix socket (`/run/vscode/<user>/ide.sock`, mode 666 inside a `0750 <user>:www-data` directory) rather than a TCP port, so other local users cannot connect to it directly.

code-server does not support a base path of its own. The nginx proxy strips the `/vscode/<user>/` prefix (trailing slash on the `proxy_pass` URI), so code-server sees `/` and its relative URLs keep working; the `proxy_redirect` in the same location keeps the prefix on any absolute redirect, and the PM2 app sets `VSCODE_PROXY_URI=/vscode/<user>/proxy/{{port}}` so the port panel's forwarded links stay under the prefix too. Hestia's web templates set `proxy_hide_header Upgrade;` at server level, which strips `Upgrade: websocket` from the upstream 101 response and makes browsers abort the WebSocket handshake (close 1006); the location re-adds the header (`add_header Upgrade $http_upgrade always;`) for upgrade requests only.

## Access and session model

`code-server` runs with `auth: none` behind the nginx gate:

1. The launcher icon opens `/?p=vscode_launch&token=<csrf>&domain=<site>` on the Hestia panel. Hestia validates the panel session as usual.
2. The custom page asks the root side for a launcher URL: a 64-hex token file is created in `/run/vscode/<user>/` (empty files are the tokens; content is `<php session id>\n<user>\n<csrf token>\n`), code-server is started if needed, and the page sets the gate cookie `vscode_auth_<user>` (HttpOnly, Secure, SameSite=Lax, `Path=/vscode/<user>/`) and redirects to `https://<panel-domain>/vscode/<user>/?folder=/home/<user>/web/<site>`. No token appears in the URL.
3. Every request under the prefix (including websockets) passes the nginx `auth_request` check against the token files; the include disables `open_file_cache` for that check so a deleted token is refused at once.
4. Logging out of Hestia (`v-log-user-logout`) removes the tokens bound to that session and stops the IDE when none remain. The 5-minute `v-update-sys-rrd` sweep deletes tokens whose Hestia session is gone or expired (`INACTIVE_SESSION_TIMEOUT`), stops IDE instances with no live token, and cleans up deleted users.

Working in the IDE keeps the Hestia session alive: while code-server reports an active browser connection (its `heartbeat` file is fresh), the sweep refreshes `LAST_ACTIVITY` in the bound Hestia session files, exactly as if the panel were being used. When the IDE is closed the heartbeat stops and the Hestia session expires normally. code-server itself exits after 900 seconds without a browser connection (`idle-timeout-seconds`), which frees its memory.

The panel's CSRF setting requires the launch link to carry the session token (`token=`), which the launcher icons include.

## Notes

* The IDE is on the panel domain's regular HTTPS vhost (port 443 / 80 redirect), not on the panel's own `:8083` listener: `https://<panel-domain>/vscode/<user>/`. The `:8083` panel URL keeps working for Hestia itself.
* Other users' paths (`/vscode/<other>/`) only exist if that user has been provisioned and are gated by their own cookie; an unknown path is a plain 404.
* Upgrading from the earlier draft that used a per-user `vscode-<user>.<base>` domain: provisioning removes that legacy Hestia domain and its PM2 app automatically.
* Not installed: no certbot, no `/opt/vscode` (OpenVSCode Server, also removed on upgrade), no `/etc/php.pre-xdebug` backup.
* Not depended on: no changes to HCPP-WebScale are needed. The reserved `vscode-` prefix in WebScale stays as a guard against users registering spoofed `vscode-*` site names.

## Uninstall

Removing the plugin folder through Pluginable runs `uninstall`, which stops the PM2 apps, removes the `nginx*.conf_vscode` include files from all Hestia web domains, `/home/<user>/web/vscode-ide`, `/run/vscode`, the tmpfiles entries, the state folder, `/opt/code-server`, the Xdebug profiles (`/etc/php/*xdbg`, systemd units, Hestia templates) and the `php<ver>-xdebug` packages.

## Support the creator

You can help this author's open source development endeavors by donating any amount to Stephen J. Carnam @ Virtuosoft. Your donation, no matter how large or small helps pay for essential time and resources to create MIT and GPL licensed projects that you and the world can benefit from. Click the link below to donate today :)
https://virtuosoft.com/donate
