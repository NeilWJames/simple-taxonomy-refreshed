<?php
/**
 * Simple Taxonomy Admin class file.
 *
 * @package simple-taxonomy-refreshed
 * @author Neil James
 */

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Silence is golden.' );
}

/**
 * Simple Taxonomy Admin class.
 *
 * Manages the Taxonomy Screen and writing of the options.
 *
 * @author Neil James
 */
class SimpleTaxonomyRefreshed_Admin {
	const ADMIN_SLUG = 'staxo_settings';
	const ADD_SLUG   = 'staxo_settings&action=add';

	/**
	 * Fields of posts in the REST API (WP_REST_Posts_Controller and WP_REST_Attachments_Controller).
	 *
	 * A taxonomy shown in REST appears in a post's REST data under its REST base (its name
	 * when no REST Base is set). If that is one of these fields, WordPress leaves the
	 * taxonomy out of the post's REST data, so the block editor cannot set its terms.
	 *
	 * @since 4.0.0
	 */
	const REST_POST_FIELDS = array(
		'_embedded',
		'_links',
		'alt_text',
		'author',
		'caption',
		'class_list',
		'comment_status',
		'content',
		'date',
		'date_gmt',
		'description',
		'excerpt',
		'featured_media',
		'format',
		'generated_slug',
		'guid',
		'id',
		'link',
		'media_details',
		'media_type',
		'menu_order',
		'meta',
		'mime_type',
		'missing_image_sizes',
		'modified',
		'modified_gmt',
		'parent',
		'password',
		'permalink_template',
		'ping_status',
		'post',
		'slug',
		'source_url',
		'status',
		'sticky',
		'template',
		'title',
		'type',
	);

