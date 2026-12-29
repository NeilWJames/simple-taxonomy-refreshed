/**
 * Terms Move, Unused Terms, Term Redirects and the post types of an external taxonomy.
 *
 * Fixture staxo-config-e2e-merge.json: e2e_genre ("Genres"), hierarchical, for posts, no
 * Terms Control. Terms and posts are created through the REST API:
 *
 *   Music
 *   └ Jazz
 *     └ Bebop
 *   Unwanted
 *
 *   "E2E Jazz post" → Jazz; "E2E Bebop draft" → Bebop.
 */
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

/**
 * Internal dependencies
 */
import {
	resetStaxo,
	loadConfig,
	editUrl,
	collectPageErrors,
	expectNoAxeViolations,
} from '../helpers';

const TAX = 'e2e_genre';
const WRAP = '#wpbody-content .wrap';

/**
 * Create a term through the REST API.
 *
 * @param {Object} requestUtils RequestUtils fixture.
 * @param {string} name         Term name.
 * @param {number} parent       Parent term ID (0 for top level).
 * @return {Promise<number>} Term ID.
 */
async function createTerm( requestUtils, name, parent = 0 ) {
	const term = await requestUtils.rest( {
		method: 'POST',
		path: `/wp/v2/${ TAX }`,
		data: { name, parent },
	} );
	return term.id;
}

/**
 * Names of the terms of a taxonomy.
 *
 * @param {Object} requestUtils RequestUtils fixture.
 * @param {string} restBase     Taxonomy REST base.
 * @return {Promise<string[]>} Names.
 */
async function termNames( requestUtils, restBase ) {
	const terms = await requestUtils.rest( {
		path: `/wp/v2/${ restBase }`,
		params: { per_page: 100 },
	} );
	return terms.map( ( term ) => term.name );
}

/**
 * Delete the categories that the tests have moved there.
 *
 * @param {Object} requestUtils RequestUtils fixture.
 */
