<?php
/**
 * Simple Taxonomy Client class file.
 *
 * @package simple-taxonomy-refreshed
 * @author Neil James
 */

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Silence is golden.' );
}

/**
 * Simple Taxonomy Client class.
 *
 * @package simple-taxonomy-refreshed
 */
class SimpleTaxonomyRefreshed_Client {

	/**
	 * Default WP taxonomy labels.
	 *
	 * @var array
	 */
	public static $wp_default_labels = array();

	/**
	 * Default WP taxonomy labels but html decoded.
	 *
	 * @var array
	 */
	public static $wp_decoded_labels = array();

	/**
	 * Constructor
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function __construct() {
		add_action( 'rest_api_init', array( __CLASS__, 'rest_api_init' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'init' ), 1 );
		add_action( 'init', array( __CLASS__, 'init' ), 1 );
		add_action( 'init', array( __CLASS__, 'init_2' ), 99999 );
		add_action( 'init', array( $this, 'staxo_terms_block' ), 99999 );
		add_action( 'admin_init', array( __CLASS__, 'admin_init' ) );

		add_filter( 'the_excerpt', array( __CLASS__, 'the_excerpt' ) );
		add_filter( 'the_content', array( __CLASS__, 'the_content' ) );
		add_shortcode( 'staxo_post_terms', array( __CLASS__, 'the_terms' ) );
		add_filter( 'the_category_rss', array( __CLASS__, 'the_category_feed' ), 10, 2 );

		add_action( 'pre_get_posts', array( __CLASS__, 'archive_types' ) );
		add_action( 'template_redirect', array( __CLASS__, 'template_redirect' ) );
		add_filter( 'wp_title', array( __CLASS__, 'wp_title' ), 10, 2 );

		add_action( 'restrict_manage_posts', array( __CLASS__, 'manage_filters' ) );

		// WPGraphQL for external taxonomies.
		$options = get_option( OPTION_STAXO );
		if ( isset( $options['externals'] ) && is_array( $options['externals'] ) ) {
			add_action( 'registered_taxonomy', array( __CLASS__, 'registered_taxonomy' ), 10, 3 );
		}
	}


	/**
	 * Add rest api init process.
	 *
	 * @since 2.0.0
	 *
	 * @param WP_REST_Server $wp_rest_server Server object.
	 * @return void
	 */
	public static function rest_api_init( $wp_rest_server ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$cntl_post_types = self::refresh_term_cntl_cache( false );
		// if terms control wanted, invoke the code.
		if ( isset( $cntl_post_types ) && ! empty( $cntl_post_types ) ) {
			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
			global $stra;
			if ( ! $stra ) {
				// we are in the includes directory.
				require_once __DIR__ . '/class-simpletaxonomyrefreshed-admin.php';
				$stra = SimpleTaxonomyRefreshed_Admin::get_instance();
			}
			// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

			// register rest filters for any post types.
			foreach ( $cntl_post_types as $post_type => $tax ) {
				add_filter( "rest_pre_insert_{$post_type}", array( $stra, 'check_taxonomy_value_rest' ), 10, 2 );
			}
		}
	}

	/**
	 * Names of the taxonomies this plugin has registered in this request.
	 *
	 * @var bool[]
	 */
	private static $registered = array();

	/**
	 * Whether this plugin registered the taxonomy (so it is not one from WordPress or another plugin).
	 *
	 * @since 4.0.0
	 *
	 * @param string $taxonomy taxonomy name.
	 * @return bool
	 */
	public static function registered_by_plugin( $taxonomy ) {
		return isset( self::$registered[ $taxonomy ] );
	}

	/**
	 * Register all custom taxonomies to WordPress process.
	 *
	 * @return void
	 */
	public static function init() {
		// get default taxonomy labels.
		self::get_wp_default_labels();
		$options = get_option( OPTION_STAXO );
		// is terms count implemented anywhere with new rules.
		$terms_count = false;
		if ( isset( $options['taxonomies'] ) && is_array( $options['taxonomies'] ) ) {
			foreach ( (array) $options['taxonomies'] as $taxonomy ) {
				$args = self::prepare_args( $taxonomy );

				// Update callback if term count callback wanted.
				if ( self::counts_by_post_status( $args['update_count_callback'] ) && isset( $taxonomy['st_cb_type'] ) && $taxonomy['st_cb_type'] > 0 ) {
					$terms_count = true;
				}

				// An empty label is left out, so WordPress uses its default: an empty one gives,
				// for example, a "Choose from the most used tags" button with no name.
				$args['labels'] = array_filter(
					(array) $args['labels'],
					static function ( $label ) {
						return '' !== $label;
					}
				);

				register_taxonomy( $taxonomy['name'], $taxonomy['objects'], $args );
				self::$registered[ $taxonomy['name'] ] = true;

				// avoid side effects (see https://developer.wordpress.org/reference/functions/register_taxonomy/).
				// see init_2() - called with low priority to allow cpt to be declared later.
			}
		}

		// Repeat for Externals. Note, that the external taxonomy may not yet be registered.
		if ( isset( $options['externals'] ) && is_array( $options['externals'] ) ) {
			foreach ( (array) $options['externals'] as $key => $args ) {
				if ( isset( $args['st_cb_type'] ) && $args['st_cb_type'] > 0 ) {
					$taxonomy = get_taxonomy( $key );

					// Update callback if term count callback wanted.
					// If not yet registered, go via init_2 to update.
					if ( false === $taxonomy || self::counts_by_post_status( $taxonomy->update_count_callback ) || ! empty( $args['st_cb_override'] ) ) {
						$terms_count = true;
					}
				}
			}
		}

		// need to refresh the rewrite rules once registered.
		if ( get_transient( 'simple_taxonomy_refreshed_rewrite' ) ) {
			delete_transient( 'simple_taxonomy_refreshed_rewrite' );
			flush_rewrite_rules( false );
		}
		// if terms count wanted and new taxonomy, set up the code.
		if ( $terms_count ) {
			// filters the post statuses to implement the taxonomy counts.
			add_filter( 'update_post_term_count_statuses', array( __CLASS__, 'review_count_statuses' ), 30, 2 );
		}
	}

	/**
	 * Ensure taxonomies registered against their object types.
	 *
	 * @return void
	 */
	public static function init_2() {
		$options = get_option( OPTION_STAXO );
		self::attach_externals( $options );
		self::apply_count_overrides( $options );
		// Make sure done late to allow for other cpt being defined later.
		if ( isset( $options['taxonomies'] ) && is_array( $options['taxonomies'] ) ) {
			foreach ( (array) $options['taxonomies'] as $taxonomy ) {
				// avoid side effects (see https://developer.wordpress.org/reference/functions/register_taxonomy/).
				if ( ! empty( $taxonomy['objects'] ) ) {
					foreach ( $taxonomy['objects'] as $cpt ) {
						register_taxonomy_for_object_type( $taxonomy['name'], $cpt );
					}
				}
			}
		}
	}

