<?php
/**
 * Tests for Terms Move.
 *
 * @author Neil W. James <neil@familyjames.com>
 * @package test-simple-taxonomy-refreshed
 */

/**
 * Moving terms to another taxonomy with their posts.
 *
 * @group move
 */
class Test_STaxo_Move extends STaxo_Test_Case {

	/**
	 * Load the fixtures and log in an administrator.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		$this->login( 'administrator' );
		$this->load_fixture();
		$this->make_posts();
	}

	/**
	 * Term ids from names.
	 *
	 * @param string $taxonomy taxonomy name.
	 * @param string ...$names term names.
	 * @return int[]
	 */
	private function ids( $taxonomy, ...$names ) {
		$ids = array();
		foreach ( $names as $name ) {
			$ids[] = $this->term( $taxonomy, $name )->term_id;
		}

		return $ids;
	}

	/**
	 * Show the Terms Move page after submitting a step.
	 *
	 * @param array $fields form fields.
	 * @return string HTML.
	 */
	private function page( $fields = array() ) {
		$_POST    = $fields;
		$_REQUEST = array_merge( $fields, array( '_wpnonce' => wp_create_nonce( SimpleTaxonomyRefreshed_Admin_Move::MOVE_SLUG ) ) );
		ob_start();
		try {
			SimpleTaxonomyRefreshed_Admin_Move::page_move();
		} finally {
			$html = ob_get_clean();
		}

		return $html;
	}

	/**
	 * Flat taxonomies: a term keeps its id, slug and metadata, and its posts of every status.
	 */
	public function test_move_flat() {
		$blue  = $this->term( 'test_flat', 'blue' );
		$fired = array();
		add_action(
			'staxo_term_moved',
			static function ( ...$args ) use ( &$fired ) {
				$fired[] = $args;
			},
			10,
			4
		);

		$done = SimpleTaxonomyRefreshed_Admin_Move::move( array( $blue->term_id ), 'test_flat', 'post_tag', false );
		$this->assertSame(
			array(
				'moved'     => 1,
				'merged'    => 0,
				'posts'     => 2,
				'redirects' => 0,
			),
			$done
		);
		$this->assertSame( array( array( $blue->term_id, $blue->term_id, 'test_flat', 'post_tag' ) ), $fired );

		$tag = $this->term( 'post_tag', 'blue' );
		$this->assertSame( $blue->term_id, $tag->term_id );
		$this->assertSame( $blue->slug, $tag->slug );
		$this->assertSame( 2, $tag->count );
		$this->assertSame( 'blue', get_term_meta( $tag->term_id, 'staxo_test_meta', true ) );
		$this->assertFalse( $this->term_exists_by_name( 'test_flat', 'blue' ) );
		$this->assertSame( array( 'blue' ), $this->post_terms( 'P4', 'post_tag' ) );
		$this->assertSame( array( 'red' ), $this->post_terms( 'P4', 'test_flat' ) );
		// P3 had only this term, so it gets the default one, as when a term is deleted.
		$this->assertSame( array( 'Unsorted' ), $this->post_terms( 'P3', 'test_flat' ) );
	}

	/**
	 * Posts of every status keep the term.
	 */
	public function test_move_all_statuses() {
		SimpleTaxonomyRefreshed_Admin_Move::move( $this->ids( 'test_flat', 'red', 'yellow' ), 'test_flat', 'post_tag', false );
		$this->assertSame( array( 'yellow' ), $this->post_terms( 'P5', 'post_tag' ), 'Draft' );
		$this->assertSame( array( 'yellow' ), $this->post_terms( 'P6', 'post_tag' ), 'Pending' );
		$this->assertSame( array( 'red' ), $this->post_terms( 'P9', 'post_tag' ), 'Trash' );
	}

