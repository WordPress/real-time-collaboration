/**
 * Internal dependencies
 */
import { ENTITY_ID } from '../engines/intent-log/document.js';
import {
	apply as applyOps,
	changeOps,
} from '../engines/intent-log/text-ops.js';
import type {
	EngineDocument,
	EngineField,
	TextOp,
} from '../engines/intent-log/engine-types';
import { diffFormats } from '../engines/intent-log-bridge';
import { toTextField, type TextKind } from '../engines/intent-log-entity-text';
import type { CapturedIntent } from './capture';
import { findTextChange } from './text-change';

/*
 * The post's text fields (src/engines/intent-log-entity-text.ts), seen
 * from the editor: a new value of one becomes `edit_text` edits.
 */

export {
	isSameTextField,
	textFieldsOf,
	textKindOf,
	toTextField,
	toTextValue,
	type TextKind,
} from '../engines/intent-log-entity-text';

/**
 * Turns a new value of one of the document's text fields into edits.
 *
 * @param doc   The document the editor shows.
 * @param name  The text field.
 * @param kind  How its value is written.
 * @param value The new value.
 * @return The edits, in order.
 */
export function captureTextField(
	doc: EngineDocument,
	name: string,
	kind: TextKind,
	value: string
): CapturedIntent[] {
	const current = doc.entity?.fields[ name ] ?? { text: '', formats: [] };
	const next = toTextField( kind, value );
	const intents: CapturedIntent[] = [];
	// The field as the edits so far leave it.
	const after: EngineField = {
		text: current.text,
		formats: [ ...( current.formats ?? [] ) ],
	};
	const editText = ( ops: TextOp[] ) => {
		if ( ops.length > 0 ) {
			applyOps( after, ops );
			intents.push( {
				type: 'edit_text',
				payload: { syncId: ENTITY_ID, field: name, ops },
			} );
		}
	};
	const { change } = findTextChange( current.text, next.text );

	if ( change ) {
		editText(
			changeOps(
				change.start,
				change.removed.length,
				change.inserted,
				next,
				current
			)
		);
	}

	// The formats the text edit did not bring along.
	if ( after.text === next.text ) {
		for ( const intent of diffFormats( after, next, ENTITY_ID, name ) ) {
			intents.push( intent );
		}
	}

	return intents;
}