	/**
	 * Post types this plugin has added to external taxonomies in this request, by taxonomy.
	 *
	 * @since 4.1.0
	 *
	 * @var array<string, string[]>
	 */
	private static $attached = array();

	/**
	 * Post types this plugin has added to an external taxonomy.
	 *
	 * @since 4.1.0
	 *
	 * @param string $taxonomy taxonomy name.
	 * @return string[]
	 */
	public static function attached_types( $taxonomy ) {
		return ( isset( self::$attached[ $taxonomy ] ) ? self::$attached[ $taxonomy ] : array() );
	}

	/**
	 * Give external taxonomies the post types chosen for them, and take away any no longer chosen.
	 *
	 * Post types that the taxonomy has from elsewhere are left alone.
	 *
	 * @since 4.1.0
	 *
	 * @param array|false $options plugin options.
	 * @return void
	 */
	public static function attach_externals( $options ) {
		$externals = ( isset( $options['externals'] ) && is_array( $options['externals'] ) ? $options['externals'] : array() );

		foreach ( self::$attached as $taxonomy => $types ) {
			$wanted = ( empty( $externals[ $taxonomy ]['st_ext_types'] ) ? array() : (array) $externals[ $taxonomy ]['st_ext_types'] );
			foreach ( array_diff( $types, $wanted ) as $type ) {
				unregister_taxonomy_for_object_type( $taxonomy, $type );
			}
			self::$attached[ $taxonomy ] = array_values( array_intersect( $types, $wanted ) );
		}

		foreach ( $externals as $taxonomy => $args ) {
			if ( empty( $args['st_ext_types'] ) || ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}
			foreach ( (array) $args['st_ext_types'] as $type ) {
				if ( ! is_object_in_taxonomy( $type, $taxonomy ) && register_taxonomy_for_object_type( $taxonomy, $type ) ) {
					self::$attached[ $taxonomy ][] = $type;
				}
			}
		}
	}

	/**
	 * List the post types added to Categories and Tags on their term pages (and feeds).
	 *
	 * WordPress lists only posts there. The term pages of other taxonomies already list every post type.
	 *
	 * @since 4.1.0
	 *
	 * @param WP_Query $query the query.
	 * @return void
	 */
	public static function archive_types( $query ) {
		if ( is_admin() || ! $query->is_main_query() || ! ( $query->is_category() || $query->is_tag() ) || ! empty( $query->get( 'post_type' ) ) ) {
			return;
		}
		$taxonomy = ( $query->is_category() ? 'category' : 'post_tag' );
		$options  = get_option( OPTION_STAXO );
		if ( empty( $options['externals'][ $taxonomy ]['st_ext_archive'] ) ) {
			return;
		}
		// Media files have the status "inherit", so they are never listed.
		$types = array_diff( self::attached_types( $taxonomy ), array( 'attachment' ) );
		if ( ! empty( $types ) ) {
			$query->set( 'post_type', array_merge( array( 'post' ), $types ) );
		}
	}

	/**
	 * Create filters for taxonomy order on screens if set.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public static function admin_init() {
		$options = get_option( OPTION_STAXO );
		if ( isset( $options['list_order'] ) && is_array( $options['list_order'] ) ) {
			foreach ( $options['list_order'] as $post_type => $taxos ) {
				if ( is_array( $taxos ) && ! empty( $taxos ) ) {
					add_filter( "manage_taxonomies_for_{$post_type}_columns", array( __CLASS__, 'reorder_admin_list' ), 1, 2 );
				}
			}
		}
	}

	/**
	 * Modify external taxonomies for WPGraphql if set.
	 *
	 * @since 2.0.0
	 *
	 * @param string       $taxonomy        Taxonomy slug.
	 * @param array|string $object_type     Object type or array of object types.
	 * @param array        $taxonomy_object Array of taxonomy registration arguments.
	 */
	public static function registered_taxonomy( $taxonomy, $object_type, $taxonomy_object ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$options = get_option( OPTION_STAXO );
		if ( isset( $options['externals'] ) && is_array( $options['externals'] ) ) {
			$externals = $options['externals'];
			if ( isset( $externals[ $taxonomy ] ) && ! empty( $externals[ $taxonomy ]['st_show_in_graphql'] ) ) {
				// Registered taxonomies are WP_Taxonomy objects (not arrays), so set the properties WPGraphQL reads.
				$tax_obj = get_taxonomy( $taxonomy );
				if ( $tax_obj instanceof WP_Taxonomy ) {
					$graphql = array(
						'show_in_graphql' => true,
						'graphql_single'  => (string) ( $externals[ $taxonomy ]['st_graphql_single'] ?? '' ),
						'graphql_plural'  => (string) ( $externals[ $taxonomy ]['st_graphql_plural'] ?? '' ),
					);
					foreach ( $graphql as $property => $value ) {
						$tax_obj->$property = $value; // @phpstan-ignore-line
					}
				}
			}
		}
	}

	/**
	 * Change taxonomy order on admin screens if set.
	 *
	 * @since 2.0.0
	 *
	 * @param array  $taxonomies  taxonomy name list.
	 * @param string $post_type   post type.
	 * @return string[]
	 */
	public static function reorder_admin_list( $taxonomies, $post_type ) {
		$options = get_option( OPTION_STAXO );
		if ( ! isset( $options['list_order'][ $post_type ] ) || ! is_array( $options['list_order'][ $post_type ] ) ) {
			return $taxonomies;
		}
		// Only taxonomies that are still shown, in the saved order, then any others.
		$ordered = array_values( array_intersect( $options['list_order'][ $post_type ], $taxonomies ) );
		$extra   = array_values( array_diff( $taxonomies, $ordered ) );
		return array_merge( $ordered, $extra );
	}

