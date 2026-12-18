/**
 * Internal dependencies
 */
import type { AreaCaret } from '../../engines/intent-log-carets';
import { getFocusedElement, watchEditorDocuments } from '../editor-state';
import { hasEditableText, readTextSelection } from '../text-offset';
import { getCaretAreas } from './registry';

/*
 * This tab's own place outside the blocks: which area the person is in,
 * and where in its text.
 *
 * It is read from the page itself (what has focus, and the browser's
 * selection), because the editor keeps no record of a caret outside the
 * blocks.
 */

/** What can move a person into, out of, or within an area. */
const EVENTS = [ 'focusin', 'focusout', 'selectionchange' ];

/**
 * Whether the person is in an element.
 *
 * @param element The element.
 * @param focused The element that has focus.
 * @return Whether they are.
 */
function isInside( element: HTMLElement, focused: Element ): boolean {
	if ( element.contains( focused ) ) {
		return true;
	}

	// The editor can make the whole canvas one editable element, which
	// then has the focus for everything in it.
	return (
		focused.contains( element ) &&
		focused.matches( '[contenteditable="true"]' ) &&
		null !== readTextSelection( element )
	);
}

/**
 * Where the person is outside the blocks, right now.
 *
 * @return The caret, or null when they are in no area.
 */
export function readAreaCaret(): AreaCaret | null {
	const focused = getFocusedElement();

	if ( ! focused ) {
		return null;
	}

	for ( const { name, find } of getCaretAreas() ) {
		const element = find();

		if ( ! element || ! isInside( element, focused ) ) {
			continue;
		}

		if ( ! hasEditableText( element ) ) {
			return { area: name };
		}

		return { area: name, ...readTextSelection( element ) };
	}

	return null;
}

/**
 * Watches where the person is outside the blocks.
 *
 * @param listener Called with the new place each time it changes, and with
 *                 null when the person left the areas.
 */
export function watchAreaCaret(
	listener: ( caret: AreaCaret | null ) => void
): void {
	let last = 'null';
	let waiting = false;

	const check = () => {
		waiting = false;

		const caret = readAreaCaret();
		const text = JSON.stringify( caret );

		if ( text !== last ) {
			last = text;
			listener( caret );
		}
	};

	// Going from one field to the next is two events, with nothing focused
	// in between. So the place is read once they are over.
	const changed = () => {
		if ( ! waiting ) {
			waiting = true;
			setTimeout( check, 0 );
		}
	};

	watchEditorDocuments( ( doc ) => {
		for ( const name of EVENTS ) {
			doc.addEventListener( name, changed, true );
		}
	} );
}
