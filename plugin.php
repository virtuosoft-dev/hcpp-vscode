<?php
/**
 * Plugin Name: VSCode
 * Plugin URI: https://github.com/virtuosoft-dev/hcpp-vscode
 * Description: Browser VSCode (code-server) IDE for each HestiaCP user's websites.
 * Version: 2.0.0
 * Author: Stephen J. Carnam
 */

// Register the install and uninstall scripts
global $hcpp;
require_once( dirname(__FILE__) . '/vscode.php' );

$hcpp->register_install_script( dirname(__FILE__) . '/install' );
$hcpp->register_uninstall_script( dirname(__FILE__) . '/uninstall' );
$hcpp->register_plugin( VSCode::class );
