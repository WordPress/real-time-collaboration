/**
 * External dependencies
 */
import type { Page } from '@playwright/test';

/**
 * Internal dependencies
 */
import { test, expect } from '../../config/collaboration-fixtures';
import {
	caretCount,
	paragraphBlock,
	paragraphTexts,
	placeCaret,
	shownCaret,
} from '../../config/caret-utils';

/*
 * Live carets on polling (docs/transports.md). The server never stores a
 * caret, so on polling it travels over the link the two browsers open to
 * each other (the advisory channel), with the rest of the presence that
 * link carries. The edits themselves still go through the server.
 */

/**
 * Waits until the page has an open link to another tab of the post.
 *
 * @param page    The page.
 * @param timeout How long to wait.
 */
async function waitForOpenPeer( page: Page, timeout: number ): Promise< void > {
	await page.waitForFunction(
		() => {
			const api = (
				window as Window & {
					wpSync?: {
						advisory: () => {
							peers: Array< {
								clientId: number | null;
								open: boolean;
							} >;
						};
					};
				}
			 ).wpSync;

			return !! api
				?.advisory()
				.peers.some( ( peer ) => peer.open && null !== peer.clientId );
		},
		undefined,
		{ timeout }
	);
}

/**
 * Collects the bodies of the sync requests a page makes.
 *
 * @param page The page.
 * @return The bodies so far.
 */
function collectSyncRequests( page: Page ): string[] {
	const bodies: string[] = [];

	page.on( 'request', ( request ) => {
		if ( request.url().includes( 'wp-rtc' ) ) {
			bodies.push( request.postData() ?? '' );
		}
	} );

	return bodies;
}

test.describe( 'Collaboration - live carets on polling @engine-intent-log', () => {
	test.afterEach( async ( { collaborationUtils } ) => {
		await collaborationUtils.teardown();
	} );

	test( 'draws the other person’s caret over the browser link, and sends none to the server', async ( {
		collaborationUtils,
		requestUtils,
		editor,
		page,
	} ) => {
		test.setTimeout( 120_000 );

		const post = await requestUtils.createPost( {
			title: 'Live carets on polling',
			content: [ 'Hello world', 'Second paragraph' ]
				.map( paragraphBlock )
				.join( '\n\n' ),
			status: 'draft',
			date_gmt: new Date().toISOString(),
		} );
		const sentByA = collectSyncRequests( page );

		await collaborationUtils.openCollaborativeSession( post.id );

		const { editor2, page2 } = collaborationUtils;
		const sentByB = collectSyncRequests( page2 );

		await waitForOpenPeer( page, 60000 );
		await waitForOpenPeer( page2, 60000 );

		// B clicks into the text, and A sees where.
		await placeCaret( page2, editor2, 0, 5 );
		await expect
			.poll( () => shownCaret( editor ), { timeout: 15000 } )
			.toEqual( { paragraph: 0, offset: 5 } );

		// B types. The caret stays behind B's text on A's screen once the
		// text has arrived.
		await page2.keyboard.type( ' big', { delay: 30 } );
		await expect
			.poll( () => paragraphTexts( page ), { timeout: 15000 } )
			.toEqual( [ 'Hello big world', 'Second paragraph' ] );
		await expect
			.poll( () => shownCaret( editor ), { timeout: 15000 } )
			.toEqual( { paragraph: 0, offset: 9 } );

		// A types in front of it. B's caret stays between the same letters.
		await placeCaret( page, editor, 0, 0 );
		await page.keyboard.type( 'Oh, ', { delay: 30 } );
		await expect
			.poll( () => paragraphTexts( page2 ), { timeout: 15000 } )
			.toEqual( [ 'Oh, Hello big world', 'Second paragraph' ] );
		await expect
			.poll( () => shownCaret( editor ), { timeout: 15000 } )
			.toEqual( { paragraph: 0, offset: 13 } );
		await expect
			.poll( () => shownCaret( editor2 ), { timeout: 15000 } )
			.toEqual( { paragraph: 0, offset: 4 } );

		// B moves to the other paragraph without typing.
		await placeCaret( page2, editor2, 1, 3 );
		await expect
			.poll( () => shownCaret( editor ), { timeout: 15000 } )
			.toEqual( { paragraph: 1, offset: 3 } );
		expect( await caretCount( editor ) ).toBe( 1 );

		// No request to the server carried a caret.
		for ( const body of [ ...sentByA, ...sentByB ] ) {
			expect( body ).not.toContain( 'editorState' );
			expect( body ).not.toContain( 'cursorPosition' );
		}
	} );
} );
