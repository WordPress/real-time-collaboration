/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';

/**
 * Internal dependencies
 */
import { changeOps } from '../../../plugins/real-time-collaboration/src/engines/intent-log/text-ops.js';
import type { IntentEnvelope } from '../../../plugins/real-time-collaboration/src/engines/intent-log/engine-types';
import {
	advanceCaret,
	areCaretsEqual,
	movePlaceThroughRow,
	overlaySelection,
	placeInConfirmed,
	placeOnScreen,
	readCaretState,
	unmovePlaceThroughRow,
	type CaretState,
	type SeqRow,
	type TextPlace,
} from '../../../plugins/real-time-collaboration/src/engines/intent-log-carets';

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

// Alice's caret in a paragraph, measured at a log position.
const caretAt = (
	syncId: string,
	offset: number,
	seq: number
): CaretState => ( { seq, author: ALICE, start: place( syncId, offset ) } );

// Alice's range between two places, measured at a log position.
const rangeOf = (
	start: TextPlace,
	end: TextPlace,
	seq: number,
	direction: 'f' | 'b' = 'f'
): CaretState => ( { seq, author: ALICE, start, end, direction } );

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

describe( 'a row with several parts', () => {
	// One edit that changes two blocks. The place is in the second.
	const parts: IntentEnvelope = {
		...textRow( BOB, 'p1', 0, 0, 'ignored' ),
		payloadParts: [
			textRow( BOB, 'p1', 0, 0, 'ab' ).payload,
			textRow( BOB, 'p2', 0, 0, 'xyz' ).payload,
		],
	};

	it( 'moves a place through the part for its own block, both ways', () => {
		expect( movePlaceThroughRow( place( 'p2', 5 ), parts, true ) ).toEqual(
			place( 'p2', 8 )
		);
		expect( unmovePlaceThroughRow( place( 'p2', 8 ), parts ) ).toEqual(
			place( 'p2', 5 )
		);
	} );
} );

