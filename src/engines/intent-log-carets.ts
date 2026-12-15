/**
 * Internal dependencies
 */
import { isValid as isValidOps, movePosition } from './intent-log/text-ops.js';
import { payloadPartIntents } from './intent-log/text-slices.js';
import type { IntentEnvelope, TextOp } from './intent-log/engine-types';

/*
 * Carets: where other people are in the text.
 *
 * A caret travels as a place in the document the server last confirmed to
 * its sender, with the log position (`seq`) that document had. Stored rows
 * use the same coordinates, so every receiver can walk the caret through
 * the rows it holds after that position and land on the same letter.
 *
 *   Confirmed text:  "Hello world"       (seq 340)
 *   A types "abc" at the start, not answered yet.
 *   A's screen:      "abcHello| world"   caret at 8
 *   A sends:         offset 5, seq 340
 *   B holds rows up to 343. Rows 341 to 343 are A's "a", "b", "c".
 *   B walks 5 through them: 6, 7, 8, and draws the caret at 8.
 *
 * This file is the math only. It knows no editor and no transport. A caret
 * is never stored: see docs/protocol.md.
 */

/**
 * A place in a text: a block, one of its fields, and a position in it.
 */
export interface TextPlace {
	syncId: string;
	field: string;
	offset: number;
}

/** One end of a caret, as it travels. */
export interface CaretPosition {
	/** The block. */
	syncId: string;
	/** The text field of the block. */
	attributeKey: string;
	/** The position in the field's text, in the confirmed document. */
	offset: number;
	/** The log position the confirmed document had. */
	seq: number;
	/** The tab that sent the caret (its `authorTabId`). */
	author: string;
	/**
	 * Set on the first end of a range. Text that someone else puts in
	 * exactly here goes in front of this end, so the range does not grow
	 * around it.
	 */
	rangeStart?: true;
}

/** A whole block, as it travels. */
export interface CaretBlockPosition {
	syncId: string;
}

/** A caret in a text. */
export interface CaretCursor {
	type: 'cursor';
	cursorPosition: CaretPosition;
}

/** A selected block. */
export interface CaretWholeBlock {
	type: 'whole-block';
	blockPosition: CaretBlockPosition;
}

/** One end of a range across blocks. */
export type CaretEndpoint = CaretCursor | CaretWholeBlock;

/** Which end of a range holds the caret: `f` the last, `b` the first. */
export type CaretDirection = 'f' | 'b';

/**
 * What a person has selected. The outer names are the ones Gutenberg's
 * overlay reads. The content of each position is the plugin's own.
 */
export type CaretSelection =
	| { type: 'none' }
	| CaretCursor
	| {
			type: 'selection-in-one-block';
			cursorStartPosition: CaretPosition;
			cursorEndPosition: CaretPosition;
			selectionDirection?: CaretDirection;
	  }
	| {
			type: 'selection-in-multiple-blocks';
			startEndpoint: CaretEndpoint;
			endEndpoint: CaretEndpoint;
			selectionDirection?: CaretDirection;
	  }
	| CaretWholeBlock;

/** The caret message's content. */
export interface CaretState {
	selection: CaretSelection;
}

/** A stored row with the log position the document has once it applied. */
export interface SeqRow {
	seq: number;
	intent: IntentEnvelope;
}

/** The longest block id, field name or author id a caret may carry. */
const MAX_NAME_LENGTH = 200;

/**
 * Whether a row's payload names the place's block and field.
 *
 * @param place   The place.
 * @param payload The row's payload.
 * @param syncId  The block id the payload names.
 * @return Whether they are the same text.
 */
function isSameText(
	place: TextPlace,
	payload: Record< string, unknown >,
	syncId: unknown
): boolean {
	return syncId === place.syncId && payload.field === place.field;
}