	/**
	 * Prepare ARGS from DB to function API.
	 *
	 * @param array $taxonomy  taxonomy saved parameters.
	 * @return array
	 */
	public static function prepare_args( $taxonomy ) {
		// Ensure complete.
		$taxonomy                 = wp_parse_args( $taxonomy, self::get_taxonomy_default_fields() );
		$hier                     = ( isset( $taxonomy['hierarchical'] ) && ! empty( $taxonomy['hierarchical'] ) ? $taxonomy['hierarchical'] : 0 );
		$taxonomy['labels']       = wp_parse_args( $taxonomy['labels'], self::get_taxonomy_default_labels( $hier ) );
		$taxonomy['capabilities'] = wp_parse_args( $taxonomy['capabilities'], self::get_taxonomy_default_capabilities() );

		// Empty query_var ? use name.
		if ( ! empty( $taxonomy['query_var'] ) ) {
			$taxonomy['query_var'] = trim( $taxonomy['query_var'] );
		}

		// Empty slug ? use name.
		if ( empty( $taxonomy['st_slug'] ) ) {
			$taxonomy['st_slug'] = $taxonomy['name'];
		} else {
			$taxonomy['st_slug'] = trim( $taxonomy['st_slug'] );
		}
		if ( empty( $taxonomy['st_ep_mask'] ) ) {
			$taxonomy['st_ep_mask'] = 0;
		}

		// Rewrite.
		$taxonomy['rewrite'] = (bool) $taxonomy['rewrite'];
		if ( true === $taxonomy['rewrite'] ) {
			$taxonomy['rewrite'] = array(
				'slug'         => $taxonomy['st_slug'],
				'with_front'   => (bool) $taxonomy['st_with_front'],
				'hierarchical' => (bool) $taxonomy['st_hierarchical'],
				'ep_mask'      => $taxonomy['st_ep_mask'],
			);
		}

		// Default fields.
		if ( ! empty( $taxonomy['st_dft_name'] ) ) {
			$taxonomy['default_term'] = array(
				'name' => $taxonomy['st_dft_name'],
			);
			if ( ! empty( $taxonomy['st_dft_slug'] ) ) {
				$taxonomy['default_term']['slug'] = $taxonomy['st_dft_slug'];
			}
			if ( ! empty( $taxonomy['st_dft_desc'] ) ) {
				$taxonomy['default_term']['description'] = $taxonomy['st_dft_desc'];
			}
		}

		// Clean labels.
		foreach ( $taxonomy['labels'] as $k => $v ) {
			$taxonomy['labels'][ $k ] = ( is_null( $v ) ? $v : stripslashes( $v ) );
		}
		if ( isset( $taxonomy['labels']['menu_name'] ) && '' === $taxonomy['labels']['menu_name'] ) {
			unset( $taxonomy['labels']['menu_name'] );
		}

		// Output Fields.
		$tax_out = array(
			'name'                  => $taxonomy['name'],
			'description'           => $taxonomy['description'],
			'labels'                => $taxonomy['labels'],
			'public'                => (bool) $taxonomy['public'],
			'publicly_queryable'    => (bool) $taxonomy['publicly_queryable'],
			'hierarchical'          => (bool) $taxonomy['hierarchical'],
			'show_ui'               => (bool) $taxonomy['show_ui'],
			'show_in_menu'          => (bool) $taxonomy['show_in_menu'],
			'show_in_nav_menus'     => (bool) $taxonomy['show_in_nav_menus'],
			'show_tagcloud'         => (bool) $taxonomy['show_tagcloud'],
			'show_in_quick_edit'    => (bool) $taxonomy['show_in_quick_edit'],
			'show_admin_column'     => (bool) $taxonomy['show_admin_column'],
			'capabilities'          => $taxonomy['capabilities'],
			'rewrite'               => $taxonomy['rewrite'],
			'query_var'             => $taxonomy['query_var'],
			'update_count_callback' => $taxonomy['update_count_callback'],
			'show_in_rest'          => (bool) $taxonomy['show_in_rest'],
			'sort'                  => (bool) $taxonomy['sort'],
		);

		// code-related fields. Can't assume null is valid.
		if ( empty( $taxonomy['query_var'] ) ) {
			$tax_out['query_var'] = $taxonomy['name'];
		}
		if ( ! empty( $taxonomy['st_args'] ) ) {
			$tax_out['args'] = $taxonomy['st_args'];
		}
		if ( ! empty( $taxonomy['st_update_count_callback'] ) ) {
			$tax_out['update_count_callback'] = $taxonomy['st_update_count_callback'];
		}
		if ( ! empty( $taxonomy['st_meta_box_cb'] ) ) {
			$tax_out['meta_box_cb'] = ( 'false' === $taxonomy['st_meta_box_cb'] ? false : $taxonomy['st_meta_box_cb'] );
		}
		if ( ! empty( $taxonomy['st_meta_box_sanitize_cb'] ) ) {
			$tax_out['meta_box_sanitize_cb'] = $taxonomy['st_meta_box_sanitize_cb'];
		}
		if ( ! empty( $taxonomy['rest_base'] ) ) {
			$tax_out['rest_base'] = $taxonomy['rest_base'];
		}
		if ( ! empty( $taxonomy['rest_namespace'] ) ) {
			$tax_out['rest_namespace'] = $taxonomy['rest_namespace'];
		}
		if ( ! empty( $taxonomy['rest_controller_class'] ) ) {
			$tax_out['rest_controller_class'] = $taxonomy['rest_controller_class'];
		}

		if ( (bool) $taxonomy['st_show_in_graphql'] ) {
			$tax_out['show_in_graphql'] = true;
			$tax_out['graphql_single']  = $taxonomy['st_graphql_single'];
			$tax_out['graphql_plural']  = $taxonomy['st_graphql_plural'];
		}

		if ( ! empty( $taxonomy['default_term'] ) ) {
			$tax_out['default_term'] = $taxonomy['default_term'];
		}

		/*
		 * Filter to set the taxonomy arguments to store.
		 *
		 * @param  array  $tax_out  input set of existing register_taxonomy fields (plus name).
		 * @param  array  $taxonomy taxonomy parameters from screen or DB.
		 * @return array  output set of register_taxonomy fields (plus name).
		 */
		$tax_out = apply_filters( 'staxo_prepare_args', $tax_out, $taxonomy );

		return $tax_out;
	}

	/**
	 * Allow to display the taxonomy template, even if the term is empty.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function template_redirect() {
		global $wp_query;

		if ( isset( $wp_query->query_vars['term'] ) && isset( $wp_query->query_vars['taxonomy'] ) && isset( $wp_query->query_vars[ $wp_query->query_vars['taxonomy'] ] ) ) {
			$wp_query->is_404 = false;
			$wp_query->is_tax = true;
		}
	}

	/**
	 * Allow to build a correct page title for empty term. Otherwise, the term is null.
	 *
	 * @since 1.0.0
	 *
	 * @param string $title page title.
	 * @param string $sep   title separator.
	 * @return string
	 */
	public static function wp_title( $title = '', $sep = '' ) {
		global $wp_query;

		// If there's a taxonomy.
		if ( is_tax() && null === $wp_query->get_queried_object() ) {
			// Taxo.
			$taxonomy = get_query_var( 'taxonomy' );
			$tax      = get_taxonomy( $taxonomy );

			// Build unique key.
			$key = 'current-term' . get_query_var( 'term' ) . $tax->name;

			// Terms.
			$term = wp_cache_get( $key, 'terms' );
			if ( false === $term || null === $term ) {
				$term = get_term_by( 'slug', get_query_var( 'term' ), $tax->name, OBJECT, 'display' );
				wp_cache_set( $key, $term, 'terms' );
			}

			// Format Output. Only the taxonomy if the address is of a term that does not exist.
			$title = $tax->label . ( $term instanceof WP_Term ? " $sep " . $term->name : '' );
		}

		return $title;
	}

