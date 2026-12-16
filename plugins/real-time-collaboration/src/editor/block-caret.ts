/**
 * Internal dependencies
 */
import { getCanvasDocument } from '../awareness/ui/canvas-styles';
import { getFocusedElement, watchEditorDocuments } from './editor-state';
import { RICH_TEXT_FIELD_ATTRIBUTE } from './gutenberg-contract';
import { readTextSelection } from './text-offset';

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
 * A block selected from the list view or the toolbar is selected as a
 * whole, even when an old caret is still in its text. The focus is outside
 * the canvas then.
 *
 * @param field The text's element.
 * @return Whether it does.
 */
function isEditing( field: HTMLElement ): boolean {
	const focused = getFocusedElement();

	return (
		'true' === field.getAttribute( 'contenteditable' ) &&
		!! focused?.contains( field ) &&
		'true' === focused.getAttribute( 'contenteditable' )
	);
}

/**
 * Reads the caret in a block from the browser's own selection.
 *
 * @param clientId The block's editor id.
 * @return The caret, or null when the person is in none of its texts, or
 *         has text selected.
 */
function readBlockCaret( clientId: string ): BlockCaret | null {
	const doc = getCanvasDocument();
	const node = doc.defaultView?.getSelection()?.anchorNode ?? null;
	const field = Array.from(
		doc.querySelectorAll< HTMLElement >(
			`[${ RICH_TEXT_FIELD_ATTRIBUTE }]`
		)
	).find( ( element ) => element.contains( node ) );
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

	const caret = readTextSelection( field );

	if ( ! caret || undefined !== caret.end ) {
		return null;
	}

	return { attributeKey, offset: caret.start };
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
