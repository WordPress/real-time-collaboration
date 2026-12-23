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
import type { EngineDocument } from '../../../plugins/real-time-collaboration/src/engines/intent-log/engine-types';
import {
	captureTextField,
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
		const intents = captureTextField(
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
	} );

	it( 'is no edit when the value is the same text', () => {
		const doc = documentWith( 'rich', 'Tom &amp; Jerry' );

		// Another spelling of the same title.
		expect(
			captureTextField( doc, 'title', 'rich', 'Tom & Jerry' )
		).toEqual( [] );
	} );

	it( 'brings the formats of a title along', () => {
		const doc = documentWith( 'rich', 'Hello world' );
		const value = 'Hello <em>brave</em> world';
		const intents = captureTextField( doc, 'title', 'rich', value );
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
		const intents = captureTextField( doc, 'title', 'rich', value );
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
		const intents = captureTextField( doc, 'title', 'rich', 'New' );

		expect( applyTo( doc, intents ).entity?.fields.title.text ).toBe(
			'New'
		);
	} );
} );