	/**
	 * Build an xHTML list of terms when the post have custom taxonomy.
	 *
	 * @since 1.0.0
	 *
	 * @param string      $content content of the content or excerpt.
	 * @param string      $type    content, excerpt or arbitrary selector.
	 * @param string      $tax     taxonomy slug for arbitrary call (optional).
	 * @param string|null $post_type post type.
	 * @return string
	 */
	public static function taxonomy_filter( $content, $type, $tax = '', $post_type = null ) {
		global $post;

		if ( is_null( $post_type ) && ! isset( $post->post_type ) ) {
			return $content;
		}

		$p_type = ( is_null( $post_type ) ? $post->post_type : $post_type );

		$options = get_option( OPTION_STAXO );
		if ( ! isset( $options['taxonomies'] ) || ! is_array( $options['taxonomies'] ) ) {
			return $content;
		}

		$output = '';

		foreach ( (array) $options['taxonomies'] as $taxonomy ) {
			$slug = $taxonomy['name'];
			// bypass if we want only a specific taxonomy and this isn't it.
			if ( '' !== $tax && $tax !== $slug ) {
				continue;
			}
			// Does the post_type uses this taxonomy.
			if ( ( 'arbitrary' === $type || isset( $taxonomy['auto'] ) ) && ( ! empty( $taxonomy['objects'] ) ) && in_array( $p_type, $taxonomy['objects'], true ) ) {
				if ( 'both' === $taxonomy['auto'] || $type === $taxonomy['auto'] || 'arbitrary' === $type ) {
					// Migration case - Not updated yet.
					if ( ! array_key_exists( 'st_before', $taxonomy ) ) {
						$taxonomy['st_before'] = $taxonomy['labels']['name'];
						$taxonomy['st_sep']    = '';
						$taxonomy['st_after']  = '';
					}
					// Simple text (no HTML) or html tags. Spaces at either end are allowed in simple text.
					$simple = ( false === strpos( $taxonomy['st_before'] . ( isset( $taxonomy['st_sep'] ) ? $taxonomy['st_sep'] : '' ) . $taxonomy['st_after'], '<' ) );
					if ( $simple ) {
						if ( ! empty( $taxonomy['st_before'] ) && ' ' !== substr( $taxonomy['st_before'], -1 ) ) {
							$prefix = $taxonomy['st_before'] . ' ';
						} else {
							$prefix = $taxonomy['st_before'];
						}
						if ( empty( $taxonomy['st_sep'] ) ) {
							$sep = ', ';
						} else {
							$sep = $taxonomy['st_sep'];
						}
						if ( ! empty( $taxonomy['st_after'] ) && ' ' !== substr( $taxonomy['st_after'], 0, 1 ) ) {
							$suffix = ' ' . $taxonomy['st_after'];
						} else {
							$suffix = $taxonomy['st_after'];
						}
						// Plain text: escape it for HTML.
						$prefix = esc_html( $prefix );
						$sep    = esc_html( $sep );
						$suffix = esc_html( $suffix );
					} else {
						// HTML: allow what a post may contain (as when the settings are saved).
						$prefix = wp_kses_post( $taxonomy['st_before'] );
						if ( empty( $taxonomy['st_sep'] ) ) {
							$sep = ', ';
						} else {
							$sep = wp_kses_post( $taxonomy['st_sep'] );
						}
						$suffix = wp_kses_post( $taxonomy['st_after'] );
					}
					$terms = get_the_term_list( $post->ID, $slug, $prefix, $sep, $suffix );
					if ( ! empty( $terms ) ) {
						$output .= "\t" . '<div class="taxonomy-' . esc_attr( $slug ) . ' wp-block-post-terms">' . $terms . "</div>\n";
					} else {
						// On migration and before update, no value in 'not_found'.
						$notfound = ( isset( $taxonomy['labels']['not_found'] ) ? $taxonomy['labels']['not_found'] : __( 'No Terms found', 'simple-taxonomy-refreshed' ) );
						$output  .= "\t" . '<!-- Taxonomy : ' . esc_html( $slug . ' : ' . str_replace( '--', '- -', $notfound ) ) . ' -->' . "\n";
					}
				}
			}
		}

		if ( ! empty( $output ) ) {
			$content .= '<div class="simple-taxonomy">' . "\n" . $output . "\n" . '</div>' . "\n";
		}

		return $content;
	}

	/**
	 * Meta function for call filter taxonomy with the context "content".
	 *
	 * @since 1.0.0
	 *
	 * @param string $content content of the_content.
	 * @return string
	 */
	public static function the_content( $content = '' ) {
		// Check if we're inside the main loop in a single Post.
		if ( is_singular() && in_the_loop() && is_main_query() ) {
			return self::taxonomy_filter( $content, 'content' );
		}
		return $content;
	}

	/**
	 * Meta function for call filter taxonomy with the context "excerpt".
	 *
	 * @since 1.0.0
	 *
	 * @param string $content content of the_excerpt.
	 * @return string
	 */
	public static function the_excerpt( $content = '' ) {
		// Check if we're inside the main loop in a single Post.
		if ( is_singular() && in_the_loop() && is_main_query() ) {
			return self::taxonomy_filter( $content, 'excerpt' );
		}
		return $content;
	}

	/**
	 * Meta function for call filter taxonomy with arbitrary context.
	 *
	 * @since 2.2.0
	 *
	 * @param array $atts shortcode attributes (not currently used).
	 * @return string
	 */
	public static function the_terms( $atts = array() ) {
		$tax = shortcode_atts(
			array(
				'tax' => '',
			),
			$atts
		);
		// Check if we're inside the main loop in a single Post.
		if ( is_singular() && in_the_loop() && is_main_query() ) {
			return self::taxonomy_filter( '', 'arbitrary', $tax['tax'] );
		}
		return '';
	}

	/**
	 * Meta function for call filter taxonomy from blocks.
	 *
	 * @since 3.4.0
	 *
	 * @param array  $attributes block attributes.
	 * @param string $content    block content.
	 * @return string
	 */
	public static function block_terms( $attributes, $content ) {
		$tax = shortcode_atts(
			array(
				'tax' => '',
			),
			$attributes
		);

		$output = self::taxonomy_filter( $content, 'arbitrary', $tax['tax'] );

		// In one of this plugin's blocks, wrap the output with the block's display attributes.
		$wrapper = self::get_block_attributes();
		if ( '' !== $wrapper ) {
			$output = '<div ' . $wrapper . '>' . $output . '</div>';
		}
		return $output;
	}

