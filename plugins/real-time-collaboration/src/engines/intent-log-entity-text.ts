/**
 * Internal dependencies
 */
import { ENTITY_ID } from './intent-log/document.js';
import { fieldToHtml, htmlToField } from './intent-log/rich-text.js';
import type {
	EngineDocument,
	EngineField,
	IntentEnvelope,
} from './intent-log/engine-types';

/*
 * The text fields of the post itself: the title, the excerpt, and the text
 * meta keys a plugin named. They merge letter by letter, the way a
 * paragraph does.
 *
 * The shared document keeps each as a text field of its own, outside the
 * blocks (`doc.entity`). A change to one travels as an `edit_text` edit
 * that names the reserved id `ENTITY_ID` where a block's edit names its
 * block:
 *
 *   { type: 'edit_text',
 *     payload: { syncId: '@entity', field: 'title',
 *                ops: [ { insert: 'Oh, ' } ] } }
 *
 * The server says which properties are text fields, and how each is
 * written, in the room's first document. Every other property is replaced
 * as a whole.
 */

export { ENTITY_ID };

/**
 * How a text field's value is written where it is stored.
 *
 * - `rich`: markup. `&amp;` is one letter and a tag is a format. The title.
 * - `plain`: taken letter for letter, as an `input` or a `textarea` holds
 *   it. The excerpt.
 */
export type TextKind = 'rich' | 'plain';

/** One text field of a document. */
export interface DocumentTextField {
	name: string;
	kind: TextKind;
	field: EngineField;
}

/**
 * How a text field of the document is written, when it is one.
 *
 * @param doc  The document.
 * @param name The property, for example `title` or `meta.subtitle`.
 * @return The kind, or null when the property is not a text field.
 */
export function textKindOf(
	doc: EngineDocument,
	name: string
): TextKind | null {
	const kind = doc.entity?.kinds[ name ];

	if (
		( 'rich' === kind || 'plain' === kind ) &&
		doc.entity?.fields[ name ]
	) {
		return kind;
	}

	return null;
}

/**
 * The document's text fields.
 *
 * @param doc The document.
 * @return The fields.
 */
export function textFieldsOf( doc: EngineDocument ): DocumentTextField[] {
	const fields: DocumentTextField[] = [];

	for ( const [ name, field ] of Object.entries(
		doc.entity?.fields ?? {}
	) ) {
		const kind = textKindOf( doc, name );

		if ( kind ) {
			fields.push( { name, kind, field } );
		}
	}

	return fields;
}

/**
 * A stored value as a text field.
 *
 * @param kind  How the value is written.
 * @param value The value.
 * @return The field.
 */
export function toTextField( kind: TextKind, value: string ): EngineField {
	if ( 'rich' === kind ) {
		return htmlToField( value );
	}

	// A text field in the browser holds a line break as one letter.
	return { text: value.replace( /\r\n/g, '\n' ), formats: [] };
}

/**
 * A text field as the value to store.
 *
 * @param kind  How the value is written.
 * @param field The field.
 * @return The value.
 */
export function toTextValue( kind: TextKind, field: EngineField ): string {
	if ( 'rich' === kind ) {
		return fieldToHtml( field );
	}

	return field.text;
}

/**
 * The value of one of the document's text fields, as it is stored.
 *
 * @param doc  The document.
 * @param name The property.
 * @return The value, or undefined when the property is not a text field.
 */
export function textValueOf(
	doc: EngineDocument,
	name: string
): string | undefined {
	const kind = textKindOf( doc, name );
	const field = doc.entity?.fields[ name ];

	if ( ! kind || ! field ) {
		return undefined;
	}

	return toTextValue( kind, field );
}

/**
 * Whether two fields hold the same text with the same formats.
 *
 * @param a A field.
 * @param b Another field.
 * @return Whether they are the same.
 */
export function isSameTextField( a: EngineField, b: EngineField ): boolean {
	const formatsOf = ( field: EngineField ) =>
		JSON.stringify(
			[ ...( field.formats ?? [] ) ]
				.map( ( { start, end, format } ) => [ start, end, format ] )
				.sort()
		);

	return a.text === b.text && formatsOf( a ) === formatsOf( b );
}

/**
 * The text field of the post an edit changes.
 *
 * @param intent An edit.
 * @return The property name, or null when the edit changes a block or a
 *         property that is not text.
 */
export function entityTextFieldOf( intent: IntentEnvelope ): string | null {
	const { syncId, field } = intent.payload;

	if (
		'edit_text' === intent.type &&
		ENTITY_ID === syncId &&
		'string' === typeof field
	) {
		return field;
	}

	return null;
}
