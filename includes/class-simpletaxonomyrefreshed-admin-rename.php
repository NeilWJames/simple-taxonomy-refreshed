<?php
/**
 * Simple Taxonomy Admin Rename class file.
 *
 * @package simple-taxonomy-refreshed
 * @author Neil James
 */

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Silence is golden.' );
}

/**
 * Simple Taxonomy Admin Rename class.
 *
 * @package simple-taxonomy-refreshed
 */
class SimpleTaxonomyRefreshed_Admin_Rename {
	const RENAME_SLUG = 'staxo_rename';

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
			self::$instance = new SimpleTaxonomyRefreshed_Admin_Rename();
		}
		return self::$instance;
	}

	/**
	 * Protected Constructor
	 *
	 * @return void
	 */
	final protected function __construct() {
		add_action( 'admin_init', array( __CLASS__, 'check_admin_post' ) );
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 20 );
	}

	/**
	 * Meta function for load all check functions.
	 */
	public static function check_admin_post() {
		self::check_rename();
	}

	/**
	 * Add settings menu page.
	 **/
	public static function add_menu() {
		$options = get_option( OPTION_STAXO );
		if ( isset( $options['taxonomies'] ) && is_array( $options['taxonomies'] ) ) {
			add_submenu_page( SimpleTaxonomyRefreshed_Admin::ADMIN_SLUG, __( 'Rename Taxonomy Slug', 'simple-taxonomy-refreshed' ), __( 'Rename Taxonomy Slug', 'simple-taxonomy-refreshed' ), 'manage_options', self::RENAME_SLUG, array( __CLASS__, 'page_rename' ) );

			// help text.
			add_action( 'load-taxonomies_page_' . self::RENAME_SLUG, array( __CLASS__, 'add_help_tab' ) );
		}
	}

	/**
	 * Check POST datas for rename slug.
	 *
	 * @return void
	 */
	private static function check_rename() {
		if ( isset( $_POST[ self::RENAME_SLUG ] ) && isset( $_POST['taxonomy'] ) && ! empty( $_POST['taxonomy'] ) ) {
			// check nonce for form submit.
			check_admin_referer( self::RENAME_SLUG );

			$taxonomy = sanitize_text_field( wp_unslash( $_POST['taxonomy'] ) );
			if ( ! taxonomy_exists( $taxonomy ) ) {
				wp_die( esc_html__( 'You are trying to rename the slug on a taxonomy that does not exist.', 'simple-taxonomy-refreshed' ) );
			}

			// Taxonomy names are keys: lower case alphanumerics, dashes and underscores.
			$new_slug  = ( isset( $_POST['new_slug'] ) ? sanitize_key( wp_unslash( $_POST['new_slug'] ) ) : '' );
			$new_query = ( isset( $_POST['new_query'] ) ? sanitize_key( wp_unslash( $_POST['new_query'] ) ) : '' );
			// Rewrite slugs may contain slashes, so sanitize each path segment.
			$new_rewrite = ( isset( $_POST['new_rewrite'] ) ? sanitize_text_field( wp_unslash( $_POST['new_rewrite'] ) ) : '' );
			$new_rewrite = implode( '/', array_filter( array_map( 'sanitize_title', explode( '/', $new_rewrite ) ) ) );

			// register_taxonomy() refuses names that are empty or longer than 32 characters.
			if ( '' === $new_slug || strlen( $new_slug ) > 32 || $new_slug === $taxonomy ) {
				wp_die( esc_html__( 'The new taxonomy slug must be different, non-empty and at most 32 characters (lower case letters, numbers, dashes and underscores).', 'simple-taxonomy-refreshed' ) );
			}

			// test that new slug does not exist.
			$taxonomy_obj = get_taxonomy( $new_slug );
			if ( is_object( $taxonomy_obj ) ) {
				wp_die( esc_html__( 'The desired taxonomy slug already exists.', 'simple-taxonomy-refreshed' ) );
			}

			// Only taxonomies defined by this plugin can be renamed.
			$current_options = get_option( OPTION_STAXO );
			if ( ! isset( $current_options['taxonomies'][ $taxonomy ] ) ) {
				wp_die( esc_html__( 'Only taxonomies created by Simple Taxonomy Refreshed can be renamed.', 'simple-taxonomy-refreshed' ) );
			}

			// Renaming changes this plugin's settings, so it needs the same capability as the Rename page.
			$taxonomy_obj = get_taxonomy( $taxonomy );
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have the necessary permissions.', 'simple-taxonomy-refreshed' ) );
			}

			// Without a REST Base, the new slug is also the taxonomy's name in the REST API data of posts.
			$renamed  = array_merge( (array) $current_options['taxonomies'][ $taxonomy ], array( 'name' => $new_slug ) );
			$conflict = SimpleTaxonomyRefreshed_Admin::rest_base_conflict( $renamed, array( $taxonomy ) );
			if ( '' !== $conflict ) {
				wp_die(
					esc_html(
						sprintf(
							// translators: %s is the taxonomy's REST name (its REST Base, or its new slug).
							__( 'The taxonomy has not been renamed. Its REST name "%s" would already be used in the REST API data of posts (by WordPress, a plugin or another taxonomy). Choose a different slug, or set a REST Base for the taxonomy first.', 'simple-taxonomy-refreshed' ),
							$conflict
						)
					)
				);
			}

			// Modify the taxonomy settings.
			$new_taxonomy         = $current_options['taxonomies'][ $taxonomy ];
			$new_taxonomy['name'] = $new_slug;

			// deal with query_var: an empty value, or one equal to the new slug, means the default (the taxonomy name).
			if ( '' !== $new_query && $new_query === $new_slug ) {
				// default value - query_var == name - reset new.
				$new_query = '';
			}
			$new_taxonomy['query_var'] = $new_query;

			// The rewrite rules hold the query var, and the taxonomy name when there is no rewrite slug,
			// so they need a flush at next init even if the rewrite slug is not changed.
			$old_taxonomy = $current_options['taxonomies'][ $taxonomy ];
			if ( (bool) $taxonomy_obj->rewrite ) {
				if ( '' !== $new_rewrite ) {
					// update options.
					$new_taxonomy['st_slug'] = $new_rewrite;
				}
				set_transient( 'simple_taxonomy_refreshed_rewrite', true, 0 );
			}

			// possibly update the list orderings.
			if ( isset( $current_options['list_order'] ) ) {
				$ordering = $current_options['list_order'];
				foreach ( $new_taxonomy['objects'] as $o => $pt ) {
					if ( isset( $ordering[ $pt ] ) ) {
						foreach ( $ordering[ $pt ] as $key => $tax ) {
							if ( $tax === $taxonomy ) {
								$ordering[ $pt ][ $key ] = $new_slug;
							}
						}
					}
				}
				$current_options['list_order'] = $ordering;
				wp_cache_delete( 'staxo_orderings' );
			}

			// Modify the taxonomy settings.
			// Remove old entry.
			unset( $current_options['taxonomies'][ $taxonomy ] );
			$current_options['taxonomies'][ $new_taxonomy['name'] ] = $new_taxonomy;
			update_option( OPTION_STAXO, $current_options, true );

			// Force cache refresh.
			wp_cache_delete( 'staxo_own_taxos', '' );

			// The term hierarchy is held in the option <taxonomy>_children.
			// Use the options API so that the options cache stays consistent.
			global $wpdb;
			$children       = 0;
			$children_value = get_option( $taxonomy . '_children' );
			if ( false !== $children_value ) {
				update_option( $new_slug . '_children', $children_value );
				delete_option( $taxonomy . '_children' );
				$children = 1;
			}

			// clean taxonomy cache.
			// Do not use clean_taxonomy_cache as it rebuilds the hierarchy - which we already have.
			// However the new taxonomy does not yet exist so terms will not be found.
			// Can delete any terms cached.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$terms = $wpdb->get_results(
				$wpdb->prepare( "SELECT term_id FROM $wpdb->term_taxonomy WHERE taxonomy = %s", $taxonomy ),
				ARRAY_A
			);
			foreach ( (array) $terms as $term ) {
				wp_cache_delete( (int) $term['term_id'], 'terms' );
			}
			wp_cache_delete( 'all_ids', $taxonomy );
			wp_cache_delete( 'get', $taxonomy );

			// Update the Taxonomy table.
			$post_table = "{$wpdb->prefix}term_taxonomy";
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$updated = $wpdb->update(
				$post_table,
				array(
					'taxonomy' => $new_slug,
				),
				array(
					'taxonomy' => $taxonomy,
				)
			);

			// Move the taxonomy's default term setting (if it exists). WordPress stores it as default_term_<taxonomy>.
			$default_term = get_option( 'default_term_' . $taxonomy );
			if ( false !== $default_term ) {
				update_option( 'default_term_' . $new_slug, $default_term );
				delete_option( 'default_term_' . $taxonomy );
			}

			// Earlier redirects follow the change of name; new ones are only added if wanted.
			SimpleTaxonomyRefreshed_Redirects::rename_taxonomy( $taxonomy, $new_slug );
			$redirected = ( isset( $_POST['redirect'] ) && SimpleTaxonomyRefreshed_Redirects::add_base( $old_taxonomy, $new_taxonomy ) );

			add_settings_error( 'simple-taxonomy-refreshed', 'terms_updated', esc_html__( 'Taxonomy slug changed.', 'simple-taxonomy-refreshed' ), 'updated' );
			if ( $redirected ) {
				add_settings_error( 'simple-taxonomy-refreshed', 'terms_updated', esc_html__( 'The old addresses of the term pages are redirected to the new ones.', 'simple-taxonomy-refreshed' ), 'updated' );
			}
			if ( empty( $updated ) ) {
				add_settings_error( 'simple-taxonomy-refreshed', 'terms_updated', esc_html__( 'Done, no terms were migrated.', 'simple-taxonomy-refreshed' ), 'updated' );
			} else {
				// translators: %d is the count of terms that were successfully migrated.
				add_settings_error( 'simple-taxonomy-refreshed', 'terms_updated', esc_html( sprintf( __( 'Done, %d terms were migrated.', 'simple-taxonomy-refreshed' ), $updated ) ), 'updated' );
			}
			if ( 0 === $children ) {
				add_settings_error( 'simple-taxonomy-refreshed', 'terms_updated', esc_html__( 'Done, Children record in options table not migrated.', 'simple-taxonomy-refreshed' ), 'updated' );
			} else {
				add_settings_error( 'simple-taxonomy-refreshed', 'terms_updated', esc_html__( 'Done, Children record in options table migrated.', 'simple-taxonomy-refreshed' ), 'updated' );
			}
		}
	}

	/**
	 * Display page to allow rename of custom taxonomies.
	 */
	public static function page_rename() {
		global $wp_post_types;

		settings_errors( 'simple-taxonomy-refreshed' );

		$options = get_option( OPTION_STAXO );
		$taxos   = array();
		$i       = 1;
		if ( isset( $options['taxonomies'] ) && is_array( $options['taxonomies'] ) ) {
			$options = $options['taxonomies'];
			ksort( $options );
			foreach ( (array) $options as $taxonomy ) {
				if ( ! ( current_user_can( 'manage_options' ) || current_user_can( $taxonomy['capabilities']['manage_terms'] ) ) ) {
					continue;
				}
				$args = SimpleTaxonomyRefreshed_Client::prepare_args( $taxonomy );
				$objs = array();
				$oth  = false;
				if ( empty( $taxonomy['objects'] ) ) {
					$objs[] = __( 'Used on no Post Type', 'simple-taxonomy-refreshed' );
				} else {
					foreach ( $taxonomy['objects'] as $obj ) {
						if ( isset( $wp_post_types[ $obj ] ) ) {
							$objs[] = $wp_post_types[ $obj ]->label;
						} else {
							$oth = true;
						}
					}
				}
				// Raw values; escaped at output (HTML attributes or JSON for scripts).
				$taxo = array(
					'n'         => $i,
					'label'     => $taxonomy['labels']['name'],
					'name'      => $taxonomy['name'],
					'objects'   => implode( ', ', $objs ) . ( $oth ? '  ' . __( 'plus currently invalid Post Type(s)', 'simple-taxonomy-refreshed' ) : '' ),
					'slug'      => ( ( false === (bool) $args['rewrite'] ) ? '' : (string) $args['rewrite']['slug'] ),
					'query_var' => (string) $taxonomy['query_var'],
				);
				++$i;
				$taxos[ $taxo['label'] ] = $taxo;
			}
		}
		if ( 1 === $i ) {
			// user has no taxonomies possible to change.
			wp_die( esc_html__( 'Sorry. You do not have the necessary permissions to change any taxonomies.', 'simple-taxonomy-refreshed' ) );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Rename Taxonomy Slug', 'simple-taxonomy-refreshed' ); ?></h1>
			<p><?php esc_html_e( 'Rename a Taxonomy slug and its terms.', 'simple-taxonomy-refreshed' ); ?></p>
			<p><?php esc_html_e( 'All usages of these terms will be updated as well.', 'simple-taxonomy-refreshed' ); ?></p>
			<p><?php esc_html_e( 'See Help above for more detailed information on usage.', 'simple-taxonomy-refreshed' ); ?></p>
			<form action="<?php echo esc_url( admin_url( 'admin.php?page=' . self::RENAME_SLUG ) ); ?>" method="post">
				<fieldset>
					<legend><?php esc_html_e( 'Choose a taxonomy', 'simple-taxonomy-refreshed' ); ?></legend>
					<div>
					<?php
					foreach ( $taxos as $taxo ) {
						echo '<input type="radio" name="taxonomy" class="taxonomy" id="' . esc_attr( $taxo['name'] ) . '" value="' . esc_attr( $taxo['name'] ) . '" onclick="c' . (int) $taxo['n'] . '()" >';
						echo '<label for="' . esc_attr( $taxo['name'] ) . '" >' . esc_html( $taxo['label'] ) . '</label><br />';
					}
					?>
					</div>
				</fieldset>
				<p><?php esc_html_e( 'Note: Standard WordPress Term caches will be cleared during the Rename process. However other caches may exist and cause some confusion until timed out.', 'simple-taxonomy-refreshed' ); ?></p>

				<p class="submit">
					<input type="hidden" name="action" value="<?php echo esc_html( self::RENAME_SLUG ); ?>" />
					<?php wp_nonce_field( self::RENAME_SLUG ); ?>
					<input type="submit" name="<?php echo esc_html( self::RENAME_SLUG ); ?>" id="<?php echo esc_html( self::RENAME_SLUG ); ?>" value="<?php esc_html_e( 'Rename Taxonomy slug', 'simple-taxonomy-refreshed' ); ?>" class="button-primary" disabled />
				</p>
				<h2><?php esc_html_e( 'Process Selected Taxonomy', 'simple-taxonomy-refreshed' ); ?></h2>
				<h3><?php esc_html_e( 'Taxonomy applies to Post Types', 'simple-taxonomy-refreshed' ); ?></h3>
				<p id="curr_objects">&nbsp;</p>
				<h3><?php esc_html_e( 'Update Taxonomy slug', 'simple-taxonomy-refreshed' ); ?></h3>
				<p><?php esc_html_e( 'Existing value: ', 'simple-taxonomy-refreshed' ); ?><span id="curr_slug">&nbsp;</span></p>
				<p><label for="new_slug" ><?php esc_html_e( 'New Slug:', 'simple-taxonomy-refreshed' ); ?></label>
				<input type="text" name="new_slug" id="new_slug" onchange="staxo_check()"></p>
				<p><?php esc_html_e( 'Ensure that you have entered a new value for the slug to enable the Rename.', 'simple-taxonomy-refreshed' ); ?><span id="curr_slug">&nbsp;</span></p>
				<h3><?php esc_html_e( 'Update Query_var', 'simple-taxonomy-refreshed' ); ?></h3>
				<p><?php esc_html_e( 'Existing value: ', 'simple-taxonomy-refreshed' ); ?><span id="curr_query">&nbsp;</span></p>
				<p><label for="new_query" ><?php esc_html_e( 'New value:', 'simple-taxonomy-refreshed' ); ?></label>
				<input type="text" name="new_query" id="new_query"></p>
				<p><?php esc_html_e( 'If empty then the new Taxonomy slug will be used.', 'simple-taxonomy-refreshed' ); ?></p>
				<div id="rewrite_block">
				<h3><?php esc_html_e( 'Update Rewrite slug', 'simple-taxonomy-refreshed' ); ?></h3>
				<p><?php esc_html_e( 'Existing value: ', 'simple-taxonomy-refreshed' ); ?><span id="curr_rewrite">&nbsp;</span></p>
				<p><label for="new_rewrite" ><?php esc_html_e( 'New value:', 'simple-taxonomy-refreshed' ); ?></label>
				<input type="text" name="new_rewrite" id="new_rewrite"></p>
				<?php SimpleTaxonomyRefreshed_Admin_Move::redirect_option(); ?>
				</div>
			</form>
		</div>
		<script type="text/javascript">
			<?php
			foreach ( $taxos as $taxo ) {
				// Values are JSON-encoded and written with textContent so they cannot inject script or markup.
				// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped
				echo 'function c' . (int) $taxo['n'] . '() {' . "\n";
				echo ' document.getElementById("curr_objects").textContent = ' . wp_json_encode( $taxo['objects'] ) . ";\n";
				echo ' document.getElementById("curr_slug").textContent = ' . wp_json_encode( $taxo['name'] ) . ";\n";
				echo ' document.getElementById("new_slug").value = "";' . "\n";
				echo ' document.getElementById("curr_query").textContent = ' . wp_json_encode( $taxo['query_var'] ) . ";\n";
				echo ' document.getElementById("new_query").value = "";' . "\n";
				echo ' document.getElementById("curr_rewrite").textContent = ' . wp_json_encode( $taxo['slug'] ) . ";\n";
				echo ' document.getElementById("new_rewrite").value = "";' . "\n";
				// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
				echo ' document.getElementById("' . esc_html( self::RENAME_SLUG ) . '").disabled = true;' . "\n";
				if ( '' === $taxo['slug'] ) {
					// Hide rewrite section.
					echo ' document.getElementById("rewrite_block").style.display = "none";' . "\n";
				} else {
					echo ' document.getElementById("rewrite_block").style.display = "block";' . "\n";
				}
				echo "}\n";
			}
			?>
			function staxo_check() {
				// need extra here.
				document.getElementById("<?php echo esc_html( self::RENAME_SLUG ); ?>").disabled = false;
			}
			document.addEventListener('DOMContentLoaded', function(evt) {			
				// no taxonomy value clicked at start.
				var taxos = document.getElementsByClassName( "taxonomy" );
				for (var i = 0; i < taxos.length; i++) {
					taxos[i].checked = false;
				}
				document.getElementById("new_slug").value = "";
			});
		</script>
		<?php
	}

	/**
	 * Adds help tabs to help tab API.
	 *
	 * @since 1.2
	 * @return void
	 */
	public static function add_help_tab() {
		$screen = get_current_screen();

		// parent key is the id of the current screen
		// child key is the title of the tab
		// value is the help text (as HTML).
		$help = array(
			__( 'Overview', 'simple-taxonomy-refreshed' ) =>
				'<p>' . __( 'This tool allows you to change the slug associated with a taxonomy managed by the plugin.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'When the taxonomy slug is changed, it will also update the usages of the taxonomy and their links to posts.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'Note that WordPress caches term data and whilst there is some plugin code to flush the term cache (and possibly flush the permalinks), it may be necessary to wait a while for caches on your site to age out before seeing that all changes have been effective.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'Since the rewrite and query_var parameters use the slug name for their default values these are shown on this screen and can be modified at the same time.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'Because you need to explicitly switch on use of rewrite, this will only be shown if it is switched on.', 'simple-taxonomy-refreshed' ) . '</p>',
		);

		// loop through each tab in the help array and add.
		foreach ( $help as $title => $content ) {
			$screen->add_help_tab(
				array(
					'title'   => $title,
					'id'      => str_replace( ' ', '_', $title ),
					'content' => $content,
				)
			);
		}
	}
}
