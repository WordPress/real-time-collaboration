/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';

/**
 * Internal dependencies
 */
import { changeOps } from '../../../src/engines/intent-log/text-ops.js';
import type { IntentEnvelope } from '../../../src/engines/intent-log/engine-types';
import {
	advanceCaret,
	advancePosition,
	areCaretsEqual,
	movePlaceThroughRow,
	placeInConfirmed,
	placeOnScreen,
	readCaretState,
	unmovePlaceThroughRow,
	type CaretPosition,
	type CaretState,
	type SeqRow,
	type TextPlace,
} from '../../../src/engines/intent-log-carets';

const ALICE = 'u1c11';
const BOB = 'u2c22';

let nextId = 0;

/**
 * One row, as a tab would hold it.
 *
 * @param author  Who made the edit.
 * @param type    The edit type.
 * @param payload The edit payload.
 * @return The row.
 */
function row(
	author: string,
	type: string,
	payload: Record< string, unknown >
): IntentEnvelope {
	nextId += 1;

	return {
		intentId: `i${ nextId }`,
		authorTabId: author,
		baseSeq: 0,
		txnId: null,
		type,
		payload,
	};
}

/**
 * A row that changes the text of a paragraph.
 *
 * @param author  Who made the edit.
 * @param syncId  The block.
 * @param start   Where the change starts.
 * @param removed How many letters it removes.
 * @param text    The text it puts in.
 * @return The row.
 */
function textRow(
	author: string,
	syncId: string,
	start: number,
	removed: number,
	text: string
): IntentEnvelope {
	return row( author, 'edit_text', {
		syncId,
		field: 'content',
		ops: changeOps( start, removed, text ),
	} );
}

const place = ( syncId: string, offset: number ): TextPlace => ( {
	syncId,
	field: 'content',
	offset,
} );

const position = (
	syncId: string,
	offset: number,
	seq: number,
	extra: Partial< CaretPosition > = {}
): CaretPosition => ( {
	syncId,
	attributeKey: 'content',
	offset,
	seq,
	author: ALICE,
	...extra,
} );

/**
 * Numbers rows the way a tab's log does: each with the position the
 * document has once the row applied.
 *
 * @param after The log position before the first row.
 * @param rows  The rows.
 * @return The rows with their positions.
 */
function numbered( after: number, rows: IntentEnvelope[] ): SeqRow[] {
	return rows.map( ( intent, index ) => ( {
		seq: after + index + 1,
		intent,
	} ) );
}

describe( 'moving a place forward through a row', () => {
	it( 'moves with text put in before it and stays for text put in after it', () => {
		expect(
			movePlaceThroughRow(
				place( 'p1', 5 ),
				textRow( BOB, 'p1', 0, 0, 'Oh, ' ),
				true
			)
		).toEqual( place( 'p1', 9 ) );
		expect(
			movePlaceThroughRow(
				place( 'p1', 5 ),
				textRow( BOB, 'p1', 8, 0, '!' ),
				true
			)
		).toEqual( place( 'p1', 5 ) );
	} );

	it( 'leaves a place in another block or another field alone', () => {
		const edit = textRow( BOB, 'p2', 0, 0, 'abc' );

		expect( movePlaceThroughRow( place( 'p1', 5 ), edit, true ) ).toEqual(
			place( 'p1', 5 )
		);
		expect(
			movePlaceThroughRow(
				{ syncId: 'p2', field: 'citation', offset: 5 },
				edit,
				true
			)
		).toEqual( { syncId: 'p2', field: 'citation', offset: 5 } );
	} );

	it( 'keeps a place at the cut of a split in the first block, unless it follows the split', () => {
		const split = row( BOB, 'split_block', {
			syncId: 'p1',
			field: 'content',
			offset: 5,
			newSyncId: 'p9',
		} );

		expect( movePlaceThroughRow( place( 'p1', 5 ), split, true ) ).toEqual(
			place( 'p1', 5 )
		);
		expect(
			movePlaceThroughRow( place( 'p1', 5 ), split, false, true )
		).toEqual( place( 'p9', 0 ) );
		expect( movePlaceThroughRow( place( 'p1', 8 ), split, true ) ).toEqual(
			place( 'p9', 3 )
		);
	} );

	it( 'carries a place of an absorbed block into the surviving block', () => {
		const merge = row( BOB, 'merge_blocks', {
			survivorId: 'p1',
			absorbedId: 'p2',
			field: 'content',
			joinOffset: 11,
		} );

		expect( movePlaceThroughRow( place( 'p2', 3 ), merge, true ) ).toEqual(
			place( 'p1', 14 )
		);
	} );
} );

