/**
 * Helpers for the live caret specs: where the editor draws another
 * person's caret, read from the page the way a person sees it.
 *
 * Gutenberg's overlay draws a caret as a thin bar placed in pixels. A
 * spec wants a letter, so these helpers find the place in the text whose
 * own caret position is nearest to the bar.
 */

/**
 * External dependencies
 */
import type { Page } from '@playwright/test';
import type {
	Editor,
	RequestUtils,
} from '@wordpress/e2e-test-utils-playwright';

/**
 * Internal dependencies
 */
import type CollaborationUtils from './collaboration-utils';

/** A place in the text of the post, as a person would name it. */
export interface ShownCaret {
	/** The paragraph, counted from 0. */
	paragraph: number;
	/** How many letters are in front of the caret. */
	offset: number;
}

/** The part of the text another person's range covers. */
export interface ShownRange {
	/** The paragraph the range starts in, counted from 0. */
	paragraph: number;
	/** The offset of its first letter. */
	start: number;
	/** The offset behind its last letter in that paragraph. */
	end: number;
}

const CARET = '.collaborators-overlay-user-cursor';
const RANGE = '.collaborators-overlay-selection-rect';
const PARAGRAPH = '[data-type="core/paragraph"]';
const CONTENT = '[data-type="core/post-content"]';
export const LIST_ITEM = '[data-type="core/list-item"]';
export const TITLE = '.editor-post-title__input';

/**
 * A paragraph block's markup.
 *
 * @param content The text.
 * @return The markup.
 */
export function paragraphBlock( content: string ): string {
	return `<!-- wp:paragraph -->\n<p>${ content }</p>\n<!-- /wp:paragraph -->`;
}

/** The post most specs use. */
export const TWO_PARAGRAPHS = [ 'Hello world', 'Second paragraph' ]
	.map( paragraphBlock )
	.join( '\n\n' );

/**
 * Creates a draft and opens it for both people.
 *
 * @param requestUtils       The request utilities.
 * @param collaborationUtils The collaboration utilities.
 * @param title              The draft's title.
 * @param content            The draft's content.
 */
export async function openSharedDraft(
	requestUtils: RequestUtils,
	collaborationUtils: CollaborationUtils,
	title: string,
	content = TWO_PARAGRAPHS
): Promise< void > {
	const post = await requestUtils.createPost( {
		title,
		content,
		status: 'draft',
		date_gmt: new Date().toISOString(),
	} );

	await collaborationUtils.openCollaborativeSession( post.id );
}

/**
 * Where the editor draws the other person's caret. Null when it draws
 * none. With several other people, the first caret drawn.
 *
 * @param editor The editor to look at.
 * @return The place, or null.
 */
export async function shownCaret(
	editor: Editor
): Promise< ShownCaret | null > {
	return editor.canvas.locator( 'body' ).evaluate(
		( body, selectors ) => {
			const doc = body.ownerDocument;
			const bar = doc.querySelector( selectors.CARET );

			if ( ! bar ) {
				return null;
			}

			// A post shown inside its template: only the post's own
			// paragraphs count.
			const content = doc.querySelector( selectors.CONTENT ) ?? doc;
			const paragraphs = content.querySelectorAll( selectors.PARAGRAPH );
			const barBox = bar.getBoundingClientRect();
			const middle = barBox.top + barBox.height / 2;
			let best: {
				paragraph: number;
				offset: number;
				distance: number;
			} | null = null;

			paragraphs.forEach( ( block, paragraph ) => {
				const box = block.getBoundingClientRect();

				if ( middle < box.top || middle > box.bottom ) {
					return;
				}

				const walker = doc.createTreeWalker(
					block,
					NodeFilter.SHOW_TEXT
				);
				let before = 0;
				let node = walker.nextNode();

				while ( node ) {
					const length = node.textContent?.length ?? 0;

					for ( let index = 0; index <= length; index++ ) {
						const range = doc.createRange();

						range.setStart( node, index );
						range.setEnd( node, index );

						const place = range.getBoundingClientRect();

						// A line of its own counts only when the bar
						// is on it.
						if ( middle < place.top || middle > place.bottom ) {
							continue;
						}

						const distance = Math.abs( place.left - barBox.left );

						if ( ! best || distance < best.distance ) {
							best = {
								paragraph,
								offset: before + index,
								distance,
							};
						}
					}

					before += length;
					node = walker.nextNode();
				}

				// A paragraph with no text has one place.
				if ( ! best ) {
					best = { paragraph, offset: 0, distance: 0 };
				}
			} );

			if ( ! best ) {
				return null;
			}

			const found: { paragraph: number; offset: number } = best;

			return { paragraph: found.paragraph, offset: found.offset };
		},
		{ CARET, PARAGRAPH, CONTENT }
	);
}

/**
 * The parts of the text the editor colors as the other person's range,
 * one per paragraph, in order. Empty when it colors none.
 *
 * @param editor The editor to look at.
 * @param blocks Which blocks count as a paragraph.
 * @return The ranges.
 */
