<?php
/**
 * Tests for the redirects from old term addresses.
 *
 * @author Neil W. James <neil@familyjames.com>
 * @package test-simple-taxonomy-refreshed
 */

/**
 * Redirects after Terms Merge, Terms Move, Rename Slug and a change of rewrite slug.
 *
 * @group redirects
 */
class Test_STaxo_Redirects extends STaxo_Ajax_Test_Case {

	/**
	 * Load the fixtures, with pretty permalinks and rewrite rules for test_hier and test_flat.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		$this->login( 'administrator' );
		$this->load_fixture();
		$this->make_posts();
		$this->set_permalink_structure( '/%postname%/' );
		// The rules of Categories and Tags.
		create_initial_taxonomies();
		$options = get_option( OPTION_STAXO );
		foreach ( array(
			'test_hier' => 'genre',
			'test_flat' => '',
		) as $taxonomy => $slug ) {
			$options['taxonomies'][ $taxonomy ]['rewrite']         = '1';
			$options['taxonomies'][ $taxonomy ]['st_slug']         = $slug;
			$options['taxonomies'][ $taxonomy ]['st_hierarchical'] = '1';
		}
		update_option( OPTION_STAXO, $options );
		$this->reload( 'test_hier', 'test_flat' );
	}

	/**
	 * Go back to plain permalinks.
	 *
	 * @return void
	 */
	public function tear_down() {
		$this->set_permalink_structure( '' );
		foreach ( array( 'test_style' ) as $taxonomy ) {
			if ( taxonomy_exists( $taxonomy ) ) {
				unregister_taxonomy( $taxonomy );
			}
		}
		parent::tear_down();
	}

	/**
	 * Register the taxonomies again from the settings, as on the next page load.
	 *
	 * @param string ...$gone taxonomies to unregister first.
	 * @return void
	 */
	private function reload( ...$gone ) {
		foreach ( $gone as $taxonomy ) {
			unregister_taxonomy( $taxonomy );
		}
		$this->register_taxonomies();
	}

	/**
	 * Request a path as a visitor and return where it redirects to.
	 *
	 * @param string $path path and query.
	 * @return string path and query, or '' if it does not redirect.
	 */
	private function visit( $path ) {
		// The AJAX test case is on an admin screen, where pages are never "not found".
		$self = $_SERVER['PHP_SELF']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- put back below.
		set_current_screen( 'front' );
		$_SERVER['PHP_SELF'] = '/index.php';
		// WordPress adds up the rules of every flush in a request; a visit is a new request.
		$GLOBALS['wp_rewrite']->extra_rules_top = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		flush_rewrite_rules( false );
		$this->go_to( home_url( $path ) );
		$this->expect_redirect();
		try {
			SimpleTaxonomyRefreshed_Redirects::maybe_redirect();
		} catch ( STaxo_Redirect_Exception $e ) {
			return str_replace( home_url(), '', $e->getMessage() );
		} finally {
			set_current_screen( 'ajax' );
			$_SERVER['PHP_SELF'] = $self;
		}

		return '';
	}

	/**
	 * Terms Merge redirects a source term to the destination, only when wanted.
	 */
	public function test_merge() {
		$fields = array(
			'destination' => $this->term( 'test_hier', 'Rock' )->term_id,
			'sources'     => (string) $this->term( 'test_hier', 'Jazz' )->term_id,
		);
		$this->assertStringContainsString( 'name="redirect"', $this->merge_phase( 'three', 'test_hier', $fields + array( 'term' => array( $fields['sources'] ) ) ) );
		$this->assertStringContainsString( 'Old addresses redirected: 1', $this->merge_phase( 'four', 'test_hier', $fields + array( 'redirect' => '1' ) ) );

		$this->assertSame( '/genre/music/rock/', $this->visit( '/genre/music/jazz/' ) );
		$this->assertSame( '/genre/music/rock/?a=b', $this->visit( '/genre/music/jazz/?a=b' ) );
		$this->assertSame( '/genre/music/rock/page/2/', $this->visit( '/genre/music/jazz/page/2/' ) );
		$this->assertSame( '/genre/music/rock/feed/', $this->visit( '/genre/music/jazz/feed/' ) );
		$this->assertSame( '', $this->visit( '/genre/music/rock/' ), 'A page that is found is never redirected' );
		$this->assertSame( '', $this->visit( '/genre/music/nothing/' ) );

		// Not wanted.
		$this->merge( 'test_flat', 'red', array( 'blue' ) );
		$this->assertSame( '', $this->visit( '/test_flat/blue/' ) );
	}

