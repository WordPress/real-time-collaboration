/**
 * External dependencies
 */
import type { Page } from '@playwright/test';

/**
 * Internal dependencies
 */
import { test, expect } from '../config/collaboration-fixtures';
import { TITLE } from '../config/caret-utils';

const BODY = '<!-- wp:paragraph -->\n<p>Body</p>\n<!-- /wp:paragraph -->';

const SET_ASIDE = '.wp-rtc-review-panel__item';

/**
 * The editor's own excerpt box. This Gutenberg draws it from a list of
 * the post's fields, so it has no class of its own.
 */
const EXCERPT_BOX = 'textarea[placeholder="(no excerpt)"]';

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

/*
 * Text fields outside the post content (docs/data-flow.md): the title
 * and the excerpt merge letter by letter, the way a paragraph does. Two
 * people who change different parts of one both keep their change.
 */
test.describe( 'Collaboration - text fields outside the content @engine-intent-log', () => {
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
} );