describe( 'moving a place backward through a row', () => {
	it( 'puts a place behind typed text back where the text went in', () => {
		const typed = textRow( ALICE, 'p1', 5, 0, 'abc' );

		expect( unmovePlaceThroughRow( place( 'p1', 8 ), typed ) ).toEqual(
			place( 'p1', 5 )
		);
		// The way forward again, as the typist's own caret.
		expect( movePlaceThroughRow( place( 'p1', 5 ), typed, false ) ).toEqual(
			place( 'p1', 8 )
		);
	} );

	it( 'shifts a place behind the change and leaves one in front of it', () => {
		const typed = textRow( ALICE, 'p1', 2, 0, 'abc' );

		expect( unmovePlaceThroughRow( place( 'p1', 10 ), typed ) ).toEqual(
			place( 'p1', 7 )
		);
		expect( unmovePlaceThroughRow( place( 'p1', 1 ), typed ) ).toEqual(
			place( 'p1', 1 )
		);
	} );

	it( 'restores the letters a deletion took from in front of a place', () => {
		const deleted = textRow( ALICE, 'p1', 2, 3, '' );

		expect( unmovePlaceThroughRow( place( 'p1', 4 ), deleted ) ).toEqual(
			place( 'p1', 7 )
		);
	} );

	it( 'reverses a replaced selection to where the new text went in', () => {
		const replaced = textRow( ALICE, 'p1', 6, 5, 'x' );
		const before = unmovePlaceThroughRow( place( 'p1', 7 ), replaced );

		expect( before ).toEqual( place( 'p1', 6 ) );
		expect( movePlaceThroughRow( before, replaced, false ) ).toEqual(
			place( 'p1', 7 )
		);
	} );

	it( 'takes a place of a split-off block back into the first block', () => {
		const split = row( ALICE, 'split_block', {
			syncId: 'p1',
			field: 'content',
			offset: 5,
			newSyncId: 'p9',
		} );
		const before = unmovePlaceThroughRow( place( 'p9', 0 ), split );

		expect( before ).toEqual( place( 'p1', 5 ) );
		// Enter puts the caret of the person who pressed it at the start
		// of the new block.
		expect( movePlaceThroughRow( before, split, false, true ) ).toEqual(
			place( 'p9', 0 )
		);
	} );

	it( 'takes a place behind a join back into the block that went away', () => {
		const merge = row( ALICE, 'merge_blocks', {
			survivorId: 'p1',
			absorbedId: 'p2',
			field: 'content',
			joinOffset: 11,
		} );

		expect( unmovePlaceThroughRow( place( 'p1', 14 ), merge ) ).toEqual(
			place( 'p2', 3 )
		);
		expect( unmovePlaceThroughRow( place( 'p1', 11 ), merge ) ).toEqual(
			place( 'p1', 11 )
		);
	} );
} );

