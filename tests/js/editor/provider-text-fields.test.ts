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
import type { IntentLogSession } from '../../../plugins/real-time-collaboration/src/engines/intent-log-session';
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
import { fieldCaret } from '../../../plugins/real-time-collaboration/src/editor/areas';
import type { TextSelection } from '../../../plugins/real-time-collaboration/src/editor/text-offset';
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
 * a text meta key a plugin named merge letter by letter between two tabs,
 * and the person's caret in such a field stays at its letter.
 *
 * The tabs talk to the engine's reference server (wire.ts). The page is a
 * stand-in: each tab says where its person's caret is, and takes the
 * caret the provider writes back.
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

/** The element of one text field on a tab's page, as a stand-in. */
interface FieldElement {
	/** The selection, when the person is in the element. */
	selection: TextSelection | null;
	/**
	 * Whether the element shows the values the editor writes. The
	 * excerpt's box does not while the person is in it.
	 */
	shows: boolean;
}

interface Tab {
	provider: ReturnType< typeof createIntentLogProvider >;
	pushes: EntitySyncRecord[];
	/** The newest value the editor was given for a field. */
	pushed: ( field: string ) => unknown;
	elements: Record< string, FieldElement >;
	/** Each caret the provider wrote back, oldest first. */
	written: Array< { field: string; selection: TextSelection } >;
	edit: ( operations: EditOperation[] ) => void;
	setField: ( field: string, previousValue: unknown, value: unknown ) => void;
	sync: () => void;
}

/**
 * Opens the post in a new tab.
 *
 * @param record The record the editor loaded.
 * @param box    A real excerpt control, for testing the deferred caret write.
 * @return The tab.
 */
