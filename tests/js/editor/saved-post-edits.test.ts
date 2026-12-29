/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';

/**
 * WordPress dependencies
 */
import { createBlock, serialize, type Block } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import { createEditorBlockBuilder } from '../../../plugins/real-time-collaboration/src/editor/apply';
import {
	attributeDefaults,
	rawContent,
	richTextFields,
	saveMarkup,
	savedMarkup,
	withAttributeDefaults,
} from '../../../plugins/real-time-collaboration/src/editor/block-types';
import {
	captureBlockOperations,
	type CaptureResult,
} from '../../../plugins/real-time-collaboration/src/editor/capture';
import type {
	BlockOperation,
	EditorBlock,
} from '../../../plugins/real-time-collaboration/src/editor/gutenberg-contract';
import { createBlockIdentityTable } from '../../../plugins/real-time-collaboration/src/editor/identity';
import {
	applyDerivedIntents,
	deriveIntents,
	engineDocumentToBlocks,
} from '../../../plugins/real-time-collaboration/src/engines/intent-log-bridge';
import { getBlock } from '../../../plugins/real-time-collaboration/src/engines/intent-log/document.js';
import type { EngineDocument } from '../../../plugins/real-time-collaboration/src/engines/intent-log/engine-types';
import { withCoreBlocks } from './core-blocks';
import { firstDocument } from './first-document';

/*
 * Edits to a block of a post that was saved outside a collaboration
 * session.
 *
 * Such a block states in the document only what its block comment
 * states. The rest is in its saved markup, and the editor shows it. An
 * edit has to be read against what the editor showed, and nothing the
 * person did not touch may be lost or sent.
 */

const IMAGE =
	'<!-- wp:image -->\n<figure class="wp-block-image"><img src="https://example.com/photo.jpg" alt="A photo"/><figcaption class="wp-element-caption">Image caption</figcaption></figure>\n<!-- /wp:image -->';
const LINKED_IMAGE =
	'<!-- wp:image {"linkDestination":"custom"} -->\n<figure class="wp-block-image"><a href="https://example.com/to"><img src="https://example.com/photo.jpg" alt=""/></a></figure>\n<!-- /wp:image -->';
const BUTTONS =
	'<!-- wp:buttons -->\n<div class="wp-block-buttons"><!-- wp:button -->\n<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.com/go">Click me</a></div>\n<!-- /wp:button --></div>\n<!-- /wp:buttons -->';
const TABLE =
	'<!-- wp:table -->\n<figure class="wp-block-table"><table class="has-fixed-layout"><tbody><tr><td>a1</td><td>b1</td></tr></tbody></table></figure>\n<!-- /wp:table -->';
const CODE =
	'<!-- wp:code -->\n<pre class="wp-block-code"><code>const a = 1;</code></pre>\n<!-- /wp:code -->';
const HEADING =
	'<!-- wp:heading -->\n<h2 id="the-anchor" class="wp-block-heading">A heading</h2>\n<!-- /wp:heading -->';
const HTML = '<!-- wp:html -->\n<div class="x">Raw</div>\n<!-- /wp:html -->';

/** One opened post: the document, and the editor's blocks built from it. */
interface Opened {
	doc: EngineDocument;
	blocks: EditorBlock[];
	/** The editor's blocks for a later document. */
	blocksOf: ( doc: EngineDocument ) => EditorBlock[];
	/** Captures operations made on a document. */
	capture: (
		doc: EngineDocument,
		operations: BlockOperation[]
	) => CaptureResult;
	/** The content the editor would save for a document. */
	saved: ( doc: EngineDocument ) => string;
}

/**
 * Opens a post: builds the server's first document and the editor's
 * blocks from it, as the provider does.
 *
 * @param content The post's saved content.
 * @return The opened post.
 */
