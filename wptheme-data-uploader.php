<?php
/**
 * Plugin Name: WPTheme Data Uploader
 * Description: Reads a zip of JSON files + media and feeds pages, custom post types, taxonomy terms, ACF fields, theme options and menus.
 * Version: 1.1.0
 * Requires PHP: 7.4
 * Author: Shimanta Das
 * Author URI: https://microcodes.in
 * License: GPLv2 or later
 * Text Domain: wptheme-data-uploader
 */
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/includes/class-importer.php';
require_once __DIR__ . '/includes/admin-page.php';