	/**
	 * A term the new taxonomy already has (by slug or by name) is merged into it.
	 */
	public function test_move_merges() {
		$blue = self::factory()->tag->create(
			array(
				'name' => 'Navy',
				'slug' => 'blue',
			)
		);
		$red  = self::factory()->tag->create(
			array(
				'name' => 'Red',
				'slug' => 'rouge',
			)
		);
		wp_set_object_terms( $this->posts['P4'], $blue, 'post_tag' );

		$done = SimpleTaxonomyRefreshed_Admin_Move::move( $this->ids( 'test_flat', 'red', 'blue' ), 'test_flat', 'post_tag', false );
		$this->assertSame( 0, $done['moved'] );
		$this->assertSame( 2, $done['merged'] );
		$this->assertSame( array( 'Navy', 'Red' ), $this->post_terms( 'P4', 'post_tag' ) );
		$this->assertSame( array( 'Navy' ), $this->post_terms( 'P3', 'post_tag' ) );
		$this->assertSame( 2, get_term( $blue )->count );
		$this->assertFalse( $this->term_exists_by_name( 'test_flat', 'red' ) );
		$this->assertInstanceOf( 'WP_Term', get_term( $red, 'post_tag' ) );
		$this->assertSame( array( 'Unsorted' ), $this->post_terms( 'P4', 'test_flat' ) );
	}

	/**
	 * Hierarchical taxonomies: moved children stay under their moved parent; the others go up.
	 */
	public function test_move_hierarchy() {
		$jazz = $this->term( 'test_hier', 'Jazz' );
		SimpleTaxonomyRefreshed_Admin_Move::move( $this->ids( 'test_hier', 'Jazz', 'Bebop' ), 'test_hier', 'category', false );

		$this->assertSame( 0, get_term( $jazz->term_id, 'category' )->parent );
		$this->assertSame( $jazz->term_id, $this->term( 'category', 'Bebop' )->parent );
		$this->assertSame( $this->term( 'test_hier', 'Music' )->term_id, $this->term( 'test_hier', 'Big Band' )->parent );
		$this->assertContains( 'Jazz', $this->post_terms( 'P1', 'category' ) );
		// No stale hierarchy.
		$this->assertContains( $this->term( 'category', 'Bebop' )->term_id, get_term_children( $jazz->term_id, 'category' ) );
	}

	/**
	 * A term whose parent stays goes under its nearest ancestor that is moved.
	 */
	public function test_move_skips_a_level() {
		SimpleTaxonomyRefreshed_Admin_Move::move( $this->ids( 'test_hier', 'Music', 'Punk' ), 'test_hier', 'category', false );
		$this->assertSame( $this->term( 'category', 'Music' )->term_id, $this->term( 'category', 'Punk' )->parent );
		$this->assertSame( 0, $this->term( 'test_hier', 'Rock' )->parent );
	}

	/**
	 * Moving under a parent that already exists there merges the parent and uses it.
	 */
	public function test_move_under_existing_parent() {
		$music = self::factory()->category->create( array( 'name' => 'Music' ) );
		$other = self::factory()->category->create(
			array(
				'name'   => 'JAZZ',
				'slug'   => 'other-jazz',
				'parent' => $music,
			)
		);
		SimpleTaxonomyRefreshed_Admin_Move::move( $this->ids( 'test_hier', 'Music', 'Jazz', 'Bebop' ), 'test_hier', 'category', false );
		$this->assertSame( $other, $this->term( 'category', 'Bebop' )->parent, 'Jazz is matched by name under the same parent' );
		$this->assertFalse( $this->term_exists_by_name( 'test_hier', 'Jazz' ) );
	}

	/**
	 * Hierarchical to flat: the terms lose their parents.
	 */
	public function test_move_hier_to_flat() {
		SimpleTaxonomyRefreshed_Admin_Move::move( $this->ids( 'test_hier', 'Jazz', 'Bebop' ), 'test_hier', 'post_tag', false );
		$this->assertSame( 0, $this->term( 'post_tag', 'Bebop' )->parent );
	}

