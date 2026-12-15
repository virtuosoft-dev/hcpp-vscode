<?php
/**
 * Launcher page (?p=vscode_launch&domain=example.com).
 *
 * Pluginable includes the panel's main.php first, so the Hestia session is
 * already validated here. Ask the root side for a short-lived token bound to
 * this session, then redirect the browser to the per-user IDE host; the IDE's
 * nginx gate swaps the token for an HttpOnly cookie scoped to that host.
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
$sid = session_id();

$url = '';
$error = 'Unable to open the VSCode IDE.';
if ( $user !== '' && $sid !== '' ) {
    $raw = $hcpp->run( "v-invoke-plugin vscode_launch $user $sid $domain" );
    // The root side may be echoed before/after other output (pluginable append); find our JSON object
    if ( preg_match( '/\{"ok":.*?\}(?=\s*$|\s*<!--)/s', (string) $raw, $m ) ) $raw = $m[0];
    $res = json_decode( trim( (string) $raw ), true );
    if ( is_array( $res ) && ! empty( $res['ok'] ) && ! empty( $res['url'] ) ) {
        $url = (string) $res['url'];
    } elseif ( is_array( $res ) && ! empty( $res['error'] ) ) {
        $error = (string) $res['error'];
    }
}

if ( $url !== '' ) {
    if ( ! headers_sent() ) {
        header( 'Location: ' . $url, true, 302 );
        exit;
    }
    echo '<meta http-equiv="refresh" content="0;url=' . htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ) . '">';
    echo '<p><a href="' . htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ) . '">Open the VSCode IDE</a></p>';
    exit;
}

echo '<div class="webpage-content u-mb20">'
    . '<div class="row"><div class="col-md-8">'
    . '<h1 class="u-mb10">VSCode IDE</h1>'
    . '<div class="inline-alert inline-alert-danger u-mb20">' . htmlspecialchars( $error, ENT_QUOTES, 'UTF-8' ) . '</div>'
    . '<p><a class="button button-secondary" href="/list/web/">Back to Websites</a></p>'
    . '</div></div></div>';
