import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { makeImage } from './utils/image';

const SCREEN = 'upload.php?page=performant-unused-media';

// The hold main flow (SPEC §12 F4, F5): hold two unused files, see them on Held, load one, restore one.
test( 'holds unused files and restores one', async ( { admin, page, requestUtils } ) => {
	await requestUtils.deleteAllMedia();
	const uploaded = [];
	for ( const i of [ 0, 1, 2 ] ) {
		uploaded.push( await requestUtils.uploadMedia( await makeImage( `hold-${ i }.png`, 30 + i * 10 ) ) );
	}

	await admin.visitAdminPage( SCREEN );
	await Promise.all( [ page.waitForEvent( 'load' ), page.getByRole( 'button', { name: /^Scan( again)?$/ } ).click() ] );
	await expect( page.locator( '#perfum-screen[data-polling="0"] .subsubsub' ) ).toBeVisible( { timeout: 60_000 } );

	await admin.visitAdminPage( SCREEN + '&tab=unused' );
	const boxes = page.locator( 'tbody input[name="ids[]"]' );
	await expect( boxes ).toHaveCount( 3 );
	await boxes.nth( 0 ).check();
	await boxes.nth( 1 ).check();
	await page.locator( '#bulk-action-selector-top' ).selectOption( 'hold' );
	page.once( 'dialog', ( dialog ) => {
		expect( dialog.message() ).toMatch( /^Hold 2 files \(.+\)\?/ );
		dialog.accept();
	} );
	await page.locator( '#doaction' ).click();
	await expect( page.locator( '#perfum-notice' ) ).toContainText( '2 files held.' );

	await admin.visitAdminPage( SCREEN + '&tab=held' );
	await expect( page.locator( '.subsubsub a', { hasText: 'Held' } ) ).toContainText( '(2)' );
	await expect( page.locator( 'tbody tr' ) ).toHaveCount( 2 );

	// A held file keeps loading.
	const url = uploaded[ 0 ].source_url ?? uploaded[ 0 ].guid?.rendered;
	const response = await page.request.get( url );
	expect( response.status() ).toBe( 200 );

	await page.locator( 'tbody tr' ).first().hover();
	await page.locator( '[data-perfum-restore]' ).first().click();
	await expect( page.locator( '#perfum-notice' ) ).toContainText( '1 files restored.' );
	await expect( page.locator( 'tbody tr' ) ).toHaveCount( 1 );
} );
