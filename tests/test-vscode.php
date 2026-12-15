<?php
/**
 * Unit tests for the pure helpers in vscode.php. No root, no network, no Hestia.
 * Run: php tests/test-vscode.php
 */
require_once __DIR__ . '/../vscode.php';

$pass = 0; $fail = 0;
function ok( $cond, $name ) {
    global $pass, $fail;
    if ( $cond ) { $pass++; echo "ok   $name\n"; }
    else { $fail++; echo "FAIL $name\n"; }
}
function eq( $got, $want, $name ) { ok( $got === $want, $name . ( $got === $want ? '' : ' (got ' . var_export( $got, true ) . ')' ) ); }

// --- validators
ok( VSCode::valid_user( 'testuser' ), 'valid_user testuser' );
ok( ! VSCode::valid_user( 'a;rm -rf /' ), 'valid_user rejects command' );
ok( ! VSCode::valid_user( '' ), 'valid_user rejects empty' );
ok( VSCode::valid_domain( 'cp200.dev.cc' ), 'valid_domain' );
ok( ! VSCode::valid_domain( 'bad domain' ), 'valid_domain rejects space' );
ok( ! VSCode::valid_domain( '../../../etc/passwd' ), 'valid_domain rejects traversal' );
ok( VSCode::valid_token( str_repeat( 'a', 64 ) ), 'valid_token' );
ok( ! VSCode::valid_token( str_repeat( 'A', 64 ) ), 'valid_token rejects uppercase' );
ok( ! VSCode::valid_token( str_repeat( 'a', 63 ) ), 'valid_token rejects short' );
ok( VSCode::valid_session_id( 'abcdef123456' ), 'valid_session_id' );
ok( ! VSCode::valid_session_id( 'x/../../y' ), 'valid_session_id rejects slash' );
ok( VSCode::valid_token( VSCode::new_token() ), 'new_token format' );
ok( VSCode::new_token() !== VSCode::new_token(), 'new_token unique' );

// --- naming / urls
eq( VSCode::ide_path( 'bob' ), '/vscode/bob/', 'ide_path' );
eq( VSCode::cookie_name( 'bob' ), 'vscode_auth_bob', 'cookie_name' );
eq( VSCode::app_name( 'bob' ), 'vscode | bob', 'app_name' );
eq( VSCode::app_dir( 'bob' ), '/home/bob/web/vscode-ide', 'app_dir' );
eq( VSCode::legacy_domain( 'bob', 'dev.cc' ), 'vscode-bob.dev.cc', 'legacy_domain' );
ok( VSCode::valid_folder( 'bob', '/home/bob/web/example.com' ), 'valid_folder' );
ok( ! VSCode::valid_folder( 'bob', '/home/alice/web/example.com' ), 'valid_folder other user' );
ok( ! VSCode::valid_folder( 'bob', '/home/bob/web/../alice' ), 'valid_folder traversal' );
eq( VSCode::launcher_url( 'cp200.dev.cc', 'bob' ), 'https://cp200.dev.cc/vscode/bob/', 'launcher_url' );
eq( VSCode::launcher_url( 'cp200.dev.cc', 'bob', '/home/bob/web/example.com' ),
    'https://cp200.dev.cc/vscode/bob/?folder=%2Fhome%2Fbob%2Fweb%2Fexample.com', 'launcher_url folder' );
eq( VSCode::launcher_url( 'cp200.dev.cc', 'bob', '/etc/passwd' ), 'https://cp200.dev.cc/vscode/bob/', 'launcher_url bad folder dropped' );

// --- nginx include: one location set per user, prefix stripped, gated
$c = VSCode::include_conf( 'bob' );
ok( strpos( $c, "location = /vscode/bob/__auth {\n    internal;" ) !== false, 'include: auth subrequest location' );
ok( strpos( $c, "if (\$cookie_vscode_auth_bob ~ \"^[a-f0-9]{64}\$\")" ) !== false, 'include: per-user cookie' );
ok( strpos( $c, "if (-f /run/vscode/bob/\$vscode_tok) { return 200; }" ) !== false, 'include: token file check' );
ok( strpos( $c, "location = /vscode/bob {\n    return 301 /vscode/bob/;" ) !== false, 'include: slash redirect' );
ok( strpos( $c, "location ^~ /vscode/bob/ {\n    auth_request /vscode/bob/__auth;" ) !== false, 'include: gated prefix location' );
ok( strpos( $c, "proxy_pass http://unix:/run/vscode/bob/ide.sock:/;" ) !== false, 'include: socket upstream with prefix stripped' );
ok( strpos( $c, "proxy_redirect ~^(/.*)\$ /vscode/bob\$1;" ) !== false, 'include: redirects keep the prefix' );
ok( strpos( $c, "proxy_set_header Upgrade \$http_upgrade;" ) !== false, 'include: websocket proxy' );
ok( strpos( $c, "add_header Upgrade \$http_upgrade always;" ) !== false, 'include: restores the Upgrade header on 101 (Hestia templates proxy_hide_header it)' );
ok( substr_count( $c, 'open_file_cache off;' ) === 1, 'include: revocation is immediate' );
ok( strpos( $c, "__login" ) === false, 'include: no login endpoint needed (the panel page sets the cookie)' );
ok( strpos( $c, 'location / {' ) === false, 'include: never defines a root location' );
ok( strpos( $c, 'location ^~ /vscode/bob/' ) !== false && strpos( $c, 'location ^~ /vscode/bob/' ) === strrpos( $c, 'location ^~ ' ), 'include: one prefix location per user' );
$d = VSCode::denied_location();
ok( strpos( $d, 'location @vscode_denied {' ) !== false, 'denied location defined once per panel file' );

