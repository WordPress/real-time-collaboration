/**
 * Internal dependencies
 */
import { selectStore } from '../../awareness/post-awareness';
import {
	SETTINGS_FIELD,
	type EditorPrivateSelectors,
} from '../gutenberg-contract';
import { unlockEditor } from '../lock-unlock';
import { textElementOf } from '../text-offset';

/*
 * The post's fields in the editor's own settings panel.
 *
 * The editor draws that panel from a list of the post's fields. Each field
 * is a row with the field's label and its value, and a button in the row
 * opens a box to edit the field. Nothing on a row or a box names its
 * field, and nobody who could mark it (registry.ts) wrote it. Both show
 * the field's label, and the editor says which field has which label. So
 * a row and a box are matched to their field by the label they show.
 *
 * A field is known here by the name the editor's list gives it. For the
 * excerpt that is `excerpt`, the name the shared document has for it too.
 */

interface EditorSelectors {
	getCurrentPostType: () => string | undefined;
}

/**
 * The label of each field of the post the editor has open.
 *
 * @return The field of each label. A label two fields share is left out:
 *         it does not tell them apart.
 */
function fieldsByLabel(): Map< string, string > {
	const editor = selectStore< EditorSelectors >( 'core/editor' );
	const postType = editor?.getCurrentPostType();
	const byLabel = new Map< string, string >();

	if ( ! editor || ! postType ) {
		return byLabel;
	}

	let fields;

	try {
		fields = unlockEditor< EditorPrivateSelectors >(
			editor
		).getEntityFields?.( 'postType', postType );
	} catch {
		// This Gutenberg has no private selectors to open.
		return byLabel;
	}

	const shared = new Set< string >();

	for ( const { id, label } of fields ?? [] ) {
		if ( ! label ) {
			continue;
		}

		if ( byLabel.has( label ) ) {
			shared.add( label );
		}

		byLabel.set( label, id );
	}

	shared.forEach( ( label ) => byLabel.delete( label ) );

	return byLabel;
}

/**
 * The label an element shows.
 *
 * @param element The row or the box.
 * @param label   Where the label is in it.
 * @return The label, or an empty text.
 */
function labelIn( element: Element, label: string ): string {
	return element.querySelector( label )?.textContent?.trim() ?? '';
}

/** A field's box in the settings panel, open on this page. */
export interface OpenPanelField {
	/** The field, by the name the editor's list gives it. */
	field: string;
	box: HTMLElement;
}

/**
 * The open box an element is in, and the field the box edits.
 *
 * @param element The element, usually the one that has focus.
 * @return The box, or null when the element is in none.
 */
export function panelFieldOf( element: Element ): OpenPanelField | null {
	const box = element.closest< HTMLElement >( SETTINGS_FIELD.box );

	if ( ! box ) {
		return null;
	}

	const field = fieldsByLabel().get(
		labelIn( box, SETTINGS_FIELD.boxLabel )
	);

	if ( ! field ) {
		return null;
	}

	return { field, box };
}

/**
 * Finds where this page shows a field of the settings panel.
 *
 * @param field The field.
 * @return The text field in the field's open box when there is one, as
 *         that is where this tab's person would type. Or else the label
 *         in the field's row. Null when the panel does not show the field.
 */
export function findPanelField( field: string ): HTMLElement | null {
	// Asked first: on a page without the panel, the editor is not asked
	// for its list of fields.
	const boxes = document.querySelectorAll< HTMLElement >(
		SETTINGS_FIELD.box
	);
	const labels = document.querySelectorAll< HTMLElement >(
		`${ SETTINGS_FIELD.row } ${ SETTINGS_FIELD.rowLabel }`
	);

	if ( 0 === boxes.length && 0 === labels.length ) {
		return null;
	}

	const byLabel = fieldsByLabel();

	for ( const box of boxes ) {
		if (
			field !== byLabel.get( labelIn( box, SETTINGS_FIELD.boxLabel ) )
		) {
			continue;
		}

		const text = textElementOf( box );

		if ( text ) {
			return text;
		}
	}

	for ( const label of labels ) {
		if ( field === byLabel.get( label.textContent?.trim() ?? '' ) ) {
			return label;
		}
	}

	return null;
}
