<?php
/**
 * Simple Taxonomy Admin Move class file.
 *
 * @package simple-taxonomy-refreshed
 * @author Neil James
 */

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Silence is golden.' );
}

/**
 * Terms Move: move terms to another taxonomy, with their posts.
 *
 * @package simple-taxonomy-refreshed
 * @since 4.1.0
 */
class SimpleTaxonomyRefreshed_Admin_Move {
	const MOVE_SLUG = 'staxo_move';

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
			self::$instance = new SimpleTaxonomyRefreshed_Admin_Move();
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
		add_submenu_page( SimpleTaxonomyRefreshed_Admin::ADMIN_SLUG, __( 'Terms Move', 'simple-taxonomy-refreshed' ), __( 'Terms Move', 'simple-taxonomy-refreshed' ), 'manage_options', self::MOVE_SLUG, array( __CLASS__, 'page_move' ) );

		// help text.
		add_action( 'load-taxonomies_page_' . self::MOVE_SLUG, array( __CLASS__, 'add_help_tab' ) );
	}

	/**
	 * Whether the user may move terms out of a taxonomy.
	 *
	 * @param WP_Taxonomy $taxonomy taxonomy.
	 * @return bool
	 */
	public static function can_move_from( $taxonomy ) {
		return current_user_can( $taxonomy->cap->manage_terms ) && current_user_can( $taxonomy->cap->edit_terms ) && current_user_can( $taxonomy->cap->delete_terms );
	}

	/**
	 * Whether the user may move terms into a taxonomy.
	 *
	 * @param WP_Taxonomy $taxonomy taxonomy.
	 * @return bool
	 */
	public static function can_move_to( $taxonomy ) {
		return current_user_can( $taxonomy->cap->edit_terms ) && current_user_can( $taxonomy->cap->assign_terms );
	}

	/**
	 * Work out what will happen to each term.
	 *
	 * A term keeps its parent if that is moved too, otherwise it goes under its nearest ancestor that is moved,
	 * or to the top level. A term that the new taxonomy already has (same slug, or same name under the same
	 * parent) is merged into that one.
	 *
	 * @param int[]  $ids  terms to move.
	 * @param string $from taxonomy they are in.
	 * @param string $to   taxonomy to move them to.
	 * @return array<int, array{term: WP_Term, level: int, parent: int, merge: int}> keyed by term id, parents first. "parent" is a term
	 *                     being moved; "merge" is an existing term of the new taxonomy; both 0 if none.
	 */
	public static function plan( $ids, $from, $to ) {
		$hierarchical = is_taxonomy_hierarchical( $from ) && is_taxonomy_hierarchical( $to );

		$slugs = array();
		$names = array();
		foreach ( SimpleTaxonomyRefreshed_Admin_Terms::ordered( $to ) as $id => $item ) {
			$slugs[ $item['term']->slug ] = $id;
			$names[ ( $hierarchical ? $item['term']->parent : 0 ) . '|' . strtolower( $item['term']->name ) ] = $id;
		}

		$plan = array();
		foreach ( SimpleTaxonomyRefreshed_Admin_Terms::ordered( $from ) as $id => $item ) {
			if ( ! in_array( $id, $ids, true ) ) {
				continue;
			}
			$term   = $item['term'];
			$parent = 0;
			if ( $hierarchical ) {
				foreach ( get_ancestors( $id, $from, 'taxonomy' ) as $ancestor ) {
					if ( isset( $plan[ $ancestor ] ) ) {
						$parent = (int) $ancestor;
						break;
					}
				}
			}

			$merge = ( $slugs[ $term->slug ] ?? 0 );
			// A parent that is itself new cannot have a child with this name yet.
			if ( 0 === $merge && ( 0 === $parent || $plan[ $parent ]['merge'] > 0 ) ) {
				$merge = ( $names[ ( 0 === $parent ? 0 : $plan[ $parent ]['merge'] ) . '|' . strtolower( $term->name ) ] ?? 0 );
			}
			$plan[ $id ] = array(
				'term'   => $term,
				'level'  => ( 0 === $parent ? 0 : $plan[ $parent ]['level'] + 1 ),
				'parent' => $parent,
				'merge'  => $merge,
			);
		}

		return $plan;
	}

	/**
	 * The Terms Control limits of a taxonomy.
	 *
	 * @param string $taxonomy taxonomy name.
	 * @return array{type: int, min: int, max: int|null, types: string[]}|null null when there are none.
	 */
	private static function limits( $taxonomy ) {
		$options = get_option( OPTION_STAXO );
		$parms   = ( $options['taxonomies'][ $taxonomy ] ?? ( $options['externals'][ $taxonomy ] ?? null ) );
		if ( ! is_array( $parms ) || empty( $parms['st_cc_type'] ) ) {
			return null;
		}

		return array(
			'type'  => (int) $parms['st_cc_type'],
			'min'   => ( empty( $parms['st_cc_umin'] ) ? 0 : (int) ( $parms['st_cc_min'] ?? 0 ) ),
			'max'   => ( empty( $parms['st_cc_umax'] ) ? null : (int) ( $parms['st_cc_max'] ?? 0 ) ),
			'types' => ( empty( $parms['st_cc_types'] ) ? (array) get_taxonomy( $taxonomy )->object_type : (array) $parms['st_cc_types'] ),
		);
	}

	/**
	 * Whether the Terms Control limits of a taxonomy apply to a post.
	 *
	 * @param WP_Post    $post   post.
	 * @param array|null $limits result of limits().
	 * @return bool
	 */
	private static function limited( $post, $limits ) {
		if ( null === $limits || ! in_array( $post->post_type, $limits['types'], true ) ) {
			return false;
		}
		if ( 1 === $limits['type'] ) {
			return in_array( $post->post_status, array( 'publish', 'future' ), true );
		}

		return ! in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true );
	}

	/**
	 * What the move does to the posts.
	 *
	 * @param array  $plan result of plan().
	 * @param string $from taxonomy the terms are in.
	 * @param string $to   taxonomy to move them to.
	 * @return array{posts: int[], types: array<string, int>, outside: array<int, string>} posts with the terms; number of these posts for
	 *               each post type that does not use the new taxonomy; and the posts taken outside the Terms Control limits, with the reason.
	 */
	public static function effect( $plan, $from, $to ) {
		$objects = ( empty( $plan ) ? array() : get_objects_in_term( array_keys( $plan ), $from ) );
		$objects = ( is_array( $objects ) ? array_values( array_unique( array_map( 'intval', $objects ) ) ) : array() );

		$from_limits = self::limits( $from );
		$to_limits   = self::limits( $to );
		$default     = SimpleTaxonomyRefreshed_Admin_Terms::default_term( $from );
		$to_types    = (array) get_taxonomy( $to )->object_type;
		$types       = array();
		$outside     = array();
		foreach ( array_chunk( $objects, 200 ) as $chunk ) {
			_prime_post_caches( $chunk, false, false );
			foreach ( $chunk as $object_id ) {
				$post = get_post( $object_id );
				if ( ! $post instanceof WP_Post ) {
					continue;
				}
				if ( ! in_array( $post->post_type, $to_types, true ) ) {
					$types[ $post->post_type ] = ( $types[ $post->post_type ] ?? 0 ) + 1;
				}

				$check_from = self::limited( $post, $from_limits ) && $from_limits['min'] > 0;
				$check_to   = self::limited( $post, $to_limits ) && null !== $to_limits['max'];
				if ( ! $check_from && ! $check_to ) {
					continue;
				}
				$terms = wp_get_object_terms( $object_id, $from, array( 'fields' => 'ids' ) );
				$terms = ( is_array( $terms ) ? array_map( 'intval', $terms ) : array() );
				$moved = array_intersect( $terms, array_keys( $plan ) );
				if ( $check_from ) {
					$left = count( $terms ) - count( $moved );
					// The default term is given to a post left without a term.
					$left = ( 0 === $left && $default > 0 ? 1 : $left );
					if ( $left < $from_limits['min'] ) {
						// translators: %1$d is the number of terms; %2$s is the taxonomy label; %3$d is the minimum number.
						$outside[ $object_id ] = sprintf( __( '%1$d in %2$s (minimum %3$d)', 'simple-taxonomy-refreshed' ), $left, get_taxonomy( $from )->label, $from_limits['min'] );
					}
				}
				if ( $check_to ) {
					$after = wp_get_object_terms( $object_id, $to, array( 'fields' => 'ids' ) );
					$after = ( is_array( $after ) ? array_map( 'intval', $after ) : array() );
					foreach ( $moved as $id ) {
						$after[] = ( $plan[ $id ]['merge'] > 0 ? $plan[ $id ]['merge'] : $id );
					}
					$number = count( array_unique( $after ) );
					if ( $number > $to_limits['max'] ) {
						// translators: %1$d is the number of terms; %2$s is the taxonomy label; %3$d is the maximum number.
						$text                  = sprintf( __( '%1$d in %2$s (maximum %3$d)', 'simple-taxonomy-refreshed' ), $number, get_taxonomy( $to )->label, $to_limits['max'] );
						$outside[ $object_id ] = ( isset( $outside[ $object_id ] ) ? $outside[ $object_id ] . '; ' : '' ) . $text;
					}
				}
			}
		}

		return array(
			'posts'   => $objects,
			'types'   => $types,
			'outside' => $outside,
		);
	}

	/**
	 * Move the terms.
	 *
	 * A term that is not merged keeps its id, slug, description, metadata and posts: only its taxonomy and parent change.
	 *
	 * @param int[]  $ids      terms to move.
	 * @param string $from     taxonomy they are in.
	 * @param string $to       taxonomy to move them to.
	 * @param bool   $redirect whether to redirect the old addresses of the terms.
	 * @return array{moved: int, merged: int, posts: int, redirects: int}
	 */
	public static function move( $ids, $from, $to, $redirect ) {
		global $wpdb;
		$ids  = array_diff( $ids, array( SimpleTaxonomyRefreshed_Admin_Terms::default_term( $from ) ) );
		$plan = self::plan( $ids, $from, $to );
		$done = array(
			'moved'     => 0,
			'merged'    => 0,
			'posts'     => 0,
			'redirects' => 0,
		);
		if ( empty( $plan ) || $from === $to ) {
			return $done;
		}

		$objects = get_objects_in_term( array_keys( $plan ), $from );
		$objects = ( is_array( $objects ) ? array_values( array_unique( array_map( 'intval', $objects ) ) ) : array() );
		$types   = array_unique( array_merge( (array) get_taxonomy( $from )->object_type, (array) get_taxonomy( $to )->object_type ) );

		// The addresses, before anything changes.
		$addresses = array();
		$replaced  = array();
		foreach ( $plan as $id => $item ) {
			$new_id = ( $item['merge'] > 0 ? $item['merge'] : $id );
			if ( $redirect ) {
				$addresses[ SimpleTaxonomyRefreshed_Redirects::address( $item['term'] ) ] = $new_id;
			}
			if ( $new_id !== $id ) {
				$replaced[ $id ] = $new_id;
			}
		}

		// Terms that stay but whose parent goes are put under their nearest ancestor that stays.
		if ( is_taxonomy_hierarchical( $from ) ) {
			foreach ( SimpleTaxonomyRefreshed_Admin_Terms::ordered( $from ) as $id => $item ) {
				if ( isset( $plan[ $id ] ) || ! isset( $plan[ $item['term']->parent ] ) ) {
					continue;
				}
				$stays = array_diff( get_ancestors( $id, $from, 'taxonomy' ), array_keys( $plan ) );
				wp_update_term( $id, $from, array( 'parent' => ( empty( $stays ) ? 0 : (int) reset( $stays ) ) ) );
			}
		}

		wp_defer_term_counting( true );
		$tt_ids = array();
		foreach ( $plan as $id => $item ) {
			$new_id = ( $item['merge'] > 0 ? $item['merge'] : $id );
			self::update_menus( $id, $from, $new_id, $to );
			if ( $item['merge'] > 0 ) {
				$with_term = get_objects_in_term( $id, $from );
				foreach ( ( is_array( $with_term ) ? $with_term : array() ) as $object_id ) {
					wp_add_object_terms( (int) $object_id, $new_id, $to );
				}
				wp_delete_term( $id, $from );
				++$done['merged'];
			} else {
				$parent = $item['parent'];
				if ( $parent > 0 && $plan[ $parent ]['merge'] > 0 ) {
					$parent = $plan[ $parent ]['merge'];
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress has no function to change the taxonomy of a term; the caches are cleared below.
				$wpdb->update(
					$wpdb->term_taxonomy,
					array(
						'taxonomy' => $to,
						'parent'   => $parent,
					),
					array( 'term_taxonomy_id' => $item['term']->term_taxonomy_id )
				);
				$tt_ids[] = (int) $item['term']->term_taxonomy_id;
				++$done['moved'];
			}
		}

		clean_term_cache( array_keys( $plan ), $from, false );
		clean_term_cache( array_keys( $plan ), $to, false );
		clean_taxonomy_cache( $from );
		clean_taxonomy_cache( $to );
		clean_object_term_cache( $objects, $types );

		// As when a term is deleted, a post left without a term gets the default term.
		$default = SimpleTaxonomyRefreshed_Admin_Terms::default_term( $from );
		if ( $default > 0 ) {
			foreach ( $objects as $object_id ) {
				$left = wp_get_object_terms( $object_id, $from, array( 'fields' => 'ids' ) );
				if ( is_array( $left ) && empty( $left ) ) {
					wp_set_object_terms( $object_id, $default, $from );
				}
			}
		}

		wp_defer_term_counting( false );
		if ( ! empty( $tt_ids ) ) {
			wp_update_term_count_now( $tt_ids, $to );
			clean_term_cache( array_keys( $plan ), $to, false );
		}

		// Redirects that led to a merged term are changed even when no new ones are wanted.
		$done['redirects'] = SimpleTaxonomyRefreshed_Redirects::add_terms( $addresses, $replaced, 'move' );
		$done['posts']     = count( $objects );

		foreach ( $plan as $id => $item ) {
			/**
			 * Fires after a term has been moved to another taxonomy with its posts.
			 *
			 * @since 4.1.0
			 *
			 * @param int    $term_id  id of the term before the move.
			 * @param int    $new_id   id of the term now: the same, unless it was merged into an existing term.
			 * @param string $from     taxonomy it was in.
			 * @param string $to       taxonomy it is in now.
			 */
			do_action( 'staxo_term_moved', $id, ( $item['merge'] > 0 ? $item['merge'] : $id ), $from, $to );
		}

		return $done;
	}

	/**
	 * Point the items of classic menus at the moved term.
	 *
	 * @param int    $id     term id.
	 * @param string $from   taxonomy it was in.
	 * @param int    $new_id new term id.
	 * @param string $to     taxonomy it is in now.
	 * @return void
	 */
	private static function update_menus( $id, $from, $new_id, $to ) {
		foreach ( wp_get_associated_nav_menu_items( $id, 'taxonomy', $from ) as $item_id ) {
			update_post_meta( $item_id, '_menu_item_object', $to );
			update_post_meta( $item_id, '_menu_item_object_id', (string) $new_id );
		}
	}

	/**
	 * Display the page: choose the taxonomies, choose the terms, check, and move.
	 *
	 * @return void
	 */
	public static function page_move() {
		echo '<div class="wrap"><h1>' . esc_html__( 'Terms Move', 'simple-taxonomy-refreshed' ) . '</h1>';

		$step = '';
		$from = '';
		$to   = '';
		if ( isset( $_POST['staxo_step'] ) ) {
			check_admin_referer( self::MOVE_SLUG );
			$step = sanitize_key( $_POST['staxo_step'] );
			$from = ( isset( $_POST['from'] ) ? sanitize_key( $_POST['from'] ) : '' );
			$to   = ( isset( $_POST['to'] ) ? sanitize_key( $_POST['to'] ) : '' );
			$ids  = ( isset( $_POST['terms'] ) ? wp_unslash( $_POST['terms'] ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- valid_ids() makes integers of them.

			$taxonomies = SimpleTaxonomyRefreshed_Admin_Terms::taxonomies();
			if ( ! isset( $taxonomies[ $from ] ) || ! isset( $taxonomies[ $to ] ) ) {
				wp_die( esc_html__( 'Invalid taxonomy.', 'simple-taxonomy-refreshed' ), '', array( 'response' => 400 ) );
			}
			if ( ! current_user_can( 'manage_options' ) || ! self::can_move_from( $taxonomies[ $from ] ) || ! self::can_move_to( $taxonomies[ $to ] ) ) {
				wp_die( esc_html__( 'You do not have the necessary permissions.', 'simple-taxonomy-refreshed' ), '', array( 'response' => 403 ) );
			}
			$ids = array_values( array_diff( SimpleTaxonomyRefreshed_Admin_Terms::valid_ids( $ids, $from ), array( SimpleTaxonomyRefreshed_Admin_Terms::default_term( $from ) ) ) );

			if ( $from === $to ) {
				self::notice( __( 'Choose two different taxonomies.', 'simple-taxonomy-refreshed' ), 'error' );
				$step = '';
			} elseif ( 'terms' !== $step && empty( $ids ) ) {
				self::notice( __( 'Choose at least one term.', 'simple-taxonomy-refreshed' ), 'error' );
				$step = 'terms';
			}

			if ( 'terms' === $step ) {
				self::step_terms( $from, $to );
			} elseif ( 'check' === $step ) {
				self::step_check( $ids, $from, $to );
			} elseif ( 'move' === $step ) {
				$effect = self::effect( self::plan( $ids, $from, $to ), $from, $to );
				if ( ! empty( $effect['outside'] ) && ! isset( $_POST['outside_ok'] ) ) {
					self::notice( __( 'Nothing has been moved, because some posts would be outside the Terms Control limits. To go ahead, tick the box to move the terms anyway.', 'simple-taxonomy-refreshed' ), 'error' );
					self::step_check( $ids, $from, $to );
				} else {
					self::step_result( self::move( $ids, $from, $to, isset( $_POST['redirect'] ) ), $to );
				}
			}
		}

		if ( '' === $step ) {
			self::step_taxonomies( $from, $to );
		}
		echo '</div>';
	}

	/**
	 * Output a notice in the page.
	 *
	 * @param string $message text (not escaped).
	 * @param string $type    notice type.
	 * @return void
	 */
	private static function notice( $message, $type ) {
		echo '<div class="notice notice-' . esc_attr( $type ) . ' inline"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * Start the form of a step.
	 *
	 * @param string $next  step it leads to.
	 * @param string $from  taxonomy the terms are in ('' when it is to be chosen).
	 * @param string $to    taxonomy to move them to.
	 * @return void
	 */
	private static function form_open( $next, $from = '', $to = '' ) {
		echo '<form action="' . esc_url( admin_url( 'admin.php?page=' . self::MOVE_SLUG ) ) . '" method="post">';
		wp_nonce_field( self::MOVE_SLUG );
		echo '<input type="hidden" name="staxo_step" value="' . esc_attr( $next ) . '" />';
		if ( '' !== $from ) {
			echo '<input type="hidden" name="from" value="' . esc_attr( $from ) . '" />';
			echo '<input type="hidden" name="to" value="' . esc_attr( $to ) . '" />';
		}
	}

	/**
	 * Say which taxonomies were chosen.
	 *
	 * @param string $from taxonomy the terms are in.
	 * @param string $to   taxonomy to move them to.
	 * @return void
	 */
	private static function chosen( $from, $to ) {
		// translators: %1$s and %2$s are taxonomy labels.
		echo '<p><strong>' . esc_html( sprintf( __( 'From %1$s to %2$s', 'simple-taxonomy-refreshed' ), get_taxonomy( $from )->label, get_taxonomy( $to )->label ) ) . '</strong></p>';
	}

	/**
	 * First step: choose the taxonomies.
	 *
	 * @param string $from taxonomy chosen before.
	 * @param string $to   taxonomy chosen before.
	 * @return void
	 */
	private static function step_taxonomies( $from, $to ) {
		echo '<p>' . esc_html__( 'Move terms from one taxonomy to another. Posts that have the terms keep them, in the new taxonomy.', 'simple-taxonomy-refreshed' ) . '</p>';
		echo '<p>' . wp_kses_post(
			sprintf(
				// translators: %s is a link to the Terms Migrate tool.
				__( 'To copy the terms without their posts, use %s.', 'simple-taxonomy-refreshed' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=' . SimpleTaxonomyRefreshed_Admin_Conversion::CONVERT_SLUG ) ) . '">' . esc_html__( 'Terms Migrate', 'simple-taxonomy-refreshed' ) . '</a>'
			)
		) . '</p>';
		self::form_open( 'terms' );
		SimpleTaxonomyRefreshed_Admin_Terms::taxonomy_select( 'from', __( 'Move terms from', 'simple-taxonomy-refreshed' ), $from, array( __CLASS__, 'can_move_from' ) );
		SimpleTaxonomyRefreshed_Admin_Terms::taxonomy_select( 'to', __( 'Move terms to', 'simple-taxonomy-refreshed' ), $to, array( __CLASS__, 'can_move_to' ) );
		submit_button( __( 'Choose terms', 'simple-taxonomy-refreshed' ) );
		echo '</form>';
	}

	/**
	 * Second step: choose the terms.
	 *
	 * @param string $from taxonomy the terms are in.
	 * @param string $to   taxonomy to move them to.
	 * @return void
	 */
	private static function step_terms( $from, $to ) {
		self::chosen( $from, $to );
		$terms = SimpleTaxonomyRefreshed_Admin_Terms::ordered( $from );
		if ( empty( $terms ) ) {
			echo '<p>' . esc_html__( 'Sorry. There are no terms in this taxonomy.', 'simple-taxonomy-refreshed' ) . '</p>';
			return;
		}
		$usage   = SimpleTaxonomyRefreshed_Admin_Terms::usage( $from );
		$default = SimpleTaxonomyRefreshed_Admin_Terms::default_term( $from );
		echo '<p>' . esc_html__( 'Tick the terms to move. Child terms are only moved if they are ticked too.', 'simple-taxonomy-refreshed' ) . '</p>';
		self::form_open( 'check', $from, $to );
		SimpleTaxonomyRefreshed_Admin_Terms::table(
			$terms,
			array(
				__( 'Slug', 'simple-taxonomy-refreshed' ) => static function ( $term ) {
					return urldecode( $term->slug );
				},
				__( 'Posts (any status)', 'simple-taxonomy-refreshed' ) => static function ( $term ) use ( $usage ) {
					return number_format_i18n( $usage[ $term->term_id ] ?? 0 );
				},
			),
			( $default > 0 ? array( $default => __( 'default term, cannot be moved', 'simple-taxonomy-refreshed' ) ) : array() )
		);
		submit_button( __( 'Check the move', 'simple-taxonomy-refreshed' ) );
		echo '</form>';
	}

	/**
	 * Third step: show what will happen and ask for confirmation.
	 *
	 * @param int[]  $ids  terms to move.
	 * @param string $from taxonomy they are in.
	 * @param string $to   taxonomy to move them to.
	 * @return void
	 */
	private static function step_check( $ids, $from, $to ) {
		$plan   = self::plan( $ids, $from, $to );
		$effect = self::effect( $plan, $from, $to );
		self::chosen( $from, $to );

		echo '<p>' . esc_html(
			sprintf(
				// translators: %s is a number of terms.
				_n( '%s term will be moved:', '%s terms will be moved:', count( $plan ), 'simple-taxonomy-refreshed' ),
				number_format_i18n( count( $plan ) )
			)
		) . '</p><ul class="ul-disc">';
		$merges = 0;
		foreach ( $plan as $item ) {
			echo '<li>' . esc_html( str_repeat( '— ', $item['level'] ) . $item['term']->name );
			if ( $item['merge'] > 0 ) {
				++$merges;
				// translators: %s is a term name.
				echo ' <strong>(' . esc_html( sprintf( __( 'will be merged into the existing term %s', 'simple-taxonomy-refreshed' ), get_term( $item['merge'], $to )->name ) ) . ')</strong>';
			}
			echo '</li>';
		}
		echo '</ul>';
		if ( $merges > 0 ) {
			echo '<p>' . esc_html__( 'The description and metadata of a merged term are deleted; those of the existing term are kept.', 'simple-taxonomy-refreshed' ) . '</p>';
		}
		if ( is_taxonomy_hierarchical( $from ) && ! is_taxonomy_hierarchical( $to ) ) {
			echo '<p>' . esc_html__( 'The new taxonomy is not hierarchical, so the terms will no longer have parents.', 'simple-taxonomy-refreshed' ) . '</p>';
		}
		echo '<p>' . esc_html(
			sprintf(
				// translators: %s is a number of posts.
				_n( '%s post has these terms (whatever its status).', '%s posts have these terms (whatever their status).', count( $effect['posts'] ), 'simple-taxonomy-refreshed' ),
				number_format_i18n( count( $effect['posts'] ) )
			)
		) . '</p>';
		$default = SimpleTaxonomyRefreshed_Admin_Terms::default_term( $from );
		if ( $default > 0 ) {
			// translators: %1$s is a taxonomy label; %2$s is a term name.
			echo '<p>' . esc_html( sprintf( __( 'Posts left without a term in %1$s will get its default term, %2$s.', 'simple-taxonomy-refreshed' ), get_taxonomy( $from )->label, get_term( $default, $from )->name ) ) . '</p>';
		}

		if ( ! empty( $effect['types'] ) ) {
			$list = array();
			foreach ( $effect['types'] as $type => $number ) {
				$type_obj = get_post_type_object( $type );
				$list[]   = ( null === $type_obj ? $type : $type_obj->label ) . ' (' . number_format_i18n( $number ) . ')';
			}
			self::notice(
				sprintf(
					// translators: %1$s is a taxonomy label; %2$s is a list of post types, each with a number of posts.
					__( 'These post types do not use %1$s, so the terms will not be shown for their posts: %2$s. To avoid this, first add the post types to the taxonomy (All Taxonomies).', 'simple-taxonomy-refreshed' ),
					get_taxonomy( $to )->label,
					implode( ', ', $list )
				),
				'warning'
			);
		}

		self::form_open( 'move', $from, $to );
		echo '<input type="hidden" name="terms" value="' . esc_attr( implode( ',', array_keys( $plan ) ) ) . '" />';
		if ( ! empty( $effect['outside'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html(
				sprintf(
					// translators: %s is a number of posts.
					_n( '%s post would be outside the Terms Control limits:', '%s posts would be outside the Terms Control limits:', count( $effect['outside'] ), 'simple-taxonomy-refreshed' ),
					number_format_i18n( count( $effect['outside'] ) )
				)
			) . '</p><ul class="ul-disc">';
			foreach ( $effect['outside'] as $post_id => $reason ) {
				$title = get_the_title( $post_id );
				echo '<li><a href="' . esc_url( (string) get_edit_post_link( $post_id, 'raw' ) ) . '">' . esc_html( '' === $title ? __( '(no title)', 'simple-taxonomy-refreshed' ) : $title ) . '</a>: ' . esc_html( $reason ) . '</li>';
			}
			echo '</ul><p><label><input type="checkbox" name="outside_ok" value="1" /> ' . esc_html__( 'Move the terms anyway', 'simple-taxonomy-refreshed' ) . '</label></p></div>';
		}
		self::redirect_option();
		submit_button( __( 'Move the terms', 'simple-taxonomy-refreshed' ) );
		echo '</form>';
	}

	/**
	 * Output the choice to redirect the old addresses. Also used by Terms Merge.
	 *
	 * @return void
	 */
	public static function redirect_option() {
		echo '<p><label><input type="checkbox" name="redirect" value="1" checked /> ' . esc_html__( 'Redirect the old addresses of the terms to the new ones', 'simple-taxonomy-refreshed' ) . '</label></p>';
	}

	/**
	 * Last step: say what was done.
	 *
	 * @param array  $done result of move().
	 * @param string $to   taxonomy the terms are now in.
	 * @return void
	 */
	private static function step_result( $done, $to ) {
		self::notice( __( 'Done.', 'simple-taxonomy-refreshed' ), 'success' );
		echo '<ul class="ul-disc">';
		// translators: %s is a number.
		echo '<li>' . esc_html( sprintf( __( 'Terms moved: %s', 'simple-taxonomy-refreshed' ), number_format_i18n( $done['moved'] ) ) ) . '</li>';
		// translators: %s is a number.
		echo '<li>' . esc_html( sprintf( __( 'Terms merged into existing ones: %s', 'simple-taxonomy-refreshed' ), number_format_i18n( $done['merged'] ) ) ) . '</li>';
		// translators: %s is a number.
		echo '<li>' . esc_html( sprintf( __( 'Posts changed: %s', 'simple-taxonomy-refreshed' ), number_format_i18n( $done['posts'] ) ) ) . '</li>';
		// translators: %s is a number.
		echo '<li>' . esc_html( sprintf( __( 'Old addresses redirected: %s', 'simple-taxonomy-refreshed' ), number_format_i18n( $done['redirects'] ) ) ) . '</li>';
		echo '</ul><p><a href="' . esc_url( admin_url( 'edit-tags.php?taxonomy=' . $to ) ) . '">' . esc_html( get_taxonomy( $to )->label ) . '</a> | <a href="' . esc_url( admin_url( 'admin.php?page=' . self::MOVE_SLUG ) ) . '">' . esc_html__( 'Move more terms', 'simple-taxonomy-refreshed' ) . '</a></p>';
	}

	/**
	 * Adds help tabs to help tab API.
	 *
	 * @return void
	 */
	public static function add_help_tab() {
		SimpleTaxonomyRefreshed_Admin_Terms::help(
			array(
				__( 'This tool moves terms from one taxonomy to another. The posts that have the terms keep them.', 'simple-taxonomy-refreshed' ),
				__( 'Choose the two taxonomies, then the terms. Nothing is changed until you have seen what will happen and confirmed it.', 'simple-taxonomy-refreshed' ),
				__( 'A moved term keeps its id, slug, description and metadata. If the new taxonomy already has the term, the two are merged and the existing one is kept.', 'simple-taxonomy-refreshed' ),
				__( 'If both taxonomies are hierarchical, a term keeps its parent if that is moved too. Child terms that are not moved go up to the nearest parent that stays.', 'simple-taxonomy-refreshed' ),
				__( 'Items of classic menus follow the terms. Blocks that refer to a term, such as a Query Loop or a Navigation link, are not changed.', 'simple-taxonomy-refreshed' ),
			)
		);
	}
}
