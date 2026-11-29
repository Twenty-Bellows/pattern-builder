/**
 * Runs once before the suite: logs in, keeps the session for every test, and
 * refuses to go on against a site that is not a test site.
 */
const { request } = require( '@playwright/test' );
const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { Site } = require( './site' );

module.exports = async function globalSetup( config ) {
	const { baseURL, storageState } = config.projects[ 0 ].use;
	const requestContext = await request.newContext( { baseURL } );
	const requestUtils = new RequestUtils( requestContext, {
		storageStatePath: storageState,
	} );

	await requestUtils.setupRest();

	const site = await Site.connect( requestUtils );
	await site.reset();

	await requestContext.dispose();
};
