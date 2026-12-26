import { test, expect } from '@wordpress/e2e-test-utils-playwright';

import { makeImage } from './utils/image';

const SCREEN = 'upload.php?page=performant-unused-media';

// The screen's main flow (SPEC §12 F7): scan 3 uploaded images and see the list, largest first.
test( 'scans and lists the media, largest first', async ( { admin, page, requestUtils } ) => {
	await requestUtils.deleteAllMedia();
	for ( const [ i, size ] of [ 20, 60, 40 ].entries() ) {
		await requestUtils.uploadMedia( await makeImage( `unused-${ i }.png`, size ) );
	}

	await admin.visitAdminPage( SCREEN );
	// On a fresh site this is the empty state; a rerun on the same site starts from the last scan instead.
	const fresh = await page.getByText( 'No scan yet' ).isVisible();
	if ( fresh ) {
		await expect( page.getByRole( 'button', { name: 'Scan', exact: true } ) ).toBeVisible();
	}
	// The script reloads the page once the scan has started; wait for that, then for the scan to finish.
	await Promise.all( [ page.waitForEvent( 'load' ), page.getByRole( 'button', { name: /^Scan( again)?$/ } ).click() ] );
	await expect( page.locator( '#perfum-screen[data-polling="0"] .subsubsub' ) ).toBeVisible( { timeout: 60_000 } );
	await expect( page.locator( '.subsubsub a', { hasText: 'All' } ) ).toContainText( '(3)' );

	const sizes = await page.locator( 'td.column-size' ).allTextContents();
	expect( sizes ).toHaveLength( 3 );
	const bytes = sizes.map( ( s ) => parseFloat( s ) * ( /KB/.test( s ) ? 1024 : 1 ) );
	expect( bytes ).toEqual( [ ...bytes ].sort( ( a, b ) => b - a ) );
} );