// --- code-server yaml + pm2 config
$y = VSCode::code_server_yaml( 'bob' );
ok( strpos( $y, "auth: none\n" ) !== false, 'yaml: auth none' );
ok( strpos( $y, "socket: /run/vscode/bob/ide.sock\n" ) !== false, 'yaml: socket' );
ok( strpos( $y, 'idle-timeout-seconds: 900' ) !== false, 'yaml: idle timeout' );
ok( strpos( $y, 'disable-telemetry: true' ) !== false, 'yaml: telemetry off' );
$j = VSCode::pm2_config_js( 'bob' );
ok( strpos( $j, '"vscode | bob"' ) !== false, 'pm2: name' );
ok( strpos( $j, "/opt/code-server/out/node/entry.js" ) !== false, 'pm2: entry script' );
ok( strpos( $j, "/opt/code-server/lib/node" ) !== false, 'pm2: bundled node interpreter' );
ok( strpos( $j, "cwd: '/home/bob/web/vscode-ide'" ) !== false, 'pm2: cwd' );
ok( strpos( $j, 'autorestart: false' ) !== false, 'pm2: no autorestart (idle exit stays stopped)' );
ok( strpos( $j, "VSCODE_PROXY_URI: '/vscode/bob/proxy/{{port}}'" ) !== false, 'pm2: port proxy links keep the prefix' );
ok( strpos( VSCode::tmpfiles_conf( 'bob' ), 'd /run/vscode/bob 0750 bob www-data -' ) !== false, 'tmpfiles' );

// --- session parsing (php serialize_handler format)
$sample = 'user|s:8:"testuser";look|s:0:"";VERSION|s:5:"1.9.0";LAST_ACTIVITY|i:1700000000;INACTIVE_SESSION_TIMEOUT|s:2:"60";token|s:32:"0123456789abcdef0123456789abcdef";';
$d = VSCode::parse_session( $sample );
eq( $d['user'], 'testuser', 'session user' );
eq( $d['LAST_ACTIVITY'], 1700000000, 'session LAST_ACTIVITY' );
eq( $d['INACTIVE_SESSION_TIMEOUT'], 60, 'session timeout string' );
eq( $d['token'], '0123456789abcdef0123456789abcdef', 'session csrf token' );
ok( VSCode::session_valid( $d, 'testuser', 1700000000 + 3599 ), 'session valid before expiry' );
ok( ! VSCode::session_valid( $d, 'testuser', 1700000000 + 3601 ), 'session expired' );
ok( ! VSCode::session_valid( $d, 'other', 1700000000 ), 'session other user' );
$look = VSCode::parse_session( 'user|s:5:"admin";look|s:8:"testuser";LAST_ACTIVITY|i:100;INACTIVE_SESSION_TIMEOUT|i:5;' );
ok( VSCode::session_valid( $look, 'testuser', 200 ), 'session look user accepted' );
ok( VSCode::session_valid( $look, 'admin', 200 ), 'session admin accepted' );
ok( ! VSCode::session_valid( VSCode::parse_session( 'user|s:3:"bob";' ), 'bob', 1 ), 'session without timestamps invalid' );

// --- session refresh (flock + rewrite)
$tmp = sys_get_temp_dir() . '/vscode-sess-test-' . getmypid();
file_put_contents( $tmp, $sample );
ok( VSCode::session_refresh( $tmp, 1700001234 ), 'session_refresh returns true' );
$after = file_get_contents( $tmp );
ok( strpos( $after, 'LAST_ACTIVITY|i:1700001234;' ) !== false, 'session_refresh new value' );
ok( strpos( $after, 'token|s:32:"0123456789abcdef0123456789abcdef";' ) !== false, 'session_refresh keeps other fields' );
ok( strpos( $after, 'INACTIVE_SESSION_TIMEOUT|s:2:"60";' ) !== false, 'session_refresh keeps timeout' );
@unlink( $tmp );

echo "\n$pass passed, $fail failed\n";
exit( $fail === 0 ? 0 : 1 );
