<?php
/**
 * Simple Taxonomy Redirects class file.
 *
 * @package simple-taxonomy-refreshed
 * @author Neil James
 */

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Silence is golden.' );
}

/**
 * Redirects from the old addresses of term pages, after terms are merged or moved or a rewrite slug is changed.
 *
 * Kept in their own option, which is only read when a page is not found:
 *  - terms: old address => the id of the term to show instead;
 *  - bases: old start of the addresses of a taxonomy => the taxonomy.
 *
 * An address is the path after the site's home address, decoded and in lower case with no slash at
 * either end. With plain permalinks it is the query, such as "?genre=jazz".
 *
 * @package simple-taxonomy-refreshed
 * @since 4.1.0
 */
class SimpleTaxonomyRefreshed_Redirects {
	const OPTION = 'staxo_redirects';

	/**
	 * Hook the redirect. It runs before WordPress guesses an address and before the plugin's own template_redirect.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect' ), 1 );
	}

	/**
	 * The redirects stored.
	 *
	 * @return array{terms: array<string, array>, bases: array<string, array>}
	 */
	public static function get() {
		$stored = get_option( self::OPTION );
		$stored = ( is_array( $stored ) ? $stored : array() );

		return array(
			'terms' => ( isset( $stored['terms'] ) && is_array( $stored['terms'] ) ? $stored['terms'] : array() ),
			'bases' => ( isset( $stored['bases'] ) && is_array( $stored['bases'] ) ? $stored['bases'] : array() ),
		);
	}

	/**
	 * Store the redirects. Not autoloaded: they are only needed when a page is not found.
	 *
	 * @param array $redirects as returned by get().
	 * @return void
	 */
	private static function save( $redirects ) {
		if ( empty( $redirects['terms'] ) && empty( $redirects['bases'] ) ) {
			delete_option( self::OPTION );
			return;
		}
		update_option( self::OPTION, $redirects, false );
	}

	/**
	 * Put a path in the form used for the addresses.
	 *
	 * @param string $path path, which may be encoded.
	 * @return string
	 */
	private static function normalise( $path ) {
		return trim( strtolower( rawurldecode( $path ) ), '/' );
	}

