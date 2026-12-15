<?php
/**
 * Launcher page (?p=vscode_launch&token=<csrf>&domain=<site>).
 *
 * Pluginable includes the panel's main.php first, so the Hestia session is
 * already validated here. The root side provisions the user, creates a token
 * file bound to this Hestia session, starts code-server if needed, and answers
 * with the IDE URL and the gate cookie to set. The page is on the same host as
 * the IDE (the panel's own web domain), so it can set the cookie itself and
 * redirect straight into /vscode/<user>/.
 */

if ( ! defined( 'HESTIA_CMD' ) && ! isset( $hcpp ) ) {
    http_response_code( 403 );
    exit;
}

global $hcpp;
$user = isset( $_SESSION['look'] ) && $_SESSION['look'] !== '' ? (string) $_SESSION['look'] : (string) ( $_SESSION['user'] ?? '' );
$user = preg_replace( '/[^a-zA-Z0-9._-]/', '', $user );
$domain = isset( $_GET['domain'] ) ? (string) $_GET['domain'] : '';
$domain = preg_replace( '/[^a-zA-Z0-9.-]/', '', $domain );
$host = isset( $_SERVER['HTTP_HOST'] ) ? preg_replace( '/:\d+$/', '', (string) $_SERVER['HTTP_HOST'] ) : '';
$host = preg_replace( '/[^a-zA-Z0-9.-]/', '', $host );
$sid = session_id();

$res = null;
if ( $user !== '' && $sid !== '' ) {
    $raw = $hcpp->run( "v-invoke-plugin vscode_launch $user $sid $domain $host" );
    if ( preg_match( '/\{"ok":.*?\}(?=\s*$|\s*<!--)/s', (string) $raw, $m ) ) $raw = $m[0];
    $decoded = json_decode( trim( (string) $raw ), true );
    if ( is_array( $decoded ) ) $res = $decoded;
}

if ( is_array( $res ) && ! empty( $res['ok'] ) && ! empty( $res['url'] ) ) {
    if ( ! headers_sent() ) {
        setcookie( $res['cookie_name'], $res['cookie_value'], [
            'expires' => 0,
            'path' => $res['cookie_path'],
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ] );
        header( 'Location: ' . $res['url'], true, 302 );
        exit;
    }
    echo '<p><a href="' . htmlspecialchars( $res['url'], ENT_QUOTES, 'UTF-8' ) . '">Open the VSCode IDE</a></p>';
    exit;
}

$error = is_array( $res ) && ! empty( $res['error'] ) ? (string) $res['error'] : 'Unable to open the VSCode IDE.';

echo '<div class="webpage-content u-mb20">'
    . '<div class="row"><div class="col-md-8">'
    . '<h1 class="u-mb10">VSCode IDE</h1>'
    . '<div class="inline-alert inline-alert-danger u-mb20">' . htmlspecialchars( $error, ENT_QUOTES, 'UTF-8' ) . '</div>'
    . '<p><a class="button button-secondary" href="/list/web/">Back to Websites</a></p>'
    . '</div></div></div>';
