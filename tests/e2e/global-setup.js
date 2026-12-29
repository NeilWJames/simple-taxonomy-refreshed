/**
 * Wait until WordPress and the plugin are ready, before any test runs.
 *
 * Playwright starts as soon as the site answers. wp-env activates the plugins after
 * that, so without this wait the first tests can run while the plugin is not active yet
 * (the test helper then stops with "Undefined constant OPTION_STAXO").
 *
 * The helper must-use plugin answers staxo-e2e/v1/ready with { ready: true } once the
 * plugin has loaded.
 */
const { request } = require( '@playwright/test' );

/** How long to wait for the plugin, and between two tries, in milliseconds. */
const LIMIT = 180_000;
const INTERVAL = 1_000;

/**
 * Playwright global set-up.
 *
 * @param {import('@playwright/test').FullConfig} config Playwright configuration.
 * @return {Promise<void>}
 */
module.exports = async function globalSetup( config ) {
	const { baseURL } = config.projects[ 0 ].use;
	const context = await request.newContext( { baseURL } );
	const end = Date.now() + LIMIT;
	let last = '';

	try {
		while ( Date.now() < end ) {
			try {
				const response = await context.get(
					'/?rest_route=/staxo-e2e/v1/ready'
				);
				last = await response.text();
				if ( JSON.parse( last ).ready === true ) {
					return;
				}
			} catch ( error ) {
				// Not answering, or not JSON yet (for example the installation page).
				last = last || error.message;
			}
			await new Promise( ( resolve ) => setTimeout( resolve, INTERVAL ) );
		}
	} finally {
		await context.dispose();
	}

	throw new Error(
		`Simple Taxonomy Refreshed is not active on ${ baseURL } after ${
			LIMIT / 1000
		} seconds. Last answer: ${ last.slice( 0, 500 ) }`
	);
};
