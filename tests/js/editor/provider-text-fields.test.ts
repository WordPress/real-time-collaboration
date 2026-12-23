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
import { addFilter, removeFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import type { BlockSpec } from '../../../plugins/real-time-collaboration/src/engines/intent-log/document.js';
import type {
	EditOperation,
	EditorBlock,
	EntitySyncContext,
	EntitySyncRecord,
	EntitySyncRecordHandlers,
} from '../../../plugins/real-time-collaboration/src/editor/gutenberg-contract';
import {
	createIntentLogProvider,
	type IntentLogProviderOptions,
} from '../../../plugins/real-time-collaboration/src/editor/provider';
import { resetProviderCreatorsForTesting } from '../../../plugins/real-time-collaboration/src/registry/transports';
import type {
	EngineSessionCodec,
	ProviderCreator,
} from '../../../plugins/real-time-collaboration/src/registry/types';
import {
	connectToWire,
	createWireServer,
	type WireLink,
	type WireServer,
} from './wire';

/*
 * The post's text fields through the provider: the title, the excerpt and
 * a text meta key a plugin named merge letter by letter between two tabs.
 *
 * The tabs talk to the engine's reference server (wire.ts).
 */

jest.mock( '@wordpress/blocks', () => ( {
	getBlockType: () => undefined,
	getBlockContent: () => '',
	getSaveContent: () => '',
	serialize: () => '',
	serializeRawBlock: () => '',
	parse: () => [],
} ) );

const FILTER = 'sync.providers';
const NAMESPACE = 'real-time-collaboration/provider-text-fields-test';

let wire: WireServer;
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
	getSyncConfig: ( kind ) => ( 'postType' === kind ? {} : undefined ),
	recordHandlers: () => ( { onStatusChange: () => {} } ),
	collectionHandlers: () => ( { onStatusChange: () => {} } ),
};

const roomBlocks: BlockSpec[] = [
	{ syncId: 'p1', blockType: 'core/paragraph', text: 'Body' },
];

const editorBlocks = (): EditorBlock[] => [
	{
		clientId: 'c-1',
		name: 'core/paragraph',
		attributes: {
			content: 'Body',
			dropCap: false,
			metadata: { syncId: 'p1' },
		},
		innerBlocks: [],
	},
];

interface Tab {
	provider: ReturnType< typeof createIntentLogProvider >;
	pushes: EntitySyncRecord[];
	/** The newest value the editor was given for a field. */
	pushed: ( field: string ) => unknown;
	edit: ( operations: EditOperation[] ) => void;
	setField: ( field: string, previousValue: unknown, value: unknown ) => void;
	sync: () => void;
}

/**
 * Opens the post in a new tab.
 *
 * @param record The record the editor loaded.
 * @return The tab.
 */
async function openTab( record: EntitySyncRecord = {} ): Promise< Tab > {
	const pushes: EntitySyncRecord[] = [];
	const handlers: EntitySyncRecordHandlers = {
		editRecord: ( edits ) => {
			pushes.push( edits );
		},
		getEditedRecord: async () => ( {} ),
		refetchRecord: async () => {},
		onUndoLevelOpened: () => {},
	};
	const options: IntentLogProviderOptions = {
		fetchTaxonomies: async () => [],
		flushBeforeSave: async () => {},
	};
	const provider = createIntentLogProvider( context, options );
	const before = links.length;

	await provider.load(
		'postType',
		'post',
		1,
		{
			title: { raw: 'Hello world' },
			excerpt: { raw: 'An excerpt' },
			status: 'draft',
			meta: { subtitle: 'Sub', note: 'Note' },
			...record,
			blocks: editorBlocks(),
		},
		handlers
	);

	const { link } = links[ before ];
	const sync = () => {
		link.settle();
		jest.runOnlyPendingTimers();
	};
	const edit = ( operations: EditOperation[] ) =>
		provider.applyEditBatch( 'postType', 'post', 1, {
			operations,
			options: { isCached: false, undoIgnore: false },
		} );

	sync();

	return {
		provider,
		pushes,
		pushed: ( field ) =>
			pushes.filter( ( edits ) => field in edits ).at( -1 )?.[ field ],
		edit,
		setField: ( field, previousValue, value ) =>
			edit( [ { type: 'set-field', field, previousValue, value } ] ),
		sync,
	};
}

