import { readFileSync } from 'node:fs';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { makeImage } from './utils/image';
import { wpCli } from './utils/debug-log';

const SCREEN = 'upload.php?page=performant-unused-media';

// The delete main flow (SPEC §12 F6): hold 3 unused files, age the hold, delete with the typed count, get the CSV.
test( 'deletes held files after the typed count and offers the CSV', async ( { admin, page, requestUtils } ) => {
	await requestUtils.deleteAllMedia();
	const uploaded = [];
	for ( const i of [ 0, 1, 2 ] ) {
		uploaded.push( await requestUtils.uploadMedia( await makeImage( `delete-${ i }.png`, 30 + i * 10 ) ) );
	}

	await admin.visitAdminPage( SCREEN );
	await Promise.all( [ page.waitForEvent( 'load' ), page.getByRole( 'button', { name: /^Scan( again)?$/ } ).click() ] );
	await expect( page.locator( '#perfum-screen[data-polling="0"] .subsubsub' ) ).toBeVisible( { timeout: 60_000 } );

	await admin.visitAdminPage( SCREEN + '&tab=unused' );
	await page.locator( '#cb-select-all-1' ).check();
	await page.locator( '#bulk-action-selector-top' ).selectOption( 'hold' );
	page.once( 'dialog', ( dialog ) => dialog.accept() );
	await page.locator( '#doaction' ).click();
	await expect( page.locator( '#perfum-notice' ) ).toContainText( '3 files held.' );

	const aged = Math.floor( Date.now() / 1000 ) - 31 * 86400;
	for ( const media of uploaded ) {
		wpCli( `post meta update ${ Number( media.id ) } _perfum_held ${ aged }` );
	}

	await admin.visitAdminPage( SCREEN + '&tab=held' );
	await page.locator( '#cb-select-all-1' ).check();
	await page.locator( '#bulk-action-selector-top' ).selectOption( 'delete' );
	await page.locator( '#doaction' ).click();

	const panel = page.getByRole( 'region', { name: 'Confirm permanent delete' } );
	await expect( panel ).toContainText( /Permanently delete 3 files \(.+\)\? Type 3 to confirm\./ );
	await expect( panel ).toContainText( 'This cannot be undone.' );
	const button = panel.getByRole( 'button', { name: 'Delete permanently' } );
	await panel.getByRole( 'spinbutton' ).fill( '2' );
	await expect( button ).toBeDisabled();
	await panel.getByRole( 'spinbutton' ).fill( '3' );
	await button.click();

	await expect( page.locator( '#perfum-notice' ) ).toContainText( 'Deleted 3 files' );
	const link = page.getByRole( 'link', { name: 'Download the list of deleted files (CSV)' } );
	const [ download ] = await Promise.all( [ page.waitForEvent( 'download' ), link.click() ] );
	const rows = readFileSync( ( await download.path() ) as string, 'utf8' ).trim().split( '\n' );
	expect( rows ).toHaveLength( 4 );

	await expect( page.locator( 'tbody tr' ) ).toHaveCount( 1 );
	await expect( page.locator( 'tbody tr' ) ).toContainText( 'No files in this tab.' );
	for ( const media of uploaded ) {
		const response = await page.request.get( media.source_url ?? media.guid?.rendered );
		expect( response.status() ).toBe( 404 );
	}
} );
