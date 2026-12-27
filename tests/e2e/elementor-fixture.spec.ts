import { test, expect } from '@wordpress/e2e-test-utils-playwright';

import { makeImage } from './utils/image';
import { testsCli } from './utils/debug-log';

const SCREEN = 'upload.php?page=performant-unused-media';

// SPEC §11/§12: files used in real Elementor data are "Used" (reached by the generic post meta scan),
// and the screen does not call Elementor an untested builder. Needs the real plugin from wordpress.org.
test.describe( 'Elementor fixture', () => {
	test.describe.configure( { mode: 'serial' } );

	const stamp = Date.now();
	const pageTitle = `Elementor fixture page ${ stamp }`;
	let pageId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		// The dev stack has no internet: bin/dev's wporg_plugin tool puts Elementor in first, and then this is a no-op.
		testsCli( 'wp plugin is-installed elementor || wp plugin install elementor; wp plugin activate elementor; wp transient delete elementor_activation_redirect; wp option delete elementor_onboarded' );
		await requestUtils.deleteAllMedia();

		const media = [] as { id: number; url: string }[];
		for ( const [ i, side ] of [ 30, 50, 70 ].entries() ) {
			const m = await requestUtils.uploadMedia( await makeImage( `elementor-${ stamp }-${ i + 1 }.png`, side ) );
			media.push( { id: m.id, url: m.source_url } );
		}
		// Image 2 appears by URL only, as a -300x200 size, the way a section background is stored.
		const sized = media[ 1 ].url.replace( /\.png$/, '-300x200.png' );
		const data = [
			{
				id: 'a1b2c3d4',
				elType: 'section',
				settings: { background_background: 'classic', background_image: { url: sized, id: '' } },
				elements: [
					{
						id: 'e5f6a7b8',
						elType: 'column',
						settings: { _column_size: 100 },
						elements: [
							{
								id: 'c9d0e1f2',
								elType: 'widget',
								widgetType: 'image',
								settings: { image: { id: media[ 0 ].id, url: media[ 0 ].url } },
								elements: [],
							},
						],
					},
				],
			},
		];

		const page = await requestUtils.createPage( { title: pageTitle, content: '', status: 'publish' } );
		pageId = page.id;
		// Elementor stores the data as a JSON string; update_post_meta unslashes, hence wp_slash. Base64 keeps the shell out of it.
		const b64 = Buffer.from( JSON.stringify( data ) ).toString( 'base64' );
		testsCli(
			`wp eval 'update_post_meta( ${ pageId }, "_elementor_edit_mode", "builder" ); update_post_meta( ${ pageId }, "_elementor_data", wp_slash( base64_decode( "${ b64 }" ) ) );'`
		);
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( pageId ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/pages/${ pageId }`, params: { force: true } } );
		}
		await requestUtils.deleteAllMedia();
		testsCli( 'wp plugin deactivate elementor; wp plugin delete elementor' );
	} );

	test( 'images in Elementor data are Used, an unreferenced one is Unused', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await Promise.all( [ page.waitForEvent( 'load', { timeout: 60_000 } ), page.getByRole( 'button', { name: /^Scan( again)?$/ } ).click() ] );
		await expect( page.locator( '#perfum-screen[data-polling="0"] .subsubsub' ) ).toBeVisible( { timeout: 60_000 } );

		const tab = ( name: string ) => page.locator( '.subsubsub a' ).filter( { hasText: new RegExp( `^${ name }\\s*\\(` ) } );
		await expect( tab( 'Used' ) ).toContainText( '(2)' );
		await expect( tab( 'Unused' ) ).toContainText( '(1)' );
		await expect( tab( "Can't tell" ) ).toContainText( '(0)' );
		await expect( page.getByText( /untested page builder/i ) ).toHaveCount( 0 );

		const row = ( n: number ) => page.locator( 'tbody tr', { hasText: `elementor-${ stamp }-${ n }` } );
		for ( const n of [ 1, 2 ] ) {
			await expect( row( n ).locator( 'td.column-state' ) ).toContainText( 'Used' );
			await expect( row( n ).locator( 'td.column-where' ) ).toContainText( pageTitle );
		}
		await expect( row( 3 ).locator( 'td.column-state' ) ).toContainText( 'Unused' );
	} );
} );
