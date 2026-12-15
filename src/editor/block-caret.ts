/**
 * WordPress dependencies
 */
import { create } from '@wordpress/rich-text';

/**
 * Internal dependencies
 */
import { getCanvasDocument } from '../awareness/ui/canvas-styles';
import { watchEditorDocuments } from './editor-state';
import { RICH_TEXT_FIELD_ATTRIBUTE } from './gutenberg-contract';

/*
 * The caret in a block, read from the page.
 *
 * The editor normally says which letter the caret is at. After the first
 * click into a list item in Firefox it names only the block, until the
 * person types or clicks again. The browser already knows the letter then.
 *
 * This only reads. The editor's own selection stays as it is.
 */

/** A caret in one of a block's texts. */
export interface BlockCaret {
	/** The attribute that holds the text, for example `content`. */
	attributeKey: string;
	offset: number;
}

/** How live carets read the caret from the page. */
export interface BlockCaretSource {
	/**
	 * Reads the caret in a block.
	 *
	 * @param clientId The block's editor id.
	 * @return The caret, or null when the person is in none of its texts.
	 */
	read: ( clientId: string ) => BlockCaret | null;

	/**
	 * Watches for moves of the browser's own selection.
	 *
	 * @param listener Called after each move.
	 */
	watch: ( listener: () => void ) => void;
}

/**
 * Whether what the person types goes into a text: it has focus, or it is
 * in the editable element that has it.
 *
 * @param field The text's element.
 * @return Whether it does.
 */
function isEditing( field: HTMLElement ): boolean {
	const doc = field.ownerDocument;
	const focused = doc.activeElement;
	const frame = doc.defaultView?.frameElement;

	// A block selected from the list view or the toolbar is selected as a
	// whole, even when an old caret is still in its text.
	if ( frame && frame !== frame.ownerDocument.activeElement ) {
		return false;
	}

	return (
		'true' === field.getAttribute( 'contenteditable' ) &&
		!! focused?.contains( field ) &&
		'true' === focused.getAttribute( 'contenteditable' )
	);
}

/**
 * The text field a node is in.
 *
 * @param node The node, which can be the field's element itself.
 * @return The field's element, or null.
 */
function closestField( node: Node ): HTMLElement | null {
	let current: Node | null = node;

	while ( current ) {
		if (
			isElement( current ) &&
			current.hasAttribute( RICH_TEXT_FIELD_ATTRIBUTE )
		) {
			return current;
		}

		current = current.parentNode;
	}

	return null;
}

/**
 * Whether a node is an element. `instanceof` does not work here: the
 * canvas is a frame, with classes of its own.
 *
 * @param node The node.
 * @return Whether it is.
 */
function isElement( node: Node ): node is HTMLElement {
	return Node.ELEMENT_NODE === node.nodeType;
}

/**
 * Reads the caret in a block from the browser's own selection.
 *
 * @param clientId The block's editor id.
 * @return The caret, or null when the person is in none of its texts, or
 *         has text selected.
 */
function readBlockCaret( clientId: string ): BlockCaret | null {
	const selection = getCanvasDocument().defaultView?.getSelection();
	const node = selection?.anchorNode;

	if ( ! selection || ! node || ! selection.isCollapsed ) {
		return null;
	}

	const field = closestField( node );
	const attributeKey = field?.getAttribute( RICH_TEXT_FIELD_ATTRIBUTE );
	const block = field?.closest( '[data-block]' );

	if (
		! field ||
		! attributeKey ||
		clientId !== block?.getAttribute( 'data-block' ) ||
		! isEditing( field )
	) {
		return null;
	}

	// The editor's own count, in which a line break or an image in the
	// text is one letter.
	const { start } = create( {
		element: field,
		range: selection.getRangeAt( 0 ),
		__unstableIsEditableTree: true,
	} );

	if ( undefined === start ) {
		return null;
	}

	return { attributeKey, offset: start };
}

/** The caret as the page has it. */
export const blockCaret: BlockCaretSource = {
	read: readBlockCaret,
	watch: ( listener ) => {
		watchEditorDocuments( ( doc ) => {
			doc.addEventListener( 'selectionchange', listener );
		} );
	},
};