async function openTab(
	record: EntitySyncRecord = {},
	box?: HTMLTextAreaElement
): Promise< Tab > {
	const pushes: EntitySyncRecord[] = [];
	const elements: Record< string, FieldElement > = {};
	const written: Tab[ 'written' ] = [];
	const handlers: EntitySyncRecordHandlers = {
		editRecord: ( edits ) => {
			pushes.push( edits );
			if ( box && 'string' === typeof edits.excerpt ) {
				box.value = edits.excerpt;
			}
		},
		getEditedRecord: async () => ( {} ),
		refetchRecord: async () => {},
		onUndoLevelOpened: () => {},
	};
	const options: IntentLogProviderOptions = {
		fetchTaxonomies: async () => [],
		flushBeforeSave: async () => {},
		fieldCaret: box
			? fieldCaret
			: {
					read: ( field ) => elements[ field ]?.selection ?? null,
					write: ( field, selection, _text, done ) => {
						const element = elements[ field ];

						if ( ! element ) {
							return;
						}

						if ( element.shows ) {
							element.selection = selection;
							written.push( { field, selection } );
						}

						done( element.shows );
					},
			  },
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
		elements,
		written,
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
	document.body.replaceChildren();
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

describe( 'provider: the caret in a text field', () => {
	async function openExcerpt() {
		const box = document.createElement( 'textarea' );
		box.dataset.wpRtcField = 'excerpt';
		box.value = 'An excerpt';
		document.body.append( box );
		const bob = await openTab( {}, box );
		box.focus();
		box.setSelectionRange( 2, 2 );
		return { bob, box };
	}

	it( 'keeps the caret at its letter when someone types in front of it', async () => {
		const alice = await openTab();
		const bob = await openTab();

		// Bob's caret is behind "Hello".
		bob.elements.title = { selection: { start: 5 }, shows: true };
		alice.setField( 'title', 'Hello world', 'Oh, Hello world' );
		alice.sync();
		bob.sync();

		expect( bob.written ).toEqual( [
			{ field: 'title', selection: { start: 9 } },
		] );
	} );

	it( 'moves the caret through two deliveries before the first timer runs', async () => {
		const alice = await openTab();
		const { bob, box } = await openExcerpt();
		const write = jest.spyOn( box, 'setSelectionRange' );

		alice.setField( 'excerpt', 'An excerpt', 'XAn excerpt' );
		links[ 0 ].link.settle();
		links[ 1 ].link.settle();
		expect( box.value ).toBe( 'XAn excerpt' );
		alice.setField( 'excerpt', 'XAn excerpt', 'YXAn excerpt' );
		links[ 0 ].link.settle();
		links[ 1 ].link.settle();
		expect( box.value ).toBe( 'YXAn excerpt' );
		expect( write ).not.toHaveBeenCalled();

		jest.runOnlyPendingTimers();
		expect( box.selectionStart ).toBe( 4 );
		expect( box.selectionEnd ).toBe( 4 );
		expect( write ).toHaveBeenCalledTimes( 1 );
		expect( bob.pushed( 'excerpt' ) ).toBe( box.value );
	} );

	it( 'uses the new value when the person types before the caret timer runs', async () => {
		const alice = await openTab();
		const { bob, box } = await openExcerpt();

		alice.setField( 'excerpt', 'An excerpt', 'An introduction' );
		links[ 0 ].link.settle();
		links[ 1 ].link.settle();
		expect( box.value ).toBe( 'An introduction' );

		box.value += '!';
		bob.setField( 'excerpt', 'An introduction', box.value );
		bob.sync();

		expect( wire.doc().entity?.fields.excerpt.text ).toBe(
			'An introduction!'
		);
		expect( box.selectionStart ).toBe( box.value.length );
		expect(
			bob.provider.conflicts.getOpenConflicts( 'postType/post', '1' )
		).toEqual( [] );
	} );

	it( 'keeps selected text selected', async () => {
		const alice = await openTab();
		const bob = await openTab();

		// Bob has "world" selected.
		bob.elements.title = {
			selection: { start: 6, end: 11, direction: 'b' },
			shows: true,
		};
		alice.setField( 'title', 'Hello world', 'Oh, Hello world' );
		alice.setField( 'title', 'Oh, Hello world', 'Oh, Hello world!' );
		alice.sync();
		bob.sync();

		// The "!" went in at the end of the range, and is not selected.
		expect( bob.written.at( -1 )?.selection ).toEqual( {
			start: 10,
			end: 15,
			direction: 'b',
		} );
	} );

	it( 'leaves the caret alone when the person is not in the field', async () => {
		const alice = await openTab();
		const bob = await openTab();

		alice.setField( 'title', 'Hello world', 'Oh, Hello world' );
		alice.sync();
		bob.sync();

		expect( bob.written ).toEqual( [] );
	} );

	it( 'uses the caret to tell which of two equal letters was typed', async () => {
		wire = createWireServer(
			roomBlocks,
			{},
			{
				fields: { title: { text: 'aaa' } },
				kinds: { title: 'rich' },
			}
		);

		const alice = await openTab( { title: { raw: 'aaa' } } );
		const bob = await openTab( { title: { raw: 'aaa' } } );

		// Bob's caret is in front of the last "a". Alice types an "a"
		// behind the first one, and her caret is behind it.
		bob.elements.title = { selection: { start: 2 }, shows: true };
		alice.elements.title = { selection: { start: 2 }, shows: true };
		alice.setField( 'title', 'aaa', 'aaaa' );
		alice.sync();
		bob.sync();

		// The new letter is at 1, in front of Bob's caret.
		expect( bob.written.at( -1 )?.selection ).toEqual( { start: 3 } );
	} );
} );

describe( 'provider: a text field whose element keeps its own copy', () => {
	it( 'sends overlapping edits on blur to review even after another delivery', async () => {
		const alice = await openTab();
		const bob = await openTab();
		bob.elements.excerpt = { selection: { start: 3 }, shows: false };
		alice.setField( 'excerpt', 'An excerpt', 'An introduction' );
		alice.sync();
		bob.sync();

		// The editor has moved on, but Bob's textarea still shows the original.
		alice.setField( 'title', 'Hello world', 'New title' );
		alice.sync();
		bob.sync();
		bob.elements.excerpt.selection = null;
		bob.setField( 'excerpt', 'An introduction', 'An abstract' );
		bob.sync();
		alice.sync();

		expect( wire.doc().entity?.fields.excerpt.text ).toBe(
			'An introduction'
		);
		expect( bob.pushed( 'excerpt' ) ).toBe( 'An introduction' );
		expect(
			bob.provider.conflicts.getOpenConflicts( 'postType/post', '1' )
		).toMatchObject( [
			{
				target: { type: 'property', name: 'excerpt' },
				current: 'An introduction',
				proposed: 'An abstract',
			},
		] );
	} );

	it( 'places a change made in the element on the newer text', async () => {
		const alice = await openTab();
		const bob = await openTab();

		// Bob is in the excerpt's box, which writes the post when he
		// leaves it. Alice's change arrives meanwhile, and the box does
		// not show it.
		bob.elements.excerpt = { selection: { start: 0 }, shows: false };
		alice.setField( 'excerpt', 'An excerpt', 'An excerpt.' );
		alice.sync();
		bob.sync();

		// Bob leaves the box. It held his change to the old text.
		bob.elements.excerpt.selection = null;
		bob.setField( 'excerpt', 'An excerpt.', 'An old excerpt' );
		bob.sync();
		alice.sync();

		expect( wire.doc().entity?.fields.excerpt.text ).toBe(
			'An old excerpt.'
		);
		// His editor holds the box's value, so it is brought up to date.
		expect( bob.pushed( 'excerpt' ) ).toBe( 'An old excerpt.' );
		expect( alice.pushed( 'excerpt' ) ).toBe( 'An old excerpt.' );
	} );

	it( 'does not take the newer text away when the box is left unchanged', async () => {
		const alice = await openTab();
		const bob = await openTab();

		bob.elements.excerpt = { selection: { start: 0 }, shows: false };
		alice.setField( 'excerpt', 'An excerpt', 'An excerpt.' );
		alice.sync();
		bob.sync();

		bob.elements.excerpt.selection = null;
		bob.setField( 'excerpt', 'An excerpt.', 'An excerpt' );
		bob.sync();

		expect( wire.doc().entity?.fields.excerpt.text ).toBe( 'An excerpt.' );
		expect( bob.pushed( 'excerpt' ) ).toBe( 'An excerpt.' );

		// A no-op blur must release the old document as well.
		alice.setField( 'title', 'Hello world', 'Another title' );
		alice.sync();
		bob.sync();
		const session = links[ 1 ].session as IntentLogSession;
		expect( session.getRetainedFloor() ).toBeGreaterThan( 0 );
	} );
} );