describe( 'a caret position moved through stored rows', () => {
	it( 'follows the plan example: three typed letters move the caret from 5 to 8', () => {
		const rows = numbered( 340, [
			textRow( ALICE, 'p1', 5, 0, 'a' ),
			textRow( ALICE, 'p1', 6, 0, 'b' ),
			textRow( ALICE, 'p1', 7, 0, 'c' ),
		] );

		expect( advancePosition( position( 'p1', 5, 340 ), rows ) ).toEqual(
			position( 'p1', 8, 343 )
		);
	} );

	it( 'stays in front of text someone else puts in exactly at the caret', () => {
		const rows = numbered( 340, [ textRow( BOB, 'p1', 5, 0, 'xyz' ) ] );

		expect( advancePosition( position( 'p1', 5, 340 ), rows ) ).toEqual(
			position( 'p1', 5, 341 )
		);
	} );

	it( 'does not let a range grow around text put in at its first end', () => {
		const rows = numbered( 340, [ textRow( BOB, 'p1', 5, 0, 'xyz' ) ] );
		const state: CaretState = {
			selection: {
				type: 'selection-in-one-block',
				cursorStartPosition: position( 'p1', 5, 340, {
					rangeStart: true,
				} ),
				cursorEndPosition: position( 'p1', 9, 340 ),
			},
		};

		expect( advanceCaret( state, rows ) ).toEqual( {
			selection: {
				type: 'selection-in-one-block',
				cursorStartPosition: position( 'p1', 8, 341, {
					rangeStart: true,
				} ),
				cursorEndPosition: position( 'p1', 12, 341 ),
			},
		} );
	} );

	it( 'does not let a range grow around text put in at its last end', () => {
		const rows = numbered( 340, [ textRow( BOB, 'p1', 9, 0, 'xyz' ) ] );
		const state: CaretState = {
			selection: {
				type: 'selection-in-one-block',
				cursorStartPosition: position( 'p1', 5, 340, {
					rangeStart: true,
				} ),
				cursorEndPosition: position( 'p1', 9, 340 ),
			},
		};
		const moved = advanceCaret( state, rows );

		expect( moved.selection ).toMatchObject( {
			cursorStartPosition: { offset: 5 },
			cursorEndPosition: { offset: 9 },
		} );
	} );

	it( 'follows the sender through Enter to the start of the new block', () => {
		const rows = numbered( 340, [
			row( ALICE, 'split_block', {
				syncId: 'p1',
				field: 'content',
				offset: 5,
				newSyncId: 'p9',
			} ),
			textRow( ALICE, 'p9', 0, 0, 'N' ),
		] );

		expect( advancePosition( position( 'p1', 5, 340 ), rows ) ).toEqual(
			position( 'p9', 1, 342 )
		);
	} );

	it( 'stays at the end of the first block when someone else splits at the caret', () => {
		const rows = numbered( 340, [
			row( BOB, 'split_block', {
				syncId: 'p1',
				field: 'content',
				offset: 5,
				newSyncId: 'p9',
			} ),
		] );

		expect( advancePosition( position( 'p1', 5, 340 ), rows ) ).toEqual(
			position( 'p1', 5, 341 )
		);
	} );

	it( 'skips the rows the position was measured in already', () => {
		const rows = numbered( 338, [
			textRow( BOB, 'p1', 0, 0, 'old ' ),
			textRow( BOB, 'p1', 0, 0, 'old ' ),
			textRow( BOB, 'p1', 0, 0, 'new ' ),
		] );

		// Rows 339 and 340 are in the document the caret was measured in.
		expect( advancePosition( position( 'p1', 5, 340 ), rows ) ).toEqual(
			position( 'p1', 9, 341 )
		);
	} );

	it( 'returns the same object when no row is newer', () => {
		const state: CaretState = {
			selection: {
				type: 'cursor',
				cursorPosition: position( 'p1', 5, 340 ),
			},
		};

		expect( advanceCaret( state, [] ) ).toBe( state );
		expect(
			advanceCaret(
				state,
				numbered( 300, [ textRow( BOB, 'p1', 0, 0, 'x' ) ] )
			)
		).toBe( state );
	} );

	it( 'turns a range in one block into a range across blocks when a row splits it', () => {
		const state: CaretState = {
			selection: {
				type: 'selection-in-one-block',
				cursorStartPosition: position( 'p1', 2, 340, {
					rangeStart: true,
				} ),
				cursorEndPosition: position( 'p1', 9, 340 ),
				selectionDirection: 'b',
			},
		};
		const rows = numbered( 340, [
			row( BOB, 'split_block', {
				syncId: 'p1',
				field: 'content',
				offset: 5,
				newSyncId: 'p9',
			} ),
		] );

		expect( advanceCaret( state, rows ) ).toEqual( {
			selection: {
				type: 'selection-in-multiple-blocks',
				startEndpoint: {
					type: 'cursor',
					cursorPosition: position( 'p1', 2, 341, {
						rangeStart: true,
					} ),
				},
				endEndpoint: {
					type: 'cursor',
					cursorPosition: position( 'p9', 4, 341 ),
				},
				selectionDirection: 'b',
			},
		} );
	} );

	it( 'turns a range across two blocks into a range in one block when a row joins them', () => {
		const state: CaretState = {
			selection: {
				type: 'selection-in-multiple-blocks',
				startEndpoint: {
					type: 'cursor',
					cursorPosition: position( 'p1', 2, 340, {
						rangeStart: true,
					} ),
				},
				endEndpoint: {
					type: 'cursor',
					cursorPosition: position( 'p2', 3, 340 ),
				},
			},
		};
		const rows = numbered( 340, [
			row( BOB, 'merge_blocks', {
				survivorId: 'p1',
				absorbedId: 'p2',
				field: 'content',
				joinOffset: 11,
			} ),
		] );

		expect( advanceCaret( state, rows ).selection ).toEqual( {
			type: 'selection-in-one-block',
			cursorStartPosition: position( 'p1', 2, 341, {
				rangeStart: true,
			} ),
			cursorEndPosition: position( 'p1', 14, 341 ),
		} );
	} );

	it( 'leaves a whole-block selection as it is', () => {
		const state: CaretState = {
			selection: { type: 'whole-block', blockPosition: { syncId: 'i1' } },
		};

		expect(
			advanceCaret(
				state,
				numbered( 340, [ textRow( BOB, 'p1', 0, 0, 'x' ) ] )
			)
		).toBe( state );
	} );
} );