describe( 'a caret moved through stored rows', () => {
	it( 'follows the plan example: three typed letters move the caret from 5 to 8', () => {
		const rows = numbered( 340, [
			textRow( ALICE, 'p1', 5, 0, 'a' ),
			textRow( ALICE, 'p1', 6, 0, 'b' ),
			textRow( ALICE, 'p1', 7, 0, 'c' ),
		] );

		expect( advanceCaret( caretAt( 'p1', 5, 340 ), rows ) ).toEqual(
			caretAt( 'p1', 8, 343 )
		);
	} );

	it( 'stays in front of text someone else puts in exactly at the caret', () => {
		const rows = numbered( 340, [ textRow( BOB, 'p1', 5, 0, 'xyz' ) ] );

		expect( advanceCaret( caretAt( 'p1', 5, 340 ), rows ) ).toEqual(
			caretAt( 'p1', 5, 341 )
		);
	} );

	it( 'does not let a range grow around text put in at its first end', () => {
		const rows = numbered( 340, [ textRow( BOB, 'p1', 5, 0, 'xyz' ) ] );

		expect(
			advanceCaret(
				rangeOf( place( 'p1', 5 ), place( 'p1', 9 ), 340 ),
				rows
			)
		).toEqual( rangeOf( place( 'p1', 8 ), place( 'p1', 12 ), 341 ) );
	} );

	it( 'does not let a range grow around text put in at its last end', () => {
		const rows = numbered( 340, [ textRow( BOB, 'p1', 9, 0, 'xyz' ) ] );

		expect(
			advanceCaret(
				rangeOf( place( 'p1', 5 ), place( 'p1', 9 ), 340 ),
				rows
			)
		).toEqual( rangeOf( place( 'p1', 5 ), place( 'p1', 9 ), 341 ) );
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

		expect( advanceCaret( caretAt( 'p1', 5, 340 ), rows ) ).toEqual(
			caretAt( 'p9', 1, 342 )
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

		expect( advanceCaret( caretAt( 'p1', 5, 340 ), rows ) ).toEqual(
			caretAt( 'p1', 5, 341 )
		);
	} );

	it( 'skips the rows the caret was measured in already', () => {
		const rows = numbered( 338, [
			textRow( BOB, 'p1', 0, 0, 'old ' ),
			textRow( BOB, 'p1', 0, 0, 'old ' ),
			textRow( BOB, 'p1', 0, 0, 'new ' ),
		] );

		// Rows 339 and 340 are in the document the caret was measured in.
		expect( advanceCaret( caretAt( 'p1', 5, 340 ), rows ) ).toEqual(
			caretAt( 'p1', 9, 341 )
		);
	} );

	it( 'returns the same object when no row is newer', () => {
		const caret = caretAt( 'p1', 5, 340 );

		expect( advanceCaret( caret, [] ) ).toBe( caret );
		expect(
			advanceCaret(
				caret,
				numbered( 300, [ textRow( BOB, 'p1', 0, 0, 'x' ) ] )
			)
		).toBe( caret );
	} );

	it( 'turns a range into a caret when someone replaces its text, and keeps it in front of what they type next', () => {
		// "Hello [world]": Bob selects the same word and types "there".
		const rows = numbered( 340, [
			textRow( BOB, 'p1', 6, 5, 't' ),
			textRow( BOB, 'p1', 7, 0, 'h' ),
			textRow( BOB, 'p1', 8, 0, 'ere' ),
		] );

		expect(
			advanceCaret(
				rangeOf( place( 'p1', 6 ), place( 'p1', 11 ), 340 ),
				rows
			)
		).toEqual( caretAt( 'p1', 7, 343 ) );
	} );

	it( 'moves the last end of a range into the new block when a row splits it', () => {
		const rows = numbered( 340, [
			row( BOB, 'split_block', {
				syncId: 'p1',
				field: 'content',
				offset: 5,
				newSyncId: 'p9',
			} ),
		] );

		expect(
			advanceCaret(
				rangeOf( place( 'p1', 2 ), place( 'p1', 9 ), 340, 'b' ),
				rows
			)
		).toEqual( rangeOf( place( 'p1', 2 ), place( 'p9', 4 ), 341, 'b' ) );
	} );

	it( 'brings a range across two blocks into one block when a row joins them', () => {
		const rows = numbered( 340, [
			row( BOB, 'merge_blocks', {
				survivorId: 'p1',
				absorbedId: 'p2',
				field: 'content',
				joinOffset: 11,
			} ),
		] );

		expect(
			advanceCaret(
				rangeOf( place( 'p1', 2 ), place( 'p2', 3 ), 340, 'b' ),
				rows
			)
		).toEqual( rangeOf( place( 'p1', 2 ), place( 'p1', 14 ), 341, 'b' ) );
	} );

	it( 'keeps a selected block and only raises its log position', () => {
		const whole: CaretState = {
			seq: 340,
			author: ALICE,
			start: { syncId: 'i1' },
		};

		expect(
			advanceCaret(
				whole,
				numbered( 340, [ textRow( BOB, 'i1', 0, 0, 'x' ) ] )
			)
		).toEqual( { ...whole, seq: 341 } );
	} );
} );

describe( 'the shape Gutenberg’s overlay reads', () => {
	const first = place( 'p1', 2 );
	const last = place( 'p1', 9 );

	it( 'shows a caret and a selected block as one end', () => {
		expect( overlaySelection( caretAt( 'p1', 5, 340 ) ) ).toEqual( {
			type: 'cursor',
			cursorPosition: {
				...place( 'p1', 5 ),
				onScreen: false,
			},
		} );
		expect(
			overlaySelection(
				{ seq: 340, author: ALICE, start: { syncId: 'i1' } },
				true
			)
		).toEqual( {
			type: 'whole-block',
			blockPosition: {
				syncId: 'i1',
				onScreen: true,
			},
		} );
	} );

	it( 'shows a range in one block, and marks its first end', () => {
		expect( overlaySelection( rangeOf( first, last, 340, 'b' ) ) ).toEqual(
			{
				type: 'selection-in-one-block',
				cursorStartPosition: {
					...first,
					rangeEnd: last,
					onScreen: false,
				},
				cursorEndPosition: {
					...last,
					onScreen: false,
				},
				selectionDirection: 'b',
			}
		);
	} );

	it( 'shows a range that ends on a selected block as a range across blocks', () => {
		const image = { syncId: 'i1' };

		expect(
			overlaySelection( {
				seq: 340,
				author: ALICE,
				start: first,
				end: image,
				direction: 'f',
			} )
		).toMatchObject( {
			type: 'selection-in-multiple-blocks',
			startEndpoint: { type: 'cursor', cursorPosition: first },
			endEndpoint: { type: 'whole-block', blockPosition: image },
			selectionDirection: 'f',
		} );
	} );

	it.each( [
		[ 'first', { syncId: 'p1' }, last ],
		[ 'last', first, { syncId: 'p1' } ],
	] )(
		'gives both ends of a range in one block whose %s end has no offset',
		( _name, start, end ) => {
			const shown = overlaySelection( {
				seq: 340,
				author: ALICE,
				start,
				end,
				direction: 'f',
			} );

			expect( shown ).toMatchObject( {
				type: 'selection-in-multiple-blocks',
				startEndpoint: { type: expect.any( String ) },
				endEndpoint: { type: expect.any( String ) },
			} );
		}
	);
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

	it( 'moves the first end of a range past text the editor does not show yet', () => {
		const unshown = [
			textRow( BOB, 'p1', 5, 0, 'abc' ),
			textRow( BOB, 'p1', 0, 0, 'Oh, ' ),
		];
		const walk = { unshown, unanswered: [] };

		expect( placeInConfirmed( place( 'p1', 5 ), walk, true ) ).toEqual(
			place( 'p1', 12 )
		);
		expect( placeInConfirmed( place( 'p1', 5 ), walk ) ).toEqual(
			place( 'p1', 9 )
		);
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
			advanceCaret(
				caretAt( 'p1', 11, 340 ),
				numbered( 340, unanswered )
			)
		).toEqual( caretAt( 'p9', 2, 343 ) );
	} );
} );

