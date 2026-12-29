<?php
/**
 * Tests for the main plugin file: what is loaded, and the check for the original plugin.
 *
 * @author Neil W. James <neil@familyjames.com>
 * @package test-simple-taxonomy-refreshed
 */

/**
 * The functions of simple-taxonomy-refreshed.php.
 *
 * WordPress runs init_staxo_refreshed() once, in tests/bootstrap.php, before PHPUnit records
 * coverage and never in wp-admin. These tests call it again. WP_UnitTestCase restores the
 * hooks after each test; the plugin's own globals are restored here.
 *
 * @group load
 */
class Test_STaxo_Load extends STaxo_Test_Case {

	/**
	 * The plugin's globals before the test.
	 *
	 * @var array
	 */
	private $saved = array();

	/**
	 * Keep the plugin's globals.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';

		foreach ( array( 'strc', 'stra', 'strw' ) as $name ) {
			$this->saved[ $name ] = ( $GLOBALS[ $name ] ?? null );
		}
	}

	/**
	 * Restore the plugin's globals, and clear the admin menu and the current screen.
	 *
	 * @return void
	 */
	public function tear_down() {
		global $menu, $submenu;
		foreach ( $this->saved as $name => $value ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- only the plugin's own globals, named in set_up().
			$GLOBALS[ $name ] = $value;
		}
		unset( $submenu[ SimpleTaxonomyRefreshed_Admin::ADMIN_SLUG ] );
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- no menu or screen is current after each test.
		$menu                      = array();
		$GLOBALS['current_screen'] = null;
		// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
		parent::tear_down();
	}

	/**
	 * Run init_staxo_refreshed() again.
	 *
	 * It defines OPTION_STAXO, which already exists here. Only that warning is accepted;
	 * PHPUnit reports any other as usual.
	 *
	 * @return bool whether it went as far as defining the constant.
	 */
	private function load_again() {
		$defined  = false;
		$previous = null;

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- to accept a single expected warning.
		$previous = set_error_handler(
			static function ( ...$args ) use ( &$defined, &$previous ) {
				// Later PHP versions may add to the text.
				if ( str_starts_with( $args[1], 'Constant OPTION_STAXO already defined' ) ) {
					$defined = true;
					return true;
				}
				return ( is_callable( $previous ) ? $previous( ...$args ) : false );
			}
		);
		try {
			init_staxo_refreshed();
		} finally {
			restore_error_handler();
		}
		return $defined;
	}

	/**
	 * Forget the admin classes' instances, so that they are created again.
	 *
	 * @return void
	 */
	private function forget_instances() {
		$GLOBALS['stra'] = null;
		foreach ( array( '', '_Config', '_Conversion', '_Import', '_Merge', '_Move', '_Order', '_Redirects', '_Rename', '_Unused' ) as $name ) {
			$property = new ReflectionProperty( 'SimpleTaxonomyRefreshed_Admin' . $name, 'instance' );
			$property->setValue( null, null );
		}
	}

	/**
	 * With the original Simple Taxonomy active, only the notice is set up.
	 */
	public function test_stops_if_original_active() {
		$client = $GLOBALS['strc'];
		add_filter(
			'active_plugins',
			static function ( $plugins ) {
				$plugins[] = 'simple-taxonomy/simple-taxonomy.php';
				return $plugins;
			}
		);
		remove_action( 'widgets_init', 'init_staxo_widget' );
		$this->assertFalse( has_action( 'admin_notices', 'alert_if_original_active' ), 'No notice before' );

		$this->assertFalse( $this->load_again(), 'It stops before the constant is defined' );

		$this->assertSame( 10, has_action( 'admin_notices', 'alert_if_original_active' ) );
		$this->assertFalse( has_action( 'widgets_init', 'init_staxo_widget' ), 'The widget is not set up' );
		$this->assertSame( $client, $GLOBALS['strc'], 'No new client' );
	}