describe( 'from the sender’s screen to the confirmed document', () => {
	it( 'takes the caret back through the tab’s own unanswered typing', () => {
		// Confirmed "Hello world". A typed "abc" at the start. A's screen
		// shows "abcHello| world", caret at 8.
		const unanswered = [
			textRow( ALICE, 'p1', 0, 0, 'a' ),
			textRow( ALICE, 'p1', 1, 0, 'b' ),
			textRow( ALICE, 'p1', 2, 0, 'c' ),
		];

		expect(
			placeInConfirmed( place( 'p1', 8 ), { unshown: [], unanswered } )
		).toEqual( place( 'p1', 5 ) );
	} );

	it( 'moves the caret forward first through rows the editor does not show yet', () => {
		// The editor still shows "Hello world" with the caret at 5. Bob's
		// "Oh, " is in the session's document and not on screen.
		const unshown = [ textRow( BOB, 'p1', 0, 0, 'Oh, ' ) ];

		expect(
			placeInConfirmed( place( 'p1', 5 ), { unshown, unanswered: [] } )
		).toEqual( place( 'p1', 9 ) );
	} );

	it( 'sends a caret behind unanswered Enter and typing as the cut of the first block', () => {
		const unanswered = [
			row( ALICE, 'split_block', {
				syncId: 'p1',
				field: 'content',
				offset: 11,
				newSyncId: 'p9',
			} ),
			textRow( ALICE, 'p9', 0, 0, 'N' ),
			textRow( ALICE, 'p9', 1, 0, 'e' ),
		];
		const confirmed = placeInConfirmed( place( 'p9', 2 ), {
			unshown: [],
			unanswered,
		} );

		expect( confirmed ).toEqual( place( 'p1', 11 ) );
		// Every receiver walks it back to where the sender is.
		expect(
			advancePosition(
				position( 'p1', 11, 340 ),
				numbered( 340, unanswered )
			)
		).toEqual( position( 'p9', 2, 343 ) );
	} );
} );