const titleOnServer = () => wire.doc().entity?.fields.title?.text;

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
	// The room as the server starts it: the title, the excerpt and the
	// subtitle are text. The note is a property like the status.
	wire = createWireServer(
		roomBlocks,
		{ status: 'draft', 'meta.note': 'Note' },
		{
			fields: {
				title: { text: 'Hello world' },
				excerpt: { text: 'An excerpt' },
				'meta.subtitle': { text: 'Sub' },
			},
			kinds: {
				title: 'rich',
				excerpt: 'plain',
				'meta.subtitle': 'plain',
			},
		}
	);
} );

afterEach( () => {
	removeFilter( FILTER, NAMESPACE );
	resetProviderCreatorsForTesting();
	jest.useRealTimers();
} );

describe( 'provider: the title merges', () => {
	it( 'keeps both changes when two people change different ends of the title', async () => {
		const alice = await openTab();
		const bob = await openTab();

		// Neither has seen the other's change.
		alice.setField( 'title', 'Hello world', 'Oh, Hello world' );
		bob.setField( 'title', 'Hello world', 'Hello world!' );
		alice.sync();
		bob.sync();
		alice.sync();

		expect( titleOnServer() ).toBe( 'Oh, Hello world!' );
		expect( alice.pushed( 'title' ) ).toBe( 'Oh, Hello world!' );
		expect( bob.pushed( 'title' ) ).toBe( 'Oh, Hello world!' );
		expect(
			alice.provider.conflicts.getOpenConflicts( 'postType/post', '1' )
		).toEqual( [] );
	} );

	it( 'sends a title change as a text edit, not as a whole value', async () => {
		const alice = await openTab();

		alice.setField( 'title', 'Hello world', 'Hello brave world' );
		alice.sync();

		expect( titleOnServer() ).toBe( 'Hello brave world' );
		expect( wire.doc().props?.title ).toBeUndefined();
	} );

	it( 'writes a title with `&` the way the editor does', async () => {
		const alice = await openTab();
		const bob = await openTab();

		alice.setField( 'title', 'Hello world', 'Hello &amp; world' );
		alice.sync();
		bob.sync();

		// One letter in the document, markup in the editor.
		expect( titleOnServer() ).toBe( 'Hello & world' );
		expect( bob.pushed( 'title' ) ).toBe( 'Hello &amp; world' );
	} );

	it( 'does not write the same title back in another spelling', async () => {
		wire = createWireServer(
			roomBlocks,
			{},
			{
				fields: { title: { text: 'Tom & Jerry' } },
				kinds: { title: 'rich' },
			}
		);

		// The saved title spells the `&` out.
		const tab = await openTab( { title: { raw: 'Tom & Jerry' } } );

		expect( tab.pushes.some( ( edits ) => 'title' in edits ) ).toBe(
			false
		);
	} );

	it( 'sets an overlapping change aside and lists it as a change to the title', async () => {
		const alice = await openTab();
		const bob = await openTab();

		alice.setField( 'title', 'Hello world', 'Hello planet' );
		bob.setField( 'title', 'Hello world', 'Hello globe' );
		alice.sync();
		bob.sync();
		alice.sync();

		expect( titleOnServer() ).toBe( 'Hello planet' );

		const [ conflict ] = bob.provider.conflicts.getOpenConflicts(
			'postType/post',
			'1'
		);

		expect( conflict.target ).toEqual( {
			type: 'property',
			name: 'title',
		} );
		expect( conflict.proposed ).toBe( 'Hello globe' );
		expect( conflict.current ).toBe( 'Hello planet' );
		// Bob's editor is brought to the title the room holds.
		expect( bob.pushed( 'title' ) ).toBe( 'Hello planet' );
	} );

	it( 'writes the accepted side of a set-aside title change as a text edit', async () => {
		const alice = await openTab();
		const bob = await openTab();

		alice.setField( 'title', 'Hello world', 'Hello planet' );
		bob.setField( 'title', 'Hello world', 'Hello globe' );
		alice.sync();
		bob.sync();
		alice.sync();

		const [ conflict ] = alice.provider.conflicts.getOpenConflicts(
			'postType/post',
			'1'
		);

		alice.provider.conflicts.resolveConflict(
			'postType/post',
			'1',
			conflict.id,
			{
				action: 'accept',
				content: conflict.proposed,
				current: conflict.current,
			}
		);
		alice.sync();
		bob.sync();

		expect( titleOnServer() ).toBe( 'Hello globe' );
		expect( bob.pushed( 'title' ) ).toBe( 'Hello globe' );
		expect(
			alice.provider.conflicts.getOpenConflicts( 'postType/post', '1' )
		).toEqual( [] );
	} );

	it( 'keeps the proposed title when a third tab has dropped the base', async () => {
		const alice = await openTab();
		const bob = await openTab();
		const carol = await openTab();

		alice.setField( 'title', 'Hello world', 'Hello planet' );
		bob.setField( 'title', 'Hello world', 'Hello globe' );
		alice.sync();
		carol.sync();
		alice.setField( 'excerpt', 'An excerpt', 'Another excerpt' );
		alice.sync();
		carol.sync();
		bob.sync();
		carol.sync();

		const [ conflict ] = carol.provider.conflicts.getOpenConflicts(
			'postType/post',
			'1'
		);
		expect( conflict.proposed ).toBe( 'Hello globe' );
		carol.provider.conflicts.resolveConflict(
			'postType/post',
			'1',
			conflict.id,
			{
				action: 'accept',
				content: conflict.proposed,
				current: conflict.current,
			}
		);
		carol.sync();
		expect( titleOnServer() ).toBe( 'Hello globe' );
	} );

	it( 'undoes a title change', async () => {
		const alice = await openTab();

		alice.setField( 'title', 'Hello world', 'Hello brave world' );
		alice.sync();
		alice.provider.undoHistory?.undo( 'postType', 'post', 1 );
		alice.sync();

		expect( titleOnServer() ).toBe( 'Hello world' );
		expect( alice.pushed( 'title' ) ).toBe( 'Hello world' );
	} );
} );

