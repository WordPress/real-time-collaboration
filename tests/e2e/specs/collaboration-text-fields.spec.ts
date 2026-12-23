/**
 * External dependencies
 */
import type { Locator, Page } from '@playwright/test';

/**
 * Internal dependencies
 */
import { test, expect } from '../config/collaboration-fixtures';
import { TITLE } from '../config/caret-utils';

/** The fixture that adds text fields to the sidebar. */
const SIDEBAR_FIELDS_PLUGIN = 'rtc-test-plugin-sidebar-text-fields';

const BODY = '<!-- wp:paragraph -->\n<p>Body</p>\n<!-- /wp:paragraph -->';

/** The fixture's fields in the post's own settings panel. */
const SUBTITLE = '.rtc-fixture-subtitle-panel input';
const SUMMARY = '.rtc-fixture-summary-panel textarea';
const NOTE = '.rtc-fixture-note-panel input';

/** The labels of those fields. */
const SUBTITLE_LABEL = '.rtc-fixture-subtitle-panel label';
const SUMMARY_LABEL = '.rtc-fixture-summary-panel label';
const TAGLINE_LABEL = '.rtc-fixture-tagline-panel label';
const NOTE_LABEL = '.rtc-fixture-note-panel label';

/** A field that merges. The fixture marks the box around it. */
const TAGLINE = '.rtc-fixture-tagline-panel input';
const TAGLINE_BOX = '[data-wp-rtc-field="meta.rtc_fixture_tagline"]';

const SET_ASIDE = '.wp-rtc-review-panel__item';

/**
 * The editor's own excerpt box. This Gutenberg draws it from a list of
 * the post's fields, so it has no class of its own.
 */
const EXCERPT_BOX = 'textarea[placeholder="(no excerpt)"]';

/** The row of a field in the editor's settings panel, and its label. */
const SETTINGS_ROW = '.dataforms-layouts-panel__field-dropdown-anchor';
const SETTINGS_ROW_LABEL = '.dataforms-layouts-panel__field-label';

/** The avatars of the people who are in a field of the sidebar. */
const FIELD_AVATARS = '.wp-rtc-area-avatars';

/** A caret drawn outside the blocks. Only rich text shows one. */
const AREA_CARET = '.wp-rtc-area-caret';

/**
 * Holds back everything a page sends to the server, so that what its
 * person does next is done without seeing the other person's change.
 *
 * @param page The page.
 * @return Lets the requests go.
 */
async function holdRequests( page: Page ): Promise< () => Promise< void > > {
	let release!: () => void;
	const held = new Promise< void >( ( resolve ) => {
		release = resolve;
	} );
	const pattern = /wp-rtc|autosaves/;
	const handler = async ( route: { continue: () => Promise< void > } ) => {
		await held;

		try {
			await route.continue();
		} catch {
			// Taking the handler away lets a request it still holds go.
			// This call can come after that, and Playwright then refuses
			// it ("Route is already handled!"). The request is on its way
			// either way.
		}
	};

	await page.route( pattern, handler );

	return async () => {
		release();
		await page.unroute( pattern, handler );
	};
}

/**
 * Reads a field of the post as the editor holds it.
 *
 * @param page  The page.
 * @param field The field, or `meta.<key>`.
 * @return The value.
 */
async function editedField( page: Page, field: string ): Promise< unknown > {
	return page.evaluate( ( name ) => {
		const editor = ( window as any ).wp.data.select( 'core/editor' );

		if ( name.startsWith( 'meta.' ) ) {
			return editor.getEditedPostAttribute( 'meta' )?.[ name.slice( 5 ) ];
		}

		return editor.getEditedPostAttribute( name );
	}, field );
}

/**
 * Opens the fixture's panel in the post settings.
 *
 * @param page The page.
 */
async function openFixturePanel( page: Page ): Promise< void > {
	const subtitle = page.locator( SUBTITLE );

	if ( ! ( await subtitle.isVisible() ) ) {
		await page
			.locator( '.rtc-fixture-panel' )
			.getByRole( 'button', { name: 'RTC text fields' } )
			.click();
	}

	await expect( subtitle ).toBeVisible();
}