async function deleteCategories( requestUtils ) {
	const terms = await requestUtils.rest( {
		path: '/wp/v2/categories',
		params: { per_page: 100 },
	} );
	for ( const term of terms ) {
		if ( [ 'Music', 'Jazz', 'Bebop' ].includes( term.name ) ) {
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/categories/${ term.id }`,
				params: { force: true },
			} );
		}
	}
}

test.describe( 'Term tools', () => {
	let ids;
	let jazzPost;

	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.deleteAllPosts();
		await deleteCategories( requestUtils );
		await resetStaxo( requestUtils );
		await loadConfig( requestUtils, 'staxo-config-e2e-merge.json' );

		const music = await createTerm( requestUtils, 'Music' );
		const jazz = await createTerm( requestUtils, 'Jazz', music );
		const bebop = await createTerm( requestUtils, 'Bebop', jazz );
		await createTerm( requestUtils, 'Unwanted' );
		ids = { music, jazz, bebop };

		jazzPost = await requestUtils.createPost( {
			title: 'E2E Jazz post',
			status: 'publish',
			[ TAX ]: [ jazz ],
		} );
		await requestUtils.createPost( {
			title: 'E2E Bebop draft',
			status: 'draft',
			[ TAX ]: [ bebop ],
		} );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.deleteAllPosts();
		await deleteCategories( requestUtils );
		await resetStaxo( requestUtils );
	} );

	test( 'Terms Move: moves terms with their posts and redirects the old address', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const errors = collectPageErrors( page );
		const { link } = await requestUtils.rest( {
			path: `/wp/v2/${ TAX }/${ ids.jazz }`,
		} );

		await admin.visitAdminPage( 'admin.php?page=staxo_move' );
		await expectNoAxeViolations( page, WRAP );
		await page.getByLabel( 'Move terms from' ).selectOption( TAX );
		await page.getByLabel( 'Move terms to' ).selectOption( 'category' );
		await page.getByRole( 'button', { name: 'Choose terms' } ).click();

		await expectNoAxeViolations( page, WRAP );
		await page.getByRole( 'checkbox', { name: /Jazz$/ } ).check();
		await page.getByRole( 'checkbox', { name: /Bebop$/ } ).check();
		await page.getByRole( 'button', { name: 'Check the move' } ).click();

		await expect(
			page.getByText( '2 terms will be moved:' )
		).toBeVisible();
		await expect(
			page.getByText( '2 posts have these terms' )
		).toBeVisible();
		await expectNoAxeViolations( page, WRAP );
		await page.getByRole( 'button', { name: 'Move the terms' } ).click();

		await expect( page.getByText( 'Terms moved: 2' ) ).toBeVisible();
		await expect(
			page.getByText( 'Old addresses redirected: 2' )
		).toBeVisible();
		await expectNoAxeViolations( page, WRAP );

		const post = await requestUtils.rest( {
			path: `/wp/v2/posts/${ jazzPost.id }`,
		} );
		expect( post.categories ).toContain( ids.jazz );
		expect( post[ TAX ] ).toEqual( [] );
		expect( await termNames( requestUtils, TAX ) ).toEqual( [
			'Music',
			'Unwanted',
		] );

		// The old address leads to the category.
		await page.goto( link );
		expect( page.url() ).not.toBe( link );
		await expect( page.locator( 'body' ) ).toHaveClass( /category-jazz/ );

		// The redirect is listed, and can be removed.
		await admin.visitAdminPage( 'admin.php?page=staxo_redirects' );
		await expectNoAxeViolations( page, WRAP );
		await page.getByRole( 'checkbox', { name: 'Select All' } ).check();
		await page
			.getByRole( 'button', { name: 'Remove the chosen redirects' } )
			.click();
		await expect( page.getByText( '2 redirects removed.' ) ).toBeVisible();
		await expect(
			page.getByText( 'There are no redirects.' )
		).toBeVisible();
		expect( errors ).toEqual( [] );
	} );

	test( 'Unused Terms: lists and deletes only terms without posts', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage( 'admin.php?page=staxo_unused' );
		await expectNoAxeViolations( page, WRAP );
		await page
			.getByLabel( 'Taxonomy', { exact: true } )
			.selectOption( TAX );
		await page.getByRole( 'button', { name: 'Find unused terms' } ).click();

		// Bebop is only on a draft; Music has a child that is used.
		await expect(
			page.getByRole( 'checkbox', { name: 'Unwanted' } )
		).toBeVisible();
		for ( const name of [ 'Music', 'Jazz', 'Bebop' ] ) {
			await expect(
				page.getByRole( 'checkbox', { name: new RegExp( name ) } )
			).toHaveCount( 0 );
		}
		await expectNoAxeViolations( page, WRAP );

		await page.getByRole( 'checkbox', { name: 'Select All' } ).check();
		await expect(
			page.getByRole( 'checkbox', { name: 'Unwanted' } )
		).toBeChecked();
		await page
			.getByRole( 'button', { name: 'Delete the chosen terms' } )
			.click();
		await expect(
			page.getByText( 'This cannot be undone.' )
		).toBeVisible();
		await expectNoAxeViolations( page, WRAP );
		await page
			.getByRole( 'button', { name: 'Delete', exact: true } )
			.click();

		await expect( page.getByText( '1 term deleted.' ) ).toBeVisible();
		await expect( page.getByText( 'There are none.' ) ).toBeVisible();
		expect( await termNames( requestUtils, TAX ) ).not.toContain(
			'Unwanted'
		);
	} );

	test( 'Extra Functions: gives Categories to Pages', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage( editUrl( 'category' ) );
		const panel = page.getByRole( 'tabpanel', { name: 'Post Types' } );
		await expect(
			panel.getByRole( 'checkbox', { name: 'Posts' } )
		).toBeDisabled();
		await panel.getByRole( 'checkbox', { name: 'Pages' } ).check();
		await page.getByRole( 'button', { name: 'Update taxonomy' } ).click();
		await expect( page.getByText( /updated successfully/ ) ).toBeVisible();

		// The REST API (and so the block editor) now has categories on pages.
		const created = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/pages',
			data: {
				title: 'E2E page with a category',
				status: 'publish',
				categories: [ 1 ],
			},
		} );
		expect( created.categories ).toEqual( [ 1 ] );

		await page.goto( '/?cat=1' );
		await expect(
			page.getByText( 'E2E page with a category' ).first()
		).toBeVisible();

		await requestUtils.rest( {
			method: 'DELETE',
			path: `/wp/v2/pages/${ created.id }`,
			params: { force: true },
		} );
	} );
} );
