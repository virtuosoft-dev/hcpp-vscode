<?php
/**
 * VSCode - a browser IDE (code-server) for each HestiaCP user's websites.
 *
 * Pluginable 2.x plugin. The IDE is served under the Hestia panel's own web
 * domain (e.g. https://cp200.dev.cc/vscode/<user>/) so it rides on that
 * domain's certificate and needs no DNS entries or per-user web domains.
 * nginx locations written into that domain's include file gate every request
 * on a cookie backed by root-owned token files in /run/vscode/<user>, and
 * proxy the IDE to a per-user unix socket served by code-server (a PM2 app
 * running as the user, so it shows in the NodeJS Apps list).
 *
 * @license GPL-3.0
 * @link https://github.com/virtuosoft-dev/hcpp-vscode
 */

if ( ! class_exists( 'VSCode' ) ) {
    class VSCode {

        const RUN_DIR   = '/run/vscode';
        const STATE_DIR = '/usr/local/hestia/data/hcpp/vscode';
        const CS_DIR    = '/opt/code-server';
        const SOCK      = 'ide.sock';
        const TMPFILES  = '/usr/lib/tmpfiles.d';
        const IDE_PATH  = '/vscode/';
        const IDLE      = 900;   // seconds without a browser connection before code-server exits

        public function __construct() {
            global $hcpp;
            $hcpp->vscode = $this;
            $hcpp->add_action( 'hcpp_invoke_plugin', [ $this, 'hcpp_invoke_plugin' ] );
            $hcpp->add_action( 'hcpp_list_web_xpath', [ $this, 'hcpp_list_web_xpath' ] );
            $hcpp->add_action( 'hcpp_edit_web_xpath', [ $this, 'hcpp_edit_web_xpath' ] );
            $hcpp->add_action( 'v_log_user_logout', [ $this, 'v_log_user_logout' ] );
            $hcpp->add_action( 'v_update_sys_rrd', [ $this, 'v_update_sys_rrd' ] );
            $hcpp->add_action( 'v_delete_user', [ $this, 'v_delete_user' ] );
            $hcpp->add_action( 'hcpp_plugin_disabled', [ $this, 'hcpp_plugin_disabled' ] );
            $hcpp->add_action( 'hcpp_rebooted', [ $this, 'hcpp_rebooted' ] );
            $hcpp->add_custom_page( 'vscode_launch', __DIR__ . '/pages/launch.php' );
        }

        // *********************************************************************
        // * Pure helpers (unit tested, no side effects)
        // *********************************************************************

        public static function valid_user( $user ) {
            return is_string( $user ) && preg_match( '/^[a-zA-Z][a-zA-Z0-9._-]{0,31}$/', $user ) === 1;
        }

        public static function valid_domain( $domain ) {
            if ( ! is_string( $domain ) ) return false;
            $domain = strtolower( trim( $domain ) );
            if ( strlen( $domain ) < 4 || strlen( $domain ) > 253 ) return false;
            return preg_match( '/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain ) === 1;
        }

        public static function valid_token( $token ) {
            return is_string( $token ) && preg_match( '/^[a-f0-9]{64}$/', $token ) === 1;
        }

        public static function valid_session_id( $sid ) {
            return is_string( $sid ) && preg_match( '/^[A-Za-z0-9,-]{10,128}$/', $sid ) === 1;
        }

        public static function new_token() {
            return bin2hex( random_bytes( 32 ) );
        }

        public static function ide_path( $user ) {
            return self::IDE_PATH . $user . '/';
        }

        public static function cookie_name( $user ) {
            return 'vscode_auth_' . $user;
        }

        public static function app_name( $user ) {
            return 'vscode | ' . $user;
        }

        public static function app_dir( $user ) {
            return "/home/$user/web/vscode-ide";
        }

        public static function legacy_domain( $user, $base ) {
            return 'vscode-' . $user . '.' . strtolower( trim( $base ) );
        }

        public static function valid_folder( $user, $folder ) {
            return self::valid_user( $user ) && is_string( $folder )
                && preg_match( '#^/home/' . preg_quote( $user, '#' ) . '/web/[A-Za-z0-9._-]+$#', $folder ) === 1;
        }

        public static function launcher_url( $panel, $user, $folder = '' ) {
            $url = 'https://' . $panel . self::ide_path( $user );
            if ( $folder !== '' && self::valid_folder( $user, $folder ) ) {
                $url .= '?folder=' . rawurlencode( $folder );
            }
            return $url;
        }

        /**
         * nginx locations for one user, placed inside the panel domain's server
         * block through its nginx.conf_vscode / nginx.ssl.conf_vscode include.
         * The proxy strips the /vscode/<user>/ prefix (trailing slash on the
         * proxy_pass URI) so code-server sees "/" and its relative URLs work.
         */
        public static function include_conf( $user ) {
            $dir = self::RUN_DIR . '/' . $user;
            $path = self::IDE_PATH . $user;
            $cookie = self::cookie_name( $user );
            $c  = "# hcpp-vscode: $user\n";
            $c .= "location = $path/__auth {\n";
            $c .= "    internal;\n";
            $c .= "    auth_request off;\n";
            $c .= "    open_file_cache off;\n";
            $c .= "    set \$vscode_tok \"\";\n";
            $c .= "    if (\$cookie_$cookie ~ \"^[a-f0-9]{64}\$\") { set \$vscode_tok \$cookie_$cookie; }\n";
            $c .= "    if (\$vscode_tok = \"\") { return 403; }\n";
            $c .= "    if (-f $dir/\$vscode_tok) { return 200; }\n";
            $c .= "    return 403;\n";
            $c .= "}\n";
            $c .= "location = $path {\n";
            $c .= "    return 301 $path/;\n";
            $c .= "}\n";
            $c .= "location ^~ $path/ {\n";
            $c .= "    auth_request $path/__auth;\n";
            $c .= "    error_page 403 = @vscode_denied;\n";
            $c .= "    proxy_pass http://unix:$dir/" . self::SOCK . ":/;\n";
            $c .= "    proxy_http_version 1.1;\n";
            $c .= "    proxy_set_header Host \$host;\n";
            $c .= "    proxy_set_header Upgrade \$http_upgrade;\n";
            $c .= "    proxy_set_header Connection \"upgrade\";\n";
            // Hestia's web templates set proxy_hide_header Upgrade, which strips the
            // Upgrade header from the upstream 101 response; browsers then abort the
            // WebSocket handshake (1006). Put it back for upgrade requests only.
            $c .= "    add_header Upgrade \$http_upgrade always;\n";
            $c .= "    proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;\n";
            $c .= "    proxy_set_header X-Forwarded-Proto \$scheme;\n";
            $c .= "    proxy_redirect ~^(/.*)\$ $path\$1;\n";
            $c .= "    proxy_buffering off;\n";
            $c .= "    proxy_read_timeout 86400s;\n";
            $c .= "    proxy_send_timeout 86400s;\n";
            $c .= "    client_max_body_size 1024m;\n";
            $c .= "}\n";
            return $c;
        }

        public static function denied_location() {
            return "location @vscode_denied {\n"
                . "    return 403 \"<!doctype html><title>VSCode</title><p>Open the IDE from the HestiaCP Websites list.</p>\";\n"
                . "}\n";
        }

        public static function code_server_yaml( $user ) {
            $dir = self::RUN_DIR . '/' . $user;
            return "auth: none\n"
                . "bind-addr: 127.0.0.1:0\n"
                . "socket: $dir/" . self::SOCK . "\n"
                . "socket-mode: \"0666\"\n"
                . "user-data-dir: /home/$user/.local/share/code-server\n"
                . "extensions-dir: /home/$user/.local/share/code-server/extensions\n"
                . "disable-telemetry: true\n"
                . "disable-update-check: true\n"
                . "disable-workspace-trust: true\n"
                . "idle-timeout-seconds: " . self::IDLE . "\n"
                . "reconnection-grace-time: 600\n";
        }

        public static function pm2_config_js( $user ) {
            $app = self::app_dir( $user );
            $js  = "/**\n * Control code-server (the VSCode IDE) via PM2\n */\n";
            $js .= "module.exports = {\n";
            $js .= "    apps: [{\n";
            $js .= "        name: " . json_encode( self::app_name( $user ) ) . ",\n";
            $js .= "        script: '" . self::CS_DIR . "/out/node/entry.js',\n";
            $js .= "        interpreter: '" . self::CS_DIR . "/lib/node',\n";
            $js .= "        cwd: '$app',\n";
            $js .= "        args: '--config $app/code-server.yaml',\n";
            $js .= "        autorestart: false,\n";
            $js .= "        env: { NODE_ENV: 'production', VSCODE_PROXY_URI: '" . self::IDE_PATH . $user . "/proxy/{{port}}' }\n";
            $js .= "    }]\n";
            $js .= "};\n";
            return $js;
        }

        public static function tmpfiles_conf( $user ) {
            return 'd ' . self::RUN_DIR . "/$user 0750 $user www-data -\n";
        }

        public static function session_str( $text, $key ) {
            if ( ! is_string( $text ) ) return null;
            $re = '/(?:^|;)' . preg_quote( $key, '/' ) . '\|s:\d+:"((?:[^"\\\\]|\\\\.)*)";/';
            if ( preg_match( $re, $text, $m ) ) return stripslashes( $m[1] );
            return null;
        }

        public static function session_int( $text, $key ) {
            if ( ! is_string( $text ) ) return null;
            $re = '/(?:^|;)' . preg_quote( $key, '/' ) . '\|i:(-?\d+);/';
            if ( preg_match( $re, $text, $m ) ) return (int) $m[1];
            return null;
        }

        public static function parse_session( $text ) {
            $out = [];
            foreach ( [ 'user', 'look', 'token' ] as $k ) {
                $v = self::session_str( $text, $k );
                if ( $v !== null ) $out[ $k ] = $v;
            }
            $v = self::session_int( $text, 'LAST_ACTIVITY' );
            if ( $v !== null ) $out['LAST_ACTIVITY'] = $v;
            $v = self::session_int( $text, 'INACTIVE_SESSION_TIMEOUT' );
            if ( $v === null ) {
                $s = self::session_str( $text, 'INACTIVE_SESSION_TIMEOUT' );
                if ( $s !== null && ctype_digit( $s ) ) $v = (int) $s;
            }
            if ( $v !== null ) $out['INACTIVE_SESSION_TIMEOUT'] = $v;
            return $out;
        }

        public static function session_valid( $data, $user, $now ) {
            if ( ! is_array( $data ) ) return false;
            $su = isset( $data['user'] ) ? (string) $data['user'] : '';
            $look = isset( $data['look'] ) ? (string) $data['look'] : '';
            if ( $su !== $user && $look !== $user ) return false;
            $last = isset( $data['LAST_ACTIVITY'] ) ? (int) $data['LAST_ACTIVITY'] : 0;
            $tmo  = isset( $data['INACTIVE_SESSION_TIMEOUT'] ) ? (int) $data['INACTIVE_SESSION_TIMEOUT'] : 0;
            if ( $last <= 0 || $tmo <= 0 ) return false;
            return ( $last + $tmo * 60 ) >= $now;
        }

        /**
         * Hestia's php-fpm overrides session.save_path to /usr/local/hestia/data/sessions
         * (php.ini says /tmp); accept either.
         */
        public static function session_path( $sid ) {
            foreach ( [ '/usr/local/hestia/data/sessions/sess_', '/tmp/sess_' ] as $prefix ) {
                if ( is_file( $prefix . $sid ) ) return $prefix . $sid;
            }
            return '/usr/local/hestia/data/sessions/sess_' . $sid;
        }

        public static function session_refresh( $path, $now ) {
            $fp = @fopen( $path, 'r+' );
            if ( ! $fp ) return false;
            if ( ! flock( $fp, LOCK_EX ) ) { fclose( $fp ); return false; }
            $text = stream_get_contents( $fp );
            $new = preg_replace( '/(LAST_ACTIVITY\|i:)\d+(;)/', '${1}' . (int) $now . '${2}', (string) $text, 1, $count );
            $ok = false;
            if ( $count === 1 && is_string( $new ) ) {
                ftruncate( $fp, 0 );
                rewind( $fp );
                $ok = fwrite( $fp, $new ) === strlen( $new );
                fflush( $fp );
            }
            flock( $fp, LOCK_UN );
            fclose( $fp );
            return $ok;
        }

        // *********************************************************************
        // * Root side (v-invoke-plugin)
        // *********************************************************************

        public function hcpp_invoke_plugin( $args ) {
            $action = $args[0] ?? '';
            if ( strpos( $action, 'vscode_' ) !== 0 ) return $args;
            $user = $args[1] ?? '';
            $reply = [ 'ok' => false, 'error' => 'unknown action' ];
            switch ( $action ) {
                case 'vscode_launch':
                    $reply = $this->launch( $user, $args[2] ?? '', $args[3] ?? '', $args[4] ?? '' );
                    break;
                case 'vscode_provision':
                    $r = $this->provision( $user );
                    $reply = $r === true ? [ 'ok' => true ] : [ 'ok' => false, 'error' => (string) $r ];
                    break;
                case 'vscode_provision_all':
                    $reply = $this->provision_all();
                    break;
                case 'vscode_stop':
                    $this->stop_app( $user );
                    $this->revoke_tokens( $user );
                    $reply = [ 'ok' => true ];
                    break;
                case 'vscode_status':
                    $reply = $this->status( $user );
                    break;
            }
            echo json_encode( $reply );
            return $args;
        }

        private function hc( $cmd ) {
            // bin_actions=1 makes Hestia's local.conf skip pluginable hooks.
            return shell_exec( 'bin_actions=1 /usr/local/hestia/bin/' . $cmd . ' 2>&1' );
        }

        public function get_base_domain() {
            $d = trim( (string) shell_exec( 'hostname -d 2>/dev/null' ) );
            return self::valid_domain( $d ) ? $d : '';
        }

        public function get_state( $user ) {
            $file = self::STATE_DIR . '/' . $user . '.json';
            if ( ! is_file( $file ) ) return [];
            $s = json_decode( (string) @file_get_contents( $file ), true );
            return is_array( $s ) ? $s : [];
        }

        private function save_state( $user, $state ) {
            if ( ! is_dir( self::STATE_DIR ) ) @mkdir( self::STATE_DIR, 0700, true );
            $file = self::STATE_DIR . '/' . $user . '.json';
            file_put_contents( $file, json_encode( $state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
            @chmod( $file, 0600 );
            @chown( $file, 'root' );
            @chgrp( $file, 'root' );
        }

        private function read_panels() {
            $f = self::STATE_DIR . '/panels.json';
            if ( ! is_file( $f ) ) return [];
            $d = json_decode( (string) @file_get_contents( $f ), true );
            return is_array( $d ) ? $d : [];
        }

        private function write_panels( $panels ) {
            if ( ! is_dir( self::STATE_DIR ) ) @mkdir( self::STATE_DIR, 0700, true );
            file_put_contents( self::STATE_DIR . '/panels.json', json_encode( $panels ) . "\n" );
            @chmod( self::STATE_DIR . '/panels.json', 0600 );
        }

        private function user_info( $user ) {
            global $hcpp;
            if ( ! self::valid_user( $user ) ) return null;
            $r = $hcpp->run( "v-list-user $user json" );
            if ( ! is_array( $r ) || ! isset( $r[ $user ] ) ) return null;
            return $r[ $user ];
        }

        private function pm2_apps( $user ) {
            global $hcpp;
            $out = $hcpp->runuser( $user, 'pm2 jlist 2>/dev/null' );
            $apps = json_decode( (string) $out, true );
            return is_array( $apps ) ? $apps : [];
        }

        private function app_status( $user ) {
            $name = self::app_name( $user );
            foreach ( $this->pm2_apps( $user ) as $a ) {
                if ( isset( $a['name'] ) && $a['name'] === $name ) {
                    return (string) ( $a['pm2_env']['status'] ?? '' );
                }
            }
            return '';
        }

        private function start_app( $user ) {
            global $hcpp;
            $name = self::app_name( $user );
            $config = self::app_dir( $user ) . '/vscode.config.js';
            if ( ! is_file( $config ) ) return false;
            $status = $this->app_status( $user );
            if ( $status === 'online' ) return true;
            if ( $status !== '' ) {
                $hcpp->runuser( $user, 'pm2 restart ' . escapeshellarg( $name ) . ' >/dev/null 2>&1' );
            } else {
                $hcpp->runuser( $user, 'pm2 start ' . escapeshellarg( $config ) . ' >/dev/null 2>&1' );
            }
            $sock = self::RUN_DIR . "/$user/" . self::SOCK;
            for ( $i = 0; $i < 60; $i++ ) {
                if ( file_exists( $sock ) && $this->app_status( $user ) === 'online' ) break;
                usleep( 250000 );
            }
            return $this->app_status( $user ) === 'online';
        }

        private function stop_app( $user ) {
            global $hcpp;
            if ( ! self::valid_user( $user ) ) return;
            $name = self::app_name( $user );
            if ( $this->app_status( $user ) !== '' ) {
                $hcpp->runuser( $user, 'pm2 stop ' . escapeshellarg( $name ) . ' >/dev/null 2>&1' );
            }
        }

        private function run_dir( $user ) {
            $dir = self::RUN_DIR . '/' . $user;
            if ( ! is_dir( self::RUN_DIR ) ) {
                @mkdir( self::RUN_DIR, 0755, true );
                @chmod( self::RUN_DIR, 0755 );
            }
            if ( ! is_dir( $dir ) ) {
                @mkdir( $dir, 0750, false );
                @chown( $dir, $user );
                @chgrp( $dir, 'www-data' );
                @chmod( $dir, 0750 );
            }
            return $dir;
        }

        private function token_files( $user ) {
            $files = [];
            foreach ( (array) glob( self::RUN_DIR . '/' . $user . '/*' ) as $f ) {
                $b = basename( $f );
                if ( self::valid_token( $b ) && is_file( $f ) ) $files[] = $f;
            }
            return $files;
        }

        private function add_token( $user, $sid, $session_user ) {
            $dir = $this->run_dir( $user );
            $token = self::new_token();
            $file = $dir . '/' . $token;
            $text = @file_get_contents( self::session_path( $sid ) );
            $data = self::parse_session( (string) $text );
            $csrf = isset( $data['token'] ) ? (string) $data['token'] : '';
            file_put_contents( $file, $sid . "\n" . $session_user . "\n" . $csrf . "\n" );
            @chmod( $file, 0644 );
            @chown( $file, 'root' );
            @chgrp( $file, 'root' );
            return $token;
        }

        public function revoke_tokens( $user, $sid = null ) {
            $left = 0;
            foreach ( $this->token_files( $user ) as $f ) {
                if ( $sid !== null ) {
                    $lines = explode( "\n", (string) @file_get_contents( $f ) );
                    if ( ( $lines[0] ?? '' ) !== $sid ) { $left++; continue; }
                }
                @unlink( $f );
            }
            return $left;
        }

        private function nginx_reload() {
            global $hcpp;
            exec( '/usr/sbin/nginx -t 2>&1', $out, $rc );
            if ( $rc !== 0 ) {
                $hcpp->log( 'VSCode: nginx -t failed: ' . implode( ' ', $out ) );
                return false;
            }
            shell_exec( 'systemctl reload nginx 2>&1' );
            return true;
        }

        private function admin_user() {
            global $hcpp;
            $users = $hcpp->run( 'v-list-users json' );
            if ( is_array( $users ) ) {
                foreach ( $users as $n => $u ) {
                    if ( ( $u['ROLE'] ?? '' ) === 'admin' ) return $n;
                }
            }
            return 'admin';
        }

        private function notify( $msg ) {
            shell_exec( '/usr/local/hestia/bin/v-add-user-notification ' . escapeshellarg( $this->admin_user() ) . ' "VSCode" ' . escapeshellarg( $msg ) . ' 2>&1' );
        }

        /**
         * Which Hestia web domain is the control panel reached at? Try the host
         * the request came in on, then the machine's FQDN. Returns [domain, owner].
         */
        private function find_panel_domain( $host = '' ) {
            $cands = [];
            $h = strtolower( trim( (string) $host ) );
            if ( $h !== '' && self::valid_domain( $h ) ) $cands[] = $h;
            $fqdn = strtolower( trim( (string) shell_exec( 'hostname -f 2>/dev/null' ) ) );
            if ( self::valid_domain( $fqdn ) ) $cands[] = $fqdn;
            foreach ( array_unique( $cands ) as $c ) {
                $owner = trim( (string) $this->hc( 'v-search-domain-owner ' . escapeshellarg( $c ) . ' web' ) );
                if ( self::valid_user( $owner ) && is_dir( "/home/$owner/conf/web/$c" ) ) {
                    return [ $c, $owner ];
                }
            }
            return null;
        }

        /**
         * Rewrite every panel domain's include file from the per-user state
         * files, and drop include files of panel domains that are no longer used.
         */
        private function write_includes() {
            $groups = [];
            foreach ( (array) glob( self::STATE_DIR . '/*.json' ) as $f ) {
                $user = basename( $f, '.json' );
                if ( ! self::valid_user( $user ) ) continue;
                $s = $this->get_state( $user );
                if ( empty( $s['panel'] ) || ! self::valid_domain( $s['panel'] ) ) continue;
                $panel = $s['panel'];
                if ( ! isset( $groups[ $panel ] ) ) $groups[ $panel ] = [ 'owner' => (string) ( $s['owner'] ?? '' ), 'users' => [] ];
                $groups[ $panel ]['users'][] = $user;
            }
            $panels = [];
            $changed = false;
            foreach ( $groups as $domain => $g ) {
                $owner = $g['owner'];
                if ( ! self::valid_user( $owner ) || ! is_dir( "/home/$owner/conf/web/$domain" ) ) continue;
                sort( $g['users'] );
                $conf = "# begin hcpp-vscode - generated; do not edit\n";
                foreach ( $g['users'] as $u ) $conf .= self::include_conf( $u ) . "\n";
                $conf .= self::denied_location();
                $conf .= "# end hcpp-vscode\n";
                foreach ( [ 'nginx.conf_vscode', 'nginx.ssl.conf_vscode' ] as $name ) {
                    $file = "/home/$owner/conf/web/$domain/$name";
                    $old = is_file( $file ) ? (string) @file_get_contents( $file ) : null;
                    if ( $old === $conf ) continue;
                    file_put_contents( $file, $conf );
                    @chmod( $file, 0644 );
                    @chown( $file, $owner );
                    @chgrp( $file, $owner );
                    $changed = true;
                }
                $panels[ $domain ] = $owner;
            }
            foreach ( $this->read_panels() as $domain => $owner ) {
                if ( isset( $panels[ $domain ] ) ) continue;
                if ( ! self::valid_domain( $domain ) || ! self::valid_user( $owner ) ) continue;
                foreach ( [ 'nginx.conf_vscode', 'nginx.ssl.conf_vscode' ] as $name ) {
                    $file = "/home/$owner/conf/web/$domain/$name";
                    if ( is_file( $file ) ) { @unlink( $file ); $changed = true; }
                }
            }
            $this->write_panels( $panels );
            if ( $changed ) $this->nginx_reload();
            return $changed;
        }

        private function write_app_files( $user ) {
            $app = self::app_dir( $user );
            if ( ! is_dir( $app ) ) {
                @mkdir( $app, 0750, true );
                @chown( $app, $user );
                @chgrp( $app, $user );
            }
            $changed = false;
            $files = [
                $app . '/code-server.yaml' => self::code_server_yaml( $user ),
                $app . '/vscode.config.js' => self::pm2_config_js( $user ),
            ];
            foreach ( $files as $file => $content ) {
                $old = is_file( $file ) ? (string) @file_get_contents( $file ) : '';
                if ( $old === $content ) continue;
                file_put_contents( $file, $content );
                @chmod( $file, 0644 );
                @chown( $file, $user );
                @chgrp( $file, $user );
                $changed = true;
            }
            return $changed;
        }

        /** The per-user Hestia domain and PM2 app of the earlier (v2 draft) layout. */
        private function cleanup_legacy( $user ) {
            global $hcpp;
            $base = $this->get_base_domain();
            if ( $base === '' ) return;
            $legacy = self::legacy_domain( $user, $base );
            $domains = $hcpp->run( "v-list-web-domains $user json" );
            if ( is_array( $domains ) && isset( $domains[ $legacy ] ) ) {
                $this->hc( 'v-delete-web-domain ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $legacy ) . ' yes' );
            }
            $old = 'vscode | ' . $legacy;
            foreach ( $this->pm2_apps( $user ) as $a ) {
                if ( isset( $a['name'] ) && $a['name'] === $old ) {
                    $hcpp->runuser( $user, 'pm2 delete ' . escapeshellarg( $old ) . ' >/dev/null 2>&1' );
                }
            }
        }

        /**
         * Provision a user: find the panel domain, record it in the state file,
         * regenerate the panel include, write the code-server files, tmpfiles.
         * Returns true or an error string.
         */
        public function provision( $user, $host = '' ) {
            if ( ! self::valid_user( $user ) || $user === 'admin' ) return 'invalid user';
            $u = $this->user_info( $user );
            if ( $u === null ) return 'unknown user';
            if ( ( $u['SHELL'] ?? '' ) !== 'bash' ) return 'user has no shell access';
            if ( ( $u['SUSPENDED'] ?? 'no' ) === 'yes' ) return 'user is suspended';
            if ( ! is_file( self::CS_DIR . '/.version' ) ) return 'code-server is not installed';
            $panel = $this->find_panel_domain( $host );
            if ( $panel === null ) return 'the Hestia panel host is not a Hestia web domain (no IDE location to add)';

            $this->save_state( $user, [ 'panel' => $panel[0], 'owner' => $panel[1] ] );

            $this->cleanup_legacy( $user );
            $this->write_app_files( $user );
            $this->run_dir( $user );
            $tf = self::TMPFILES . "/hcpp-vscode-$user.conf";
            $tfc = self::tmpfiles_conf( $user );
            if ( ! is_file( $tf ) || file_get_contents( $tf ) !== $tfc ) {
                file_put_contents( $tf, $tfc );
                @chmod( $tf, 0644 );
            }
            $this->write_includes();
            return true;
        }

        public function provision_all() {
            global $hcpp;
            $users = $hcpp->run( 'v-list-users json' );
            $out = [];
            if ( ! is_array( $users ) ) return [ 'ok' => false, 'error' => 'cannot list users' ];
            foreach ( $users as $name => $u ) {
                if ( $name === 'admin' ) continue;
                if ( ( $u['SHELL'] ?? '' ) !== 'bash' ) continue;
                if ( ( $u['SUSPENDED'] ?? 'no' ) === 'yes' ) continue;
                $r = $this->provision( $name );
                $out[ $name ] = $r === true ? 'ok' : $r;
            }
            return [ 'ok' => true, 'users' => $out ];
        }

        /**
         * Provision and return everything the launcher page needs: the IDE URL
         * and the gate cookie to set (the page is on the same host as the IDE).
         */
        public function launch( $user, $sid, $domain = '', $host = '' ) {
            if ( ! self::valid_user( $user ) ) return [ 'ok' => false, 'error' => 'invalid user' ];
            if ( ! self::valid_session_id( $sid ) ) return [ 'ok' => false, 'error' => 'invalid session' ];
            $p = $this->provision( $user, $host );
            if ( $p !== true ) return [ 'ok' => false, 'error' => (string) $p ];

            $state = $this->get_state( $user );
            $panel = (string) ( $state['panel'] ?? '' );
            if ( ! self::valid_domain( $panel ) ) return [ 'ok' => false, 'error' => 'no panel domain' ];
            $this->run_dir( $user );
            $token = $this->add_token( $user, $sid, $user );
            if ( ! $this->start_app( $user ) ) {
                return [ 'ok' => false, 'error' => 'the IDE failed to start (see the NodeJS Apps log)' ];
            }
            $folder = '';
            if ( self::valid_domain( $domain ) && is_dir( "/home/$user/web/$domain" ) ) {
                $folder = "/home/$user/web/$domain";
            }
            return [
                'ok' => true,
                'url' => self::launcher_url( $panel, $user, $folder ),
                'cookie_name' => self::cookie_name( $user ),
                'cookie_value' => $token,
                'cookie_path' => self::ide_path( $user ),
            ];
        }

        public function status( $user ) {
            $state = $this->get_state( $user );
            return [
                'ok' => true,
                'panel' => $state['panel'] ?? '',
                'url' => ! empty( $state['panel'] ) ? self::launcher_url( $state['panel'], $user ) : '',
                'app' => $this->app_status( $user ),
                'tokens' => count( $this->token_files( $user ) ),
            ];
        }

        // *********************************************************************
        // * Hestia lifecycle hooks
        // *********************************************************************

        public function v_log_user_logout( $args ) {
            global $hcpp;
            $user = $args[0] ?? '';
            $sid = $args[1] ?? '';
            if ( ! self::valid_user( $user ) ) return $args;
            // $sid is the Hestia CSRF session token (what v-log-user-logout is given);
            // a PHP session id is accepted as well.
            $left = 0;
            foreach ( $this->token_files( $user ) as $f ) {
                $lines = explode( "\n", (string) @file_get_contents( $f ) );
                $match_sid = ( ( $lines[0] ?? '' ) === $sid );
                $match_csrf = ( $sid !== '' && ( $lines[2] ?? '' ) === $sid );
                if ( $match_sid || $match_csrf ) { @unlink( $f ); } else { $left++; }
            }
            $hcpp->log( "VSCode: logout $user, $left tokens left" );
            if ( $left === 0 ) $this->stop_app( $user );
            return $args;
        }

        public function v_update_sys_rrd( $args ) {
            $this->sweep();
            return $args;
        }

        public function v_delete_user( $args ) {
            $user = $args[0] ?? '';
            if ( ! self::valid_user( $user ) ) return $args;
            $this->stop_app( $user );
            @unlink( self::TMPFILES . "/hcpp-vscode-$user.conf" );
            @unlink( self::STATE_DIR . "/$user.json" );
            shell_exec( 'rm -rf ' . escapeshellarg( self::RUN_DIR . "/$user" ) );
            $this->write_includes();
            return $args;
        }

        public function hcpp_plugin_disabled( $plugin ) {
            if ( $plugin !== 'vscode' ) return $plugin;
            $changed = false;
            foreach ( (array) glob( self::STATE_DIR . '/*.json' ) as $f ) {
                $user = basename( $f, '.json' );
                if ( ! self::valid_user( $user ) ) continue;
                $this->stop_app( $user );
                $this->revoke_tokens( $user );
            }
            foreach ( $this->read_panels() as $domain => $owner ) {
                if ( ! self::valid_domain( $domain ) || ! self::valid_user( $owner ) ) continue;
                foreach ( [ 'nginx.conf_vscode', 'nginx.ssl.conf_vscode' ] as $name ) {
                    $p = "/home/$owner/conf/web/$domain/$name";
                    if ( is_file( $p ) ) { @unlink( $p ); $changed = true; }
                }
            }
            $this->write_panels( [] );
            shell_exec( 'rm -rf ' . escapeshellarg( self::RUN_DIR ) );
            if ( $changed ) $this->nginx_reload();
            return $plugin;
        }

        public function hcpp_rebooted( $args = null ) {
            return $args;
        }

        /**
         * Every 5 minutes: drop tokens whose Hestia session is gone or expired,
         * stop idle IDE instances, and keep an active Hestia session alive while
         * a browser connection to the IDE is open.
         */
        public function sweep() {
            global $hcpp;
            foreach ( (array) glob( self::RUN_DIR . '/*', GLOB_ONLYDIR ) as $dir ) {
                $user = basename( $dir );
                if ( ! self::valid_user( $user ) ) continue;
                $u = $this->user_info( $user );
                if ( $u === null || ( $u['SHELL'] ?? '' ) !== 'bash' || ( $u['SUSPENDED'] ?? 'no' ) === 'yes' ) {
                    $this->stop_app( $user );
                    $this->revoke_tokens( $user );
                    shell_exec( 'rm -rf ' . escapeshellarg( $dir ) );
                    continue;
                }
                $sids = [];
                $valid = 0;
                foreach ( $this->token_files( $user ) as $f ) {
                    $lines = explode( "\n", (string) @file_get_contents( $f ) );
                    $sid = $lines[0] ?? '';
                    $suser = $lines[1] ?? $user;
                    if ( ! self::valid_session_id( $sid ) || ! self::valid_user( $suser ) ) {
                        @unlink( $f );
                        continue;
                    }
                    $sfile = self::session_path( $sid );
                    $text = @file_get_contents( $sfile );
                    if ( $text === false ) { @unlink( $f ); continue; }
                    $data = self::parse_session( $text );
                    if ( ! self::session_valid( $data, $suser, time() ) ) { @unlink( $f ); continue; }
                    $valid++;
                    $sids[ $sid ] = $sfile;
                }
                if ( $valid > 0 ) {
                    $hb = "/home/$user/.local/share/code-server/heartbeat";
                    if ( is_file( $hb ) && ( time() - (int) filemtime( $hb ) ) <= 120 ) {
                        foreach ( $sids as $sfile ) self::session_refresh( $sfile, time() );
                    }
                } elseif ( $this->app_status( $user ) !== '' ) {
                    $hcpp->log( "VSCode: stopping IDE for $user (no live session)" );
                    $this->stop_app( $user );
                }
            }
        }

        // *********************************************************************
        // * Control panel UI
        // *********************************************************************

        private function panel_context() {
            global $hcpp;
            $user = isset( $_SESSION['user'] ) ? (string) $_SESSION['user'] : '';
            if ( ! empty( $_SESSION['look'] ) ) $user = (string) $_SESSION['look'];
            if ( ! self::valid_user( $user ) ) return null;
            $u = $this->user_info( $user );
            if ( $u === null || ( $u['SHELL'] ?? '' ) !== 'bash' ) return null;
            return $user;
        }

        public function hcpp_list_web_xpath( $xpath ) {
            $user = $this->panel_context();
            if ( $user === null ) return $xpath;
            $doc = $xpath->document;
            $links = $xpath->query( '//div[contains(@class,"units-table-heading-cell")]/a[contains(@href,"/edit/web/")]' );
            foreach ( $links as $a ) {
                // Hestia's tohtml() HTML5-encodes query strings (&equals; &period; ...),
                // and libxml only decodes the HTML4 entities: decode before matching.
                $href = html_entity_decode( (string) $a->getAttribute( 'href' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
                if ( ! preg_match( '/[?&]domain=([^&]+)/', $href, $m ) ) continue;
                $domain = urldecode( $m[1] );
                if ( ! self::valid_domain( $domain ) ) continue;
                $row = $a->parentNode;
                while ( $row && $row->nodeType === XML_ELEMENT_NODE ) {
                    if ( strpos( (string) $row->getAttribute( 'class' ), 'units-table-row' ) !== false
                        && $row->hasAttribute( 'data-sort-name' ) ) break;
                    $row = $row->parentNode;
                }
                if ( ! $row || $row->nodeType !== XML_ELEMENT_NODE ) continue;
                $uls = $xpath->query( './/ul[contains(@class,"units-table-row-actions")]', $row );
                $ul = $uls->item( 0 );
                if ( ! $ul ) continue;
                $li = $doc->createElement( 'li' );
                $li->setAttribute( 'class', 'units-table-row-action' );
                $la = $doc->createElement( 'a' );
                $la->setAttribute( 'class', 'units-table-row-action-link' );
                $la->setAttribute( 'href', '?p=vscode_launch&token=' . rawurlencode( (string) ( $_SESSION['token'] ?? '' ) ) . '&domain=' . rawurlencode( $domain ) );
                $la->setAttribute( 'target', '_blank' );
                $la->setAttribute( 'rel', 'noopener' );
                $la->setAttribute( 'title', 'Open VSCode IDE' );
                $ic = $doc->createElement( 'i' );
                $ic->setAttribute( 'class', 'fas fa-file-code icon-blue' );
                $sp = $doc->createElement( 'span' );
                $sp->setAttribute( 'class', 'u-hide-desktop' );
                $sp->appendChild( $doc->createTextNode( 'VSCode' ) );
                $la->appendChild( $ic );
                $la->appendChild( $sp );
                $li->appendChild( $la );
                $pencil = null;
                foreach ( $xpath->query( './li[contains(@class,"units-table-row-action")]', $ul ) as $item ) {
                    if ( strpos( $item->C14N(), '/edit/web/' ) !== false ) { $pencil = $item; break; }
                }
                if ( $pencil ) $ul->insertBefore( $li, $pencil );
                else $ul->appendChild( $li );
            }
            return $xpath;
        }

        public function hcpp_edit_web_xpath( $xpath ) {
            $user = $this->panel_context();
            if ( $user === null ) return $xpath;
            $domain = isset( $_GET['domain'] ) ? (string) $_GET['domain'] : '';
            if ( ! self::valid_domain( $domain ) ) return $xpath;
            $doc = $xpath->document;
            $magic = $xpath->query( '//a[.//i[contains(@class,"fa-magic")]]' )->item( 0 );
            if ( ! $magic ) return $xpath;
            $a = $doc->createElement( 'a' );
            $a->setAttribute( 'class', 'button button-secondary' );
            $a->setAttribute( 'href', '?p=vscode_launch&token=' . rawurlencode( (string) ( $_SESSION['token'] ?? '' ) ) . '&domain=' . rawurlencode( $domain ) );
            $a->setAttribute( 'target', '_blank' );
            $a->setAttribute( 'rel', 'noopener' );
            $a->setAttribute( 'title', 'Open VSCode IDE' );
            $ic = $doc->createElement( 'i' );
            $ic->setAttribute( 'class', 'fas fa-file-code icon-blue' );
            $a->appendChild( $ic );
            $a->appendChild( $doc->createTextNode( 'VSCode Editor' ) );
            $magic->parentNode->insertBefore( $a, $magic );
            return $xpath;
        }
    }
}
