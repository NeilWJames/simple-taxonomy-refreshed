<?php
/**
 * Tests for Terms Control (minimum and maximum number of terms) when posts are saved.
 *
 * @author Neil W. James <neil@familyjames.com>
 * @package test-simple-taxonomy-refreshed
 */

/**
 * Terms Control on the shared fixture: test_cntl has a hard control, type 2, minimum 1, maximum 2.
 *
 * @group control
 */
class Test_STaxo_Terms_Control extends STaxo_Test_Case {

	/**
	 * Log in an administrator, load the fixture and register the REST check.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		$this->login( 'administrator' );
		$this->load_fixture();
		$this->make_posts();

		// Register the REST filters for the controlled post types (normally on rest_api_init).
		SimpleTaxonomyRefreshed_Client::rest_api_init( rest_get_server() );
	}

	/**
	 * Clear the request data used by the notice tests.
	 *
	 * @return void
	 */
	public function tear_down() {
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * Change the terms control settings of test_cntl and rebuild the cache.
	 *
	 * @param array $settings STR settings to change (st_cc_*, show_in_rest ...).
	 * @return void
	 */
	private function set_control( $settings ) {
		$options = get_option( OPTION_STAXO );
		foreach ( $settings as $key => $value ) {
			$options['taxonomies']['test_cntl'][ $key ] = $value;
		}
		update_option( OPTION_STAXO, $options );
		SimpleTaxonomyRefreshed_Client::refresh_term_cntl_cache();
	}

	/**
	 * Term ids of test_cntl by name.
	 *
	 * @param string[] $names term names.
	 * @return int[]
	 */
	private function cntl_ids( $names ) {
		$ids = array();
		foreach ( $names as $name ) {
			$ids[] = $this->term( 'test_cntl', $name )->term_id;
		}

		return $ids;
	}

	/**
	 * Post data as the classic editor sends it to wp_insert_post().
	 *
	 * @param string $status post status.
	 * @param mixed  $terms  test_cntl tax_input value (null: not sent).
	 * @param array  $extra  other fields.
	 * @return array
	 */
	private function postarr( $status, $terms, $extra = array() ) {
		$postarr = array_merge(
			array(
				'ID'          => $this->posts['P1'],
				'post_title'  => 'P1',
				'post_type'   => 'post',
				'post_status' => $status,
				'post_parent' => 0,
			),
			$extra
		);
		if ( ! is_null( $terms ) ) {
			$postarr['tax_input'] = array( 'test_cntl' => $terms );
		}

		return $postarr;
	}

	/**
	 * Run the classic-editor check.
	 *
	 * @param array $postarr post data.
	 * @return string|null redirect location, or null if the save may go ahead.
	 */
	private function classic_check( $postarr ) {
		$this->expect_redirect();
		try {
			$result = SimpleTaxonomyRefreshed_Admin::check_taxonomy_value_set( false, $postarr );
		} catch ( STaxo_Redirect_Exception $e ) {
			return $e->getMessage();
		}
		$this->assertFalse( $result, 'The post should not be reported as empty' );

		return null;
	}

	/**
	 * Send a REST request to the posts endpoint.
	 *
	 * @param string $method 'POST' or 'PUT'.
	 * @param string $route  route, e.g. /wp/v2/posts or /wp/v2/posts/123.
	 * @param array  $params body parameters.
	 * @return WP_REST_Response
	 */
	private function rest( $method, $route, $params ) {
		$request = new WP_REST_Request( $method, $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_do_request( $request );
	}

	/**
	 * The error code of a REST response, or '' when it succeeded.
	 *
	 * @param WP_REST_Response $response response.
	 * @return string
	 */
	private function rest_error( $response ) {
		$data = $response->get_data();

		return ( $response->is_error() && isset( $data['code'] ) ? $data['code'] : '' );
	}

	/**
	 * The control cache holds the test_cntl settings, as integers, for posts only.
	 */
	public function test_control_cache() {
		$cache = SimpleTaxonomyRefreshed_Client::refresh_term_cntl_cache();

		$this->assertArrayHasKey( 'post', $cache );
		$this->assertArrayNotHasKey( 'page', $cache, 'test_cntl is not used on pages' );
		$cntl = $cache['post']['test_cntl'];
		$this->assertSame( 2, $cntl['st_cc_type'] );
		$this->assertSame( 1, $cntl['st_cc_hard'] );
		$this->assertSame( 1, $cntl['st_cc_min'] );
		$this->assertSame( 2, $cntl['st_cc_max'] );
		$this->assertSame( 'test_cntl', $cntl['rest_base'] );
		$this->assertSame( 'Control Terms', $cntl['label_name'] );
	}

	/**
	 * No control is cached when there is no control, or the post type is not selected.
	 */
	public function test_control_cache_exclusions() {
		$this->set_control( array( 'st_cc_types' => array( 'page' ) ) );
		$this->assertSame( array(), SimpleTaxonomyRefreshed_Client::refresh_term_cntl_cache() );

		$this->set_control(
			array(
				'st_cc_types' => '',
				'st_cc_type'  => '0',
			)
		);
		$this->assertSame( array(), SimpleTaxonomyRefreshed_Client::refresh_term_cntl_cache() );
	}

	/**
	 * Notification only (control level 0) is cached, so the post screens can show radio buttons and
	 * notices, but saving is not checked: neither the classic editor nor the REST API refuses the post.
	 */
	public function test_notification_only() {
		$this->set_control( array( 'st_cc_hard' => '0' ) );

		$cache = SimpleTaxonomyRefreshed_Client::refresh_term_cntl_cache();
		$this->assertSame( 0, $cache['post']['test_cntl']['st_cc_hard'] );

		$this->assertNull( $this->classic_check( $this->postarr( 'publish', array() ) ), 'Too few terms: saved' );
		$this->assertNull( $this->classic_check( $this->postarr( 'publish', $this->cntl_ids( array( 'red', 'green', 'blue' ) ) ) ), 'Too many terms: saved' );

		$response = $this->rest(
			'POST',
			'/wp/v2/posts',
			array(
				'title'     => 'REST post',
				'status'    => 'publish',
				'test_cntl' => array(),
			)
		);
		$this->assertSame( 201, $response->get_status() );
	}

	/**
	 * Classic editor: too few terms on a published post redirects back with an error.
	 */
	public function test_classic_minimum() {
		$location = $this->classic_check( $this->postarr( 'publish', array() ) );

		$this->assertNotNull( $location, 'Expected a redirect' );
		$this->assertStringContainsString( 'staxo_error=min', $location );
		$this->assertStringContainsString( 'staxo_tax=test_cntl', $location );
		$this->assertStringContainsString( 'post=' . $this->posts['P1'], $location );
	}

	/**
	 * Classic editor: too many terms redirects with the max error.
	 */
	public function test_classic_maximum() {
		$location = $this->classic_check( $this->postarr( 'publish', $this->cntl_ids( array( 'red', 'green', 'blue' ) ) ) );

		$this->assertStringContainsString( 'staxo_error=max', (string) $location );
	}

	/**
	 * Classic editor: one or two terms are accepted.
	 */
	public function test_classic_within_limits() {
		$this->assertNull( $this->classic_check( $this->postarr( 'publish', $this->cntl_ids( array( 'red' ) ) ) ) );
		$this->assertNull( $this->classic_check( $this->postarr( 'publish', $this->cntl_ids( array( 'red', 'green' ) ) ) ) );
	}

	/**
	 * Classic editor: the hidden 0 and the "No term" -1 are not counted as terms, and a comma list is counted.
	 */
	public function test_classic_form_values() {
		$red = $this->cntl_ids( array( 'red' ) )[0];

		$this->assertNull( $this->classic_check( $this->postarr( 'publish', array( 0, $red ) ) ) );
		$this->assertStringContainsString( 'staxo_error=min', (string) $this->classic_check( $this->postarr( 'publish', array( '0', '-1' ) ) ) );
		$this->assertStringContainsString( 'staxo_error=max', (string) $this->classic_check( $this->postarr( 'publish', 'red, green, blue' ) ) );
	}

	/**
	 * Type 2 controls drafts; type 1 only published and scheduled posts.
	 */
	public function test_classic_type_and_status() {
		$this->assertNotNull( $this->classic_check( $this->postarr( 'draft', array() ) ), 'Type 2 checks drafts' );

		$this->set_control( array( 'st_cc_type' => '1' ) );
		$this->assertNull( $this->classic_check( $this->postarr( 'draft', array() ) ), 'Type 1 does not check drafts' );
		$this->assertNotNull( $this->classic_check( $this->postarr( 'publish', array() ) ), 'Type 1 checks published posts' );
		$this->assertNotNull( $this->classic_check( $this->postarr( 'future', array() ) ), 'Type 1 checks scheduled posts' );
	}

	/**
	 * No check for new, auto-draft or trashed posts, posts without a title, or other post types.
	 */
	public function test_classic_not_checked() {
		foreach ( array( 'new', 'auto-draft', 'trash' ) as $status ) {
			$this->assertNull( $this->classic_check( $this->postarr( $status, array() ) ), "Status $status" );
		}
		$this->assertNull( $this->classic_check( $this->postarr( 'publish', array(), array( 'post_title' => '' ) ) ), 'Empty title' );
		$this->assertNull( $this->classic_check( $this->postarr( 'publish', array(), array( 'post_type' => 'page' ) ) ), 'Page' );
	}

	/**
	 * Quick edit: the error is output and the request ends.
	 */
	public function test_quick_edit() {
		ob_start();
		try {
			SimpleTaxonomyRefreshed_Admin::check_taxonomy_value_set( false, $this->postarr( 'publish', array(), array( '_inline_edit' => '1' ) ) );
			$this->fail( 'Expected WPDieException' );
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		$output = ob_get_clean();

		$this->assertStringContainsString( 'The number of terms for taxonomy (Control Terms) is less than the required minimum number 1.', $output );
	}

	/**
	 * Through wp_update_post(): the update is stopped and the stored terms are unchanged.
	 */
	public function test_classic_save_is_stopped() {
		SimpleTaxonomyRefreshed_Admin::admin_init();
		$this->expect_redirect();

		try {
			wp_update_post(
				array(
					'ID'        => $this->posts['P1'],
					'tax_input' => array( 'test_cntl' => array() ),
				)
			);
			$this->fail( 'Expected a redirect' );
		} catch ( STaxo_Redirect_Exception $e ) {
			$this->assertStringContainsString( 'staxo_error=min', $e->getMessage() );
		}
		$this->assertSame( array( 'red' ), $this->post_terms( 'P1', 'test_cntl' ) );
	}

	/**
	 * Put the Terms Control used by these tests on Categories or Tags, as an external taxonomy, and hook the check.
	 *
	 * @param string $taxonomy 'category' or 'post_tag'.
	 * @return void
	 */
	private function control_external( $taxonomy ) {
		$options = get_option( OPTION_STAXO );
		// Same control as test_cntl: any status, when saved, 1 or 2 terms.
		$options['externals'][ $taxonomy ] = array_merge(
			$options['taxonomies']['test_cntl'],
			array(
				'name'        => $taxonomy,
				'st_cc_types' => array( 'post' ),
			)
		);
		// Only the external taxonomy is controlled.
		$options['taxonomies']['test_cntl']['st_cc_type'] = '0';
		update_option( OPTION_STAXO, $options );
		$cache = SimpleTaxonomyRefreshed_Client::refresh_term_cntl_cache();
		$this->assertSame( array( $taxonomy ), array_keys( $cache['post'] ) );

		SimpleTaxonomyRefreshed_Admin::admin_init();
		$this->expect_redirect();
	}

	/**
	 * Save a post with wp_update_post() and return the redirect location, or null if it was saved.
	 *
	 * @param array $postarr post data.
	 * @return string|null
	 */
	private function update_location( $postarr ) {
		try {
			$this->assertSame( $postarr['ID'], wp_update_post( $postarr ) );
		} catch ( STaxo_Redirect_Exception $e ) {
			return $e->getMessage();
		}

		return null;
	}

	/**
	 * A save that does not send the taxonomy leaves its terms alone, so the post's current terms are counted.
	 */
	public function test_save_without_terms() {
		SimpleTaxonomyRefreshed_Admin::admin_init();
		$this->expect_redirect();

		// P1 has one term.
		$this->assertNull(
			$this->update_location(
				array(
					'ID'         => $this->posts['P1'],
					'post_title' => 'P1 renamed',
				)
			)
		);
		$this->assertSame( 'P1 renamed', get_post( $this->posts['P1'] )->post_title );
		$this->assertSame( array( 'red' ), $this->post_terms( 'P1', 'test_cntl' ) );

		// Another taxonomy is sent, but not this one.
		$this->assertNull(
			$this->update_location(
				array(
					'ID'        => $this->posts['P1'],
					'tax_input' => array( 'test_flat' => 'green' ),
				)
			)
		);

		// P5 is a draft without terms: it cannot be published.
		$location = $this->update_location(
			array(
				'ID'          => $this->posts['P5'],
				'post_status' => 'publish',
			)
		);
		$this->assertStringContainsString( 'staxo_error=min', (string) $location );
		$this->assertSame( 'draft', get_post( $this->posts['P5'] )->post_status );

		// P4 is given more terms than the maximum by other code: saving it is refused, as in the REST API.
		wp_set_object_terms( $this->posts['P4'], $this->cntl_ids( array( 'red', 'green', 'blue' ) ), 'test_cntl' );
		$location = $this->update_location(
			array(
				'ID'         => $this->posts['P4'],
				'post_title' => 'P4 renamed',
			)
		);
		$this->assertStringContainsString( 'staxo_error=max', (string) $location );
	}

	/**
	 * A new post created by code without the taxonomy has no terms.
	 */
	public function test_new_post_without_terms() {
		$postarr = $this->postarr( 'publish', null, array( 'ID' => 0 ) );

		$this->assertStringContainsString( 'staxo_error=min', (string) $this->classic_check( $postarr ) );
	}

	/**
	 * A post within the limits can be restored from the trash.
	 */
	public function test_untrash() {
		SimpleTaxonomyRefreshed_Admin::admin_init();
		$this->expect_redirect();

		wp_trash_post( $this->posts['P1'] );
		$this->assertSame( 'trash', get_post_status( $this->posts['P1'] ) );

		wp_untrash_post( $this->posts['P1'] );
		$this->assertSame( 'draft', get_post_status( $this->posts['P1'] ) );
		$this->assertSame( array( 'red' ), $this->post_terms( 'P1', 'test_cntl' ) );
	}

	/**
	 * Block editor: the second request, which saves the meta boxes of other plugins, does not send the terms.
	 */
	public function test_meta_box_save() {
		SimpleTaxonomyRefreshed_Admin::admin_init();
		$this->expect_redirect();

		$saved = 0;
		add_action(
			'save_post_post',
			static function () use ( &$saved ) {
				++$saved;
			}
		);

		$post_id = edit_post(
			array(
				'post_ID'     => $this->posts['P1'],
				'post_type'   => 'post',
				'post_author' => get_current_user_id(),
				'action'      => 'editpost',
			)
		);
		$this->assertSame( $this->posts['P1'], $post_id );
		$this->assertSame( 1, $saved, 'The save_post hook, where meta boxes are saved, should run' );
	}

	/**
	 * Bulk Edit sends the post's current terms with the new ones.
	 */
	public function test_bulk_edit() {
		SimpleTaxonomyRefreshed_Admin::admin_init();
		$this->expect_redirect();

		$result = bulk_edit_posts(
			array(
				'post_type' => 'post',
				'_status'   => '-1',
				'post'      => array( $this->posts['P1'], $this->posts['P2'] ),
				'tax_input' => array( 'test_cntl' => 'blue' ),
			)
		);
		$this->assertSame( array( $this->posts['P1'], $this->posts['P2'] ), $result['updated'] );
		$this->assertSame( array( 'blue', 'red' ), $this->post_terms( 'P1', 'test_cntl' ) );
		$this->assertSame( array( 'blue', 'green' ), $this->post_terms( 'P2', 'test_cntl' ) );
	}

	/**
	 * Run Bulk Edit as edit.php does: the request holds the bulk_edit button, and the result goes in the redirect.
	 *
	 * @param string[] $labels posts, as labels from make_posts().
	 * @param array    $args   other form fields.
	 * @return string the redirect location.
	 */
	private function bulk_edit( $labels, $args = array() ) {
		$ids = array();
		foreach ( $labels as $label ) {
			$ids[] = $this->posts[ $label ];
		}
		$done = bulk_edit_posts(
			array_merge(
				array(
					'post_type' => 'post',
					'_status'   => '-1',
					'post'      => $ids,
					'bulk_edit' => 'Update',
				),
				$args
			)
		);

		return apply_filters( 'wp_redirect', add_query_arg( 'updated', count( $done['updated'] ), admin_url( 'edit.php' ) ), 302 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
	}

	/**
	 * The notice shown on the posts list after a Bulk Edit.
	 *
	 * @return string
	 */
	private function bulk_notice() {
		set_current_screen( 'edit-post' );
		ob_start();
		SimpleTaxonomyRefreshed_Admin::bulk_edit_notice();

		return ob_get_clean();
	}

	/**
	 * Bulk Edit: posts outside the limits are skipped and listed, and the others are saved.
	 */
	public function test_bulk_edit_skips_posts() {
		SimpleTaxonomyRefreshed_Admin::admin_init();

		// P5 has no terms; P3 has two, so a third is too many.
		$location = $this->bulk_edit( array( 'P1', 'P5', 'P2' ), array( 'comment_status' => 'closed' ) );
		$this->assertStringContainsString( 'updated=2', $location );
		$this->assertSame( 'closed', get_post( $this->posts['P1'] )->comment_status );
		$this->assertSame( 'open', get_post( $this->posts['P5'] )->comment_status, 'P5 is skipped' );
		$this->assertSame( 'closed', get_post( $this->posts['P2'] )->comment_status, 'The post after P5 is saved' );

		$notice = $this->bulk_notice();
		$this->assertStringContainsString( '1 post was not updated', $notice );
		$this->assertStringContainsString( 'post=' . $this->posts['P5'] . '&#038;action=edit', $notice );
		$this->assertStringContainsString( 'The number of terms for taxonomy (Control Terms) is less than the required minimum number 1.', $notice );
		$this->assertStringNotContainsString( 'post=' . $this->posts['P1'] . '&', $notice );
		$this->assertSame( '', $this->bulk_notice(), 'The notice is shown once' );

		$location = $this->bulk_edit( array( 'P3', 'P1' ), array( 'tax_input' => array( 'test_cntl' => 'green' ) ) );
		$this->assertStringContainsString( 'updated=1', $location );
		$this->assertSame( array( 'blue', 'red' ), $this->post_terms( 'P3', 'test_cntl' ) );
		$this->assertSame( array( 'green', 'red' ), $this->post_terms( 'P1', 'test_cntl' ) );
		$this->assertStringContainsString( 'greater than the required maximum number 2', $this->bulk_notice() );
	}

	/**
	 * Bulk Edit: when every post is skipped, none is reported as updated.
	 */
	public function test_bulk_edit_all_skipped() {
		SimpleTaxonomyRefreshed_Admin::admin_init();

		$location = $this->bulk_edit( array( 'P5', 'P6' ), array( 'comment_status' => 'closed' ) );
		$this->assertStringNotContainsString( 'updated=', $location );
		$this->assertStringContainsString( '2 posts were not updated', $this->bulk_notice() );
	}

	/**
	 * Bulk Edit: nothing of a skipped post changes, including its format and sticky setting.
	 */
	public function test_bulk_edit_skipped_unchanged() {
		SimpleTaxonomyRefreshed_Admin::admin_init();
		set_post_format( $this->posts['P5'], 'video' );
		$args = array(
			'post_format' => 'aside',
			'sticky'      => 'sticky',
		);

		$this->bulk_edit( array( 'P5', 'P6', 'P1' ), $args );
		$this->assertSame( 'video', get_post_format( $this->posts['P5'] ) );
		$this->assertFalse( get_post_format( $this->posts['P6'] ) );
		$this->assertSame( 'aside', get_post_format( $this->posts['P1'] ) );
		$this->assertSame( array( $this->posts['P1'] ), array_values( get_option( 'sticky_posts' ) ) );
	}

	/**
	 * Bulk Edit: no notice, and the redirect is unchanged, when no post is skipped.
	 */
	public function test_bulk_edit_none_skipped() {
		SimpleTaxonomyRefreshed_Admin::admin_init();

		$this->assertStringContainsString( 'updated=2', $this->bulk_edit( array( 'P1', 'P2' ) ) );
		$this->assertSame( '', $this->bulk_notice() );
	}

	/**
	 * Categories: the edit form and Quick Edit send them as post_category, not in tax_input.
	 */
	public function test_categories() {
		$this->control_external( 'category' );
		$cats = self::factory()->category->create_many( 3 );
		$post = array( 'ID' => $this->posts['P1'] );

		$this->assertNull( $this->update_location( $post + array( 'post_category' => array( 0, $cats[0] ) ) ) );
		$this->assertSame( array( $cats[0] ), wp_get_post_categories( $post['ID'] ) );

		// The form sends only its hidden 0 when nothing is ticked.
		$location = $this->update_location( $post + array( 'post_category' => array( 0 ) ) );
		$this->assertStringContainsString( 'staxo_error=min', (string) $location );

		$location = $this->update_location( $post + array( 'post_category' => array_merge( array( 0 ), $cats ) ) );
		$this->assertStringContainsString( 'staxo_error=max', (string) $location );
		$this->assertSame( array( $cats[0] ), wp_get_post_categories( $post['ID'] ) );

		// Not sent: the current category is counted.
		$this->assertNull( $this->update_location( $post + array( 'post_title' => 'P1 renamed' ) ) );
	}

	/**
	 * Tags: the edit form sends them in tax_input, but code may use tags_input.
	 */
	public function test_tags() {
		$this->control_external( 'post_tag' );
		$post = array( 'ID' => $this->posts['P1'] );

		$this->assertNull( $this->update_location( $post + array( 'tags_input' => array( 'one', 'two' ) ) ) );
		$this->assertSame( array( 'one', 'two' ), $this->post_terms( 'P1', 'post_tag' ) );

		$location = $this->update_location( $post + array( 'tags_input' => 'one, two, three' ) );
		$this->assertStringContainsString( 'staxo_error=max', (string) $location );

		// The form's tax_input is used when both are present.
		$this->assertNull( $this->update_location( $post + array( 'tax_input' => array( 'post_tag' => 'three' ) ) ) );
		$this->assertSame( array( 'three' ), $this->post_terms( 'P1', 'post_tag' ) );

		// Not sent: the current tag is counted.
		$this->assertNull( $this->update_location( $post + array( 'post_title' => 'P1 renamed' ) ) );
	}

	/**
	 * REST: creating a published post with too few or too many terms is refused.
	 */
	public function test_rest_create_limits() {
		$base = array(
			'title'  => 'REST post',
			'status' => 'publish',
		);

		$response = $this->rest( 'POST', '/wp/v2/posts', array_merge( $base, array( 'test_cntl' => array() ) ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_minimum_terms', $this->rest_error( $response ) );

		$response = $this->rest( 'POST', '/wp/v2/posts', array_merge( $base, array( 'test_cntl' => $this->cntl_ids( array( 'red', 'green', 'blue' ) ) ) ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_maximum_terms', $this->rest_error( $response ) );

		$response = $this->rest( 'POST', '/wp/v2/posts', array_merge( $base, array( 'test_cntl' => $this->cntl_ids( array( 'red' ) ) ) ) );
		$this->assertSame( 201, $response->get_status() );
	}

	/**
	 * REST: an update that does not send the taxonomy uses the post's current terms (review finding M7).
	 */
	public function test_rest_update_without_terms() {
		$response = $this->rest( 'POST', '/wp/v2/posts/' . $this->posts['P1'], array( 'title' => 'P1 renamed' ) );
		$this->assertSame( 200, $response->get_status() );

		// P5 is a draft with no test_cntl terms: publishing it without sending terms is refused.
		$response = $this->rest( 'POST', '/wp/v2/posts/' . $this->posts['P5'], array( 'status' => 'publish' ) );
		$this->assertSame( 'rest_minimum_terms', $this->rest_error( $response ) );
	}

	/**
	 * REST: removing all terms from a published post is refused and nothing changes.
	 */
	public function test_rest_update_remove_terms() {
		$response = $this->rest( 'POST', '/wp/v2/posts/' . $this->posts['P1'], array( 'test_cntl' => array() ) );

		$this->assertSame( 'rest_minimum_terms', $this->rest_error( $response ) );
		$this->assertSame( array( 'red' ), $this->post_terms( 'P1', 'test_cntl' ) );
	}

	/**
	 * REST: type 2 checks drafts; type 1 does not.
	 */
	public function test_rest_type_and_status() {
		$params = array(
			'title'     => 'REST draft',
			'status'    => 'draft',
			'test_cntl' => array(),
		);

		$this->assertSame( 'rest_minimum_terms', $this->rest_error( $this->rest( 'POST', '/wp/v2/posts', $params ) ) );

		$this->set_control( array( 'st_cc_type' => '1' ) );
		$this->assertSame( 201, $this->rest( 'POST', '/wp/v2/posts', $params )->get_status() );
	}

	/**
	 * REST batch requests are checked the same way.
	 */
	public function test_rest_batch() {
		$request = new WP_REST_Request( 'POST', '/batch/v1' );
		$request->set_param(
			'requests',
			array(
				array(
					'method' => 'POST',
					'path'   => '/wp/v2/posts/' . $this->posts['P1'],
					'body'   => array( 'title' => 'P1 batch' ),
				),
				array(
					'method' => 'POST',
					'path'   => '/wp/v2/posts/' . $this->posts['P2'],
					'body'   => array( 'test_cntl' => array() ),
				),
			)
		);
		$data = rest_do_request( $request )->get_data();

		$this->assertSame( 200, $data['responses'][0]['status'] );
		$this->assertSame( 403, $data['responses'][1]['status'] );
		$this->assertSame( 'rest_minimum_terms', $data['responses'][1]['body']['code'] );
		$this->assertSame( array( 'green' ), $this->post_terms( 'P2', 'test_cntl' ) );
	}

	/**
	 * The notice after a refused classic save names the taxonomy.
	 */
	public function test_error_notice() {
		$_GET = array(
			'staxo_terms' => wp_create_nonce( 'terms' ),
			'staxo_error' => 'minmax',
			'staxo_tax'   => 'test_cntl',
		);

		ob_start();
		SimpleTaxonomyRefreshed_Admin::admin_error_check();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Your post needs to have more terms for the taxonomy - Control Terms entered.', $output );
		$this->assertStringContainsString( 'Your post needs to have less terms for taxonomy - Control Terms.', $output );
		$this->assertStringContainsString( 'Your update has been cancelled', $output );
	}

	/**
	 * No notice without a valid nonce.
	 */
	public function test_error_notice_needs_nonce() {
		$_GET = array(
			'staxo_terms' => 'bad',
			'staxo_error' => 'min',
			'staxo_tax'   => 'test_cntl',
		);

		ob_start();
		SimpleTaxonomyRefreshed_Admin::admin_error_check();
		$this->assertSame( '', ob_get_clean() );
	}
}
