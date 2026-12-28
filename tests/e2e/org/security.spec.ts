import { test, expect, type Browser, type BrowserContext } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe, wpCli } from '../utils/debug-log';
import { submitLoginForm } from '../utils/login';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
// The namespace index is core's own and public; the routes are ours (src/Api.php, #23, #46, #51, #133). Each needs a
// nonce and manage_options, and ApiTest::test_permissions covers the refusals.
const REST: string[] = [
	'/performant-unused-media/v1',
	'/performant-unused-media/v1/scan',
	'/performant-unused-media/v1/scan/cancel',
	'/performant-unused-media/v1/scan/resume',
	'/performant-unused-media/v1/status',
	'/performant-unused-media/v1/schedule',
	'/performant-unused-media/v1/orphans/scan',
	'/performant-unused-media/v1/orphans',
	'/performant-unused-media/v1/hold',
	'/performant-unused-media/v1/restore',
	'/performant-unused-media/v1/delete',
	'/performant-unused-media/v1/deleted.csv',
	'/performant-unused-media/v1/items',
];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [ 'admin_post_perfum_keep_data' ];

// admin-post.php, the keep-data form's action (src/Lifecycle.php, #53). The option it must not change:
const KEEP_ACTION = 'perfum_keep_data';
const KEEP_OPTION = 'perfum_keep_data';
const ADMIN_POST_URL = '/wp-admin/admin-post.php';
const SUBSCRIBER = 'perfum_e2e_subscriber';
const SUBSCRIBER_PASSWORD = 'perfum-e2e-subscriber-pass';

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

/** The option's value, or '' when it is not set (wp option get exits non-zero for a missing option). */
function keepOption(): string {
	return wpCli( `option get ${ KEEP_OPTION }` ).trim();
}

/** Start each refusal from "not ticked", so a change by the refused request would show. */
function resetKeepOption(): void {
	wpCli( `option delete ${ KEEP_OPTION }` );
}

/** A subscriber's own logged-in context, and the nonce for the keep-data action from the probe. */
async function subscriberContext( browser: Browser ): Promise< { context: BrowserContext; nonce: string } > {
	const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
	await submitLoginForm( await context.newPage(), SUBSCRIBER, SUBSCRIBER_PASSWORD );
	const response = await context.request.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ KEEP_ACTION }` );
	const { nonce } = ( await response.json() ) as Probe;
	return { context, nonce };
}

test.describe( 'Org pain suite: our entry points', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
		wpCli( `user delete ${ SUBSCRIBER } --yes` );
		wpCli( `user create ${ SUBSCRIBER } perfum-e2e-subscriber@example.test --role=subscriber --user_pass=${ SUBSCRIBER_PASSWORD }` );
	} );

	test.afterAll( () => {
		securityProbe( 'off' );
		wpCli( `user delete ${ SUBSCRIBER } --yes` );
		resetKeepOption();
	} );

	test( 'keep-data refuses an anonymous request and leaves the option alone', async ( { playwright, baseURL } ) => {
		resetKeepOption();
		const anon = await playwright.request.newContext( { baseURL } );
		const response = await anon.post( ADMIN_POST_URL, { form: { action: KEEP_ACTION, keep_data: '1' }, maxRedirects: 0 } );
		expect( response.status(), 'anonymous is refused' ).toBe( 403 );
		expect( keepOption(), 'the option is unchanged' ).toBe( '' );
		await anon.dispose();
	} );

	test( 'keep-data refuses a subscriber with a valid nonce and leaves the option alone', async ( { browser } ) => {
		resetKeepOption();
		const { context, nonce } = await subscriberContext( browser );
		expect( nonce, 'the probe gives the subscriber a nonce' ).not.toBe( '' );
		const response = await context.request.post( ADMIN_POST_URL, {
			form: { action: KEEP_ACTION, keep_data: '1', _wpnonce: nonce },
			maxRedirects: 0,
		} );
		expect( response.status(), 'a subscriber without manage_options is refused' ).toBe( 403 );
		expect( keepOption(), 'the option is unchanged' ).toBe( '' );
		await context.close();
	} );

	test( 'keep-data refuses a missing nonce and leaves the option alone', async ( { page } ) => {
		resetKeepOption();
		const response = await page.request.post( ADMIN_POST_URL, {
			form: { action: KEEP_ACTION, keep_data: '1' },
			maxRedirects: 0,
		} );
		expect( response.status(), 'a missing nonce is refused' ).toBe( 403 );
		expect( keepOption(), 'the option is unchanged' ).toBe( '' );
	} );

	test( 'keep-data refuses a wrong nonce and leaves the option alone', async ( { page } ) => {
		resetKeepOption();
		const response = await page.request.post( ADMIN_POST_URL, {
			form: { action: KEEP_ACTION, keep_data: '1', _wpnonce: 'wrong' },
			maxRedirects: 0,
		} );
		expect( response.status(), 'a wrong nonce is refused' ).toBe( 403 );
		expect( keepOption(), 'the option is unchanged' ).toBe( '' );
	} );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );
} );
