/**
 * WordPress dependencies
 */
import { create } from '@wordpress/rich-text';

/*
 * Offsets in the text of an editable element: from the browser's own
 * selection to a count of letters, and back. The count is the editor's
 * own: a line break is one letter, and two tabs that show the same text
 * count the same, whatever elements the text is split into.
 */

/** Where the person is in an element's text. */
export interface TextSelection {
	start: number;
	/** Set when text is selected. */
	end?: number;
	/** `b` when the caret is at the first end of the selected text. */
	direction?: 'f' | 'b';
}

/** An invisible character the rich text field puts into an empty text. */
const PADDING = '\uFEFF';

const EDITABLE = '[contenteditable]:not([contenteditable="false"])';

/** A plain text field: it keeps its text in `value`, not in elements. */
export type TextControl = HTMLInputElement | HTMLTextAreaElement;

/** The kinds of `input` that say where their selection is. */
const TEXT_INPUT_TYPES = new Set( [ 'text', 'search', 'url', 'tel' ] );

/**
 * Whether an element is a plain text field (`input`, `textarea`) that says
 * where its selection is.
 *
 * The element can come from the editor canvas, which has its own
 * `HTMLInputElement`, so the element's name is read and not its class.
 *
 * @param element The element.
 * @return Whether it is one.
 */
export function isTextControl( element: Element ): element is TextControl {
	if ( 'TEXTAREA' === element.nodeName ) {
		return true;
	}

	return (
		'INPUT' === element.nodeName &&
		TEXT_INPUT_TYPES.has( element.getAttribute( 'type' ) ?? 'text' )
	);
}

/**
 * Whether the person edits an element's text in the element itself, as
 * rich text. A plain text field does not count: see `isTextControl`.
 *
 * @param element The element.
 * @return Whether it does.
 */
export function hasEditableText( element: HTMLElement ): boolean {
	return null !== element.closest( EDITABLE );
}

/**
 * The element that holds the text of a part of the page: the element
 * itself when it is a text field of either kind, or else the first text
 * field inside it. A plugin can mark the box around its field.
 *
 * @param element The element.
 * @return The text's element, or null when there is no text to edit.
 */
export function textElementOf( element: HTMLElement ): HTMLElement | null {
	if ( isTextControl( element ) || hasEditableText( element ) ) {
		return element;
	}

	for ( const inside of element.querySelectorAll< HTMLElement >(
		`input, textarea, ${ EDITABLE }`
	) ) {
		if ( isTextControl( inside ) || hasEditableText( inside ) ) {
			return inside;
		}
	}

	return null;
}

/**
 * The text an element holds, counted the way its offsets are.
 *
 * @param element A text field of either kind.
 * @return The text.
 */
export function readText( element: HTMLElement ): string {
	if ( isTextControl( element ) ) {
		return element.value;
	}

	return create( { element, __unstableIsEditableTree: true } ).text;
}

/**
 * Reads where the browser's selection is in an element's text.
 *
 * @param element The element.
 * @return The selection, or null when it is not in the element.
 */
export function readTextSelection(
	element: HTMLElement
): TextSelection | null {
	if ( isTextControl( element ) ) {
		const { selectionStart: start, selectionEnd: end } = element;

		if ( null === start || null === end ) {
			return null;
		}

		if ( start === end ) {
			return { start };
		}

		if ( 'backward' === element.selectionDirection ) {
			return { start, end, direction: 'b' };
		}

		return { start, end, direction: 'f' };
	}

	const selection = element.ownerDocument.defaultView?.getSelection();

	if (
		! selection?.anchorNode ||
		! selection.focusNode ||
		! element.contains( selection.anchorNode ) ||
		! element.contains( selection.focusNode )
	) {
		return null;
	}

	const range = selection.getRangeAt( 0 );
	const { start, end } = create( {
		element,
		range,
		__unstableIsEditableTree: true,
	} );

	if ( undefined === start || undefined === end ) {
		return null;
	}

	if ( start === end ) {
		return { start };
	}

	// The range runs forward. The caret is at its first end when the
	// selection started from its last one.
	const isForward =
		range.startContainer === selection.anchorNode &&
		range.startOffset === selection.anchorOffset;

	return { start, end, direction: isForward ? 'f' : 'b' };
}

/**
 * Finds the spot behind a number of letters of an element.
 *
 * @param element The element.
 * @param offset  The number of letters.
 * @return The spot, as the browser counts it. The end of the text when it
 *         is shorter: the sender's newest letters may not be here yet.
 */
function findSpot(
	element: HTMLElement,
	offset: number
): { node: Node; offset: number } {
	const walker = element.ownerDocument.createTreeWalker(
		element,
		// eslint-disable-next-line no-bitwise
		NodeFilter.SHOW_TEXT | NodeFilter.SHOW_ELEMENT
	);
	let spot: { node: Node; offset: number } = { node: element, offset: 0 };
	let left = offset;
	let node = walker.nextNode();

	while ( node ) {
		if ( 'BR' === node.nodeName && left > 0 ) {
			// The spot behind a line break is in the text that follows it.
			left -= 1;
		}

		if ( Node.TEXT_NODE !== node.nodeType ) {
			node = walker.nextNode();
			continue;
		}

		const text = node.textContent ?? '';
		let index = 0;

		while ( index < text.length && left > 0 ) {
			if ( PADDING !== text[ index ] ) {
				left -= 1;
			}

			index += 1;
		}

		spot = { node, offset: index };

		if ( 0 === left ) {
			return spot;
		}

		node = walker.nextNode();
	}

	return spot;
}

/**
 * The browser's range over a part of an element's text.
 *
 * @param element The element.
 * @param start   The offset of its first end.
 * @param end     The offset of its last end. The same as `start` for a caret.
 * @return The range.
 */
export function rangeOfText(
	element: HTMLElement,
	start: number,
	end: number
): Range {
	const range = element.ownerDocument.createRange();
	const first = findSpot( element, start );
	const last = findSpot( element, end );

	range.setStart( first.node, first.offset );
	range.setEnd( last.node, last.offset );

	return range;
}

/**
 * Puts the browser's selection at a place in an element's text.
 *
 * @param element   A text field of either kind.
 * @param selection The place.
 */
export function writeTextSelection(
	element: HTMLElement,
	selection: TextSelection
): void {
	const { start, end = start, direction } = selection;

	if ( isTextControl( element ) ) {
		if ( 'b' === direction ) {
			element.setSelectionRange( start, end, 'backward' );
		} else {
			element.setSelectionRange( start, end, 'forward' );
		}

		return;
	}

	const current = element.ownerDocument.defaultView?.getSelection();

	if ( ! current ) {
		return;
	}

	const range = rangeOfText( element, start, end );

	if ( 'b' === direction ) {
		current.setBaseAndExtent(
			range.endContainer,
			range.endOffset,
			range.startContainer,
			range.startOffset
		);
	} else {
		current.setBaseAndExtent(
			range.startContainer,
			range.startOffset,
			range.endContainer,
			range.endOffset
		);
	}
}