	/**
	 * Block wrapper attributes.
	 *
	 * The rendering code may be called outside the context of one of this plugin's blocks
	 * (for example directly, or while another dynamic block such as core/post-content renders).
	 *
	 * @since 4.0.0
	 *
	 * @return string the block wrapper attributes if one of this plugin's blocks is rendering, otherwise empty.
	 */
	public static function get_block_attributes(): string {
		// $block_to_render is set while any dynamic block renders, so check it is ours.
		$block = WP_Block_Supports::$block_to_render;
		if ( ! is_array( $block ) || 0 !== strpos( (string) ( $block['blockName'] ?? '' ), 'simple-taxonomy-refreshed/' ) ) {
			return '';
		}

		return get_block_wrapper_attributes();
	}

	/**
	 * Get taxonomy names for selection (use cache).
	 *
	 * @return array Taxonomy names for documents
	 * @since 2.2.0
	 */
	public static function get_taxonomies() {
		$taxonomies = wp_cache_get( 'staxo_terms' );

		if ( false === $taxonomies ) {
			$taxonomies = array();
			// build and create cache entry.
			$options = get_option( OPTION_STAXO );
			if ( isset( $options['taxonomies'] ) && is_array( $options['taxonomies'] ) ) {
				foreach ( (array) $options['taxonomies'] as $taxonomy ) {
					if ( (bool) $taxonomy['public'] && (bool) $taxonomy['show_in_rest'] ) {
						$taxonomies[ $taxonomy['name'] ] = ( empty( $taxonomy['labels']['name'] ) ? $taxonomy['name'] : $taxonomy['labels']['name'] );
					}
				}

				asort( $taxonomies );
			}

			wp_cache_set( 'staxo_terms', $taxonomies );
		}

		return $taxonomies;
	}

	/**
	 * Register terms block.
	 *
	 * @since 2.2.0
	 */
	public function staxo_terms_block() {
		$block_dir = dirname( __DIR__ ) . '/build/blocks/staxo-terms';

		// integrate the render callback into the parameters.
		add_filter( 'block_type_metadata_settings', array( $this, 'update_settings' ), 10, 2 );

		register_block_type_from_metadata( $block_dir );

		// Attach the taxonomy data to the editor script.
		// WordPress auto-generates the script handle from the block name by converting slashes to hyphens.
		// Block name: simple-taxonomy-refreshed/staxo-terms → handle: simple-taxonomy-refreshed-staxo-terms-script .
		$script_handle = 'simple-taxonomy-refreshed-staxo-terms-editor-script';
		$taxonomies    = self::get_taxonomies();

		wp_add_inline_script(
			$script_handle,
			'const staxo_post = ' . wp_json_encode( $taxonomies ),
			'before'
		);
	}

	/**
	 * Function for call filter taxonomy.
	 *
	 * @param array $settings Block register settings.
	 * @param array $metadata Block metadata.
	 * @return array
	 */
	public function update_settings( $settings, $metadata ) {
		// Only add render callback for this specific block.
		if ( 'simple-taxonomy-refreshed/staxo-terms' === $metadata['name'] ) {
			$settings['render_callback'] = array( $this, 'block_terms' );
			// Translate title and description from block.json.
			$settings['title']       = __( 'Display Post Terms', 'simple-taxonomy-refreshed' );
			$settings['description'] = __( 'Display the Post Terms for Added Taxonomies.', 'simple-taxonomy-refreshed' );
		}
		return $settings;
	}

	/**
	 * Meta function for call filter taxonomy.
	 *
	 * @param string $the_list All of the RSS post categories.
	 * @param string $type     Type of feed. Possible values include 'rss2', 'atom'.
	 *                         Default 'rss2'.
	 * @return string
	 */
	public static function the_category_feed( $the_list, $type ) {
		global $post;

		if ( ! isset( $post->post_type ) ) {
			return $the_list;
		}

		$options = get_option( OPTION_STAXO );
		if ( ! isset( $options['taxonomies'] ) || ! is_array( $options['taxonomies'] ) ) {
			return $the_list;
		}

		$new_list = '';
		$filter   = 'rss';
		if ( 'atom' === $type ) {
			$filter = 'raw';
		}

		foreach ( (array) $options['taxonomies'] as $taxonomy ) {
			// Does the post_type uses this taxonomy.
			if ( isset( $taxonomy['st_feed'] ) && (bool) $taxonomy['st_feed'] && ( ! empty( $taxonomy['objects'] ) ) && in_array( $post->post_type, $taxonomy['objects'], true ) ) {

				$terms      = get_the_terms( $post->ID, $taxonomy['name'] );
				$term_names = array();

				if ( ! empty( $terms ) ) {
					foreach ( (array) $terms as $term ) {
						$term_names[] = sanitize_term_field( 'name', $term->name, $term->term_id, $taxonomy['name'], $filter );
					}
				}

				$term_names = array_unique( $term_names );

				foreach ( $term_names as $term_name ) {
					if ( 'rdf' === $type ) {
						$new_list .= "\t\t<dc:subject><![CDATA[$term_name]]></dc:subject>\n";
					} elseif ( 'atom' === $type ) {
						$new_list .= sprintf( '<%1$s scheme="%2$s" term="%3$s" />', esc_attr( $taxonomy['name'] ), esc_attr( get_bloginfo_rss( 'url' ) ), esc_attr( $term_name ) );
					} else {
						// phpcs:ignore Squiz.Strings.DoubleQuoteUsage
						$new_list .= "\t\t<" . esc_attr( $taxonomy['name'] ) . "><![CDATA[" . html_entity_decode( $term_name, ENT_COMPAT, get_option( 'blog_charset' ) ) . "]]></" . esc_attr( $taxonomy['name'] ) . ">\n";
					}
				}
			}
		}

		return $the_list . $new_list;
	}

	/**
	 * Prepare the dropdown filter args.
	 *
	 * @since 1.3.0
	 *
	 * @param array $taxonomy The current taxonomy structure.
	 */
	public static function prepare_filter_args( &$taxonomy ) {
		$query_var = ( empty( $taxonomy['query_var'] ) ? $taxonomy['name'] : $taxonomy['query_var'] );
		$args      = array(
			'taxonomy'        => $taxonomy['name'],
			'show_option_all' => $taxonomy['labels']['all_items'],
			'orderby'         => 'name',
			'order'           => 'ASC',
			'show_count'      => ! empty( $taxonomy['st_adm_count'] ),
			'hide_empty'      => ! empty( $taxonomy['st_adm_h_e'] ),
			'hide_if_empty'   => ! empty( $taxonomy['st_adm_h_i_e'] ),
			'selected'        => filter_input( INPUT_GET, $query_var, FILTER_SANITIZE_FULL_SPECIAL_CHARS ),
			'hierarchical'    => ! empty( $taxonomy['st_adm_hier'] ),
			'name'            => $query_var,
			'value_field'     => 'slug',
		);
		return $args;
	}

