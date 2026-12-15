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
import type { IntentLogProviderOptions } from '../provider';
import { POST_TITLE_SELECTOR } from '../gutenberg-contract';
import { AreaCarets } from './area-carets';
import { registerCaretArea } from './registry';
import { watchAreaCaret } from './watch';

/*
 * Carets outside the post's blocks. To share carets in one more part of
 * the editor, register it here, next to the title. See registry.ts for
 * what an area is.
 */

/** The title's name in a caret message. */
export const POST_TITLE_AREA = 'post-title';

registerCaretArea( {
	name: POST_TITLE_AREA,
	find: () =>
		getCanvasDocument().querySelector< HTMLElement >( POST_TITLE_SELECTOR ),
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
