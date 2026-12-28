/**
 * Internal dependencies
 */
import { ENTITY_ID } from './intent-log/document.js';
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

/**
 * One end of a selection, as it travels. An end with no field and offset
 * is the whole block.
 */
export interface CaretEnd {
	syncId: string;
	field?: string;
	offset?: number;
}

/** Which end of a range holds the caret: `f` the last, `b` the first. */
export type CaretDirection = 'f' | 'b';

/** What a person has selected, as it travels. */
export interface CaretState {
	/** The log position the confirmed document had. */
	seq: number;
	/** The tab that sent the caret (its `authorTabId`). */
	author: string;
	/** The caret, the selected block, or the first end of a range. */
	start: CaretEnd;
	/** The last end of a range. */
	end?: CaretEnd;
	direction?: CaretDirection;
}

/**
 * Where a person is outside the post's blocks: in the title, or in any
 * other part of the editor the plugin gave a name (src/editor/areas/).
 *
 * The engine keeps no such text letter by letter, so there are no rows to
 * walk and no `seq`. The offsets are the ones on the sender's screen, and
 * the sender's tab sends them again when they change.
 */
export interface AreaCaret {
	/** The area's name, for example `post-title`. */
	area: string;
	/**
	 * The caret, or the first end of a range. Left out when the person is
	 * in the area but not in a text.
	 */
	start?: number;
	/** The last end of a range. */
	end?: number;
	direction?: CaretDirection;
}

/**
 * Where a person is in one of the post's text fields, counted in the text
 * this tab's own screen shows.
 */
export interface FieldCaretOnScreen {
	/** The post field: `title`, `excerpt`, `meta.<key>`. */
	field: string;
	/** The caret, or the first end of a range. */
	start: number;
	/** The last end of a range. */
	end?: number;
	direction?: CaretDirection;
}

/** What a caret message says: a place in the blocks, or in an area. */
export type SharedCaret = CaretState | AreaCaret;

/**
 * Whether a caret is in an area outside the blocks.
 *
 * @param caret The caret.
 * @return Whether it is.
 */
