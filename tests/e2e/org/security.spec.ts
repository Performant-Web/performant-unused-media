import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
// The namespace index is core's own and public; the routes are ours (src/Api.php, #23, #46, #51). Each needs a
// nonce and manage_options, and ApiTest::test_permissions covers the refusals.
const REST: string[] = [
	'/performant-unused-media/v1',
	'/performant-unused-media/v1/scan',
	'/performant-unused-media/v1/scan/cancel',
	'/performant-unused-media/v1/scan/resume',
	'/performant-unused-media/v1/status',
	'/performant-unused-media/v1/hold',
	'/performant-unused-media/v1/restore',
	'/performant-unused-media/v1/delete',
	'/performant-unused-media/v1/deleted.csv',
	'/performant-unused-media/v1/items',
];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [ 'admin_post_perfum_keep_data' ];

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

test.describe( 'Org pain suite: our entry points', () => {
	test( 'admin-post perfum_keep_data refuses anonymous users and requests without a valid nonce', async ( { page, requestUtils, playwright, baseURL } ) => {
		const url = '/wp-admin/admin-post.php';
		const anon = await playwright.request.newContext( { baseURL } );
		const anonymous = await anon.post( url, { form: { action: 'perfum_keep_data', keep_data: '1' }, maxRedirects: 0 } );
		expect( anonymous.status(), 'anonymous is not served' ).not.toBe( 200 );
		const missing = await page.request.post( url, { form: { action: 'perfum_keep_data', keep_data: '1' }, maxRedirects: 0 } );
		expect( missing.status(), 'a missing nonce is refused' ).toBe( 403 );
		const wrong = await page.request.post( url, { form: { action: 'perfum_keep_data', keep_data: '1', _wpnonce: 'wrong' }, maxRedirects: 0 } );
		expect( wrong.status(), 'a wrong nonce is refused' ).toBe( 403 );
		void requestUtils;
	} );

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
	} );

	test.afterAll( () => securityProbe( 'off' ) );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );
} );