/**
 * Puts the caret into the title at an offset, as a person does with a
 * click and the arrow keys.
 *
 * @param page   The page.
 * @param click  Clicks into the title.
 * @param offset How many letters are in front of the caret.
 */
async function caretAt(
	page: Page,
	click: () => Promise< void >,
	offset: number
): Promise< void > {
	await click();
	await page.keyboard.press( 'Home' );

	for ( let step = 0; step < offset; step++ ) {
		await page.keyboard.press( 'ArrowRight' );
	}
}

/**
 * Puts the caret into an input at an offset, with a click and the arrow
 * keys. The Home key does not move the caret of an input on macOS, so
 * the caret walks to the start.
 *
 * @param page     The page.
 * @param selector The input.
 * @param offset   How many letters are in front of the caret.
 */
async function caretInInput(
	page: Page,
	selector: string,
	offset: number
): Promise< void > {
	const input = page.locator( selector );

	await input.click();

	const { length } = await input.inputValue();

	for ( let step = 0; step < length; step++ ) {
		await page.keyboard.press( 'ArrowLeft' );
	}

	for ( let step = 0; step < offset; step++ ) {
		await page.keyboard.press( 'ArrowRight' );
	}
}

/**
 * Opens the editor's own excerpt box.
 *
 * @param page The page.
 */
async function openExcerptBox( page: Page ): Promise< void > {
	await page.getByRole( 'button', { name: 'Edit Excerpt' } ).click();
	await expect( page.locator( EXCERPT_BOX ) ).toBeVisible();
}

/**
 * Waits until the page has an open link to another tab of the post. On
 * polling, a caret travels over that link (docs/transports.md).
 *
 * @param page The page.
 */
async function waitForOpenPeer( page: Page ): Promise< void > {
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
		{ timeout: 60000 }
	);
}

/**
 * Where a page draws avatars, compared with an element.
 *
 * `before`: in front of the element, where its text starts, as on a
 * label. `corner`: on the top corner at the end of a line, as on a field
 * that shows no label.
 */
type AvatarPlace = 'before' | 'corner';

/**
 * How many people's avatars the page draws at a place of an element. The
 * element is scrolled into view first.
 *
 * @param page    The page.
 * @param element The element.
 * @param place   Where the avatars should be.
 * @return The number. 0 when the element is not on the page.
 */
async function avatarsAt(
	page: Page,
	element: Locator,
	place: AvatarPlace
): Promise< number > {
	if ( 0 === ( await element.count() ) ) {
		return 0;
	}

	// Nothing is drawn on an element that is scrolled out of its panel, or
	// under the panel's header.
	await element.evaluate( ( shown ) =>
		shown.scrollIntoView( { block: 'center' } )
	);

	const box = await element.boundingBox();

	if ( ! box ) {
		return 0;
	}

	return page.evaluate(
		( { selector, where, left, top, right, bottom } ) => {
			let count = 0;

			for ( const stack of document.querySelectorAll( selector ) ) {
				const drawn = stack.getBoundingClientRect();
				const middle = drawn.top + drawn.height / 2;
				let isThere = false;

				if ( 'before' === where ) {
					// Next to the first letter, on the same line.
					isThere =
						drawn.right <= left &&
						drawn.right >= left - 16 &&
						middle >= top &&
						middle <= bottom;
				} else {
					isThere =
						Math.abs( drawn.right - right ) <= 16 &&
						Math.abs( middle - top ) <= 16;
				}

				if ( isThere ) {
					count += stack.querySelectorAll( '.wp-rtc-avatar' ).length;
				}
			}

			return count;
		},
		{
			selector: FIELD_AVATARS,
			where: place,
			left: box.x,
			top: box.y,
			right: box.x + box.width,
			bottom: box.y + box.height,
		}
	);
}

