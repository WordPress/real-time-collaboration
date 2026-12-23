/**
 * WordPress dependencies
 */
import { select, subscribe } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { getCanvasDocument } from '../awareness/ui/canvas-styles';
import { typingQuietIn } from '../review/typing-hold';
import type { EditorBlock } from './gutenberg-contract';

/*
 * What the provider reads from the editor page besides the edit batches
 * core-data hands it: one block by its clientId, whether the person is
 * typing in a block, whether text is being composed with an input method,
 * and whether the person left the blocks.
 *
 * None of this reads the post's content to find an edit. Edits come from
 * the batches only.
 */

/**
 * Whether a value is an editor block.
 *
 * @param value Any value.
 * @return Whether it has a clientId, a name, attributes and children.
 */
function isEditorBlock( value: unknown ): value is EditorBlock {
	return (
		!! value &&
		'object' === typeof value &&
		'clientId' in value &&
		'name' in value &&
		'attributes' in value &&
		'innerBlocks' in value &&
		'string' === typeof value.clientId &&
		'string' === typeof value.name &&
		Array.isArray( value.innerBlocks )
	);
}

/**
 * Reads one block from the block editor.
 *
 * @param clientId The block's clientId.
 * @return The block, or undefined when the editor does not hold it.
 */
export function readEditorBlock( clientId: string ): EditorBlock | undefined {
	// The selectors of a store named by text are not typed.
	const block: unknown =
		select( 'core/block-editor' )?.getBlock?.( clientId );

	if ( isEditorBlock( block ) ) {
		return block;
	}

	return undefined;
}

/**
 * Whether the person typed in a block a moment ago.
 *
 * @param clientId The block's clientId.
 * @return Whether the typing in the block has not paused yet.
 */
export function isTypingIn( clientId: string ): boolean {
	return typingQuietIn( clientId, Date.now() ) > 0;
}

/**
 * Watches for the moment nothing in the blocks is selected any more: the
 * person clicked the title or the empty canvas, or opened the code editor.
 *
 * The block editor reports every other selection change to core-data, and
 * the provider gets it as a batch. It does not report this one.
 *
 * An edit can clear the selection for a moment before it sets the next
 * one, so the store is read again in a later task.
 *
 * @param listener Called each time the person left the blocks.
 */
export function watchDeselect( listener: () => void ): void {
	const hasSelection = (): boolean =>
		!! select( 'core/block-editor' )?.getSelectionStart?.()?.clientId;
	let hadSelection = hasSelection();
	let waiting = false;

	const check = () => {
		waiting = false;

		if ( hadSelection && ! hasSelection() ) {
			hadSelection = false;
			listener();
		}
	};

	subscribe( () => {
		if ( hasSelection() ) {
			hadSelection = true;
		} else if ( hadSelection && ! waiting ) {
			waiting = true;
			setTimeout( check, 0 );
		}
	}, 'core/block-editor' );
}

/**
 * Calls back once for every document the editor lives in: the page, and
 * the editor canvas.
 *
 * The canvas is a frame with a document of its own, which can be replaced
 * while the page lives. So every change in the editor's stores is taken as
 * a moment to look for it again.
 *
 * @param found Called with each document, once.
 */
export function watchEditorDocuments( found: ( doc: Document ) => void ): void {
	const known = new WeakSet< Document >();
	const look = () => {
		for ( const doc of [ document, getCanvasDocument() ] ) {
			if ( ! known.has( doc ) ) {
				known.add( doc );
				found( doc );
			}
		}
	};

	look();
	subscribe( look );
}

/**
 * The element the person is in. In the editor canvas, which is a frame,
 * the page only knows that the frame has focus.
 *
 * It stays the same while another window is in front, so a caret does not
 * go away when its owner looks at something else.
 *
 * @return The element, or null.
 */
export function getFocusedElement(): Element | null {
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

let composing = false;

/**
 * Listens for text composition in a document.
 *
 * @param doc The page's document, or the document of the editor canvas.
 */
function watchDocument( doc: Document ): void {
	doc.addEventListener(
		'compositionstart',
		() => {
			composing = true;
		},
		true
	);
	doc.addEventListener(
		'compositionend',
		() => {
			composing = false;
		},
		true
	);
}

/**
 * Starts watching for text composition (typing with an input method, as
 * for Japanese or Chinese). The editor does not report composed text
 * until it is committed.
 */
export function watchComposition(): void {
	watchEditorDocuments( watchDocument );
}

/**
 * Whether text is being composed with an input method right now.
 *
 * @return Whether a composition is under way.
 */
export function isComposing(): boolean {
	return composing;
}
