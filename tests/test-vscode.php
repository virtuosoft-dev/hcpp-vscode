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
ok( VSCode::valid_domain( 'vscode-testuser.dev.cc' ), 'valid_domain' );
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
eq( VSCode::vscode_domain( 'bob', 'dev.cc' ), 'vscode-bob.dev.cc', 'vscode_domain' );
eq( VSCode::app_name( 'bob', 'dev.cc' ), 'vscode | vscode-bob.dev.cc', 'app_name' );
ok( VSCode::valid_folder( 'bob', '/home/bob/web/example.com' ), 'valid_folder' );
ok( ! VSCode::valid_folder( 'bob', '/home/alice/web/example.com' ), 'valid_folder other user' );
ok( ! VSCode::valid_folder( 'bob', '/home/bob/web/../alice' ), 'valid_folder traversal' );
eq( VSCode::launcher_url( 'bob', 'dev.cc', 'abc' ), 'https://vscode-bob.dev.cc/__login?t=abc', 'launcher_url' );
eq( VSCode::launcher_url( 'bob', 'dev.cc', 'abc', '/home/bob/web/example.com' ),
    'https://vscode-bob.dev.cc/__login?t=abc&folder=%2Fhome%2Fbob%2Fweb%2Fexample.com', 'launcher_url folder' );
eq( VSCode::launcher_url( 'bob', 'dev.cc', 'abc', '/etc/passwd' ), 'https://vscode-bob.dev.cc/__login?t=abc', 'launcher_url bad folder dropped' );

// --- nginx include
$c = VSCode::include_conf( 'bob' );
ok( strpos( $c, "auth_request /_vscode_auth;" ) !== false, 'include: server level auth_request' );
ok( strpos( $c, "location = /__login {\n    auth_request off;" ) !== false, 'include: login exempt from gate' );
ok( strpos( $c, "if (-f /run/vscode/bob/\$vscode_tok) { return 200; }" ) !== false, 'include: token file check' );
ok( strpos( $c, 'proxy_pass http://unix:/run/vscode/bob/ide.sock:/;' ) !== false, 'include: unix socket upstream' );
ok( strpos( $c, 'Set-Cookie "vscode_auth=$vscode_tok; Path=/; Secure; HttpOnly; SameSite=Lax"' ) !== false, 'include: httpOnly cookie' );
ok( strpos( $c, '^/home/bob/web/[A-Za-z0-9._-]+$' ) !== false, 'include: folder whitelist' );
ok( strpos( $c, "error_page 403 = @vscode_denied;" ) !== false, 'include: denied page' );
ok( substr_count( $c, 'open_file_cache off;' ) === 2, 'include: no open_file_cache on token checks (revocation is immediate)' );
ok( strpos( $c, "location / {" ) !== false && strpos( $c, "proxy_set_header Upgrade \$http_upgrade;" ) !== false, 'include: websocket proxy' );

// --- code-server yaml + pm2 config
$y = VSCode::code_server_yaml( 'bob' );
ok( strpos( $y, "auth: none\n" ) !== false, 'yaml: auth none' );
ok( strpos( $y, "socket: /run/vscode/bob/ide.sock\n" ) !== false, 'yaml: socket' );
ok( strpos( $y, 'idle-timeout-seconds: 900' ) !== false, 'yaml: idle timeout' );
ok( strpos( $y, 'disable-telemetry: true' ) !== false, 'yaml: telemetry off' );
$j = VSCode::pm2_config_js( 'bob', 'dev.cc' );
ok( strpos( $j, '"vscode | vscode-bob.dev.cc"' ) !== false, 'pm2: name' );
ok( strpos( $j, "/opt/code-server/out/node/entry.js" ) !== false, 'pm2: entry script' );
ok( strpos( $j, "/opt/code-server/lib/node" ) !== false, 'pm2: bundled node interpreter' );
ok( strpos( $j, "cwd: '/home/bob/web/vscode-bob.dev.cc'" ) !== false, 'pm2: cwd' );
ok( strpos( $j, 'autorestart: false' ) !== false, 'pm2: no autorestart (idle exit stays stopped)' );
ok( strpos( VSCode::tmpfiles_conf( 'bob' ), 'd /run/vscode/bob 0750 bob www-data -' ) !== false, 'tmpfiles' );

