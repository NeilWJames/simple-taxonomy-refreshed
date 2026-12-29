<?php
/**
 * Tests for Unused Terms.
 *
 * @author Neil W. James <neil@familyjames.com>
 * @package test-simple-taxonomy-refreshed
 */

/**
 * Finding and deleting the terms that no post has.
 *
 * @group unused
 */
class Test_STaxo_Unused extends STaxo_Test_Case {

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
	 * Names of the unused terms of a taxonomy.
	 *
	 * @param string $taxonomy taxonomy name.
	 * @return string[]
	 */
	private function unused( $taxonomy ) {
		$names = array();
		foreach ( SimpleTaxonomyRefreshed_Admin_Unused::find( $taxonomy ) as $item ) {
			$names[] = $item['term']->name;
		}

		return $names;
	}

	/**
	 * Show the page after submitting a step.
	 *
	 * @param array $fields form fields.
	 * @return string HTML.
	 */
	private function page( $fields = array() ) {
		$_POST    = $fields;
		$_REQUEST = array_merge( $fields, array( '_wpnonce' => wp_create_nonce( SimpleTaxonomyRefreshed_Admin_Unused::UNUSED_SLUG ) ) );
		ob_start();
		try {
			SimpleTaxonomyRefreshed_Admin_Unused::page_unused();
		} finally {
			$html = ob_get_clean();
		}

		return $html;
	}

	/**
	 * Posts of every status count, whatever the stored count; the default term is never listed.
	 */
	public function test_find() {
		// Yellow is only on a draft and a pending post, cyan on a private one: their stored count is 0.
		$this->assertSame( 0, $this->term( 'test_flat', 'yellow' )->count );
		$this->assertSame( array(), $this->unused( 'test_flat' ) );

		wp_delete_post( $this->posts['P8'], true );
		$this->assertSame( array(), $this->unused( 'test_flat' ), 'Unsorted is the default term' );

		wp_delete_post( $this->posts['P7'], true );
		$this->assertSame( array( 'cyan' ), $this->unused( 'test_flat' ) );

		// Red is still on P9, which is in the trash.
		foreach ( array( 'P1', 'P4', 'PG1' ) as $label ) {
			wp_delete_post( $this->posts[ $label ], true );
		}
		$this->assertNotContains( 'red', $this->unused( 'test_flat' ) );
	}

	/**
	 * Hierarchical: the parents of a used term are not listed.
	 */
	public function test_find_hierarchy() {
		// Music and Art have no posts of their own.
		$this->assertSame( array( 'Misc' ), $this->unused( 'test_hier' ) );

		wp_delete_post( $this->posts['P7'], true );
		wp_delete_post( $this->posts['P8'], true );
		$this->assertSame( array( 'Art', 'Painting', 'Sculpture', 'Misc' ), $this->unused( 'test_hier' ) );
	}

	/**
	 * Only terms that are still unused are deleted.
	 */
	public function test_delete() {
		wp_delete_post( $this->posts['P7'], true );
		$cyan = $this->term( 'test_flat', 'cyan' )->term_id;
		$red  = $this->term( 'test_flat', 'red' )->term_id;

		$done = SimpleTaxonomyRefreshed_Admin_Unused::delete( array( $cyan, $red ), 'test_flat' );
		$this->assertSame( 1, $done['deleted'] );
		$this->assertSame( array( 'red' ), $done['kept'] );
		$this->assertFalse( $this->term_exists_by_name( 'test_flat', 'cyan' ) );
	}

	/**
	 * A parent can be deleted without its unused child, which goes up a level.
	 */
	public function test_delete_parent_only() {
		wp_delete_post( $this->posts['P7'], true );
		wp_delete_post( $this->posts['P8'], true );
		SimpleTaxonomyRefreshed_Admin_Unused::delete( array( $this->term( 'test_hier', 'Art' )->term_id, $this->term( 'test_hier', 'Sculpture' )->term_id ), 'test_hier' );
		$this->assertSame( 0, $this->term( 'test_hier', 'Painting' )->parent );
		$this->assertFalse( $this->term_exists_by_name( 'test_hier', 'Sculpture' ) );
	}

	/**
	 * The page, step by step.
	 */
	public function test_page() {
		$this->assertStringContainsString( 'name="staxo_step" value="list"', $this->page() );

		$list = array(
			'taxonomy'   => 'test_hier',
			'staxo_step' => 'list',
		);
		$html = $this->page( $list );
		$this->assertStringContainsString( 'Unused terms of', $html );
		$this->assertStringContainsString( '>Misc</label>', $html );
		$this->assertStringContainsString( 'There are none.', $this->page( array_merge( $list, array( 'taxonomy' => 'test_flat' ) ) ) );

		$misc = $this->term( 'test_hier', 'Misc' )->term_id;
		$html = $this->page( array_merge( $list, array( 'staxo_step' => 'check' ) ) );
		$this->assertStringContainsString( 'Choose at least one term.', $html );

		$html = $this->page(
			array_merge(
				$list,
				array(
					'staxo_step' => 'check',
					'terms'      => array( (string) $misc ),
				)
			)
		);
		$this->assertStringContainsString( 'This cannot be undone.', $html );
		$this->assertTrue( $this->term_exists_by_name( 'test_hier', 'Misc' ) );

		$html = $this->page(
			array_merge(
				$list,
				array(
					'staxo_step' => 'delete',
					'terms'      => (string) $misc,
				)
			)
		);
		$this->assertStringContainsString( '1 term deleted.', $html );
		$this->assertFalse( $this->term_exists_by_name( 'test_hier', 'Misc' ) );
	}

	/**
	 * The taxonomy's delete_terms capability is needed.
	 */
	public function test_page_permissions() {
		$this->register_locked_taxonomy();
		$this->grant_caps( 'manage_locked' );
		$this->expectException( 'WPDieException' );
		$this->page(
			array(
				'taxonomy'   => 'test_locked',
				'staxo_step' => 'delete',
				'terms'      => (string) $this->term( 'test_locked', 'Locked term' )->term_id,
			)
		);
	}
}