	/**
	 * When the destination is itself merged later, the first redirect follows.
	 */
	public function test_merge_chain() {
		foreach ( array( array( 'blue', 'green' ), array( 'green', 'red' ) ) as list( $source, $destination ) ) {
			$this->merge_phase(
				'four',
				'test_flat',
				array(
					'destination' => $this->term( 'test_flat', $destination )->term_id,
					'sources'     => (string) $this->term( 'test_flat', $source )->term_id,
					'redirect'    => '1',
				)
			);
		}
		$this->assertSame( '/test_flat/red/', $this->visit( '/test_flat/blue/' ) );
		$this->assertSame( '/test_flat/red/', $this->visit( '/test_flat/green/' ) );

		wp_delete_term( $this->term( 'test_flat', 'red' )->term_id, 'test_flat' );
		$this->assertSame( '', $this->visit( '/test_flat/blue/' ), 'The term it leads to has gone' );
	}

	/**
	 * Terms Move redirects to the term in its new taxonomy.
	 */
	public function test_move() {
		$jazz = $this->term( 'test_hier', 'Jazz' )->term_id;
		$done = SimpleTaxonomyRefreshed_Admin_Move::move( array( $jazz, $this->term( 'test_hier', 'Bebop' )->term_id ), 'test_hier', 'category', true );
		$this->assertSame( 2, $done['redirects'] );
		$this->assertSame( '/category/jazz/', $this->visit( '/genre/music/jazz/' ) );
		$this->assertSame( '/category/jazz/bebop/', $this->visit( '/genre/music/jazz/bebop/' ) );
	}

	/**
	 * Rename Slug: every term address is redirected, also after a later merge.
	 */
	public function test_rename() {
		$_POST    = array(
			'taxonomy'    => 'test_hier',
			'new_slug'    => 'test_style',
			'new_query'   => '',
			'new_rewrite' => 'style',
			'redirect'    => '1',
			SimpleTaxonomyRefreshed_Admin_Rename::RENAME_SLUG => '1',
		);
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( SimpleTaxonomyRefreshed_Admin_Rename::RENAME_SLUG ) );
		SimpleTaxonomyRefreshed_Admin_Rename::check_admin_post();
		$this->reload( 'test_hier' );

		$this->assertSame( '/style/music/jazz/', $this->visit( '/genre/music/jazz/' ) );
		$this->assertSame( '/style/art/', $this->visit( '/genre/art/' ) );
		$this->assertSame( '', $this->visit( '/genre/nothing/' ) );
		$this->assertSame( '', $this->visit( '/genre-other/art/' ) );

