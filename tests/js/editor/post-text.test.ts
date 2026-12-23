/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';

/**
 * Internal dependencies
 */
import {
	createDocument,
	ENTITY_ID,
} from '../../../plugins/real-time-collaboration/src/engines/intent-log/document.js';
import { applyIntent } from '../../../plugins/real-time-collaboration/src/engines/intent-log/reducer.js';
import type {
	EngineDocument,
	IntentEnvelope,
	TextOp,
} from '../../../plugins/real-time-collaboration/src/engines/intent-log/engine-types';
import {
	captureTextField,
	moveTextSelection,
	textFieldEdits,
	textFieldsOf,
	textKindOf,
	toTextField,
	toTextValue,
	type TextKind,
} from '../../../plugins/real-time-collaboration/src/editor/post-text';
import type { CapturedIntent } from '../../../plugins/real-time-collaboration/src/editor/capture';

/*
 * A new value of one of the post's text fields, turned into the edits
 * that merge letter by letter.
 */

/**
 * A document with one text field.
 *
 * @param kind  How the field's value is written.
 * @param value The value.
 * @return The document.
 */
function documentWith( kind: TextKind, value: string ): EngineDocument {
	return createDocument(
		[],
		{},
		{
			fields: { title: toTextField( kind, value ) },
			kinds: { title: kind },
		}
	);
}

/**
 * Applies captured edits to a document, as the engine does.
 *
 * @param doc     The document.
 * @param intents The edits.
 * @return The document after them.
 */
function applyTo(
	doc: EngineDocument,
	intents: CapturedIntent[]
): EngineDocument {
	return intents.reduce( ( result, { type, payload }, index ) => {
		const { doc: next, verdict } = applyIntent( result, {
			intentId: `i-${ index }`,
			authorTabId: 'tab',
			baseSeq: 0,
			txnId: null,
			type,
			payload,
		} );

		expect( verdict.status ).toBe( 'applied' );

		return next;
	}, doc );
}

/**
 * A stored row that edits the title.
 *
 * @param ops The steps.
 * @return The row.
 */
function titleRow( ops: TextOp[] ): IntentEnvelope {
	return {
		intentId: 'row',
		authorTabId: 'other',
		baseSeq: 0,
		txnId: null,
		type: 'edit_text',
		payload: { syncId: ENTITY_ID, field: 'title', ops },
	};
}

describe( 'the text fields of a document', () => {
	it( 'are the ones the room’s first document names', () => {
		const doc = createDocument(
			[],
			{ status: 'draft' },
			{
				fields: { title: { text: 'Hi' }, excerpt: { text: 'There' } },
				kinds: { title: 'rich', excerpt: 'plain' },
			}
		);

		expect( textKindOf( doc, 'title' ) ).toBe( 'rich' );
		expect( textKindOf( doc, 'excerpt' ) ).toBe( 'plain' );
		expect( textKindOf( doc, 'status' ) ).toBeNull();
		expect( textFieldsOf( doc ).map( ( { name } ) => name ) ).toEqual( [
			'title',
			'excerpt',
		] );
	} );

	it( 'are none in a document without any', () => {
		const doc = createDocument( [], { title: 'Hi' } );

		expect( textKindOf( doc, 'title' ) ).toBeNull();
		expect( textFieldsOf( doc ) ).toEqual( [] );
	} );

	it( 'reads markup as letters and formats, and writes it back', () => {
		const field = toTextField( 'rich', 'Tom &amp; <em>Jerry</em>' );

		expect( field.text ).toBe( 'Tom & Jerry' );
		expect( toTextValue( 'rich', field ) ).toBe(
			'Tom &amp; <em>Jerry</em>'
		);
	} );

	it( 'takes plain text letter for letter', () => {
		const field = toTextField( 'plain', 'Tom &amp; <em>Jerry</em>\r\nx' );

		expect( field ).toEqual( {
			text: 'Tom &amp; <em>Jerry</em>\nx',
			formats: [],
		} );
		expect( toTextValue( 'plain', field ) ).toBe(
			'Tom &amp; <em>Jerry</em>\nx'
		);
	} );
} );