	/**
	 * Output one admin list filter dropdown, with a label for screen readers.
	 *
	 * WordPress gives its own category filter a hidden label ("Filter by category"); without
	 * one the dropdown has no accessible name.
	 *
	 * @since 4.0.1
	 *
	 * @param array $taxonomy taxonomy settings (as prepare_filter_args()).
	 * @return void
	 */
	private static function dropdown_filter( $taxonomy ) {
		$args         = self::prepare_filter_args( $taxonomy );
		$args['id']   = $args['name'];
		$args['echo'] = false;
		$dropdown     = wp_dropdown_categories( $args );
		if ( empty( $dropdown ) ) {
			// Nothing to filter by (hide if empty).
			return;
		}
		$tax_obj = get_taxonomy( $taxonomy['name'] );
		if ( $tax_obj && ! empty( $tax_obj->labels->filter_by_item ) ) {
			$label = $tax_obj->labels->filter_by_item;
		} else {
			$label = sprintf(
				// translators: %s is the taxonomy name (its singular label).
				__( 'Filter by %s', 'simple-taxonomy-refreshed' ),
				( $tax_obj ? $tax_obj->labels->singular_name : $taxonomy['name'] )
			);
		}
		echo '<label class="screen-reader-text" for="' . esc_attr( $args['id'] ) . '">' . esc_html( $label ) . '</label>';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup built by wp_dropdown_categories().
		echo $dropdown;
	}

	/**
	 * Manage the dropdown filters.
	 *
	 * @since 1.3.0
	 *
	 * @param string $post_type The current post type.
	 */
	public static function manage_filters( $post_type ) {
		$options = get_option( OPTION_STAXO );
		if ( isset( $options['taxonomies'] ) && is_array( $options['taxonomies'] ) ) {
			foreach ( (array) $options['taxonomies'] as $taxonomy ) {
				// Have we upgraded the taxonomy?
				if ( ! array_key_exists( 'st_adm_types', $taxonomy ) ) {
					continue;
				}
				// Does the post_type use this taxonomy and we want it.
				if ( ! in_array( $post_type, (array) $taxonomy['st_adm_types'], true ) ) {
					continue;
				}
				// Add the filter.
				self::dropdown_filter( $taxonomy );
			}
		}
		// External taxonomies.
		if ( isset( $options['externals'] ) && is_array( $options['externals'] ) ) {
			foreach ( (array) $options['externals'] as $taxonomy ) {
				// Have we upgraded the taxonomy?
				if ( ! array_key_exists( 'st_adm_types', $taxonomy ) ) {
					continue;
				}
				// Does the post_type use this taxonomy and we want it.
				if ( ! in_array( $post_type, (array) $taxonomy['st_adm_types'], true ) ) {
					continue;
				}
				// Add fields from the defined taxonomy (it may not be registered).
				$tax_obj = get_taxonomy( $taxonomy['name'] );
				if ( false === $tax_obj ) {
					continue;
				}
				$taxonomy['query_var']           = $tax_obj->query_var;
				$taxonomy['labels']['all_items'] = $tax_obj->labels->all_items;
				// Add the filter.
				self::dropdown_filter( $taxonomy );
			}
		}
	}

	/**
	 * Create custom filter for taxonomy and put in cache.
	 *
	 * @since 1.1
	 * @param string $taxonomy the taxonomy slug.
	 * @return array the query modification
	 */
	public static function term_count_sel_cache( $taxonomy ) {
		$tax_details = get_transient( 'staxo_sel_' . $taxonomy );

		if ( false === $tax_details ) {
			$options = get_option( OPTION_STAXO );
			if ( isset( $options['taxonomies'] ) && is_array( $options['taxonomies'] ) && isset( $options['taxonomies'][ $taxonomy ] ) ) {
				$source = 'taxonomies'; // Drop through.
			} elseif ( isset( $options['externals'] ) && is_array( $options['externals'] ) && isset( $options['externals'][ $taxonomy ] ) ) {
				$source = 'externals'; // Drop through.
			} else {
				$tax_details = array(
					'statuses' => array(),  // empty means pass though values.
				);
				set_transient( 'staxo_sel_' . $taxonomy, $tax_details, ( WP_DEBUG ? 10 : HOUR_IN_SECONDS ) );

				return $tax_details;
			}

			$taxo     = $options[ $source ][ $taxonomy ];
			$tax_obj  = get_taxonomy( $taxonomy );
			$callback = ( false === $tax_obj ? '' : $tax_obj->update_count_callback );
			$statuses = array();
			if ( ( self::counts_by_post_status( $callback ) || ! empty( $taxo['st_cb_override'] ) ) && isset( $taxo['st_cb_type'] ) ) {
				switch ( $taxo['st_cb_type'] ) {
					case '1':
						$statuses = get_post_stati();
						// trash, inherit and auto-draft to be excluded.
						unset( $statuses['trash'] );
						unset( $statuses['inherit'] );
						unset( $statuses['auto-draft'] );
						break;
					case '2':
						if ( ! empty( $taxo['st_cb_pub'] ) ) {
							$statuses[] = 'publish';
						}
						if ( ! empty( $taxo['st_cb_fut'] ) ) {
							$statuses[] = 'future';
						}
						if ( ! empty( $taxo['st_cb_dft'] ) ) {
							$statuses[] = 'draft';
						}
						if ( ! empty( $taxo['st_cb_pnd'] ) ) {
							$statuses[] = 'pending';
						}
						if ( ! empty( $taxo['st_cb_prv'] ) ) {
							$statuses[] = 'private';
						}
						if ( ! empty( $taxo['st_cb_tsh'] ) ) {
							$statuses[] = 'trash';
						}
						break;
					default:
						break; // leave empty.
				}

				/**
				 * Filter to manage additional post_statuses for Terms Control entered on the screen.
				 *
				 * @param  array  $statuses standard post_statuses entered via screen.
				 * @param  string $taxonomy taxonomy name.
				 * @return array  $types    post_status slugs to be controlled.
				 */
				$statuses = apply_filters( 'staxo_term_count_statuses', $statuses, $taxonomy );
			}

			$tax_details = array(
				'statuses' => $statuses,
			);

			set_transient( 'staxo_sel_' . $taxonomy, $tax_details, ( WP_DEBUG ? 10 : HOUR_IN_SECONDS ) );
		}

		return $tax_details;
	}

	/**
	 * Count functions of external taxonomies replaced by apply_count_overrides(), keyed by taxonomy.
	 *
	 * @var array
	 */
	private static $replaced_count_callbacks = array();

