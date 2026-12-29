/**
 * External dependencies
 */
import {
	afterEach,
	beforeEach,
	describe,
	expect,
	it,
	jest,
} from '@jest/globals';

/**
 * WordPress dependencies
 */
import { parse, serialize, type Block } from '@wordpress/blocks';
import { addFilter, removeFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import type {
	EditOperation,
	EditorBlock,
	EntitySyncContext,
	EntitySyncRecord,
	EntitySyncRecordHandlers,
} from '../../../plugins/real-time-collaboration/src/editor/gutenberg-contract';
import { createIntentLogProvider } from '../../../plugins/real-time-collaboration/src/editor/provider';
import { resetProviderCreatorsForTesting } from '../../../plugins/real-time-collaboration/src/registry/transports';
import type {
	EngineSessionCodec,
	ProviderCreator,
} from '../../../plugins/real-time-collaboration/src/registry/types';
import { withCoreBlocks } from './core-blocks';
import { firstDocumentBlocks } from './first-document';
import {
	connectToWire,
	createWireServer,
	type WireLink,
	type WireServer,
} from './wire';

/*
 * The provider on a post that was saved outside a collaboration session,
 * with the real core block types. The editor parses the saved content,
 * and the server builds the room's first document from the same content
 * without knowing any block type (see first-document.ts).
 *
 * The server and the transport are the stand-ins in wire.ts.
 */

const IMAGE =
	'<!-- wp:image -->\n<figure class="wp-block-image"><img src="https://example.com/photo.jpg" alt="A photo"/><figcaption class="wp-element-caption">Image caption</figcaption></figure>\n<!-- /wp:image -->';
const TABLE =
	'<!-- wp:table -->\n<figure class="wp-block-table"><table class="has-fixed-layout"><tbody><tr><td>a1</td><td>b1</td></tr></tbody></table></figure>\n<!-- /wp:table -->';
const BUTTONS =
	'<!-- wp:buttons -->\n<div class="wp-block-buttons"><!-- wp:button -->\n<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.com/go">Click me</a></div>\n<!-- /wp:button --></div>\n<!-- /wp:buttons -->';
const PARAGRAPH =
	'<!-- wp:paragraph -->\n<p>Plain text</p>\n<!-- /wp:paragraph -->';
const POST = [ IMAGE, TABLE, BUTTONS, PARAGRAPH ].join( '\n\n' );

const FILTER = 'sync.providers';
const NAMESPACE = 'real-time-collaboration/provider-saved-post-test';

/** The server every tab of the current test connects to. */
let wire: WireServer;
/** The connection of every session the provider made, in order. */
let links: Array< { session: EngineSessionCodec; link: WireLink } > = [];

const transport: ProviderCreator = async ( { session } ) => {
	links.push( {
		session,
		link: connectToWire(
			wire,
			session as Parameters< typeof connectToWire >[ 1 ]
		),
	} );

	return { destroy: () => {}, on: () => {} };
};

const context: EntitySyncContext = {
	getSyncConfig: ( kind ) => {
		if ( 'postType' === kind ) {
			return {};
		}

		return undefined;
	},
	recordHandlers: () => ( { onStatusChange: () => {} } ),
	collectionHandlers: () => ( { onStatusChange: () => {} } ),
};

/** One editor tab, with the provider behind it. */
interface Tab {
	provider: ReturnType< typeof createIntentLogProvider >;
	/** The blocks the editor holds: the parsed ones, then each push. */
	blocks: () => EditorBlock[];
	/** The content the editor would save, without the lasting ids. */
	saved: () => string;
	/**
	 * Sends one batch of operations as core-data would, and changes the
	 * editor's blocks as the editor does. Only attributes of a top-level
	 * block.
	 */
	edit: ( operations: EditOperation[] ) => void;
	/** Exchanges with the server, then runs the scheduled tasks. */
	sync: () => void;
}

/**
 * Opens the post in a new tab. The editor parses the saved content.
 *
 * @param content The post's saved content.
 * @return The tab.
 */
async function openTab( content: string ): Promise< Tab > {
	let editorBlocks = parse( content ) as EditorBlock[];
	const handlers: EntitySyncRecordHandlers = {
		editRecord: ( edits: EntitySyncRecord ) => {
			if ( Array.isArray( edits.blocks ) ) {
				editorBlocks = edits.blocks;
			}
		},
		getEditedRecord: async () => ( {} ),
		refetchRecord: async () => {},
		onUndoLevelOpened: () => {},
	};
	const provider = createIntentLogProvider( context, {
		fetchTaxonomies: async () => [],
		flushBeforeSave: async () => {},
	} );
	const before = links.length;

	await provider.load(
		'postType',
		'post',
		1,
		{
			title: { raw: 'Title' },
			status: 'draft',
			meta: {},
			blocks: editorBlocks,
		},
		handlers
	);

	const { link } = links[ before ];
	const sync = () => {
		link.settle();
		jest.runOnlyPendingTimers();
	};

	sync();

	return {
		provider,
		blocks: () => editorBlocks,
		saved: () =>
			serialize( editorBlocks as Block[] )
				.replace( / \{"metadata":\{"syncId":"[^"]+"\}\}/g, '' )
				.replace( /,"metadata":\{"syncId":"[^"]+"\}/g, '' )
				.replace( /"metadata":\{"syncId":"[^"]+"\},/g, '' ),
		edit: ( operations ) => {
			// core-data hands the batch over, then stores the edit.
			provider.applyEditBatch( 'postType', 'post', 1, {
				operations,
				options: { isCached: false, undoIgnore: false },
			} );

			for ( const operation of operations ) {
				if ( 'set-attribute' === operation.type ) {
					editorBlocks = editorBlocks.map( ( block ) => {
						if ( block.clientId !== operation.clientId ) {
							return block;
						}

						return {
							...block,
							attributes: {
								...block.attributes,
								[ operation.attribute ]: operation.value,
							},
						};
					} );
				}
			}
		},
		sync,
	};
}

describe( 'provider: a post saved outside a collaboration session', () => {
	withCoreBlocks();

	beforeEach( () => {
		jest.useFakeTimers();
		(
			window as { __experimentalEnableRealTimeCollaboration?: boolean }
		 ).__experimentalEnableRealTimeCollaboration = true;
		(
			window as { _wpCollaborationUserId?: number }
		 )._wpCollaborationUserId = 7;
		resetProviderCreatorsForTesting();
		addFilter( FILTER, NAMESPACE, () => [ transport ] );
		links = [];
		wire = createWireServer( firstDocumentBlocks( POST ) );
	} );

	afterEach( () => {
		removeFilter( FILTER, NAMESPACE );
		resetProviderCreatorsForTesting();
		jest.useRealTimers();
	} );

	it( 'opens with the image, the table and the button as they were saved', async () => {
		const parsed = parse( POST );
		const rows = wire.rowCount();
		const tab = await openTab( POST );

		expect( tab.saved() ).toBe( serialize( parsed ) );
		// The blocks got their lasting ids, so the editor's blocks were
		// written, and the server was sent nothing.
		expect(
			tab.blocks().every( ( block ) => {
				const { metadata } = block.attributes;

				return (
					!! metadata &&
					'object' === typeof metadata &&
					'syncId' in metadata
				);
			} )
		).toBe( true );
		expect( wire.rowCount() ).toBe( rows );
	} );

	it( 'shows a second person the caption the first one typed, with the image', async () => {
		const first = await openTab( POST );
		const second = await openTab( POST );
		const expected = serialize( parse( POST ) ).replace(
			'Image caption',
			'Image caption!'
		);

		first.edit( [
			{
				type: 'set-attribute',
				clientId: first.blocks()[ 0 ].clientId,
				attribute: 'caption',
				previousValue: 'Image caption',
				value: 'Image caption!',
			},
		] );
		first.sync();
		second.sync();

		expect( first.saved() ).toBe( expected );
		expect( second.saved() ).toBe( expected );
	} );

	it( 'undoes typing in a caption back to the saved caption, not to nothing', async () => {
		const first = await openTab( POST );
		const second = await openTab( POST );
		const saved = serialize( parse( POST ) );

		first.edit( [
			{
				type: 'set-attribute',
				clientId: first.blocks()[ 0 ].clientId,
				attribute: 'caption',
				previousValue: 'Image caption',
				value: 'Image caption!',
			},
		] );
		first.sync();

		expect(
			first.provider.undoHistory?.undo( 'postType', 'post', 1 )
		).toBe( true );
		first.sync();
		second.sync();

		expect( first.saved() ).toBe( saved );
		expect( second.saved() ).toBe( saved );
	} );

	it( 'shows a second person that a link was added and then removed', async () => {
		const first = await openTab( POST );
		const second = await openTab( POST );
		const saved = serialize( parse( POST ) );
		const { clientId } = first.blocks()[ 0 ];

		first.edit( [
			{
				type: 'set-attribute',
				clientId,
				attribute: 'href',
				previousValue: undefined,
				value: 'https://example.com/to',
			},
		] );
		first.sync();
		second.sync();

		expect( second.saved() ).toContain(
			'<a href="https://example.com/to">'
		);

		first.edit( [
			{
				type: 'set-attribute',
				clientId,
				attribute: 'href',
				previousValue: 'https://example.com/to',
				value: undefined,
			},
		] );
		first.sync();
		second.sync();

		expect( first.saved() ).toBe( saved );
		expect( second.saved() ).toBe( saved );
	} );

	it( 'keeps both changes when two people change different things of one image', async () => {
		const first = await openTab( POST );
		const second = await openTab( POST );

		first.edit( [
			{
				type: 'set-attribute',
				clientId: first.blocks()[ 0 ].clientId,
				attribute: 'alt',
				previousValue: 'A photo',
				value: 'A new text',
			},
		] );
		first.sync();
		second.sync();
		second.edit( [
			{
				type: 'set-attribute',
				clientId: second.blocks()[ 0 ].clientId,
				attribute: 'caption',
				previousValue: 'Image caption',
				value: 'Another caption',
			},
		] );
		second.sync();
		first.sync();

		const expected = serialize( parse( POST ) )
			.replace( 'alt="A photo"', 'alt="A new text"' )
			.replace( 'Image caption', 'Another caption' );

		expect( first.saved() ).toBe( expected );
		expect( second.saved() ).toBe( expected );
	} );

	it( 'keeps both changes when two people change different things of one image at the same moment', async () => {
		const first = await openTab( POST );
		const second = await openTab( POST );
		const rows = wire.rowCount();

		// Both change the image before either hears from the server.
		first.edit( [
			{
				type: 'set-attribute',
				clientId: first.blocks()[ 0 ].clientId,
				attribute: 'alt',
				previousValue: 'A photo',
				value: 'A new text',
			},
		] );
		second.edit( [
			{
				type: 'set-attribute',
				clientId: second.blocks()[ 0 ].clientId,
				attribute: 'caption',
				previousValue: 'Image caption',
				value: 'Another caption',
			},
		] );
		first.sync();
		second.sync();
		first.sync();
		second.sync();

		const expected = serialize( parse( POST ) )
			.replace( 'alt="A photo"', 'alt="A new text"' )
			.replace( 'Image caption', 'Another caption' );

		expect( wire.rowCount() ).toBeGreaterThan( rows );
		expect( first.saved() ).toBe( expected );
		expect( second.saved() ).toBe( expected );
	} );
} );
