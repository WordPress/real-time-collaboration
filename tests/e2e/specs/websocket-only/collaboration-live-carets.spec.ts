/**
 * Internal dependencies
 */
import { test, expect } from '../../config/collaboration-fixtures';
import {
	caretCount,
	LIST_ITEM,
	openSharedDraft,
	ownCaretOffset,
	paragraphBlock,
	paragraphTexts,
	placeCaret,
	shownCaret,
	shownInTitle,
	shownRanges,
	TITLE,
} from '../../config/caret-utils';

const IMAGE =
	'<!-- wp:image -->\n<figure class="wp-block-image"><img alt=""/></figure>\n<!-- /wp:image -->';

const LIST = `<!-- wp:list -->\n<ul class="wp-block-list">${ [
	'First bullet',
	'Second bullet',
	'Third bullet',
]
	.map(
		( text ) =>
			`<!-- wp:list-item -->\n<li>${ text }</li>\n<!-- /wp:list-item -->`
	)
	.join( '\n' ) }</ul>\n<!-- /wp:list -->`;

const OUTLINED = /is-collaborator-selected/;

/*
 * Live carets over the socket (docs/transports.md): each person sees
 * where the others are in the text. The caret travels in a message the
 * daemon passes on and never stores, and the editor that receives it
 * moves it through the edits it holds.
 *
 * Runs against the real daemon, like the other specs of this folder.
 */