/**
 * Moves a place in a text forward through one row.
 *
 * @param place       The place, in the document before the row.
 * @param row         The row.
 * @param stayBefore  When the row inserts text exactly at the place: true
 *                    keeps the place in front of that text.
 * @param followSplit When the row splits the block exactly at the place:
 *                    true moves the place to the start of the new block.
 *                    This is what Enter does to the caret of the person
 *                    who pressed it.
 * @return The place in the document after the row.
 */
export function movePlaceThroughRow(
	place: TextPlace,
	row: IntentEnvelope,
	stayBefore: boolean,
	followSplit = false
): TextPlace {
	if ( row.payloadParts ) {
		// One part per block and field. At most one touches the place.
		return payloadPartIntents( row ).reduce(
			( moved, part ) =>
				movePlaceThroughRow( moved, part, stayBefore, followSplit ),
			place
		);
	}

	const payload: Record< string, unknown > = row.payload;

	switch ( row.type ) {
		case 'edit_text': {
			if (
				! isSameText( place, payload, payload.syncId ) ||
				! isValidOps( payload.ops )
			) {
				return place;
			}

			return {
				...place,
				offset: movePosition( payload.ops, place.offset, stayBefore ),
			};
		}

		case 'split_block': {
			const cut = Number( payload.offset );
			const isBehindCut =
				place.offset > cut || ( followSplit && place.offset === cut );

			// A place exactly at the cut stays at the end of the first
			// block, unless it follows the split.
			if (
				! isSameText( place, payload, payload.syncId ) ||
				'string' !== typeof payload.newSyncId ||
				! isBehindCut
			) {
				return place;
			}

			return {
				...place,
				syncId: payload.newSyncId,
				offset: place.offset - cut,
			};
		}

		case 'merge_blocks': {
			if (
				! isSameText( place, payload, payload.absorbedId ) ||
				'string' !== typeof payload.survivorId
			) {
				return place;
			}

			return {
				...place,
				syncId: payload.survivorId,
				offset: place.offset + Number( payload.joinOffset ),
			};
		}

		case 'set_text': {
			if (
				! isSameText( place, payload, payload.syncId ) ||
				'string' !== typeof payload.newText
			) {
				return place;
			}

			// The whole text was replaced. No letter around the place is
			// left to follow.
			return {
				...place,
				offset: Math.min( place.offset, payload.newText.length ),
			};
		}

		default:
			return place;
	}
}

/**
 * The position a place had before a text edit.
 *
 * A position inside text the edit put in, or right behind it, was where
 * that text went in. Walking that answer forward again, as the caret of
 * the person who made the edit, gives the end of the new text.
 *
 * @param ops   The edit.
 * @param index The position, in the text after the edit.
 * @return The position in the text before the edit.
 */
function positionBefore( ops: TextOp[], index: number ): number {
	let before = 0;
	let after = 0;

	for ( const op of ops ) {
		if ( 'retain' in op ) {
			if ( index <= after + op.retain ) {
				return before + ( index - after );
			}

			before += op.retain;
			after += op.retain;
		} else if ( 'insert' in op ) {
			if ( index <= after + op.insert.length ) {
				return before;
			}

			after += op.insert.length;
		} else {
			before += op.delete;
		}
	}

	return before + ( index - after );
}

/**
 * Moves a place in a text backward through one row: the reverse of
 * `movePlaceThroughRow`.
 *
 * @param place The place, in the document after the row.
 * @param row   The row.
 * @return The place in the document before the row.
 */
