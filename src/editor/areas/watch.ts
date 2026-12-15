/**
 * Internal dependencies
 */
import { getCanvasDocument } from '../../awareness/ui/canvas-styles';
import type { AreaCaret } from '../../engines/intent-log-carets';
import { watchEditorDocuments } from '../editor-state';
import { getCaretAreas } from './registry';
import { hasEditableText, readTextSelection } from './text-offset';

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
 * The element the person is in. In the editor canvas, which is a frame,
 * the page only knows that the frame has focus.
 *
 * It stays the same while another window is in front, so a caret does not
 * go away when its owner looks at something else.
 *
 * @return The element, or null.
 */
function getFocusedElement(): Element | null {
	// Both documents are the editor's, and no element of this code's own
	// could tell which one the person is in.
	// eslint-disable-next-line @wordpress/no-global-active-element
	const focused = document.activeElement;
	const canvas = getCanvasDocument();

	if ( focused && focused === canvas.defaultView?.frameElement ) {
		return canvas.activeElement;
	}

	return focused;
}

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