test.describe( 'Collaboration - live carets @engine-intent-log', () => {
	test( 'draws the other person’s caret at the letter they are at, and follows it', async ( {
		collaborationUtils,
		requestUtils,
		editor,
	} ) => {
		await openSharedDraft(
			requestUtils,
			collaborationUtils,
			'Live carets'
		);

		const { editor2, page2 } = collaborationUtils;

		// B clicks into the first paragraph, five letters in.
		await placeCaret( page2, editor2, 0, 5 );
		await expect
			.poll( () => shownCaret( editor ), { timeout: 10000 } )
			.toEqual( { paragraph: 0, offset: 5 } );

		// B moves with the arrow keys.
		await page2.keyboard.press( 'ArrowRight' );
		await page2.keyboard.press( 'ArrowRight' );
		await expect
			.poll( () => shownCaret( editor ) )
			.toEqual( { paragraph: 0, offset: 7 } );

		// B moves to the other paragraph.
		await placeCaret( page2, editor2, 1, 3 );
		await expect
			.poll( () => shownCaret( editor ) )
			.toEqual( { paragraph: 1, offset: 3 } );

		// A sees one caret, and B sees none: A has not clicked anywhere.
		expect( await caretCount( editor ) ).toBe( 1 );
		expect( await caretCount( editor2 ) ).toBe( 0 );
	} );

	test( 'keeps a caret behind the text its owner types, and still when the other person types in front of it', async ( {
		collaborationUtils,
		requestUtils,
		editor,
		page,
	} ) => {
		await openSharedDraft(
			requestUtils,
			collaborationUtils,
			'Live carets and typing'
		);

		const { editor2, page2 } = collaborationUtils;

		// B types in the middle of the first paragraph.
		await placeCaret( page2, editor2, 0, 5 );
		await page2.keyboard.type( ' big', { delay: 30 } );
		await expect
			.poll( () => paragraphTexts( page ) )
			.toEqual( [ 'Hello big world', 'Second paragraph' ] );
		await expect
			.poll( () => shownCaret( editor ) )
			.toEqual( { paragraph: 0, offset: 9 } );

		// A types at the start of the same paragraph. B's caret stays
		// between the same two letters on both screens.
		await placeCaret( page, editor, 0, 0 );
		await page.keyboard.type( 'Oh, ', { delay: 30 } );
		await expect
			.poll( () => paragraphTexts( page2 ) )
			.toEqual( [ 'Oh, Hello big world', 'Second paragraph' ] );
		await expect
			.poll( () => shownCaret( editor ) )
			.toEqual( { paragraph: 0, offset: 13 } );
		// A's caret, on B's screen, is behind what A typed.
		await expect
			.poll( () => shownCaret( editor2 ) )
			.toEqual( { paragraph: 0, offset: 4 } );

		// B types on, and the letters go where B's caret is.
		await page2.keyboard.type( 'ger', { delay: 30 } );
		await expect
			.poll( () => paragraphTexts( page ) )
			.toEqual( [ 'Oh, Hello bigger world', 'Second paragraph' ] );
		await expect
			.poll( () => shownCaret( editor ) )
			.toEqual( { paragraph: 0, offset: 16 } );
	} );

	test( 'colors the text the other person has selected', async ( {
		collaborationUtils,
		requestUtils,
		editor,
	} ) => {
		await openSharedDraft(
			requestUtils,
			collaborationUtils,
			'Live ranges'
		);

		const { editor2, page2 } = collaborationUtils;

		// B selects "world" from left to right.
		await placeCaret( page2, editor2, 0, 6 );
		for ( let step = 0; step < 5; step++ ) {
			await page2.keyboard.press( 'Shift+ArrowRight' );
		}

		await expect
			.poll( () => shownRanges( editor ), { timeout: 10000 } )
			.toEqual( [ { paragraph: 0, start: 6, end: 11 } ] );
		// The caret is at the end B moved.
		await expect
			.poll( () => shownCaret( editor ) )
			.toEqual( { paragraph: 0, offset: 11 } );

		// B selects "Hello" from right to left: the caret is in front.
		await placeCaret( page2, editor2, 0, 5 );
		for ( let step = 0; step < 5; step++ ) {
			await page2.keyboard.press( 'Shift+ArrowLeft' );
		}

		await expect
			.poll( () => shownRanges( editor ) )
			.toEqual( [ { paragraph: 0, start: 0, end: 5 } ] );
		await expect
			.poll( () => shownCaret( editor ) )
			.toEqual( { paragraph: 0, offset: 0 } );

		// B clicks somewhere: the color goes away.
		await placeCaret( page2, editor2, 1, 2 );
		await expect.poll( () => shownRanges( editor ) ).toEqual( [] );
	} );

	test( 'colors a range that spans two paragraphs', async ( {
		collaborationUtils,
		requestUtils,
		editor,
	} ) => {
		await openSharedDraft(
			requestUtils,
			collaborationUtils,
			'Live ranges across blocks'
		);

		const { editor2, page2 } = collaborationUtils;

		// B selects from "world" into the second paragraph.
		await placeCaret( page2, editor2, 0, 6 );
		await page2.keyboard.press( 'Shift+ArrowDown' );
		await expect
			.poll(
				() =>
					page2.evaluate(
						() =>
							( window as any ).wp.data
								.select( 'core/block-editor' )
								.getMultiSelectedBlockClientIds().length
					),
				{ timeout: 5000 }
			)
			.toBe( 2 );

		const end = await page2.evaluate(
			() =>
				( window as any ).wp.data
					.select( 'core/block-editor' )
					.getSelectionEnd().offset as number
		);

		await expect
			.poll( () => shownRanges( editor ), { timeout: 10000 } )
			.toEqual( [
				{ paragraph: 0, start: 6, end: 11 },
				{ paragraph: 1, start: 0, end },
			] );
	} );

	test( 'colors only the selected text of list items, and not the whole list', async ( {
		collaborationUtils,
		requestUtils,
		editor,
	} ) => {
		await openSharedDraft(
			requestUtils,
			collaborationUtils,
			'Live ranges in a list',
			LIST
		);

		const { editor2, page2 } = collaborationUtils;
		const items = editor2.canvas.locator( LIST_ITEM );
		const selectTo = async ( item: number ) => {
			await items.nth( 0 ).click();
			await page2.keyboard.press( 'Home' );
			for ( let step = 0; step < 6; step++ ) {
				await page2.keyboard.press( 'ArrowRight' );
			}
			for ( let step = 0; step < item; step++ ) {
				await page2.keyboard.press( 'Shift+ArrowDown' );
			}
			await expect
				.poll( () =>
					page2.evaluate(
						() =>
							( window as any ).wp.data
								.select( 'core/block-editor' )
								.getMultiSelectedBlockClientIds().length
					)
				)
				.toBe( item + 1 );

			return page2.evaluate(
				() =>
					( window as any ).wp.data
						.select( 'core/block-editor' )
						.getSelectionEnd().offset as number
			);
		};

		// B selects from the first item into the second.
		let end = await selectTo( 1 );
		await expect
			.poll( () => shownRanges( editor, LIST_ITEM ), { timeout: 10000 } )
			.toEqual( [
				{ paragraph: 0, start: 6, end: 12 },
				{ paragraph: 1, start: 0, end },
			] );

		// And into the third: the one between is colored as a whole.
		end = await selectTo( 2 );
		await expect
			.poll( () => shownRanges( editor, LIST_ITEM ), { timeout: 10000 } )
			.toEqual( [
				{ paragraph: 0, start: 6, end: 12 },
				{ paragraph: 1, start: 0, end: 13 },
				{ paragraph: 2, start: 0, end },
			] );
	} );

	test( 'draws the other person’s caret and selected text in the title', async ( {
		collaborationUtils,
		requestUtils,
		editor,
		page,
	} ) => {
		await openSharedDraft( requestUtils, collaborationUtils, 'Our title' );

		const { editor2, page2 } = collaborationUtils;

		await editor2.canvas.locator( TITLE ).click();
		await page2.keyboard.press( 'Home' );
		for ( let step = 0; step < 3; step++ ) {
			await page2.keyboard.press( 'ArrowRight' );
		}
		await expect
			.poll( () => shownInTitle( editor ), { timeout: 10000 } )
			.toEqual( { before: 'Our', selected: '' } );

		// The caret follows what its owner types.
		await page2.keyboard.type( ' new', { delay: 30 } );
		await expect( editor.canvas.locator( TITLE ) ).toHaveText(
			'Our new title'
		);
		await expect
			.poll( () => shownInTitle( editor ) )
			.toEqual( { before: 'Our new', selected: '' } );

		// Selected backward, so the caret is at the first end.
		for ( let step = 0; step < 3; step++ ) {
			await page2.keyboard.press( 'Shift+ArrowLeft' );
		}
		await expect
			.poll( () => shownInTitle( editor ) )
			.toEqual( { before: 'Our ', selected: 'new' } );

		// Nothing that was drawn got into the post.
		expect( await paragraphTexts( page ) ).toEqual( [
			'Hello world',
			'Second paragraph',
		] );

		// B goes into the text: the caret moves there from the title.
		await placeCaret( page2, editor2, 0, 5 );
		await expect
			.poll( () => shownCaret( editor ) )
			.toEqual( { paragraph: 0, offset: 5 } );
		expect( await shownInTitle( editor ) ).toEqual( {
			before: null,
			selected: '',
		} );
	} );

	test( 'outlines a block the other person has selected as a whole', async ( {
		collaborationUtils,
		requestUtils,
		editor,
	} ) => {
		await openSharedDraft(
			requestUtils,
			collaborationUtils,
			'Live block selection',
			[ paragraphBlock( 'Hello world' ), IMAGE ].join( '\n\n' )
		);

		const { editor2 } = collaborationUtils;
		const imageOnA = editor.canvas.locator( '[data-type="core/image"]' );
		const paragraphOnA = editor.canvas.locator(
			'[data-type="core/paragraph"]'
		);

		// B selects the image, which has no text to put a caret in.
		await editor2.selectBlocks(
			editor2.canvas.locator( '[data-type="core/image"]' )
		);
		await expect( imageOnA ).toHaveClass( OUTLINED, { timeout: 10000 } );
		await expect( paragraphOnA ).not.toHaveClass( OUTLINED );
		// B's avatar sits on the block, and no caret is drawn.
		await expect(
			editor.canvas
				.locator( '.collaborators-overlay-full' )
				.first()
				.locator( '.collaborators-overlay-block-label' )
		).toHaveCount( 1 );
		expect( await caretCount( editor ) ).toBe( 0 );

		// B selects the paragraph. The editor puts a caret into a text
		// block, so the outline goes away and a caret is drawn.
		await editor2.selectBlocks(
			editor2.canvas.locator( '[data-type="core/paragraph"]' )
		);
		await expect( imageOnA ).not.toHaveClass( OUTLINED, {
			timeout: 10000,
		} );
		await expect.poll( () => caretCount( editor ) ).toBe( 1 );
		await expect( paragraphOnA ).not.toHaveClass( OUTLINED );
	} );

	test( 'outlines the block a caret is in when the person asked for outlines', async ( {
		collaborationUtils,
		requestUtils,
		editor,
		page,
	} ) => {
		await openSharedDraft(
			requestUtils,
			collaborationUtils,
			'Live carets with outlines'
		);

		const { editor2, page2 } = collaborationUtils;
		const setOutlines = ( on: boolean ) =>
			page.evaluate(
				( value ) =>
					( window as any ).wp.data
						.dispatch( 'core/preferences' )
						.set(
							'core',
							'showCollaborationBlockHighlight',
							value
						),
				on
			);
		const paragraphsOnA = editor.canvas.locator(
			'[data-type="core/paragraph"]'
		);

		try {
			await setOutlines( true );
			await placeCaret( page2, editor2, 1, 3 );

			await expect( paragraphsOnA.nth( 1 ) ).toHaveClass( OUTLINED, {
				timeout: 10000,
			} );
			await expect( paragraphsOnA.nth( 0 ) ).not.toHaveClass( OUTLINED );
			// The caret is still drawn, at the right letter.
			await expect
				.poll( () => shownCaret( editor ) )
				.toEqual( { paragraph: 1, offset: 3 } );
		} finally {
			await setOutlines( false );
		}
	} );

	test( 'shows a caret to a person who opens the post later, and removes it when its owner leaves', async ( {
		collaborationUtils,
		requestUtils,
		editor,
		page,
	} ) => {
		await openSharedDraft(
			requestUtils,
			collaborationUtils,
			'Live carets for a late joiner'
		);

		const { editor2, page2 } = collaborationUtils;

		// Both have a caret. A's stays where it is from here on.
		await placeCaret( page, editor, 1, 6 );
		await placeCaret( page2, editor2, 0, 5 );
		await expect
			.poll( () => shownCaret( editor2 ), { timeout: 10000 } )
			.toEqual( { paragraph: 1, offset: 6 } );
		await expect
			.poll( () => shownCaret( editor ) )
			.toEqual( { paragraph: 0, offset: 5 } );

		// B loads the page again: a new tab as far as the room knows.
		// Nothing stored A's caret, so A's tab sends it again.
		await page2.reload();
		await collaborationUtils.waitForCollaborationReady( page2 );
		await expect
			.poll( () => shownCaret( editor2 ), { timeout: 20000 } )
			.toEqual( { paragraph: 1, offset: 6 } );
		// The tab B had is gone, and so is its caret.
		await expect
			.poll( () => caretCount( editor ), { timeout: 20000 } )
			.toBe( 0 );

		// B clicks, then leaves the editor.
		await placeCaret( page2, editor2, 0, 2 );
		await expect
			.poll( () => shownCaret( editor ) )
			.toEqual( { paragraph: 0, offset: 2 } );
		await page2.goto( '/wp-admin/' );
		await expect
			.poll( () => caretCount( editor ), { timeout: 20000 } )
			.toBe( 0 );
	} );

	/*
	 * With "Show template" on, the post's blocks on screen are copies
	 * with editor ids of their own, so the caret's block is found by
	 * where it sits in the post.
	 */
	test( 'draws a caret in a post that is shown inside its template', async ( {
		collaborationUtils,
		requestUtils,
		editor,
		page,
	} ) => {
		// The suite's theme has no templates. This one does.
		await requestUtils.activateTheme( 'emptytheme' );

		try {
			await openSharedDraft(
				requestUtils,
				collaborationUtils,
				'Live carets in a template'
			);

			const { editor2, page2 } = collaborationUtils;

			await page.evaluate( () =>
				( window as any ).wp.data
					.dispatch( 'core/editor' )
					.setRenderingMode( 'template-locked' )
			);
			await expect(
				editor.canvas.locator( '[data-type="core/post-content"]' )
			).toBeVisible( { timeout: 15000 } );

			await placeCaret( page2, editor2, 1, 3 );
			await expect
				.poll( () => shownCaret( editor ), { timeout: 15000 } )
				.toEqual( { paragraph: 1, offset: 3 } );

			await page2.keyboard.type( 'ZZ', { delay: 30 } );
			await expect
				.poll( () => shownCaret( editor ), { timeout: 15000 } )
				.toEqual( { paragraph: 1, offset: 5 } );
		} finally {
			await requestUtils.activateTheme( 'twentytwentyone' );
		}
	} );

	test( 'keeps the next letter where the person clicked when the other person types in the block they left', async ( {
		collaborationUtils,
		requestUtils,
		editor,
		page,
	} ) => {
		await openSharedDraft(
			requestUtils,
			collaborationUtils,
			'Own caret in another block'
		);

		const { editor2, page2 } = collaborationUtils;

		// A types in the first paragraph, then moves to the second.
		await placeCaret( page, editor, 0, 5 );
		await page.keyboard.type( '!' );
		await placeCaret( page, editor, 1, 0 );

		// B types in the paragraph A left.
		await placeCaret( page2, editor2, 0, 0 );
		await page2.keyboard.type( 'Oh, ', { delay: 30 } );
		await expect
			.poll( () => paragraphTexts( page ), { timeout: 10000 } )
			.toEqual( [ 'Oh, Hello! world', 'Second paragraph' ] );

		await page.keyboard.type( '*' );

		const expected = [ 'Oh, Hello! world', '*Second paragraph' ];

		await expect.poll( () => paragraphTexts( page ) ).toEqual( expected );
		await expect.poll( () => paragraphTexts( page2 ) ).toEqual( expected );
	} );

	test( 'takes the caret away when its owner goes to the title, and leaves the title’s text in the title', async ( {
		collaborationUtils,
		requestUtils,
		editor,
		page,
	} ) => {
		await openSharedDraft( requestUtils, collaborationUtils, 'Title' );

		const { editor2, page2 } = collaborationUtils;

		await placeCaret( page2, editor2, 0, 5 );
		await expect
			.poll( () => shownCaret( editor ), { timeout: 10000 } )
			.toEqual( { paragraph: 0, offset: 5 } );

		await editor2.canvas.locator( '.editor-post-title' ).click();
		await expect.poll( () => caretCount( editor ) ).toBe( 0 );

		// A's edit is written into B's editor while B is in the title.
		await placeCaret( page, editor, 0, 0 );
		await page.keyboard.type( 'Oh, ', { delay: 30 } );
		await expect
			.poll( () => paragraphTexts( page2 ), { timeout: 10000 } )
			.toEqual( [ 'Oh, Hello world', 'Second paragraph' ] );

		await page2.keyboard.press( 'End' );
		await page2.keyboard.type( ' more' );
		await expect(
			editor2.canvas.locator( '.editor-post-title' )
		).toHaveText( 'Title more' );
		expect( await paragraphTexts( page2 ) ).toEqual( [
			'Oh, Hello world',
			'Second paragraph',
		] );
	} );

	test( 'sends no caret over the socket when the site shows block presence instead', async ( {
		collaborationUtils,
		requestUtils,
		editor,
		page,
	} ) => {
		const setInterval = ( seconds: number ) =>
			requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: { wp_rtc_awareness_interval: seconds },
			} );
		const frames: string[] = [];

		page.on( 'websocket', ( socket ) =>
			socket.on( 'framesent', ( { payload } ) =>
				frames.push( String( payload ) )
			)
		);
		await setInterval( 1 );

		try {
			await openSharedDraft(
				requestUtils,
				collaborationUtils,
				'Block presence on the socket'
			);

			const { editor2 } = collaborationUtils;

			await placeCaret( page, editor, 0, 5 );
			await page.keyboard.type( '!' );
			await expect(
				editor2.canvas.locator( '[data-type="core/paragraph"]' ).first()
			).toHaveClass( /wp-rtc-presence/, { timeout: 15000 } );

			expect( await caretCount( editor2 ) ).toBe( 0 );
			// The socket did carry something, so the check is not empty.
			expect( frames.length ).toBeGreaterThan( 0 );
			expect(
				frames.filter( ( frame ) => frame.includes( '"caret"' ) )
			).toEqual( [] );
		} finally {
			await setInterval( 0 );
		}
	} );

	/*
	 * A caret a person put somewhere without typing (a click, an arrow
	 * key) must hold when someone else's edit is written into their
	 * editor. core-data hands such a selection to the provider as a
	 * change with no edit in it, and the provider keeps it to put the
	 * caret back.
	 */
	for ( const how of [ 'a click', 'the arrow keys' ] ) {
		test( `keeps a caret placed with ${ how } where it is in the text when the other person edits in front of it`, async ( {
			collaborationUtils,
			requestUtils,
			editor,
			page,
		} ) => {
			await openSharedDraft(
				requestUtils,
				collaborationUtils,
				`Own caret, ${ how }`
			);

			const { editor2, page2 } = collaborationUtils;
			const firstOnA = editor.canvas
				.locator( '[data-type="core/paragraph"]' )
				.first();

			// A puts the caret into the first paragraph and types nothing.
			await firstOnA.click();

			if ( 'the arrow keys' === how ) {
				await page.keyboard.press( 'Home' );
				await page.keyboard.press( 'ArrowRight' );
				await page.keyboard.press( 'ArrowRight' );
				await page.keyboard.press( 'ArrowRight' );
			}

			await expect.poll( () => ownCaretOffset( page ) ).not.toBeNull();

			const before = Number( await ownCaretOffset( page ) );

			// B types at the start of the same paragraph.
			await placeCaret( page2, editor2, 0, 0 );
			await page2.keyboard.type( 'Well. ', { delay: 30 } );
			await expect
				.poll( () => paragraphTexts( page ), { timeout: 10000 } )
				.toEqual( [ 'Well. Hello world', 'Second paragraph' ] );

			// A's caret is between the same two letters as before.
			await expect
				.poll( () => ownCaretOffset( page ) )
				.toBe( before + 6 );

			// And the next letter A types goes there.
			await page.keyboard.type( '*' );

			const expected =
				'Well. ' +
				'Hello world'.slice( 0, before ) +
				'*' +
				'Hello world'.slice( before );

			await expect
				.poll( () => paragraphTexts( page2 ), { timeout: 10000 } )
				.toEqual( [ expected, 'Second paragraph' ] );
			await expect
				.poll( () => paragraphTexts( page ) )
				.toEqual( [ expected, 'Second paragraph' ] );
		} );
	}
} );