	/**
	 * Use this plugin's Term Count options for external taxonomies that have a count function
	 * of their own, where the user ticked "use these options" (st_cb_override).
	 *
	 * The taxonomy's count function is replaced by WordPress's standard _update_post_term_count(),
	 * which applies the post statuses chosen. Run late (init_2) so taxonomies registered by other
	 * plugins exist.
	 *
	 * @since 4.0.0
	 *
	 * @param mixed $options plugin settings.
	 * @return void
	 */
	private static function apply_count_overrides( $options ) {
		if ( ! isset( $options['externals'] ) || ! is_array( $options['externals'] ) ) {
			return;
		}
		foreach ( $options['externals'] as $key => $args ) {
			if ( empty( $args['st_cb_override'] ) || empty( $args['st_cb_type'] ) ) {
				continue;
			}
			$tax_obj = get_taxonomy( $key );
			if ( $tax_obj instanceof WP_Taxonomy && ! self::counts_by_post_status( $tax_obj->update_count_callback ) ) {
				self::$replaced_count_callbacks[ $key ] = $tax_obj->update_count_callback;
				$tax_obj->update_count_callback         = '_update_post_term_count';
			}
		}
	}

	/**
	 * The count function a taxonomy was registered with, before any replacement by apply_count_overrides().
	 *
	 * @since 4.0.0
	 *
	 * @param string $taxonomy taxonomy name.
	 * @return mixed callback ('' when none).
	 */
	public static function original_count_callback( $taxonomy ) {
		$tax_obj = get_taxonomy( $taxonomy );
		if ( false === $tax_obj ) {
			return '';
		}
		if ( isset( self::$replaced_count_callbacks[ $taxonomy ] ) && '_update_post_term_count' === $tax_obj->update_count_callback ) {
			return self::$replaced_count_callbacks[ $taxonomy ];
		}
		return $tax_obj->update_count_callback;
	}

	/**
	 * Whether a taxonomy with this update count callback counts its terms through
	 * _update_post_term_count(), which applies the 'update_post_term_count_statuses'
	 * filter, so the Term Count options of this plugin take effect.
	 *
	 * True for no callback (WordPress then uses _update_post_term_count() for post types)
	 * and for _update_post_term_count() itself, which categories and tags use. Any other
	 * callback counts in its own way, so the options are not applied.
	 *
	 * @since 4.0.0
	 *
	 * @param mixed $callback update_count_callback of the taxonomy.
	 * @return bool
	 */
	public static function counts_by_post_status( $callback ) {
		return ( empty( $callback ) || '_update_post_term_count' === $callback );
	}

	/**
	 * Modifies the term count query looking at different list of post statuses.
	 * See generally, #17548, and #38843
	 *
	 * @since 1.2.0
	 * @param string[]    $statuses  List of post statuses to include in the count. Default is 'publish'.
	 * @param WP_Taxonomy $taxonomy  Current taxonomy object.
	 * @return array
	 */
	public static function review_count_statuses( $statuses, $taxonomy ) {
		$filter = self::term_count_sel_cache( $taxonomy->name );
		if ( empty( $filter['statuses'] ) ) {
			return $statuses;
		}

		return $filter['statuses'];
	}

	/**
	 * Ensure term control cache is current..
	 *
	 * @since 2.0.0
	 *
	 * @param bool $force_refresh whether to force a refresh.
	 * @return mixed array of post_types and the term control requirements.
	 */
	public static function refresh_term_cntl_cache( $force_refresh = true ) {
		$cache_key       = 'staxo_cntl_post_types';
		$cntl_post_types = get_transient( $cache_key );

		// does cache exist.
		if ( false !== $cntl_post_types ) {
			// yes, but do we to force a refresh.
			if ( ! $force_refresh ) {
				return $cntl_post_types;
			}
			// transient exists but going to update it.
			delete_transient( $cache_key );
		}
		// reset as post_type list as empty.
		$cntl_post_types = array();
		$options         = get_option( OPTION_STAXO );
		if ( isset( $options['taxonomies'] ) && is_array( $options['taxonomies'] ) ) {
			foreach ( (array) $options['taxonomies'] as $taxonomy ) {

				// Identify if term count control limits wanted.
				if ( isset( $taxonomy['st_cc_type'] ) && 0 < $taxonomy['st_cc_type'] ) {
					// Every control level is cached: notification only (0) gives notices and radio buttons;
					// 1 and 2 also check the terms when the post is saved.
					if ( isset( $taxonomy['st_cc_hard'] ) ) {
						// potentially add to post types list.
						if ( ! empty( $taxonomy['objects'] ) ) {
							$cc_post_types = ( isset( $taxonomy['st_cc_types'] ) && ! empty( $taxonomy['st_cc_types'] ) ? (array) $taxonomy['st_cc_types'] : $taxonomy['objects'] );
							foreach ( $taxonomy['objects'] as $post_type ) {
								// check the post type is in the list.
								if ( in_array( $post_type, $cc_post_types, true ) ) {
									$cntl_post_types[ $post_type ][ $taxonomy['name'] ] = array(
										'st_cc_type'   => (int) $taxonomy['st_cc_type'],
										'st_cc_hard'   => (int) $taxonomy['st_cc_hard'],
										'st_cc_umin'   => $taxonomy['st_cc_umin'],
										'st_cc_min'    => (int) $taxonomy['st_cc_min'],
										'st_cc_umax'   => $taxonomy['st_cc_umax'],
										'st_cc_max'    => (int) $taxonomy['st_cc_max'],
										'show_in_rest' => $taxonomy['show_in_rest'],
										'rest_base'    => ( empty( $taxonomy['rest_base'] ) ? $taxonomy['name'] : $taxonomy['rest_base'] ),
										'label_name'   => $taxonomy['labels']['name'],
										'hierarchical' => (bool) $taxonomy['hierarchical'],
										'no_term'      => ( array_key_exists( 'no_term', $taxonomy['labels'] ) ? $taxonomy['labels']['no_term'] : __( 'No term', 'simple-taxonomy-refreshed' ) ),
									);
								}
							}
						}
					}
				}
			}
		}

		if ( isset( $options['externals'] ) && is_array( $options['externals'] ) ) {
			foreach ( (array) $options['externals'] as $key => $taxonomy ) {

				// Identify if term count control limits wanted.
				if ( isset( $taxonomy['st_cc_type'] ) && 0 < $taxonomy['st_cc_type'] ) {
					// Every control level is cached: notification only (0) gives notices and radio buttons;
					// 1 and 2 also check the terms when the post is saved.
					if ( isset( $taxonomy['st_cc_hard'] ) ) {
						// need to get some properties from external taxonomy.
						$tax_obj = get_taxonomy( $key );
						if ( false === $tax_obj ) {
							// Not registered (yet); nothing to control.
							continue;
						}
						$taxonomy['objects'] = (array) $tax_obj->object_type;
						// Settings saved by earlier versions may lack fields the form did not send (disabled minimum or maximum).
						$taxonomy = array_merge(
							array(
								'st_cc_umin' => 0,
								'st_cc_min'  => 0,
								'st_cc_umax' => 0,
								'st_cc_max'  => 0,
							),
							$taxonomy
						);
						// add to post types list.
						if ( ! empty( $taxonomy['objects'] ) ) {
							$cc_post_types = ( isset( $taxonomy['st_cc_types'] ) && ! empty( $taxonomy['st_cc_types'] ) ? (array) $taxonomy['st_cc_types'] : $taxonomy['objects'] );
							foreach ( $taxonomy['objects'] as $post_type ) {
								// check the post type is in the list.
								if ( in_array( $post_type, $cc_post_types, true ) ) {
									$cntl_post_types[ $post_type ][ $key ] = array(
										'st_cc_type'   => (int) $taxonomy['st_cc_type'],
										'st_cc_hard'   => (int) $taxonomy['st_cc_hard'],
										'st_cc_umin'   => $taxonomy['st_cc_umin'],
										'st_cc_min'    => (int) $taxonomy['st_cc_min'],
										'st_cc_umax'   => $taxonomy['st_cc_umax'],
										'st_cc_max'    => (int) $taxonomy['st_cc_max'],
										'show_in_rest' => $tax_obj->show_in_rest,
										'rest_base'    => ( empty( $tax_obj->rest_base ) ? $tax_obj->name : $tax_obj->rest_base ),
										'label_name'   => $tax_obj->labels->name,
										'hierarchical' => $tax_obj->hierarchical,
										'no_term'      => __( 'No term', 'simple-taxonomy-refreshed' ),
									);
								}
							}
						}
					}
				}
			}
		}
		set_transient( $cache_key, $cntl_post_types, WEEK_IN_SECONDS );

		return $cntl_post_types;
	}

