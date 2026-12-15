# hcpp-vscode

A [hestiacp-pluginable](https://github.com/virtuosoft-dev/hestiacp-pluginable) 2.x plugin that gives every HestiaCP user with shell access a browser VSCode IDE ([coder/code-server](https://github.com/coder/code-server)) for their websites, with a launcher icon on the Websites list and on each Edit Web page.

## Requirements

* HestiaCP 1.9 or newer with [Pluginable](https://github.com/virtuosoft-dev/hestiacp-pluginable) 2.x installed in `/etc/hestiacp/hooks`
* [HCPP-NodeApp](https://github.com/virtuosoft-dev/hcpp-nodeapp) (NVM, NodeJS and PM2 are used to run the IDE as the user)
* The user's Hestia package must allow at least one extra web domain (`WEB_DOMAINS`); the plugin creates one per user
* DNS for `vscode-<user>.<base>` (`<base>` = `hostname -d`, e.g. `dev.cc`) pointing at the server, or a WebScale wildcard certificate for `<base>`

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
* provisions the IDE domain and files for every existing bash-shell user

The plugin is updated through Pluginable; its `update` script re-runs the (idempotent) install. A manual install/upgrade is the same command as above.

## What it creates

For each non-admin user whose shell is `bash`, on first provision:

* a Hestia web domain `vscode-<user>.<base>` owned by the user (proxy template `NodeApp`, HTTPS forced). It is hidden from the Websites list
* SSL for that domain, without certbot:
  * when HCPP-WebScale is installed and has a stored wildcard certificate for `<base>`, the domain's `nginx.ssl.conf` is repointed at `/usr/local/hestia/data/hcpp/webscale/certs/<base>/{fullchain,privkey}.pem` (re-checked every sweep, refreshed when the certificate changes)
  * otherwise Hestia's native Let's Encrypt (`v-add-letsencrypt-domain`) is used; until DNS for the name exists a self-signed certificate is installed so HTTPS works and the attempt is retried hourly
* the nginx include `conf/web/vscode-<user>.<base>/nginx.ssl.conf_vscode` (and `nginx.conf_vscode`) that gates the IDE and proxies it to the code-server unix socket
* `/home/<user>/web/vscode-<user>.<base>/vscode.config.js` (a PM2 app named `vscode | vscode-<user>.<base>`) and `code-server.yaml`
* `/usr/local/hestia/data/hcpp/vscode/<user>.json` (state, root only) and `/usr/lib/tmpfiles.d/hcpp-vscode-<user>.conf` for the `/run/vscode/<user>` directory

code-server runs as the user through that user's PM2, so it appears in the **NodeJS Apps** list (Restart, Stop, Start and Log work there) and cannot touch other users' homes or processes. It is not `pm2 save`d: it is started lazily from the launcher and stays stopped after an idle exit instead of respawning. Its HTTP listener is a unix socket (`/run/vscode/<user>/ide.sock`, mode 666 inside a `0750 <user>:www-data` directory) rather than a TCP port, so other local users cannot connect to it directly.

## Access and session model

There is no IDE-side login token in any URL you bookmark. `code-server` runs with `auth: none` behind an nginx gate:

1. The launcher icon opens `/?p=vscode_launch&token=<csrf>&domain=<site>` on the Hestia panel. The panel session is validated by Hestia as usual.
2. The custom page asks the root side for a launcher URL: a 64-hex token file is created in `/run/vscode/<user>/` (empty files are the tokens; content is `<php session id>\n<user>\n<csrf token>\n`), code-server is started if needed, and the browser is redirected to `https://vscode-<user>.<base>/__login?t=<token>&folder=/home/<user>/web/<site>`.
3. The IDE's nginx `/__login` swaps the token for an `HttpOnly; Secure; SameSite=Lax` cookie scoped to that host and redirects to the workbench. Every request (including websockets) is checked by nginx `auth_request` against the token files; the nginx include disables `open_file_cache` for those locations so a deleted token is refused at once.
4. Logging out of Hestia (`v-log-user-logout`) removes the tokens bound to that session and stops the IDE when none remain. The 5-minute `v-update-sys-rrd` sweep deletes tokens whose Hestia session is gone or expired (`INACTIVE_SESSION_TIMEOUT`), stops IDE instances with no live token, and cleans up deleted users.

Working in the IDE keeps the Hestia session alive: while code-server reports an active browser connection (its `heartbeat` file is fresh), the sweep refreshes `LAST_ACTIVITY` in the bound Hestia session files, exactly as if the panel were being used. When the IDE is closed the heartbeat stops and the Hestia session expires normally. code-server itself exits after 900 seconds without a browser connection (`idle-timeout-seconds`), which frees its memory.

The panel's CSRF setting requires the launch link to carry the session token (`token=`), which the launcher icons include.

## Notes

* `vscode-` is reserved in HCPP-WebScale for exactly this: users cannot reserve `vscode-*` subdomains, so nobody can spoof another user's IDE host.
* Creating the IDE domain goes through Hestia's `bin` scripts directly (`bin_actions=1`) so other plugins' domain policies do not apply to it.
* The `vscode-<user>.<base>` domain counts towards the user's `WEB_DOMAINS` package limit. Deleting the user removes it.
* Not installed: no certbot, and the old plugin's `/opt/vscode` (OpenVSCode Server) and `/etc/php.pre-xdebug` backup are removed.

## Uninstall

Removing the plugin folder through Pluginable runs `uninstall`, which stops and deletes the PM2 apps, removes the `vscode-<user>.<base>` domains, the nginx includes, `/run/vscode`, the tmpfiles entries, `/opt/code-server`, the Xdebug profiles (`/etc/php/*xdbg`, systemd units, Hestia templates) and the `php<ver>-xdebug` packages.

## Support the creator

You can help this author's open source development endeavors by donating any amount to Stephen J. Carnam @ Virtuosoft. Your donation, no matter how large or small helps pay for essential time and resources to create MIT and GPL licensed projects that you and the world can benefit from. Click the link below to donate today :)
https://virtuosoft.com/donate