describe( 'provider: the excerpt and meta', () => {
	it( 'merges two changes to the excerpt', async () => {
		const alice = await openTab();
		const bob = await openTab();

		alice.setField( 'excerpt', 'An excerpt', 'An old excerpt' );
		bob.setField( 'excerpt', 'An excerpt', 'An excerpt.' );
		alice.sync();
		bob.sync();
		alice.sync();

		expect( wire.doc().entity?.fields.excerpt.text ).toBe(
			'An old excerpt.'
		);
		expect( alice.pushed( 'excerpt' ) ).toBe( 'An old excerpt.' );
	} );

	it( 'takes an excerpt letter for letter', async () => {
		const alice = await openTab();
		const bob = await openTab();

		alice.setField(
			'excerpt',
			'An excerpt',
			'An <b>excerpt</b> &amp; more'
		);
		alice.sync();
		bob.sync();

		expect( wire.doc().entity?.fields.excerpt ).toEqual( {
			text: 'An <b>excerpt</b> &amp; more',
			formats: [],
		} );
		expect( bob.pushed( 'excerpt' ) ).toBe(
			'An <b>excerpt</b> &amp; more'
		);
	} );

	it( 'propagates a text meta reset and lets the next edit start from empty text', async () => {
		const alice = await openTab();
		const bob = await openTab();

		alice.setField( 'meta', { subtitle: 'Sub' }, { subtitle: null } );
		alice.sync();
		bob.sync();

		expect( alice.pushed( 'meta' ) ).toBeUndefined();
		expect( bob.pushed( 'meta' ) ).toEqual( {
			subtitle: null,
			note: 'Note',
		} );
		expect( wire.doc().entity?.fields[ 'meta.subtitle' ].text ).toBe( '' );

		bob.setField( 'meta', { subtitle: null }, { subtitle: 'New' } );
		bob.sync();
		alice.sync();
		expect( alice.pushed( 'meta' ) ).toEqual( {
			subtitle: 'New',
			note: 'Note',
		} );

		alice.setField( 'meta', { subtitle: 'New' }, { subtitle: '' } );
		alice.sync();
		bob.sync();
		expect( bob.pushed( 'meta' ) ).toEqual( {
			subtitle: '',
			note: 'Note',
		} );
	} );

	it( 'undoes a reset of an already empty text meta value', async () => {
		const alice = await openTab();
		const bob = await openTab();
		alice.setField( 'meta', { subtitle: 'Sub' }, { subtitle: '' } );
		alice.sync();
		bob.sync();
		alice.setField( 'meta', { subtitle: '' }, { subtitle: null } );
		alice.sync();
		bob.sync();
		expect( bob.pushed( 'meta' ) ).toMatchObject( { subtitle: null } );

		alice.provider.undoHistory?.undo( 'postType', 'post', 1 );
		alice.sync();
		bob.sync();
		expect( bob.pushed( 'meta' ) ).toMatchObject( { subtitle: '' } );
	} );

	it( 'holds the reset marker with a conflicting text deletion', async () => {
		const alice = await openTab();
		const bob = await openTab();
		alice.setField( 'meta', { subtitle: 'Sub' }, { subtitle: 'Other' } );
		bob.setField( 'meta', { subtitle: 'Sub' }, { subtitle: null } );
		alice.sync();
		bob.sync();
		alice.sync();
		expect( wire.doc().props?.[ 'meta.subtitle' ] ).toBeUndefined();
		expect( wire.doc().entity?.fields[ 'meta.subtitle' ].text ).toBe(
			'Other'
		);
		const [ conflict ] = alice.provider.conflicts.getOpenConflicts(
			'postType/post',
			'1'
		);
		expect( conflict.proposed ).toBe( '' );
		alice.provider.conflicts.resolveConflict(
			'postType/post',
			'1',
			conflict.id,
			{
				action: 'accept',
				content: conflict.proposed,
				current: conflict.current,
			}
		);
		alice.sync();
		bob.sync();
		expect( bob.pushed( 'meta' ) ).toMatchObject( { subtitle: null } );
	} );

	it( 'merges a meta key the server named as text', async () => {
		const alice = await openTab();
		const bob = await openTab();

		alice.setField(
			'meta',
			{ subtitle: 'Sub', note: 'Note' },
			{
				subtitle: 'A Sub',
				note: 'Note',
			}
		);
		bob.setField(
			'meta',
			{ subtitle: 'Sub', note: 'Note' },
			{
				subtitle: 'Subtitle',
				note: 'Note',
			}
		);
		alice.sync();
		bob.sync();
		alice.sync();

		expect( wire.doc().entity?.fields[ 'meta.subtitle' ].text ).toBe(
			'A Subtitle'
		);
		expect( alice.pushed( 'meta' ) ).toEqual( {
			subtitle: 'A Subtitle',
			note: 'Note',
		} );
	} );

	it( 'sets the second change to a meta key that is not text aside', async () => {
		const alice = await openTab();
		const bob = await openTab();

		alice.setField(
			'meta',
			{ subtitle: 'Sub', note: 'Note' },
			{
				subtitle: 'Sub',
				note: 'A Note',
			}
		);
		bob.setField(
			'meta',
			{ subtitle: 'Sub', note: 'Note' },
			{
				subtitle: 'Sub',
				note: 'Note!',
			}
		);
		alice.sync();
		bob.sync();
		alice.sync();

		expect( wire.doc().props?.[ 'meta.note' ] ).toBe( 'A Note' );
		expect(
			bob.provider.conflicts
				.getOpenConflicts( 'postType/post', '1' )
				.map( ( conflict ) => conflict.target )
		).toEqual( [ { type: 'property', name: 'meta.note' } ] );
	} );
} );
