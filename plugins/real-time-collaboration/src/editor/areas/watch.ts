/**
 * Internal dependencies
 */
import type { AreaCaret } from '../../engines/intent-log-carets';
import { getFocusedElement, watchEditorDocuments } from '../editor-state';
import {
	isTextControl,
	readTextSelection,
	textElementOf,
} from '../text-offset';
import {
	getCaretAreas,
	markedAreaOf,
	panelAreaOf,
	type FoundArea,
} from './registry';

/*
 * This tab's own place outside the blocks: which area the person is in,
 * and where in its text.
 *
 * It is read from the page itself (what has focus, and the browser's
 * selection), because the editor keeps no record of a caret outside the
 * blocks.
 */

/**
 * Where this tab's person is outside the blocks. `field` is for this tab
 * only: it does not travel.
 */
export interface LocalAreaCaret extends AreaCaret {
	/** The post field the area's element edits. */
	field?: string;
}

/**
 * What can move a person into, out of, or within an area. A plain text
 * field does not report every move of its caret as a change of the
 * selection in every browser, so the keys and the pointer are watched too.
 */
const EVENTS = [
	'focusin',
	'focusout',
	'selectionchange',
	'input',
	'keyup',
	'pointerup',
];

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
 * The area the person is in.
 *
 * @param focused The element that has focus.
 * @return The area, or null when they are in none.
 */
export function areaOf( focused: Element ): FoundArea | null {
	for ( const { name, field, find } of getCaretAreas() ) {
		const element = find();

		if ( element && isInside( element, focused ) ) {
			return { name, field, element };
		}
	}

	return markedAreaOf( focused ) ?? panelAreaOf( focused );
}

/**
 * The element that holds the text the person is in.
 *
 * @param area    The area they are in.
 * @param focused The element that has focus.
 * @return The element, or null when the area holds no text.
 */
export function textElementIn(
	area: FoundArea,
	focused: Element
): HTMLElement | null {
	// A box can hold several fields. The one the person is in counts.
	if ( isTextControl( focused ) ) {
		return focused;
	}

	const text = textElementOf( area.element );

	// A plain text field keeps its caret while the person is somewhere
	// else in the area, on a button next to it for example.
	if ( text && isTextControl( text ) ) {
		return null;
	}

	return text;
}

/**
 * Where the person is outside the blocks, right now.
 *
 * @return The caret, or null when they are in no area.
 */
export function readAreaCaret(): LocalAreaCaret | null {
	const focused = getFocusedElement();
	const area = focused && areaOf( focused );

	if ( ! focused || ! area ) {
		return null;
	}

	const text = textElementIn( area, focused );
	const caret: LocalAreaCaret = { area: area.name };

	if ( area.field ) {
		caret.field = area.field;
	}

	return { ...caret, ...( text && readTextSelection( text ) ) };
}

/**
 * Watches where the person is outside the blocks.
 *
 * @param listener Called with the new place each time it changes, and with
 *                 null when the person left the areas.
 */
export function watchAreaCaret(
	listener: ( caret: LocalAreaCaret | null ) => void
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