	/**
	 * The default term is not moved, nor are terms moved to their own taxonomy.
	 */
	public function test_move_refused() {
		$done = SimpleTaxonomyRefreshed_Admin_Move::move( $this->ids( 'test_flat', 'Unsorted' ), 'test_flat', 'post_tag', false );
		$this->assertSame( 0, $done['moved'] );
		$this->assertTrue( $this->term_exists_by_name( 'test_flat', 'Unsorted' ) );

		$done = SimpleTaxonomyRefreshed_Admin_Move::move( $this->ids( 'test_flat', 'red' ), 'test_flat', 'test_flat', false );
		$this->assertSame( 0, $done['moved'] );
	}

	/**
	 * Items of classic menus follow the term.
	 */
	public function test_move_menu_items() {
		$menu  = wp_create_nav_menu( 'Test menu' );
		$items = array();
		foreach ( array( 'blue', 'red' ) as $name ) {
			$items[ $name ] = wp_update_nav_menu_item(
				$menu,
				0,
				array(
					'menu-item-type'      => 'taxonomy',
					'menu-item-object'    => 'test_flat',
					'menu-item-object-id' => $this->term( 'test_flat', $name )->term_id,
					'menu-item-status'    => 'publish',
				)
			);
		}
		$blue = $this->term( 'test_flat', 'blue' )->term_id;
		$red  = self::factory()->tag->create( array( 'name' => 'red' ) );

		SimpleTaxonomyRefreshed_Admin_Move::move( $this->ids( 'test_flat', 'red', 'blue' ), 'test_flat', 'post_tag', false );
		$this->assertSame( 'post_tag', get_post_meta( $items['blue'], '_menu_item_object', true ) );
		$this->assertSame( (string) $blue, get_post_meta( $items['blue'], '_menu_item_object_id', true ) );
		$this->assertNotNull( get_post( $items['red'] ), 'The item of a merged term is not deleted' );
		$this->assertSame( (string) $red, get_post_meta( $items['red'], '_menu_item_object_id', true ) );
	}

	/**
	 * The effect on Terms Control limits, both ways, and on post types without the new taxonomy.
	 */
	public function test_effect() {
		$move   = 'SimpleTaxonomyRefreshed_Admin_Move';
		$plan   = $move::plan( $this->ids( 'test_cntl', 'red' ), 'test_cntl', 'post_tag' );
		$effect = $move::effect( $plan, 'test_cntl', 'post_tag' );
		$this->assertEqualSets( array( $this->posts['P1'], $this->posts['P3'] ), $effect['posts'] );
		$this->assertSame( array( $this->posts['P1'] ), array_keys( $effect['outside'] ), 'P3 still has a term' );
		$this->assertStringContainsString( 'minimum 1', $effect['outside'][ $this->posts['P1'] ] );

		// P4 has red and blue in test_flat, and blue in test_cntl, which allows two: three with green.
		wp_set_object_terms( $this->posts['P4'], $this->ids( 'test_flat', 'red', 'green', 'yellow' ), 'test_flat' );
		$plan   = $move::plan( $this->ids( 'test_flat', 'red', 'green' ), 'test_flat', 'test_cntl' );
		$effect = $move::effect( $plan, 'test_flat', 'test_cntl' );
		$this->assertContains( $this->posts['P4'], array_keys( $effect['outside'] ) );
		$this->assertStringContainsString( 'maximum 2', $effect['outside'][ $this->posts['P4'] ] );
		$this->assertNotContains( $this->posts['P1'], array_keys( $effect['outside'] ) );
		$this->assertSame( array( 'page' => 1 ), $effect['types'], 'Pages do not use test_cntl' );
	}