	/**
	 * Get array fields for CPT object.
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	public static function get_taxonomy_default_fields() {
		return array(
			'name'                     => '',
			'description'              => '',
			'labels'                   => array(),
			'public'                   => 1,
			'publicly_queryable'       => 1,
			'hierarchical'             => 0,
			'show_ui'                  => 1,
			'show_in_menu'             => 1,
			'show_in_nav_menus'        => 1,
			'show_tagcloud'            => 1,
			'show_in_quick_edit'       => 1,
			'show_admin_column'        => 1,
			'capabilities'             => array(),
			'rewrite'                  => 0,
			'query_var'                => '',
			'update_count_callback'    => '',
			'show_in_rest'             => 1,
			'rest_base'                => '',
			'rest_namespace'           => '',
			'rest_controller_class'    => '',
			'sort'                     => 0,
			// Specific to plugin.
			'objects'                  => array(),
			'auto'                     => 'none',
			'st_before'                => '',
			'st_sep'                   => ', ',
			'st_after'                 => '',
			'st_slug'                  => '',
			'st_with_front'            => 1,
			'st_hierarchical'          => 1,
			'st_ep_mask'               => '',
			'st_show_in_graphql'       => 0,
			'st_graphql_single'        => '',
			'st_graphql_plural'        => '',
			'st_update_count_callback' => '',
			'st_meta_box_cb'           => '',
			'st_meta_box_sanitize_cb'  => '',
			'st_args'                  => '',
			'st_adm_types'             => array(),
			'st_adm_hier'              => 0,
			'st_adm_depth'             => 0,
			'st_adm_count'             => 0,
			'st_adm_h_e'               => 0,
			'st_adm_h_i_e'             => 0,
			'st_cb_type'               => 0,
			'st_cb_pub'                => 0,
			'st_cb_fut'                => 0,
			'st_cb_dft'                => 0,
			'st_cb_pnd'                => 0,
			'st_cb_prv'                => 0,
			'st_cb_tsh'                => 0,
			'st_cb_override'           => 0,
			'st_cc_type'               => 0,
			'st_cc_types'              => array(),
			'st_cc_hard'               => 0,
			'st_cc_umin'               => 0,
			'st_cc_umax'               => 0,
			'st_cc_min'                => 0,
			'st_cc_max'                => 0,
			'st_feed'                  => 0,
			'st_dft_name'              => '',
			'st_dft_slug'              => '',
			'st_dft_desc'              => '',
			'metabox'                  => 'default',  // compatibility.
		);
	}

	/**
	 * Get array label fields for CPT object.
	 *
	 * @since 1.0.0
	 *
	 * @param int $hier set of default parameters wanted.
	 * @return array
	 */
	public static function get_taxonomy_default_labels( $hier = 1 ) {
		// These labels us the default WP name domains so that translations are automatically done.
		return self::$wp_default_labels[ $hier ];
	}

	/**
	 * Get array capability fields for CPT object.
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	public static function get_taxonomy_default_capabilities() {
		return array(
			'manage_terms' => 'manage_categories',
			'edit_terms'   => 'manage_categories',
			'delete_terms' => 'manage_categories',
			'assign_terms' => 'edit_posts',
		);
	}

	/**
	 * Get WP default labels for either hierarchical or non-hierarhical.
	 *
	 * @since 2.0.0
	 *
	 * @param bool $hier set of default parameters wanted.
	 * @return void
	 */
	private static function get_wp_default_labels_set( $hier ) {
		// get set of labels.
		$set = new WP_Taxonomy(
			'set_dflt',
			array(),
			array(
				'hierarchical' => $hier,
			)
		);
		get_taxonomy_labels( $set );
		// empty labels based on the specific taxonomy slug.
		$labels                   = (array) $set->labels;
		$labels['name']           = '';
		$labels['menu_name']      = '';
		$labels['name_admin_bar'] = '';

		// label used for No term with radio.
		$labels['no_term'] = __( 'No term', 'simple-taxonomy-refreshed' );

		self::$wp_default_labels[ (int) $hier ] = (array) $labels;
		// PHP 8 does not allow array-map operations on null elements.
		foreach ( (array) $labels as $key => $label ) {
			if ( is_null( $label ) ) {
				self::$wp_decoded_labels[ (int) $hier ][ $key ] = null;
			} else {
				self::$wp_decoded_labels[ (int) $hier ][ $key ] = html_entity_decode( $label, ENT_QUOTES );
			}
		}
	}

	/**
	 * Get WP default labels.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public static function get_wp_default_labels() {
		// get tag (non_hierarchical) labels.
		self::get_wp_default_labels_set( false );

		// get category (hierarchical) labels.
		self::get_wp_default_labels_set( true );
	}
}