describe( 'from a caret position to the receiver’s screen', () => {
	const walk = (
		overrides: Partial< Parameters< typeof placeOnScreen >[ 1 ] >
	) => ( {
		seq: 343,
		floor: 300,
		logSince: () => [],
		unanswered: [],
		unshown: [],
		...overrides,
	} );

	it( 'walks the stored rows after the stamp', () => {
		const log = numbered( 340, [
			textRow( ALICE, 'p1', 5, 0, 'a' ),
			textRow( ALICE, 'p1', 6, 0, 'b' ),
			textRow( ALICE, 'p1', 7, 0, 'c' ),
		] );

		expect(
			placeOnScreen(
				position( 'p1', 5, 340 ),
				walk( {
					logSince: ( seq ) => log.filter( ( r ) => r.seq > seq ),
				} )
			)
		).toEqual( place( 'p1', 8 ) );
	} );

	it( 'walks the receiver’s own unanswered edits, so the caret does not slide', () => {
		// Bob typed "Oh, " at the start and has no answer yet. Alice's
		// caret sits behind it on Bob's screen.
		expect(
			placeOnScreen(
				position( 'p1', 5, 343 ),
				walk( { unanswered: [ textRow( BOB, 'p1', 0, 0, 'Oh, ' ) ] } )
			)
		).toEqual( place( 'p1', 9 ) );
	} );

	it( 'keeps the caret in front of text the receiver types exactly at it', () => {
		expect(
			placeOnScreen(
				position( 'p1', 5, 343 ),
				walk( { unanswered: [ textRow( BOB, 'p1', 5, 0, 'x' ) ] } )
			)
		).toEqual( place( 'p1', 5 ) );
	} );

	it( 'takes the caret back through rows the receiver’s editor does not show yet', () => {
		// Carol's "Oh, " is stored, and Bob's editor still shows the text
		// without it.
		expect(
			placeOnScreen(
				position( 'p1', 9, 343 ),
				walk( { unshown: [ textRow( 'u3c33', 'p1', 0, 0, 'Oh, ' ) ] } )
			)
		).toEqual( place( 'p1', 5 ) );
	} );

	it( 'uses the offset as it is when the receiver is behind the stamp', () => {
		const logSince = jest.fn( () => [] );

		expect(
			placeOnScreen(
				position( 'p1', 5, 350 ),
				walk( { seq: 343, logSince } )
			)
		).toEqual( place( 'p1', 5 ) );
		expect( logSince ).not.toHaveBeenCalled();
	} );

	it( 'uses the offset as it is when the stamp is older than the rows held', () => {
		const logSince = jest.fn( () =>
			numbered( 300, [ textRow( BOB, 'p1', 0, 0, 'x' ) ] )
		);

		expect(
			placeOnScreen(
				position( 'p1', 5, 120 ),
				walk( { floor: 300, logSince } )
			)
		).toEqual( place( 'p1', 5 ) );
		expect( logSince ).not.toHaveBeenCalled();
	} );
} );

