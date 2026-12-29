<?php
/**
 * Simple Taxonomy Admin Redirects class file.
 *
 * @package simple-taxonomy-refreshed
 * @author Neil James
 */

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Silence is golden.' );
}

/**
 * Term Redirects: list the redirects from old addresses of term pages, and remove them.
 *
 * @package simple-taxonomy-refreshed
 * @since 4.1.0
 */
class SimpleTaxonomyRefreshed_Admin_Redirects {
	const REDIRECTS_SLUG = 'staxo_redirects';

	/**
	 * Instance variable to ensure singleton.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Call to construct the singleton instance.
	 *
	 * @return object
	 */
	final public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new SimpleTaxonomyRefreshed_Admin_Redirects();
		}
		return self::$instance;
	}

	/**
	 * Protected Constructor
	 *
	 * @return void
	 */
	final protected function __construct() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 20 );
	}

	/**
	 * Add settings menu page.
	 *
	 * @return void
	 */
	public static function add_menu() {
		add_submenu_page( SimpleTaxonomyRefreshed_Admin::ADMIN_SLUG, __( 'Term Redirects', 'simple-taxonomy-refreshed' ), __( 'Term Redirects', 'simple-taxonomy-refreshed' ), 'manage_options', self::REDIRECTS_SLUG, array( __CLASS__, 'page_redirects' ) );

		// help text.
		add_action( 'load-taxonomies_page_' . self::REDIRECTS_SLUG, array( __CLASS__, 'add_help_tab' ) );
	}

	/**
	 * Display the page.
	 *
	 * @return void
	 */
	public static function page_redirects() {
		echo '<div class="wrap"><h1>' . esc_html__( 'Term Redirects', 'simple-taxonomy-refreshed' ) . '</h1>';

		if ( isset( $_POST['staxo_remove'] ) ) {
			check_admin_referer( self::REDIRECTS_SLUG );
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have the necessary permissions.', 'simple-taxonomy-refreshed' ), '', array( 'response' => 403 ) );
			}
			// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared with the stored addresses.
			$terms = ( isset( $_POST['old_terms'] ) ? array_filter( (array) wp_unslash( $_POST['old_terms'] ), 'is_string' ) : array() );
			$bases = ( isset( $_POST['old_bases'] ) ? array_filter( (array) wp_unslash( $_POST['old_bases'] ), 'is_string' ) : array() );
			// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$removed = SimpleTaxonomyRefreshed_Redirects::remove( $terms, $bases );
			echo '<div class="notice notice-success inline"><p>' . esc_html(
				sprintf(
					// translators: %s is a number of redirects.
					_n( '%s redirect removed.', '%s redirects removed.', $removed, 'simple-taxonomy-refreshed' ),
					number_format_i18n( $removed )
				)
			) . '</p></div>';
		}

		echo '<p>' . esc_html__( 'Visitors and search engines that use the old address of a term page are sent to the new one. Redirects are added by Terms Merge, Terms Move, Rename Taxonomy Slug and a change of the rewrite slug of a taxonomy.', 'simple-taxonomy-refreshed' ) . '</p>';

		$redirects = SimpleTaxonomyRefreshed_Redirects::get();
		if ( empty( $redirects['terms'] ) && empty( $redirects['bases'] ) ) {
			echo '<p>' . esc_html__( 'There are no redirects.', 'simple-taxonomy-refreshed' ) . '</p></div>';
			return;
		}

		$reasons = array(
			'merge' => __( 'Terms Merge', 'simple-taxonomy-refreshed' ),
			'move'  => __( 'Terms Move', 'simple-taxonomy-refreshed' ),
		);
		echo '<form action="' . esc_url( admin_url( 'admin.php?page=' . self::REDIRECTS_SLUG ) ) . '" method="post">';
		wp_nonce_field( self::REDIRECTS_SLUG );
		echo '<table class="widefat striped"><thead><tr>';
		echo '<td class="manage-column check-column"><input type="checkbox" id="cb-select-all-1" /><label for="cb-select-all-1"><span class="screen-reader-text">' . esc_html__( 'Select All', 'simple-taxonomy-refreshed' ) . '</span></label></td>';
		foreach ( array( __( 'Old address', 'simple-taxonomy-refreshed' ), __( 'Leads to', 'simple-taxonomy-refreshed' ), __( 'Added by', 'simple-taxonomy-refreshed' ), __( 'Date', 'simple-taxonomy-refreshed' ) ) as $heading ) {
			echo '<th scope="col" class="manage-column">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$i = 0;
		foreach ( $redirects['bases'] as $base => $entry ) {
			$tax_obj = get_taxonomy( $entry['taxonomy'] );
			// translators: %s is a taxonomy label.
			$target = ( false === $tax_obj ? __( 'The taxonomy no longer exists', 'simple-taxonomy-refreshed' ) : sprintf( __( 'The same term of %s', 'simple-taxonomy-refreshed' ), $tax_obj->label ) );
			self::row( ++$i, 'old_bases', (string) $base, '/' . $base . '/…', $target, '', __( 'Change of slug', 'simple-taxonomy-refreshed' ), $entry['time'] );
		}
		foreach ( $redirects['terms'] as $address => $entry ) {
			$term = get_term( (int) $entry['term'] );
			$link = ( $term instanceof WP_Term ? get_term_link( $term ) : '' );
			$link = ( is_string( $link ) ? $link : '' );
			$name = ( $term instanceof WP_Term ? $term->name : __( 'The term no longer exists', 'simple-taxonomy-refreshed' ) );
			self::row( ++$i, 'old_terms', (string) $address, ( str_starts_with( (string) $address, '?' ) ? '/' . $address : '/' . $address . '/' ), $name, $link, ( $reasons[ $entry['reason'] ] ?? '' ), $entry['time'] );
		}
		echo '</tbody></table>';
		submit_button( __( 'Remove the chosen redirects', 'simple-taxonomy-refreshed' ), 'primary', 'staxo_remove' );
		echo '</form></div>';
	}

	/**
	 * Output a row of the list.
	 *
	 * @param int    $number row number.
	 * @param string $field  name of the tick box.
	 * @param string $value  its value.
	 * @param string $old    old address, as shown.
	 * @param string $target where it leads.
	 * @param string $link   link to that, or ''.
	 * @param string $reason what added it.
	 * @param int    $time   when.
	 * @return void
	 */
	private static function row( $number, $field, $value, $old, $target, $link, $reason, $time ) {
		echo '<tr><th scope="row" class="check-column"><input type="checkbox" name="' . esc_attr( $field ) . '[]" id="staxo-redirect-' . esc_attr( (string) $number ) . '" value="' . esc_attr( $value ) . '" /></th>';
		echo '<td><label for="staxo-redirect-' . esc_attr( (string) $number ) . '">' . esc_html( $old ) . '</label></td><td>';
		if ( '' === $link ) {
			echo esc_html( $target );
		} else {
			echo '<a href="' . esc_url( $link ) . '">' . esc_html( $target ) . '</a>';
		}
		echo '</td><td>' . esc_html( $reason ) . '</td><td>' . esc_html( (string) wp_date( (string) get_option( 'date_format' ), $time ) ) . '</td></tr>';
	}

	/**
	 * Adds help tabs to help tab API.
	 *
	 * @return void
	 */
	public static function add_help_tab() {
		SimpleTaxonomyRefreshed_Admin_Terms::help(
			array(
				__( 'This list shows the old addresses of term pages that are redirected, permanently (301), to the new ones.', 'simple-taxonomy-refreshed' ),
				__( 'A redirect is only used when nothing else is found at the old address, so a new term or page with that address takes its place.', 'simple-taxonomy-refreshed' ),
				__( 'If you remove a redirect, its old address gives "page not found" again.', 'simple-taxonomy-refreshed' ),
			)
		);
	}
}