export function unmovePlaceThroughRow(
	place: TextPlace,
	row: IntentEnvelope
): TextPlace {
	if ( row.payloadParts ) {
		return payloadPartIntents( row ).reduceRight(
			( moved, part ) => unmovePlaceThroughRow( moved, part ),
			place
		);
	}

	const payload: Record< string, unknown > = row.payload;

	switch ( row.type ) {
		case 'edit_text': {
			if (
				! isSameText( place, payload, payload.syncId ) ||
				! isValidOps( payload.ops )
			) {
				return place;
			}

			return {
				...place,
				offset: positionBefore( payload.ops, place.offset ),
			};
		}

		case 'split_block': {
			// A place in the new block was behind the cut of the first.
			if (
				! isSameText( place, payload, payload.newSyncId ) ||
				'string' !== typeof payload.syncId
			) {
				return place;
			}

			return {
				...place,
				syncId: payload.syncId,
				offset: place.offset + Number( payload.offset ),
			};
		}

		case 'merge_blocks': {
			const join = Number( payload.joinOffset );

			// A place behind the join was in the block that went away.
			if (
				! isSameText( place, payload, payload.survivorId ) ||
				'string' !== typeof payload.absorbedId ||
				place.offset <= join
			) {
				return place;
			}

			return {
				...place,
				syncId: payload.absorbedId,
				offset: place.offset - join,
			};
		}

		// A replaced text (`set_text`) does not say what it replaced, so
		// the place keeps its position.
		default:
			return place;
	}
}

/**
 * The place of a caret position.
 *
 * @param position The position.
 * @return The place.
 */
export function placeOf( position: CaretPosition ): TextPlace {
	return {
		syncId: position.syncId,
		field: position.attributeKey,
		offset: position.offset,
	};
}

/**
 * Moves a place through one stored row, as the caret of one person.
 *
 * - Someone else's row that inserts exactly at the caret: the caret stays
 *   in front of it. The first end of a range moves past it, so a range
 *   does not grow.
 * - The person's own row: the caret follows it. Typing puts the caret
 *   behind the new letter, and Enter puts it at the start of the new block.
 *
 * @param place    The place.
 * @param row      The row.
 * @param position The caret position the place came from.
 * @return The place after the row.
 */
function moveCaretPlace(
	place: TextPlace,
	row: IntentEnvelope,
	position: Pick< CaretPosition, 'author' | 'rangeStart' >
): TextPlace {
	if ( row.authorTabId === position.author ) {
		return movePlaceThroughRow( place, row, false, true );
	}

	return movePlaceThroughRow( place, row, true !== position.rangeStart );
}

/**
 * Moves a caret position forward through stored rows. A row at or below
 * the position's own `seq` is part of the document the position was
 * measured in already, and is skipped.
 *
 * @param position The position.
 * @param rows     The rows, in order.
 * @return The position after the rows, with the last row's `seq`. The same
 *         object when no row was newer.
 */
export function advancePosition(
	position: CaretPosition,
	rows: SeqRow[]
): CaretPosition {
	let place = placeOf( position );
	let seq = position.seq;

	for ( const row of rows ) {
		if ( row.seq <= seq ) {
			continue;
		}

		place = moveCaretPlace( place, row.intent, position );
		seq = row.seq;
	}

	if ( seq === position.seq ) {
		return position;
	}

	return {
		...position,
		syncId: place.syncId,
		attributeKey: place.field,
		offset: place.offset,
		seq,
	};
}

/**
 * Applies a function to one end of a range across blocks.
 *
 * @param endpoint The end.
 * @param change   The function.
 * @return The end, changed. The same object when nothing changed.
 */
function mapEndpoint(
	endpoint: CaretEndpoint,
	change: ( position: CaretPosition ) => CaretPosition
): CaretEndpoint {
	if ( 'cursor' !== endpoint.type ) {
		return endpoint;
	}

	const cursorPosition = change( endpoint.cursorPosition );

	if ( cursorPosition === endpoint.cursorPosition ) {
		return endpoint;
	}

	return { type: 'cursor', cursorPosition };
}

/**
 * Applies a function to every text position of a selection.
 *
 * @param selection The selection.
 * @param change    The function.
 * @return The selection, changed. The same object when nothing changed.
 */