describe( 'reading a caret that arrived', () => {
	const cursor = {
		type: 'cursor',
		cursorPosition: {
			syncId: 'b7',
			attributeKey: 'content',
			offset: 5,
			seq: 340,
			author: 'tab-a1',
		},
	};

	it( 'reads each of the five kinds of selection', () => {
		expect( readCaretState( { selection: { type: 'none' } } ) ).toEqual( {
			selection: { type: 'none' },
		} );
		expect( readCaretState( { selection: cursor } ) ).toEqual( {
			selection: cursor,
		} );
		expect(
			readCaretState( {
				selection: {
					type: 'whole-block',
					blockPosition: { syncId: 'b7' },
				},
			} )
		).toEqual( {
			selection: { type: 'whole-block', blockPosition: { syncId: 'b7' } },
		} );
		expect(
			readCaretState( {
				selection: {
					type: 'selection-in-one-block',
					cursorStartPosition: {
						...cursor.cursorPosition,
						rangeStart: true,
					},
					cursorEndPosition: { ...cursor.cursorPosition, offset: 9 },
					selectionDirection: 'b',
				},
			} )?.selection
		).toMatchObject( {
			type: 'selection-in-one-block',
			cursorStartPosition: { offset: 5, rangeStart: true },
			cursorEndPosition: { offset: 9 },
			selectionDirection: 'b',
		} );
		expect(
			readCaretState( {
				selection: {
					type: 'selection-in-multiple-blocks',
					startEndpoint: cursor,
					endEndpoint: {
						type: 'whole-block',
						blockPosition: { syncId: 'i1' },
					},
				},
			} )?.selection
		).toMatchObject( {
			type: 'selection-in-multiple-blocks',
			startEndpoint: { type: 'cursor' },
			endEndpoint: { type: 'whole-block' },
		} );
	} );

	it( 'leaves out what it does not know', () => {
		expect(
			readCaretState( {
				selection: {
					...cursor,
					cursorPosition: {
						...cursor.cursorPosition,
						screen: { syncId: 'x', field: 'content', offset: 1 },
					},
					extra: true,
				},
				shown: 3,
			} )
		).toEqual( { selection: cursor } );
	} );

	it.each( [
		[ 'nothing', null ],
		[ 'a string', 'caret' ],
		[ 'a list', [] ],
		[ 'no selection', {} ],
		[ 'an unknown kind', { selection: { type: 'lasso' } } ],
		[ 'a caret with no position', { selection: { type: 'cursor' } } ],
		[
			'a negative offset',
			{
				selection: {
					type: 'cursor',
					cursorPosition: { ...cursor.cursorPosition, offset: -1 },
				},
			},
		],
		[
			'an offset that is not a whole number',
			{
				selection: {
					type: 'cursor',
					cursorPosition: { ...cursor.cursorPosition, offset: 1.5 },
				},
			},
		],
		[
			'a block id that is not text',
			{
				selection: {
					type: 'cursor',
					cursorPosition: { ...cursor.cursorPosition, syncId: 7 },
				},
			},
		],
		[
			'a block id that is too long',
			{
				selection: {
					type: 'cursor',
					cursorPosition: {
						...cursor.cursorPosition,
						syncId: 'x'.repeat( 201 ),
					},
				},
			},
		],
		[
			'a range with one end missing',
			{
				selection: {
					type: 'selection-in-one-block',
					cursorStartPosition: cursor.cursorPosition,
				},
			},
		],
		[
			'a whole block with no id',
			{ selection: { type: 'whole-block', blockPosition: {} } },
		],
	] )( 'refuses %s', ( _name, value ) => {
		expect( readCaretState( value ) ).toBeNull();
	} );

	it( 'compares two carets with their stamps', () => {
		const a = readCaretState( { selection: cursor } );
		const b = readCaretState( { selection: cursor } );
		const later = readCaretState( {
			selection: {
				...cursor,
				cursorPosition: { ...cursor.cursorPosition, seq: 341 },
			},
		} );

		expect( areCaretsEqual( a, b ) ).toBe( true );
		expect( areCaretsEqual( a, later ) ).toBe( false );
		expect( areCaretsEqual( a, null ) ).toBe( false );
		expect( areCaretsEqual( null, undefined ) ).toBe( true );
	} );
} );