	/**
	 * The notice is shown to those who can activate plugins, and to nobody else.
	 */
	public function test_original_active_notice() {
		$this->login( 'administrator' );
		ob_start();
		alert_if_original_active();
		$output = ob_get_clean();
		$this->assertStringContainsString( '<div class="notice notice-error">', $output );
		$this->assertStringContainsString( 'Plugin Simple Taxonomy is active.', $output );
		$this->assertStringContainsString( 'its use has been disabled.', $output );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		ob_start();
		alert_if_original_active();
		$this->assertSame( '', ob_get_clean(), 'Editor' );

		wp_set_current_user( 0 );
		ob_start();
		alert_if_original_active();
		$this->assertSame( '', ob_get_clean(), 'Visitor' );
	}

	/**
	 * Outside wp-admin: the client, the widget, its block and the redirects, but no admin screens.
	 */
	public function test_loads_front_end() {
		$this->forget_instances();
		$GLOBALS['strw'] = null;
		foreach ( array( 'init', 'widgets_init', 'template_redirect', 'the_content', 'admin_menu', 'widget_types_to_hide_from_legacy_widget_block' ) as $hook ) {
			remove_all_filters( $hook );
		}

		$this->assertTrue( $this->load_again() );

		$this->assertInstanceOf( 'SimpleTaxonomyRefreshed_Client', $GLOBALS['strc'] );
		$this->assertInstanceOf( 'SimpleTaxonomyRefreshed_Widget', $GLOBALS['strw'] );
		$this->assertNull( $GLOBALS['stra'], 'No admin class' );
		$this->assertFalse( has_action( 'admin_menu' ), 'No admin menu' );

		$this->assertSame( 1, has_action( 'init', array( 'SimpleTaxonomyRefreshed_Client', 'init' ) ) );
		$this->assertSame( 10, has_filter( 'the_content', array( 'SimpleTaxonomyRefreshed_Client', 'the_content' ) ) );
		$this->assertSame( 1, has_action( 'template_redirect', array( 'SimpleTaxonomyRefreshed_Redirects', 'maybe_redirect' ) ) );
		$this->assertSame( 10, has_action( 'widgets_init', 'init_staxo_widget' ) );
		$this->assertSame( 99999, has_action( 'init', 'staxo_widgets_block_init' ) );
		$this->assertSame( array( 'other', 'staxonomy' ), apply_filters( 'widget_types_to_hide_from_legacy_widget_block', array( 'other' ) ) );
	}

	/**
	 * In wp-admin: every screen is in the Taxonomies menu, the term tools in alphabetical order.
	 */
	public function test_loads_admin_menu() {
		global $submenu;
		$this->login( 'administrator' );
		$this->import_config( 'staxo-config-suite.json' );
		set_current_screen( 'dashboard' );
		$this->forget_instances();
		remove_all_actions( 'admin_menu' );

		$this->assertTrue( $this->load_again() );
		$this->assertInstanceOf( 'SimpleTaxonomyRefreshed_Admin', $GLOBALS['stra'] );

		do_action( 'admin_menu', '' );
		$this->assertSame(
			array(
				'All Taxonomies',
				'Add Taxonomy',
				'Term Redirects',
				'Terms Import',
				'Terms Merge',
				'Terms Migrate',
				'Terms Move',
				'Unused Terms',
				'Taxonomy List Order',
				'Rename Taxonomy Slug',
				'Configuration Export/Import',
			),
			array_values( wp_list_pluck( $submenu[ SimpleTaxonomyRefreshed_Admin::ADMIN_SLUG ], 0 ) )
		);
	}

	/**
	 * The taxonomy list has a help tab for each subject, and other screens do not get them.
	 */
	public function test_settings_help_tabs() {
		set_current_screen( 'dashboard' );
		SimpleTaxonomyRefreshed_Admin::add_help_tab();
		$this->assertSame( array(), get_current_screen()->get_help_tabs() );

		set_current_screen( 'toplevel_page_' . SimpleTaxonomyRefreshed_Admin::ADMIN_SLUG );
		SimpleTaxonomyRefreshed_Admin::add_help_tab();
		$this->assertSame(
			array( 'Taxonomy List', 'Taxonomy Definition', 'WPGraphQL', 'Admin List Filter', 'Term Count', 'Term Control' ),
			array_values( wp_list_pluck( get_current_screen()->get_help_tabs(), 'title' ) )
		);
		$this->assertNotSame( '', get_current_screen()->get_help_sidebar() );
	}
}