describe( 'from the confirmed document to the receiver’s screen', () => {
	it( 'walks the receiver’s own unanswered edits, so the caret does not slide', () => {
		// Bob typed "Oh, " at the start and has no answer yet. Alice's
		// caret sits behind it on Bob's screen.
		expect(
			placeOnScreen( place( 'p1', 5 ), {
				unshown: [],
				unanswered: [ textRow( BOB, 'p1', 0, 0, 'Oh, ' ) ],
			} )
		).toEqual( place( 'p1', 9 ) );
	} );

	it( 'keeps both ends of a range together when the receiver types over it', () => {
		const start = place( 'p1', 6 );
		const end = place( 'p1', 11 );
		const walk = {
			unshown: [],
			unanswered: [
				textRow( BOB, 'p1', 6, 5, 't' ),
				textRow( BOB, 'p1', 7, 0, 'here' ),
			],
		};

		expect( placeOnScreen( start, walk, end ) ).toEqual( place( 'p1', 7 ) );
		expect( placeOnScreen( end, walk ) ).toEqual( place( 'p1', 7 ) );
	} );

	it( 'does not let a range grow around text the receiver types at its first end', () => {
		expect(
			placeOnScreen(
				place( 'p1', 6 ),
				{
					unshown: [],
					unanswered: [ textRow( BOB, 'p1', 6, 0, 'big ' ) ],
				},
				place( 'p1', 11 )
			)
		).toEqual( place( 'p1', 10 ) );
	} );

	it( 'keeps the caret in front of text the receiver types exactly at it', () => {
		expect(
			placeOnScreen( place( 'p1', 5 ), {
				unshown: [],
				unanswered: [ textRow( BOB, 'p1', 5, 0, 'x' ) ],
			} )
		).toEqual( place( 'p1', 5 ) );
	} );

	it( 'takes the caret back through rows the receiver’s editor does not show yet', () => {
		// Carol's "Oh, " is stored, and Bob's editor still shows the text
		// without it.
		expect(
			placeOnScreen( place( 'p1', 9 ), {
				unshown: [ textRow( 'u3c33', 'p1', 0, 0, 'Oh, ' ) ],
				unanswered: [],
			} )
		).toEqual( place( 'p1', 5 ) );
	} );
} );