function mapSelection(
	selection: CaretSelection,
	change: ( position: CaretPosition ) => CaretPosition
): CaretSelection {
	switch ( selection.type ) {
		case 'cursor': {
			const cursorPosition = change( selection.cursorPosition );

			if ( cursorPosition === selection.cursorPosition ) {
				return selection;
			}

			return { ...selection, cursorPosition };
		}

		case 'selection-in-one-block': {
			const cursorStartPosition = change( selection.cursorStartPosition );
			const cursorEndPosition = change( selection.cursorEndPosition );

			if (
				cursorStartPosition === selection.cursorStartPosition &&
				cursorEndPosition === selection.cursorEndPosition
			) {
				return selection;
			}

			return { ...selection, cursorStartPosition, cursorEndPosition };
		}

		case 'selection-in-multiple-blocks': {
			const startEndpoint = mapEndpoint(
				selection.startEndpoint,
				change
			);
			const endEndpoint = mapEndpoint( selection.endEndpoint, change );

			if (
				startEndpoint === selection.startEndpoint &&
				endEndpoint === selection.endEndpoint
			) {
				return selection;
			}

			return { ...selection, startEndpoint, endEndpoint };
		}

		default:
			return selection;
	}
}

/**
 * Gives a range the type that matches where its two ends are. A row can
 * split the block a range is in, or join the two blocks a range spans.
 *
 * @param selection The selection.
 * @return The selection, with its type put right.
 */
function withMatchingType( selection: CaretSelection ): CaretSelection {
	if ( 'selection-in-one-block' === selection.type ) {
		const { cursorStartPosition: start, cursorEndPosition: end } =
			selection;

		if ( start.syncId === end.syncId ) {
			return selection;
		}

		const spread: CaretSelection = {
			type: 'selection-in-multiple-blocks',
			startEndpoint: { type: 'cursor', cursorPosition: start },
			endEndpoint: { type: 'cursor', cursorPosition: end },
		};

		if ( selection.selectionDirection ) {
			spread.selectionDirection = selection.selectionDirection;
		}

		return spread;
	}

	if ( 'selection-in-multiple-blocks' === selection.type ) {
		const { startEndpoint: start, endEndpoint: end } = selection;

		if (
			'cursor' !== start.type ||
			'cursor' !== end.type ||
			start.cursorPosition.syncId !== end.cursorPosition.syncId ||
			start.cursorPosition.attributeKey !==
				end.cursorPosition.attributeKey
		) {
			return selection;
		}

		const joined: CaretSelection = {
			type: 'selection-in-one-block',
			cursorStartPosition: start.cursorPosition,
			cursorEndPosition: end.cursorPosition,
		};

		if ( selection.selectionDirection ) {
			joined.selectionDirection = selection.selectionDirection;
		}

		return joined;
	}

	return selection;
}

/**
 * Moves a caret forward through stored rows (see `advancePosition`).
 *
 * @param state The caret.
 * @param rows  The rows, in order.
 * @return The caret after the rows. The same object when no row was newer.
 */
export function advanceCaret( state: CaretState, rows: SeqRow[] ): CaretState {
	const selection = mapSelection( state.selection, ( position ) =>
		advancePosition( position, rows )
	);

	if ( selection === state.selection ) {
		return state;
	}

	return { selection: withMatchingType( selection ) };
}

/**
 * Whether two carets are the same, stamp included.
 *
 * @param a A caret, or none.
 * @param b Another caret, or none.
 * @return Whether they are the same.
 */
export function areCaretsEqual(
	a: CaretState | null | undefined,
	b: CaretState | null | undefined
): boolean {
	// Both are written by `readCaretState`, or built in the same key order.
	return JSON.stringify( a ?? null ) === JSON.stringify( b ?? null );
}

/**
 * What a sender needs to turn a place on its screen into a place in the
 * confirmed document.
 */
export interface SenderWalk {
	/**
	 * What the editor has not shown yet, in order, each as it applies on
	 * top of what the editor shows.
	 */
	unshown: IntentEnvelope[];
	/**
	 * The tab's own edits the server has not answered, in the order they
	 * apply on top of the confirmed document.
	 */
	unanswered: IntentEnvelope[];
}

