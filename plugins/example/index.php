<?php
/**
 * Plugin Name: Updates Template
 * Description: Minimal reference plugin for self-hosted WordPress plugin updates.
 * Version:     1.0.0
 * Requires at least: 7.1
 * Tested up to: 7.1
 * Requires PHP: 8.3
 * Author:      Tomas Mulder
 * Author URI:  https://www.thinkaquamarine.com
 * Update URI:  https://github.com/tcmulder
 * License:     GPL-2.0-or-later
 * Text Domain: updates-template
 *
 * @package Updates_Template
 */

defined( 'ABSPATH' ) || exit;

// Enable updates (create new release via `wp create-release-<plugin-slug>` or manually updating the .zip/.json files within updates/).
require_once plugin_dir_path( __FILE__ ) . 'updates/index.php';
