/**
 * Internal dependencies
 */
import { ENTITY_ID } from '../engines/intent-log/document.js';
import {
	adjust,
	apply as applyOps,
	changeOps,
	overlaps,
} from '../engines/intent-log/text-ops.js';
import { payloadPartIntents } from '../engines/intent-log/text-slices.js';
import type {
	EngineDocument,
	EngineField,
	IntentEnvelope,
	TextOp,
} from '../engines/intent-log/engine-types';
import { diffFormats } from '../engines/intent-log-bridge';
import { movePlaceThroughRow } from '../engines/intent-log-carets';
import { toTextField, type TextKind } from '../engines/intent-log-entity-text';
import type { CapturedIntent } from './capture';
import { findTextChange, type CaretHint, type TextChange } from './text-change';
import type { TextSelection } from './text-offset';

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
 * What a text field's element shows when it is behind the document: an
 * element that keeps its own copy of the value while the person is in it
 * (the excerpt's box writes the post only when the person leaves it).
 */
export interface StaleText {
	/** The document the element last showed. */
	seq: number;
	/** Where the selection will be once the pending write runs. */
	pending?: TextSelection;
	/** The text the element shows. */
	text: string;
	/**
	 * The edits to this field the document has and the element does not
	 * show, in order.
	 */
	edits: TextOp[][];
}

/**
 * The edits a row makes to one of the document's text fields.
 *
 * @param row  A stored row.
 * @param name The text field.
 * @return The steps of each edit, in order. Empty when the row does not
 *         touch the field.
 */
export function textFieldEdits(
	row: IntentEnvelope,
	name: string
): TextOp[][] {
	let parts = [ row ];

	if ( row.payloadParts ) {
		parts = payloadPartIntents( row );
	}

	const edits: TextOp[][] = [];

	for ( const { type, payload } of parts ) {
		if (
			'edit_text' === type &&
			ENTITY_ID === payload.syncId &&
			name === payload.field &&
			Array.isArray( payload.ops )
		) {
			edits.push( payload.ops );
		}
	}

	return edits;
}

/**
 * How much text a change removes and inserts.
 *
 * @param change The change, or null for none.
 * @return The number of UTF-16 units.
 */
function changeSize( change: TextChange | null ): number {
	if ( ! change ) {
		return 0;
	}

	return change.removed.length + change.inserted.length;
}

/**
 * The change a person made in an element that was behind the document,
 * placed on the document's text.
 *
 *   The element shows:   "Hello world"
 *   The document holds:  "Hello world!"      (someone added the "!")
 *   The person leaves the element with "Oh, Hello world".
 *   Their change is:     insert "Oh, " at 0
 *   On the document:     "Oh, Hello world!"
 *
 * Comparing the document's text with the element's value would read the
 * missing "!" as removed by this person.
 *
 * @param stale    What the element showed.
 * @param current  The document's field.
 * @param original The steps on the text the element showed.
 * @return The steps on the document's text, or null if they cannot be
 *         placed safely. The engine must then work from the old document.
 */
function staleChangeOps(
	stale: StaleText,
	current: EngineField,
	original: TextOp[]
): TextOp[] | null {
	let ops = original;

	for ( const theirs of stale.edits ) {
		if ( overlaps( ops, theirs ) ) {
			return null;
		}

		ops = adjust( ops, theirs, true );
	}

	// Confirm the steps fit the document's text.
	const trial: EngineField = {
		text: current.text,
		formats: [ ...( current.formats ?? [] ) ],
	};

	if ( ops.length > 0 && applyOps( trial, ops ) ) {
		return null;
	}

	return ops;
}

/** The edits that bring a text field to a new value. */
export interface CapturedTextField {
	intents: CapturedIntent[];
	/**
	 * True when the document's text is not the element's value after the
	 * edits, so the editor has to be brought to the document.
	 */
	editorIsBehind: boolean;
}

/**
 * Turns a new value of one of the document's text fields into edits.
 *
 * @param doc           The document the editor shows.
 * @param name          The text field.
 * @param kind          How its value is written.
 * @param value         The new value.
 * @param options       What is known about the edit.
 * @param options.hint  What the selection says about it.
 * @param options.stale What the field's element showed, when it was behind
 *                      the document.
 * @return The edits, in order.
 */
export function captureTextField(
	doc: EngineDocument,
	name: string,
	kind: TextKind,
	value: string,
	options: { hint?: CaretHint; stale?: StaleText } = {}
): CapturedTextField {
	const current = doc.entity?.fields[ name ] ?? { text: '', formats: [] };
	const next = toTextField( kind, value );
	const { hint = {}, stale } = options;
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
	const { change } = findTextChange( current.text, next.text, hint );

	// Before the caret timer runs, a keystroke in the focused field
	// edits the new value. A field saving on blur has no caret.
	const typingBeforeWrite = stale?.pending && undefined !== hint.after;
	if ( stale && ! typingBeforeWrite && stale.text !== current.text ) {
		const fromStale = findTextChange( stale.text, next.text, hint ).change;
		const original = fromStale
			? changeOps(
					fromStale.start,
					fromStale.removed.length,
					fromStale.inserted
			  )
			: [];
		const ops = staleChangeOps( stale, current, original );

		if ( ! ops && change ) {
			// The edit overlaps a row the element never showed. Give the
			// engine the original offsets so it can hold the edit for review.
			intents.push( {
				type: 'edit_text',
				baseSeq: stale.seq,
				payload: { syncId: ENTITY_ID, field: name, ops: original },
			} );
			return { intents, editorIsBehind: true };
		}

		// The smaller change is the one the person made. An element that
		// shows the document's text after all gives the smaller change
		// from that text.
		if ( ops && changeSize( fromStale ) < changeSize( change ) ) {
			editText( ops );

			return { intents, editorIsBehind: true };
		}
	}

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

	return { intents, editorIsBehind: false };
}

/**
 * Moves the selection in the element of a text field through rows the
 * element is about to show: someone else's typing in front of the caret
 * pushes it along, so it stays at the same letter.
 *
 * @param selection The selection in the text the element shows.
 * @param rows      The rows, each as it applies on top of that text.
 * @param name      The text field.
 * @return The selection in the text after the rows.
 */
export function moveTextSelection(
	selection: TextSelection,
	rows: IntentEnvelope[],
	name: string
): TextSelection {
	const move = ( offset: number, stayBefore: boolean ): number =>
		rows.reduce(
			( place, row ) => movePlaceThroughRow( place, row, stayBefore ),
			{ syncId: ENTITY_ID, field: name, offset }
		).offset;

	if ( undefined === selection.end ) {
		// Text put in exactly at the caret goes behind it.
		return { start: move( selection.start, true ) };
	}

	// A range does not grow by text put in at either of its ends.
	const start = move( selection.start, false );
	const end = move( selection.end, true );

	if ( start >= end ) {
		return { start: end };
	}

	return { ...selection, start, end };
}