export function isAreaCaret( caret: SharedCaret ): caret is AreaCaret {
	return 'area' in caret;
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
 * Moves one end of a caret. A whole block has no place in a text to move.
 *
 * @param end  The end.
 * @param move Moves a place in a text.
 * @return The end after it.
 */
export function moveEnd(
	end: CaretEnd,
	move: ( place: TextPlace ) => TextPlace
): CaretEnd {
	if ( undefined === end.field || undefined === end.offset ) {
		return end;
	}

	return move( { syncId: end.syncId, field: end.field, offset: end.offset } );
}

/**
 * Whether the two ends of a range came together: the text between them is
 * gone, because someone deleted or replaced it. Text put in at that spot
 * would push the first end past the last one. The selection is a plain
 * caret from then on, at its last end.
 *
 * @param start The first end.
 * @param end   The last end.
 * @return Whether nothing is between them.
 */
export function haveEndsMet( start: CaretEnd, end: CaretEnd ): boolean {
	return (
		start.syncId === end.syncId &&
		start.field === end.field &&
		undefined !== start.offset &&
		undefined !== end.offset &&
		start.offset >= end.offset
	);
}

/**
 * Moves a caret forward through stored rows. A row at or below the caret's
 * own `seq` is part of the document it was measured in, and is skipped.
 *
 * - Someone else's row that inserts exactly at the caret: the caret stays
 *   in front of it. The first end of a range moves past it, so a range
 *   does not grow.
 * - The person's own row: the caret follows it. Typing puts the caret
 *   behind the new letter, and Enter puts it at the start of the new block.
 *
 * No row says where the text of an area outside the blocks changed, so a
 * caret there stays as it is.
 *
 * @param caret The caret.
 * @param rows  The rows, in order.
 * @return The caret after the rows. The same object when no row was newer.
 */
export function advanceCaret(
	caret: SharedCaret,
	rows: SeqRow[]
): SharedCaret {
	if ( isAreaCaret( caret ) ) {
		return caret;
	}

	let moved = caret;

	for ( const { seq, intent } of rows ) {
		if ( seq <= caret.seq ) {
			continue;
		}

		const isOwn = intent.authorTabId === caret.author;
		const move = ( end: CaretEnd, stayBefore: boolean ) =>
			moveEnd( end, ( place ) =>
				movePlaceThroughRow( place, intent, stayBefore, isOwn )
			);
		const start = move( moved.start, ! isOwn && ! moved.end );

		if ( ! moved.end ) {
			moved = { ...moved, seq, start };
			continue;
		}

		const end = move( moved.end, ! isOwn );

		if ( haveEndsMet( start, end ) ) {
			moved = { seq, author: caret.author, start: end };
		} else {
			moved = { ...moved, seq, start, end };
		}
	}

	return moved;
}

/** One end of a caret as the overlay hands it back to the plugin. */
export interface OverlayEnd extends CaretEnd {
	/** On the first end of a range: the last end. */
	rangeEnd?: CaretEnd;
	/** The end is measured on this tab's own screen already. */
	onScreen?: boolean;
}

/**
 * A caret in the shape Gutenberg's overlay reads: one of its four kinds of
 * selection. The overlay takes a range apart and asks about each end alone,
 * so the first end carries the last one along.
 *
 * @param caret    The caret.
 * @param onScreen Whether it is this tab's own, measured on its screen.
 * @return The selection.
 */
export function overlaySelection( caret: CaretState, onScreen = false ) {
	const endpoint = ( place: CaretEnd, rangeEnd?: CaretEnd ) => {
		const position: OverlayEnd = { ...place, rangeEnd, onScreen };

		if ( undefined === place.offset ) {
			return { type: 'whole-block', blockPosition: position };
		}

		return { type: 'cursor', cursorPosition: position };
	};
	const { start, end, direction: selectionDirection } = caret;

	if ( ! end ) {
		return endpoint( start );
	}

	if (
		start.syncId === end.syncId &&
		undefined !== start.offset &&
		undefined !== end.offset
	) {
		return {
			type: 'selection-in-one-block',
			cursorStartPosition: endpoint( start, end ).cursorPosition,
			cursorEndPosition: endpoint( end ).cursorPosition,
			selectionDirection,
		};
	}

	return {
		type: 'selection-in-multiple-blocks',
		startEndpoint: endpoint( start, end ),
		endEndpoint: endpoint( end ),
		selectionDirection,
	};
}

/**
 * Whether a caret is in one of the post's own text fields (the title, the
 * excerpt, a text meta key). Such a caret is a place in a text like one in
 * a block, and moves through edits the same way. Its block id is the
 * reserved one.
 *
 * @param caret The caret.
 * @return Whether it is.
 */
export function isFieldCaret( caret: SharedCaret ): caret is CaretState {
	return ! isAreaCaret( caret ) && ENTITY_ID === caret.start.syncId;
}

/**
 * A caret as the presence field `editorState` holds it. Gutenberg's overlay
 * reads `selection`. It knows only blocks, so a caret outside them has
 * none there, and the plugin draws it itself: from `area`, or from `field`
 * when it is in one of the post's text fields.
 *
 * @param caret    The caret, or null when nothing is selected.
 * @param onScreen Whether it is this tab's own, measured on its screen.
 * @return The field's value.
 */
export function presenceCaret(
	caret: SharedCaret | null,
	onScreen = false
): { selection: object; area?: AreaCaret; field?: CaretState } {
	if ( ! caret ) {
		return { selection: { type: 'none' } };
	}

	if ( isAreaCaret( caret ) ) {
		return { selection: { type: 'none' }, area: caret };
	}

	if ( isFieldCaret( caret ) ) {
		return { selection: { type: 'none' }, field: caret };
	}

	return { selection: overlaySelection( caret, onScreen ) };
}

/**
 * Whether two carets are the same, stamp included.
 *
 * @param a A caret, or none.
 * @param b Another caret, or none.
 * @return Whether they are the same.
 */
export function areCaretsEqual(
	a: SharedCaret | null | undefined,
	b: SharedCaret | null | undefined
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
 * Turns a place in the confirmed document into a place on the receiver's
 * screen: through the receiver's own unanswered edits, and back through
 * what the receiver's editor has not shown. The session has moved the
 * caret through the stored rows already.
 *
 * @param place    The place.
 * @param walk     The rows around it.
 * @param rangeEnd When the place is the first end of a range: the last end.
 * @return The place in the document the receiver's editor shows.
 */
export function placeOnScreen(
	place: TextPlace,
	walk: SenderWalk,
	rangeEnd?: CaretEnd
): TextPlace {
	let confirmed = place;
	let last = rangeEnd;

	// The receiver's own edits are someone else's to this caret.
	for ( const row of walk.unanswered ) {
		confirmed = movePlaceThroughRow( confirmed, row, ! last );
		last =
			last &&
			moveEnd( last, ( end ) => movePlaceThroughRow( end, row, true ) );

		if ( last?.offset !== undefined && haveEndsMet( confirmed, last ) ) {
			confirmed = { ...confirmed, offset: last.offset };
			last = undefined;
		}
	}

	return walk.unshown.reduceRight(
		( moved, row ) => unmovePlaceThroughRow( moved, row ),
		confirmed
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
 * Reads one end of a received caret.
 *
 * @param value Any value.
 * @return The end, or null when it is malformed.
 */
function readEnd( value: unknown ): CaretEnd | null {
	const syncId = isRecord( value ) ? readName( value.syncId ) : null;

	if ( ! isRecord( value ) || null === syncId ) {
		return null;
	}

	if ( undefined === value.field && undefined === value.offset ) {
		return { syncId };
	}

	const field = readName( value.field );
	const offset = readCount( value.offset );

	if ( null === field || null === offset ) {
		return null;
	}

	return { syncId, field, offset };
}

/**
 * Reads a received caret that is in an area outside the blocks.
 *
 * @param value The message's `state`.
 * @return The caret, or null when it is malformed.
 */
function readAreaCaret( value: Record< string, unknown > ): AreaCaret | null {
	const area = readName( value.area );

	if ( null === area ) {
		return null;
	}

	if ( undefined === value.start ) {
		return { area };
	}

	const start = readCount( value.start );

	if ( null === start ) {
		return null;
	}

	if ( undefined === value.end ) {
		return { area, start };
	}

	const end = readCount( value.end );

	if ( null === end ) {
		return null;
	}

	return {
		area,
		start,
		end,
		direction: 'b' === value.direction ? 'b' : 'f',
	};
}

/**
 * Reads a caret that arrived from another tab. Anything the plugin does
 * not know is left out, so the result is safe to store and to compare.
 * Never throws.
 *
 * @param value Any value.
 * @return The caret, or null when it is missing or malformed.
 */
export function readCaretState( value: unknown ): SharedCaret | null {
	if ( ! isRecord( value ) ) {
		return null;
	}

	if ( undefined !== value.area ) {
		return readAreaCaret( value );
	}

	const seq = readCount( value.seq );
	const author = readName( value.author );
	const start = readEnd( value.start );

	if ( null === seq || null === author || ! start ) {
		return null;
	}

	const caret: CaretState = { seq, author, start };

	if ( undefined !== value.end ) {
		const end = readEnd( value.end );

		if ( ! end ) {
			return null;
		}

		caret.end = end;
		caret.direction = 'b' === value.direction ? 'b' : 'f';
	}

	return caret;
}