	/**
	 * The address of a URL of this site.
	 *
	 * @param string $url URL, or path and query.
	 * @return string '' for the home page.
	 */
	private static function address_of_url( $url ) {
		$path = self::normalise( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$home = self::normalise( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		if ( '' !== $home && ( $path === $home || str_starts_with( $path, $home . '/' ) ) ) {
			$path = trim( substr( $path, strlen( $home ) ), '/' );
		}
		if ( '' !== $path && 'index.php' !== $path ) {
			return $path;
		}
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );

		return ( '' === $query ? '' : '?' . strtolower( rawurldecode( $query ) ) );
	}

	/**
	 * The current address of a term's page.
	 *
	 * @param WP_Term $term the term.
	 * @return string '' if it has none.
	 */
	public static function address( $term ) {
		if ( ! is_taxonomy_viewable( $term->taxonomy ) ) {
			return '';
		}
		$link = get_term_link( $term );

		return ( is_wp_error( $link ) ? '' : self::address_of_url( $link ) );
	}

	/**
	 * Redirect old term addresses to other terms.
	 *
	 * Redirects that already lead to a term that has gone are changed to lead to its replacement.
	 *
	 * @param array<string, int> $addresses old address => id of the term to show.
	 * @param array<int, int>    $replaced  id of a term that has gone => id of its replacement.
	 * @param string             $reason    'merge' or 'move'.
	 * @return int number of addresses redirected.
	 */
	public static function add_terms( $addresses, $replaced, $reason ) {
		$redirects = self::get();
		foreach ( $redirects['terms'] as $address => $entry ) {
			if ( isset( $replaced[ (int) $entry['term'] ] ) ) {
				$redirects['terms'][ $address ]['term'] = (int) $replaced[ (int) $entry['term'] ];
			}
		}

		$added = 0;
		foreach ( $addresses as $address => $term_id ) {
			$term = get_term( (int) $term_id );
			if ( '' === $address || ! $term instanceof WP_Term || self::address( $term ) === $address ) {
				continue;
			}
			$redirects['terms'][ $address ] = array(
				'term'   => (int) $term_id,
				'reason' => $reason,
				'time'   => time(),
			);
			++$added;
		}
		self::save( $redirects );

		return $added;
	}

	/**
	 * The start of the addresses of a taxonomy defined by this plugin.
	 *
	 * @param array $taxonomy taxonomy settings.
	 * @return string '' if it has no rewrite rules.
	 */
	public static function base( $taxonomy ) {
		global $wp_rewrite;
		$args = SimpleTaxonomyRefreshed_Client::prepare_args( $taxonomy );
		if ( empty( $args['rewrite'] ) || ! is_array( $args['rewrite'] ) || ! $wp_rewrite->using_permalinks() ) {
			return '';
		}

		return self::normalise( ( $args['rewrite']['with_front'] ? $wp_rewrite->front : $wp_rewrite->root ) . $args['rewrite']['slug'] );
	}

	/**
	 * Redirect all the old addresses of a taxonomy when their start has changed.
	 *
	 * @param array $before taxonomy settings before the change.
	 * @param array $after  taxonomy settings after it.
	 * @return bool whether a redirect was added.
	 */
	public static function add_base( $before, $after ) {
		$old       = self::base( $before );
		$new       = self::base( $after );
		$redirects = self::get();

		// The new addresses are in use, so must not be redirected.
		unset( $redirects['bases'][ $new ] );
		$add = ( '' !== $old && $old !== $new && ! empty( $before['public'] ) );
		if ( $add ) {
			$redirects['bases'][ $old ] = array(
				'taxonomy' => $after['name'],
				'time'     => time(),
			);
		}
		self::save( $redirects );

		return $add;
	}

	/**
	 * Follow a change of name of a taxonomy.
	 *
	 * @param string $old_name old name.
	 * @param string $new_name new name.
	 * @return void
	 */
	public static function rename_taxonomy( $old_name, $new_name ) {
		$redirects = self::get();
		foreach ( $redirects['bases'] as $base => $entry ) {
			if ( $old_name === $entry['taxonomy'] ) {
				$redirects['bases'][ $base ]['taxonomy'] = $new_name;
			}
		}
		self::save( $redirects );
	}

	/**
	 * Remove redirects.
	 *
	 * @param string[] $terms addresses of terms.
	 * @param string[] $bases starts of addresses of taxonomies.
	 * @return int number removed.
	 */
	public static function remove( $terms, $bases ) {
		$redirects = self::get();
		$before    = count( $redirects['terms'] ) + count( $redirects['bases'] );

		$redirects['terms'] = array_diff_key( $redirects['terms'], array_flip( $terms ) );
		$redirects['bases'] = array_diff_key( $redirects['bases'], array_flip( $bases ) );
		self::save( $redirects );

		return $before - count( $redirects['terms'] ) - count( $redirects['bases'] );
	}

	/**
	 * The term that an old address leads to.
	 *
	 * @param string $address address, without a page number or feed.
	 * @return WP_Term|null
	 */
	private static function find( $address ) {
		$redirects = self::get();
		if ( isset( $redirects['terms'][ $address ] ) ) {
			$term = get_term( (int) $redirects['terms'][ $address ]['term'] );
			return ( $term instanceof WP_Term ? $term : null );
		}

		foreach ( $redirects['bases'] as $base => $entry ) {
			if ( ! str_starts_with( $address, $base . '/' ) || ! taxonomy_exists( $entry['taxonomy'] ) ) {
				continue;
			}
			$rest = substr( $address, strlen( $base ) + 1 );
			$term = get_term_by( 'slug', wp_basename( $rest ), $entry['taxonomy'] );
			if ( $term instanceof WP_Term ) {
				return $term;
			}
			// The term may have been merged or moved after the slug was changed.
			$options = get_option( OPTION_STAXO );
			if ( isset( $options['taxonomies'][ $entry['taxonomy'] ] ) ) {
				$later = self::base( $options['taxonomies'][ $entry['taxonomy'] ] ) . '/' . $rest;
				if ( isset( $redirects['terms'][ $later ] ) ) {
					$term = get_term( (int) $redirects['terms'][ $later ]['term'] );
					return ( $term instanceof WP_Term ? $term : null );
				}
			}
		}

		return null;
	}

	/**
	 * Where to send a request for an old address.
	 *
	 * Page numbers, feeds and the query are kept.
	 *
	 * @param string $request path and query requested.
	 * @return string URL, or '' if there is no redirect.
	 */
	public static function target( $request ) {
		global $wp_rewrite;
		$address = self::address_of_url( $request );
		if ( '' === $address ) {
			return '';
		}

		// Plain permalinks: the term is one of the parts of the query.
		if ( str_starts_with( $address, '?' ) ) {
			foreach ( explode( '&', substr( $address, 1 ) ) as $part ) {
				$term = self::find( '?' . $part );
				$link = ( null === $term ? '' : get_term_link( $term ) );
				if ( is_string( $link ) && '' !== $link && self::address_of_url( $link ) !== '?' . $part ) {
					return $link;
				}
			}
			return '';
		}

		$paged = 0;
		$feed  = '';
		if ( preg_match( '#^(.+)/' . preg_quote( $wp_rewrite->pagination_base, '#' ) . '/(\d+)$#', $address, $match ) ) {
			$address = $match[1];
			$paged   = (int) $match[2];
		} elseif ( preg_match( '#^(.+?)/(?:feed/)?(feed|rdf|rss|rss2|atom)$#', $address, $match ) ) {
			$address = $match[1];
			$feed    = ( 'feed' === $match[2] ? get_default_feed() : $match[2] );
		}

		$term = self::find( $address );
		if ( null === $term || ! is_taxonomy_viewable( $term->taxonomy ) ) {
			return '';
		}
		$link = get_term_link( $term );
		if ( is_wp_error( $link ) || self::address_of_url( $link ) === $address ) {
			return '';
		}

		if ( '' !== $feed ) {
			$link = (string) get_term_feed_link( $term->term_id, $term->taxonomy, $feed );
		} elseif ( $paged > 1 && ! str_contains( $link, '?' ) ) {
			$link = user_trailingslashit( trailingslashit( $link ) . $wp_rewrite->pagination_base . '/' . $paged, 'paged' );
		}
		$query = (string) wp_parse_url( $request, PHP_URL_QUERY );
		if ( '' !== $query ) {
			$link .= ( str_contains( $link, '?' ) ? '&' : '?' ) . $query;
		}

		return $link;
	}

	/**
	 * Redirect a page that is not found if it is the old address of a term.
	 *
	 * @return void
	 */
	public static function maybe_redirect() {
		// WordPress gives an empty feed, not a 404, for a term that does not exist.
		if ( ! ( is_404() || ( is_feed() && null === get_queried_object() ) ) || ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared with the stored addresses; wp_safe_redirect() cleans the query. Sanitising would remove encoded characters.
		$target = self::target( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		if ( '' !== $target && wp_safe_redirect( $target, 301, 'Simple Taxonomy Refreshed' ) ) {
			exit;
		}
	}
}