	/**
	 * The page, step by step.
	 */
	public function test_page() {
		$html = $this->page();
		$this->assertStringContainsString( '<select name="from" id="from" required>', $html );

		// Terms Move and Terms Migrate point to each other.
		$this->assertStringContainsString( 'admin.php?page=staxo_convert">Terms Migrate</a>', $html );
		ob_start();
		SimpleTaxonomyRefreshed_Admin_Conversion::page_conversion();
		$this->assertStringContainsString( 'admin.php?page=staxo_move">Terms Move</a>', ob_get_clean() );

		$base = array(
			'from' => 'test_flat',
			'to'   => 'post_tag',
		);
		$html = $this->page( $base + array( 'staxo_step' => 'terms' ) );
		$this->assertStringContainsString( 'name="staxo_step" value="check"', $html );
		$this->assertMatchesRegularExpression( '#value="' . $this->term( 'test_flat', 'Unsorted' )->term_id . '" disabled#', $html );

		$html = $this->page( $base + array( 'staxo_step' => 'check' ) );
		$this->assertStringContainsString( 'Choose at least one term.', $html );
		$this->assertStringContainsString( 'name="staxo_step" value="check"', $html );

		self::factory()->tag->create( array( 'name' => 'red' ) );
		$html = $this->page(
			$base + array(
				'staxo_step' => 'check',
				'terms'      => $this->ids( 'test_flat', 'red' ),
			)
		);
		$this->assertStringContainsString( 'will be merged into the existing term red', $html );
		$this->assertStringContainsString( 'Pages (1)', $html );
		$this->assertTrue( $this->term_exists_by_name( 'test_flat', 'red' ), 'Nothing is changed yet' );

		$html = $this->page(
			$base + array(
				'staxo_step' => 'move',
				'terms'      => (string) $this->ids( 'test_flat', 'red' )[0],
			)
		);
		$this->assertStringContainsString( 'Terms merged into existing ones: 1', $html );
		$this->assertFalse( $this->term_exists_by_name( 'test_flat', 'red' ) );
	}

	/**
	 * Posts outside the limits stop the move unless that is accepted.
	 */
	public function test_page_limits() {
		$fields = array(
			'from'       => 'test_cntl',
			'to'         => 'post_tag',
			'staxo_step' => 'move',
			'terms'      => (string) $this->ids( 'test_cntl', 'red' )[0],
		);
		$html   = $this->page( $fields );
		$this->assertStringContainsString( 'Nothing has been moved', $html );
		$this->assertStringContainsString( 'name="outside_ok"', $html );
		$this->assertTrue( $this->term_exists_by_name( 'test_cntl', 'red' ) );

		$this->page( $fields + array( 'outside_ok' => '1' ) );
		$this->assertFalse( $this->term_exists_by_name( 'test_cntl', 'red' ) );
	}

	/**
	 * The same taxonomy twice is refused.
	 */
	public function test_page_same_taxonomy() {
		$html = $this->page(
			array(
				'from'       => 'test_flat',
				'to'         => 'test_flat',
				'staxo_step' => 'terms',
			)
		);
		$this->assertStringContainsString( 'Choose two different taxonomies.', $html );
	}

	/**
	 * A valid nonce and the capabilities of both taxonomies are needed.
	 */
	public function test_page_permissions() {
		$this->register_locked_taxonomy();
		$locked = $this->ids( 'test_locked', 'Locked term' );
		$this->assertFalse( SimpleTaxonomyRefreshed_Admin_Move::can_move_from( get_taxonomy( 'test_locked' ) ) );
		$this->assertStringContainsString( '<option value="test_locked" disabled', str_replace( array( "='disabled'", '  ' ), array( '', ' ' ), $this->page() ) );

		try {
			$this->page(
				array(
					'from'       => 'test_locked',
					'to'         => 'category',
					'staxo_step' => 'move',
					'terms'      => (string) $locked[0],
				)
			);
			$this->fail( 'Expected a refusal' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'necessary permissions', $e->getMessage() );
		}
		$this->assertTrue( $this->term_exists_by_name( 'test_locked', 'Locked term' ) );

		$_POST    = array( 'staxo_step' => 'terms' );
		$_REQUEST = array( '_wpnonce' => 'bad' );
		$this->expectException( 'WPDieException' );
		ob_start();
		try {
			SimpleTaxonomyRefreshed_Admin_Move::page_move();
		} finally {
			ob_end_clean();
		}
	}
}
