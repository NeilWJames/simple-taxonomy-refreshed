<?php
/**
 * Simple Taxonomy Admin Unused class file.
 *
 * @package simple-taxonomy-refreshed
 * @author Neil James
 */

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Silence is golden.' );
}

/**
 * Unused Terms: find the terms that no post has, and delete them.
 *
 * @package simple-taxonomy-refreshed
 * @since 4.1.0
 */
class SimpleTaxonomyRefreshed_Admin_Unused {
	const UNUSED_SLUG = 'staxo_unused';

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
			self::$instance = new SimpleTaxonomyRefreshed_Admin_Unused();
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
		add_submenu_page( SimpleTaxonomyRefreshed_Admin::ADMIN_SLUG, __( 'Unused Terms', 'simple-taxonomy-refreshed' ), __( 'Unused Terms', 'simple-taxonomy-refreshed' ), 'manage_options', self::UNUSED_SLUG, array( __CLASS__, 'page_unused' ) );

		// help text.
		add_action( 'load-taxonomies_page_' . self::UNUSED_SLUG, array( __CLASS__, 'add_help_tab' ) );
	}

	/**
	 * Whether the user may delete terms of a taxonomy.
	 *
	 * @param WP_Taxonomy $taxonomy taxonomy.
	 * @return bool
	 */
	public static function can_delete( $taxonomy ) {
		return current_user_can( $taxonomy->cap->manage_terms ) && current_user_can( $taxonomy->cap->delete_terms );
	}

	/**
	 * The terms that no post has, whatever its status.
	 *
	 * Left out: a term with a child (at any level) that is used, and the default term.
	 *
	 * @param string $taxonomy taxonomy name.
	 * @return array<int, array{term: WP_Term, level: int}> as SimpleTaxonomyRefreshed_Admin_Terms::ordered().
	 */
	public static function find( $taxonomy ) {
		$terms   = SimpleTaxonomyRefreshed_Admin_Terms::ordered( $taxonomy );
		$usage   = SimpleTaxonomyRefreshed_Admin_Terms::usage( $taxonomy );
		$default = SimpleTaxonomyRefreshed_Admin_Terms::default_term( $taxonomy );
		if ( $default > 0 ) {
			$usage[ $default ] = 1;
		}

		// Children come after their parents, so working backwards marks every ancestor of a used term.
		foreach ( array_reverse( $terms, true ) as $id => $item ) {
			if ( isset( $usage[ $id ] ) && $item['term']->parent > 0 ) {
				$usage[ $item['term']->parent ] = 1;
			}
		}

		return array_diff_key( $terms, $usage );
	}

	/**
	 * Delete terms, if they are still unused.
	 *
	 * @param int[]  $ids      terms.
	 * @param string $taxonomy taxonomy name.
	 * @return array{deleted: int, kept: string[]} number deleted, and the names of those that were not.
	 */
	public static function delete( $ids, $taxonomy ) {
		$unused = self::find( $taxonomy );
		$done   = array(
			'deleted' => 0,
			'kept'    => array(),
		);
		// Children first, so that they are not moved up before they are deleted.
		foreach ( array_reverse( $unused, true ) as $id => $item ) {
			if ( in_array( $id, $ids, true ) && true === wp_delete_term( $id, $taxonomy ) ) {
				++$done['deleted'];
			}
		}
		foreach ( $ids as $id ) {
			$term = get_term( $id, $taxonomy );
			if ( $term instanceof WP_Term ) {
				$done['kept'][] = $term->name;
			}
		}

		return $done;
	}

	/**
	 * Display the page: choose the taxonomy, choose the terms, confirm.
	 *
	 * @return void
	 */
	public static function page_unused() {
		echo '<div class="wrap"><h1>' . esc_html__( 'Unused Terms', 'simple-taxonomy-refreshed' ) . '</h1>';

		$step     = '';
		$taxonomy = '';
		if ( isset( $_POST['staxo_step'] ) ) {
			check_admin_referer( self::UNUSED_SLUG );
			$step       = sanitize_key( $_POST['staxo_step'] );
			$taxonomy   = ( isset( $_POST['taxonomy'] ) ? sanitize_key( $_POST['taxonomy'] ) : '' );
			$ids        = ( isset( $_POST['terms'] ) ? wp_unslash( $_POST['terms'] ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- valid_ids() makes integers of them.
			$taxonomies = SimpleTaxonomyRefreshed_Admin_Terms::taxonomies();
			if ( ! isset( $taxonomies[ $taxonomy ] ) ) {
				wp_die( esc_html__( 'Invalid taxonomy.', 'simple-taxonomy-refreshed' ), '', array( 'response' => 400 ) );
			}
			if ( ! current_user_can( 'manage_options' ) || ! self::can_delete( $taxonomies[ $taxonomy ] ) ) {
				wp_die( esc_html__( 'You do not have the necessary permissions.', 'simple-taxonomy-refreshed' ), '', array( 'response' => 403 ) );
			}
			$ids = SimpleTaxonomyRefreshed_Admin_Terms::valid_ids( $ids, $taxonomy );

			if ( 'list' !== $step && empty( $ids ) ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Choose at least one term.', 'simple-taxonomy-refreshed' ) . '</p></div>';
				$step = 'list';
			}
			if ( 'check' === $step ) {
				self::step_check( $ids, $taxonomy );
				echo '</div>';
				return;
			}
			if ( 'delete' === $step ) {
				self::result( self::delete( $ids, $taxonomy ) );
			}
		}

		echo '<p>' . esc_html__( 'Find the terms of a taxonomy that no post has, and delete those you do not need. Posts of every status are looked at, including drafts and posts in the trash.', 'simple-taxonomy-refreshed' ) . '</p>';
		self::form_open( 'list' );
		SimpleTaxonomyRefreshed_Admin_Terms::taxonomy_select( 'taxonomy', __( 'Taxonomy', 'simple-taxonomy-refreshed' ), $taxonomy, array( __CLASS__, 'can_delete' ) );
		submit_button( __( 'Find unused terms', 'simple-taxonomy-refreshed' ), ( '' === $taxonomy ? 'primary' : 'secondary' ) );
		echo '</form>';
		if ( '' !== $taxonomy ) {
			self::step_list( $taxonomy );
		}
		echo '</div>';
	}

	/**
	 * Start the form of a step.
	 *
	 * @param string $next step it leads to.
	 * @return void
	 */
	private static function form_open( $next ) {
		echo '<form action="' . esc_url( admin_url( 'admin.php?page=' . self::UNUSED_SLUG ) ) . '" method="post">';
		wp_nonce_field( self::UNUSED_SLUG );
		echo '<input type="hidden" name="staxo_step" value="' . esc_attr( $next ) . '" />';
	}

	/**
	 * List the unused terms.
	 *
	 * @param string $taxonomy taxonomy name.
	 * @return void
	 */
	private static function step_list( $taxonomy ) {
		$terms = self::find( $taxonomy );
		// translators: %s is a taxonomy label.
		echo '<h2>' . esc_html( sprintf( __( 'Unused terms of %s', 'simple-taxonomy-refreshed' ), get_taxonomy( $taxonomy )->label ) ) . '</h2>';
		if ( empty( $terms ) ) {
			echo '<p>' . esc_html__( 'There are none.', 'simple-taxonomy-refreshed' ) . '</p>';
			return;
		}
		self::form_open( 'check' );
		echo '<input type="hidden" name="taxonomy" value="' . esc_attr( $taxonomy ) . '" />';
		SimpleTaxonomyRefreshed_Admin_Terms::table(
			$terms,
			array(
				__( 'Slug', 'simple-taxonomy-refreshed' ) => static function ( $term ) {
					return urldecode( $term->slug );
				},
				__( 'Description', 'simple-taxonomy-refreshed' ) => static function ( $term ) {
					return wp_trim_words( $term->description, 12 );
				},
				__( 'In a menu', 'simple-taxonomy-refreshed' ) => static function ( $term ) {
					return ( empty( wp_get_associated_nav_menu_items( $term->term_id, 'taxonomy', $term->taxonomy ) ) ? '' : __( 'Yes', 'simple-taxonomy-refreshed' ) );
				},
			)
		);
		submit_button( __( 'Delete the chosen terms', 'simple-taxonomy-refreshed' ) );
		echo '</form>';
	}

	/**
	 * Ask for confirmation.
	 *
	 * @param int[]  $ids      terms.
	 * @param string $taxonomy taxonomy name.
	 * @return void
	 */
	private static function step_check( $ids, $taxonomy ) {
		echo '<p><strong>' . esc_html(
			sprintf(
				// translators: %1$s is a number of terms; %2$s is a taxonomy label.
				_n( '%1$s term of %2$s will be deleted, with its description and metadata. This cannot be undone.', '%1$s terms of %2$s will be deleted, with their descriptions and metadata. This cannot be undone.', count( $ids ), 'simple-taxonomy-refreshed' ),
				number_format_i18n( count( $ids ) ),
				get_taxonomy( $taxonomy )->label
			)
		) . '</strong></p><ul class="ul-disc">';
		foreach ( $ids as $id ) {
			echo '<li>' . esc_html( get_term( $id, $taxonomy )->name ) . '</li>';
		}
		echo '</ul>';
		self::form_open( 'delete' );
		echo '<input type="hidden" name="taxonomy" value="' . esc_attr( $taxonomy ) . '" />';
		echo '<input type="hidden" name="terms" value="' . esc_attr( implode( ',', $ids ) ) . '" />';
		echo '<p class="submit">';
		submit_button( __( 'Delete', 'simple-taxonomy-refreshed' ), 'primary', 'submit', false );
		echo ' <a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . self::UNUSED_SLUG ) ) . '">' . esc_html__( 'Cancel', 'simple-taxonomy-refreshed' ) . '</a></p></form>';
	}

	/**
	 * Say what was done.
	 *
	 * @param array $done result of delete().
	 * @return void
	 */
	private static function result( $done ) {
		echo '<div class="notice notice-success inline"><p>' . esc_html(
			sprintf(
				// translators: %s is a number of terms.
				_n( '%s term deleted.', '%s terms deleted.', $done['deleted'], 'simple-taxonomy-refreshed' ),
				number_format_i18n( $done['deleted'] )
			)
		) . '</p></div>';
		if ( ! empty( $done['kept'] ) ) {
			// translators: %s is a list of term names.
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( 'Not deleted, because they are now used or could not be deleted: %s', 'simple-taxonomy-refreshed' ), implode( ', ', $done['kept'] ) ) ) . '</p></div>';
		}
	}

	/**
	 * Adds help tabs to help tab API.
	 *
	 * @return void
	 */
	public static function add_help_tab() {
		SimpleTaxonomyRefreshed_Admin_Terms::help(
			array(
				__( 'This tool lists the terms of a taxonomy that no post has, so that you can delete those you do not need.', 'simple-taxonomy-refreshed' ),
				__( 'It does not use the counts shown on the terms screens, which usually cover published posts only: a term used by a draft, or by a post in the trash, is not listed.', 'simple-taxonomy-refreshed' ),
				__( 'A term with a child term that is used is not listed, nor is the default term of the taxonomy.', 'simple-taxonomy-refreshed' ),
				__( 'Deleting a term also removes it from classic menus. Blocks that refer to a term, such as a Query Loop or a Navigation link, are not checked.', 'simple-taxonomy-refreshed' ),
			)
		);
	}
}