/**
 * Turns a place on the sender's screen into a place in the confirmed
 * document: forward through what the editor has not shown, then backward
 * through the tab's own unanswered edits, newest first.
 *
 * @param place      The place the editor reported.
 * @param walk       The rows around it.
 * @param rangeStart Whether the place is the first end of a range.
 * @return The place in the confirmed document.
 */
export function placeInConfirmed(
	place: TextPlace,
	walk: SenderWalk,
	rangeStart = false
): TextPlace {
	const shown = walk.unshown.reduce(
		( moved, row ) => movePlaceThroughRow( moved, row, ! rangeStart ),
		place
	);

	return walk.unanswered.reduceRight(
		( moved, row ) => unmovePlaceThroughRow( moved, row ),
		shown
	);
}

/**
 * What a receiver needs to turn a caret position into a place on its own
 * screen.
 */
export interface ReceiverWalk extends SenderWalk {
	/** The log position the receiver's confirmed document has. */
	seq: number;
	/** The lowest log position the receiver still holds rows above. */
	floor: number;
	/**
	 * The rows the receiver holds above a log position, in order, each
	 * with the position the document has once it applied.
	 */
	logSince: ( seq: number ) => SeqRow[];
}

/**
 * Turns a caret position into a place on the receiver's screen: through
 * the stored rows after its `seq`, through the receiver's own unanswered
 * edits, and back through what the receiver's editor has not shown.
 *
 * A position the receiver cannot walk is used as it is: one stamped above
 * the rows the receiver has, or below the rows it still holds.
 *
 * @param position The position.
 * @param walk     The rows around it.
 * @return The place in the document the receiver's editor shows.
 */
export function placeOnScreen(
	position: CaretPosition,
	walk: ReceiverWalk
): TextPlace {
	let place = placeOf( position );

	if ( position.seq >= walk.floor && position.seq < walk.seq ) {
		const moved = advancePosition(
			position,
			walk.logSince( position.seq )
		);

		place = placeOf( moved );
	}

	// The receiver's own edits are someone else's to this caret.
	place = walk.unanswered.reduce(
		( moved, row ) =>
			movePlaceThroughRow( moved, row, true !== position.rangeStart ),
		place
	);

	return walk.unshown.reduceRight(
		( moved, row ) => unmovePlaceThroughRow( moved, row ),
		place
	);
}

/**
 * Reads a name a caret carries: a block id, a field or an author.
 *
 * @param value Any value.
 * @return The name, or null when it is not a usable one.
 */
function readName( value: unknown ): string | null {
	if (
		'string' !== typeof value ||
		'' === value ||
		value.length > MAX_NAME_LENGTH
	) {
		return null;
	}

	return value;
}

/**
 * Reads a count a caret carries: an offset or a log position.
 *
 * @param value Any value.
 * @return The count, or null when it is not a whole number from 0 up.
 */
function readCount( value: unknown ): number | null {
	if ( 'number' !== typeof value || ! Number.isSafeInteger( value ) ) {
		return null;
	}

	if ( value < 0 ) {
		return null;
	}

	return value;
}

/**
 * Whether a value is an object with named members.
 *
 * @param value Any value.
 * @return Whether it is one.
 */
function isRecord( value: unknown ): value is Record< string, unknown > {
	return !! value && 'object' === typeof value && ! Array.isArray( value );
}

/**
 * Reads one text position of a received caret.
 *
 * @param value Any value.
 * @return The position, or null when it is malformed.
 */
function readPosition( value: unknown ): CaretPosition | null {
	if ( ! isRecord( value ) ) {
		return null;
	}

	const syncId = readName( value.syncId );
	const attributeKey = readName( value.attributeKey );
	const offset = readCount( value.offset );
	const seq = readCount( value.seq );
	const author = readName( value.author );

	if (
		null === syncId ||
		null === attributeKey ||
		null === offset ||
		null === seq ||
		null === author
	) {
		return null;
	}

	const position: CaretPosition = {
		syncId,
		attributeKey,
		offset,
		seq,
		author,
	};

	if ( true === value.rangeStart ) {
		position.rangeStart = true;
	}

	return position;
}