export async function shownRanges(
	editor: Editor,
	blocks = PARAGRAPH
): Promise< ShownRange[] > {
	return editor.canvas.locator( 'body' ).evaluate(
		( body, selectors ) => {
			const doc = body.ownerDocument;
			const rects = Array.from(
				doc.querySelectorAll( selectors.RANGE )
			).map( ( rect ) => rect.getBoundingClientRect() );
			const ranges: Array< {
				paragraph: number;
				start: number;
				end: number;
			} > = [];
			const content = doc.querySelector( selectors.CONTENT ) ?? doc;
			const paragraphs = content.querySelectorAll( selectors.PARAGRAPH );

			paragraphs.forEach( ( block, paragraph ) => {
				const walker = doc.createTreeWalker(
					block,
					NodeFilter.SHOW_TEXT
				);
				let before = 0;
				let start = -1;
				let end = -1;
				let node = walker.nextNode();

				while ( node ) {
					const length = node.textContent?.length ?? 0;

					for ( let index = 0; index < length; index++ ) {
						const range = doc.createRange();

						range.setStart( node, index );
						range.setEnd( node, index + 1 );

						const letter = range.getBoundingClientRect();
						const x = letter.left + letter.width / 2;
						const y = letter.top + letter.height / 2;
						const isCovered = rects.some(
							( rect ) =>
								x >= rect.left &&
								x <= rect.right &&
								y >= rect.top &&
								y <= rect.bottom
						);

						if ( isCovered ) {
							if ( start < 0 ) {
								start = before + index;
							}

							end = before + index + 1;
						}
					}

					before += length;
					node = walker.nextNode();
				}

				if ( start >= 0 ) {
					ranges.push( { paragraph, start, end } );
				}
			} );

			return ranges;
		},
		{ RANGE, PARAGRAPH: blocks, CONTENT }
	);
}

/** Where the editor draws the other person in the title. */
export interface ShownInTitle {
	/** The text in front of the caret. Null when no caret is drawn. */
	before: string | null;
	/** The text colored as selected. */
	selected: string;
}

/**
 * What the editor draws of the other person in the title, in letters.
 *
 * @param editor The editor to look at.
 * @return The caret and the selected text.
 */
export async function shownInTitle( editor: Editor ): Promise< ShownInTitle > {
	return editor.canvas.locator( TITLE ).evaluate( ( title ) => {
		const doc = title.ownerDocument;
		const caret = doc.querySelector( '.wp-rtc-area-caret' );
		const texts = Array.from( doc.querySelectorAll( '.wp-rtc-area-text' ) );
		const node = title.firstChild;
		const text = node?.textContent ?? '';
		// The middle of each letter, left to right. The title is one line.
		const middles = Array.from( text ).map( ( _letter, index ) => {
			const range = doc.createRange();

			range.setStart( node as Node, index );
			range.setEnd( node as Node, index + 1 );

			const box = range.getBoundingClientRect();

			return box.left + box.width / 2;
		} );
		const lettersWhere = ( test: ( middle: number ) => boolean ) =>
			middles
				.map( ( middle, index ) =>
					test( middle ) ? text[ index ] : ''
				)
				.join( '' );
		let before: string | null = null;

		if ( caret ) {
			const { left } = caret.getBoundingClientRect();

			before = lettersWhere( ( middle ) => middle < left );
		}

		return {
			before,
			selected: lettersWhere( ( middle ) =>
				texts.some( ( element ) => {
					const box = element.getBoundingClientRect();

					return middle > box.left && middle < box.right;
				} )
			),
		};
	} );
}

/**
 * Puts the caret into a paragraph at an offset, as a person does with
 * a click and the arrow keys.
 *
 * @param page      The page.
 * @param editor    Its editor.
 * @param paragraph The paragraph, counted from 0.
 * @param offset    How many letters are in front of the caret.
 */
export async function placeCaret(
	page: Page,
	editor: Editor,
	paragraph: number,
	offset: number
): Promise< void > {
	await editor.canvas.locator( PARAGRAPH ).nth( paragraph ).click();
	await page.keyboard.press( 'Home' );

	for ( let step = 0; step < offset; step++ ) {
		await page.keyboard.press( 'ArrowRight' );
	}
}

/**
 * The text of each paragraph the editor holds.
 *
 * @param page The page.
 * @return The texts, in order.
 */
export async function paragraphTexts( page: Page ): Promise< string[] > {
	return page.evaluate( () =>
		( window as any ).wp.data
			.select( 'core/block-editor' )
			.getBlocks()
			.map( ( block: { attributes: { content?: unknown } } ) =>
				String( block.attributes.content ?? '' )
			)
	);
}

/**
 * How many carets of other people the editor draws.
 *
 * Gutenberg mounts its overlay twice in the canvas (the editor's own, and
 * one for the presence list in the header), and each draws every caret.
 * One overlay is counted.
 *
 * @param editor The editor to look at.
 * @return The count.
 */
export async function caretCount( editor: Editor ): Promise< number > {
	return editor.canvas
		.locator( '.collaborators-overlay-full' )
		.first()
		.locator( CARET )
		.count();
}

/**
 * The tab's own caret, as the block editor holds it.
 *
 * @param page The page.
 * @return The offset in the selected block's text, or null.
 */
export async function ownCaretOffset( page: Page ): Promise< number | null > {
	return page.evaluate( () => {
		const start = ( window as any ).wp.data
			.select( 'core/block-editor' )
			.getSelectionStart();

		if ( 'number' === typeof start?.offset ) {
			return start.offset as number;
		}

		return null;
	} );
}