describe( 'a new value of a text field', () => {
	it( 'becomes one edit that holds only what changed', () => {
		const doc = documentWith( 'rich', 'Hello world' );
		const { intents, editorIsBehind } = captureTextField(
			doc,
			'title',
			'rich',
			'Hello brave world'
		);

		expect( intents ).toEqual( [
			{
				type: 'edit_text',
				payload: {
					syncId: ENTITY_ID,
					field: 'title',
					ops: [ { retain: 6 }, { insert: 'brave ' } ],
				},
			},
		] );
		expect( editorIsBehind ).toBe( false );
	} );

	it( 'is no edit when the value is the same text', () => {
		const doc = documentWith( 'rich', 'Tom &amp; Jerry' );

		// Another spelling of the same title.
		expect(
			captureTextField( doc, 'title', 'rich', 'Tom & Jerry' ).intents
		).toEqual( [] );
	} );

	it( 'brings the formats of a title along', () => {
		const doc = documentWith( 'rich', 'Hello world' );
		const value = 'Hello <em>brave</em> world';
		const { intents } = captureTextField( doc, 'title', 'rich', value );
		const after = applyTo( doc, intents );

		expect(
			toTextValue(
				'rich',
				after.entity?.fields.title ?? toTextField( 'rich', '' )
			)
		).toBe( value );
	} );

	it( 'changes a format without changing the text', () => {
		const doc = documentWith( 'rich', 'Hello world' );
		const value = 'Hello <strong>world</strong>';
		const { intents } = captureTextField( doc, 'title', 'rich', value );
		const after = applyTo( doc, intents );

		expect( intents.length ).toBeGreaterThan( 0 );
		expect( after.entity?.fields.title.text ).toBe( 'Hello world' );
		expect(
			toTextValue(
				'rich',
				after.entity?.fields.title ?? toTextField( 'rich', '' )
			)
		).toBe( value );
	} );

	it( 'fills a field the document does not hold yet', () => {
		const doc = createDocument(
			[],
			{},
			{ fields: { title: { text: '' } }, kinds: { title: 'rich' } }
		);
		const { intents } = captureTextField( doc, 'title', 'rich', 'New' );

		expect( applyTo( doc, intents ).entity?.fields.title.text ).toBe(
			'New'
		);
	} );

	it( 'uses the caret to tell which of several equal letters was typed', () => {
		const doc = documentWith( 'plain', 'aaa' );
		const { intents } = captureTextField( doc, 'title', 'plain', 'aaaa', {
			hint: { after: 2 },
		} );

		expect( intents[ 0 ].payload.ops ).toEqual( [
			{ retain: 1 },
			{ insert: 'a' },
		] );
	} );
} );