describe( 'reading a caret that arrived', () => {
	const start = { syncId: 'b7', field: 'content', offset: 5 };
	const caret = { seq: 340, author: 'tab-a1', start };
	const range = {
		...caret,
		end: { ...start, offset: 9 },
		direction: 'b',
	};

	it.each( [
		[ 'a caret', caret ],
		[ 'a selected block', { ...caret, start: { syncId: 'b7' } } ],
		[ 'a range', range ],
		[ 'a range that ends on a block', { ...range, end: { syncId: 'i1' } } ],
	] )( 'reads %s', ( _name, value ) => {
		expect( readCaretState( value ) ).toEqual( value );
	} );

	it( 'takes a range with no direction as one that runs forward', () => {
		expect(
			readCaretState( { ...range, direction: undefined } )?.direction
		).toBe( 'f' );
	} );

	it( 'leaves out what it does not know', () => {
		expect(
			readCaretState( {
				...caret,
				start: { ...start, onScreen: true },
				direction: 'b',
				extra: true,
			} )
		).toEqual( caret );
	} );

	it.each( [
		[ 'nothing', null ],
		[ 'a string', 'caret' ],
		[ 'a list', [] ],
		[ 'an empty caret', {} ],
		[ 'a caret with no place', { seq: 340, author: 'tab-a1' } ],
		[ 'a caret with no log position', { author: 'tab-a1', start } ],
		[ 'a caret with no author', { seq: 340, start } ],
		[ 'a negative offset', { ...caret, start: { ...start, offset: -1 } } ],
		[
			'an offset that is not a whole number',
			{ ...caret, start: { ...start, offset: 1.5 } },
		],
		[
			'a field with no offset',
			{ ...caret, start: { syncId: 'b7', field: 'content' } },
		],
		[
			'a block id that is not text',
			{ ...caret, start: { ...start, syncId: 7 } },
		],
		[
			'a block id that is too long',
			{ ...caret, start: { ...start, syncId: 'x'.repeat( 201 ) } },
		],
		[ 'a range with a broken end', { ...range, end: {} } ],
	] )( 'refuses %s', ( _name, value ) => {
		expect( readCaretState( value ) ).toBeNull();
	} );

	it.each( [
		[ 'an area with no text', { area: 'post-title' } ],
		[ 'a caret in an area', { area: 'post-title', start: 5 } ],
		[
			'a range in an area',
			{ area: 'post-title', start: 2, end: 5, direction: 'b' },
		],
	] )( 'reads %s', ( _name, value ) => {
		expect( readCaretState( { ...value, extra: 1 } ) ).toEqual( value );
	} );

	it.each( [
		[ 'no name', { area: '' } ],
		[ 'a name that is too long', { area: 'x'.repeat( 201 ) } ],
		[ 'a negative offset', { area: 'post-title', start: -1 } ],
		[ 'a broken last end', { area: 'post-title', start: 1, end: 'x' } ],
	] )( 'refuses an area caret with %s', ( _name, value ) => {
		expect( readCaretState( value ) ).toBeNull();
	} );

	it( 'compares two carets with their stamps', () => {
		const a = readCaretState( caret );
		const b = readCaretState( caret );
		const later = readCaretState( { ...caret, seq: 341 } );

		expect( areCaretsEqual( a, b ) ).toBe( true );
		expect( areCaretsEqual( a, later ) ).toBe( false );
		expect( areCaretsEqual( a, null ) ).toBe( false );
		expect( areCaretsEqual( null, undefined ) ).toBe( true );
	} );
} );