// --- session parsing (php serialize_handler format)
$sample = 'user|s:8:"testuser";look|s:0:"";VERSION|s:5:"1.9.0";LAST_ACTIVITY|i:1700000000;INACTIVE_SESSION_TIMEOUT|s:2:"60";token|s:32:"0123456789abcdef0123456789abcdef";';
$d = VSCode::parse_session( $sample );
eq( $d['user'], 'testuser', 'session user' );
eq( $d['LAST_ACTIVITY'], 1700000000, 'session LAST_ACTIVITY' );
eq( $d['INACTIVE_SESSION_TIMEOUT'], 60, 'session timeout string' );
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

// --- ssl repoint
$conf = "server {\n\tlisten 1.2.3.4:443 ssl;\n\tssl_certificate /home/bob/conf/web/x/ssl/x.pem;\n\tssl_certificate_key /home/bob/conf/web/x/ssl/x.key;\n}\n";
list( $changed, $new ) = VSCode::repoint_ssl_conf( $conf, '/ws/fullchain.pem', '/ws/privkey.pem' );
ok( $changed, 'repoint changed' );
ok( strpos( $new, "ssl_certificate /ws/fullchain.pem;" ) !== false, 'repoint cert' );
ok( strpos( $new, "ssl_certificate_key /ws/privkey.pem;" ) !== false, 'repoint key' );
ok( strpos( $new, "listen 1.2.3.4:443 ssl;" ) !== false, 'repoint keeps rest' );
list( $changed2, $same ) = VSCode::repoint_ssl_conf( $new, '/ws/fullchain.pem', '/ws/privkey.pem' );
ok( ! $changed2 && $same === $new, 'repoint idempotent' );

// --- webscale cert selection uses SAN + validity
$wdir = sys_get_temp_dir() . '/vscode-ws-test-' . getmypid();
@mkdir( $wdir . '/dev.cc', 0700, true );
$ossl = trim( (string) shell_exec( 'openssl version 2>/dev/null' ) );
if ( $ossl !== '' ) {
    $cnf = $wdir . '/san.cnf';
    file_put_contents( $cnf, "[req]\ndistinguished_name=dn\nx509_extensions=v3\nprompt=no\n[dn]\nCN=dev.cc\n[v3]\nsubjectAltName=DNS:*.dev.cc\n" );
    shell_exec( 'openssl req -x509 -newkey rsa:2048 -nodes -keyout ' . escapeshellarg( $wdir . '/dev.cc/privkey.pem' ) .
        ' -out ' . escapeshellarg( $wdir . '/dev.cc/fullchain.pem' ) . ' -days 2 -config ' . escapeshellarg( $cnf ) . ' 2>/dev/null' );
    $ws = VSCode::webscale_cert( 'dev.cc', $wdir );
    ok( is_array( $ws ) && $ws['zone'] === 'dev.cc', 'webscale_cert finds wildcard' );
    ok( is_array( $ws ) && $ws['cert'] === $wdir . '/dev.cc/fullchain.pem', 'webscale_cert paths' );
    ok( is_array( $ws ) && strlen( $ws['fingerprint'] ) === 64, 'webscale_cert fingerprint' );
    ok( VSCode::webscale_cert( 'other.cc', $wdir ) === null, 'webscale_cert no other zone' );
    // a cert for a different name must not be accepted
    @mkdir( $wdir . '/bad.cc', 0700, true );
    shell_exec( 'openssl req -x509 -newkey rsa:2048 -nodes -keyout ' . escapeshellarg( $wdir . '/bad.cc/privkey.pem' ) .
        ' -out ' . escapeshellarg( $wdir . '/bad.cc/fullchain.pem' ) . ' -days 2 -subj /CN=bad.cc 2>/dev/null' );
    ok( VSCode::webscale_cert( 'bad.cc', $wdir ) === null, 'webscale_cert rejects non-wildcard SAN' );
} else {
    echo "skip webscale cert tests (no openssl)\n";
}
shell_exec( 'rm -rf ' . escapeshellarg( $wdir ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail === 0 ? 0 : 1 );
