/*
 * Offsets in the text of an editable element: from the browser's own
 * selection to a count of letters, and back. The count is the same in two
 * tabs that show the same text, whatever elements the text is split into.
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
const PADDING = /\uFEFF/g;

const EDITABLE = '[contenteditable]:not([contenteditable="false"])';

/**
 * Whether the person edits an element's text in the element itself. A
 * plain text field (`input`, `textarea`) does not say where its letters
 * are on the screen, so it does not count.
 *
 * @param element The element.
 * @return Whether it does.
 */
export function hasEditableText( element: HTMLElement ): boolean {
	return null !== element.closest( EDITABLE );
}

/**
 * Counts the letters in front of a spot in an element.
 *
 * @param element The element.
 * @param node    The node the spot is in.
 * @param offset  The spot's offset in the node, as the browser counts it.
 * @return The count.
 */
function countBefore(
	element: HTMLElement,
	node: Node,
	offset: number
): number {
	const range = element.ownerDocument.createRange();

	range.selectNodeContents( element );
	range.setEnd( node, offset );

	return range.toString().replace( PADDING, '' ).length;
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
	const selection = element.ownerDocument.defaultView?.getSelection();

	if (
		! selection?.anchorNode ||
		! selection.focusNode ||
		! element.contains( selection.anchorNode ) ||
		! element.contains( selection.focusNode )
	) {
		return null;
	}

	const anchor = countBefore(
		element,
		selection.anchorNode,
		selection.anchorOffset
	);
	const focus = countBefore(
		element,
		selection.focusNode,
		selection.focusOffset
	);

	if ( anchor === focus ) {
		return { start: focus };
	}

	if ( focus < anchor ) {
		return { start: focus, end: anchor, direction: 'b' };
	}

	return { start: anchor, end: focus, direction: 'f' };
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
		NodeFilter.SHOW_TEXT
	);
	let spot: { node: Node; offset: number } = { node: element, offset: 0 };
	let left = offset;
	let node = walker.nextNode();

	while ( node ) {
		const text = node.textContent ?? '';
		let index = 0;

		while ( index < text.length && left > 0 ) {
			if ( '\uFEFF' !== text[ index ] ) {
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