/**
 * Scrolls the panel an element is in to its end. The element is then
 * out of the panel, or under the header that stays at the panel's top.
 *
 * @param element The element.
 * @return Whether the element still shows.
 */
async function scrollPanelToEnd( element: Locator ): Promise< boolean > {
	return element.evaluate( ( inside ) => {
		let panel = inside.parentElement;

		while ( panel ) {
			const { overflowY } = window.getComputedStyle( panel );

			if (
				[ 'auto', 'scroll' ].includes( overflowY ) &&
				panel.scrollHeight > panel.clientHeight
			) {
				break;
			}

			panel = panel.parentElement;
		}

		if ( ! panel ) {
			throw new Error( 'The element is in no panel that scrolls.' );
		}

		panel.scrollTop = panel.scrollHeight;

		const box = inside.getBoundingClientRect();

		return (
			document.elementFromPoint(
				box.left + box.width / 2,
				box.top + box.height / 2
			) === inside
		);
	} );
}

/*
 * Text fields outside the post content (docs/data-flow.md): the title,
 * the excerpt and a text meta key a plugin named merge letter by letter,
 * the way a paragraph does. Two people who change different parts of one
 * both keep their change, and each person's caret stays at its letter.
 */
test.describe( 'Collaboration - text fields outside the content @engine-intent-log', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SIDEBAR_FIELDS_PLUGIN );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.deactivatePlugin( SIDEBAR_FIELDS_PLUGIN );
	} );

	test( 'keeps both changes when two people type at different ends of the title at the same time', async ( {
		collaborationUtils,
		requestUtils,
		editor,
	} ) => {
		const post = await requestUtils.createPost( {
			title: 'Hello world',
			status: 'draft',
			content: BODY,
			date_gmt: new Date().toISOString(),
		} );

		await collaborationUtils.openCollaborativeSession( post.id );

		const { editor2, page2 } = collaborationUtils;
		const page1 = editor.page;
		const releases = await Promise.all( [
			holdRequests( page1 ),
			holdRequests( page2 ),
		] );

		// Neither sees the other's typing.
		await caretAt( page1, () => editor.canvas.locator( TITLE ).click(), 0 );
		await page1.keyboard.type( 'Oh, ' );
		await editor2.canvas.locator( TITLE ).click();
		await page2.keyboard.press( 'End' );
		await page2.keyboard.type( '!' );

		await expect( editor.canvas.locator( TITLE ) ).toHaveText(
			'Oh, Hello world'
		);
		await expect( editor2.canvas.locator( TITLE ) ).toHaveText(
			'Hello world!'
		);

		await Promise.all( releases.map( ( release ) => release() ) );

		for ( const current of [ editor, editor2 ] ) {
			await expect( current.canvas.locator( TITLE ) ).toHaveText(
				'Oh, Hello world!',
				{ timeout: 15000 }
			);
		}

		// Nothing was set aside.
		await expect( page1.locator( SET_ASIDE ) ).toHaveCount( 0 );
		await expect( page2.locator( SET_ASIDE ) ).toHaveCount( 0 );
	} );

	test( 'keeps a person’s caret in the title at its letter when someone types in front of it', async ( {
		collaborationUtils,
		requestUtils,
		editor,
	} ) => {
		const post = await requestUtils.createPost( {
			title: 'Hello world',
			status: 'draft',
			content: BODY,
			date_gmt: new Date().toISOString(),
		} );

		await collaborationUtils.openCollaborativeSession( post.id );

		const { editor2, page2 } = collaborationUtils;
		const page1 = editor.page;

		// B's caret is behind "Hello".
		await caretAt(
			page2,
			() => editor2.canvas.locator( TITLE ).click(),
			5
		);

		// A types in front of it.
		await caretAt( page1, () => editor.canvas.locator( TITLE ).click(), 0 );
		await page1.keyboard.type( 'Oh, ' );
		await expect( editor2.canvas.locator( TITLE ) ).toHaveText(
			'Oh, Hello world',
			{ timeout: 15000 }
		);

		// B types on, at the same letter.
		await page2.keyboard.type( ' there' );

		for ( const current of [ editor2, editor ] ) {
			await expect( current.canvas.locator( TITLE ) ).toHaveText(
				'Oh, Hello there world',
				{ timeout: 15000 }
			);
		}
	} );

	test( 'merges a meta field a plugin named as text, and keeps the caret in its input at its letter', async ( {
		collaborationUtils,
		requestUtils,
		editor,
	} ) => {
		const post = await requestUtils.createPost( {
			title: 'Sidebar fields',
			status: 'draft',
			content: BODY,
			date_gmt: new Date().toISOString(),
			meta: { rtc_fixture_subtitle: 'Hello world' },
		} );

		await collaborationUtils.openCollaborativeSession( post.id );

		const { page2 } = collaborationUtils;
		const page1 = editor.page;

		await openFixturePanel( page1 );
		await openFixturePanel( page2 );

		// B's caret is behind "Hello".
		await caretInInput( page2, SUBTITLE, 5 );

		// A types in front of it.
		await caretInInput( page1, SUBTITLE, 0 );
		await page1.keyboard.type( 'Oh, ' );
		await expect( page2.locator( SUBTITLE ) ).toHaveValue(
			'Oh, Hello world',
			{ timeout: 15000 }
		);

		// The browser alone would have put B's caret at the end.
		await page2.keyboard.type( ' there' );

		for ( const page of [ page2, page1 ] ) {
			await expect( page.locator( SUBTITLE ) ).toHaveValue(
				'Oh, Hello there world',
				{ timeout: 15000 }
			);
		}

		// Now both at once, without seeing each other.
		const releases = await Promise.all( [
			holdRequests( page1 ),
			holdRequests( page2 ),
		] );

		await caretInInput( page1, SUBTITLE, 0 );
		await page1.keyboard.type( '1' );
		await caretInInput( page2, SUBTITLE, 'Oh, Hello there world'.length );
		await page2.keyboard.type( '2' );
		await Promise.all( releases.map( ( release ) => release() ) );

		for ( const page of [ page1, page2 ] ) {
			await expect( page.locator( SUBTITLE ) ).toHaveValue(
				'1Oh, Hello there world2',
				{ timeout: 15000 }
			);
		}

		await expect( page1.locator( SET_ASIDE ) ).toHaveCount( 0 );
		await expect( page2.locator( SET_ASIDE ) ).toHaveCount( 0 );

		// The merged value is what a save stores.
		await editor.saveDraft();

		const saved = await requestUtils.rest< {
			meta: Record< string, string >;
		} >( {
			path: `/wp/v2/posts/${ post.id }`,
			params: { context: 'edit' },
		} );

		expect( saved.meta.rtc_fixture_subtitle ).toBe(
			'1Oh, Hello there world2'
		);
	} );

	test( 'keeps the caret at its letter in a field whose box the plugin marked', async ( {
		collaborationUtils,
		requestUtils,
		editor,
	} ) => {
		const post = await requestUtils.createPost( {
			title: 'Sidebar fields',
			status: 'draft',
			content: BODY,
			date_gmt: new Date().toISOString(),
			meta: { rtc_fixture_tagline: 'Hello world' },
		} );

		await collaborationUtils.openCollaborativeSession( post.id );

		const { page2 } = collaborationUtils;
		const page1 = editor.page;

		await openFixturePanel( page1 );
		await openFixturePanel( page2 );

		// The mark is on the box around the label and the input, not on
		// the input.
		await expect( page2.locator( TAGLINE ) ).not.toHaveAttribute(
			'data-wp-rtc-field'
		);
		await expect(
			page2.locator( TAGLINE_BOX ).locator( 'input' )
		).toHaveCount( 1 );

		await caretInInput( page2, TAGLINE, 5 );
		await caretInInput( page1, TAGLINE, 0 );
		await page1.keyboard.type( 'Oh, ' );
		await expect( page2.locator( TAGLINE ) ).toHaveValue(
			'Oh, Hello world',
			{ timeout: 15000 }
		);

		await page2.keyboard.type( ' there' );

		for ( const page of [ page2, page1 ] ) {
			await expect( page.locator( TAGLINE ) ).toHaveValue(
				'Oh, Hello there world',
				{ timeout: 15000 }
			);
		}
	} );

	test( 'sets the second change to a meta field that did not opt in aside', async ( {
		collaborationUtils,
		requestUtils,
		editor,
	} ) => {
		const post = await requestUtils.createPost( {
			title: 'Sidebar fields',
			status: 'draft',
			content: BODY,
			date_gmt: new Date().toISOString(),
			meta: { rtc_fixture_note: 'Hello world' },
		} );

		await collaborationUtils.openCollaborativeSession( post.id );

		const { page2 } = collaborationUtils;
		const page1 = editor.page;

		await openFixturePanel( page1 );
		await openFixturePanel( page2 );

		const releases = await Promise.all( [
			holdRequests( page1 ),
			holdRequests( page2 ),
		] );

		await caretInInput( page1, NOTE, 0 );
		await page1.keyboard.type( '1' );
		await caretInInput( page2, NOTE, 'Hello world'.length );
		await page2.keyboard.type( '2' );
		await Promise.all( releases.map( ( release ) => release() ) );

		// One of the two changes waits for review. They do not overlap,
		// but the field is replaced as a whole.
		await expect( async () => {
			const counts = await Promise.all( [
				page1.locator( SET_ASIDE ).count(),
				page2.locator( SET_ASIDE ).count(),
			] );

			expect( counts[ 0 ] + counts[ 1 ] ).toBeGreaterThan( 0 );
		} ).toPass( { timeout: 15000 } );

		const notes = await Promise.all( [
			editedField( page1, 'meta.rtc_fixture_note' ),
			editedField( page2, 'meta.rtc_fixture_note' ),
		] );

		expect( notes[ 0 ] ).toBe( notes[ 1 ] );
		expect( [ '1Hello world', 'Hello world2' ] ).toContain( notes[ 0 ] );
	} );

	test( 'keeps both changes when two people change different ends of the excerpt at the same time', async ( {
		collaborationUtils,
		requestUtils,
		editor,
	} ) => {
		const post = await requestUtils.createPost( {
			title: 'Excerpt',
			excerpt: 'Hello world',
			status: 'draft',
			content: BODY,
			date_gmt: new Date().toISOString(),
		} );

		await collaborationUtils.openCollaborativeSession( post.id );

		const { page2 } = collaborationUtils;
		const page1 = editor.page;
		const releases = await Promise.all( [
			holdRequests( page1 ),
			holdRequests( page2 ),
		] );

		// Each uses the editor's own excerpt box, and leaves it.
		await openExcerptBox( page1 );
		await caretInInput( page1, EXCERPT_BOX, 0 );
		await page1.keyboard.type( 'Oh, ' );
		await page1.keyboard.press( 'Escape' );
		await openExcerptBox( page2 );
		await caretInInput( page2, EXCERPT_BOX, 'Hello world'.length );
		await page2.keyboard.type( '!' );
		await page2.keyboard.press( 'Escape' );

		await expect
			.poll( () => editedField( page1, 'excerpt' ) )
			.toBe( 'Oh, Hello world' );
		await expect
			.poll( () => editedField( page2, 'excerpt' ) )
			.toBe( 'Hello world!' );

		await Promise.all( releases.map( ( release ) => release() ) );

		for ( const page of [ page1, page2 ] ) {
			await expect
				.poll( () => editedField( page, 'excerpt' ), {
					timeout: 15000,
				} )
				.toBe( 'Oh, Hello world!' );
		}

		await expect( page1.locator( SET_ASIDE ) ).toHaveCount( 0 );
		await expect( page2.locator( SET_ASIDE ) ).toHaveCount( 0 );
	} );

	test( 'keeps the caret in the excerpt box at its letter when a change arrives', async ( {
		collaborationUtils,
		requestUtils,
		editor,
	} ) => {
		const post = await requestUtils.createPost( {
			title: 'Excerpt',
			excerpt: 'Hello world',
			status: 'draft',
			content: BODY,
			date_gmt: new Date().toISOString(),
		} );

		await collaborationUtils.openCollaborativeSession( post.id );

		const { page2 } = collaborationUtils;
		const page1 = editor.page;

		// B opens the box and puts the caret behind "Hello". Nothing on
		// the box names the excerpt. It is known by the label it shows.
		await openExcerptBox( page2 );
		await caretInInput( page2, EXCERPT_BOX, 5 );

		// A's change arrives meanwhile.
		await page1.evaluate( () => {
			( window as any ).wp.data
				.dispatch( 'core/editor' )
				.editPost( { excerpt: 'Oh, Hello world' } );
		} );
		await expect
			.poll( () => editedField( page2, 'excerpt' ), { timeout: 15000 } )
			.toBe( 'Oh, Hello world' );

		// B types on at the same letter. The browser alone would have
		// put the caret at the end.
		await page2.keyboard.type( ' there' );
		await page2.keyboard.press( 'Escape' );

		for ( const page of [ page2, page1 ] ) {
			await expect
				.poll( () => editedField( page, 'excerpt' ), {
					timeout: 15000,
				} )
				.toBe( 'Oh, Hello there world' );
		}
	} );

	test( 'shows the other person’s avatar on the sidebar field they are in, and no caret', async ( {
		collaborationUtils,
		requestUtils,
		editor,
	} ) => {
		test.setTimeout( 120_000 );

		const post = await requestUtils.createPost( {
			title: 'Sidebar avatars',
			status: 'draft',
			content: BODY,
			date_gmt: new Date().toISOString(),
			meta: { rtc_fixture_subtitle: 'Hello world' },
		} );

		await collaborationUtils.openCollaborativeSession( post.id );

		const { editor2, page2 } = collaborationUtils;
		const page1 = editor.page;

		await openFixturePanel( page1 );
		await openFixturePanel( page2 );
		await waitForOpenPeer( page1 );
		await waitForOpenPeer( page2 );

		const subtitle = page1.locator( SUBTITLE );
		const subtitleLabel = page1.locator( SUBTITLE_LABEL );
		const summaryLabel = page1.locator( SUMMARY_LABEL );
		const taglineLabel = page1.locator( TAGLINE_LABEL );
		const noteLabel = page1.locator( NOTE_LABEL );
		const shown = ( label: Locator ) => () =>
			avatarsAt( page1, label, 'before' );

		// B goes into a field that merges. A sees B's avatar in front of
		// the field's label.
		await caretInInput( page2, SUBTITLE, 5 );
		await expect
			.poll( shown( subtitleLabel ), { timeout: 15000 } )
			.toBe( 1 );
		await expect( page1.locator( FIELD_AVATARS ) ).toHaveCount( 1 );

		// The avatar stays while B types and the text changes.
		await page2.keyboard.type( ' big', { delay: 30 } );
		await expect( subtitle ).toHaveValue( 'Hello big world', {
			timeout: 15000,
		} );
		await expect.poll( shown( subtitleLabel ) ).toBe( 1 );

		// No caret is drawn in a plain text field.
		await expect( page1.locator( AREA_CARET ) ).toHaveCount( 0 );

		// A scrolls the field out of the sidebar. The avatar does not stay
		// behind on top of whatever is there now.
		expect( await scrollPanelToEnd( subtitleLabel ) ).toBe( false );
		await expect( page1.locator( FIELD_AVATARS ) ).toHaveCount( 0 );
		await expect.poll( shown( subtitleLabel ) ).toBe( 1 );

		// A field of several lines.
		await page2.locator( SUMMARY ).click();
		await expect
			.poll( shown( summaryLabel ), { timeout: 15000 } )
			.toBe( 1 );
		await expect.poll( shown( subtitleLabel ) ).toBe( 0 );

		// A field whose box is marked, and not the field itself.
		await page2.locator( TAGLINE ).click();
		await expect
			.poll( shown( taglineLabel ), { timeout: 15000 } )
			.toBe( 1 );
		await expect.poll( shown( summaryLabel ) ).toBe( 0 );

		// A field that did not opt in to merging still shows who is in it.
		await page2.locator( NOTE ).click();
		await expect.poll( shown( noteLabel ), { timeout: 15000 } ).toBe( 1 );

		// A is shown to B the same way.
		await caretInInput( page1, SUBTITLE, 0 );
		await expect
			.poll(
				() =>
					avatarsAt(
						page2,
						page2.locator( SUBTITLE_LABEL ),
						'before'
					),
				{ timeout: 15000 }
			)
			.toBe( 1 );

		// B goes back to the post. B's avatar goes away.
		await editor2.canvas.locator( '[data-type="core/paragraph"]' ).click();
		await expect( page1.locator( FIELD_AVATARS ) ).toHaveCount( 0, {
			timeout: 15000,
		} );
	} );

	test( 'shows the other person on the excerpt’s row, and on the excerpt box once it is open', async ( {
		collaborationUtils,
		requestUtils,
		editor,
	} ) => {
		test.setTimeout( 120_000 );

		// The excerpt is empty: nothing on the page can be told from its
		// text.
		const post = await requestUtils.createPost( {
			title: 'Excerpt avatars',
			status: 'draft',
			content: BODY,
			date_gmt: new Date().toISOString(),
		} );

		await collaborationUtils.openCollaborativeSession( post.id );

		const { page2 } = collaborationUtils;
		const page1 = editor.page;

		await waitForOpenPeer( page1 );
		await waitForOpenPeer( page2 );

		const row = page1
			.locator( SETTINGS_ROW )
			.filter( {
				has: page1.getByRole( 'button', { name: 'Edit Excerpt' } ),
			} )
			.locator( SETTINGS_ROW_LABEL );
		const otherRow = page1
			.locator( SETTINGS_ROW )
			.filter( {
				has: page1.getByRole( 'button', { name: 'Edit Slug' } ),
			} )
			.locator( SETTINGS_ROW_LABEL );
		const box = page1.locator( EXCERPT_BOX );
		const onRow = ( label: Locator ) => () =>
			avatarsAt( page1, label, 'before' );

		// B opens the excerpt box. A's box is closed, so A sees B in front
		// of the excerpt's label in the settings panel.
		await openExcerptBox( page2 );
		await expect.poll( onRow( row ), { timeout: 15000 } ).toBe( 1 );
		await expect( page1.locator( FIELD_AVATARS ) ).toHaveCount( 1 );
		expect( await onRow( otherRow )() ).toBe( 0 );

		// B types. The row now shows the text, and still shows B.
		await page2.keyboard.type( 'Hello', { delay: 30 } );
		await expect( page1.locator( SETTINGS_ROW ).first() ).toContainText(
			'Hello',
			{ timeout: 15000 }
		);
		await expect.poll( onRow( row ) ).toBe( 1 );

		// A opens the box too. Its label is not shown, so B is drawn on
		// the corner of the field A types in.
		await openExcerptBox( page1 );
		await expect
			.poll( () => avatarsAt( page1, box, 'corner' ), { timeout: 15000 } )
			.toBe( 1 );
		await expect( page1.locator( AREA_CARET ) ).toHaveCount( 0 );

		// B closes the box. The avatar goes away.
		await page2.keyboard.press( 'Escape' );
		await expect( page1.locator( FIELD_AVATARS ) ).toHaveCount( 0, {
			timeout: 15000,
		} );

		// A field of the panel that is no text shows who is in it too.
		await page1.keyboard.press( 'Escape' );
		await page2.getByRole( 'button', { name: 'Edit Slug' } ).click();
		await expect.poll( onRow( otherRow ), { timeout: 15000 } ).toBe( 1 );
		expect( await onRow( row )() ).toBe( 0 );
	} );
} );
