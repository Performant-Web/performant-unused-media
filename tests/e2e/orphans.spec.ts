import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { makeImage } from './utils/image';
import { runDueCron, testsCli, wpCli } from './utils/debug-log';

const SCREEN = 'upload.php?page=performant-unused-media&tab=orphans';

// The "No media entry" main flow (SPEC §12 F9): list a placed file, not the uploaded media file, nothing to hold or delete.
test( 'lists a file with no media entry and offers no action on it', async ( { admin, page, requestUtils } ) => {
	await requestUtils.deleteAllMedia();
	const media = await requestUtils.uploadMedia( await makeImage( 'orphans-media.png', 40 ) );
	const placed = testsCli( 'wp eval-file wp-content/plugins/performant-unused-media/tests/e2e/fixtures/orphan-file.php' ).trim();
	expect( placed ).toMatch( /^\d{4}\/\d{2}\/perfum-orphan-placed\.png$/ );

	await admin.visitAdminPage( SCREEN );
	await Promise.all( [ page.waitForEvent( 'load' ), page.getByRole( 'button', { name: /^(Find files with no media entry|List again)$/ } ).click() ] );
	// The screen advances one step per 5 s poll, about 47 s for the whole listing on a quiet machine: too close to the
	// wait below on a slow runner (nightly #159). Run the due steps as WP-Cron would, so it ends when the job does.
	await expect.poll( () => {
		runDueCron();
		return wpCli( 'option pluck perfum_orphans state' ).trim();
	}, { timeout: 60_000, intervals: [ 1_000 ] } ).toBe( 'done' );
	await expect( page.locator( '#perfum-orphans[data-polling="0"] table.wp-list-table' ) ).toBeVisible( { timeout: 60_000 } );

	const row = page.locator( 'tbody tr', { hasText: 'perfum-orphan-placed.png' } );
	await expect( row ).toHaveCount( 1 );
	await expect( row ).toContainText( '50 MB' );
	await expect( row ).toContainText( 'Not referenced' );
	await expect( page.locator( 'tbody' ) ).not.toContainText( String( media.source_url ).split( '/' ).pop()! );
	await expect( page.locator( '#perfum-orphans' ) ).toContainText( /\d+ files? without a media entry, .+ in total\./ );
	await expect( page.getByRole( 'button', { name: 'List again' } ) ).toBeVisible();
	await expect( page.locator( '.subsubsub a', { hasText: 'No media entry' } ) ).toContainText( /\(\d+\)/ );

	await expect( page.getByRole( 'button', { name: /Hold|Delete|Restore/ } ) ).toHaveCount( 0 );
	await expect( page.locator( 'tbody input[type="checkbox"], .bulkactions, .row-actions' ) ).toHaveCount( 0 );
	testsCli( 'rm -f wp-content/uploads/' + placed );
} );