function open( content: string ): Opened {
	const doc = firstDocument( content );
	const ids = createBlockIdentityTable();
	let next = 0;
	const builder = createEditorBlockBuilder( {
		ids,
		richTextFields,
		rawContent,
		savedMarkup,
		withAttributeDefaults,
		mintClientId: () => `c${ ++next }`,
	} );

	return {
		doc,
		blocks: builder.build( doc ),
		blocksOf: ( from ) => builder.build( from ),
		capture: ( from, operations ) =>
			captureBlockOperations( from, operations, {
				ids,
				richTextFields,
				rawContent,
				saveMarkup,
				savedMarkup,
				attributeDefaults,
			} ),
		saved: ( from ) =>
			serialize( builder.build( from ) as Block[] )
				.replace( / \{"metadata":\{"syncId":"[^"]+"\}\}/g, '' )
				.replace( /,"metadata":\{"syncId":"[^"]+"\}/g, '' )
				.replace( /"metadata":\{"syncId":"[^"]+"\},/g, '' ),
	};
}

const types = ( result: CaptureResult ) =>
	result.intents.map( ( intent ) => intent.type );

describe( 'editing a block of a post saved outside a session', () => {
	withCoreBlocks();

	it( 'keeps the address and the caption of an image whose alternative text changes', () => {
		const post = open( IMAGE );
		const result = post.capture( post.doc, [
			{
				type: 'set-attribute',
				clientId: post.blocks[ 0 ].clientId,
				attribute: 'alt',
				previousValue: 'A photo',
				value: 'A new text',
			},
		] );

		expect( result.counters.droppedIntents ).toBe( 0 );
		expect( post.saved( result.doc ) ).toBe(
			IMAGE.replace( 'alt="A photo"', 'alt="A new text"' )
		);
		// The one value that changed is the one value that is sent.
		expect(
			result.intents
				.filter( ( intent ) => 'set_attr' === intent.type )
				.map( ( intent ) => intent.payload.key )
		).toEqual( [ 'alt' ] );
	} );

	it( 'writes a caption down before its first edit, and edits it by letter', () => {
		const post = open( IMAGE );
		const result = post.capture( post.doc, [
			{
				type: 'set-attribute',
				clientId: post.blocks[ 0 ].clientId,
				attribute: 'caption',
				previousValue: 'Image caption',
				value: 'Image caption!',
			},
		] );

		expect( result.counters ).toEqual( {
			stalePreviousValue: 0,
			caretFallback: 0,
			unknownClientId: 0,
			droppedIntents: 0,
		} );
		// The text as it was, as a whole, and not as part of the edit.
		expect( result.statedFirst ).toBe( 1 );
		expect( result.intents[ 0 ] ).toEqual( {
			type: 'set_text',
			payload: {
				syncId: 'g-0',
				field: 'caption',
				newText: 'Image caption',
				seenVersion: 0,
			},
		} );
		// Then the one letter.
		expect( result.intents[ 1 ] ).toMatchObject( {
			type: 'edit_text',
			payload: {
				syncId: 'g-0',
				field: 'caption',
				ops: [ { retain: 13 }, { insert: '!' } ],
			},
		} );
		expect( getBlock( result.doc, 'g-0' )?.fields.caption.text ).toBe(
			'Image caption!'
		);
		expect( post.saved( result.doc ) ).toBe(
			IMAGE.replace( 'Image caption', 'Image caption!' )
		);
	} );

	it( 'does not write a caption down twice', () => {
		const post = open( IMAGE );
		const clientId = post.blocks[ 0 ].clientId;
		const first = post.capture( post.doc, [
			{
				type: 'set-attribute',
				clientId,
				attribute: 'caption',
				previousValue: 'Image caption',
				value: 'Image caption!',
			},
		] );
		const second = post.capture( first.doc, [
			{
				type: 'set-attribute',
				clientId,
				attribute: 'caption',
				previousValue: 'Image caption!',
				value: 'Image caption!?',
			},
		] );

		expect( second.statedFirst ).toBe( 0 );
		expect( types( second ) ).not.toContain( 'set_text' );
		expect( post.saved( second.doc ) ).toBe(
			IMAGE.replace( 'Image caption', 'Image caption!?' )
		);
	} );

	it( 'keeps a caption with formats when it is written down', () => {
		const content = IMAGE.replace(
			'Image caption',
			'Image <strong>caption</strong>'
		);
		const post = open( content );
		const result = post.capture( post.doc, [
			{
				type: 'set-attribute',
				clientId: post.blocks[ 0 ].clientId,
				attribute: 'caption',
				previousValue: 'Image <strong>caption</strong>',
				value: 'An image <strong>caption</strong>',
			},
		] );

		expect( result.counters.droppedIntents ).toBe( 0 );
		expect( post.saved( result.doc ) ).toBe(
			content.replace( 'Image <strong>', 'An image <strong>' )
		);
	} );

	it( 'removes a caption that is deleted, and keeps it removed', () => {
		const post = open( IMAGE );
		const result = post.capture( post.doc, [
			{
				type: 'set-attribute',
				clientId: post.blocks[ 0 ].clientId,
				attribute: 'caption',
				previousValue: 'Image caption',
				value: '',
			},
		] );

		expect( post.saved( result.doc ) ).toBe(
			IMAGE.replace(
				'<figcaption class="wp-element-caption">Image caption</figcaption>',
				''
			)
		);
	} );

	it( 'edits the text of a button and keeps its link', () => {
		const post = open( BUTTONS );
		const button = post.blocks[ 0 ].innerBlocks[ 0 ];
		const result = post.capture( post.doc, [
			{
				type: 'set-attribute',
				clientId: button.clientId,
				attribute: 'text',
				previousValue: 'Click me',
				value: 'Click me now',
			},
		] );

		expect( result.counters.droppedIntents ).toBe( 0 );
		expect( post.saved( result.doc ) ).toBe(
			BUTTONS.replace( 'Click me', 'Click me now' )
		);
	} );

	it( 'removes a link that the markup held', () => {
		const post = open( LINKED_IMAGE );
		const clientId = post.blocks[ 0 ].clientId;
		const result = post.capture( post.doc, [
			{
				type: 'set-attribute',
				clientId,
				attribute: 'href',
				previousValue: 'https://example.com/to',
				value: undefined,
			},
			{
				type: 'set-attribute',
				clientId,
				attribute: 'linkDestination',
				previousValue: 'custom',
				value: 'none',
			},
		] );

		expect( result.counters.droppedIntents ).toBe( 0 );
		expect( post.saved( result.doc ) ).toBe(
			'<!-- wp:image {"linkDestination":"none"} -->\n<figure class="wp-block-image"><img src="https://example.com/photo.jpg" alt=""/></figure>\n<!-- /wp:image -->'
		);
	} );

	it( 'removes a link that was changed after the post was opened', () => {
		const post = open( LINKED_IMAGE );
		const clientId = post.blocks[ 0 ].clientId;
		const changed = post.capture( post.doc, [
			{
				type: 'set-attribute',
				clientId,
				attribute: 'href',
				previousValue: 'https://example.com/to',
				value: 'https://example.com/other',
			},
		] );
		const result = post.capture( changed.doc, [
			{
				type: 'set-attribute',
				clientId,
				attribute: 'href',
				previousValue: 'https://example.com/other',
				value: undefined,
			},
			{
				type: 'set-attribute',
				clientId,
				attribute: 'linkDestination',
				previousValue: 'custom',
				value: 'none',
			},
		] );

		expect( getBlock( result.doc, 'g-0' )?.attrs ).not.toHaveProperty(
			'href'
		);
		expect( post.saved( result.doc ) ).toBe(
			'<!-- wp:image {"linkDestination":"none"} -->\n<figure class="wp-block-image"><img src="https://example.com/photo.jpg" alt=""/></figure>\n<!-- /wp:image -->'
		);
	} );

	it( 'removes the link of a button that was changed after the post was opened', () => {
		const post = open( BUTTONS );
		const { clientId } = post.blocks[ 0 ].innerBlocks[ 0 ];
		const changed = post.capture( post.doc, [
			{
				type: 'set-attribute',
				clientId,
				attribute: 'url',
				previousValue: 'https://example.com/go',
				value: 'https://example.com/other',
			},
		] );
		const result = post.capture( changed.doc, [
			{
				type: 'set-attribute',
				clientId,
				attribute: 'url',
				previousValue: 'https://example.com/other',
				value: undefined,
			},
		] );

		expect( post.saved( changed.doc ) ).toBe(
			BUTTONS.replace( 'example.com/go', 'example.com/other' )
		);
		expect( post.saved( result.doc ) ).toBe(
			BUTTONS.replace( ' href="https://example.com/go"', '' )
		);
	} );

	it( 'removes the link of a button made after the post was opened', () => {
		const post = open( BUTTONS );
		const button = createBlock( 'core/button', {
			text: 'New',
			url: 'https://example.com/new',
		} ) as EditorBlock;
		const made = post.capture( post.doc, [
			{
				type: 'insert',
				block: button,
				parent: post.blocks[ 0 ].clientId,
				before: null,
			},
		] );
		const result = post.capture( made.doc, [
			{
				type: 'set-attribute',
				clientId: button.clientId,
				attribute: 'url',
				previousValue: 'https://example.com/new',
				value: undefined,
			},
		] );
		const added =
			'<!-- /wp:button -->\n\n<!-- wp:button -->\n<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.com/new">New</a></div>\n<!-- /wp:button -->';

		expect( post.saved( made.doc ) ).toBe(
			BUTTONS.replace( '<!-- /wp:button -->', added )
		);
		expect( post.saved( result.doc ) ).toBe(
			BUTTONS.replace(
				'<!-- /wp:button -->',
				added.replace( ' href="https://example.com/new"', '' )
			)
		);
	} );

	it( 'removes a changed link when the block arrives whole, and when two documents are compared', () => {
		const post = open( LINKED_IMAGE );
		const changed = post.capture( post.doc, [
			{
				type: 'set-attribute',
				clientId: post.blocks[ 0 ].clientId,
				attribute: 'href',
				previousValue: 'https://example.com/to',
				value: 'https://example.com/other',
			},
		] );
		const [ shown ] = post.blocksOf( changed.doc );
		// The block as the editor holds it once the link is removed.
		const attributes = {
			...Object.fromEntries(
				Object.entries( shown.attributes ).filter(
					( [ name ] ) => 'href' !== name
				)
			),
			linkDestination: 'none',
		};
		const expected =
			'<!-- wp:image {"linkDestination":"none"} -->\n<figure class="wp-block-image"><img src="https://example.com/photo.jpg" alt=""/></figure>\n<!-- /wp:image -->';

		const replaced = post.capture( changed.doc, [
			{ type: 'remove', clientId: shown.clientId },
			{
				type: 'insert',
				block: { ...shown, attributes, clientId: 'again' },
				parent: null,
				before: null,
			},
		] );
		const derived = deriveIntents(
			changed.doc,
			[ { ...shown, attributes } ],
			{
				richTextFields,
				rawContent,
				saveMarkup,
				savedMarkup,
				attributeDefaults,
			}
		);

		expect( post.saved( replaced.doc ) ).toBe( expected );
		expect(
			post.saved(
				applyDerivedIntents( changed.doc, derived?.intents ?? [] )
			)
		).toBe( expected );
	} );

	it( 'changes one cell of a table and keeps the others', () => {
		const post = open( TABLE );
		const table = post.blocks[ 0 ];
		const body = [
			{
				cells: [
					{ content: 'a1', tag: 'td' },
					{ content: 'changed', tag: 'td' },
				],
			},
		];
		const result = post.capture( post.doc, [
			{
				type: 'set-attribute',
				clientId: table.clientId,
				attribute: 'body',
				previousValue: table.attributes.body,
				value: body,
			},
		] );

		expect( result.counters.droppedIntents ).toBe( 0 );
		expect( post.saved( result.doc ) ).toBe(
			TABLE.replace( '<td>b1</td>', '<td>changed</td>' )
		);
	} );

	it( 'types in a code block without a second code element', () => {
		const post = open( CODE );
		const result = post.capture( post.doc, [
			{
				type: 'set-attribute',
				clientId: post.blocks[ 0 ].clientId,
				attribute: 'content',
				previousValue: 'const a = 1;',
				value: 'const a = 12;',
			},
		] );

		expect( result.counters.droppedIntents ).toBe( 0 );
		expect( post.saved( result.doc ) ).toBe(
			CODE.replace( 'const a = 1;', 'const a = 12;' )
		);
	} );

	it( 'removes an anchor that only the markup held', () => {
		const post = open( HEADING );
		const result = post.capture( post.doc, [
			{
				type: 'set-attribute',
				clientId: post.blocks[ 0 ].clientId,
				attribute: 'anchor',
				previousValue: 'the-anchor',
				value: undefined,
			},
		] );

		expect( post.saved( result.doc ) ).toBe(
			'<!-- wp:heading -->\n<h2 class="wp-block-heading">A heading</h2>\n<!-- /wp:heading -->'
		);
	} );

	it( 'keeps a Custom HTML block whole once it is edited', () => {
		const post = open( HTML );
		const result = post.capture( post.doc, [
			{
				type: 'set-block-property',
				clientId: post.blocks[ 0 ].clientId,
				property: 'innerContent',
				previousValue: [ '<div class="x">Raw</div>' ],
				value: [ '<div class="x">Raw more</div>' ],
			},
		] );

		expect( result.counters.droppedIntents ).toBe( 0 );
		expect( getBlock( result.doc, 'g-0' )?.attrs ).toEqual( {} );
		expect( post.saved( result.doc ) ).toBe(
			HTML.replace( 'Raw', 'Raw more' )
		);
	} );

	it.each( [ IMAGE, LINKED_IMAGE, BUTTONS, TABLE, CODE, HEADING ] )(
		'sends nothing for a block that is taken out and put back unchanged: %#',
		( content ) => {
			const post = open( content );
			const [ block ] = post.blocks;
			const result = post.capture( post.doc, [
				{ type: 'remove', clientId: block.clientId },
				{
					type: 'insert',
					block: { ...block, clientId: 'again' },
					parent: null,
					before: null,
				},
			] );

			expect( result.intents ).toEqual( [] );
		}
	);

	it.each( [ IMAGE, LINKED_IMAGE, BUTTONS, TABLE, CODE, HEADING, HTML ] )(
		'finds nothing to send when the document is compared with its own blocks: %#',
		( content ) => {
			const doc = firstDocument( content );

			expect(
				deriveIntents(
					doc,
					engineDocumentToBlocks(
						doc,
						richTextFields,
						rawContent,
						savedMarkup
					),
					{ richTextFields, rawContent, saveMarkup, savedMarkup }
				)
			).toBeNull();
		}
	);

	it( 'writes a changed caption as a whole when two documents are compared', () => {
		const doc = firstDocument( IMAGE );
		const [ image ] = engineDocumentToBlocks(
			doc,
			richTextFields,
			rawContent,
			savedMarkup
		);
		const derived = deriveIntents(
			doc,
			[
				{
					...image,
					attributes: { ...image.attributes, caption: 'Another' },
				},
			],
			{ richTextFields, rawContent, saveMarkup, savedMarkup }
		);

		expect(
			derived?.intents.filter(
				( intent ) => 'caption' === intent.payload.field
			)
		).toEqual( [
			{
				type: 'set_text',
				payload: {
					syncId: 'g-0',
					field: 'caption',
					newText: 'Another',
					seenVersion: 0,
				},
			},
		] );
		// Nothing but the caption and the markup around it.
		expect(
			derived?.intents.some( ( intent ) => 'set_attr' === intent.type )
		).toBe( false );
	} );
} );
