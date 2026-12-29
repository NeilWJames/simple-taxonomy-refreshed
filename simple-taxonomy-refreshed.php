<?php
/**
 * Plugin Name:       Simple Taxonomy Refreshed
 * Plugin URI:        https://github.com/NeilWJames/simple-taxonomy-refreshed
 * Description:       WordPress provides simple custom taxonomy, this plugin makes it even simpler, removing the need for you to write <em>any</em> code
 *                    Converted, Standardised and Extended from Simple Taxonomy by Amaury Balmer
 * Version:           4.1.0
 * Requires at least: 6.9
 * Requires PHP:      8.2
 * Author:            Neil James
 * License:           GPL v3
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       simple-taxonomy-refreshed
 *
 * @package           simple-taxonomy-refreshed
 */

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Silence is golden.' );
}

/*
Copyright This Version 2019-26 Neil James (neil@familyjames.com)
Copyright Original Version 2010-2013 Amaury Balmer (amaury@beapi.fr)

This program is free software; you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation; either version 3 of the License, or
(at your option) any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
GNU General Public License for more details.

You should have received a copy of the GNU General Public License
along with this program; if not, write to the Free Software
Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA

*/

add_action( 'plugins_loaded', 'init_staxo_refreshed' );

/**
 * Initialise the client and set for widget/admin initialisation.
 *
 * @return void
 * @author Neil James from Amaury Balmer
 */
function init_staxo_refreshed() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound 
	// Detect if Simple Taxonomy is active. If found then bail with message.
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	if ( in_array( 'simple-taxonomy/simple-taxonomy.php', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ), true ) ) {
		// Plugin is activated. Tell administrators only (never front-end visitors).
		add_action( 'admin_notices', 'alert_if_original_active' );
		return;
	}

	// Option name.
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
	define( 'OPTION_STAXO', 'simple-taxonomy' );

	// Call client classes.
	require_once __DIR__ . '/includes/class-simpletaxonomyrefreshed-client.php';
	require_once __DIR__ . '/includes/class-simpletaxonomyrefreshed-widget.php';
	require_once __DIR__ . '/includes/class-simpletaxonomyrefreshed-redirects.php';
	// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound 
	global $strw;
	if ( ! $strw ) {
		$strw = new SimpleTaxonomyRefreshed_Widget();
		add_action( 'widgets_init', array( $strw, 'str_widgets_init' ) );
	}
	// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound 

	// Client.
	// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound 
	global $strc, $stra;
	$strc = new SimpleTaxonomyRefreshed_Client();
	// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound 

	// Redirects from old term addresses.
	SimpleTaxonomyRefreshed_Redirects::hooks();

	// Admin (Load when needed).
	if ( is_admin() ) {
		// Load admin classes.
		require_once __DIR__ . '/includes/class-simpletaxonomyrefreshed-admin.php';
		require_once __DIR__ . '/includes/class-simpletaxonomyrefreshed-admin-conversion.php';
		require_once __DIR__ . '/includes/class-simpletaxonomyrefreshed-admin-import.php';
		require_once __DIR__ . '/includes/class-simpletaxonomyrefreshed-admin-merge.php';
		require_once __DIR__ . '/includes/class-simpletaxonomyrefreshed-admin-order.php';
		require_once __DIR__ . '/includes/class-simpletaxonomyrefreshed-admin-rename.php';
		require_once __DIR__ . '/includes/class-simpletaxonomyrefreshed-admin-config.php';
		require_once __DIR__ . '/includes/class-simpletaxonomyrefreshed-admin-terms.php';
		require_once __DIR__ . '/includes/class-simpletaxonomyrefreshed-admin-move.php';
		require_once __DIR__ . '/includes/class-simpletaxonomyrefreshed-admin-unused.php';
		require_once __DIR__ . '/includes/class-simpletaxonomyrefreshed-admin-redirects.php';

		if ( ! $stra ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound 
			$stra = SimpleTaxonomyRefreshed_Admin::get_instance();
		}
		// The menu shows the tools in this order: those for terms first, in alphabetical order.
		$staxo_d = SimpleTaxonomyRefreshed_Admin_Redirects::get_instance();
		$staxo_i = SimpleTaxonomyRefreshed_Admin_Import::get_instance();
		$staxo_m = SimpleTaxonomyRefreshed_Admin_Merge::get_instance();
		$staxo_c = SimpleTaxonomyRefreshed_Admin_Conversion::get_instance();
		$staxo_v = SimpleTaxonomyRefreshed_Admin_Move::get_instance();
		$staxo_u = SimpleTaxonomyRefreshed_Admin_Unused::get_instance();
		$staxo_o = SimpleTaxonomyRefreshed_Admin_Order::get_instance();
		$staxo_r = SimpleTaxonomyRefreshed_Admin_Rename::get_instance();
		$staxo_e = SimpleTaxonomyRefreshed_Admin_Config::get_instance();
	}

	// Widget.
	add_action( 'widgets_init', 'init_staxo_widget' );

	// hide this widget from the Legacy Widget block.
	add_filter( 'widget_types_to_hide_from_legacy_widget_block', 'hide_staxonomy_widget' );

	// And its block equivalent.
	add_action( 'init', 'staxo_widgets_block_init', 99999 );
}

/**
 * Register the widget.
 *
 * @return void
 * @author Neil James
 */
function init_staxo_widget() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound 
	global $strw;
	register_widget( $strw );
}

/**
 * Don't expose widget to Legacy Widget block..
 *
 * @param string[] $widget_types  Widgets to hide.
 * @return string[]
 */
function hide_staxonomy_widget( $widget_types ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound 
	$widget_types[] = 'staxonomy';
	return $widget_types;
}

/**
 * Register the widget block.
 *
 * Call with low priority to let taxonomies be registered.
 * Do it outside the WP_Widget.
 *
 * @since 2.1.0
 */
function staxo_widgets_block_init() {
	global $strw;
	$strw->staxo_widget_block();
}

/**
 * Alert if Simple Taxonomy active.
 *
 * @return void
 * @author Neil James
 */
function alert_if_original_active() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-error">';
	// translators: Do not translate Simple Taxonomy.
	echo '<p>' . esc_html__( 'Plugin Simple Taxonomy is active.', 'simple-taxonomy-refreshed' ) . '</p>';
	// translators: Do not translate Simple Taxonomy Refreshed.
	echo '<p>' . esc_html__( 'Although Simple Taxonomy Refreshed is also active, its use has been disabled.', 'simple-taxonomy-refreshed' ) . '</p>';
	// translators: Do not translate Simple Taxonomy.
	echo '<p>' . esc_html__( 'Inactivate the plugin Simple Taxonomy to use.', 'simple-taxonomy-refreshed' ) . '</p>';
	echo '</div>';
}
