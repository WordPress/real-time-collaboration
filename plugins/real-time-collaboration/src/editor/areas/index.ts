/**
 * WordPress dependencies
 */
import { createElement, createRoot } from '@wordpress/element';

/**
 * Internal dependencies
 */
import {
	getCurrentPost,
	withPostAwareness,
} from '../../awareness/post-awareness';
import { getCanvasDocument } from '../../awareness/ui/canvas-styles';
import { getFocusedElement } from '../editor-state';
import type { IntentLogProviderOptions } from '../provider';
import {
	POST_EXCERPT_OPENER_SELECTOR,
	POST_EXCERPT_SELECTOR,
	POST_TITLE_SELECTOR,
} from '../gutenberg-contract';
import {
	isTextControl,
	readText,
	readTextSelection,
	writeTextSelection,
} from '../text-offset';
import { AreaCarets } from './area-carets';
import { registerCaretArea } from './registry';
import { areaOf, textElementIn, watchAreaCaret } from './watch';

/*
 * The people outside the post's blocks. To show them in one more part of
 * the editor that Gutenberg renders, register it here, next to the title.
 * A plugin marks its own element instead. See registry.ts for both.
 */

/** The title's name in a caret message. */
export const POST_TITLE_AREA = 'post-title';

/** The excerpt's name in a caret message. */
export const POST_EXCERPT_AREA = 'post-excerpt';

registerCaretArea( {
	name: POST_TITLE_AREA,
	field: 'title',
	find: () =>
		getCanvasDocument().querySelector< HTMLElement >( POST_TITLE_SELECTOR ),
} );

// The excerpt of a Gutenberg that has a component of its own for it. The
// settings panel that draws every field alike needs no area
// (settings-panel.ts).
registerCaretArea( {
	name: POST_EXCERPT_AREA,
	field: 'excerpt',
	find: () => document.querySelector< HTMLElement >( POST_EXCERPT_SELECTOR ),
	findClosed: () =>
		document.querySelector< HTMLElement >( POST_EXCERPT_OPENER_SELECTOR ),
} );

/**
 * Reports where this tab's person is outside the blocks of the post the
 * editor has open.
 *
 * @param listener Called with the post and the place.
 */
export const watchAreas: NonNullable<
	IntentLogProviderOptions[ 'watchAreas' ]
> = ( listener ) => {
	watchAreaCaret( ( caret ) => {
		const post = getCurrentPost();

		if ( post ) {
			listener( post.objectType, post.objectId, caret );
		}
	} );
};

/**
 * The element that holds a post field's text, when the person is in it.
 *
 * @param field The post field.
 * @return The element that has focus and the text's element, or null.
 */
function focusedTextOf(
	field: string
): { focused: Element; text: HTMLElement } | null {
	const focused = getFocusedElement();
	const area = focused && areaOf( focused );

	if ( ! focused || ! area || field !== area.field ) {
		return null;
	}

	const text = textElementIn( area, focused );

	if ( ! text ) {
		return null;
	}

	return { focused, text };
}

/**
 * The caret of this tab's person in the element of a post field: where it
 * is, and a way to put it somewhere else after the editor wrote a new
 * value into the element.
 */
export const fieldCaret: NonNullable<
	IntentLogProviderOptions[ 'fieldCaret' ]
> = {
	read: ( field ) => {
		const found = focusedTextOf( field );

		if ( ! found ) {
			return null;
		}

		return readTextSelection( found.text );
	},

	write: ( field, selection, text, done, isCurrent ) => {
		const found = focusedTextOf( field );

		if ( ! found ) {
			done( true );
			return;
		}

		// The editor draws the new value after this task. A browser puts
		// the caret at the end of a text field whose value was replaced,
		// and rich text puts it back at the number it had.
		setTimeout( () => {
			if ( ! isCurrent() ) {
				return;
			}
			if ( getFocusedElement() !== found.focused ) {
				done( true );
				return;
			}

			// A plain text field can keep a copy of its own while the
			// person is in it, and then it does not show the new value.
			if (
				isTextControl( found.text ) &&
				readText( found.text ) !== text
			) {
				done( false );

				return;
			}

			writeTextSelection( found.text, selection );
			done( true );
		}, 0 );
	},
};

/**
 * Draws the other people who are outside the blocks, for as long as the
 * page lives.
 */
export function showAreaCarets(): void {
	withPostAwareness( ( awareness ) => {
		// The carets are drawn into the document their area is in, so the
		// root itself stays empty.
		const host = document.createElement( 'div' );

		host.className = 'wp-rtc-areas';
		document.body.appendChild( host );

		const root = createRoot( host );

		root.render( createElement( AreaCarets, { awareness } ) );

		return () => {
			root.unmount();
			host.remove();
		};
	} );
}
