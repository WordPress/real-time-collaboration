/**
 * Internal dependencies
 */
import { test, expect } from '../../config/collaboration-fixtures';
import { paragraphTexts } from '../../config/caret-utils';

/*
 * A transport that another plugin adds (docs/transports.md). The fixture
 * plugin (tests/e2e/plugins/outside-transport.php) uses only the hooks
 * this plugin offers: it registers the transport `outside` on the server
 * and in the browser, and selects it. Its browser half hands each room to
 * polling, so the rooms sync without a route or a stream of its own.
 */

const PLUGIN = 'rtc-test-plugin-outside-transport';
const ENTRY = 'transport:outside';

test.describe( 'Collaboration - a transport from another plugin @engine-intent-log', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( PLUGIN );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.deactivatePlugin( PLUGIN );
	} );

	test.afterEach( async ( { collaborationUtils } ) => {
		await collaborationUtils.teardown();
	} );

	test( 'gets every room of two editors, who sync through it', async ( {
		collaborationUtils,
		requestUtils,
		editor,
		page,
	} ) => {
		test.setTimeout( 120_000 );

		const post = await requestUtils.createPost( {
			title: 'A transport from another plugin',
			status: 'draft',
			content: '<!-- wp:paragraph --><p>One</p><!-- /wp:paragraph -->',
			date_gmt: new Date().toISOString(),
		} );

		await collaborationUtils.openCollaborativeSession( post.id );

		const { editor2, page2 } = collaborationUtils;

		// The server announced the transport first, with its connection
		// details, and the browser gave it the post's room.
		for ( const tab of [ page, page2 ] ) {
			const seen = await tab.evaluate( () => {
				const {
					_wpCollaborationSync: announced,
					_wpCollaborationTransportConfig: config,
					wpRtcFixtureOutsideTransport: fixture,
				} = window as Window & {
					_wpCollaborationSync?: { transports: string[] };
					_wpCollaborationTransportConfig?: Record< string, unknown >;
					wpRtcFixtureOutsideTransport?: { rooms: string[] };
				};

				return {
					transports: announced?.transports,
					config: config?.outside,
					rooms: fixture?.rooms,
				};
			} );

			expect( seen.transports?.[ 0 ] ).toBe( 'outside' );
			expect( seen.config ).toEqual( {
				from: 'the outside transport fixture',
			} );
			expect( seen.rooms ).toContain( `postType/post:${ post.id }` );
		}

		await editor.canvas
			.locator( '[data-type="core/paragraph"]' )
			.first()
			.click();
		await page.keyboard.press( 'End' );
		await page.keyboard.type( ' two' );
		await expect
			.poll( () => paragraphTexts( page2 ) )
			.toEqual( [ 'One two' ] );

		await editor2.canvas
			.locator( '[data-type="core/paragraph"]' )
			.first()
			.click();
		await page2.keyboard.press( 'End' );
		await page2.keyboard.type( ' three' );
		await expect
			.poll( () => paragraphTexts( page ) )
			.toEqual( [ 'One two three' ] );
	} );

	test( 'has an entry on the settings screen, which a save keeps', async ( {
		admin,
		page,
	} ) => {
		const radio = ( value: string ) =>
			page.locator( `input[name="wp_rtc_delivery"][value="${ value }"]` );
		const save = async () => {
			await page.getByRole( 'button', { name: 'Save Changes' } ).click();
			await page.waitForURL( /settings-updated=true/ );
		};

		await admin.visitAdminPage( 'options-general.php', 'page=wp-rtc' );
		await expect(
			page.getByText( 'Outside transport (fixture)' )
		).toBeVisible();

		const before = await page
			.locator( 'input[name="wp_rtc_delivery"]:checked' )
			.inputValue();
		expect( before ).not.toBe( ENTRY );

		try {
			await radio( ENTRY ).check();
			await save();
			await expect( radio( ENTRY ) ).toBeChecked();

			// A second save posts the checked entry back. Before the
			// entry existed, this save stored polling.
			await save();
			await expect( radio( ENTRY ) ).toBeChecked();
		} finally {
			await admin.visitAdminPage( 'options-general.php', 'page=wp-rtc' );
			await radio( before ).check();
			await save();
		}
	} );
} );
