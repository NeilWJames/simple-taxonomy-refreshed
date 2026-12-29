<?php
/**
 * Simple Taxonomy Admin Terms class file.
 *
 * @package simple-taxonomy-refreshed
 * @author Neil James
 */

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Silence is golden.' );
}

/**
 * Functions shared by the term tools (Terms Move and Unused Terms).
 *
 * @package simple-taxonomy-refreshed
 * @since 4.1.0
 */
class SimpleTaxonomyRefreshed_Admin_Terms {

	/**
	 * The taxonomies offered by the term tools.
	 *
	 * @return WP_Taxonomy[] keyed by name, in order of their label.
	 */
	public static function taxonomies() {
		$taxonomies = get_taxonomies(
			array(
				'show_ui' => true,
				'public'  => true,
			),
			'objects'
		);
		uasort(
			$taxonomies,
			static function ( $a, $b ) {
				return strcasecmp( $a->label, $b->label );
			}
		);

		return $taxonomies;
	}

	/**
	 * Output a taxonomy drop-down. Taxonomies the user may not use are listed but cannot be chosen.
	 *
	 * @param string   $name     field name and id.
	 * @param string   $label    label (not escaped).
	 * @param string   $selected taxonomy selected.
	 * @param callable $allowed  given a WP_Taxonomy, whether the user may use it.
	 * @return void
	 */
	public static function taxonomy_select( $name, $label, $selected, $allowed ) {
		echo '<p><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label><br />';
		echo '<select name="' . esc_attr( $name ) . '" id="' . esc_attr( $name ) . '" required>';
		echo '<option value="">' . esc_html__( 'Choose a taxonomy', 'simple-taxonomy-refreshed' ) . '</option>';
		foreach ( self::taxonomies() as $taxonomy ) {
			echo '<option value="' . esc_attr( $taxonomy->name ) . '"' . selected( $selected, $taxonomy->name, false ) . disabled( (bool) $allowed( $taxonomy ), false, false ) . '>' . esc_html( $taxonomy->label . ' (' . $taxonomy->name . ')' ) . '</option>';
		}
		echo '</select></p>';
	}

	/**
	 * All the terms of a taxonomy, each parent followed by its children, with their level.
	 *
	 * @param string $taxonomy taxonomy name.
	 * @return array<int, array{term: WP_Term, level: int}> keyed by term id.
	 */
	public static function ordered( $taxonomy ) {
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$ids      = array_flip( wp_list_pluck( $terms, 'term_id' ) );
		$children = array();
		foreach ( $terms as $term ) {
			// A term whose parent no longer exists is shown at the top level.
			$children[ isset( $ids[ $term->parent ] ) ? $term->parent : 0 ][] = $term;
		}

		$ordered = array();
		$add     = static function ( $parent_id, $level ) use ( &$add, &$ordered, $children ) {
			foreach ( ( $children[ $parent_id ] ?? array() ) as $term ) {
				$ordered[ $term->term_id ] = array(
					'term'  => $term,
					'level' => $level,
				);
				$add( $term->term_id, $level + 1 );
			}
		};
		$add( 0, 0 );

		return $ordered;
	}

	/**
	 * How many posts (or other objects) have each term, whatever their status.
	 *
	 * The count stored with a term usually covers published posts only.
	 *
	 * @param string $taxonomy taxonomy name.
	 * @return array<int, int> number, keyed by term id; terms that are not used are left out.
	 */
	public static function usage( $taxonomy ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- there is no function for this, and the numbers must be up to date.
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tt.term_id, COUNT( tr.object_id ) AS used
				 FROM $wpdb->term_taxonomy AS tt INNER JOIN $wpdb->term_relationships AS tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
				 WHERE tt.taxonomy = %s
				 GROUP BY tt.term_id",
				$taxonomy
			)
		);
		$usage = array();
		foreach ( (array) $rows as $row ) {
			$usage[ (int) $row->term_id ] = (int) $row->used;
		}

		return $usage;
	}

	/**
	 * The default term of a taxonomy, given to posts saved without a term. WordPress does not let it be deleted.
	 *
	 * @param string $taxonomy taxonomy name.
	 * @return int term id, or 0.
	 */
	public static function default_term( $taxonomy ) {
		$default = (int) get_option( 'default_' . $taxonomy );
		$tax_obj = get_taxonomy( $taxonomy );
		if ( 0 === $default && false !== $tax_obj && ! empty( $tax_obj->default_term ) ) {
			$default = (int) get_option( 'default_term_' . $taxonomy );
		}

		return ( $default > 0 && term_exists( $default, $taxonomy ) ? $default : 0 );
	}

	/**
	 * Term ids sent by a form, that are terms of the taxonomy.
	 *
	 * @param mixed  $ids      list of ids, or ids separated by commas (unslashed).
	 * @param string $taxonomy taxonomy name.
	 * @return int[]
	 */
	public static function valid_ids( $ids, $taxonomy ) {
		$valid = array();
		foreach ( wp_parse_id_list( $ids ) as $id ) {
			if ( $id > 0 && get_term( $id, $taxonomy ) instanceof WP_Term ) {
				$valid[] = $id;
			}
		}

		return $valid;
	}

	/**
	 * Output a list of terms with tick boxes. The box in the heading ticks them all (WordPress's own script).
	 *
	 * @param array<int, array{term: WP_Term, level: int}> $terms   terms, from ordered().
	 * @param array<string, callable>                      $columns heading (not escaped) => function returning the text of a cell from a WP_Term.
	 * @param array<int, string>                           $locked  terms that cannot be chosen: the reason (not escaped), keyed by term id.
	 * @return void
	 */
	public static function table( $terms, $columns, $locked = array() ) {
		echo '<table class="widefat striped staxo-terms"><thead><tr>';
		echo '<td class="manage-column check-column"><input type="checkbox" id="cb-select-all-1" /><label for="cb-select-all-1"><span class="screen-reader-text">' . esc_html__( 'Select All', 'simple-taxonomy-refreshed' ) . '</span></label></td>';
		echo '<th scope="col" class="manage-column">' . esc_html__( 'Term', 'simple-taxonomy-refreshed' ) . '</th>';
		foreach ( array_keys( $columns ) as $heading ) {
			echo '<th scope="col" class="manage-column">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $terms as $id => $item ) {
			$term  = $item['term'];
			$field = 'staxo-term-' . $id;
			echo '<tr><th scope="row" class="check-column"><input type="checkbox" name="terms[]" id="' . esc_attr( $field ) . '" value="' . esc_attr( (string) $id ) . '"' . disabled( isset( $locked[ $id ] ), true, false ) . ' /></th>';
			echo '<td><label for="' . esc_attr( $field ) . '">' . esc_html( str_repeat( '— ', $item['level'] ) . $term->name ) . '</label>';
			if ( isset( $locked[ $id ] ) ) {
				echo ' <em>(' . esc_html( $locked[ $id ] ) . ')</em>';
			}
			echo '</td>';
			foreach ( $columns as $cell ) {
				echo '<td>' . esc_html( (string) $cell( $term ) ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Add the help of a tool to its screen.
	 *
	 * @param string[] $paragraphs text (may have HTML).
	 * @return void
	 */
	public static function help( $paragraphs ) {
		get_current_screen()->add_help_tab(
			array(
				'title'   => __( 'Overview', 'simple-taxonomy-refreshed' ),
				'id'      => 'Overview',
				'content' => '<p>' . implode( '</p><p>', $paragraphs ) . '</p>',
			)
		);
		SimpleTaxonomyRefreshed_Admin::add_help_sidebar();
	}
}
