<?php
/**
 * VSCode - a browser IDE (code-server) for each HestiaCP user's websites.
 *
 * Pluginable 2.x plugin. Each Hestia user with bash shell access gets a hidden
 * Hestia web domain vscode-<user>.<base> whose nginx config gates on a cookie
 * backed by root-owned token files in /run/vscode/<user>, and a per-user PM2
 * app (so it appears in the NodeJS Apps list) running code-server with
 * authentication disabled behind the gate.
 *
 * @license GPL-3.0
 * @link https://github.com/virtuosoft-dev/hcpp-vscode
 */

if ( ! class_exists( 'VSCode' ) ) {
    class VSCode {

        const RUN_DIR     = '/run/vscode';
        const STATE_DIR   = '/usr/local/hestia/data/hcpp/vscode';
        const CS_DIR      = '/opt/code-server';
        const SOCK        = 'ide.sock';
        const TMPFILES    = '/usr/lib/tmpfiles.d';
        const WS_CERTS    = '/usr/local/hestia/data/webscale/certs';
        const WS_CERTS_OLD = '/usr/local/hestia/data/hcpp/webscale/certs';
        const IDLE        = 900;   // seconds without a browser connection before code-server exits
        const LE_RETRY    = 3600;  // seconds between Let's Encrypt attempts while falling back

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

        public static function vscode_domain( $user, $base ) {
            return 'vscode-' . $user . '.' . strtolower( trim( $base ) );
        }

        public static function valid_folder( $user, $folder ) {
            return self::valid_user( $user ) && is_string( $folder )
                && preg_match( '#^/home/' . preg_quote( $user, '#' ) . '/web/[A-Za-z0-9._-]+$#', $folder ) === 1;
        }

        public static function launcher_url( $user, $base, $token, $folder = '' ) {
            $url = 'https://' . self::vscode_domain( $user, $base ) . '/__login?t=' . $token;
            if ( $folder !== '' && self::valid_folder( $user, $folder ) ) {
                $url .= '&folder=' . rawurlencode( $folder );
            }
            return $url;
        }

        public static function app_name( $user, $base ) {
            return 'vscode | ' . self::vscode_domain( $user, $base );
        }

        /**
         * Nginx include placed inside the vscode domain's server block (both the
         * plain and the ssl one): gates every request on the vscode_auth cookie,
         * whose value must name a token file in /run/vscode/<user>, and proxies
         * the IDE to code-server's unix socket.
         */
        public static function include_conf( $user ) {
            $dir = self::RUN_DIR . '/' . $user;
            $ul  = self::valid_user( $user ) ? $user : '';
            $c  = "# begin hcpp-vscode - generated; do not edit\n";
            $c .= "auth_request /_vscode_auth;\n";
            $c .= "error_page 403 = @vscode_denied;\n\n";
            $c .= "location = /_vscode_auth {\n";
            $c .= "    internal;\n";
            $c .= "    open_file_cache off;\n";
            $c .= "    auth_request off;\n";
            $c .= "    set \$vscode_tok \"\";\n";
            $c .= "    if (\$cookie_vscode_auth ~ \"^[a-f0-9]{64}\$\") { set \$vscode_tok \$cookie_vscode_auth; }\n";
            $c .= "    if (\$vscode_tok = \"\") { return 403; }\n";
            $c .= "    if (-f $dir/\$vscode_tok) { return 200; }\n";
            $c .= "    return 403;\n";
            $c .= "}\n\n";
            $c .= "location = /__login {\n";
            $c .= "    auth_request off;\n";
            $c .= "    open_file_cache off;\n";
            $c .= "    set \$vscode_tok \"\";\n";
            $c .= "    if (\$arg_t ~ \"^[a-f0-9]{64}\$\") { set \$vscode_tok \$arg_t; }\n";
            $c .= "    if (\$vscode_tok = \"\") { return 403; }\n";
            $c .= "    if (!-f $dir/\$vscode_tok) { return 403; }\n";
            $c .= "    add_header Set-Cookie \"vscode_auth=\$vscode_tok; Path=/; Secure; HttpOnly; SameSite=Lax\" always;\n";
            $c .= "    if (\$arg_folder ~ \"^/home/$ul/web/[A-Za-z0-9._-]+\$\") { return 302 \"/?folder=\$arg_folder\"; }\n";
            $c .= "    return 302 /;\n";
            $c .= "}\n\n";
            $c .= "location @vscode_denied {\n";
            $c .= "    return 403 \"<!doctype html><title>VSCode</title><p>Open the IDE from the HestiaCP Websites list.</p>\";\n";
            $c .= "}\n\n";
            $c .= "location / {\n";
            $c .= "    proxy_pass http://unix:$dir/" . self::SOCK . ":/;\n";
            $c .= "    proxy_http_version 1.1;\n";
            $c .= "    proxy_set_header Host \$host;\n";
            $c .= "    proxy_set_header Upgrade \$http_upgrade;\n";
            $c .= "    proxy_set_header Connection \"upgrade\";\n";
            $c .= "    proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;\n";
            $c .= "    proxy_set_header X-Forwarded-Proto \$scheme;\n";
            $c .= "    proxy_buffering off;\n";
            $c .= "    proxy_read_timeout 86400s;\n";
            $c .= "    proxy_send_timeout 86400s;\n";
            $c .= "    client_max_body_size 1024m;\n";
            $c .= "}\n";
            $c .= "# end hcpp-vscode\n";
            return $c;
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

        public static function pm2_config_js( $user, $base ) {
            $domain = self::vscode_domain( $user, $base );
            $name   = self::app_name( $user, $base );
            $js  = "/**\n * Control code-server (the VSCode IDE) via PM2\n */\n";
            $js .= "module.exports = {\n";
            $js .= "    apps: [{\n";
            $js .= "        name: " . json_encode( $name ) . ",\n";
            $js .= "        script: '" . self::CS_DIR . "/out/node/entry.js',\n";
            $js .= "        interpreter: '" . self::CS_DIR . "/lib/node',\n";
            $js .= "        cwd: '/home/$user/web/$domain',\n";
            $js .= "        args: '--config /home/$user/web/$domain/code-server.yaml',\n";
            $js .= "        autorestart: false,\n";
            $js .= "        env: { NODE_ENV: 'production' }\n";
            $js .= "    }]\n";
            $js .= "};\n";
            return $js;
        }

        public static function tmpfiles_conf( $user ) {
            return 'd ' . self::RUN_DIR . "/$user 0750 $user www-data -\n";
        }

        /**
         * Extract a string field from a PHP session file (session.serialize_handler=php)
         */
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

        /**
         * Parse the fields of a Hestia PHP session file we care about.
         */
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

        /**
         * Is this session data still a valid Hestia session for $user at $now?
         */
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

        /**
         * Refresh LAST_ACTIVITY in a Hestia session file (flock + textual replace),
         * used while a browser connection to the IDE is active.
         */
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

        /**
         * Shared WebScale wildcard certificate covering *.<base>, or null.
         * Returns [ zone, cert, key, fingerprint ].
         */
        public static function webscale_cert( $base, $certs_dir = null ) {
            $base = strtolower( trim( (string) $base ) );
            if ( ! self::valid_domain( $base ) ) return null;
            // WebScale stores shared wildcards per zone: <data dir>/certs/<zone>/{fullchain,privkey}.pem
            // (older builds kept them below data/hcpp/webscale)
            $dirs = $certs_dir === null ? [ self::WS_CERTS, self::WS_CERTS_OLD ] : [ $certs_dir ];
            $dir = '';
            foreach ( $dirs as $d ) {
                if ( is_file( rtrim( $d, '/' ) . '/' . $base . '/fullchain.pem' ) ) { $dir = rtrim( $d, '/' ) . '/' . $base; break; }
            }
            if ( $dir === '' ) return null;
            $cert = $dir . '/fullchain.pem';
            $key  = $dir . '/privkey.pem';
            if ( ! is_file( $cert ) || ! is_file( $key ) ) return null;
            $pem = @file_get_contents( $cert );
            if ( $pem === false || strpos( $pem, 'BEGIN CERTIFICATE' ) === false ) return null;
            $info = @openssl_x509_parse( $pem );
            if ( ! is_array( $info ) ) return null;
            if ( ( $info['validTo_time_t'] ?? 0 ) <= time() ) return null;
            $san = $info['extensions']['subjectAltName'] ?? '';
            if ( stripos( $san, 'DNS:*.' . $base ) === false ) return null;
            return [
                'zone' => $base,
                'cert' => $cert,
                'key' => $key,
                'fingerprint' => hash_file( 'sha256', $cert ),
            ];
        }

        /**
         * Repoint the ssl_certificate / ssl_certificate_key lines of a Hestia
         * nginx.ssl.conf at the given cert and key. Returns [changed, new_text].
         */
        public static function repoint_ssl_conf( $text, $cert, $key ) {
            $out = preg_replace_callback( '/^(\s*)ssl_certificate\s+([^;]+);/m', function ( $m ) use ( $cert ) {
                return $m[1] . 'ssl_certificate ' . $cert . ';';
            }, $text );
            $out = preg_replace_callback( '/^(\s*)ssl_certificate_key\s+([^;]+);/m', function ( $m ) use ( $key ) {
                return $m[1] . 'ssl_certificate_key ' . $key . ';';
            }, (string) $out );
            if ( ! is_string( $out ) ) return [ false, $text ];
            return [ $out !== $text, $out ];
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
                    $sid = $args[2] ?? '';
                    $domain = $args[3] ?? '';
                    $reply = $this->launch( $user, $sid, $domain );
                    break;
                case 'vscode_provision':
                    $r = $this->provision( $user );
                    $reply = is_array( $r ) ? $r : [ 'ok' => true ];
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
            // bin_actions=1 makes Hestia's local.conf skip pluginable hooks: the IDE
            // domain is ours, other plugins must not enforce their policies on it.
            return shell_exec( 'bin_actions=1 /usr/local/hestia/bin/' . $cmd . ' 2>&1' );
        }

        public function get_base_domain() {
            global $hcpp;
            if ( ! property_exists( $hcpp, 'domain' ) || ! $hcpp->domain ) {
                $d = trim( (string) shell_exec( 'hostname -d 2>/dev/null' ) );
                if ( ! self::valid_domain( $d ) ) {
                    $fqdn = trim( (string) shell_exec( 'hostname -f 2>/dev/null' ) );
                    $parts = explode( '.', $fqdn );
                    array_shift( $parts );
                    $d = implode( '.', $parts );
                }
                $hcpp->domain = $d;
            }
            return $hcpp->domain;
        }

        public function get_state( $user ) {
            $file = self::STATE_DIR . '/' . $user . '.json';
            if ( ! is_file( $file ) ) return [];
            $s = json_decode( (string) @file_get_contents( $file ), true );
            return is_array( $s ) ? $s : [];
        }

        private function save_state( $user, $state ) {
            if ( ! is_dir( self::STATE_DIR ) ) {
                @mkdir( self::STATE_DIR, 0700, true );
            }
            $file = self::STATE_DIR . '/' . $user . '.json';
            file_put_contents( $file, json_encode( $state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
            @chmod( $file, 0600 );
            @chown( $file, 'root' );
            @chgrp( $file, 'root' );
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

        private function app_status( $user, $base ) {
            $name = self::app_name( $user, $base );
            foreach ( $this->pm2_apps( $user ) as $a ) {
                if ( isset( $a['name'] ) && $a['name'] === $name ) {
                    return (string) ( $a['pm2_env']['status'] ?? '' );
                }
            }
            return '';
        }

        private function start_app( $user, $base ) {
            global $hcpp;
            $domain = self::vscode_domain( $user, $base );
            $name = self::app_name( $user, $base );
            $config = "/home/$user/web/$domain/vscode.config.js";
            if ( ! is_file( $config ) ) return false;
            if ( $this->app_status( $user, $base ) === 'online' ) return true;
            $status = $this->app_status( $user, $base );
            if ( $status !== '' ) {
                $hcpp->runuser( $user, 'pm2 restart ' . escapeshellarg( $name ) . ' >/dev/null 2>&1' );
            } else {
                $hcpp->runuser( $user, 'pm2 start ' . escapeshellarg( $config ) . ' >/dev/null 2>&1' );
            }
            // wait for the unix socket to appear so the first browser hit does not 502
            $sock = self::RUN_DIR . "/$user/" . self::SOCK;
            for ( $i = 0; $i < 60; $i++ ) {
                if ( file_exists( $sock ) && $this->app_status( $user, $base ) === 'online' ) break;
                usleep( 250000 );
            }
            return $this->app_status( $user, $base ) === 'online';
        }

        private function stop_app( $user, $base = null ) {
            global $hcpp;
            if ( $base === null ) $base = $this->get_base_domain();
            if ( ! self::valid_user( $user ) ) return;
            $state = $this->get_state( $user );
            if ( ! empty( $state['domain'] ) ) {
                $domain = $state['domain'];
            } else {
                $domain = self::vscode_domain( $user, $base );
            }
            $name = 'vscode | ' . $domain;
            if ( $this->app_status( $user, $base ) !== '' ) {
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

        /**
         * Create a token file bound to a Hestia session.
         */
        private function add_token( $user, $sid, $session_user ) {
            $dir = $this->run_dir( $user );
            $token = self::new_token();
            $file = $dir . '/' . $token;
            // Hestia's v-log-user-logout receives the session's CSRF token, not the
            // PHP session id: remember both (the id finds the session file, the
            // token matches the logout event).
            $text = @file_get_contents( self::session_path( $sid ) );
            $data = self::parse_session( (string) $text );
            $csrf = isset( $data['token'] ) ? (string) $data['token'] : '';
            file_put_contents( $file, $sid . "\n" . $session_user . "\n" . $csrf . "\n" );
            @chmod( $file, 0644 );
            @chown( $file, 'root' );
            @chgrp( $file, 'root' );
            return $token;
        }

        /**
         * Delete token files (all, or only those bound to $sid).
         */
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
         * Ensure the per-user domain, SSL, nginx include, code-server files and tmpfiles entry.
         * Returns true or an error string.
         */
        public function provision( $user ) {
            global $hcpp;
            $base = $this->get_base_domain();
            if ( ! self::valid_user( $user ) || $user === 'admin' ) return 'invalid user';
            if ( ! self::valid_domain( $base ) ) return 'no base domain';
            $u = $this->user_info( $user );
            if ( $u === null ) return 'unknown user';
            if ( ( $u['SHELL'] ?? '' ) !== 'bash' ) return 'user has no shell access';
            if ( ( $u['SUSPENDED'] ?? 'no' ) === 'yes' ) return 'user is suspended';
            if ( ! is_file( self::CS_DIR . '/.version' ) ) return 'code-server is not installed';
            $domain = self::vscode_domain( $user, $base );

            $state = $this->get_state( $user );
            $state['domain'] = $domain;
            $changed = false;

            // 1. The Hestia web domain (hidden from the Websites list)
            $domains = $hcpp->run( "v-list-web-domains $user json" );
            $exists = is_array( $domains ) && isset( $domains[ $domain ] );
            if ( ! $exists ) {
                $ips = $hcpp->run( "v-list-user-ips $user json" );
                $ip = is_array( $ips ) ? array_key_first( $ips ) : '';
                if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) return 'no user IP';
                $out = $this->hc( "v-add-web-domain $user $domain $ip yes none" );
                if ( strpos( (string) $out, 'Error' ) !== false || ! is_dir( "/home/$user/conf/web/$domain" ) ) {
                    $msg = trim( (string) $out );
                    $hcpp->log( "VSCode: v-add-web-domain $user $domain failed: $msg" );
                    $this->notify( "Could not create the IDE domain $domain for $user: $msg" );
                    return 'cannot create IDE domain';
                }
                $this->fix_ownership( $user, $domain );
                $changed = true;
                $exists = true;
            }
            // Proxy template NodeApp (no php-fpm locations; our include overrides location /)
            if ( $exists && $this->domain_proxy( $user, $domain ) !== 'NodeApp' ) {
                $this->hc( "v-change-web-domain-proxy-tpl $user $domain NodeApp yes" );
                $changed = true;
            }

            // 2. SSL
            $ssl_conf = "/home/$user/conf/web/$domain/nginx.ssl.conf";
            $ws = self::webscale_cert( $base );
            if ( $ws ) {
                if ( ! is_file( $ssl_conf ) ) {
                    $r = $this->install_ssl( $user, $domain, false );
                    if ( $r !== true ) return $r;
                    $changed = true;
                }
                $res = $this->repoint_ssl( $user, $domain, $ws );
                if ( $res ) $changed = true;
                if ( ( $state['cert_source'] ?? '' ) !== 'webscale' || ( $state['fingerprint'] ?? '' ) !== $ws['fingerprint'] ) {
                    $state['cert_source'] = 'webscale';
                    $state['zone'] = $ws['zone'];
                    $state['fingerprint'] = $ws['fingerprint'];
                }
                if ( ! is_file( "/home/$user/conf/web/$domain/nginx.forcessl.conf" ) ) {
                    $this->hc( "v-add-web-domain-ssl-force $user $domain no" );
                    $changed = true;
                }
            } else {
                if ( ! is_file( $ssl_conf ) ) {
                    $r = $this->install_ssl( $user, $domain, true );
                    if ( $r !== true ) return $r;
                    $changed = true;
                }
                if ( ! is_file( "/home/$user/conf/web/$domain/nginx.forcessl.conf" ) ) {
                    $this->hc( "v-add-web-domain-ssl-force $user $domain no" );
                    $changed = true;
                }
            }

            // 3. nginx include (auth gate + proxy to the unix socket)
            $changed = $this->write_include( $user, $domain ) || $changed;

            // 4. code-server files
            $changed = $this->write_app_files( $user, $domain, $base ) || $changed;

            // 5. run dir + tmpfiles
            $this->run_dir( $user );
            $tf = self::TMPFILES . "/hcpp-vscode-$user.conf";
            $tfc = self::tmpfiles_conf( $user );
            if ( ! is_file( $tf ) || file_get_contents( $tf ) !== $tfc ) {
                file_put_contents( $tf, $tfc );
                @chmod( $tf, 0644 );
            }

            // install_ssl()/repoint_ssl() may have saved newer fields; keep those
            $state = array_merge( $state, $this->get_state( $user ) );
            if ( $ws ) {
                $state['cert_source'] = 'webscale';
                $state['zone'] = $ws['zone'];
                $state['fingerprint'] = $ws['fingerprint'];
            }
            if ( empty( $state['cert_source'] ) ) {
                $pem = "/home/$user/conf/web/$domain/ssl/$domain.pem";
                if ( is_file( $pem ) ) {
                    $state['cert_source'] = $this->is_selfsigned( $pem ) ? 'selfsigned' : 'letsencrypt';
                }
            }
            $this->save_state( $user, $state );
            if ( $changed ) $this->nginx_reload();
            return true;
        }

        private function is_selfsigned( $pem ) {
            $info = @openssl_x509_parse( (string) @file_get_contents( $pem ) );
            if ( ! is_array( $info ) ) return false;
            return ( $info['issuer'] ?? [] ) == ( $info['subject'] ?? [] );
        }

        private function fix_ownership( $user, $domain ) {
            foreach ( [ "/home/$user/conf/web/$domain", "/home/$user/web/$domain" ] as $d ) {
                if ( is_dir( $d ) ) shell_exec( 'chown -R ' . escapeshellarg( $user . ':' . $user ) . ' ' . escapeshellarg( $d ) );
            }
        }

        private function domain_proxy( $user, $domain ) {
            $file = "/usr/local/hestia/data/users/$user/web.conf";
            if ( ! is_file( $file ) ) return '';
            foreach ( (array) file( $file ) as $line ) {
                if ( strpos( $line, "DOMAIN='$domain'" ) === 0 && preg_match( "/PROXY='([^']*)'/", $line, $m ) ) {
                    return $m[1];
                }
            }
            return '';
        }

        /**
         * Install SSL on the IDE domain: native Let's Encrypt when $try_le, else a
         * placeholder self-signed certificate (webscale wildcard gets repointed after).
         */
        private function install_ssl( $user, $domain, $try_le ) {
            global $hcpp;
            $ssl_conf = "/home/$user/conf/web/$domain/nginx.ssl.conf";
            $state = $this->get_state( $user );

            if ( $try_le ) {
                $last = (int) ( $state['last_le_attempt'] ?? 0 );
                $tried = false;
                if ( time() - $last >= self::LE_RETRY ) {
                    $tried = true;
                    $state['last_le_attempt'] = time();
                    $this->save_state( $user, $state );
                    shell_exec( 'bin_actions=1 timeout 120 /usr/local/hestia/bin/v-add-letsencrypt-domain ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $domain ) . ' 2>&1' );
                    $pem = "/home/$user/conf/web/$domain/ssl/$domain.pem";
                    if ( is_file( $ssl_conf ) && is_file( $pem ) && ! $this->is_selfsigned( $pem ) ) {
                        $state['cert_source'] = 'letsencrypt';
                        $this->save_state( $user, $state );
                        $this->fix_ownership( $user, $domain );
                        return true;
                    }
                }
                if ( ! is_file( $ssl_conf ) ) $this->selfsigned( $user, $domain );
                $state['cert_source'] = 'selfsigned';
                $this->save_state( $user, $state );
                if ( ! is_file( $ssl_conf ) ) {
                    $hcpp->log( "VSCode: could not enable SSL for $domain" );
                    return 'cannot enable SSL (add DNS for ' . $domain . ' and re-run)';
                }
                if ( $tried ) {
                    $this->notify( "SSL for $domain is self-signed until DNS for it points at this server; the plugin retries Let's Encrypt hourly." );
                }
                return true;
            }
            // placeholder self-signed for the webscale repoint
            $this->selfsigned( $user, $domain );
            if ( ! is_file( $ssl_conf ) ) return 'cannot enable SSL for ' . $domain;
            return true;
        }

        private function selfsigned( $user, $domain ) {
            $tmp = '/tmp/vscode-ssl-' . $user . '-' . getmypid();
            @mkdir( $tmp, 0700, true );
            shell_exec( 'openssl req -x509 -newkey rsa:2048 -nodes -keyout ' . escapeshellarg( "$tmp/$domain.key" ) .
                ' -out ' . escapeshellarg( "$tmp/$domain.crt" ) . ' -days 3650 -subj ' . escapeshellarg( "/CN=$domain" ) . ' 2>&1' );
            $this->hc( "v-add-web-domain-ssl $user $domain $tmp no" );
            shell_exec( 'rm -rf ' . escapeshellarg( $tmp ) );
            $this->fix_ownership( $user, $domain );
        }

        /**
         * Point the domain's nginx.ssl.conf at the webscale wildcard. Returns true if changed.
         */
        private function repoint_ssl( $user, $domain, $ws ) {
            global $hcpp;
            $file = "/home/$user/conf/web/$domain/nginx.ssl.conf";
            if ( ! is_file( $file ) ) return false;
            $text = (string) @file_get_contents( $file );
            list( $changed, $new ) = self::repoint_ssl_conf( $text, $ws['cert'], $ws['key'] );
            if ( ! $changed ) return false;
            $backup = $text;
            if ( file_put_contents( $file, $new ) === false ) return false;
            $this->fix_ownership( $user, $domain );
            exec( '/usr/sbin/nginx -t 2>&1', $out, $rc );
            if ( $rc !== 0 ) {
                file_put_contents( $file, $backup );
                $hcpp->log( 'VSCode: nginx -t failed after ssl repoint: ' . implode( ' ', $out ) );
                return false;
            }
            $hcpp->log( "VSCode: repointed $domain ssl to the webscale wildcard" );
            return true;
        }

        private function write_include( $user, $domain ) {
            $conf = self::include_conf( $user );
            $changed = false;
            foreach ( [ 'nginx.conf_vscode', 'nginx.ssl.conf_vscode' ] as $name ) {
                $file = "/home/$user/conf/web/$domain/$name";
                $old = is_file( $file ) ? (string) @file_get_contents( $file ) : '';
                if ( $old === $conf ) continue;
                file_put_contents( $file, $conf );
                @chmod( $file, 0644 );
                @chown( $file, $user );
                @chgrp( $file, $user );
                $changed = true;
            }
            return $changed;
        }

        private function write_app_files( $user, $domain, $base ) {
            $changed = false;
            $files = [
                "/home/$user/web/$domain/code-server.yaml" => self::code_server_yaml( $user ),
                "/home/$user/web/$domain/vscode.config.js" => self::pm2_config_js( $user, $base ),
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

        /**
         * Provision the IDE domain for a user and return a launcher URL.
         */
        public function launch( $user, $sid, $domain = '' ) {
            global $hcpp;
            if ( ! self::valid_user( $user ) ) return [ 'ok' => false, 'error' => 'invalid user' ];
            if ( ! self::valid_session_id( $sid ) ) return [ 'ok' => false, 'error' => 'invalid session' ];
            $p = $this->provision( $user );
            if ( $p !== true ) return [ 'ok' => false, 'error' => (string) $p ];

            $base = $this->get_base_domain();
            $this->run_dir( $user );
            $token = $this->add_token( $user, $sid, $user );
            $ok = $this->start_app( $user, $base );
            if ( ! $ok ) {
                $hcpp->log( "VSCode: code-server did not start for $user" );
                return [ 'ok' => false, 'error' => 'the IDE failed to start (see the NodeJS Apps log)' ];
            }
            $folder = '';
            if ( self::valid_domain( $domain ) && is_dir( "/home/$user/web/$domain" ) ) {
                $folder = "/home/$user/web/$domain";
            }
            return [ 'ok' => true, 'url' => self::launcher_url( $user, $base, $token, $folder ) ];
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

        public function status( $user ) {
            $base = $this->get_base_domain();
            $state = $this->get_state( $user );
            return [
                'ok' => true,
                'domain' => self::vscode_domain( $user, $base ),
                'app' => $this->app_status( $user, $base ),
                'tokens' => count( $this->token_files( $user ) ),
                'cert_source' => $state['cert_source'] ?? '',
                'sweep' => date( 'c' ),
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
            return $args;
        }

        public function hcpp_plugin_disabled( $plugin ) {
            if ( $plugin !== 'vscode' ) return $plugin;
            $base = $this->get_base_domain();
            $changed = false;
            foreach ( (array) glob( self::STATE_DIR . '/*.json' ) as $f ) {
                $user = basename( $f, '.json' );
                if ( ! self::valid_user( $user ) ) continue;
                $this->stop_app( $user, $base );
                $this->revoke_tokens( $user );
                $state = $this->get_state( $user );
                $domain = $state['domain'] ?? self::vscode_domain( $user, $base );
                foreach ( [ 'nginx.conf_vscode', 'nginx.ssl.conf_vscode' ] as $name ) {
                    $p = "/home/$user/conf/web/$domain/$name";
                    if ( is_file( $p ) || is_link( $p ) ) { @unlink( $p ); $changed = true; }
                }
            }
            shell_exec( 'rm -rf ' . escapeshellarg( self::RUN_DIR ) );
            if ( $changed ) $this->nginx_reload();
            return $plugin;
        }

        public function hcpp_rebooted( $args = null ) {
            // Lazy start only: /run is fresh after a reboot; nothing to start.
            return $args;
        }

        /**
         * Every 5 minutes: drop tokens whose Hestia session is gone or expired,
         * stop idle IDE instances, keep an active Hestia session alive while a
         * browser connection to the IDE is open, and maintain SSL.
         */
        public function sweep() {
            global $hcpp;
            $base = $this->get_base_domain();
            foreach ( (array) glob( self::RUN_DIR . '/*', GLOB_ONLYDIR ) as $dir ) {
                $user = basename( $dir );
                if ( ! self::valid_user( $user ) ) continue;
                $u = $this->user_info( $user );
                if ( $u === null || ( $u['SHELL'] ?? '' ) !== 'bash' || ( $u['SUSPENDED'] ?? 'no' ) === 'yes' ) {
                    $this->stop_app( $user, $base );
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
                        foreach ( $sids as $sfile ) {
                            self::session_refresh( $sfile, time() );
                        }
                    }
                } else {
                    if ( $this->app_status( $user, $base ) !== '' ) {
                        $hcpp->log( "VSCode: stopping IDE for $user (no live session)" );
                        $this->stop_app( $user, $base );
                    }
                }
                // SSL maintenance (webscale cert rotation / LE retry while self-signed)
                $state = $this->get_state( $user );
                if ( ! empty( $state['domain'] ) ) {
                    $domain = $state['domain'];
                    $ws = self::webscale_cert( $base );
                    if ( $ws ) {
                        if ( ( $state['fingerprint'] ?? '' ) !== $ws['fingerprint'] ) {
                            $ch = $this->repoint_ssl( $user, $domain, $ws );
                            if ( $ch ) $this->nginx_reload();
                            $state['cert_source'] = 'webscale';
                            $state['zone'] = $ws['zone'];
                            $state['fingerprint'] = $ws['fingerprint'];
                            $this->save_state( $user, $state );
                        }
                    } elseif ( ( $state['cert_source'] ?? '' ) === 'selfsigned' ) {
                        $last = (int) ( $state['last_le_attempt'] ?? 0 );
                        if ( time() - $last >= self::LE_RETRY && is_file( "/home/$user/conf/web/$domain/nginx.ssl.conf" ) ) {
                            $r = $this->install_ssl( $user, $domain, true );
                            if ( $r === true ) $this->nginx_reload();
                        }
                    }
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
            $base = $this->get_base_domain();
            $doc = $xpath->document;

            // The domain link lives in the heading cell; the row is its ancestor div.
            $links = $xpath->query( '//div[contains(@class,"units-table-heading-cell")]/a[contains(@href,"/edit/web/")]' );
            $hide = [];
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

                // Hide the IDE's own vscode-<user>.<base> domain from the websites list
                if ( strpos( $domain, 'vscode-' ) === 0 && substr( $domain, -strlen( '.' . $base ) ) === '.' . $base ) {
                    $hide[] = $row;
                    continue;
                }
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
                // insert before the pencil (edit) action when present, else append
                $pencil = null;
                foreach ( $xpath->query( './li[contains(@class,"units-table-row-action")]', $ul ) as $item ) {
                    if ( strpos( $item->C14N(), '/edit/web/' ) !== false ) { $pencil = $item; break; }
                }
                if ( $pencil ) $ul->insertBefore( $li, $pencil );
                else $ul->appendChild( $li );
            }
            foreach ( $hide as $row ) {
                if ( $row->parentNode ) $row->parentNode->removeChild( $row );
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