describe( 'a value from an element that was behind the document', () => {
	// The element showed "Hello world". Someone added the "!" meanwhile.
	const doc = documentWith( 'plain', 'Hello world!' );
	const stale = {
		seq: 7,
		text: 'Hello world',
		edits: [ [ { retain: 11 }, { insert: '!' } ] ],
	};

	it( 'keeps what the element did not show', () => {
		const { intents, editorIsBehind } = captureTextField(
			doc,
			'title',
			'plain',
			'Oh, Hello world',
			{ stale }
		);

		expect( applyTo( doc, intents ).entity?.fields.title.text ).toBe(
			'Oh, Hello world!'
		);
		// The editor holds the element's value, without the "!".
		expect( editorIsBehind ).toBe( true );
	} );

	it( 'is no edit when the person changed nothing', () => {
		const { intents, editorIsBehind } = captureTextField(
			doc,
			'title',
			'plain',
			'Hello world',
			{ stale }
		);

		expect( intents ).toEqual( [] );
		expect( editorIsBehind ).toBe( true );
	} );

	it( 'is compared with the document when the element showed it after all', () => {
		const { intents, editorIsBehind } = captureTextField(
			doc,
			'title',
			'plain',
			'Hello world!?',
			{ stale }
		);

		expect( applyTo( doc, intents ).entity?.fields.title.text ).toBe(
			'Hello world!?'
		);
		expect( editorIsBehind ).toBe( false );
	} );

	it( 'keeps the original edit and its base when two changes overlap', () => {
		// Someone rewrote "world". The person did too, in the old text.
		const rewritten = documentWith( 'plain', 'Hello planet' );
		const { intents, editorIsBehind } = captureTextField(
			rewritten,
			'title',
			'plain',
			'Hello globe',
			{
				stale: {
					seq: 7,
					text: 'Hello world',
					edits: [
						[ { retain: 6 }, { delete: 5 }, { insert: 'planet' } ],
					],
				},
			}
		);

		expect( intents[ 0 ].baseSeq ).toBe( 7 );
		const original = documentWith( 'plain', 'Hello world' );
		expect( applyTo( original, intents ).entity?.fields.title.text ).toBe(
			'Hello globe'
		);
		expect( editorIsBehind ).toBe( true );
	} );
} );

describe( 'the edits a row makes to a text field', () => {
	it( 'are the row’s own steps', () => {
		const ops: TextOp[] = [ { insert: 'Oh, ' } ];

		expect( textFieldEdits( titleRow( ops ), 'title' ) ).toEqual( [ ops ] );
	} );

	it( 'are none for another field or a block', () => {
		const row = titleRow( [ { insert: 'x' } ] );

		expect( textFieldEdits( row, 'excerpt' ) ).toEqual( [] );
		expect(
			textFieldEdits(
				{
					...row,
					payload: { syncId: 'p1', field: 'title', ops: [] },
				},
				'title'
			)
		).toEqual( [] );
	} );
} );

describe( 'a selection in a text field, through someone else’s edits', () => {
	const typedInFront = [ titleRow( [ { insert: 'Oh, ' } ] ) ];

	it( 'moves along with text typed in front of it', () => {
		expect(
			moveTextSelection( { start: 5 }, typedInFront, 'title' )
		).toEqual( { start: 9 } );
	} );

	it( 'stays for text typed behind it', () => {
		const rows = [ titleRow( [ { retain: 11 }, { insert: '!' } ] ) ];

		expect( moveTextSelection( { start: 5 }, rows, 'title' ) ).toEqual( {
			start: 5,
		} );
	} );

	it( 'stays in front of text typed exactly at the caret', () => {
		const rows = [ titleRow( [ { retain: 5 }, { insert: ',' } ] ) ];

		expect( moveTextSelection( { start: 5 }, rows, 'title' ) ).toEqual( {
			start: 5,
		} );
	} );

	it( 'does not grow a range by text typed at its ends', () => {
		const rows = [
			titleRow( [ { retain: 6 }, { insert: '[' } ] ),
			titleRow( [ { retain: 12 }, { insert: ']' } ] ),
		];

		// "world" was selected in "Hello world".
		expect(
			moveTextSelection(
				{ start: 6, end: 11, direction: 'f' },
				rows,
				'title'
			)
		).toEqual( { start: 7, end: 12, direction: 'f' } );
	} );

	it( 'becomes a caret when the selected text was removed', () => {
		const rows = [ titleRow( [ { retain: 5 }, { delete: 6 } ] ) ];

		expect(
			moveTextSelection(
				{ start: 6, end: 11, direction: 'f' },
				rows,
				'title'
			)
		).toEqual( { start: 5 } );
	} );

	it( 'ignores edits to another field', () => {
		const rows = [
			{
				...titleRow( [] ),
				payload: {
					syncId: ENTITY_ID,
					field: 'excerpt',
					ops: [ { insert: 'Oh, ' } ],
				},
			},
		];

		expect( moveTextSelection( { start: 5 }, rows, 'title' ) ).toEqual( {
			start: 5,
		} );
	} );
} );
