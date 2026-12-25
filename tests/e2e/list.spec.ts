import { test, expect } from '@wordpress/e2e-test-utils-playwright';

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

async function makeImage( name: string, side: number ): Promise< string > {
	const { writeFileSync, mkdtempSync } = await import( 'fs' );
	const { tmpdir } = await import( 'os' );
	const { join } = await import( 'path' );
	const { deflateSync } = await import( 'zlib' );
	// A noisy RGB PNG of side x side pixels, so sizes differ clearly.
	const raw = Buffer.alloc( side * ( side * 3 + 1 ) );
	for ( let i = 0; i < raw.length; i++ ) {
		raw[ i ] = i % ( side * 3 + 1 ) === 0 ? 0 : Math.floor( Math.random() * 256 );
	}
	const crcTable = Array.from( { length: 256 }, ( _, n ) => {
		let c = n;
		for ( let k = 0; k < 8; k++ ) c = c & 1 ? 0xedb88320 ^ ( c >>> 1 ) : c >>> 1;
		return c >>> 0;
	} );
	const crc = ( b: Buffer ) => {
		let c = 0xffffffff;
		for ( const x of b ) c = crcTable[ ( c ^ x ) & 255 ] ^ ( c >>> 8 );
		return ( c ^ 0xffffffff ) >>> 0;
	};
	const chunk = ( type: string, data: Buffer ) => {
		const len = Buffer.alloc( 4 );
		len.writeUInt32BE( data.length );
		const body = Buffer.concat( [ Buffer.from( type ), data ] );
		const sum = Buffer.alloc( 4 );
		sum.writeUInt32BE( crc( body ) );
		return Buffer.concat( [ len, body, sum ] );
	};
	const ihdr = Buffer.alloc( 13 );
	ihdr.writeUInt32BE( side, 0 );
	ihdr.writeUInt32BE( side, 4 );
	ihdr[ 8 ] = 8;
	ihdr[ 9 ] = 2;
	const png = Buffer.concat( [
		Buffer.from( [ 137, 80, 78, 71, 13, 10, 26, 10 ] ),
		chunk( 'IHDR', ihdr ),
		chunk( 'IDAT', deflateSync( raw ) ),
		chunk( 'IEND', Buffer.alloc( 0 ) ),
	] );
	const file = join( mkdtempSync( join( tmpdir(), 'perfum-' ) ), name );
	writeFileSync( file, png );
	return file;
}