		$this->merge_phase(
			'four',
			'test_style',
			array(
				'destination' => $this->term( 'test_style', 'Rock' )->term_id,
				'sources'     => (string) $this->term( 'test_style', 'Jazz' )->term_id,
				'redirect'    => '1',
			)
		);
		$this->assertSame( '/style/music/rock/', $this->visit( '/genre/music/jazz/' ), 'Old slug and merged term' );
	}

	/**
	 * Rename without a rewrite slug: the addresses use the taxonomy name, so they change, and the rules are flushed.
	 */
	public function test_rename_default_rewrite_slug() {
		delete_transient( 'simple_taxonomy_refreshed_rewrite' );
		$_POST    = array(
			'taxonomy'    => 'test_flat',
			'new_slug'    => 'test_style',
			'new_query'   => '',
			'new_rewrite' => '',
			'redirect'    => '1',
			SimpleTaxonomyRefreshed_Admin_Rename::RENAME_SLUG => '1',
		);
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( SimpleTaxonomyRefreshed_Admin_Rename::RENAME_SLUG ) );
		SimpleTaxonomyRefreshed_Admin_Rename::check_admin_post();
		$this->assertNotFalse( get_transient( 'simple_taxonomy_refreshed_rewrite' ), 'The rewrite rules need a flush' );
		$this->reload( 'test_flat' );

		$this->assertSame( '/test_style/red/', $this->visit( '/test_flat/red/' ) );
	}

	/**
	 * A slug changed and changed back leaves no redirect to itself.
	 */
	public function test_base_there_and_back() {
		$genre = get_option( OPTION_STAXO )['taxonomies']['test_hier'];
		$style = array_merge( $genre, array( 'st_slug' => 'style' ) );
		$this->assertTrue( SimpleTaxonomyRefreshed_Redirects::add_base( $genre, $style ) );
		$this->assertTrue( SimpleTaxonomyRefreshed_Redirects::add_base( $style, $genre ) );
		$this->assertSame( array( 'style' ), array_keys( SimpleTaxonomyRefreshed_Redirects::get()['bases'] ) );
		$this->assertFalse( SimpleTaxonomyRefreshed_Redirects::add_base( $genre, $genre ) );
	}

	/**
	 * Slugs in other scripts are stored decoded, so either form of the address is found.
	 */
	public function test_encoded_slug() {
		$ete = wp_insert_term( 'Été 夏', 'test_flat' );
		$url = str_replace( home_url(), '', get_term_link( $ete['term_id'] ) );
		$this->assertStringContainsString( '%', $url );
		SimpleTaxonomyRefreshed_Admin_Move::move( array( $ete['term_id'] ), 'test_flat', 'post_tag', true );
		$this->assertStringStartsWith( '/tag/', $this->visit( $url ) );
		$this->assertStringStartsWith( '/tag/', $this->visit( strtoupper( $url ) ) );
	}

	/**
	 * Plain permalinks.
	 */
	public function test_plain_permalinks() {
		$this->set_permalink_structure( '' );
		$blue = $this->term( 'test_flat', 'blue' )->term_id;
		SimpleTaxonomyRefreshed_Admin_Move::move( array( $blue ), 'test_flat', 'post_tag', true );
		$this->assertSame( array( '?test_flat=blue' ), array_keys( SimpleTaxonomyRefreshed_Redirects::get()['terms'] ) );
		$this->assertSame( '/?tag=blue', $this->visit( '/?test_flat=blue' ) );
	}

	/**
	 * A taxonomy without public pages has no addresses to redirect.
	 */
	public function test_not_viewable() {
		register_taxonomy( 'test_style', 'post', array( 'public' => false ) );
		$term = wp_insert_term( 'Hidden', 'test_style' );
		$this->assertSame( '', SimpleTaxonomyRefreshed_Redirects::address( get_term( $term['term_id'] ) ) );
	}

	/**
	 * The Term Redirects page lists the redirects and removes those chosen.
	 */
	public function test_page() {
		$page = static function () {
			ob_start();
			SimpleTaxonomyRefreshed_Admin_Redirects::page_redirects();
			return ob_get_clean();
		};
		$this->assertStringContainsString( 'There are no redirects.', $page() );

		$blue  = $this->term( 'test_flat', 'blue' )->term_id;
		$genre = get_option( OPTION_STAXO )['taxonomies']['test_hier'];
		SimpleTaxonomyRefreshed_Admin_Move::move( array( $blue ), 'test_flat', 'post_tag', true );
		SimpleTaxonomyRefreshed_Redirects::add_base( array_merge( $genre, array( 'st_slug' => 'old' ) ), $genre );
		$html = $page();
		$this->assertStringContainsString( '/test_flat/blue/', $html );
		$this->assertStringContainsString( '/old/…', $html );

		$_POST    = array(
			'staxo_remove' => '1',
			'old_terms'    => array( 'test_flat/blue', 'not there' ),
			'old_bases'    => array( 'old' ),
		);
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( SimpleTaxonomyRefreshed_Admin_Redirects::REDIRECTS_SLUG ) );
		$html     = $page();
		$this->assertStringContainsString( '2 redirects removed.', $html );
		$this->assertStringContainsString( 'There are no redirects.', $html );
		$this->assertFalse( get_option( SimpleTaxonomyRefreshed_Redirects::OPTION ) );
	}
}