/**
 * Reads a whole-block position of a received caret.
 *
 * @param value Any value.
 * @return The position, or null when it is malformed.
 */
function readBlockPosition( value: unknown ): CaretBlockPosition | null {
	if ( ! isRecord( value ) ) {
		return null;
	}

	const syncId = readName( value.syncId );

	if ( null === syncId ) {
		return null;
	}

	return { syncId };
}

/**
 * Reads one end of a range across blocks.
 *
 * @param value Any value.
 * @return The end, or null when it is malformed.
 */
function readEndpoint( value: unknown ): CaretEndpoint | null {
	if ( ! isRecord( value ) ) {
		return null;
	}

	if ( 'cursor' === value.type ) {
		const cursorPosition = readPosition( value.cursorPosition );

		if ( ! cursorPosition ) {
			return null;
		}

		return { type: 'cursor', cursorPosition };
	}

	if ( 'whole-block' === value.type ) {
		const blockPosition = readBlockPosition( value.blockPosition );

		if ( ! blockPosition ) {
			return null;
		}

		return { type: 'whole-block', blockPosition };
	}

	return null;
}

/**
 * Reads the direction of a range.
 *
 * @param value Any value.
 * @return The direction, or undefined when there is none.
 */
function readDirection( value: unknown ): CaretDirection | undefined {
	if ( 'f' === value || 'b' === value ) {
		return value;
	}

	return undefined;
}

/**
 * Reads a selection of a received caret.
 *
 * @param value Any value.
 * @return The selection, or null when it is malformed.
 */
function readSelection( value: unknown ): CaretSelection | null {
	if ( ! isRecord( value ) ) {
		return null;
	}

	switch ( value.type ) {
		case 'none':
			return { type: 'none' };

		case 'cursor':
		case 'whole-block':
			return readEndpoint( value );

		case 'selection-in-one-block': {
			const cursorStartPosition = readPosition(
				value.cursorStartPosition
			);
			const cursorEndPosition = readPosition( value.cursorEndPosition );

			if ( ! cursorStartPosition || ! cursorEndPosition ) {
				return null;
			}

			const selection: CaretSelection = {
				type: 'selection-in-one-block',
				cursorStartPosition,
				cursorEndPosition,
			};
			const direction = readDirection( value.selectionDirection );

			if ( direction ) {
				selection.selectionDirection = direction;
			}

			return selection;
		}

		case 'selection-in-multiple-blocks': {
			const startEndpoint = readEndpoint( value.startEndpoint );
			const endEndpoint = readEndpoint( value.endEndpoint );

			if ( ! startEndpoint || ! endEndpoint ) {
				return null;
			}

			const selection: CaretSelection = {
				type: 'selection-in-multiple-blocks',
				startEndpoint,
				endEndpoint,
			};
			const direction = readDirection( value.selectionDirection );

			if ( direction ) {
				selection.selectionDirection = direction;
			}

			return selection;
		}

		default:
			return null;
	}
}

/**
 * Reads a caret that arrived from another tab. Anything the plugin does
 * not know is left out, so the result is safe to store and to compare.
 * Never throws.
 *
 * @param value Any value.
 * @return The caret, or null when it is missing or malformed.
 */
export function readCaretState( value: unknown ): CaretState | null {
	if ( ! isRecord( value ) ) {
		return null;
	}

	const selection = readSelection( value.selection );

	if ( ! selection ) {
		return null;
	}

	return { selection };
}

/**
 * Reads one text position the overlay asks about. The overlay takes a
 * range apart and asks about each end alone.
 *
 * @param value Any value.
 * @return The position, or null when it is malformed.
 */
export function readCaretPosition( value: unknown ): CaretPosition | null {
	return readPosition( value );
}
