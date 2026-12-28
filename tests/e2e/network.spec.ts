import { test, expect, type BrowserContext } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from './utils/debug-log';
import { submitLoginForm } from './utils/login';

// The network page's main flow (SPEC §12 F11): the super admin scans every subsite, and the page is
// read-only. Needs a multisite stack (MULTISITE=on WP_PORT=80 bin/dev up); on single site it skips.
const NETWORK_SCREEN = 'wp-admin/network/settings.php?page=performant-unused-media-network';
const SUBADMIN = 'perfum_e2e_subadmin';
const SUBADMIN_PASSWORD = 'perfum-e2e-subadmin-pass';
// NetworkScreen::OPTION and NetworkScreen::HOOK, spelled out: the spec drives the site through WP-CLI.
const NETWORK_SCAN_OPTION = 'perfum_network_scan';
const NETWORK_SCAN_HOOK = 'perfum_network_step';

const isMultisite = (): boolean => testsCli( `wp eval 'echo is_multisite() ? "1" : "0";'` ).trim() === '1';

// Hold, restore and delete are the site's controls; the network page must have none of them.
const FORBIDDEN_CONTROL = /^(Hold|Restore|Delete)\b/;

test.describe( 'Network Admin: Unused Media (F11)', () => {
	// Decided when the file loads, so a single-site run reports the skip and does not start the tests.
	test.skip( ! isMultisite(), 'needs MULTISITE=on' );

	test.beforeAll( () => {
		// A subsite administrator who is not a super admin: an administrator of the main site, which is
		// one of the network's sites, and not in the super admins list.
		wpCli( `user delete ${ SUBADMIN } --yes` );
		wpCli( `user create ${ SUBADMIN } perfum-e2e-subadmin@example.test --role=administrator --user_pass=${ SUBADMIN_PASSWORD }` );
	} );

	test.afterAll( () => {
		wpCli( `user delete ${ SUBADMIN } --yes` );
	} );

	test.beforeEach( () => {
		// A clean start: an earlier scan's stored state (which may say "done") and any queued step are
		// removed, so the page starts idle and only this test's own scan can produce the finished text.
		wpCli( `site option delete ${ NETWORK_SCAN_OPTION }` );
		// unschedule() clears both the Action Scheduler and the WP-Cron queue, so no step survives the reset.
		wpCli( `eval 'Performant\\UnusedMedia\\Admin\\NetworkScreen::unschedule();'` );
	} );

	test( 'the super admin scans all sites; each row links to that site and the page has no hold, restore or delete', async ( { page } ) => {
		await page.goto( NETWORK_SCREEN );
		await page.getByRole( 'button', { name: 'Scan all sites', exact: true } ).click();

		// Only this run's scan shows the running text, so wait for it first. The finished text may already be
		// on the page from an earlier scan, so it cannot be the first signal.
		await expect( page.locator( '#perfum-network-state' ) ).toContainText( 'Scanning site' );
		await expect( page.locator( '#perfum-network-state' ) ).toContainText( 'Network scan finished', { timeout: 90_000 } );

		// Every subsite row's status cell is exactly "Done", and no row is still queued.
		const rows = page.locator( 'table tbody tr' );
		await expect( rows ).not.toHaveCount( 0 );
		const doneRows = rows.filter( { has: page.getByRole( 'cell', { name: 'Done', exact: true } ) } );
		await expect( doneRows ).toHaveCount( await rows.count() );
		await expect( page.getByRole( 'cell', { name: 'Queued', exact: true } ) ).toHaveCount( 0 );

		// A row's link opens that site's own Unused Media screen.
		const rowLink = page.locator( 'table tbody a[href*="upload.php?page=performant-unused-media"]' ).first();
		await rowLink.click();
		await expect( page ).toHaveURL( /upload\.php\?page=performant-unused-media/ );
		await page.goBack();

		// Read-only: no hold, restore or delete control on the network screen.
		await expect( page.getByRole( 'button', { name: FORBIDDEN_CONTROL } ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'link', { name: FORBIDDEN_CONTROL } ) ).toHaveCount( 0 );
	} );

	test( 'a subsite administrator who is not a super admin is refused the network page', async ( { browser } ) => {
		const context: BrowserContext = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		try {
			await submitLoginForm( await context.newPage(), SUBADMIN, SUBADMIN_PASSWORD );
			const response = await context.request.get( `/${ NETWORK_SCREEN }` );
			expect( response.status(), 'a non-super admin gets 403 on the network page' ).toBe( 403 );
			expect( await response.text() ).not.toContain( 'Scan all sites' );
		} finally {
			await context.close();
		}
	} );
} );