	/**
	 * Option fields holding PHP callback or class names.
	 *
	 * These are executed by WordPress, so changing them is equivalent to running code.
	 *
	 * @since 4.0.0
	 */
	const CALLBACK_FIELDS = array(
		'update_count_callback',
		'rest_controller_class',
		'st_update_count_callback',
		'st_meta_box_cb',
		'st_meta_box_sanitize_cb',
	);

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
			self::$instance = new SimpleTaxonomyRefreshed_Admin();
		}
		return self::$instance;
	}

	/**
	 * Use of block editor.
	 *
	 * @var bool|null $use_block_editor null until determined.
	 */
	public static $use_block_editor = null;

	/**
	 * Variable to indicate if placeholder enqueued.
	 *
	 * @var boolean
	 */
	private static $placeholder = false;

	/**
	 * Posts skipped by the current Bulk Edit: the reason, by post id.
	 *
	 * @since 4.1.0
	 *
	 * @var string[]
	 */
	private static $bulk_skipped = array();

	/**
	 * Term taxonomy ids of the post formats before they were changed, by post id.
	 *
	 * @since 4.1.0
	 *
	 * @var array
	 */
	private static $old_formats = array();

	/**
	 * Call to enqueue the placeholder.
	 *
	 * @return void
	 */
	public function enqueue_placeholder() {
		if ( false === self::$placeholder ) {
			// just a placeholder so version irrelevant.
			// phpcs:disable WordPress.WP.EnqueuedResourceParameters.MissingVersion
			wp_enqueue_script(
				'staxo_placeholder',
				plugins_url( '/build/placeholder.js', __DIR__ ),
				array( 'wp-data' ),
				null,
				array( 'strategy' => 'defer' ),
			);
			// phpcs:enable WordPress.WP.EnqueuedResourceParameters.MissingVersion
			self::$placeholder = true;
		}

		$screen = get_current_screen();

		// Settings and Terms Merge screens use the admin js/css (Merge styles its term lists).
		$admin_screens = array(
			'toplevel_page_' . self::ADMIN_SLUG,
			'taxonomies_page_' . SimpleTaxonomyRefreshed_Admin_Merge::MERGE_SLUG,
		);
		if ( in_array( $screen->id, $admin_screens, true ) ) {
			// Add admin js/css.
			self::enqueue_admin_libs();
			return;
		}
		// Quick-edit option may be used.
		if ( 'edit' === $screen->base ) {
			// search in taxonomies as may have been changed from parameters.
			$taxos = get_object_taxonomies( $screen->post_type, 'objects' );
			foreach ( $taxos as $taxonomy ) {
				if ( $taxonomy->show_in_quick_edit ) {
					// Add admin js/css.
					self::enqueue_admin_libs();
					// Only once.
					return;
				}
			}
		}
	}

	/**
	 * Decide whether to load from /src and not /build.
	 *
	 * @since 3.4.0
	 *
	 * @return bool
	 */
	private static function load_from_src() {
		// is the plugin source available. Normally it is not, but can be copied from GitHub.
		$dir = dirname( __DIR__ ) . '/src';

		return WP_DEBUG && is_dir( $dir );
	}

	/**
	 * Call to enqueue the admin js/css.
	 *
	 * @since 2.3.0
	 * @return void
	 */
	public function enqueue_admin_libs() {
		// enqueue on staxo-settings page only.
		$dir      = dirname( __DIR__ );
		$source   = ( self::load_from_src() ? 'src' : 'build' ) . '/common';
		$index_js = $source . '/staxo-admin.js';
		// wp-a11y: list reordering is announced to screen readers (wp.a11y.speak).
		wp_enqueue_script(
			'staxo_admin',
			plugins_url( $index_js, __DIR__ ),
			array( 'wp-a11y' ),
			filemtime( "$dir/$index_js" ),
			array( 'strategy' => 'defer' ),
		);

		$index_css = $source . '/staxo-admin.css';
		wp_enqueue_style(
			'staxo-admin-style',
			plugins_url( $index_css, __DIR__ ),
			array(),
			filemtime( "$dir/$index_css" ),
		);
	}

	/**
	 * Variable to indicate if client js enqueued.
	 *
	 * @var boolean
	 */
	private static $enqueue_client = false;

	/**
	 * Call to enqueue the client js.
	 *
	 * @since 3.0.0
	 * @return void
	 */
	private static function enqueue_client_libs() {
		if ( self::$enqueue_client ) {
			return;
		}
		self::$enqueue_client = true;
		// enqueue on client pages only.
		// wp-a11y: term control messages are announced to screen readers (wp.a11y.speak).
		$dir      = dirname( __DIR__ );
		$source   = ( self::load_from_src() ? 'src' : 'build' ) . '/common';
		$index_js = $source . '/staxo-client.js';
		$depend   = ( self::is_block_editor()
			? array( 'wp-a11y', 'wp-block-editor', 'wp-blocks', 'wp-core-data', 'wp-data', 'wp-dom', 'wp-dom-ready', 'wp-edit-post', 'wp-editor' )
			: array( 'wp-a11y' ) );
		wp_enqueue_script(
			'staxo_client',
			plugins_url( $index_js, __DIR__ ),
			$depend,
			filemtime( "$dir/$index_js" ),
			false,
		);
	}

	/**
	 * Protected Constructor
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	final protected function __construct() {
		// Register hooks.
		add_action( 'activity_box_end', array( __CLASS__, 'activity_box_end' ) );
		add_action( 'admin_init', array( __CLASS__, 'admin_init' ) );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );

		// Queue up JS.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_placeholder' ) );

		// check existing posts outside limits.
		add_action( 'all_admin_notices', array( __CLASS__, 'check_posts_outside_limits' ) );

		// called if block editor to render screen.
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'block_editor_active' ) );
		// radio term selector for taxonomies limited to one term.
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue_radio_editor' ) );

		// help text.
		add_action( 'load-toplevel_page_' . self::ADMIN_SLUG, array( __CLASS__, 'add_help_tab' ) );
	}

	/**
	 * Add custom taxo on dashboard.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function activity_box_end() {
		$options = get_option( OPTION_STAXO );
		if ( ( ! isset( $options['taxonomies'] ) ) || ! is_array( $options['taxonomies'] ) ) {
			return;
		}
		?>
		<div id="dashboard-custom-taxo">
			<table>
				<tbody>
					<?php
					foreach ( (array) $options['taxonomies'] as $taxonomy ) {
						$taxo = get_taxonomy( $taxonomy['name'] );
						if ( false === $taxo ) {
							continue;
						}
						$count = wp_count_terms( array( 'taxonomy' => $taxo->name ) );
						?>
						<tr>
							<td class="first b b-<?php echo esc_attr( $taxo->name ); ?>"><a href="edit-tags.php?taxonomy=<?php echo esc_attr( $taxo->name ); ?>"><?php echo esc_html( is_wp_error( $count ) ? '0' : (string) $count ); ?></a></td>
							<td class="t <?php echo esc_attr( $taxo->name ); ?>"><a href="edit-tags.php?taxonomy=<?php echo esc_attr( $taxo->name ); ?>"><?php echo esc_attr( $taxo->labels->name ); ?></a></td>
						</tr>
						<?php
					}
					?>
				</tbody>
			</table>
		</div>
		<script type="text/javascript">
			jQuery(".table_content table tbody").append( jQuery("#dashboard-custom-taxo table tbody").html() );
			jQuery("#dashboard-custom-taxo").remove();
		</script>
		<?php
	}
	/**
	 * Add settings init page
	 *
	 * @since 1.3.0
	 *
	 * @return void
	 */
	public static function admin_init() {
		self::check_merge_taxonomy();
		self::check_delete_taxonomy();
		self::check_export_taxonomy();

		register_setting(
			'simple-taxonomy-refreshed',
			'settings_updated',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'wp_kses_post',
			),
		);

		global $strc;
		$cntl_post_types = $strc::refresh_term_cntl_cache( false );
		// if terms control wanted, invoke the code.
		if ( isset( $cntl_post_types ) && ! empty( $cntl_post_types ) ) {
			// filters the post to implement the taxonomy controls.
			add_filter( 'wp_insert_post_empty_content', array( __CLASS__, 'check_taxonomy_value_set' ), 10, 2 );

			// make sure that there is no taxonomy error to report.
			add_action( 'admin_notices', array( __CLASS__, 'admin_error_check' ), 1 );

			// Bulk Edit: skip the posts outside the limits, and list them on the next page.
			add_action( 'set_object_terms', array( __CLASS__, 'bulk_edit_note_format' ), 10, 6 );
			add_action( 'bulk_edit_posts', array( __CLASS__, 'bulk_edit_done' ) );
			add_action( 'admin_notices', array( __CLASS__, 'bulk_edit_notice' ) );
		}
	}

	/**
	 * Add settings menu page
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public static function admin_menu() {
		add_menu_page( __( 'Custom Taxonomies', 'simple-taxonomy-refreshed' ), __( 'Taxonomies', 'simple-taxonomy-refreshed' ), 'manage_options', self::ADMIN_SLUG, array( __CLASS__, 'page_manage' ), 'dashicons-category', 40 );
		add_submenu_page( self::ADMIN_SLUG, __( 'All Taxonomies', 'simple-taxonomy-refreshed' ), __( 'All Taxonomies', 'simple-taxonomy-refreshed' ), 'manage_options', self::ADMIN_SLUG, array( __CLASS__, 'page_manage' ) );
		add_submenu_page( self::ADMIN_SLUG, __( 'Add Taxonomy', 'simple-taxonomy-refreshed' ), __( 'Add Taxonomy', 'simple-taxonomy-refreshed' ), 'manage_options', self::ADD_SLUG, array( __CLASS__, 'page_form' ) );
	}

	/**
	 * Adds help tabs to help tab API.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public static function add_help_tab() {
		$screen = get_current_screen();

		// On settings page.
		if ( 'toplevel_page_' . self::ADMIN_SLUG !== $screen->id ) {
			return;
		}

		// parent key is the id of the current screen
		// child key is the title of the tab
		// value is the help text (as HTML).
		$help = array(
			__( 'Taxonomy List', 'simple-taxonomy-refreshed' ) =>
				'<p>' . __( 'This displays all the Taxonomies that are managed by this plugin.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'It shows two blocks: Custom and External.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'Custom Taxonomies are the taxonomies that are defined and created using this plugin.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'It shows all properties of the taxonomy - and allows you to extract the code that defines the taxonomy entities.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'You can add a new taxonomy or modify an existing an existing taxonomy with a new window.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'External Taxonomies are taxonomies that have been created by standard WordPress itself or other plugins that you have installed.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'Whilst you are unable to change their definition with this plugin, you can add the additional functionality with this plugin to these external taxonomies.', 'simple-taxonomy-refreshed' ) . '</p>',
			__( 'Taxonomy Definition', 'simple-taxonomy-refreshed' ) =>
				'<p>' . __( 'This applies only to Custom Taxonomies.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'There are very many parameters to control the operation of the Taxonomy and seven tabs have been provided to enter them all. Since a major objective of the plugin is to avoid the user having to write code, all these parameters have been made available.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'As these parameters are for underlying WordPress functionality, you should read the WordPress documentation to understand their purpose and action.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'You need to enter the Name (slug), whether it is Hierarchical or not and the post type(s) it will be linked to on the Main Options tab and the Name (label) on the Labels tab. Most of the others can be left as their default value - expect possibly the labels.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'WP 5.5 brings the possibility to add a default term for all objects defined from the taxonomy. This may be entered on the Other tab. The slug and description can also be entered here and used to create the term.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'By default the terms do not appear with the post. The options at the bottom of the Main Options screen allow you to output the attached terms with the post content and/or excerpt information.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'For greater control on positioning, you can also display these terms with a shortcode <code>staxo_post_terms</code> or plugin block <code>post_terms</code>.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'When done, simply click <code>Add Taxonomy</code> or <code>Update Taxonomy</code> at the bottom to save your changes', 'simple-taxonomy-refreshed' ) . '</p>',
			__( 'WPGraphQL', 'simple-taxonomy-refreshed' ) =>
				'<p>' . __( 'Extra taxonomy-related functionality.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'These parameters are for sites that have implemented WPGraphQL; and are not relevant if the plugin is not installed.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'They are provided in the spirit of supporting no-coding. There is no requirement for this plugin.', 'simple-taxonomy-refreshed' ) . '</p>',
			__( 'Admin List Filter', 'simple-taxonomy-refreshed' ) =>
				'<p>' . __( 'Extra taxonomy-related functionality.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'The admin screen for post types can optionally have a dropdown filter to select posts using the taxonomy.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'This tab allows the taxonomy parameters to be entered appropriately for your use.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'This provides appropriate subset of parmeters the standard WordPress functionality (wp_dropdown_categories).', 'simple-taxonomy-refreshed' ) . '</p>',
			__( 'Term Count', 'simple-taxonomy-refreshed' ) =>
				'<p>' . __( 'Extra taxonomy-related functionality.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'Standard WordPress functionality provides a count of the posts using a term on the Taxonomy Terms page - and this count is for only Published posts.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'You may want this count to include posts with other statuses. You can set this behaviour on this tab.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'If you have additional non-standard post_statuses that you wish to be included, this can be done, but it will require coding and use of the filter \'staxo_term_count_statuses\'.', 'simple-taxonomy-refreshed' ) . '</p>',
			__( 'Term Control', 'simple-taxonomy-refreshed' ) =>
				'<p>' . __( 'Extra taxonomy-related functionality.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'Standard WordPress functionality provides no limits on the number of terms that can be attached to a post.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'This functionality provides this control. Using this tab, upper and lower bounds may be set for either Published posts or all posts.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'The tests will be applied at save post time (soft);  or also when the terms are added or removed (hard).', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'Thus a user who can edit a post may not be able to add or remove terms but can be notified of the issue and make other updates.', 'simple-taxonomy-refreshed' ) . '</p><p>' .
				__( 'By default term controls will be applied to all corresponding post types, but just a sub-set of post types can be chosen to be controlled.', 'simple-taxonomy-refreshed' ) . '</p>',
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

		// add sidebar.
		self::add_help_sidebar();
	}

	/**
	 * Output a tab button of the tabbed settings forms (WAI-ARIA tabs pattern).
	 *
	 * Only the selected tab is in the Tab order (roving tabindex); the arrow keys, Home and End
	 * move between the tabs (staxo-admin.js). Its id names the tab panel (aria-labelledby).
	 *
	 * @since 4.0.1
	 *
	 * @param string $panel    id of the tab panel it controls.
	 * @param string $label    tab label (not escaped).
	 * @param bool   $selected whether the tab is selected when the page opens.
	 * @return void
	 */
	public static function tab_button( $panel, $label, $selected = false ) {
		echo '<button type="button" role="tab" id="' . esc_attr( 'tab-' . $panel ) . '" aria-controls="' . esc_attr( $panel ) . '" aria-selected="' . ( $selected ? 'true' : 'false' ) . '" tabindex="' . ( $selected ? '0' : '-1' ) . '">' . esc_html( $label ) . '</button>';
	}

	/**
	 * Output a list that can be put in order by dragging or with its Move up and Move down buttons.
	 *
	 * Dragging alone cannot be done with a keyboard (WCAG 2.1.1, 2.5.7). Each item has two buttons;
	 * staxo_sortable() in staxo-admin.js moves the items, announces the new position, and keeps
	 * the hidden field of names up to date.
	 *
	 * @since 4.0.1
	 *
	 * @param string   $list_id list element id.
	 * @param string[] $names   item names (taxonomy slugs), in their current order.
	 * @return void
	 */
	public static function sortable_list( $list_id, $names ) {
		// translators: %1$s is the item name; %2$s is its new position; %3$s is the number of items.
		$moved = __( '%1$s moved to position %2$s of %3$s.', 'simple-taxonomy-refreshed' );
		echo '<ul id="' . esc_attr( $list_id ) . '" class="staxo-sortable" data-moved="' . esc_attr( $moved ) . '">';
		foreach ( $names as $name ) {
			echo '<li class="sort-li" data-name="' . esc_attr( $name ) . '">';
			echo '<span class="sort-li-name">' . esc_html( $name ) . '</span>';
			echo '<span class="sort-li-moves">';
			// translators: %s is the item name.
			echo '<button type="button" class="button button-small" data-move="-1" aria-label="' . esc_attr( sprintf( __( 'Move up: %s', 'simple-taxonomy-refreshed' ), $name ) ) . '">' . esc_html__( 'Move up', 'simple-taxonomy-refreshed' ) . '</button> ';
			// translators: %s is the item name.
			echo '<button type="button" class="button button-small" data-move="1" aria-label="' . esc_attr( sprintf( __( 'Move down: %s', 'simple-taxonomy-refreshed' ), $name ) ) . '">' . esc_html__( 'Move down', 'simple-taxonomy-refreshed' ) . '</button>';
			echo '</span></li>';
		}
		echo '</ul>';
	}

	/**
	 * Adds help sidebar to help tab API.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public static function add_help_sidebar() {
		$screen = get_current_screen();

		$screen->set_help_sidebar(
			'<p><strong>' . __( 'For more information:', 'simple-taxonomy-refreshed' ) . '</strong></p>' .
			'<p><a href="https://github.com/NeilWJames/simple-taxonomy-refreshed/" target="_blank">' . __( 'Github Project page', 'simple-taxonomy-refreshed' ) . '</a></p>' .
			'<p><a href="https://wordpress.org/support/plugin/simple-taxonomy-refreshed/" target="_blank">' . __( 'WP Support Forum', 'simple-taxonomy-refreshed' ) . '</a></p>'
		);
	}

	/**
	 * Output any error when checking that taxonomy term bounds missed..
	 *
	 * Invoked in response to a requery process (so no need to check how created here).
	 */
	public static function admin_error_check() {
		if ( ( ! isset( $_GET['staxo_terms'] ) ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['staxo_terms'] ) ), 'terms' ) ) {
			// not valid.
			return;
		}

		if ( array_key_exists( 'staxo_error', $_GET ) && array_key_exists( 'staxo_tax', $_GET ) ) {
			if ( isset( $_GET['message'] ) ) {
				// This will over-ride any message.
				unset( $_GET['message'] );
			}

			$taxonomy = sanitize_text_field( wp_unslash( $_GET['staxo_tax'] ) );
			$label    = get_taxonomy( $taxonomy )->labels->name;

			?>
			<div aria-hidden="true"><p>&nbsp;</p></div>
			<div class="error">
				<p>
				<?php
				switch ( $_GET['staxo_error'] ) {
					case 'min':
						// translators: %s is the taxonomy label name.
						echo esc_html( sprintf( __( 'Your post needs to have more terms for the taxonomy - %s entered.', 'simple-taxonomy-refreshed' ), $label ) );
						break;
					case 'max':
						// translators: %s is the taxonomy label name.
						echo esc_html( sprintf( __( 'Your post needs to have less terms for taxonomy - %s.', 'simple-taxonomy-refreshed' ), $label ) );
						break;
					case 'minmax':
						// translators: %s is the taxonomy label name.
						echo esc_html( sprintf( __( 'Your post needs to have more terms for the taxonomy - %s entered.', 'simple-taxonomy-refreshed' ), $label ) );
						echo '</p><p>';
						// translators: %s is the taxonomy label name.
						echo esc_html( sprintf( __( 'Your post needs to have less terms for taxonomy - %s.', 'simple-taxonomy-refreshed' ), $label ) );
						break;
					default:
						break;
				}
				?>
				</p>
				<p><?php esc_html_e( 'Your update has been cancelled and stored data remains unchanged.', 'simple-taxonomy-refreshed' ); ?></p>
				<p><?php esc_html_e( 'Your browser may hold an updated version, but it is currently invalid.', 'simple-taxonomy-refreshed' ); ?></p>
			</div>
			<?php
		}
	}

	/**
	 * Allow to display only form.
	 *
	 * @param array   $taxonomy  taxonomy name.
	 * @param boolean $custom    taxonomy is custom.
	 * @return void
	 */
	public static function page_form( $taxonomy = null, $custom = true ) {
		if ( isset( $taxonomy ) ) {
			if ( $custom ) {
				// translators: %s is the taxonomy name.
				$title = sprintf( __( 'Custom Taxonomy : %s', 'simple-taxonomy-refreshed' ), stripslashes( $taxonomy['labels']['name'] ) );
			} else {
				// translators: %s is the taxonomy name.
				$title = sprintf( __( 'External Taxonomy : %s', 'simple-taxonomy-refreshed' ), stripslashes( $taxonomy['labels']['name'] ) );
			}
		} else {
			$title = __( 'Add Custom Taxonomy', 'simple-taxonomy-refreshed' );
		}
		?>
		<div class="wrap">
			<h1 class="wp-heading-_"><?php echo esc_html( $title ); ?></h1>

			<hr class="wp-header-end">

			<h2 class="screen-reader-text"><?php esc_html_e( 'Add/Modify taxonomy', 'simple-taxonomy-refreshed' ); ?></h2>

			<div class="form-wrap">
				<?php self::form_merge_custom_type( $taxonomy, $custom ); ?>
			</div>
		</div>
		<?php
	}


	/**
	 * Helper function to display a True/False option on admin
	 *
	 * @param array  $taxonomy taxonomy array.
	 * @param string $name     target option name.
	 * @param string $label    display label.
	 * @param string $descr    sanitzed description field.
	 * @return void
	 */
	private static function option_yes_no( &$taxonomy, $name, $label, $descr ) {
		// Expect to sanitize the data before calling.
		// phpcs:disable  WordPress.Security.EscapeOutput
		?>
		<tr>
			<th scope="row"><label for="<?php echo $name; ?>"><?php echo $label; ?></label></th>
			<td>
				<select name="<?php echo $name; ?>" id="<?php echo $name; ?>"<?php echo ( '' !== $descr ? ' aria-describedby="' . $name . '-description"' : '' ); ?>>
					<?php
					foreach ( self::get_true_false() as $type_key => $type_name ) {
						echo '<option ' . selected( (int) $taxonomy[ $name ], $type_key, false ) . ' value="' . esc_attr( $type_key ) . '">' . esc_html( $type_name ) . '</option>' . "\n";
					}
					?>
				</select>
				<span class="description" id="<?php echo $name; ?>-description"><?php echo $descr; ?></span>
			</td>
		</tr>
		<?php
		// phpcs:enable  WordPress.Security.EscapeOutput
	}


	/**
	 * Whether the current user may change the callback fields of a taxonomy.
	 *
	 * Callback fields name PHP functions/classes that WordPress will execute, so by default
	 * only users trusted with unfiltered HTML (super admins on multisite) may change them.
	 *
	 * @since 4.0.0
	 *
	 * @param string $taxonomy taxonomy name (may be empty for a new taxonomy).
	 * @return bool
	 */
	public static function can_edit_callbacks( $taxonomy ) {
		$allowed = ( is_multisite() ? is_super_admin() : current_user_can( 'unfiltered_html' ) );

		/**
		 * Filters whether the current user may change taxonomy callback fields.
		 *
		 * Fields: update_count_callback, rest_controller_class, st_update_count_callback,
		 * st_meta_box_cb and st_meta_box_sanitize_cb.
		 *
		 * @since 4.0.0
		 *
		 * @param bool    $allowed  Default: unfiltered_html capability (is_super_admin() on multisite).
		 * @param WP_User $user     Current user.
		 * @param string  $taxonomy Taxonomy name (empty when adding a new taxonomy).
		 */
		return (bool) apply_filters( 'staxo_can_edit_callbacks', $allowed, wp_get_current_user(), (string) $taxonomy );
	}

	/**
	 * Replace callback fields with their currently stored values when the user may not change them.
	 *
	 * @since 4.0.0
	 *
	 * @param array  $taxonomy taxonomy data about to be saved.
	 * @param array  $stored   currently stored data for the same taxonomy (empty if new).
	 * @param string $name     taxonomy name used for the permission check.
	 * @return array
	 */
	public static function protect_callback_fields( $taxonomy, $stored, $name ) {
		if ( self::can_edit_callbacks( $name ) ) {
			return $taxonomy;
		}
		foreach ( self::CALLBACK_FIELDS as $field ) {
			if ( isset( $stored[ $field ] ) ) {
				$taxonomy[ $field ] = $stored[ $field ];
			} elseif ( array_key_exists( $field, $taxonomy ) ) {
				$taxonomy[ $field ] = '';
			}
		}
		return $taxonomy;
	}

	/**
	 * Helper function to display a text option on admin
	 *
	 * @param array  $taxonomy  taxonomy array.
	 * @param string $name      target option name.
	 * @param string $label     display label.
	 * @param string $descr     sanitized description field.
	 * @param bool   $read_only display the field as read-only.
	 * @return void
	 */
	private static function option_text( &$taxonomy, $name, $label, $descr, $read_only = false ) {
		// Sanitize the data before calling.
		// phpcs:disable  WordPress.Security.EscapeOutput
		?>
		<tr>
			<th scope="row"><label for="<?php echo $name; ?>"><?php echo $label; ?></label></th>
			<td>
				<?php
				// Descriptions are read with the field (aria-describedby).
				$described = array();
				if ( '' !== $descr ) {
					$described[] = $name . '-description';
				}
				if ( $read_only ) {
					$described[] = $name . '-readonly';
				}
				?>
				<input name="<?php echo $name; ?>" type="text" id="<?php echo $name; ?>" value="<?php echo esc_attr( $taxonomy[ $name ] ); ?>" class="regular-text"<?php echo ( $read_only ? ' readonly="readonly"' : '' ); ?><?php echo ( empty( $described ) ? '' : ' aria-describedby="' . implode( ' ', $described ) . '"' ); ?> />
				<?php
				if ( '' !== $descr ) {
					echo '<br /><span class="description" id="' . $name . '-description">' . $descr . '</span>';
				}
				if ( $read_only ) {
					echo '<br /><span class="description" id="' . $name . '-readonly">' . esc_html__( 'Read-only: you do not have permission to change callback settings.', 'simple-taxonomy-refreshed' ) . '</span>';
				}
				?>
			</td>
		</tr>
		<?php
		// phpcs:enable  WordPress.Security.EscapeOutput
	}


	/**
	 * Helper function to display a Label option on admin
	 *
	 * @param array  $taxonomy taxonomy array.
	 * @param string $name     target option name.
	 * @param string $label    display label.
	 * @param string $descr    sanitized description field.
	 * @return void
	 */
	private static function option_label( &$taxonomy, $name, $label, $descr ) {
		// Expect to sanitize the data before calling.
		// phpcs:disable  WordPress.Security.EscapeOutput
		?>
		<tr>
			<th scope="row"><label for="labels-<?php echo $name; ?>"><?php echo $label; ?></label></th>
			<td>
				<input name="labels[<?php echo $name; ?>]" type="text" id="labels-<?php echo $name; ?>" value="<?php echo esc_attr( $taxonomy['labels'][ $name ] ); ?>" class="regular-text"<?php echo ( '' !== $descr ? ' aria-describedby="labels-' . $name . '-description"' : '' ); ?> />
				<?php
				if ( '' !== $descr ) {
					echo '<br /><span class="description" id="labels-' . $name . '-description">' . $descr . '</span>';
				}
				?>
			</td>
		</tr>
		<?php
		// phpcs:enable  WordPress.Security.EscapeOutput
	}

	/**
	 * Helper function to display a Capability option on admin
	 *
	 * @param array  $taxonomy taxonomy array.
	 * @param string $name     target option name.
	 * @param string $label    display label.
	 * @param string $descr    sanitized description field.
	 * @return void
	 */
	private static function option_cap( &$taxonomy, $name, $label, $descr ) {
		// Sanitize the data before calling.
		// phpcs:disable  WordPress.Security.EscapeOutput
		?>
		<tr>
			<th scope="row"><label for="<?php echo $name; ?>"><?php echo $label; ?></label></th>
			<td>
				<input name="capabilities[<?php echo $name; ?>]" type="text" id="<?php echo $name; ?>" value="<?php echo esc_attr( $taxonomy['capabilities'][ $name ] ); ?>" class="regular-text"<?php echo ( '' !== $descr ? ' aria-describedby="' . $name . '-description"' : '' ); ?> />
				<?php
				if ( '' !== $descr ) {
					echo '<br /><span class="description" id="' . $name . '-description">' . $descr . '</span>';
				}
				?>
			</td>
		</tr>
		<?php
		// phpcs:enable  WordPress.Security.EscapeOutput
	}


	/**
	 * Helper function to display the post status checkboxes.
	 *
	 * @param string $status_name  post_status parameter name.
	 * @param bool   $status_sel   is status selected.
	 * @param string $status_label label of the status.
	 * @return void
	 */
	private static function option_check_status( $status_name, $status_sel, $status_label ) {
		echo '<label class="inline">';
		echo '<input type="checkbox" id="' . esc_attr( $status_name ) . '" name="' . esc_attr( $status_name );
		echo '" ' . checked( true, $status_sel, false ) . ' />';
		echo esc_html( $status_label ) . '</label><br/>';
	}


	/**
	 * The REST name of a taxonomy, if it clashes with a field of posts in the REST API.
	 *
	 * The REST name is the taxonomy's REST Base, or its name when no REST Base is set. It
	 * clashes with a field of posts (such as "format" or "status", or a field added by a
	 * plugin with register_rest_field()), or with the REST name of another taxonomy. Only
	 * taxonomies shown in REST are checked.
	 *
	 * @since 4.0.0
	 *
	 * @param array    $taxonomy taxonomy settings (name, rest_base, show_in_rest, objects).
	 * @param string[] $ignore   names of other taxonomies to leave out of the check, such as those being replaced.
	 * @return string the clashing REST name, or '' if there is no clash.
	 */
	public static function rest_base_conflict( $taxonomy, $ignore = array() ) {
		if ( isset( $taxonomy['show_in_rest'] ) && ! (bool) $taxonomy['show_in_rest'] ) {
			return '';
		}
		$name = ( isset( $taxonomy['name'] ) ? (string) $taxonomy['name'] : '' );
		$base = ( empty( $taxonomy['rest_base'] ) || ! is_scalar( $taxonomy['rest_base'] ) ? $name : (string) $taxonomy['rest_base'] );
		if ( '' === $base ) {
			return '';
		}

		// Fields of posts, including those that plugins add to the taxonomy's post types.
		global $wp_rest_additional_fields;
		$fields = self::REST_POST_FIELDS;
		foreach ( ( empty( $taxonomy['objects'] ) ? array() : (array) $taxonomy['objects'] ) as $post_type ) {
			if ( is_string( $post_type ) && isset( $wp_rest_additional_fields[ $post_type ] ) && is_array( $wp_rest_additional_fields[ $post_type ] ) ) {
				$fields = array_merge( $fields, array_keys( $wp_rest_additional_fields[ $post_type ] ) );
			}
		}
		if ( in_array( $base, $fields, true ) ) {
			return $base;
		}

		// The REST names of the other taxonomies.
		$ignore[] = $name;
		foreach ( get_taxonomies( array( 'show_in_rest' => true ), 'objects' ) as $other ) {
			if ( in_array( $other->name, $ignore, true ) ) {
				continue;
			}
			if ( ( empty( $other->rest_base ) ? $other->name : $other->rest_base ) === $base ) {
				return $base;
			}
		}
		return '';
	}

	/**
	 * Default values of the settings stored for an external taxonomy.
	 *
	 * The form does not send every field (unticked boxes and disabled fields, such as
	 * the maximum when "Use maximum" is False), so these fill the gaps when it is saved.
	 *
	 * @since 4.0.0
	 *
	 * @return array
	 */
	public static function external_defaults() {
		return array(
			'st_show_in_graphql' => 0,
			'st_graphql_single'  => '',
			'st_graphql_plural'  => '',
			'st_adm_types'       => array(),
			'st_adm_hier'        => 0,
			'st_adm_depth'       => 0,
			'st_adm_count'       => 0,
			'st_adm_h_e'         => 0,
			'st_adm_h_i_e'       => 0,
			'st_cb_type'         => 0,
			'st_cb_pub'          => 0,
			'st_cb_fut'          => 0,
			'st_cb_dft'          => 0,
			'st_cb_pnd'          => 0,
			'st_cb_prv'          => 0,
			'st_cb_tsh'          => 0,
			'st_cb_override'     => 0,
			'st_cc_type'         => 0,
			'st_cc_types'        => array(),
			'st_cc_hard'         => 0,
			'st_cc_umin'         => 0,
			'st_cc_umax'         => 0,
			'st_cc_min'          => 0,
			'st_cc_max'          => 0,
			'st_feed'            => 0,
			'st_ext_types'       => array(),
			'st_ext_archive'     => 1,
		);
	}

	/**
	 * Display options on admin
	 *
	 * @return void
	 */
	public static function page_manage() {
		// Admin URL.
		$admin_url = admin_url( 'admin.php?page=' . self::ADMIN_SLUG );

		// Get current options.
		$current_options = get_option( OPTION_STAXO );
		// Check get for message.
		// phpcs:disable  WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['message'] ) && isset( $_GET['staxo'] ) ) {
			$staxo = sanitize_text_field( wp_unslash( $_GET['staxo'] ) );
			switch ( $_GET['message'] ) { // phpcs:ignore  WordPress.Security.NonceVerification.Recommended
				case 'flush-deleted':
					// translators: %1$s is the taxonomy slug name.
					add_settings_error( 'simple-taxonomy-refreshed', 'settings_updated', sprintf( __( 'Taxonomy "%1$s" and relations deleted successfully !', 'simple-taxonomy-refreshed' ), $staxo ), 'updated' );
					break;
				case 'deleted':
					// translators: %1$s is the taxonomy slug name.
					add_settings_error( 'simple-taxonomy-refreshed', 'settings_updated', sprintf( __( 'Taxonomy "%1$s" deleted successfully !', 'simple-taxonomy-refreshed' ), $staxo ), 'updated' );
					break;
				case 'ext_deleted':
					// translators: %1$s is the taxonomy slug name.
					add_settings_error( 'simple-taxonomy-refreshed', 'settings_updated', sprintf( __( 'Taxonomy "%1$s" extra functions deleted successfully !', 'simple-taxonomy-refreshed' ), $staxo ), 'updated' );
					break;
				case 'added':
					// translators: %1$s is the taxonomy slug name.
					add_settings_error( 'simple-taxonomy-refreshed', 'settings_updated', sprintf( __( 'Taxonomy "%1$s" added successfully !', 'simple-taxonomy-refreshed' ), $staxo ), 'updated' );
					break;
				case 'updated':
					// translators: %1$s is the taxonomy slug name.
					add_settings_error( 'simple-taxonomy-refreshed', 'settings_updated', sprintf( __( 'Taxonomy "%1$s" updated successfully !', 'simple-taxonomy-refreshed' ), $staxo ), 'updated' );
					break;
			}
		}

		// Display message.
		settings_errors( 'simple-taxonomy-refreshed' );

		// edit custom taxonomy.
		if ( isset( $_GET['action'] ) && isset( $_GET['taxonomy_name'] ) && 'edit' === $_GET['action'] && isset( $current_options['taxonomies'][ $_GET['taxonomy_name'] ] ) ) {
			self::page_form( $current_options['taxonomies'][ sanitize_text_field( wp_unslash( $_GET['taxonomy_name'] ) ) ] );  // phpcs:ignore  WordPress.Security.NonceVerification.Recommended
			return;
		}

		// add option invoked.
		if ( isset( $_GET['action'] ) && 'add' === $_GET['action'] ) {
			self::page_form();
			return;
		}

		// edit other taxonomy.
		if ( isset( $_GET['action'] ) && isset( $_GET['taxonomy_name'] ) && 'edit' === $_GET['action'] ) {
			$tax_name = sanitize_text_field( wp_unslash( $_GET['taxonomy_name'] ) ); // phpcs:ignore  WordPress.Security.NonceVerification.Recommended
			// Get existing options if exist.
			$options = get_option( OPTION_STAXO );
			if ( ! taxonomy_exists( $tax_name ) ) {
				wp_die( esc_html__( "You are trying to edit a taxonomy that doesn't exist...", 'simple-taxonomy-refreshed' ) );
			}
			// set defaults.
			$taxonomy = array_merge( array( 'name' => $tax_name ), self::external_defaults() );
			// overlay any saved settings for this external taxonomy.
			if ( isset( $options['externals'] ) && is_array( $options['externals'] ) && array_key_exists( $tax_name, $options['externals'] ) ) {
				$taxonomy = array_merge( $taxonomy, (array) $options['externals'][ $tax_name ] );
			}
			// add data from taxonomy . Not stored.
			$tax_obj                  = get_taxonomy( $tax_name );
			$taxonomy['labels']       = (array) $tax_obj->labels;
			$taxonomy['objects']      = (array) $tax_obj->object_type;
			$taxonomy['hierarchical'] = $tax_obj->hierarchical;
			// Only a callback that counts in its own way stops the Term Count options.
			$callback                             = SimpleTaxonomyRefreshed_Client::original_count_callback( $tax_name );
			$taxonomy['st_update_count_callback'] = ( SimpleTaxonomyRefreshed_Client::counts_by_post_status( $callback ) ? '' : ( is_string( $callback ) ? $callback : 'callable' ) );
			self::page_form( $taxonomy, false );
			return;
		}
		// phpcs:enable  WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Custom Taxonomies', 'simple-taxonomy-refreshed' ); ?></h1>

			<a href="<?php echo esc_url( $admin_url ); ?>&action=add" class="page-title-action"><?php esc_html_e( 'Add New', 'simple-taxonomy-refreshed' ); ?></a>

			<hr class="wp-header-end">

			<h2 class="screen-reader-text"><?php esc_html_e( 'Custom taxonomy list', 'simple-taxonomy-refreshed' ); ?></h2>

			<div class="message updated">
				<p>
				<?php
				// phpcs:ignore  WordPress.Security.EscapeOutput
				echo wp_kses( __( '<strong>Warning :</strong> Flush & Delete a taxonomy will also delete all terms of the taxonomy and all object relations.', 'simple-taxonomy-refreshed' ), array( 'strong' => array() ) );
				?>
				</p>
			</div>

			<div id="col-container-custom">
				<table class="wp-list-table widefat tag fixed striped table-view-list" cellspacing="0">
					<thead>
						<tr>
							<th scope="col" id="labell" class="manage-column column-name"><?php esc_html_e( 'Label', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" id="nameh"  class="manage-column column-slug"><?php esc_html_e( 'Name', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" id="labelt" class="manage-column column-name"><?php esc_html_e( 'Post Types', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" id="labelh" class="manage-column column-name"><?php esc_html_e( 'Hierarchical', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" id="labelr" class="manage-column column-name"><?php esc_html_e( 'Rewrite', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" id="labelp" class="manage-column column-name"><?php esc_html_e( 'Public', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" id="labelb" class="manage-column column-name"><?php esc_html_e( 'Block Editor', 'simple-taxonomy-refreshed' ); ?></th>
						</tr>
					</thead>
					<tfoot>
						<tr>
							<th scope="col" class="manage-column column-name"><?php esc_html_e( 'Label', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" class="manage-column column-slug"><?php esc_html_e( 'Name', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" class="manage-column column-name"><?php esc_html_e( 'Post Types', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" class="manage-column column-name"><?php esc_html_e( 'Hierarchical', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" class="manage-column column-name"><?php esc_html_e( 'Rewrite', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" class="manage-column column-name"><?php esc_html_e( 'Public', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" class="manage-column column-name"><?php esc_html_e( 'Block Editor', 'simple-taxonomy-refreshed' ); ?></th>
						</tr>
					</tfoot>

					<tbody id="the-list-custom" class="list:taxonomies">
						<?php
						if ( false === $current_options || empty( $current_options['taxonomies'] ) ) {
							echo '<tr><td colspan="3">' . esc_html__( 'No custom taxonomy.', 'simple-taxonomy-refreshed' ) . '</td></tr>';
						} else {
							$class = 'alternate';
							$i     = 0;
							foreach ( (array) $current_options['taxonomies'] as $_t_name => $_t ) {
								++$i;
								$class = ( 'alternate' === $class ) ? '' : 'alternate';
								$lname = $_t['labels']['name'];
								// phpcs:disable  WordPress.Security.EscapeOutput
								// translators: %s is the taxonomy name.
								$edit_msg = sprintf( __( "Edit the taxonomy '%s'", 'simple-taxonomy-refreshed' ), stripslashes( $lname ) );
								// translators: %s is the taxonomy name.
								$del_msg = esc_js( sprintf( __( "You are about to delete this taxonomy '%s'\n  'Cancel' to stop, 'OK' to delete.", 'simple-taxonomy-refreshed' ), $lname ) );
								// translators: %s is the taxonomy name.
								$dfl_msg = esc_js( sprintf( __( "You are about to delete and flush this taxonomy '%s' and all relations.\n  'Cancel' to stop, 'OK' to delete.", 'simple-taxonomy-refreshed' ), $lname ) );
								// phpcs:enable  WordPress.Security.EscapeOutput
								?>
								<tr id="taxonomy-<?php echo esc_attr( $i ); ?>" class="<?php esc_attr( $class ); ?>">
									<td class="name column-name has-row-actions column-primary page-title">
										<strong><a class="row-title" href="<?php echo esc_url( $admin_url ); ?>&amp;action=edit&amp;taxonomy_name=<?php echo esc_attr( $_t_name ); ?>" title="<?php echo esc_attr( $edit_msg ); ?>" aria-label="<?php esc_html_e( 'Modify', 'simple-taxonomy-refreshed' ); ?> - <?php echo esc_html( stripslashes( $lname ) ); ?>"><?php echo esc_html( stripslashes( $lname ) ); ?></a></strong>
										<br />
										<div class="row-actions">
											<span class="edit"><a href="<?php echo esc_url( $admin_url ); ?>&amp;action=edit&amp;taxonomy_name=<?php echo esc_attr( $_t_name ); ?>" aria-label="<?php esc_html_e( 'Modify', 'simple-taxonomy-refreshed' ); ?> - <?php echo esc_html( stripslashes( $lname ) ); ?>"><?php esc_html_e( 'Modify', 'simple-taxonomy-refreshed' ); ?></a> | </span>
											<span class="export"><a class="export_php-taxonomy" href="<?php echo esc_url( wp_nonce_url( esc_url( $admin_url ) . '&amp;action=export_php&amp;taxonomy_name=' . esc_attr( $_t_name ), 'staxo_export_php-' . $_t_name ) ); ?>" aria-label="<?php esc_html_e( 'Export PHP', 'simple-taxonomy-refreshed' ); ?> - <?php echo esc_html( stripslashes( $lname ) ); ?>"><?php esc_html_e( 'Export PHP', 'simple-taxonomy-refreshed' ); ?></a> | </span>
											<span class="delete"><a class="delete-taxonomy" href="<?php echo esc_url( wp_nonce_url( esc_url( $admin_url ) . '&amp;action=delete&amp;taxonomy_name=' . $_t_name, 'staxo_delete_' . esc_attr( $_t_name ) ) ); ?>" onclick="if ( confirm( '<?php echo esc_html( $del_msg ); ?>' ) ) { return true;}return false;" aria-label="<?php esc_html_e( 'Delete', 'simple-taxonomy-refreshed' ); ?> - <?php echo esc_html( stripslashes( $lname ) ); ?>"><?php esc_html_e( 'Delete', 'simple-taxonomy-refreshed' ); ?></a> | </span>
											<span class="delete"><a class="flush-delete-taxonomy" href="<?php echo esc_url( wp_nonce_url( esc_url( $admin_url ) . '&amp;action=flush-delete&amp;taxonomy_name=' . $_t_name, 'staxo_flush_delete-' . esc_attr( $_t_name ) ) ); ?>" onclick="if ( confirm( '<?php echo esc_html( $dfl_msg ); ?>' ) ) { return true;}return false;" aria-label="<?php esc_html_e( 'Flush & Delete', 'simple-taxonomy-refreshed' ); ?> - <?php echo esc_html( stripslashes( $lname ) ); ?>"><?php esc_html_e( 'Flush & Delete', 'simple-taxonomy-refreshed' ); ?></a></span>
										</div>
									</td>
									<td><?php echo esc_html( $_t['name'] ); ?></td>
									<td>
										<?php
										if ( is_array( $_t['objects'] ) && ! empty( $_t['objects'] ) ) {
											foreach ( $_t['objects'] as $k => $post_type ) {
												$cpt = get_post_type_object( $post_type );
												if ( null === $cpt ) {
													unset( $_t['objects'][ $k ] );
												} else {
													$_t['objects'][ $k ] = $cpt->labels->name;
												}
											}
											echo esc_html( implode( ', ', (array) $_t['objects'] ) );
										} else {
											echo '-';
										}
										?>
									</td>
									<td><?php echo esc_html( self::get_true_false( $_t['hierarchical'], 0 ) ); ?></td>
									<td><?php echo esc_html( self::get_true_false( $_t['rewrite'] ) ); ?></td>
									<td><?php echo esc_html( self::get_true_false( $_t['public'] ) ); ?></td>
									<td><?php echo esc_html( self::get_true_false( ( isset( $_t['show_in_rest'] ) ? $_t['show_in_rest'] : 1 ) ) ); ?></td>
								</tr>
								<?php
							}
						}
						?>
					</tbody>
				</table>

				<br class="clear" />

			</div><!-- /col-container -->
		</div>

		<div class="wrap">
			<h2><?php esc_html_e( 'External Taxonomies', 'simple-taxonomy-refreshed' ); ?></h2>

			<h2 class="screen-reader-text"><?php esc_html_e( 'External Taxonomies list', 'simple-taxonomy-refreshed' ); ?></h2>

			<div id="col-container-external">
				<table class="wp-list-table widefat tag fixed striped table-view-list" cellspacing="0">
					<thead>
						<tr>
							<th scope="col" id="labell" class="manage-column column-name"><?php esc_html_e( 'Label', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" id="nameh"  class="manage-column column-slug"><?php esc_html_e( 'Name', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" id="labelt" class="manage-column column-name"><?php esc_html_e( 'Post Types', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" id="labelh" class="manage-column column-name"><?php esc_html_e( 'Hierarchical', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" id="labelb" class="manage-column column-name"><?php esc_html_e( 'Block Editor', 'simple-taxonomy-refreshed' ); ?></th>
						</tr>
					</thead>
					<tfoot>
						<tr>
							<th scope="col" class="manage-column column-name"><?php esc_html_e( 'Label', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" class="manage-column column-slug"><?php esc_html_e( 'Name', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" class="manage-column column-name"><?php esc_html_e( 'Post Types', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" class="manage-column column-name"><?php esc_html_e( 'Hierarchical', 'simple-taxonomy-refreshed' ); ?></th>
							<th scope="col" class="manage-column column-name"><?php esc_html_e( 'Block Editor', 'simple-taxonomy-refreshed' ); ?></th>
						</tr>
					</tfoot>

					<tbody id="the-list-external" class="list:taxonomies">
						<?php
						global $wp_taxonomies;

						$use_all = ( false === $current_options ) || empty( $current_options['taxonomies'] );
						$others  = array();
						foreach ( $wp_taxonomies as $key => $wp_tax ) {
							if ( $wp_tax->public && ( $use_all || ! isset( $current_options['taxonomies'][ $key ] ) ) ) {
								$others [ $key ] = $wp_tax;
							}
						}
						if ( empty( $others ) ) {
							echo '<tr><td colspan="3">' . esc_html__( 'No external taxonomy.', 'simple-taxonomy-refreshed' ) . '</td></tr>';
						} else {
							$class = 'alternate';
							$i     = 0;
							foreach ( (array) $others as $_t_name => $_t ) {
								++$i;
								$class = ( 'alternate' === $class ) ? '' : 'alternate';
								$lname = $_t->labels->name;
								// phpcs:disable  WordPress.Security.EscapeOutput
								// translators: %s is the taxonomy name.
								$edit_msg = sprintf( __( "Edit the taxonomy '%s'", 'simple-taxonomy-refreshed' ), stripslashes( $lname ) );
								// translators: %s is the taxonomy name.
								$del_msg = esc_js( sprintf( __( "You are about to delete the extra functions of taxonomy '%s'\n  'Cancel' to stop, 'OK' to delete.", 'simple-taxonomy-refreshed' ), $lname ) );
								// phpcs:enable  WordPress.Security.EscapeOutput
								?>
								<tr id="external-<?php echo esc_attr( $i ); ?>" class="<?php esc_attr( $class ); ?>">
									<td class="name column-name has-row-actions column-primary page-title">
										<strong><a class="row-title" href="<?php echo esc_url( $admin_url ); ?>&amp;action=edit&amp;taxonomy_name=<?php echo esc_attr( $_t_name ); ?>" title="<?php echo esc_attr( $edit_msg ); ?>" aria-label="<?php esc_html_e( 'Extra Functions', 'simple-taxonomy-refreshed' ); ?> - <?php echo esc_html( stripslashes( $lname ) ); ?>"><?php echo esc_html( stripslashes( $lname ) ); ?></a></strong>
										<br />
										<div class="row-actions">
											<span class="edit"><a href="<?php echo esc_url( $admin_url ); ?>&amp;action=edit&amp;taxonomy_name=<?php echo esc_attr( $_t_name ); ?>" aria-label="<?php esc_html_e( 'Extra Functions', 'simple-taxonomy-refreshed' ); ?> - <?php echo esc_html( stripslashes( $lname ) ); ?>"><?php esc_html_e( 'Extra Functions', 'simple-taxonomy-refreshed' ); ?></a></span>
											<?php if ( isset( $current_options['externals'] ) && array_key_exists( $_t_name, $current_options['externals'] ) ) { ?>
											<span class="delete"> | <a class="delete-taxonomy" href="<?php echo esc_url( wp_nonce_url( esc_url( $admin_url ) . '&amp;action=delete&amp;taxonomy_name=' . $_t_name, 'staxo_delete_' . esc_attr( $_t_name ) ) ); ?>" onclick="if ( confirm( '<?php echo esc_html( $del_msg ); ?>' ) ) { return true;}return false;" aria-label="<?php esc_html_e( 'Delete Extra Functions', 'simple-taxonomy-refreshed' ); ?> - <?php echo esc_html( stripslashes( $lname ) ); ?>"><?php esc_html_e( 'Delete Extra Functions', 'simple-taxonomy-refreshed' ); ?></a></span>
											<?php } ?>
										</div>
									</td>
									<td><?php echo esc_html( $_t->name ); ?></td>
									<td>
										<?php
										if ( is_array( $_t->object_type ) && ! empty( $_t->object_type ) ) {
											$pt = array();
											foreach ( $_t->object_type as $k => $post_type ) {
												$cpt = get_post_type_object( $post_type );
												if ( null !== $cpt ) {
													$pt[] = $cpt->labels->name;
												}
											}
											echo esc_html( implode( ', ', $pt ) );
										} else {
											echo '-';
										}
										?>
									</td>
									<td><?php echo esc_html( self::get_true_false( (int) $_t->hierarchical, 0 ) ); ?></td>
									<td><?php echo esc_html( self::get_true_false( (int) $_t->show_in_rest ) ); ?></td>
								</tr>
								<?php
							}
						}
						?>
					</tbody>
				</table>

				<br class="clear" />

			</div><!-- /col-container -->
		</div>
		<?php
	}

	/**
	 * Output the Post Types tab of the form for an external taxonomy.
	 *
	 * Post types that WordPress, a theme or another plugin gave the taxonomy are shown ticked and cannot be changed.
	 *
	 * @since 4.1.0
	 *
	 * @param array $taxonomy taxonomy data, with its current post types in objects.
	 * @return void
	 */
	private static function external_types_tab( $taxonomy ) {
		$added = (array) $taxonomy['st_ext_types'];
		$own   = array_diff( (array) $taxonomy['objects'], SimpleTaxonomyRefreshed_Client::attached_types( $taxonomy['name'] ) );
		?>
					<div id="posttypes" class="meta-box-sortabless" role="tabpanel" aria-labelledby="tab-posttypes" tabindex="0">
						<div class="postbox">
							<h3 class="hndle"><span><?php esc_html_e( 'Post Types', 'simple-taxonomy-refreshed' ); ?></span></h3>
							<div class="inside">
								<table class="form-table" style="clear:none;">
									<tr>
										<th scope="row"><span id="pt_ext"><?php esc_html_e( 'Post types', 'simple-taxonomy-refreshed' ); ?></span></th>
										<td><div role="group" aria-labelledby="pt_ext" aria-describedby="post_types_ext">
											<?php
											foreach ( self::get_object_types() as $type ) {
												$is_own = in_array( $type->name, $own, true );
												echo '<label class="inline">';
												echo '<input type="checkbox" ' . checked( true, $is_own || in_array( $type->name, $added, true ), false ) . disabled( $is_own, true, false );
												echo ' name="st_ext_types[]" value="' . esc_attr( $type->name ) . '" />';
												echo esc_html( $type->label ) . '</label>' . "\n";
											}
											?>
											</div><span class="description" id="post_types_ext"><?php esc_html_e( 'Select other post types that will use this taxonomy too. Those that cannot be changed already use it.', 'simple-taxonomy-refreshed' ); ?><br />
											<?php esc_html_e( 'Save a new post type before choosing options for it on the other tabs.', 'simple-taxonomy-refreshed' ); ?><br />
											<?php esc_html_e( 'If a post type is removed later, its posts keep their terms, but the terms are not shown until it is added again.', 'simple-taxonomy-refreshed' ); ?></span>
										</td>
									</tr>
									<?php
									// WordPress lists every post type on the term pages of other taxonomies.
									if ( in_array( $taxonomy['name'], array( 'category', 'post_tag' ), true ) ) {
										self::option_yes_no(
											$taxonomy,
											'st_ext_archive',
											esc_html__( 'Show in Term Archives ?', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Category and Tag pages normally list only Posts. Whether to list the added post types there too.', 'simple-taxonomy-refreshed' )
										);
									}
									?>
								</table>
							</div>
						</div>
					</div>
		<?php
	}

	/**
	 * Build HTML for form custom taxonomy, add with list on right column
	 *
	 * @param array|null $taxonomy taxonomy data (null when adding a new taxonomy).
	 * @param boolean    $custom   taxonomy is custom.
	 * @return void
	 */
	private static function form_merge_custom_type( $taxonomy, $custom ) {
		// Admin URL.
		$admin_url = admin_url( 'admin.php?page=' . self::ADMIN_SLUG );

		// Callback fields are shown read-only to users who may not change them.
		$cb_readonly = ! self::can_edit_callbacks( ( is_array( $taxonomy ) && isset( $taxonomy['name'] ) ) ? $taxonomy['name'] : '' );

		if ( null === $taxonomy ) {
			$taxonomy                 = SimpleTaxonomyRefreshed_Client::get_taxonomy_default_fields();
			$taxonomy['labels']       = SimpleTaxonomyRefreshed_Client::get_taxonomy_default_labels();
			$taxonomy['capabilities'] = SimpleTaxonomyRefreshed_Client::get_taxonomy_default_capabilities();
			$edit                     = false;
			$_action                  = 'add-taxonomy';
			$submit_val               = __( 'Add taxonomy', 'simple-taxonomy-refreshed' );
			$nonce_field              = 'staxo_add_taxo';
		} else {
			$edit = true;
			if ( $custom ) {
				$_action = 'merge-taxonomy';
			} else {
				$_action = 'merge-external';
			}
			$submit_val  = __( 'Update taxonomy', 'simple-taxonomy-refreshed' );
			$nonce_field = 'staxo_edit_taxo';
		}

		// set up the taxonomy parameter array. Note. $taxonomy has two different structure.
		if ( $custom ) {
			// Get default values if need.
			$taxonomy = wp_parse_args( SimpleTaxonomyRefreshed_Client::prepare_args( $taxonomy ), $taxonomy );

			// Migration case - Not updated yet.
			if ( ! array_key_exists( 'st_before', $taxonomy ) ) {
				$taxonomy['st_before'] = '';
				$taxonomy['st_after']  = '';
			}

			// Added 1.0.
			if ( ! array_key_exists( 'st_slug', $taxonomy ) ) {
				$taxonomy['st_slug']                  = '';
				$taxonomy['st_with_front']            = 1;
				$taxonomy['st_hierarchical']          = 1;
				$taxonomy['st_ep_mask']               = '';
				$taxonomy['st_update_count_callback'] = '';
				$taxonomy['st_meta_box_cb']           = '';
				$taxonomy['st_meta_box_sanitize_cb']  = '';
				$taxonomy['st_args']                  = '';
			}

			// Added 1.1.
			if ( ! array_key_exists( 'st_adm_types', $taxonomy ) ) {
				$taxonomy['st_adm_types'] = array();
				$taxonomy['st_adm_hier']  = 0;
				$taxonomy['st_adm_depth'] = 0;
				$taxonomy['st_adm_count'] = 0;
				$taxonomy['st_adm_h_e']   = 0;
				$taxonomy['st_adm_h_i_e'] = 0;
				$taxonomy['st_cb_type']   = 0;
				$taxonomy['st_cb_pub']    = 0;
				$taxonomy['st_cb_fut']    = 0;
				$taxonomy['st_cb_dft']    = 0;
				$taxonomy['st_cb_pnd']    = 0;
				$taxonomy['st_cb_prv']    = 0;
				$taxonomy['st_cb_tsh']    = 0;
			}

			// Added 1.2.
			if ( ! array_key_exists( 'st_cc_type', $taxonomy ) ) {
				$taxonomy['st_cc_type']  = 0;
				$taxonomy['st_cc_hard']  = 0;
				$taxonomy['st_cc_umin']  = 0;
				$taxonomy['st_cc_umax']  = 0;
				$taxonomy['st_cc_min']   = 0;
				$taxonomy['st_cc_max']   = 0;
				$taxonomy['st_dft_name'] = '';
				$taxonomy['st_dft_slug'] = '';
				$taxonomy['st_dft_desc'] = '';
			}

			// Added 2.0.
			if ( ! array_key_exists( 'st_feed', $taxonomy ) ) {
				$taxonomy['st_feed']        = 0;
				$taxonomy['rest_namespace'] = '';
			}

			// Added 2.4.
			if ( ! array_key_exists( 'st_sep', $taxonomy ) ) {
				$taxonomy['st_sep'] = '';
			}

			// Added 3.1.
			if ( ! array_key_exists( 'st_cc_types', $taxonomy ) ) {
				$taxonomy['st_cc_types'] = array();
			}

			// Label menu_name needs to exist to edit (it is removed for registering).
			if ( ! array_key_exists( 'menu_name', $taxonomy['labels'] ) ) {
				$taxonomy['labels']['menu_name'] = '';
			}

			// If rewrite is true, then set st_ variables from rewrite (may have passed through a filter).
			if ( $taxonomy['rewrite'] && isset( $taxonomy['rewrite']['slug'] ) ) {
				$taxonomy['st_slug']         = $taxonomy['rewrite']['slug'];
				$taxonomy['st_with_front']   = (int) $taxonomy['rewrite']['with_front'];
				$taxonomy['st_hierarchical'] = (int) $taxonomy['rewrite']['hierarchical'];
				$taxonomy['st_ep_mask']      = $taxonomy['rewrite']['ep_mask'];
			}
			if ( isset( $taxonomy['default_term'] ) && isset( $taxonomy['default_term']['name'] ) ) {
				$taxonomy['st_dft_name'] = $taxonomy['default_term']['name'];
				if ( isset( $taxonomy['default_term']['slug'] ) ) {
					$taxonomy['st_dft_slug'] = $taxonomy['default_term']['slug'];
				}
				if ( isset( $taxonomy['default_term']['desc'] ) ) {
					$taxonomy['st_dft_desc'] = $taxonomy['default_term']['desc'];
				}
			}

			// set output if user data has existing value.
			if ( ! isset( $taxonomy['update_count_callback'] ) && isset( $taxonomy['st_update_count_callback'] ) ) {
				$taxonomy['update_count_callback'] = $taxonomy['st_update_count_callback'];
			}
			if ( ! isset( $taxonomy['meta_box_cb'] ) && isset( $taxonomy['st_meta_box_cb'] ) ) {
				$taxonomy['meta_box_cb'] = ( 'false' === $taxonomy['st_meta_box_cb'] ? false : $taxonomy['st_meta_box_cb'] );
			}
			if ( ! isset( $taxonomy['meta_box_sanitize_cb'] ) && isset( $taxonomy['st_meta_box_sanitize_cb'] ) ) {
				$taxonomy['meta_box_sanitize_cb'] = $taxonomy['st_meta_box_sanitize_cb'];
			}
			if ( ! isset( $taxonomy['args'] ) && isset( $taxonomy['st_args'] ) ) {
				$taxonomy['args'] = $taxonomy['st_args'];
			}
		} else {
			// show_ui is not on external so add it locally Also put on screen as a hidden field later.
			$tax_obj             = get_taxonomy( $taxonomy['name'] );
			$taxonomy['show_ui'] = (int) $tax_obj->show_ui;
		}
		// If show_in_graphql is true, then set st_ variables from values (may have passed through a filter).
		$taxonomy['st_show_in_graphql'] = ( isset( $taxonomy['show_in_graphql'] ) ? +$taxonomy['show_in_graphql'] : 0 );
		$taxonomy['st_graphql_single']  = ( isset( $taxonomy['graphql_single'] ) ? $taxonomy['graphql_single'] : '' );
		$taxonomy['st_graphql_plural']  = ( isset( $taxonomy['graphql_plural'] ) ? $taxonomy['graphql_plural'] : '' );
		?>

		<form id="addtag" method="post" action="<?php echo esc_url( $admin_url ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_html( $_action ); ?>" />
			<?php wp_nonce_field( $nonce_field ); ?>

			<p><?php esc_html_e( 'Click on the tabs to see all the options and facilities available.', 'simple-taxonomy-refreshed' ); ?></p>

			<?php if ( $custom ) { ?>
				<p><?php esc_html_e( 'The taxonomy definition options are spread across 7 tabs. The remaining 4 are for integrating the taxonomy.', 'simple-taxonomy-refreshed' ); ?></p>
			<?php } else { ?>
				<p><?php esc_html_e( 'The taxonomy is defined outside this plugin. These inputs are for integrating the taxonomy.', 'simple-taxonomy-refreshed' ); ?></p>
				<input type="hidden" id="show_ui" name="show_ui" value="<?php echo esc_attr( $taxonomy['show_ui'] ); ?>" />
				<input type="hidden" id="name" name="name" value="<?php echo esc_attr( $taxonomy['name'] ); ?>" />
				<input type="hidden" id="hierarchical" name="hierarchical" value="<?php echo esc_attr( (int) $taxonomy['hierarchical'] ); ?>" />
				<input type="hidden" id="st_update_count_callback" name="st_update_count_callback" value="<?php echo esc_attr( $taxonomy['st_update_count_callback'] ); ?>" />
				<p><strong><?php esc_html_e( 'Note that these functionalities may already be defined for the taxonomy. Please check before defining then here.', 'simple-taxonomy-refreshed' ); ?></strong></p>
			<?php } ?>

			<div id="poststuff" class="metabox-holder">
				<div id="post-body-content">
					<div role="tablist" aria-label="<?php esc_attr_e( 'Taxonomy settings', 'simple-taxonomy-refreshed' ); ?>">
						<?php if ( $custom ) { ?>
							<?php self::tab_button( 'mainopts', __( 'Main Options', 'simple-taxonomy-refreshed' ), true ); ?>
							<?php self::tab_button( 'visibility', __( 'Visibility', 'simple-taxonomy-refreshed' ), false ); ?>
							<?php self::tab_button( 'labels', __( 'Labels', 'simple-taxonomy-refreshed' ), false ); ?>
							<?php self::tab_button( 'rewriteURL', __( 'Rewrite URL', 'simple-taxonomy-refreshed' ), false ); ?>
							<?php self::tab_button( 'permissions', __( 'Permissions', 'simple-taxonomy-refreshed' ), false ); ?>
							<?php self::tab_button( 'rest', __( 'REST', 'simple-taxonomy-refreshed' ), false ); ?>
							<?php self::tab_button( 'other', __( 'Other', 'simple-taxonomy-refreshed' ), false ); ?>
						<?php } else { ?>
							<?php self::tab_button( 'posttypes', __( 'Post Types', 'simple-taxonomy-refreshed' ), true ); ?>
						<?php } ?>
						<?php self::tab_button( 'wpgraphql', __( 'WPGraphQL', 'simple-taxonomy-refreshed' ), false ); ?>
						<?php self::tab_button( 'adm_filter', __( 'Admin List Filter', 'simple-taxonomy-refreshed' ), false ); ?>
						<?php self::tab_button( 'callback', __( 'Term Count', 'simple-taxonomy-refreshed' ), false ); ?>
						<?php self::tab_button( 'countt', __( 'Term Control', 'simple-taxonomy-refreshed' ), false ); ?>
					</div>

					<?php if ( $custom ) { ?>
					<div id="mainopts" class="meta-box-sortabless" role="tabpanel" aria-labelledby="tab-mainopts" tabindex="0">
						<div class="postbox">
							<h3 class="hndle"><span><?php esc_html_e( 'Main Options', 'simple-taxonomy-refreshed' ); ?></span></h3>

							<div class="inside">
								<table class="form-table" style="clear:none;">
									<tr>
										<th scope="row"><label for="name"><?php esc_html_e( 'Name (slug)', 'simple-taxonomy-refreshed' ); ?></label></th>
										<td>
											<input name="name" type="text" id="name" oninput="checkNameSet(event)" value="<?php echo esc_attr( $taxonomy['name'] ); ?>" class="regular-text"
											<?php
											if ( true === $edit ) {
												echo ' readonly="readonly" aria-describedby="name-description"';
											} else {
												// A new taxonomy needs a name: say so, as the Add button stays unavailable until one is typed.
												echo ' required aria-describedby="name-description name-required"';
											}
											?>
											/>
											<span class="description" id="name-description">
											<?php
											// phpcs:ignore WordPress.Security.EscapeOutput
											_e( '<strong>Name</strong> is used on DB and to register taxonomy. (Lowercase alphanumeric and _ characters only)', 'simple-taxonomy-refreshed' );
											?>
											</span>
											<?php if ( true !== $edit ) { ?>
											<br /><span class="description" id="name-required"><?php esc_html_e( 'Enter a Name (slug) to add the taxonomy: the Add taxonomy button becomes available once a name is entered.', 'simple-taxonomy-refreshed' ); ?></span>
											<?php } ?>
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="hierarchical"><?php esc_html_e( 'Hierarchical ?', 'simple-taxonomy-refreshed' ); ?></label></th>
										<td>
											<select name="hierarchical" id="hierarchical" aria-describedby="hierarchical-description">
												<?php
												foreach ( self::get_true_false() as $type_key => $type_name ) {
													echo '<option ' . selected( (int) $taxonomy['hierarchical'], $type_key, false );
													echo ' value="' . esc_attr( $type_key ) . '">' . esc_html( $type_name ) . '</option>' . "\n";
												}
												?>
											</select>
											<span class="description" id="hierarchical-description"><?php esc_html_e( "The default hierarchical in WordPress are categories. Default post tags WP aren't hierarchical.", 'simple-taxonomy-refreshed' ); ?></span>
										</td>
									</tr>
									<tr>
										<th scope="row"><span id="post_types"><?php esc_html_e( 'Post types', 'simple-taxonomy-refreshed' ); ?></span></th>
										<td><div role="group" aria-labelledby="post_types" aria-describedby="post_types_sel">
											<?php
											if ( true === $edit && is_array( $taxonomy['objects'] ) ) {
												$objects = $taxonomy['objects'];
											} else {
												$objects = array();
											}
											$i = 0;
											foreach ( self::get_object_types() as $type ) {
												$show = in_array( $type->name, $objects, true );
												echo '<label class="inline">';
												echo '<input type="checkbox" ' . checked( true, $show, false );
												echo ' onclick="linkAdm(event, ' . esc_attr( $i ) . ')"';
												echo ' name="objects[]" value="' . esc_attr( $type->name ) . '" />';
												echo esc_attr( $type->label ) . '</label>' . "\n";
												++$i;
											}
											?>
											</div><span class="description" id="post_types_sel"><?php esc_html_e( 'Select which builtin or custom post types will use this taxonomy.', 'simple-taxonomy-refreshed' ); ?></span>
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="auto"><?php esc_html_e( 'Display Terms with Posts', 'simple-taxonomy-refreshed' ); ?></label></th>
										<td>
											<select name="auto" id="auto" aria-describedby="auto-description">
												<?php
												foreach ( self::get_auto_content_types() as $type_key => $type_name ) {
													echo '<option ' . selected( $taxonomy['auto'], $type_key, false ) . ' value="' . esc_attr( $type_key ) . '">' . esc_html( $type_name ) . '</option>' . "\n";
												}
												?>
											</select>
											<span class="description" id="auto-description"><?php esc_html_e( 'Option to display the terms on the Post page with associated data', 'simple-taxonomy-refreshed' ); ?></span>
										</td>
									</tr>
								</table>
								<span class="description"><p><?php esc_html_e( 'The following three parameters are only needed if taxonomy is displayed', 'simple-taxonomy-refreshed' ); ?></p>
								<p><?php esc_html_e( 'They can take the form of either simple text or as html data such as list tags. But all three need to be consistent types', 'simple-taxonomy-refreshed' ); ?></p></span>
								<table class="form-table" style="clear:none;">
									<?php
										self::option_text(
											$taxonomy,
											'st_before',
											esc_html__( 'Display Terms Before text', 'simple-taxonomy-refreshed' ),
											esc_html__( 'This text will be used before the Post terms display list', 'simple-taxonomy-refreshed' ) . '<br/>' .
											esc_html__( 'Simple text will be trimmed and a single space output after this.', 'simple-taxonomy-refreshed' ) . '<br/>' .
											esc_html__( 'Will also be used with the shortcode and post_terms block.', 'simple-taxonomy-refreshed' )
										);
										self::option_text(
											$taxonomy,
											'st_sep',
											esc_html__( 'Display Terms Separator text', 'simple-taxonomy-refreshed' ),
											esc_html__( 'This text will be used as the separator between the Post terms in the display list', 'simple-taxonomy-refreshed' ) . '<br/>' .
											esc_html__( 'By default, it will consist of a comma followed by a space.', 'simple-taxonomy-refreshed' ) . '<br/>' .
											esc_html__( 'Will also be used with the shortcode and post_terms block.', 'simple-taxonomy-refreshed' )
										);
										self::option_text(
											$taxonomy,
											'st_after',
											esc_html__( 'Display Terms After text', 'simple-taxonomy-refreshed' ),
											esc_html__( 'This text will be used after the Post terms display list', 'simple-taxonomy-refreshed' ) . '<br/>' .
											esc_html__( 'Simple text will be trimmed and a single space output before this.', 'simple-taxonomy-refreshed' ) . '<br/>' .
											esc_html__( 'Will also be used with the shortcode and post_terms block.', 'simple-taxonomy-refreshed' )
										);
										self::option_yes_no(
											$taxonomy,
											'st_feed',
											esc_html__( 'Show in feeds ?', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Whether taxonomy terms will be shown in post feeds', 'simple-taxonomy-refreshed' )
										);
									?>
								</table>
							</div>
						</div>
					</div>

					<div id="visibility" class="meta-box-sortabless is-hidden" role="tabpanel" aria-labelledby="tab-visibility" tabindex="0">
						<div class="postbox">
							<h3 class="hndle"><span><?php esc_html_e( 'Visibility', 'simple-taxonomy-refreshed' ); ?></span></h3>
							<div class="inside">
								<table class="form-table" style="clear:none;">
									<?php
										self::option_yes_no(
											$taxonomy,
											'public',
											esc_html__( 'Public ?', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Whether taxonomy queries can be performed from the front page.', 'simple-taxonomy-refreshed' )
										);
										self::option_yes_no(
											$taxonomy,
											'publicly_queryable',
											esc_html__( 'Publicly Queryable ?', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Whether the taxonomy is publicly queryable.', 'simple-taxonomy-refreshed' )
										);
										self::option_yes_no(
											$taxonomy,
											'show_ui',
											esc_html__( 'Display on admin ?', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Whether to generate and allow a UI for managing terms in this taxonomy in the admin.', 'simple-taxonomy-refreshed' )
										);
										self::option_yes_no(
											$taxonomy,
											'show_in_menu',
											esc_html__( 'Show in Menu ?', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Whether to show the taxonomy in the admin menu. If true, the taxonomy is shown as a submenu of the object type menu. If false, no menu is shown.', 'simple-taxonomy-refreshed' )
										);
										self::option_yes_no(
											$taxonomy,
											'show_in_nav_menus',
											esc_html__( 'Show in nav menu ?', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Makes this taxonomy available for selection in navigation menus.', 'simple-taxonomy-refreshed' )
										);
										self::option_yes_no(
											$taxonomy,
											'show_tagcloud',
											esc_html__( 'Show in tag cloud widget ?', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Put this setting to true for display this taxonomy on settings of tag cloud widget.', 'simple-taxonomy-refreshed' )
										);
										self::option_yes_no(
											$taxonomy,
											'show_in_quick_edit',
											esc_html__( 'Display in Quick Edit panel ?', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Whether to show the taxonomy in the quick/bulk edit panel.', 'simple-taxonomy-refreshed' )
										);
										self::option_yes_no(
											$taxonomy,
											'show_admin_column',
											esc_html__( 'Display a column on admin lists ?', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Whether to display a column for the taxonomy on its post type admin listing screens.', 'simple-taxonomy-refreshed' )
										);
										self::option_yes_no(
											$taxonomy,
											'show_in_rest',
											esc_html__( 'Show in REST ?', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Whether to include the taxonomy in the REST API and Block Editor.', 'simple-taxonomy-refreshed' )
										);
									?>
								</table>
								<p style="text-indent: 15px;"><?php esc_html_e( 'Show in REST needs to be set to TRUE for the taxonomy to appear in the Block Editor.', 'simple-taxonomy-refreshed' ); ?></p>
							</div>
						</div>
					</div>

					<div id="labels" class="meta-box-sortabless is-hidden" role="tabpanel" aria-labelledby="tab-labels" tabindex="0">
						<div class="postbox">
							<h3 class="hndle"><span><?php esc_html_e( 'Labels Wording', 'simple-taxonomy-refreshed' ); ?></span></h3>

							<div class="inside">
								<table class="form-table" style="clear:none;">
									<?php
										self::option_label(
											$taxonomy,
											'name',
											esc_html__( 'Name (label)', 'simple-taxonomy-refreshed' ),
											esc_html__( 'This will be used as the taxonomy label.', 'simple-taxonomy-refreshed' )
										);
										self::option_label(
											$taxonomy,
											'name_field_description',
											esc_html__( 'Name Field Description', 'simple-taxonomy-refreshed' ),
											esc_html__( 'The description of the name field.', 'simple-taxonomy-refreshed' )
										);
										self::option_label(
											$taxonomy,
											'menu_name',
											esc_html__( 'Menu Name', 'simple-taxonomy-refreshed' ),
											esc_html__( 'If not set this will default to the taxonomy label.', 'simple-taxonomy-refreshed' )
										);
										self::option_label(
											$taxonomy,
											'singular_name',
											esc_html__( 'Singular Name', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'search_items',
											esc_html__( 'Search Terms', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'popular_items',
											esc_html__( 'Popular Terms', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'all_items',
											esc_html__( 'All Terms', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'parent_item',
											esc_html__( 'Parent Term', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'parent_item_colon',
											esc_html__( 'Parent Term:', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Parent Term with colon', 'simple-taxonomy-refreshed' )
										);
										self::option_label(
											$taxonomy,
											'parent_field_description',
											esc_html__( 'Parent Term Field Description', 'simple-taxonomy-refreshed' ),
											esc_html__( 'These Description texts will appear in the term item entry screen.', 'simple-taxonomy-refreshed' )
										);
										self::option_label(
											$taxonomy,
											'slug_field_description',
											esc_html__( 'Slug Field Description', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'desc_field_description',
											esc_html__( 'Description Field Description', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'edit_item',
											esc_html__( 'Edit Term', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'view_item',
											esc_html__( 'View Term', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'update_item',
											esc_html__( 'Update Term', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'add_new_item',
											esc_html__( 'Add New Term', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'new_item_name',
											esc_html__( 'New Term Name', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'separate_items_with_commas',
											esc_html__( 'Separate terms with commas', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'add_or_remove_items',
											esc_html__( 'Add or remove terms', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'choose_from_most_used',
											esc_html__( 'Choose from the most used terms', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'not_found',
											esc_html__( 'No terms found', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'no_terms',
											esc_html__( 'No terms', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'items_list_navigation',
											esc_html__( 'Items list navigation', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'items_list',
											esc_html__( 'Items list', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'most_used',
											esc_html__( 'Most used', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'back_to_items',
											esc_html__( 'Label displayed after a term has been updated', 'simple-taxonomy-refreshed' ),
											''
										);
										self::option_label(
											$taxonomy,
											'filter_by_item',
											esc_html__( 'Related filter', 'simple-taxonomy-refreshed' ),
											esc_html__( 'The related filter is displayed at the top of list tables, but only for hierarchical taxonomies', 'simple-taxonomy-refreshed' )
										);
										self::option_label(
											$taxonomy,
											'item_link',
											esc_html__( 'Title for a navigation link block variation.', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Used in the block editor.', 'simple-taxonomy-refreshed' )
										);
										self::option_label(
											$taxonomy,
											'item_link_description',
											esc_html__( 'Description for a navigation link block', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Used in the block editor.', 'simple-taxonomy-refreshed' )
										);
										self::option_label(
											$taxonomy,
											'no_term',
											esc_html__( 'No term', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Used by the plugin to select that no term from this taxonomy should be used (and the choice is made with a radio button).', 'simple-taxonomy-refreshed' )
										);
									?>
								</table>
							</div>
						</div>
					</div>

					<div id="rewriteURL" class="meta-box-sortabless is-hidden" role="tabpanel" aria-labelledby="tab-rewriteURL" tabindex="0">
						<div class="postbox">
							<h3 class="hndle"><span><?php esc_html_e( 'Rewrite URL', 'simple-taxonomy-refreshed' ); ?></span></h3>
							<div class="inside">
								<table class="form-table" style="clear:none;">
									<?php
										self::option_yes_no(
											$taxonomy,
											'rewrite',
											esc_html__( 'Rewrite ?', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Rewriting allows to build nice URL for your new custom taxonomy.', 'simple-taxonomy-refreshed' )
										);
										self::option_text(
											$taxonomy,
											'st_slug',
											esc_html__( 'Rewrite Slug', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Customize the permastruct slug.', 'simple-taxonomy-refreshed' )
										);
										self::option_yes_no(
											$taxonomy,
											'st_with_front',
											esc_html__( 'With Front ?', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Should the permastruct be prepended with WP_Rewrite::$front.', 'simple-taxonomy-refreshed' )
										);
										self::option_yes_no(
											$taxonomy,
											'st_hierarchical',
											esc_html__( 'Hierarchical ?', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Either hierarchical rewrite tag or not.', 'simple-taxonomy-refreshed' )
										);
									?>
									<tr>
										<th scope="row"><label for="st_ep_mask_s"><?php esc_html_e( 'EP_MASK', 'simple-taxonomy-refreshed' ); ?></label></th>
										<td>
											<select name="st_ep_mask_s[]" id="st_ep_mask_s" multiple size="6" aria-describedby="st_ep_mask_s-description">
												<?php
												echo '<option ' . selected( (int) $taxonomy['st_ep_mask'], 0, false ) . ' value="0">' . esc_html__( 'EP_NONE', 'simple-taxonomy-refreshed' ) . '</option>' . "\n";
												echo '<option ' . selected( (int) $taxonomy['st_ep_mask'] & 1, 1, false ) . ' value="1">' . esc_html__( 'EP_PERMALINK', 'simple-taxonomy-refreshed' ) . '</option>' . "\n";
												echo '<option ' . selected( (int) $taxonomy['st_ep_mask'] & 2, 2, false ) . ' value="2">' . esc_html__( 'EP_ATTACHMENT', 'simple-taxonomy-refreshed' ) . '</option>' . "\n";
												echo '<option ' . selected( (int) $taxonomy['st_ep_mask'] & 4, 4, false ) . ' value="4">' . esc_html__( 'EP_DATE', 'simple-taxonomy-refreshed' ) . '</option>' . "\n";
												echo '<option ' . selected( (int) $taxonomy['st_ep_mask'] & 8, 8, false ) . ' value="8">' . esc_html__( 'EP_YEAR', 'simple-taxonomy-refreshed' ) . '</option>' . "\n";
												echo '<option ' . selected( (int) $taxonomy['st_ep_mask'] & 16, 16, false ) . ' value="16">' . esc_html__( 'EP_MONTH', 'simple-taxonomy-refreshed' ) . '</option>' . "\n";
												echo '<option ' . selected( (int) $taxonomy['st_ep_mask'] & 32, 32, false ) . ' value="32">' . esc_html__( 'EP_DAY', 'simple-taxonomy-refreshed' ) . '</option>' . "\n";
												echo '<option ' . selected( (int) $taxonomy['st_ep_mask'] & 64, 64, false ) . ' value="64">' . esc_html__( 'EP_ROOT', 'simple-taxonomy-refreshed' ) . '</option>' . "\n";
												echo '<option ' . selected( (int) $taxonomy['st_ep_mask'] & 128, 128, false ) . ' value="128">' . esc_html__( 'EP_COMMENTS', 'simple-taxonomy-refreshed' ) . '</option>' . "\n";
												echo '<option ' . selected( (int) $taxonomy['st_ep_mask'] & 256, 256, false ) . ' value="256">' . esc_html__( 'EP_SEARCH', 'simple-taxonomy-refreshed' ) . '</option>' . "\n";
												echo '<option ' . selected( (int) $taxonomy['st_ep_mask'] & 512, 512, false ) . ' value="512">' . esc_html__( 'EP_CATEGORIES', 'simple-taxonomy-refreshed' ) . '</option>' . "\n";
												echo '<option ' . selected( (int) $taxonomy['st_ep_mask'] & 1024, 1024, false ) . ' value="1024">' . esc_html__( 'EP_TAGS', 'simple-taxonomy-refreshed' ) . '</option>' . "\n";
												echo '<option ' . selected( (int) $taxonomy['st_ep_mask'] & 2048, 2048, false ) . ' value="2048">' . esc_html__( 'EP_AUTHORS', 'simple-taxonomy-refreshed' ) . '</option>' . "\n";
												echo '<option ' . selected( (int) $taxonomy['st_ep_mask'] & 4096, 4096, false ) . ' value="4096">' . esc_html__( 'EP_PAGES', 'simple-taxonomy-refreshed' ) . '</option>' . "\n";
												?>
											</select>
											<span class="description" id="st_ep_mask_s-description"><?php esc_html_e( 'Assign an endpoint mask.', 'simple-taxonomy-refreshed' ); ?></span>
											<span class="description"><?php esc_html_e( 'N.B. Use CTRL or Mac Cmd to select multiple entries.', 'simple-taxonomy-refreshed' ); ?></span>
										</td>
									</tr>
								</table>
							</div>
						</div>
					</div>

					<div id="permissions" class="meta-box-sortabless is-hidden" role="tabpanel" aria-labelledby="tab-permissions" tabindex="0">
						<div class="postbox">
							<h3 class="hndle"><span><?php esc_html_e( 'Permissions', 'simple-taxonomy-refreshed' ); ?></span></h3>
							<div class="inside">
								<table class="form-table" style="clear:none;">
									<?php
										self::option_cap(
											$taxonomy,
											'manage_terms',
											esc_html__( 'Manage terms', 'simple-taxonomy-refreshed' ),
											esc_html__( "Ability to view terms in the administration. Defaults to 'manage_categories'.", 'simple-taxonomy-refreshed' )
										);
										self::option_cap(
											$taxonomy,
											'edit_terms',
											esc_html__( 'Edit terms', 'simple-taxonomy-refreshed' ),
											esc_html__( "Grants the ability to edit and create terms. Defaults to 'manage_categories'", 'simple-taxonomy-refreshed' )
										);
										self::option_cap(
											$taxonomy,
											'delete_terms',
											esc_html__( 'Delete terms', 'simple-taxonomy-refreshed' ),
											esc_html__( "Gives permission to delete terms from the taxonomy. Defaults to 'manage_categories'.", 'simple-taxonomy-refreshed' )
										);
										self::option_cap(
											$taxonomy,
											'assign_terms',
											esc_html__( 'Assign terms', 'simple-taxonomy-refreshed' ),
											esc_html__( "Capability for assigning terms in the new/edit post screen. Defaults to 'edit_terms'.", 'simple-taxonomy-refreshed' )
										);
									?>
								</table>
							</div>
						</div>
					</div>

					<div id="rest" class="meta-box-sortabless is-hidden" role="tabpanel" aria-labelledby="tab-rest" tabindex="0">
						<div class="postbox">
							<h3 class="hndle"><span><?php esc_html_e( 'REST Functionality', 'simple-taxonomy-refreshed' ); ?></span></h3>
							<div class="inside">
								<p class="description"><?php esc_html_e( 'These values should only be set when specific processing is required.', 'simple-taxonomy-refreshed' ); ?></p>
								<table class="form-table" style="clear:none;">
									<?php
										self::option_text(
											$taxonomy,
											'rest_base',
											esc_html__( 'REST Base', 'simple-taxonomy-refreshed' ),
											esc_html__( 'To change the base url of REST API route.', 'simple-taxonomy-refreshed' )
										);
										self::option_text(
											$taxonomy,
											'rest_namespace',
											esc_html__( 'REST Namespace', 'simple-taxonomy-refreshed' ),
											esc_html__( "Defaults to '/wp/v2'.", 'simple-taxonomy-refreshed' )
										);
										self::option_text(
											$taxonomy,
											'rest_controller_class',
											esc_html__( 'REST Controller Class', 'simple-taxonomy-refreshed' ),
											esc_html__( "REST API Controller class name. Default is 'WP_REST_Terms_Controller'.", 'simple-taxonomy-refreshed' ),
											$cb_readonly
										);
									?>
								</table>
							</div>
						</div>
					</div>

					<div id="other" class="meta-box-sortabless is-hidden" role="tabpanel" aria-labelledby="tab-other" tabindex="0">
						<div class="postbox">
							<h3 class="hndle"><span><?php esc_html_e( 'Other Options', 'simple-taxonomy-refreshed' ); ?></span></h3>
							<div class="inside">
								<table class="form-table" style="clear:none;">
									<?php
										self::option_text(
											$taxonomy,
											'query_var',
											esc_html__( 'Query var', 'simple-taxonomy-refreshed' ),
											__( '<strong>Query var</strong> is used for build URLs of taxonomy. If this value is empty, WordPress will use the taxonomy slug for build URL.', 'simple-taxonomy-refreshed' )
										);
										self::option_text(
											$taxonomy,
											'st_update_count_callback',
											esc_html__( 'Update Count Callback', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Works much like a hook, in that it will be called when the count is updated.', 'simple-taxonomy-refreshed' ),
											$cb_readonly
										);
										self::option_text(
											$taxonomy,
											'st_meta_box_cb',
											esc_html__( 'Meta Box Callback', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Provide a callback function for the meta box display.', 'simple-taxonomy-refreshed' ) . '<br/>' .
											esc_html__( 'Set to the text false to not display the metabox.', 'simple-taxonomy-refreshed' ),
											$cb_readonly
										);
										self::option_text(
											$taxonomy,
											'st_meta_box_sanitize_cb',
											esc_html__( 'Meta Box Sanitize Callback', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Callback function for sanitizing taxonomy data saved from a meta box.', 'simple-taxonomy-refreshed' ),
											$cb_readonly
										);
										self::option_yes_no(
											$taxonomy,
											'sort',
											esc_html__( 'Sort ?', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Whether this taxonomy should remember the order in which terms are added to objects.', 'simple-taxonomy-refreshed' )
										);
										self::option_text(
											$taxonomy,
											'st_args',
											esc_html__( 'Args - Taxonomy Items Sort Query', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Array giving query to order the taxonomy items attached to objects.', 'simple-taxonomy-refreshed' )
										);
										self::option_text(
											$taxonomy,
											'st_dft_name',
											esc_html__( 'Default Term Name', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Default term name to apply to attach to objects.', 'simple-taxonomy-refreshed' )
										);
										self::option_text(
											$taxonomy,
											'st_dft_slug',
											esc_html__( 'Default Term Slug', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Default term slug for the default term.', 'simple-taxonomy-refreshed' )
										);
										self::option_text(
											$taxonomy,
											'st_dft_desc',
											esc_html__( 'Default Term Description', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Default term description for the default term.', 'simple-taxonomy-refreshed' )
										);
									?>
								</table>
							</div>
						</div>
					</div>

					<?php } else { ?>
						<?php self::external_types_tab( $taxonomy ); ?>
					<?php } ?>

					<div id="wpgraphql" class="meta-box-sortabless is-hidden" role="tabpanel" aria-labelledby="tab-wpgraphql" tabindex="0">
						<div class="postbox">
							<h3 class="hndle"><span><?php esc_html_e( 'WPGraphQL Support', 'simple-taxonomy-refreshed' ); ?></span></h3>
							<div class="inside">
								<table class="form-table" style="clear:none;">
									<?php
										self::option_yes_no(
											$taxonomy,
											'st_show_in_graphql',
											esc_html__( 'Show in WPGraphQL ?', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Whether this taxonomy is registered for WPGraphQL usage.', 'simple-taxonomy-refreshed' )
										);
									?>
								</table>
								<p class="description"><?php esc_html_e( 'Following parameters are only needed if taxonomy is shown in WPGraphQL', 'simple-taxonomy-refreshed' ); ?></p>
								<table class="form-table" style="clear:none;">
									<?php
										self::option_text(
											$taxonomy,
											'st_graphql_single',
											esc_html__( 'Graph QL Single Name', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Taxonomy Singular Name for WPGraphQL in camel case with no punctuation or spaces.', 'simple-taxonomy-refreshed' )
										);
										self::option_text(
											$taxonomy,
											'st_graphql_plural',
											esc_html__( 'Graph QL Plural Name', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Taxonomy Plural Name for WPGraphQL in camel case with no punctuation or spaces.', 'simple-taxonomy-refreshed' )
										);
									?>
								</table>
							</div>
						</div>
					</div>

					<div id="adm_filter" class="meta-box-sortabless is-hidden" role="tabpanel" aria-labelledby="tab-adm_filter" tabindex="0">
						<div class="postbox">
							<h3 class="hndle"><span><?php esc_html_e( 'Admin List Filter', 'simple-taxonomy-refreshed' ); ?></span></h3>

							<div class="inside">
								<p><?php esc_html_e( 'Taxonomy needs to be allocated to Post Types and Publicly Queryable.', 'simple-taxonomy-refreshed' ); ?></p>
								<p><?php esc_html_e( 'Advisable to have a column on the admin list screen.', 'simple-taxonomy-refreshed' ); ?></p>
								<?php if ( $custom ) { ?>
									<p><?php esc_html_e( '(See Visibility tab for these parameters.)', 'simple-taxonomy-refreshed' ); ?></p>
								<?php } else { ?>
									<p><strong><?php esc_html_e( 'Attention. You can use this function to define a duplicate filter if it already exists', 'simple-taxonomy-refreshed' ); ?></strong></p>
								<?php } ?>
								<table class="form-table" style="clear:none;">
									<tr>
										<th scope="row"><span id="pt_adm"><?php esc_html_e( 'Post types', 'simple-taxonomy-refreshed' ); ?></span></th>
										<td><div role="group" aria-labelledby="pt_adm" aria-describedby="post_types_adm">
											<?php
											if ( true === $edit ) {
												$objects = $taxonomy['st_adm_types'];
											} else {
												$objects = array();
											}
											// External taxonomies types should only show defined post types.
											$i = 0;
											foreach ( self::get_object_types() as $type ) {
												if ( ! $custom && ! in_array( $type->name, (array) $taxonomy['objects'], true ) ) {
													continue;
												}
												$show = in_array( $type->name, (array) $objects, true );
												echo '<label class="inline">';
												echo '<input id="admlist' . esc_attr( $i ) . '" type="checkbox" ' . checked( true, $show, false );
												if ( ! in_array( $type->name, (array) $taxonomy['objects'], true ) ) {
													echo ' disabled';
												}
												echo ' name="st_adm_types[]" value="' . esc_attr( $type->name ) . '" />';
												echo esc_html( $type->label ) . '</label>' . "\n";
												++$i;
											}
											?>
											<span class="description" id="post_types_adm"><?php esc_html_e( 'You can add this taxonomy as a filter field on the admin list screen for selected builtin or custom post types linked to this taxonomy.', 'simple-taxonomy-refreshed' ); ?></span>
										</td>
									</tr>
									<?php
										self::option_yes_no(
											$taxonomy,
											'st_adm_hier',
											esc_html__( 'Hierarchical ?', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Hierarchical dropdown. Only relevant for hierarchical taxonomies.', 'simple-taxonomy-refreshed' )
										);
									?>
									<tr>
										<th scope="row"><label for="st_adm_depth"><?php esc_html_e( 'Hierarchy Depth', 'simple-taxonomy-refreshed' ); ?></label></th>
										<td>
											<input name="st_adm_depth" type="number" id="st_adm_depth" value="<?php echo esc_attr( $taxonomy['st_adm_depth'] ); ?>" class="regular-number" min="0" aria-describedby="st_adm_depth-description" />
											<?php echo '<br /><span class="description" id="st_adm_depth-description">' . esc_html__( 'Hierarchical dropdown depth. Only relevant for hierarchical taxonomies.', 'simple-taxonomy-refreshed' ) . '</span>'; ?>
										</td>
									</tr>
									<?php
										self::option_yes_no(
											$taxonomy,
											'st_adm_count',
											esc_html__( 'Show Count ?', 'simple-taxonomy-refreshed' ),
											esc_html__( 'Whether to include post counts. Default false', 'simple-taxonomy-refreshed' )
										);
										self::option_yes_no(
											$taxonomy,
											'st_adm_h_e',
											esc_html__( 'Hide Empty', 'simple-taxonomy-refreshed' ),
											esc_html__( 'True to hide element if Term count is zero.', 'simple-taxonomy-refreshed' )
										);
										self::option_yes_no(
											$taxonomy,
											'st_adm_h_i_e',
											esc_html__( 'Hide if Empty', 'simple-taxonomy-refreshed' ),
											esc_html__( 'True to skip generating markup if no terms are found. Default false', 'simple-taxonomy-refreshed' )
										);
									?>
								</table>
							</div>
						</div>
					</div>

					<div id="callback" class="meta-box-sortabless is-hidden" role="tabpanel" aria-labelledby="tab-callback" tabindex="0">
						<div class="postbox">
							<h3 class="hndle"><span><?php esc_html_e( 'Term Count', 'simple-taxonomy-refreshed' ); ?></span></h3>

							<div class="inside">
								<?php $own_count = ! SimpleTaxonomyRefreshed_Client::counts_by_post_status( $taxonomy['st_update_count_callback'] ); ?>
								<div id="count_tab_0" <?php echo ( $own_count ? '' : 'class="is-hidden"' ); ?>>
								<?php if ( $custom ) { ?>
									<p><?php esc_html_e( 'A function has been defined for calculating term counts. This function is therefore not available.', 'simple-taxonomy-refreshed' ); ?></p>
								<?php } else { ?>
									<div class="notice notice-warning inline"><p>
									<?php
									// translators: %s is the name of the taxonomy's own count function.
									echo esc_html( sprintf( __( 'This taxonomy has its own function for counting terms (%s). Counts made with the options below may not match the counts it would make.', 'simple-taxonomy-refreshed' ), $taxonomy['st_update_count_callback'] ) );
									?>
									</p></div>
									<input type="hidden" name="st_cb_override" value="0" />
									<p><label><input type="checkbox" id="st_cb_override" name="st_cb_override" value="1" <?php checked( 1, (int) $taxonomy['st_cb_override'] ); ?> />
									<?php esc_html_e( 'Use these options to count terms, instead of the taxonomy\'s own function', 'simple-taxonomy-refreshed' ); ?></label></p>
								<?php } ?>
								</div>
								<div id="count_tab_1" <?php echo ( $own_count && $custom ? 'class="is-hidden"' : '' ); ?>>
								<p id="cb_descr"><?php esc_html_e( 'Term counts are normally based on Published posts. This option provides some no-coding configuration.', 'simple-taxonomy-refreshed' ); ?></p>
								<table class="form-table" style="clear:none;">
									<tr>
										<th scope="row"><span id="cb_label"><?php esc_html_e( 'Count Options', 'simple-taxonomy-refreshed' ); ?></span></th>
										<td><div id="cb_type" role="radiogroup" aria-labelledby="cb_label" aria-describedby="cb_descr">
											<label><input type="radio" id="cb_std" name="st_cb_type" <?php checked( 0, $taxonomy['st_cb_type'], true ); ?> value="0" onclick="hideSel(event, 0)"><?php esc_html_e( 'Standard (Publish)', 'simple-taxonomy-refreshed' ); ?></label><br/>
											<label><input type="radio" id="cb_any" name="st_cb_type" <?php checked( 1, $taxonomy['st_cb_type'], true ); ?> value="1" onclick="hideSel(event, 1)"><?php esc_html_e( 'Any (Except Trash)', 'simple-taxonomy-refreshed' ); ?></label><br/>
											<label><input type="radio" id="cb_sel" name="st_cb_type" <?php checked( 2, $taxonomy['st_cb_type'], true ); ?> value="2" onclick="hideSel(event, 2)"><?php esc_html_e( 'Selection', 'simple-taxonomy-refreshed' ); ?></label><br/>
										</div></td>
									</tr>
								</table>
								<div id="count_sel_0" <?php echo ( 2 === (int) $taxonomy['st_cb_type'] ? 'class="is-hidden"' : '' ); ?>>
									<p><?php esc_html_e( 'Additional parameters not shown as they are not applicable.', 'simple-taxonomy-refreshed' ); ?></p>
								</div>
								<div id="count_sel_1" <?php echo ( 2 === (int) $taxonomy['st_cb_type'] ? '' : 'class="is-hidden"' ); ?>>
								<table class="form-table" style="clear:none;">
									<tr>
										<th scope="row"><span id="st_cb_status_label"><?php esc_html_e( 'Status Selection', 'simple-taxonomy-refreshed' ); ?></span></th>
										<td>
											<div role="group" aria-labelledby="st_cb_status_label" aria-describedby="post_status_sel">
											<?php
											// Use WordPress translations for statuses.
											// phpcs:disable WordPress.WP.I18n.MissingArgDomain
											self::option_check_status( 'st_cb_pub', (bool) $taxonomy['st_cb_pub'], __( 'Publish' ) );
											self::option_check_status( 'st_cb_fut', (bool) $taxonomy['st_cb_fut'], __( 'Future' ) );
											self::option_check_status( 'st_cb_dft', (bool) $taxonomy['st_cb_dft'], __( 'Draft' ) );
											self::option_check_status( 'st_cb_pnd', (bool) $taxonomy['st_cb_pnd'], __( 'Pending' ) );
											self::option_check_status( 'st_cb_prv', (bool) $taxonomy['st_cb_prv'], __( 'Private' ) );
											self::option_check_status( 'st_cb_tsh', (bool) $taxonomy['st_cb_tsh'], __( 'Trash' ) );
											// phpcs:enable WordPress.WP.I18n.MissingArgDomain
											?>
											</div>
											<span class="description" id="post_status_sel"><?php esc_html_e( 'Choose the set of Statuses to be included in Term counts.', 'simple-taxonomy-refreshed' ); ?></span>
										</td>
									</tr>
								</table>
								</div>
								</div>
							</div>
						</div>
					</div>

					<div id="countt" class="meta-box-sortabless is-hidden" role="tabpanel" aria-labelledby="tab-countt" tabindex="0">
						<div class="postbox">
							<h3 class="hndle"><span><?php esc_html_e( 'Term Control', 'simple-taxonomy-refreshed' ); ?></span></h3>

							<div class="inside">
								<p id="cc_descr"><?php esc_html_e( 'Term controls are to be applied on posts. This option provides some no-coding configuration.', 'simple-taxonomy-refreshed' ); ?></p>
								<p><?php esc_html_e( 'Note that the terms need to be displayed on the Admin screen to use this effectively. Current value: ', 'simple-taxonomy-refreshed' ); ?>
								<span id="show_ui_2"><?php echo esc_html( self::get_true_false( (int) $taxonomy['show_ui'] ) ); ?></span></p>
								<table class="form-table" style="clear:none;">
									<tr>
										<th scope="row"><span id="cc_label"><?php esc_html_e( 'Post status', 'simple-taxonomy-refreshed' ); ?></span></th>
										<td><div id="cc_type" role="radiogroup" aria-labelledby="cc_label" aria-describedby="cc_descr">
											<label><input type="radio" id="cc_off" name="st_cc_type" <?php checked( 0, $taxonomy['st_cc_type'], true ); ?> value="0" onclick="ccSel(event, 0)"><?php esc_html_e( 'No control applied', 'simple-taxonomy-refreshed' ); ?></label><br/>
											<label><input type="radio" id="cc_pub" name="st_cc_type" <?php checked( 1, $taxonomy['st_cc_type'], true ); ?> value="1" onclick="ccSel(event, 1)"><?php esc_html_e( 'Published only', 'simple-taxonomy-refreshed' ); ?></label><br/>
											<label><input type="radio" id="cc_any" name="st_cc_type" <?php checked( 2, $taxonomy['st_cc_type'], true ); ?> value="2" onclick="ccSel(event, 2)"><?php esc_html_e( 'Any (Except Trash)', 'simple-taxonomy-refreshed' ); ?></label><br/>
											</div>
											<span class="description"><?php esc_html_e( 'Choose  the statuses of posts to apply the control.', 'simple-taxonomy-refreshed' ); ?></span>
										</td>
									</tr>
								</table>
								<div id="control_tab_0" <?php echo ( empty( $taxonomy['st_cc_type'] ) ? '' : 'class="is-hidden"' ); ?>>
								<p><?php esc_html_e( 'Additional parameters not shown as they are not applicable.', 'simple-taxonomy-refreshed' ); ?></p>
								</div>
								<div id="control_tab_1" <?php echo ( empty( $taxonomy['st_cc_type'] ) ? 'class="is-hidden"' : '' ); ?>>
								<table class="form-table" style="clear:none;">
									<tr>
										<th scope="row"><span id="pt_cc"><?php esc_html_e( 'Post types', 'simple-taxonomy-refreshed' ); ?></span></th>
										<td><div role="group" aria-labelledby="pt_cc" aria-describedby="post_types_cc">
											<?php
											if ( true === $edit ) {
												$objects = $taxonomy['st_cc_types'];
											} else {
												$objects = array();
											}
											// External taxonomies types should only show defined post types.
											$i = 0;
											foreach ( self::get_object_types() as $type ) {
												if ( ! $custom && ! in_array( $type->name, (array) $taxonomy['objects'], true ) ) {
													continue;
												}
												$show = in_array( $type->name, (array) $objects, true );
												echo '<label class="inline">';
												echo '<input id="cclist' . esc_attr( $i ) . '" type="checkbox" ' . checked( true, $show, false );
												if ( ! in_array( $type->name, (array) $taxonomy['objects'], true ) ) {
													echo ' disabled';
												}
												echo ' name="st_cc_types[]" value="' . esc_attr( $type->name ) . '" />';
												echo esc_html( $type->label ) . '</label>' . "\n";
												++$i;
											}
											?>
											<span class="description" id="post_types_cc"><?php esc_html_e( 'Select the Post Types to which the controls should apply. If none are selected then all eligible ones will be.', 'simple-taxonomy-refreshed' ); ?></span>
										</td>
									</tr>
									<tr>
										<th scope="row"><span id="cch_label"><?php esc_html_e( 'How Control is applied', 'simple-taxonomy-refreshed' ); ?></span></th>
										<td><div id="cc_hard" role="radiogroup" aria-labelledby="cch_label" aria-describedby="cch_descr">
											<label><input type="radio" id="cc_pos" name="st_cc_hard" <?php checked( 0, $taxonomy['st_cc_hard'], true ); ?> value="0" onclick="cchSel(event, 0)"><?php esc_html_e( 'When user cannot change terms give notification message but allow changes (notification at start of edit)', 'simple-taxonomy-refreshed' ); ?></label><br/>
											<label><input type="radio" id="cc_sft" name="st_cc_hard" <?php checked( 1, $taxonomy['st_cc_hard'], true ); ?> value="1" onclick="cchSel(event, 1)"><?php esc_html_e( 'When the post is saved', 'simple-taxonomy-refreshed' ); ?></label><br/>
											<label><input type="radio" id="cc_hrd" name="st_cc_hard" <?php checked( 2, $taxonomy['st_cc_hard'], true ); ?> value="2" onclick="cchSel(event, 2)"><?php esc_html_e( 'As terms are changed and when the post is saved', 'simple-taxonomy-refreshed' ); ?></label><br/>
											</div><div id="cch_descr" class="description">
											<p><?php esc_html_e( 'Choose the control level to be applied.', 'simple-taxonomy-refreshed' ); ?></p>
											<p><?php esc_html_e( 'Notification option allows a user who can edit the post but cannot change the terms attached to make other updates.', 'simple-taxonomy-refreshed' ); ?></p>
											<p><?php esc_html_e( 'Other options will block the user from making updates if the number of terms are not within required limits.', 'simple-taxonomy-refreshed' ); ?></p>
											<p><?php esc_html_e( 'NOTE. The option to apply the control as terms are entered is a Work in Progress.', 'simple-taxonomy-refreshed' ); ?></p>
											<p><?php esc_html_e( 'Specifically issues may occur with Block Editor post types and their notifications.', 'simple-taxonomy-refreshed' ); ?></p></div>
										</td>
									</tr>
									<?php
									// A whole row (it used to be nested in another row's cell).
									self::option_yes_no(
										$taxonomy,
										'st_cc_umin',
										esc_html__( 'Use minimum number of terms', 'simple-taxonomy-refreshed' ),
										esc_html__( 'Is there to be a control on the minimum number of terms.', 'simple-taxonomy-refreshed' )
									);
									?>
									<tr>
										<th scope="row"><label for="st_cc_min"><?php esc_html_e( 'Minimum number of Terms', 'simple-taxonomy-refreshed' ); ?></label></th>
										<td>
										<input name="st_cc_min" type="number" id="st_cc_min" onchange="checkMinMax(event)" value="<?php echo esc_attr( $taxonomy['st_cc_min'] ); ?>" class="regular-number" min="0" aria-describedby="st_cc_min-description" />
										<span class="description" id="st_cc_min-description"><?php esc_html_e( 'Select the minimum number of terms that can be attached to a post.', 'simple-taxonomy-refreshed' ); ?></span>
										</td>
									</tr>
									<?php
									// A whole row (it used to be nested in another row's cell).
									self::option_yes_no(
										$taxonomy,
										'st_cc_umax',
										esc_html__( 'Use maximum number of terms', 'simple-taxonomy-refreshed' ),
										esc_html__( 'Is there to be a control on the maximum number of terms.', 'simple-taxonomy-refreshed' )
									);
									?>
									<tr>
										<th scope="row"><label for="st_cc_max"><?php esc_html_e( 'Maximum number of Terms', 'simple-taxonomy-refreshed' ); ?></label></th>
										<td>
										<input name="st_cc_max" type="number" id="st_cc_max" onchange="checkMinMax(event)" value="<?php echo esc_attr( $taxonomy['st_cc_max'] ); ?>" class="regular-number"  min="0" aria-describedby="st_cc_max-description" />
										<span class="description" id="st_cc_max-description"><?php esc_html_e( 'Select the maximum number of terms that can be attached to a post.', 'simple-taxonomy-refreshed' ); ?></span>
										</td>
									</tr>
								</table>
								</div>
							</div>
						</div>
					</div>
				</div>
			</div>

			<p class="submit" style="padding:0 0 1.5em;">
				<button type="submit" class="button-primary" name="submit" id="submit"
				<?php
				if ( false === $edit ) {
					echo ' aria-describedby="name-required" disabled';
				}
				echo '>' . esc_attr( $submit_val );
				?>
				</button>
			</p>
		</form>
		<script type="text/javascript">
			document.addEventListener('DOMContentLoaded', function(evt) {
				str_admin_init(evt);
				hideSel(evt, <?php echo esc_attr( $taxonomy['st_cb_type'] ); ?>)
				ccSel(evt, <?php echo esc_attr( $taxonomy['st_cc_type'] ); ?>)
				cchSel(evt, <?php echo esc_attr( $taxonomy['st_cc_hard'] ); ?>)
			});
		</script>
		<?php
	}

	/**
	 * Sanitise the settings of a taxonomy, as sent by the taxonomy form or read from a configuration file.
	 *
	 * Only the plugin's own fields (get_taxonomy_default_fields()) are kept. The display texts
	 * (before, separator, after) may hold HTML and are filtered as post content; other texts are
	 * plain text; lists (labels, capabilities, post types ...) are sanitised item by item.
	 *
	 * @since 4.0.0
	 *
	 * @param array  $source  settings (unslashed).
	 * @param string $missing for a field not in $source: 'empty' (store ''), 'default' (store its default) or 'skip' (leave it out).
	 * @return array
	 */
	public static function clean_taxonomy_fields( $source, $missing = 'empty' ) {
		$taxonomy = array();
		$fields   = SimpleTaxonomyRefreshed_Client::get_taxonomy_default_fields();
		if ( 'skip' === $missing ) {
			// An external taxonomy also has settings of its own.
			$fields += self::external_defaults();
		}
		foreach ( $fields as $field => $default_value ) {
			if ( ! array_key_exists( $field, $source ) ) {
				if ( 'skip' !== $missing ) {
					$taxonomy[ $field ] = ( 'default' === $missing ? $default_value : '' );
				}
				continue;
			}
			$value = $source[ $field ];
			if ( is_string( $value ) ) {
				if ( in_array( $field, array( 'st_before', 'st_sep', 'st_after' ), true ) ) {
					// can contain html.
					$taxonomy[ $field ] = wp_kses_post( $value );
				} else {
					$taxonomy[ $field ] = sanitize_text_field( trim( stripslashes( $value ) ) );
				}
			} elseif ( is_array( $value ) ) {
				$taxonomy[ $field ] = array();
				foreach ( $value as $k => $v ) {
					$taxonomy[ $field ][ sanitize_text_field( $k ) ] = sanitize_text_field( $v );
				}
			} else {
				$taxonomy[ $field ] = sanitize_text_field( $value );
			}
		}
		return $taxonomy;
	}

	/**
	 * Stop saving a taxonomy whose REST name clashes with a field of posts or another taxonomy.
	 *
	 * @since 4.0.0
	 *
	 * @param array $taxonomy taxonomy settings from the form.
	 * @return void
	 */
	private static function refuse_rest_base_conflict( $taxonomy ) {
		$conflict = self::rest_base_conflict( $taxonomy );
		if ( '' === $conflict ) {
			return;
		}
		wp_die(
			esc_html(
				sprintf(
					// translators: %s is the taxonomy's REST name (its REST Base, or its name).
					__( 'The taxonomy has not been saved. Its REST name "%s" is already used in the REST API data of posts (by WordPress, a plugin or another taxonomy), so the block editor could not set its terms. Enter a different REST Base on the REST tab, or use a different name.', 'simple-taxonomy-refreshed' ),
					$conflict
				)
			),
			'',
			array( 'back_link' => true )
		);
	}

	/**
	 * Check $_POST datas for add/merge taxonomy
	 *
	 * @return boolean
	 */
	private static function check_merge_taxonomy() {
		// phpcs:ignore  WordPress.Security.NonceVerification.Recommended
		if ( isset( $_POST['action'] ) && in_array( wp_unslash( $_POST['action'] ), array( 'add-taxonomy', 'merge-taxonomy', 'merge-external' ), true ) ) {

			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You cannot edit the Simple Taxonomy Refreshed options.', 'simple-taxonomy-refreshed' ) );
			}

			// phpcs:ignore  WordPress.Security.NonceVerification.Recommended
			$action = sanitize_text_field( wp_unslash( $_POST['action'] ) );
			// Clean values from _POST.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the nonce is checked below for each action; clean_taxonomy_fields() sanitises the fields.
			$taxonomy = self::clean_taxonomy_fields( wp_unslash( $_POST ), ( 'merge-external' === $action ? 'skip' : 'empty' ) );

			// Retrive st_ep_mask value. User cannot set the input value.
			$taxonomy['st_ep_mask'] = 0;
			// phpcs:ignore  WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput
			$post_field = ( array_key_exists( 'st_ep_mask_s', $_POST ) ? wp_unslash( $_POST['st_ep_mask_s'] ) : array() );
			foreach ( $post_field as $k => $_v ) {
				$taxonomy['st_ep_mask'] = $taxonomy['st_ep_mask'] + $_v;
			}

			if ( 'merge-taxonomy' === $action && empty( $taxonomy['name'] ) ) {
				wp_die( esc_html__( 'You are trying to edit a taxonomy without name. Impossible !', 'simple-taxonomy-refreshed' ) );
			}

			if ( ! empty( $taxonomy['name'] ) ) { // Label exist ?
				// Clean sanitize value.
				$taxonomy['name'] = sanitize_title( $taxonomy['name'] );

				// Users who may not change callbacks keep the stored values, whatever was posted.
				$stored_options = get_option( OPTION_STAXO );
				$stored_group   = ( 'merge-external' === $action ? 'externals' : 'taxonomies' );
				$stored         = ( isset( $stored_options[ $stored_group ][ $taxonomy['name'] ] ) ? (array) $stored_options[ $stored_group ][ $taxonomy['name'] ] : array() );
				if ( 'add-taxonomy' === $action ) {
					$stored = array();
				}
				$taxonomy = self::protect_callback_fields( $taxonomy, $stored, $taxonomy['name'] );

				// Allow plugin to filter data...
				/**
				 *
				 * Filter to modify the taxonomy option data structure.
				 *
				 * This is just before it is written to the options data table.
				 *
				 * @param array $taxonomy Taxonomy data structure
				 */
				$taxonomy = apply_filters( 'staxo_check_merge', $taxonomy );

				// N.B. add_taxonomy and update_taxonomy functions do not return, so put any terminating logic in them.
				if ( 'add-taxonomy' === $action ) {
					check_admin_referer( 'staxo_add_taxo' );
					if ( taxonomy_exists( $taxonomy['name'] ) ) { // Default Taxo already exist ?
						wp_die( esc_html__( 'You are trying to add a taxonomy with a name already used by another taxonomy.', 'simple-taxonomy-refreshed' ) );
					}
					self::refuse_rest_base_conflict( $taxonomy );
					self::add_taxonomy( $taxonomy );
				} elseif ( 'merge-taxonomy' === $action ) {
					check_admin_referer( 'staxo_edit_taxo' );
					self::refuse_rest_base_conflict( $taxonomy );
					self::update_taxonomy( $taxonomy );
				} else {
					check_admin_referer( 'staxo_edit_taxo' );
					self::update_external( $taxonomy );
				}

				// Won't actually get here.
				return true;
			} else {
				add_settings_error( 'simple-taxonomy-refreshed', 'settings_updated', __( 'Impossible to add your taxonomy... You must enter a taxonomy name.', 'simple-taxonomy-refreshed' ), 'error' );
			}
		}

		return false;
	}

	/**
	 * Allow to export registration CPT with PHP
	 *
	 * @since 1.0.0
	 */
	private static function check_export_taxonomy() {

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['action'] ) && isset( $_GET['taxonomy_name'] ) && 'export_php' === sanitize_text_field( wp_unslash( $_GET['action'] ) ) ) {
			// Get proper taxo name.
			$taxonomy_name = sanitize_text_field( wp_unslash( $_GET['taxonomy_name'] ) );
			$taxo_name     = stripslashes( $taxonomy_name );

			// check nonce.
			check_admin_referer( 'staxo_export_php-' . $taxonomy_name );
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have the necessary permissions.', 'simple-taxonomy-refreshed' ), '', array( 'response' => 403 ) );
			}

			// Get taxo data.
			$current_options = get_option( OPTION_STAXO );
			if ( ! isset( $current_options['taxonomies'][ $taxo_name ] ) ) { // Taxo not exist ?
				wp_die( esc_html__( "You are trying to output a taxonomy that doesn't exist...", 'simple-taxonomy-refreshed' ) );
				return false;
			}

			$output = self::build_php_export( $current_options['taxonomies'][ $taxo_name ] );

			// No cache.
			header( 'Expires: ' . gmdate( 'D, d M Y H:i:s', time() + ( 24 * 60 * 60 ) ) . ' GMT' );
			header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s' ) . ' GMT' );
			header( 'Cache-Control: no-store, no-cache, must-revalidate' );
			header( 'Cache-Control: post-check=0, pre-check=0', false );
			header( 'Pragma: no-cache' );

			// Force download.
			header( 'Content-Disposition: attachment; filename=' . $taxo_name . '.php' );
			header( 'Content-Type: application/force-download' );
			header( 'Content-Type: application/octet-stream' );
			header( 'Content-Type: application/download' );
			header( 'Content-Description: File Transfer' );
			flush(); // this doesn't really matter.

			// phpcs:ignore WordPress.Security.EscapeOutput
			die( $output . "\n" );
		}

		return false;
	}

	/**
	 * Build the PHP code that registers a taxonomy, for "Export PHP".
	 *
	 * Values that end up in comments are made safe so they cannot end the comment
	 * and become code; the taxonomy name is exported as a PHP string literal.
	 *
	 * @since 4.0.0
	 *
	 * @param array $taxo_data taxonomy settings as stored by this plugin.
	 * @return string PHP code.
	 */
	public static function build_php_export( $taxo_data ) {
		// Function name suffix: letters, digits and underscores only.
		$func_name = preg_replace( '/[^a-z0-9_]/', '_', strtolower( (string) $taxo_data['name'] ) );

		// Get proper args.
		$args = SimpleTaxonomyRefreshed_Client::prepare_args( $taxo_data );

		// Get args to code.
		if ( is_array( $taxo_data['objects'] ) && ! empty( $taxo_data['objects'] ) ) {
			// phpcs:ignore
			$taxo_cpt = var_export( $taxo_data['objects'], true );
		} else {
			$taxo_cpt = 'null';
		}
		// phpcs:ignore
		$code = $taxo_cpt . ",\n  " . var_export( $args, true ) . ' );';

		$output = implode(
			"\n",
			array(
				'<?php',
				'/*',
				'Plugin Name: XXX - %TAXO_LABEL%',
				'Version: x.y.z',
				'Plugin URI: http://www.example.com',
				'Description: XXX - Taxonomy %TAXO_LABEL%',
				'Author: XXX - Simple Taxonomy Refreshed Generator',
				'Author URI: http://www.example.com',
				'',
				'----',
				'',
				'Copyright %TAXO_YEAR% - XXX-Author',
				'',
				'This program is free software; you can redistribute it and/or modify',
				'it under the terms of the GNU General Public License as published by',
				'the Free Software Foundation; either version 3 of the License, or',
				'(at your option) any later version.',
				'',
				'This program is distributed in the hope that it will be useful,',
				'but WITHOUT ANY WARRANTY; without even the implied warranty of',
				'MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the',
				'GNU General Public License for more details.',
				'',
				'You should have received a copy of the GNU General Public License',
				'along with this program; if not, write to the Free Software',
				'Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA',
				'*/',
				'',
				"add_action( 'init', 'register_staxo_%TAXO_NAME%', 10 );",
				'',
				'function register_staxo_%TAXO_NAME%() {',
				'register_taxonomy( ' . var_export( (string) $taxo_data['name'], true ) . ', ', // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
				'  %TAXO_CODE%',
				'}',
			)
		);

		// Replace marker by variables ($code has line feeds).
		$output = str_replace( '%TAXO_YEAR%', gmdate( 'Y' ), $output );
		$output = str_replace( '%TAXO_LABEL%', self::export_comment_line( $args['labels']['name'] ), $output );
		$output = str_replace( '%TAXO_NAME%', $func_name, $output );
		$output = str_replace( '%TAXO_CODE%', $code, $output );

		// Set display as comment as not in parameters.
		if ( ! array_key_exists( 'st_before', $taxo_data ) ) {
			$taxo_data['st_before'] = '';
		}
		if ( ! array_key_exists( 'st_sep', $taxo_data ) ) {
			$taxo_data['st_sep'] = ', ';
		}
		if ( ! array_key_exists( 'st_after', $taxo_data ) ) {
			$taxo_data['st_after'] = '';
		}
		$display  = "\n" . '// ' . esc_html__( 'Display Terms with Posts', 'simple-taxonomy-refreshed' ) . ': ';
		$display .= self::export_comment_line( 'both' === $taxo_data['auto'] ? 'content, excerpt' : $taxo_data['auto'] );
		$display .= "\n" . '// ' . esc_html__( 'Display Terms Before text', 'simple-taxonomy-refreshed' ) . ': ' . self::export_comment_line( $taxo_data['st_before'] );
		$display .= "\n" . '// ' . esc_html__( 'Display Terms Separator', 'simple-taxonomy-refreshed' ) . ': ' . self::export_comment_line( $taxo_data['st_sep'] );
		$display .= "\n" . '// ' . esc_html__( 'Display Terms After text', 'simple-taxonomy-refreshed' ) . ': ' . self::export_comment_line( $taxo_data['st_after'] );
		$display .= "\n" . '// ' . esc_html__( 'Show Terms in Feeds', 'simple-taxonomy-refreshed' ) . ': ' . self::export_comment_line( isset( $taxo_data['st_feed'] ) ? $taxo_data['st_feed'] : '' );

		$output .= $display . "\n";

		if ( array_key_exists( 'st_adm_types', $taxo_data ) && ! empty( $taxo_data['st_adm_types'] ) ) {
			// output admin filter parameters.
			$display = "\n" . '/**' . esc_html__( 'Admin List screens for these post type(s) will have a filter list dropdown:', 'simple-taxonomy-refreshed' );
			foreach ( $taxo_data['st_adm_types'] as $post_type ) {
				$display .= "\n  " . $post_type;
			}
			$display .= "\n" . esc_html__( 'with wp_dropdown_categories parameters:', 'simple-taxonomy-refreshed' );

			// phpcs:ignore
			$taxo_filter = SimpleTaxonomyRefreshed_Client::prepare_filter_args( $taxo_data );
			// modify selected back to text version; not value.
			$taxo_filter['selected'] = 'filter_input( INPUT_GET, \'' . $taxo_data['query_var'] . '\', FILTER_SANITIZE_STRING )';
			// phpcs:ignore
			$exp = var_export( $taxo_filter, true );
			$exp = str_replace( "'filter_input", 'filter_input', $exp );
			$exp = str_replace( "_STRING )'", '_STRING )', $exp );

			$output .= "\n" . self::export_comment_block( $display . "\n" . $exp ) . "\n" . '**/' . "\n";
		}

		if ( array_key_exists( 'st_cb_type', $taxo_data ) && ! empty( $taxo_data['st_cb_type'] ) ) {
			$display = "\n" . '/**' . esc_html__( 'Term count callback modified.', 'simple-taxonomy-refreshed' ) . "\n";
			if ( ! empty( $args['update_count_callback'] ) ) {
				$display .= esc_html__( 'N.B. Callback parameter update_count_callback set, so will be ineffective', 'simple-taxonomy-refreshed' ) . "\n";
			}
			$display .= esc_html__( 'Applies to posts with status: ', 'simple-taxonomy-refreshed' );
			if ( 1 === (int) $taxo_data['st_cb_type'] ) {
				$display .= esc_html__( 'All except trash', 'simple-taxonomy-refreshed' );
			} else {
				$display .= ( true === (bool) $taxo_data['st_cb_pub'] ? "\n " . esc_html__( 'Published', 'simple-taxonomy-refreshed' ) : '' );
				$display .= ( true === (bool) $taxo_data['st_cb_fut'] ? "\n " . esc_html__( 'Future', 'simple-taxonomy-refreshed' ) : '' );
				$display .= ( true === (bool) $taxo_data['st_cb_dft'] ? "\n " . esc_html__( 'Default', 'simple-taxonomy-refreshed' ) : '' );
				$display .= ( true === (bool) $taxo_data['st_cb_pnd'] ? "\n " . esc_html__( 'Pending', 'simple-taxonomy-refreshed' ) : '' );
				$display .= ( true === (bool) $taxo_data['st_cb_prv'] ? "\n " . esc_html__( 'Private', 'simple-taxonomy-refreshed' ) : '' );
				$display .= ( true === (bool) $taxo_data['st_cb_tsh'] ? "\n " . esc_html__( 'Trash', 'simple-taxonomy-refreshed' ) : '' );
			}
			$output .= self::export_comment_block( $display ) . "\n" . '**/' . "\n";
		}

		if ( array_key_exists( 'st_cc_type', $taxo_data ) && ! empty( $taxo_data['st_cc_type'] ) ) {
			$display = "\n" . '/**' . esc_html__( 'Terms control parameters set.', 'simple-taxonomy-refreshed' ) . "\n";
			// output all post types parameters.
			if ( ! array_key_exists( 'st_cc_types', $taxo_data ) || empty( $taxo_data['st_cc_types'] ) ) {
				$display .= esc_html__( 'Applies to all valid post type(s)', 'simple-taxonomy-refreshed' );
			} else {
				$display .= esc_html__( 'Applies to these post type(s)', 'simple-taxonomy-refreshed' );
				foreach ( $taxo_data['st_cc_types'] as $post_type ) {
					$display .= "\n  " . $post_type;
				}
			}
			$display .= "\n" . esc_html__( 'Applies to posts with status:', 'simple-taxonomy-refreshed' );
			if ( 1 === (int) $taxo_data['st_cc_type'] ) {
				$display .= '  ' . esc_html__( 'Published and Future only', 'simple-taxonomy-refreshed' );
			} else {
				$display .= '  ' . esc_html__( 'All statuses except Trash.', 'simple-taxonomy-refreshed' );
			}

			if ( 0 === (int) $taxo_data['st_cc_hard'] ) {
				$hard = esc_html__( 'Notifications only if outside bounds will be given and user cannot change terms.', 'simple-taxonomy-refreshed' );
			} elseif ( 1 === (int) $taxo_data['st_cc_hard'] ) {
				$hard = esc_html__( 'Hard tests. I.e. Controls will apply during Form Editing and on saving.', 'simple-taxonomy-refreshed' );
			} else {
				$hard = esc_html__( 'Soft tests. I.e. Controls will apply on saving.', 'simple-taxonomy-refreshed' );
			}

			if ( true === (bool) $taxo_data['st_cc_umin'] ) {
				// translators: %d is the minimum number of terms.
				$min = esc_html( sprintf( __( 'Minimum number of terms set to %d.', 'simple-taxonomy-refreshed' ), $taxo_data['st_cc_min'] ) );
			} else {
				$min = esc_html__( 'No minimum number of terms.', 'simple-taxonomy-refreshed' );
			}

			if ( true === (bool) $taxo_data['st_cc_umax'] ) {
				// translators: %d is the minimum number of terms.
				$max = esc_html( sprintf( __( 'Maximum number of terms set to %d.', 'simple-taxonomy-refreshed' ), $taxo_data['st_cc_max'] ) );
			} else {
				$max = esc_html__( 'No maximum number of terms.', 'simple-taxonomy-refreshed' );
			}

			$output .= self::export_comment_block( $display . "\n\n" . $hard . "\n\n" . $min . "\n" . $max ) . "\n" . '**/' . "\n";
		}

		return $output;
	}

	/**
	 * Make a value safe for a single-line (//) comment in exported PHP.
	 *
	 * @since 4.0.0
	 *
	 * @param mixed $text value.
	 * @return string
	 */
	private static function export_comment_line( $text ) {
		return str_replace( array( "\r", "\n", '*/' ), array( ' ', ' ', '*\/' ), (string) $text );
	}

	/**
	 * Make text safe inside a block (/* ... * /) comment in exported PHP.
	 *
	 * @since 4.0.0
	 *
	 * @param string $text text.
	 * @return string
	 */
	private static function export_comment_block( $text ) {
		return str_replace( '*/', '*\/', (string) $text );
	}

	/**
	 * Check $_GET datas for delete a taxonomy
	 *
	 * @since 1.0.0
	 *
	 * @return boolean
	 */
	private static function check_delete_taxonomy() {
		// phpcs:ignore  WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['action'] ) && isset( $_GET['taxonomy_name'] ) && 'delete' === sanitize_text_field( wp_unslash( $_GET['action'] ) ) ) {
			$taxonomy_name = sanitize_text_field( wp_unslash( $_GET['taxonomy_name'] ) );

			check_admin_referer( 'staxo_delete_' . $taxonomy_name );
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have the necessary permissions.', 'simple-taxonomy-refreshed' ), '', array( 'response' => 403 ) );
			}

			$taxonomy         = array();
			$taxonomy['name'] = stripslashes( $taxonomy_name );
			self::delete_taxonomy( $taxonomy, false );

			// Flush rewriting rules !
			flush_rewrite_rules( false );

			return true;
		} elseif ( isset( $_GET['action'] ) && isset( $_GET['taxonomy_name'] ) && 'flush-delete' === sanitize_text_field( wp_unslash( $_GET['action'] ) ) ) {
			$taxonomy_name = sanitize_text_field( wp_unslash( $_GET['taxonomy_name'] ) );
			check_admin_referer( 'staxo_flush_delete-' . $taxonomy_name );
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have the necessary permissions.', 'simple-taxonomy-refreshed' ), '', array( 'response' => 403 ) );
			}

			$taxonomy         = array();
			$taxonomy['name'] = stripslashes( $taxonomy_name );
			self::delete_taxonomy( $taxonomy, true );

			return true;
		}

		return false;
	}

	/**
	 * Add taxonomy in options
	 *
	 * @since 1.0.0
	 *
	 * @param array $taxonomy  taxonomy name.
	 * @return void
	 */
	private static function add_taxonomy( $taxonomy ) {
		$current_options = get_option( OPTION_STAXO );
		$staxo           = $taxonomy['name'];

		// No settings saved yet (first taxonomy on the site).
		if ( ! is_array( $current_options ) ) {
			$current_options = array();
		}

		if ( isset( $current_options['taxonomies'][ $staxo ] ) ) { // User taxo already exist ?
			wp_die( esc_html__( 'You are trying to add a taxonomy with a name already used by an another taxonomy.', 'simple-taxonomy-refreshed' ) );
		}
		// Before saving, remove taxonomy labels that are default.
		global $strc;
		foreach ( $taxonomy['labels'] as $key => $label ) {
			if ( array_key_exists( $key, $strc::$wp_decoded_labels[0] ) && $strc::$wp_decoded_labels[0][ $key ] === $label ) {
				unset( $taxonomy['labels'][ $key ] );
			} elseif ( array_key_exists( $key, $strc::$wp_decoded_labels[1] ) && $strc::$wp_decoded_labels[1][ $key ] === $label ) {
				unset( $taxonomy['labels'][ $key ] );
			}
		}

		$current_options['taxonomies'][ $staxo ] = $taxonomy;

		update_option( OPTION_STAXO, $current_options, true );

		// Force cache refresh.
		wp_cache_delete( 'staxo_own_taxos', '' );
		wp_cache_delete( 'staxo_orderings' );
		wp_cache_delete( 'staxo_terms' );

		global $strc;
		$cntl_post_types = $strc::refresh_term_cntl_cache();

		if ( (bool) $taxonomy['rewrite'] ) {
			// Unfortunately we cannot register the new taxonomy and refresh rules here, so create transient data.
			set_transient( 'simple_taxonomy_refreshed_rewrite', true, 0 );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::ADMIN_SLUG ) . '&message=added&staxo=' . $staxo );
		exit();
	}

	/**
	 * Update taxonomy in options.
	 *
	 * @since 1.0.0
	 *
	 * @param array $taxonomy  taxonomy name.
	 * @return void
	 */
	private static function update_taxonomy( $taxonomy ) {
		$current_options = get_option( OPTION_STAXO );
		$staxo           = $taxonomy['name'];

		if ( ! isset( $current_options['taxonomies'][ $staxo ] ) ) { // Taxo not exist ?
			wp_die( esc_html__( 'You are trying to edit a taxonomy with a name different as original. Use the Rename Slug function for this.', 'simple-taxonomy-refreshed' ) );
		}

		// Is there a change of rewrite rules involved in this update?
		$old_tax = $current_options['taxonomies'][ $staxo ];
		if ( (bool) $old_tax['rewrite'] ) {
			// this plugin has a specific element, old one uses query_var.
			$old_slug = ( array_key_exists( 'st_slug', $old_tax ) ? $old_tax['st_slug'] : $old_tax['query_var'] );
		} else {
			$old_slug = '!impossible!';
		}
		if ( (bool) $taxonomy['rewrite'] ) {
			$new_slug = ( empty( $taxonomy['st_slug'] ) ? $staxo : $taxonomy['st_slug'] );
		} else {
			$new_slug = '!impossible!';
		}

		// Before saving, remove taxonomy labels that are default.
		global $strc;
		foreach ( $taxonomy['labels'] as $key => $label ) {
			if ( array_key_exists( $key, $strc::$wp_decoded_labels[0] ) && $strc::$wp_decoded_labels[0][ $key ] === $label ) {
				unset( $taxonomy['labels'][ $key ] );
			} elseif ( array_key_exists( $key, $strc::$wp_decoded_labels[1] ) && $strc::$wp_decoded_labels[1][ $key ] === $label ) {
				unset( $taxonomy['labels'][ $key ] );
			}
		}

		// remove some possible inconsistencies.
		if ( 2 !== (int) $taxonomy['st_cb_type'] ) {
			$taxonomy['st_cb_pub'] = 0;
			$taxonomy['st_cb_fut'] = 0;
			$taxonomy['st_cb_dft'] = 0;
			$taxonomy['st_cb_pnd'] = 0;
			$taxonomy['st_cb_prv'] = 0;
			$taxonomy['st_cb_tsh'] = 0;
		}

		$current_options['taxonomies'][ $staxo ] = $taxonomy;

		update_option( OPTION_STAXO, $current_options, true );

		// Force cache refresh.
		wp_cache_delete( 'staxo_own_taxos', '' );
		wp_cache_delete( 'staxo_orderings' );
		wp_cache_delete( 'staxo_terms' );

		global $strc;
		$cntl_post_types = $strc::refresh_term_cntl_cache();

		// Clear cache if there.
		delete_transient( 'staxo_sel_' . $staxo );

		// Redirect the old addresses of the term pages, if they have changed.
		if ( '!impossible!' !== $new_slug ) {
			SimpleTaxonomyRefreshed_Redirects::add_base( $old_tax, $taxonomy );
		}

		if ( $new_slug !== $old_slug ) {
			// Change in rewrite rules - Flush !
			// Ensure taxonomy entries updated before any flush.
			unregister_taxonomy( $staxo );
			if ( '!impossible!' !== $old_slug ) {
				// remove old slug from rewrite rules.
				flush_rewrite_rules( false );
			}
			if ( '!impossible!' !== $new_slug ) {
				// Unfortunately we cannot register the new taxonomy and refresh rules here, so create transient data.
				set_transient( 'simple_taxonomy_refreshed_rewrite', true, 0 );
			}
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::ADMIN_SLUG ) . '&message=updated&staxo=' . $staxo );
		exit();
	}

	/**
	 * Update external taxonomy in options.
	 *
	 * @since 2.0.0
	 *
	 * @param array $taxonomy  taxonomy parameters.
	 * @return void
	 */
	private static function update_external( $taxonomy ) {
		$current_options = get_option( OPTION_STAXO );
		$staxo           = $taxonomy['name'];

		// No settings saved yet.
		if ( ! is_array( $current_options ) ) {
			$current_options = array();
		}

		// Remove added detail from external taxonomy definition.
		unset( $taxonomy['labels'] );
		unset( $taxonomy['objects'] );
		unset( $taxonomy['st_ep_mask'] );
		unset( $taxonomy['st_update_count_callback'] );

		// Fields the form did not send (unticked boxes, disabled fields) take their defaults.
		$taxonomy = array_merge( self::external_defaults(), $taxonomy );

		// Statuses only apply to a selection.
		if ( 2 !== (int) $taxonomy['st_cb_type'] ) {
			foreach ( array( 'st_cb_pub', 'st_cb_fut', 'st_cb_dft', 'st_cb_pnd', 'st_cb_prv', 'st_cb_tsh' ) as $status ) {
				$taxonomy[ $status ] = 0;
			}
		}

		$current_options['externals'][ $staxo ] = $taxonomy;

		update_option( OPTION_STAXO, $current_options, true );

		// The control cache below reads the taxonomy's post types, so change them now.
		SimpleTaxonomyRefreshed_Client::attach_externals( $current_options );

		// Force cache refresh.
		wp_cache_delete( 'staxo_own_taxos', '' );
		wp_cache_delete( 'staxo_orderings' );
		wp_cache_delete( 'staxo_terms' );

		global $strc;
		$cntl_post_types = $strc::refresh_term_cntl_cache();

		// Clear cache if there.
		delete_transient( 'staxo_sel_' . $staxo );

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::ADMIN_SLUG ) . '&message=updated&staxo=' . $staxo );
		exit();
	}

	/**
	 * Delete a taxonomy, and optionally flush contents.
	 *
	 * @since 1.0.0
	 *
	 * @param array   $taxonomy        taxonomy name.
	 * @param boolean $flush_relations whether to delete the object relations/terms.
	 * @return void
	 */
	private static function delete_taxonomy( $taxonomy, $flush_relations = false ) {
		$current_options = get_option( OPTION_STAXO );
		$staxo           = $taxonomy['name'];

		if ( isset( $current_options['taxonomies'][ $staxo ] ) ) {
			// custom taxonomy.
			unset( $current_options['taxonomies'][ $staxo ] ); // Delete from options.

			$opt = 'deleted';
			if ( true === $flush_relations ) {
				// Delete object relations/terms.
				self::delete_objects_taxonomy( $staxo );
				$opt = 'flush-deleted';
			}

			// Flush rewriting rules !
			flush_rewrite_rules( false );

			// remove from any orderings.
			if ( isset( $current_options['list_order'] ) && is_array( $current_options['list_order'] ) ) {
				$lists = $current_options['list_order'];
				foreach ( $lists as $pt => $list ) {
					// remove the taxonomy if found (lists hold taxonomy names as values).
					$list = array_values( array_diff( (array) $list, array( $staxo ) ) );
					// is a list still needed.
					if ( count( $list ) < 2 ) {
						unset( $lists[ $pt ] );
					} else {
						$lists[ $pt ] = $list;
					}
				}
				if ( empty( $lists ) ) {
					unset( $current_options['list_order'] );
					$lists = null;
				}
				if ( null !== $lists ) {
					$current_options['list_order'] = $lists;
				}
			}
		} elseif ( isset( $current_options['externals'][ $staxo ] ) ) {
			// external taxonomy.
			$opt = 'ext_deleted';
			unset( $current_options['externals'][ $staxo ] ); // Delete from options.
		} else {
			// Taxo not exist ?
			wp_die( esc_html__( 'You are trying to delete a taxonomy that does not exist.', 'simple-taxonomy-refreshed' ) );
			exit();
		}

		update_option( OPTION_STAXO, $current_options, true );

		// Force cache refresh.
		wp_cache_delete( 'staxo_own_taxos', '' );
		wp_cache_delete( 'staxo_orderings' );
		wp_cache_delete( 'staxo_terms' );

		global $strc;
		$cntl_post_types = $strc::refresh_term_cntl_cache();

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::ADMIN_SLUG ) . '&message=' . $opt . '&staxo=' . $staxo );
		exit();
	}

	/**
	 * Delete all relationship between objects and terms for a specific taxonomy.
	 *
	 * @since 1.0.0
	 *
	 * @param string $taxo_name taxonomy name.
	 * @return boolean
	 */
	private static function delete_objects_taxonomy( $taxo_name = '' ) {
		if ( empty( $taxo_name ) ) {
			return false;
		}

		$terms = get_terms(
			array(
				'taxonomy'   => $taxo_name,
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		if ( false === $terms || is_wp_error( $terms ) ) {
			return false;
		}

		foreach ( (array) $terms as $term ) {
			wp_delete_term( $term, $taxo_name );
		}

		return true;
	}

	/**
	 * Check if an existing post has too few or too many taxonomy entries.
	 *
	 * Also possibly inject change to checkbox to radio.
	 *
	 * @since 1.2.0
	 */
	public static function check_posts_outside_limits() {
		global $post, $current_screen;

		// make sure that we're looking at a post.
		if ( isset( $post->ID ) && 'post' === $current_screen->base ) {
			self::check_posts_outside_limits_post();
			return;
		}

		// process edit list screen (may or may not be a specific post).
		if ( 'edit' === $current_screen->base ) {
			self::check_posts_outside_limits_edit();
			return;
		}
	}

	/**
	 * Check the edit screen for too few or too many taxonomy entries.
	 *
	 * Also possibly inject change to checkbox to radio.
	 *
	 * @since 3.4.0
	 */
	private static function check_posts_outside_limits_edit() {
		global $post, $current_screen;

		// get the post type.
		$post_type = $current_screen->post_type;

		// find out which checks are needed. Note no specific post available here.
		global $strc;
		$cntl_post_types = $strc::refresh_term_cntl_cache( false );
		if ( isset( $cntl_post_types[ $post_type ] ) ) {
			// there are controls for this post_type.
			foreach ( $cntl_post_types[ $post_type ] as $tax => $cntl ) {
				// get user capabilities.
				$tax_obj     = get_taxonomy( $tax );
				$user_manage = current_user_can( $tax_obj->cap->manage_terms );
				$user_change = current_user_can( $tax_obj->cap->assign_terms );

				// is it available on quick edit.
				if ( ! $tax_obj->show_in_quick_edit ) {
					continue;
				}

				// get the terms and count them.
				$label = $tax_obj->labels->name;

				// get min/max flags.
				$vmn = (bool) $cntl['st_cc_umin'];
				$min = ( $vmn ? (int) $cntl['st_cc_min'] : null );
				$vmx = (bool) $cntl['st_cc_umax'];
				$max = ( $vmx ? (int) $cntl['st_cc_max'] : null );

				// error on which post statuses.
				$pstat = (int) $cntl['st_cc_type'];

				// should we change checkbox to a radio button.
				if ( (bool) $tax_obj->hierarchical && 1 === $max ) {
					$min_r = ( is_null( $min ) ? 0 : $min );
					self::script_radio_edit( $tax, $label, $pstat, $min_r, (bool) $tax_obj->hierarchical, $cntl['no_term'] );
					// if set to radio then next test not needed.
					continue;
				}

				// should hard limits apply.
				if ( 2 === (int) $cntl['st_cc_hard'] && $user_change ) {
					self::hard_term_limits_edit( $tax, $label, $pstat, $min, $max, (bool) $tax_obj->hierarchical, $cntl['no_term'] );
				}
			}
		}
	}

	/**
	 * Check if an existing post has too few or too many taxonomy entries.
	 *
	 * Also possibly inject change to checkbox to radio.
	 *
	 * @since 3.4.0
	 */
	private static function check_posts_outside_limits_post() {
		global $post, $current_screen;

		// get the post type.
		$post_type = $post->post_type;

		// set control for (current) statuses.
		if ( in_array( $post->post_status, array( 'new', 'auto-draft', 'trash' ), true ) ) {
			$status = 0;
		} elseif ( in_array( $post->post_status, array( 'publish', 'future' ), true ) ) {
			$status = 1;
		} else {
			$status = 2;
		}

		// find out which checks are needed.
		global $strc;
		$cntl_post_types = $strc::refresh_term_cntl_cache( false );
		if ( isset( $cntl_post_types[ $post_type ] ) ) {
			// there are controls for this post_type.
			foreach ( $cntl_post_types[ $post_type ] as $tax => $cntl ) {
				// get user capabilities.
				$tax_obj     = get_taxonomy( $tax );
				$user_manage = current_user_can( $tax_obj->cap->manage_terms );
				$user_change = current_user_can( $tax_obj->cap->assign_terms );

				// determine type of error to report going into process.
				$stat = (int) $cntl['st_cc_type'];
				if ( ( 2 === $stat && $status > 0 ) || ( 1 === $stat && 1 === $status ) ) {
					$err_msg = 'error';
				} else {
					$err_msg = 'warning';
				}

				// get the terms and count them.
				$label = $tax_obj->labels->name;
				$terms = get_the_terms( $post->ID, $tax );
				if ( false === $terms ) {
					$num_terms = 0;
				} elseif ( $terms instanceof WP_Error ) {
					$num_terms = 0;
				} else {
					$num_terms = count( $terms );
				}
				// set min/max flags.
				$vmn = (bool) $cntl['st_cc_umin'];
				$min = ( $vmn ? (int) $cntl['st_cc_min'] : null );
				$vmx = (bool) $cntl['st_cc_umax'];
				$max = ( $vmx ? (int) $cntl['st_cc_max'] : null );

				// Put out saving error message as current may be erroneous.
				// Notification only (control level 0): only for users who cannot change the terms.
				if ( $status > 0 && ( 0 < (int) $cntl['st_cc_hard'] || ! $user_change ) ) {
					$err_notice = false;
					// check minimum if test is needed.
					if ( $vmn && $num_terms < $min ) {
						if ( 'add' === $current_screen->action ) {
							// New document.
							$err = $err_msg;
							// translators: %1$s is the taxonomy label name; %2$d is the required minimum number of terms.
							$text_1 = sprintf( __( 'The number of terms for taxonomy (%1$s) needs to be at least %2$d.', 'simple-taxonomy-refreshed' ), $label, $min );
							$text_3 = '';
							if ( $user_change ) {
								$text_2 = __( 'Please review and add additional terms.', 'simple-taxonomy-refreshed' );
							} else {
								$err    = 'warning';
								$text_2 = __( 'For information as you cannot add them.', 'simple-taxonomy-refreshed' );
								if ( $cntl['st_cc_hard'] > 0 ) {
									$text_3 = __( 'N.B. You will not be able to save any changes!', 'simple-taxonomy-refreshed' );
								}
							}
						} else {
							$err = $err_msg;
							// translators: %1$s is the taxonomy label name; %2$d is the required minimum number of terms.
							$text_1 = sprintf( __( 'The number of terms for taxonomy (%1$s) is less than the required minimum number %2$d.', 'simple-taxonomy-refreshed' ), $label, $min );
							$text_3 = '';
							if ( $user_change ) {
								$text_2 = __( 'Please review and add additional terms before trying to save.', 'simple-taxonomy-refreshed' );
							} else {
								$err    = 'warning';
								$text_2 = __( 'For information as you cannot add them.', 'simple-taxonomy-refreshed' );
								if ( $cntl['st_cc_hard'] > 0 ) {
									$text_3 = __( 'N.B. You will not be able to save any changes!', 'simple-taxonomy-refreshed' );
								}
							}
						}
						if ( self::is_block_editor() ) {
							// Show in rest needed and hard error will put out message later.
							if ( $cntl['show_in_rest'] && $cntl['st_cc_hard'] < 2 ) {
								// Message and ids are JSON-encoded so quotes in labels or translations cannot break the script.
								// Added to the client script, which is printed in the footer: this runs after the
								// head scripts (such as staxo_placeholder) have been printed.
								self::enqueue_client_libs();
								wp_add_inline_script( 'staxo_client', self::notice_script( $err, $text_1 . '  ' . $text_2 . '  ' . $text_3, $tax ) );
							}
						} else {
							$err_notice = true;
							?>
							<div aria-hidden="true"><p>&nbsp;</p></div>
							<div class="notice notice-<?php echo esc_html( $err ); ?>" id="err-<?php echo esc_html( $tax ); ?>" tabindex="-1"><p>
							<?php
							echo esc_html( $text_1 . '  ' . $text_2 . '  ' . $text_3 );
							?>
							</p></div>
							<?php
						}
					}

					// check maximum if test is needed.
					if ( $vmx && $num_terms > $max ) {
						$err = $err_msg;
						// translators: %1$s is the taxonomy label name; %2$d is the required maximum number of terms.
						$text_1 = sprintf( __( 'The number of terms for taxonomy (%1$s) is greater than the required maximum number %2$d.', 'simple-taxonomy-refreshed' ), $label, $max );
						$text_3 = '';
						if ( $user_change ) {
							$text_2 = __( 'Please review and remove terms before trying to save.', 'simple-taxonomy-refreshed' );
						} else {
							$err    = 'warning';
							$text_2 = __( 'For information as you cannot remove them.', 'simple-taxonomy-refreshed' );
							if ( $cntl['st_cc_hard'] > 0 ) {
								$text_3 = __( 'N.B. You will not be able to save any changes!', 'simple-taxonomy-refreshed' );
							}
						}
						if ( self::is_block_editor() ) {
							// Show in rest needed and hard error will put out message later.
							if ( $cntl['show_in_rest'] && $cntl['st_cc_hard'] < 2 ) {
								// Message and ids are JSON-encoded so quotes in labels or translations cannot break the script.
								// Added to the client script, which is printed in the footer: this runs after the
								// head scripts (such as staxo_placeholder) have been printed.
								self::enqueue_client_libs();
								wp_add_inline_script( 'staxo_client', self::notice_script( $err, $text_1 . '  ' . $text_2 . '  ' . $text_3, $tax ) );
							}
						} else {
							$err_notice = true;
							?>
							<div class="notice notice-<?php echo esc_html( $err ); ?>" id="err-<?php echo esc_html( $tax ); ?>" tabindex="-1"><p>
							<?php
							echo esc_html( $text_1 . '  ' . $text_2 . '  ' . $text_3 );
							?>
							</p></div>
							<?php
						}
					}
					// put out hidden error notice in case of error being created.
					// tabindex -1: staxo-client.js moves focus to it when a save is blocked.
					if ( ! $err_notice && ! self::is_block_editor() ) {
						?>
						<div class="notice notice-error hidden" id="err-<?php echo esc_html( $tax ); ?>" tabindex="-1">
						<p></p></div>
						<?php
					}
				}

				// post status control type.
				$pstat = (int) $cntl['st_cc_type'];
				// should we change checkbox to a radio button.
				// (Not over limit, hierarchical, min and max limits exist and set to 1).
				if ( $num_terms < 2 && (bool) $tax_obj->hierarchical && 1 === $max ) {
					$cntl_type = (int) $cntl['st_cc_hard'];
					// for radio, force min to be 0 or 1.
					$min_r = ( is_null( $min ) ? 0 : $min );
					self::script_radio( $tax, $label, $pstat, $min_r, true, $cntl['no_term'] );
					// if we converted to radio and there is already one term, then it always is in limits (non-block only).
					if ( 1 === $num_terms && ! self::is_block_editor() ) {
						continue;
					}
				}
				// should hard limits apply.
				if ( 2 === (int) $cntl['st_cc_hard'] && $user_change ) {
					global $post;
					$stat = $post->post_status;
					$parm = self::term_limits_push( $tax, $label, $pstat, $min, $max, (bool) $tax_obj->hierarchical, $cntl['no_term'], $stat );
					self::enqueue_client_libs();
					if ( self::is_block_editor() ) {
						// Block editor is the same. N.B. This should be called elsewhere.
						$funct = 'block_limit( window.wp, ';
					} elseif ( (bool) $tax_obj->hierarchical ) {
						$funct = 'dom_hier_cntl_check( ';
					} else {
						$funct = 'dom_tag_cntl_check( ';
					}
					// Pass a function to the listener; calling it directly would run it before the DOM is ready.
					wp_add_inline_script(
						'staxo_client',
						$parm . self::on_dom_ready( $funct . wp_json_encode( $tax ) . ' )', false )
					);
				}
			}
		}
	}

	/**
	 * Build the inline script for a block editor notice.
	 *
	 * All variable parts are JSON-encoded, so quotes in labels or translations cannot break the script.
	 *
	 * @since 4.0.0
	 *
	 * @param string $type    notice type (error, warning, ...).
	 * @param string $message notice text (plain text).
	 * @param string $tax     taxonomy slug (used for the notice id).
	 * @return string
	 */
	private static function notice_script( $type, $message, $tax ) {
		$id = wp_json_encode( 'str_notice_' . $tax );
		return '( function( wp ) {' . PHP_EOL .
			'	wp.data.dispatch( "core/notices" ).createNotice( ' . wp_json_encode( (string) $type ) . ', ' . wp_json_encode( (string) $message ) . ', { isDismissible: true, id: ' . $id . ' } );' . PHP_EOL .
			'	window.addEventListener( "load", function() {' . PHP_EOL .
			'		var sub = document.querySelector( ".editor-header__settings, .edit-post-header__settings" );' . PHP_EOL .
			'		if ( sub ) {' . PHP_EOL .
			'			sub.addEventListener( "click", function() {' . PHP_EOL .
			'				wp.data.dispatch( "core/notices" ).removeNotice( ' . $id . ' );' . PHP_EOL .
			'			} );' . PHP_EOL .
			'		}' . PHP_EOL .
			'	} );' . PHP_EOL .
			'} )( window.wp );';
	}

	/**
	 * Build a script that runs a client call once the DOM (and optionally the editor canvas) is ready.
	 *
	 * The call is wrapped in a function so it is not executed when the listener is registered.
	 * If the DOM has already loaded (script printed in the footer), it runs straight away.
	 *
	 * @since 4.0.0
	 *
	 * @param string $call        JS call expression, with arguments already JSON-encoded.
	 * @param bool   $wait_editor wait for the block editor iframe via wait_for_editor_ready().
	 * @return string
	 */
	private static function on_dom_ready( $call, $wait_editor ) {
		$body = ( $wait_editor ? 'wait_for_editor_ready( function() { ' . $call . '; } );' : $call . ';' );
		return '( function() {' . PHP_EOL .
			'	var run = function() { ' . $body . ' };' . PHP_EOL .
			'	if ( "loading" === document.readyState ) {' . PHP_EOL .
			'		document.addEventListener( "DOMContentLoaded", run );' . PHP_EOL .
			'	} else {' . PHP_EOL .
			'		run();' . PHP_EOL .
			'	}' . PHP_EOL .
			'} )();' . "\n";
	}

	/**
	 * Output the javascript to change the taxonomy display to use radio buttons on quick edit screens.
	 *
	 * @since 3.4.0
	 *
	 * @param string      $tax_name  The taxonomy name.
	 * @param string      $tax_label The taxonomy label name.
	 * @param int         $pstat     Post status control type.
	 * @param int|null    $min_bound minimum number of terms (null if no minimum).
	 * @param bool        $hier      taxonomy is hierarchical.
	 * @param string|null $nt_label  The taxonomy label name for No term (null for the default).
	 */
	private static function script_radio_edit( $tax_name, $tax_label, $pstat, $min_bound, $hier, $nt_label ) {
		global $post;
		if ( ! is_null( $post ) && isset( $post->post_status ) ) {
			$stat = $post->post_status;
		} else {
			$stat = '';
		}
		// for radio, force min to be 0 or 1.
		$min_r = ( is_null( $min_bound ) ? 0 : $min_bound );
		$text  = self::term_limits_push( $tax_name, $tax_label, $pstat, $min_r, 1, $hier, $nt_label, $stat );
		self::enqueue_client_libs();
		wp_add_inline_script(
			'staxo_client',
			$text . self::on_dom_ready( 'dom_qe_radio_client( ' . wp_json_encode( $tax_name ) . ' )', false )
		);
	}

	/**
	 * Output the javascript to change the taxonomy display to use radio buttons on post screens.
	 *
	 * @since 1.2.0
	 *
	 * @param string      $tax_name  The taxonomy slug.
	 * @param string      $tax_label The taxonomy label.
	 * @param int         $pstat     Post status control type.
	 * @param int         $min_bound minimum number of terms (0 or 1).
	 * @param bool        $hier      Whether taxonomy is hierarchical.
	 * @param string|null $nt_label  The taxonomy label name for No term (null for the default).
	 */
	private static function script_radio( $tax_name, $tax_label, $pstat, $min_bound, $hier, $nt_label ) {
		// Logic is that there are two tabs for the taxonomy - all and popular.
		// Only one category must be selected, so radio is appropriate.
		// All will contain all options; popular may be available, but may be incomplete.
		// List of all will be changed to radio. Popular will be converted (but for compatability).
		// If any item in either list is clicked, then the corresponding entry in other list is set.
		// Every other value is unset.
		// Generally we're not bothered about the status with radio buttons.
		// But if there are existing multiple ones, then we need to leave as checkboxes.

		global $post;
		if ( is_null( $post ) || ! isset( $post->post_status ) ) {
			return;
		}
		if ( self::is_block_editor() ) {
			// Block editor: the radio term selector (src/editor) replaces the checkboxes for the taxonomies listed here.
			// With no minimum, a "No term" choice is offered.
			$no_term  = ( isset( $nt_label ) && '' !== $nt_label ? $nt_label : __( 'No term', 'simple-taxonomy-refreshed' ) );
			$settings = array( 'noTerm' => ( 0 === (int) $min_bound ? (string) $no_term : null ) );
			wp_add_inline_script(
				'staxo_radio_editor',
				'window.staxo_radio = window.staxo_radio || {};' . PHP_EOL .
				'window.staxo_radio[ ' . wp_json_encode( $tax_name ) . ' ] = ' . wp_json_encode( $settings ) . ';',
				'before'
			);
			return;
		}

		$stat = $post->post_status;
		$text = self::term_limits_push( $tax_name, $tax_label, $pstat, $min_bound, 1, $hier, $nt_label, $stat );
		self::enqueue_client_libs();
		wp_add_inline_script(
			'staxo_client',
			$text . self::on_dom_ready( 'dom_radio_client( ' . wp_json_encode( $tax_name ) . ' )', true )
		);
	}

	/**
	 * Output the scripting to check the taxonomy limits for taxonomies for quick edit screen as they are being entered.
	 *
	 * @since 3.4.0
	 *
	 * @param string   $tax_name  taxonomy name.
	 * @param string   $tax_label taxonomy label name.
	 * @param int      $pstat     post status control type.
	 * @param int|null $min_bound minimum number of terms (null if no minimum).
	 * @param int|null $max_bound maximum number of terms (null if no maximum).
	 * @param bool     $hier      Whether taxonomy is hierarchical.
	 * @param string   $nt_label  The taxonomy label name for No term.
	 */
	private static function hard_term_limits_edit( $tax_name, $tax_label, $pstat, $min_bound, $max_bound, $hier, $nt_label ) {
		$text = self::term_limits_push( $tax_name, $tax_label, $pstat, $min_bound, $max_bound, $hier, $nt_label );
		self::enqueue_client_libs();
		wp_add_inline_script(
			'staxo_client',
			$text . self::on_dom_ready( 'dom_qe_cntl_check( ' . wp_json_encode( $tax_name ) . ', ' . (int) $hier . ' )', true )
		);
	}

	/**
	 * Create the tax_cntl push javascript text for term limits.
	 *
	 * @since 3.0.0
	 *
	 * @param string      $tax_name  Taxonomy name.
	 * @param string      $tax_label Taxonomy label name.
	 * @param int         $pstat     post status control type.
	 * @param int|null    $min_bound minimum number of terms (null if no minimum).
	 * @param int|null    $max_bound maximum number of terms (null if no maximum).
	 * @param bool        $hier      Whether taxonomy is hierarchical.
	 * @param string|null $nt_label The taxonomy label name for No term (null for the default).
	 * @param string      $status    post status.
	 * @return string
	 */
	private static function term_limits_push( $tax_name, $tax_label, $pstat, $min_bound, $max_bound, $hier, $nt_label, $status = '' ) {
		$lock = ( 1 === $pstat ? esc_html__( 'Publishing is blocked.', 'simple-taxonomy-refreshed' ) : esc_html__( 'Saving is blocked.', 'simple-taxonomy-refreshed' ) );
		if ( is_null( $min_bound ) ) {
			$mib  = null;
			$less = '';
		} else {
			// can be set to zero when the intent that it is set as 1 (i.e. Show No terms.).
			$mib = (int) $min_bound;
			// translators: %1$s is the taxonomy label name; %2$d is the required minimum number of terms.
			$less  = esc_html( sprintf( __( 'The number of terms for taxonomy (%1$s) is less than the required minimum number %2$d.', 'simple-taxonomy-refreshed' ), $tax_label, max( $min_bound, 1 ) ) );
			$less .= ' ' . $lock;
		}
		if ( is_null( $max_bound ) ) {
			$mab  = null;
			$more = '';
			$full = '';
		} else {
			$mab = (int) $max_bound;
			// translators: %1$s is the taxonomy label name; %2$d is the required maximum number of terms.
			$more  = esc_html( sprintf( __( 'The number of terms for taxonomy (%1$s) is greater than the required maximum number %2$d.', 'simple-taxonomy-refreshed' ), $tax_label, $max_bound ) );
			$more .= ' ' . $lock;
			// Classic editor tags box: the reason no more terms can be added.
			// translators: %1$s is the taxonomy label name; %2$d is the maximum number of terms.
			$full = esc_html( sprintf( __( 'Taxonomy (%1$s) has the maximum number of terms (%2$d). Remove a term to add another.', 'simple-taxonomy-refreshed' ), $tax_label, $max_bound ) );
		}
		$no_term = ( isset( $nt_label ) ? $nt_label : __( 'No term', 'simple-taxonomy-refreshed' ) );
		// translators: %1$s is the taxonomy label name.
		$radio = esc_html( sprintf( __( 'More than one term for taxonomy (%1$s) has already been attached. List cannot be converted to a radio list', 'simple-taxonomy-refreshed' ), $tax_label ) );
		// The block editor stores hold the terms under the taxonomy's REST base.
		$tax_obj   = get_taxonomy( $tax_name );
		$rest_base = ( $tax_obj && ! empty( $tax_obj->rest_base ) ? $tax_obj->rest_base : $tax_name );
		// Messages stay HTML-escaped (the client writes some with innerHTML); JSON encoding makes them safe as JS strings.
		$entry = array( (string) $tax_name, (int) $pstat, $mib, $less, $mab, $more, (int) $hier, (string) $no_term, (string) $status, $radio, (string) $rest_base, $full, (string) $tax_label );
		return 'tax_cntl.push( ' . wp_json_encode( $entry ) . ' );' . "\n";
	}

	/**
	 * Check that the necessary taxonomy term(s) is entered for the post.
	 *
	 * Invoked *before* post is inserted/updated.
	 *
	 * @since 1.2.0
	 *
	 * @param bool  $maybe_empty Whether the post should be considered "empty".
	 * @param array $postarr     Array of post data.
	 */
	public static function check_taxonomy_value_set( $maybe_empty, $postarr ) {
		// ignore whilst doing autosave.
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return $maybe_empty;
		}

		// status checks. Ignore new, auto-draft and trash, and when the title is empty.
		if ( in_array( $postarr['post_status'], array( 'new', 'auto-draft', 'trash' ), true ) ) {
			return $maybe_empty;
		}
		if ( empty( $postarr['post_title'] ) && post_type_supports( $postarr['post_type'], 'title' ) ) {
			return $maybe_empty;
		}
		$post_status = ( 'inherit' === $postarr['post_status'] ? get_post_status( $postarr['post_parent'] ) : $postarr['post_status'] );
		// No post object available, use the arrays.
		// find out which checks are needed.
		global $strc;
		$cntl_post_types = $strc::refresh_term_cntl_cache( false );
		if ( isset( $cntl_post_types[ $postarr['post_type'] ] ) ) {
			// there are controls for this post_type.
			foreach ( $cntl_post_types[ $postarr['post_type'] ] as $tax => $cntl ) {
				// check the post_status (trash already excluded so all cc_type 2 need processing).
				// The stored type may be a string, so compare as integers.
				if ( 1 === (int) $cntl['st_cc_type'] && ! in_array( $post_status, array( 'publish', 'future' ), true ) ) {
					continue;
				}
				// Notification only: the post is saved whatever its terms.
				if ( 0 === (int) $cntl['st_cc_hard'] ) {
					continue;
				}

				$error_type = '';
				// count the number of terms.
				$terms_count = self::count_post_terms( $tax, $postarr );

				// check the minimum bound.
				if ( true === (bool) $cntl['st_cc_umin'] && $terms_count < $cntl['st_cc_min'] ) {
					$error_type = 'min';
				}
				// check the maximum bound.
				if ( true === (bool) $cntl['st_cc_umax'] && $terms_count > $cntl['st_cc_max'] ) {
					$error_type .= 'max';
				}

				// commen error path.
				if ( '' !== $error_type ) {
					if ( isset( $postarr['bulk_edit'] ) ) {
						// Bulk Edit: skip this post, so that the others are still saved.
						self::bulk_edit_skip( (int) $postarr['ID'], self::limit_message( $tax, $error_type, $cntl ) );
						return true;
					}
					if ( isset( $postarr['_inline_edit'] ) ) {
						// Quickedit.
						echo esc_html( self::limit_message( $tax, $error_type, $cntl ) );
						wp_die();
					}
					$referer = ( isset( $postarr['_wp_http_referer'] ) ? $postarr['_wp_http_referer'] : '' );
					if ( empty( $referer ) && isset( $_SERVER['REQUEST_URI'] ) ) {
						$referer = esc_attr( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) );
					}
					$url = add_query_arg(
						array(
							'post'        => $postarr['ID'],
							'action'      => 'edit',
							'staxo_tax'   => $tax,
							'staxo_error' => $error_type,
							'staxo_terms' => wp_create_nonce( 'terms' ),
						),
						get_home_url( null, $referer )
					);

					if ( wp_safe_redirect( $url ) ) {
						exit;
					}
				}
			}
		}

		return $maybe_empty;
	}

	/**
	 * The message for a post outside the limits (Quick Edit and Bulk Edit). Not escaped.
	 *
	 * @since 4.1.0
	 *
	 * @param string $tax        taxonomy name.
	 * @param string $error_type 'min' for too few terms, otherwise too many.
	 * @param array  $cntl       terms control settings of the taxonomy.
	 * @return string
	 */
	private static function limit_message( $tax, $error_type, $cntl ) {
		$tax_label = get_taxonomy( $tax )->labels->name;
		if ( 'min' === $error_type ) {
			// translators: %1$s is the taxonomy label name; %2$d is the required minimum number of terms.
			return sprintf( __( 'The number of terms for taxonomy (%1$s) is less than the required minimum number %2$d.', 'simple-taxonomy-refreshed' ), $tax_label, $cntl['st_cc_min'] );
		}
		// translators: %1$s is the taxonomy label name; %2$d is the required maximum number of terms.
		return sprintf( __( 'The number of terms for taxonomy (%1$s) is greater than the required maximum number %2$d.', 'simple-taxonomy-refreshed' ), $tax_label, $cntl['st_cc_max'] );
	}

	/**
	 * Note the format a post had before it was changed.
	 *
	 * Bulk Edit sets the post format before it saves the post, so it has to be put back if the post is skipped.
	 *
	 * @since 4.1.0
	 *
	 * @param int    $object_id  Object ID.
	 * @param array  $terms      An array of object term IDs or slugs.
	 * @param array  $tt_ids     An array of term taxonomy IDs.
	 * @param string $taxonomy   Taxonomy slug.
	 * @param bool   $append     Whether to append new terms to the old terms.
	 * @param array  $old_tt_ids Old array of term taxonomy IDs.
	 * @return void
	 */
	public static function bulk_edit_note_format( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
		if ( 'post_format' === $taxonomy ) {
			self::$old_formats[ $object_id ] = $old_tt_ids;
		}
	}

	/**
	 * Bulk Edit: note a post that is not saved, and put back its post format.
	 *
	 * @since 4.1.0
	 *
	 * @param int    $post_id post id.
	 * @param string $message why the post is not saved.
	 * @return void
	 */
	private static function bulk_edit_skip( $post_id, $message ) {
		self::$bulk_skipped[ $post_id ] = $message;

		if ( isset( self::$old_formats[ $post_id ] ) ) {
			$old  = reset( self::$old_formats[ $post_id ] );
			$term = ( $old ? get_term_by( 'term_taxonomy_id', $old ) : false );
			set_post_format( $post_id, ( $term ? str_replace( 'post-format-', '', $term->slug ) : '' ) );
			unset( self::$old_formats[ $post_id ] );
		}
	}

	/**
	 * Bulk Edit has finished: keep the skipped posts for the notice on the next page.
	 *
	 * @since 4.1.0
	 *
	 * @return void
	 */
	public static function bulk_edit_done() {
		if ( empty( self::$bulk_skipped ) ) {
			return;
		}
		set_transient( 'staxo_bulk_skipped_' . get_current_user_id(), self::$bulk_skipped, 5 * MINUTE_IN_SECONDS );

		// WordPress uses 0 as the id of a post that is not saved, and may have made that sticky.
		unstick_post( 0 );

		// It also counts skipped posts as updated.
		add_filter( 'wp_redirect', array( __CLASS__, 'bulk_edit_redirect' ), 1 );
	}

	/**
	 * Take the skipped posts out of the number of updated posts given to the posts list.
	 *
	 * @since 4.1.0
	 *
	 * @param string $location redirect location.
	 * @return string
	 */
	public static function bulk_edit_redirect( $location ) {
		remove_filter( 'wp_redirect', array( __CLASS__, 'bulk_edit_redirect' ), 1 );
		$skipped            = count( self::$bulk_skipped );
		self::$bulk_skipped = array();

		wp_parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $args );
		if ( ! isset( $args['updated'] ) ) {
			return $location;
		}
		$updated = (int) $args['updated'] - $skipped;

		return ( $updated > 0 ? add_query_arg( 'updated', $updated, $location ) : remove_query_arg( 'updated', $location ) );
	}

	/**
	 * List the posts that Bulk Edit skipped, once, on the posts list.
	 *
	 * @since 4.1.0
	 *
	 * @return void
	 */
	public static function bulk_edit_notice() {
		$screen = get_current_screen();
		if ( ! $screen || 'edit' !== $screen->base ) {
			return;
		}
		$transient = 'staxo_bulk_skipped_' . get_current_user_id();
		$skipped   = get_transient( $transient );
		if ( empty( $skipped ) || ! is_array( $skipped ) ) {
			return;
		}
		delete_transient( $transient );

		echo '<div class="notice notice-error is-dismissible"><p>' . esc_html(
			sprintf(
				// translators: %d is the number of posts.
				_n(
					'%d post was not updated, because its number of terms would be outside the limits:',
					'%d posts were not updated, because their number of terms would be outside the limits:',
					count( $skipped ),
					'simple-taxonomy-refreshed'
				),
				count( $skipped )
			)
		) . '</p><ul class="ul-disc">';
		foreach ( $skipped as $post_id => $message ) {
			$title = get_the_title( $post_id );
			if ( '' === $title ) {
				$title = __( '(no title)', 'simple-taxonomy-refreshed' );
			}
			echo '<li><a href="' . esc_url( (string) get_edit_post_link( $post_id, 'raw' ) ) . '">' . esc_html( $title ) . '</a>: ' . esc_html( $message ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Count the terms of a taxonomy that a post will have once it is saved.
	 *
	 * Uses the terms sent with the save. WordPress also accepts categories in post_category (as
	 * its edit form and Quick Edit send them) and tags in tags_input; tax_input overrides both.
	 * When the taxonomy is not sent, its terms are not changed, so those already on the post are counted.
	 *
	 * @since 4.1.0
	 *
	 * @param string $tax     taxonomy name.
	 * @param array  $postarr Array of post data.
	 * @return int
	 */
	private static function count_post_terms( $tax, $postarr ) {
		if ( isset( $postarr['tax_input'][ $tax ] ) ) {
			return self::count_input_terms( $postarr['tax_input'][ $tax ] );
		}
		if ( 'category' === $tax && isset( $postarr['post_category'] ) ) {
			return self::count_input_terms( $postarr['post_category'] );
		}
		if ( 'post_tag' === $tax && isset( $postarr['tags_input'] ) ) {
			return self::count_input_terms( $postarr['tags_input'] );
		}
		if ( empty( $postarr['ID'] ) ) {
			// A new post has no terms yet.
			return 0;
		}
		$existing = wp_get_object_terms( $postarr['ID'], $tax, array( 'fields' => 'ids' ) );

		return ( is_wp_error( $existing ) ? 0 : count( $existing ) );
	}

	/**
	 * Count the terms submitted for a taxonomy from the post edit form.
	 *
	 * The form may send a hidden 0 (hierarchical checkboxes) and -1 ("No term" radio);
	 * neither is a term. Flat taxonomies may send a comma-separated string.
	 *
	 * @since 4.0.0
	 *
	 * @param mixed $terms submitted terms (ids, names, or a comma-separated string).
	 * @return int
	 */
	private static function count_input_terms( $terms ) {
		if ( is_string( $terms ) ) {
			$terms = explode( ',', $terms );
		}
		$count = 0;
		foreach ( (array) $terms as $term ) {
			$term = trim( (string) $term );
			if ( '' === $term || '0' === $term || '-1' === $term ) {
				continue;
			}
			++$count;
		}

		return $count;
	}

	/**
	 * Filters a post before it is inserted via the REST API to check terms control.
	 *
	 * @since 1.3.0
	 *
	 * @param stdClass|WP_Error $prepared_post An object representing a single post prepared
	 *                                         for inserting or updating the database.
	 * @param WP_REST_Request   $request       Request object.
	 */
	public function check_taxonomy_value_rest( $prepared_post, $request ) {
		// previous filter has invalidated it.
		if ( is_wp_error( $prepared_post ) ) {
			return $prepared_post;
		}

		// determine post_status.
		if ( isset( $prepared_post->post_status ) ) {
			$post_status = $prepared_post->post_status;
		} else {
			$post = ( empty( $prepared_post->ID ) ? null : get_post( $prepared_post->ID ) );
			if ( ! $post instanceof WP_Post ) {
				$post_status = 'new';
			} else {
				$post_status = $post->post_status;
			}
		}

		// status checks. Ignore new, auto-draft and trash.
		if ( in_array( $post_status, array( 'new', 'auto-draft', 'trash' ), true ) ) {
			return $prepared_post;
		}

		// find out which checks are needed.
		global $strc;
		$cntl_post_types = $strc::refresh_term_cntl_cache( false );
		if ( isset( $cntl_post_types[ $prepared_post->post_type ] ) ) {
			// there are controls for this post_type.
			foreach ( $cntl_post_types[ $prepared_post->post_type ] as $tax => $cntl ) {
				// check the post_status (trash already excluded so all cc_type 2 need processing).
				// The stored type may be a string, so compare as integers.
				if ( 1 === (int) $cntl['st_cc_type'] && ! in_array( $post_status, array( 'publish', 'future' ), true ) ) {
					continue;
				}
				// Notification only: the post is saved whatever its terms.
				if ( 0 === (int) $cntl['st_cc_hard'] ) {
					continue;
				}

				if ( ! $cntl['show_in_rest'] ) {
					continue;
				}

				// count the number of terms.
				// Use the request parameter if sent (works for JSON, form and internal/batch requests);
				// otherwise the terms are unchanged, so count those already on the post.
				$terms_param = $request->get_param( $cntl['rest_base'] );
				if ( null !== $terms_param ) {
					$terms_count = ( empty( $terms_param ) ? 0 : count( (array) $terms_param ) );
				} elseif ( ! empty( $prepared_post->ID ) ) {
					$existing    = wp_get_object_terms( $prepared_post->ID, $tax, array( 'fields' => 'ids' ) );
					$terms_count = ( is_wp_error( $existing ) ? 0 : count( $existing ) );
				} else {
					$terms_count = 0;
				}

				// check the minimum bound.
				if ( true === (bool) $cntl['st_cc_umin'] && $terms_count < $cntl['st_cc_min'] ) {
					return new WP_Error(
						'rest_minimum_terms',
						// translators: %s is the taxonomy label name.
						sprintf( __( 'Not enough terms entered for Taxonomy "%s"', 'simple-taxonomy-refreshed' ), $cntl['label_name'] ),
						array( 'status' => 403 )
					);
				}
				// check the maximum bound.
				if ( true === (bool) $cntl['st_cc_umax'] && $terms_count > $cntl['st_cc_max'] ) {
					return new WP_Error(
						'rest_maximum_terms',
						// translators: %s is the taxonomy label name.
						sprintf( __( 'Too many terms entered for Taxonomy "%s"', 'simple-taxonomy-refreshed' ), $cntl['label_name'] ),
						array( 'status' => 403 )
					);
				}
			}
		}

		return $prepared_post;
	}

	/**
	 * Enqueue the block editor radio term selector (build/editor, built from src/editor).
	 *
	 * It only changes the taxonomies that script_radio() lists in window.staxo_radio.
	 * If the build is missing, the editor keeps its own checkboxes.
	 *
	 * @since 4.0.0
	 *
	 * @return void
	 */
	public static function enqueue_radio_editor() {
		$dir   = dirname( __DIR__ ) . '/build/editor';
		$asset = $dir . '/index.asset.php';
		if ( ! file_exists( $asset ) ) {
			return;
		}
		$asset = include $asset;
		wp_enqueue_script(
			'staxo_radio_editor',
			plugins_url( 'build/editor/index.js', __DIR__ ),
			$asset['dependencies'],
			$asset['version'],
			true
		);
		wp_set_script_translations( 'staxo_radio_editor', 'simple-taxonomy-refreshed' );
		if ( file_exists( $dir . '/style-index.css' ) ) {
			wp_enqueue_style(
				'staxo_radio_editor',
				plugins_url( 'build/editor/style-index.css', __DIR__ ),
				array( 'wp-components' ),
				$asset['version']
			);
		}
	}

	/**
	 * Function to determine whether the page is being rendered by Block editor.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public static function block_editor_active() {
		self::$use_block_editor = true;
	}

	/**
	 * Function to return whether the page is being rendered by Block editor.
	 *
	 * @since 2.0.0
	 *
	 * @return boolean
	 */
	public static function is_block_editor() {
		if ( is_null( self::$use_block_editor ) ) {
			$screen = get_current_screen();
			if ( ! is_null( $screen ) ) {
				self::$use_block_editor = $screen->is_block_editor();
			} elseif ( function_exists( 'use_block_editor_for_post' ) ) {
				global $post;
				self::$use_block_editor = use_block_editor_for_post( $post );
			} elseif ( function_exists( 'is_gutenberg_page' ) ) {
				self::$use_block_editor = is_gutenberg_page();
			} else {
				self::$use_block_editor = false;
			}
		}
		return self::$use_block_editor;
	}

	/**
	 * Use for build admin taxonomy.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key  index into object types.
	 * @return array
	 */
	private static function get_object_types( $key = '' ) {

		// Get all post types registered.
		$object_types = get_post_types( array( 'public' => true ), 'objects' );

		/*
		 *
		 * Filters the list of Public Post Types to assign the Taxonomies.
		 *
		 * @param array  $object_types Public post types.
		 * @param string $key          Object selector.
		 */
		$object_types = apply_filters( 'staxo_object_types', $object_types, $key );
		if ( isset( $object_types[ $key ] ) ) {
			return $object_types[ $key ];
		}

		return $object_types;
	}

	/**
	 * Use for build selector - convert number to string.
	 *
	 * @param string|int  $key    index into true/false type.
	 * @param string|null $dfault optional default value.
	 * @return string|array
	 */
	private static function get_true_false( $key = '', $dfault = null ) {
		$types = array(
			'0' => __( 'False', 'simple-taxonomy-refreshed' ),
			'1' => __( 'True', 'simple-taxonomy-refreshed' ),
		);

		if ( isset( $types[ $key ] ) ) {
			return $types[ $key ];
		}

		if ( is_null( $dfault ) ) {
			return $types;
		}
		return $types[ $dfault ];
	}

	/**
	 * Use for build selector auto terms.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key  index into content type.
	 * @return array|string
	 */
	private static function get_auto_content_types( $key = '' ) {
		$content_types = array(
			'none'    => __( 'None', 'simple-taxonomy-refreshed' ),
			'content' => __( 'Content', 'simple-taxonomy-refreshed' ),
			'excerpt' => __( 'Excerpt', 'simple-taxonomy-refreshed' ),
			'both'    => __( 'Content and excerpt', 'simple-taxonomy-refreshed' ),
		);

		/*
		 *
		 * Filters the list of auto-extract options.
		 *
		 * @param array  $content_types Default auto-extract options
		 * @param string $key           Content selector.
		 */
		$content_types = apply_filters( 'staxo_auto_content_types', $content_types, $key );
		if ( isset( $content_types[ $key ] ) ) {
			return $content_types[ $key ];
		}

		return $content_types;
	}
}

