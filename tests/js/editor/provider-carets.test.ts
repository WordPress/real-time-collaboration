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
import type { IntentLogSession } from '../../../plugins/real-time-collaboration/src/engines/intent-log-session';
import type {
	EditBatch,
	EditOperation,
	EditorBlock,
	EditorSelection,
	EntitySyncContext,
	EntitySyncRecord,
	EntitySyncRecordHandlers,
	PostEditorPresenceObject,
	PresenceBlock,
	ResolvedCaret,
} from '../../../plugins/real-time-collaboration/src/editor/gutenberg-contract';
import {
	createIntentLogProvider,
	type IntentLogProviderOptions,
} from '../../../plugins/real-time-collaboration/src/editor/provider';
import { resetProviderCreatorsForTesting } from '../../../plugins/real-time-collaboration/src/registry/transports';
import type { ProviderCreator } from '../../../plugins/real-time-collaboration/src/registry/types';
import {
	connectToWire,
	createWireServer,
	type WireLink,
	type WireServer,
} from './wire';

/*
 * Live carets, from one editor to another. Each tab is a provider driven
 * the way core-data drives it, with a stand-in for the presence object
 * Gutenberg builds for a post. The tabs share the test server of wire.ts,
 * and a caret goes from one session straight to the others, as a
 * transport carries it.
 *
 * A test asks a tab's presence object where another person's caret is,
 * the way Gutenberg's overlay does.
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
const NAMESPACE = 'real-time-collaboration/provider-carets-test';

/** A stand-in for the presence object, with what a test reads from it. */
interface FakePresence extends PostEditorPresenceObject {
	/** How often the tab's own state changed. */
	localChanges: number;
}

let wire: WireServer;
let links: Array< { session: IntentLogSession; link: WireLink } > = [];
let presences: FakePresence[] = [];
/** Whether the next presence object has what carets need. */
let presenceShowsCarets = true;

/**
 * Builds the presence object core-data would build for a post: the
 * Awareness members the plugin uses, and Gutenberg's caret members.
 *
 * @param clientID The tab's client id.
 * @return The presence object.
 */
function makePresence( clientID: number ): FakePresence {
	const states = new Map< number, Record< string, unknown > >( [
		[ clientID, { collaboratorInfo: { id: 7, name: 'Editor' } } ],
	] );
	const listeners = new Set< () => void >();
	const presence: FakePresence = {
		clientID,
		localChanges: 0,
		meta: new Map(),
		getStates: () => states,
		getLocalState: () => states.get( clientID ) ?? null,
		setLocalStateField( field, value ) {
			const current = states.get( clientID ) ?? {};
			const isEqual = presence.equalityFieldChecks?.[ field ];

			// Gutenberg skips a value that equals the one it holds.
			if ( isEqual?.( value, current[ field ] ) ) {
				return;
			}

			states.set( clientID, { ...current, [ field ]: value } );
			presence.localChanges += 1;
			listeners.forEach( ( listener ) => listener() );
		},
		emit: () => listeners.forEach( ( listener ) => listener() ),
		on: ( _name, listener ) => {
			listeners.add( listener );
		},
		off: ( _name, listener ) => {
			listeners.delete( listener );
		},
		destroy: () => {},
	};

	if ( presenceShowsCarets ) {
		presence.equalityFieldChecks = {
			collaboratorInfo: ( a, b ) =>
				JSON.stringify( a ) === JSON.stringify( b ),
			// Gutenberg's own check reads Yjs positions.
			editorState: () => {
				throw new Error( 'The Yjs check was not replaced.' );
			},
		};
		presence.convertSelectionStateToAbsolute = () => {
			throw new Error( 'The Yjs resolver was not replaced.' );
		};
	}

	return presence;
}

const transport: ProviderCreator = async ( { session } ) => {
	// The session is the intent-log session the provider made.
	const intentLogSession = session as IntentLogSession;

	links.push( {
		session: intentLogSession,
		link: connectToWire( wire, intentLogSession ),
	} );

	return { destroy: () => {}, on: () => {} };
};

const context: EntitySyncContext = {
	getSyncConfig: ( kind ) => {
		if ( 'postType' !== kind ) {
			return undefined;
		}

		return {
			createAwareness: ( doc ) => {
				const presence = makePresence( doc.clientID );

				presences.push( presence );

				return presence;
			},
		};
	},
	recordHandlers: () => ( { onStatusChange: () => {} } ),
	collectionHandlers: () => ( { onStatusChange: () => {} } ),
};

/**
 * An editor paragraph that was saved with its lasting id.
 *
 * @param clientId The editor's id for the block.
 * @param content  The text.
 * @param syncId   The lasting id.
 * @return The block.
 */
function paragraph(
	clientId: string,
	content: string,
	syncId: string
): EditorBlock {
	return {
		clientId,
		name: 'core/paragraph',
		attributes: { content, dropCap: false, metadata: { syncId } },
		innerBlocks: [],
	};
}

const roomParagraph = ( syncId: string, text: string ): BlockSpec => ( {
	syncId,
	blockType: 'core/paragraph',
	text,
} );

/**
 * A caret in a paragraph's text.
 * @param clientId The editor's id for the block.
 * @param offset   How many letters are in front of the caret.
 */
const caretAt = ( clientId: string, offset: number ): EditorSelection => {
	const end = { clientId, attributeKey: 'content', offset };

	return { selectionStart: end, selectionEnd: end };
};

/**
 * A range in one paragraph's text.
 * @param clientId The editor's id for the block.
 * @param start    The offset of the first end.
 * @param end      The offset of the last end.
 */
const rangeIn = (
	clientId: string,
	start: number,
	end: number
): EditorSelection => ( {
	selectionStart: { clientId, attributeKey: 'content', offset: start },
	selectionEnd: { clientId, attributeKey: 'content', offset: end },
} );

/** One editor tab. */
interface Tab {
	provider: ReturnType< typeof createIntentLogProvider >;
	session: IntentLogSession;
	link: WireLink;
	presence: FakePresence;
	/** The caret messages the tab sent, oldest first. */
	sent: Array< object | null >;
	/** The selections the provider wrote to the editor, oldest first. */
	writtenSelections: unknown[];
	blocks: () => EditorBlock[];
	/** Sends a batch as core-data would, then lets the caret settle. */
	edit: (
		operations: EditOperation[],
		selection?: EditorSelection,
		batchOptions?: Partial< EditBatch[ 'options' ] >
	) => void;
	/** Moves the caret without an edit. */
	select: ( selection: EditorSelection ) => void;
	/** Changes a paragraph's text and reports the caret after it. */
	type: (
		clientId: string,
		before: string,
		after: string,
		caret: number
	) => void;
	/** Exchanges with the server, then runs the scheduled tasks. */
	sync: () => void;
	/** The `editorState` this tab holds for a tab. */
	caretOf: (
		other: Tab
	) => { selection: Record< string, unknown > } | undefined;
	/** Where this tab's presence object says a tab's caret is. */
	locate: ( other: Tab, blocks?: PresenceBlock[] ) => ResolvedCaret;
}

const tabs: Tab[] = [];

/**
 * Puts every tab on every tab's presence list, and carries each tab's
 * caret to the others, as the socket does.
 */
function connectTabs(): void {
	const list: Record< string, object > = {};

	for ( const tab of tabs ) {
		list[ tab.session.clientId ] = {
			collaboratorInfo: { id: 7, name: 'Editor' },
		};
	}

	for ( const tab of tabs ) {
		tab.session.applyRemoteAwareness( { ...list } );
		tab.session.onCaretWaiting( () => {
			const caret = tab.session.getCaretToSend();

			tab.sent.push( caret );

			for ( const other of tabs ) {
				if ( other !== tab ) {
					other.session.receiveCaret( tab.session.clientId, caret );
				}
			}
		} );
	}
}

/**
 * Opens the post in a new tab.
 *
 * @param blocks  The blocks the editor parsed from the saved post.
 * @param options Provider options.
 * @return The tab.
 */
async function openTab(
	blocks: EditorBlock[],
	options: IntentLogProviderOptions = {}
): Promise< Tab > {
	let editorBlocks = blocks;
	const writtenSelections: unknown[] = [];
	const handlers: EntitySyncRecordHandlers = {
		editRecord: ( edits: EntitySyncRecord ) => {
			if ( Array.isArray( edits.blocks ) ) {
				editorBlocks = edits.blocks;
			}

			if ( edits.selection ) {
				writtenSelections.push( edits.selection );
			}
		},
		getEditedRecord: async () => ( {} ),
		refetchRecord: async () => {},
		onUndoLevelOpened: () => {},
	};
	const provider = createIntentLogProvider( context, {
		fetchTaxonomies: async () => [],
		flushBeforeSave: async () => {},
		...options,
	} );
	const index = links.length;

	await provider.load(
		'postType',
		'post',
		1,
		{ title: { raw: 'Title' }, status: 'draft', meta: {}, blocks },
		handlers
	);

	const { session, link } = links[ index ];
	const presence = presences[ index ];
	const sync = () => {
		link.settle();
		jest.runOnlyPendingTimers();
	};
	const edit: Tab[ 'edit' ] = ( operations, selection, batchOptions ) => {
		provider.applyEditBatch( 'postType', 'post', 1, {
			operations,
			options: { isCached: false, undoIgnore: false, ...batchOptions },
			selection,
		} );
		jest.runOnlyPendingTimers();
	};

	sync();

	const tab: Tab = {
		provider,
		session,
		link,
		presence,
		sent: [],
		writtenSelections,
		blocks: () => editorBlocks,
		edit,
		select: ( selection ) => edit( [], selection, { undoIgnore: true } ),
		type: ( clientId, before, after, caret ) =>
			edit(
				[
					{
						type: 'set-attribute',
						clientId,
						attribute: 'content',
						previousValue: before,
						value: after,
					},
				],
				caretAt( clientId, caret )
			),
		sync,
		caretOf: ( other ) => {
			const state = presence.getStates().get( other.session.clientId );

			if ( state && 'editorState' in state ) {
				return state.editorState as {
					selection: Record< string, unknown >;
				};
			}

			return undefined;
		},
		locate: ( other, presenceBlocks = [] ) => {
			const caret = tab.caretOf( other );

			if ( ! caret || ! presence.convertSelectionStateToAbsolute ) {
				throw new Error( 'The tab holds no caret for that tab.' );
			}

			return presence.convertSelectionStateToAbsolute(
				caret.selection,
				presenceBlocks
			);
		},
	};

	tabs.push( tab );

	return tab;
}

/**
 * The post's two paragraphs, with one person's own editor ids.
 * @param prefix What the person's editor ids start with.
 */
const postBlocks = ( prefix: string ): EditorBlock[] => [
	paragraph( `${ prefix }-1`, 'Hello world', 'p1' ),
	paragraph( `${ prefix }-2`, 'Two', 'p2' ),
];

/** Opens the post for Alice and Bob, each with their own editor ids. */
async function openAliceAndBob(): Promise< { alice: Tab; bob: Tab } > {
	const alice = await openTab( postBlocks( 'a' ) );
	const bob = await openTab( postBlocks( 'b' ) );

	connectTabs();

	return { alice, bob };
}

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
	presences = [];
	tabs.length = 0;
	presenceShowsCarets = true;
	wire = createWireServer( [
		roomParagraph( 'p1', 'Hello world' ),
		roomParagraph( 'p2', 'Two' ),
	] );
} );

afterEach( () => {
	removeFilter( FILTER, NAMESPACE );
	resetProviderCreatorsForTesting();
	jest.useRealTimers();
} );

describe( 'live carets: where another person’s caret is drawn', () => {
	it( 'draws a caret at the letter the other person clicked', async () => {
		const { alice, bob } = await openAliceAndBob();

		alice.select( caretAt( 'a-1', 5 ) );

		expect( bob.locate( alice ) ).toEqual( {
			localClientId: 'b-1',
			richTextOffset: 5,
			attributeKey: 'content',
		} );
	} );

	it( 'keeps a typist’s caret behind the text on the other screen, before and after the answer', async () => {
		const { alice, bob } = await openAliceAndBob();

		alice.select( caretAt( 'a-1', 0 ) );
		alice.type( 'a-1', 'Hello world', 'aHello world', 1 );
		alice.type( 'a-1', 'aHello world', 'abHello world', 2 );
		alice.type( 'a-1', 'abHello world', 'abcHello world', 3 );

		// Bob's screen still shows "Hello world". Alice's letters are not
		// there, so her caret is at the start.
		expect( bob.blocks()[ 0 ].attributes.content ).toBe( 'Hello world' );
		expect( bob.locate( alice ).richTextOffset ).toBe( 0 );

		alice.sync();
		bob.sync();

		// Her rows arrived. Her caret followed them, with no new message.
		expect( bob.blocks()[ 0 ].attributes.content ).toBe( 'abcHello world' );
		expect( bob.locate( alice ).richTextOffset ).toBe( 3 );
		expect( alice.sent ).toHaveLength( 1 );
	} );

	it( 'does not let a caret slide when the other person types in front of it, on both screens', async () => {
		const { alice, bob } = await openAliceAndBob();

		alice.select( caretAt( 'a-1', 5 ) );
		bob.select( caretAt( 'b-1', 0 ) );
		bob.type( 'b-1', 'Hello world', 'Oh, Hello world', 4 );

		// Bob's screen, before the server answered: "Oh, Hello| world".
		expect( bob.locate( alice ).richTextOffset ).toBe( 9 );

		bob.sync();

		// The answer changes nothing on Bob's screen.
		expect( bob.locate( alice ).richTextOffset ).toBe( 9 );

		alice.sync();
		bob.sync();

		// Alice's screen shows Bob's text now, with her caret behind it.
		expect( alice.blocks()[ 0 ].attributes.content ).toBe(
			'Oh, Hello world'
		);
		expect( alice.locate( alice ) ).toEqual( {
			localClientId: 'a-1',
			richTextOffset: 9,
			attributeKey: 'content',
		} );
		expect( bob.locate( alice ).richTextOffset ).toBe( 9 );
		// Bob's caret, on Alice's screen, is behind what he typed.
		expect( alice.locate( bob ).richTextOffset ).toBe( 4 );
	} );

	it( 'keeps a caret in front of text the other person types exactly at it', async () => {
		const { alice, bob } = await openAliceAndBob();

		alice.select( caretAt( 'a-1', 5 ) );
		bob.select( caretAt( 'b-1', 5 ) );
		bob.type( 'b-1', 'Hello world', 'Hello!!! world', 8 );

		expect( bob.locate( alice ).richTextOffset ).toBe( 5 );

		bob.sync();
		alice.sync();
		bob.sync();

		expect( bob.locate( alice ).richTextOffset ).toBe( 5 );
		expect( alice.locate( bob ).richTextOffset ).toBe( 8 );
	} );

	it( 'follows a person through Enter into the new block', async () => {
		const { alice, bob } = await openAliceAndBob();

		alice.select( caretAt( 'a-1', 11 ) );
		// Enter at the end of the first paragraph, then two letters.
		alice.edit(
			[
				{
					type: 'insert',
					block: {
						clientId: 'a-new',
						name: 'core/paragraph',
						attributes: { content: '', dropCap: false },
						innerBlocks: [],
					},
					parent: null,
					before: 'a-2',
				},
			],
			caretAt( 'a-new', 0 )
		);
		alice.type( 'a-new', '', 'N', 1 );
		alice.type( 'a-new', 'N', 'Ne', 2 );

		// Bob does not hold the new block yet. Nothing is drawn for a
		// block the editor does not hold.
		expect( bob.blocks() ).toHaveLength( 2 );

		alice.sync();
		bob.sync();

		const added = bob
			.blocks()
			.find( ( block ) => 'Ne' === block.attributes.content );

		expect( added ).toBeDefined();
		expect( bob.locate( alice ) ).toEqual( {
			localClientId: added?.clientId,
			richTextOffset: 2,
			attributeKey: 'content',
		} );
	} );

	it( 'draws nothing for a caret in a block the editor does not hold', async () => {
		const { alice, bob } = await openAliceAndBob();

		alice.edit(
			[
				{
					type: 'insert',
					block: {
						clientId: 'a-new',
						name: 'core/paragraph',
						attributes: { content: 'New', dropCap: false },
						innerBlocks: [],
					},
					parent: null,
					before: null,
				},
			],
			caretAt( 'a-new', 3 )
		);

		// Alice's block is not confirmed. Bob has her caret and no block.
		expect( bob.caretOf( alice )?.selection.type ).toBe( 'cursor' );
		expect( bob.locate( alice ) ).toEqual( {
			localClientId: null,
			richTextOffset: null,
			attributeKey: null,
		} );

		alice.sync();
		bob.sync();

		expect( bob.locate( alice ).richTextOffset ).toBe( 3 );
	} );

	it( 'limits a caret to the text the editor holds', async () => {
		const { alice, bob } = await openAliceAndBob();

		// A caret from a tab that is ahead of this one.
		bob.session.receiveCaret( alice.session.clientId, {
			seq: 999,
			author: alice.session.authorTabId,
			start: { syncId: 'p2', field: 'content', offset: 40 },
		} );

		expect( bob.locate( alice ) ).toEqual( {
			localClientId: 'b-2',
			richTextOffset: 3,
			attributeKey: 'content',
		} );
	} );

	it( 'draws nothing for a selection it cannot place', async () => {
		const { bob } = await openAliceAndBob();
		const resolve = bob.presence.convertSelectionStateToAbsolute;

		for ( const selection of [
			{},
			{ type: 'cursor' },
			{ type: 'cursor', cursorPosition: 'here' },
			{ type: 'whole-block' },
			{ type: 'whole-block', blockPosition: { syncId: 'gone' } },
		] ) {
			expect( resolve?.( selection, [] ) ).toEqual( {
				localClientId: null,
				richTextOffset: null,
				attributeKey: null,
			} );
		}
	} );
} );

describe( 'live carets: the five kinds of selection', () => {
	it( 'shares a range in one block, and which end holds the caret', async () => {
		const { alice, bob } = await openAliceAndBob();

		alice.select( caretAt( 'a-1', 7 ) );
		// Shift+Left twice: the first end moves, the last end stays.
		alice.select( rangeIn( 'a-1', 5, 7 ) );

		const caret = bob.caretOf( alice );

		expect( caret?.selection ).toMatchObject( {
			type: 'selection-in-one-block',
			cursorStartPosition: { syncId: 'p1', offset: 5 },
			cursorEndPosition: { syncId: 'p1', offset: 7 },
			selectionDirection: 'b',
		} );

		// The overlay asks about each end alone.
		const resolve = bob.presence.convertSelectionStateToAbsolute;

		expect(
			resolve?.(
				{
					type: 'cursor',
					cursorPosition: caret?.selection.cursorEndPosition,
				},
				[]
			)
		).toEqual( {
			localClientId: 'b-1',
			richTextOffset: 7,
			attributeKey: 'content',
		} );

		// Shift+Right from a caret: the last end moves.
		alice.select( caretAt( 'a-1', 2 ) );
		alice.select( rangeIn( 'a-1', 2, 4 ) );

		expect( bob.caretOf( alice )?.selection.selectionDirection ).toBe(
			'f'
		);
	} );

	it( 'reads the direction from the last caret when several changes wait', async () => {
		const { alice, bob } = await openAliceAndBob();

		alice.select( rangeIn( 'a-1', 6, 11 ) );

		// A click behind "Hello" and a quick Shift+Left, five times. No
		// timer runs in between.
		for ( const selection of [
			caretAt( 'a-1', 5 ),
			rangeIn( 'a-1', 4, 5 ),
			rangeIn( 'a-1', 3, 5 ),
			rangeIn( 'a-1', 2, 5 ),
			rangeIn( 'a-1', 1, 5 ),
			rangeIn( 'a-1', 0, 5 ),
		] ) {
			alice.provider.applyEditBatch( 'postType', 'post', 1, {
				operations: [],
				options: { isCached: false, undoIgnore: true },
				selection,
			} );
		}

		jest.runOnlyPendingTimers();

		expect( bob.caretOf( alice )?.selection ).toMatchObject( {
			cursorStartPosition: { offset: 0 },
			cursorEndPosition: { offset: 5 },
			selectionDirection: 'b',
		} );
	} );

	it( 'keeps the direction of a range when a remote edit moves both ends', async () => {
		const { alice, bob } = await openAliceAndBob();

		alice.select( caretAt( 'a-1', 7 ) );
		alice.select( rangeIn( 'a-1', 5, 7 ) );
		bob.select( caretAt( 'b-1', 0 ) );
		bob.type( 'b-1', 'Hello world', 'Oh, Hello world', 4 );
		bob.sync();
		alice.sync();
		bob.sync();

		expect( bob.caretOf( alice )?.selection ).toMatchObject( {
			cursorStartPosition: { offset: 9 },
			cursorEndPosition: { offset: 11 },
			selectionDirection: 'b',
		} );
	} );

	it( 'shares a range as a caret once the other person replaced its text, on both screens', async () => {
		const { alice, bob } = await openAliceAndBob();

		alice.select( rangeIn( 'a-1', 6, 11 ) );
		bob.select( rangeIn( 'b-1', 6, 11 ) );
		bob.type( 'b-1', 'Hello world', 'Hello t', 7 );
		bob.type( 'b-1', 'Hello t', 'Hello there', 11 );

		// Before the server answers, Bob's screen must not color "here".
		const ends = bob.caretOf( alice )?.selection;
		const resolve = bob.presence.convertSelectionStateToAbsolute;

		for ( const cursorPosition of [
			ends?.cursorStartPosition,
			ends?.cursorEndPosition,
		] ) {
			expect(
				resolve?.( { type: 'cursor', cursorPosition }, [] )
					.richTextOffset
			).toBe( 7 );
		}

		bob.sync();
		alice.sync();
		bob.sync();

		expect( bob.caretOf( alice )?.selection.type ).toBe( 'cursor' );
		expect( bob.locate( alice ).richTextOffset ).toBe( 7 );
		// Her own editor gets a caret there too, not a reversed range.
		expect( alice.writtenSelections.at( -1 ) ).toEqual(
			caretAt( 'a-1', 7 )
		);
	} );

	it( 'sends a caret when the selected text was replaced but the editor does not show it yet', async () => {
		let isComposing = false;
		const alice = await openTab(
			[ paragraph( 'a-1', 'Hello world', 'p1' ) ],
			{ isComposing: () => isComposing }
		);
		const bob = await openTab( [
			paragraph( 'b-1', 'Hello world', 'p1' ),
		] );

		connectTabs();
		isComposing = true;
		bob.type( 'b-1', 'Hello world', 'Hello t', 7 );
		bob.type( 'b-1', 'Hello t', 'Hello there', 11 );
		bob.sync();
		alice.sync();

		// Alice still sees, and selects, the word Bob replaced.
		expect( alice.blocks()[ 0 ].attributes.content ).toBe( 'Hello world' );
		alice.select( rangeIn( 'a-1', 6, 11 ) );

		const sent = alice.session.getCaretToSend();

		expect( sent ).toMatchObject( {
			start: { syncId: 'p1', field: 'content', offset: 7 },
		} );
		expect( sent ).not.toHaveProperty( 'end' );
	} );

	it( 'shares a caret in a text the engine does not know as the whole block', async () => {
		const { alice, bob } = await openAliceAndBob();
		const cell = {
			clientId: 'a-2',
			attributeKey: 'body.0.cells.0.content',
			offset: 2,
		};

		alice.select( { selectionStart: cell, selectionEnd: cell } );

		expect( bob.caretOf( alice )?.selection.type ).toBe( 'whole-block' );
		expect( bob.locate( alice ).localClientId ).toBe( 'b-2' );

		// A range from a paragraph into the table keeps its first end.
		alice.select( {
			selectionStart: {
				clientId: 'a-1',
				attributeKey: 'content',
				offset: 6,
			},
			selectionEnd: cell,
		} );

		expect( bob.caretOf( alice )?.selection ).toMatchObject( {
			type: 'selection-in-multiple-blocks',
			startEndpoint: { type: 'cursor', cursorPosition: { offset: 6 } },
			endEndpoint: {
				type: 'whole-block',
				blockPosition: { syncId: 'p2' },
			},
		} );
	} );

	it( 'shares a range across blocks', async () => {
		const { alice, bob } = await openAliceAndBob();

		alice.select( {
			selectionStart: {
				clientId: 'a-1',
				attributeKey: 'content',
				offset: 6,
			},
			selectionEnd: {
				clientId: 'a-2',
				attributeKey: 'content',
				offset: 2,
			},
		} );

		const selection = bob.caretOf( alice )?.selection;

		expect( selection ).toMatchObject( {
			type: 'selection-in-multiple-blocks',
			startEndpoint: {
				type: 'cursor',
				cursorPosition: { syncId: 'p1', offset: 6 },
			},
			endEndpoint: {
				type: 'cursor',
				cursorPosition: { syncId: 'p2', offset: 2 },
			},
		} );

		const resolve = bob.presence.convertSelectionStateToAbsolute;

		expect( resolve?.( selection?.endEndpoint as object, [] ) ).toEqual( {
			localClientId: 'b-2',
			richTextOffset: 2,
			attributeKey: 'content',
		} );
	} );

	it( 'shares a selected block as a whole block', async () => {
		const { alice, bob } = await openAliceAndBob();

		// A block selected as a whole has no offset.
		alice.select( {
			selectionStart: { clientId: 'a-2' },
			selectionEnd: { clientId: 'a-2' },
		} );

		expect( bob.caretOf( alice )?.selection ).toMatchObject( {
			type: 'whole-block',
			blockPosition: { syncId: 'p2' },
		} );
		expect( bob.locate( alice ) ).toEqual( {
			localClientId: 'b-2',
			richTextOffset: null,
			attributeKey: null,
		} );
	} );

	it( 'takes the caret away when the person leaves the blocks, and does not bring them back', async () => {
		// The editor sends no batch for this (see editor-state.test.tsx).
		let leaveBlocks = () => {};
		const alice = await openTab(
			[
				paragraph( 'a-1', 'Hello world', 'p1' ),
				paragraph( 'a-2', 'Two', 'p2' ),
			],
			{
				watchDeselect: ( listener ) => {
					leaveBlocks = listener;
				},
			}
		);
		const bob = await openTab( [
			paragraph( 'b-1', 'Hello world', 'p1' ),
			paragraph( 'b-2', 'Two', 'p2' ),
		] );

		connectTabs();
		alice.select( caretAt( 'a-1', 5 ) );
		expect( bob.caretOf( alice ) ).toBeDefined();

		// Alice clicks the title.
		leaveBlocks();
		jest.runOnlyPendingTimers();

		expect( alice.sent.at( -1 ) ).toBeNull();
		expect( bob.caretOf( alice ) ).toBeUndefined();

		// Bob types in front of where her caret was. Her editor still has
		// the old selection, and would put it back with the new blocks and
		// take her out of the title. So the blocks come with an empty one.
		bob.select( caretAt( 'b-1', 0 ) );
		bob.type( 'b-1', 'Hello world', 'Oh, Hello world', 4 );
		bob.sync();
		alice.sync();

		expect( alice.blocks()[ 0 ].attributes.content ).toBe(
			'Oh, Hello world'
		);
		expect( alice.writtenSelections ).toEqual( [
			{ selectionStart: {}, selectionEnd: {} },
		] );
	} );

	it( 'sends the last position of a click, not the first one without an offset', async () => {
		const { alice, bob } = await openAliceAndBob();

		// A click reports two changes in a row.
		alice.provider.applyEditBatch( 'postType', 'post', 1, {
			operations: [],
			options: { isCached: false, undoIgnore: true },
			selection: {
				selectionStart: { clientId: 'a-2', attributeKey: 'content' },
				selectionEnd: { clientId: 'a-2', attributeKey: 'content' },
			},
		} );
		alice.select( caretAt( 'a-2', 1 ) );

		expect( alice.sent ).toHaveLength( 1 );
		expect( bob.caretOf( alice )?.selection.type ).toBe( 'cursor' );
	} );
} );

describe( 'live carets: what replaces storage', () => {
	it( 'keeps the caret out of what goes to the server, and in the tab’s own state', async () => {
		const { alice } = await openAliceAndBob();

		alice.select( caretAt( 'a-1', 5 ) );

		expect( alice.presence.getLocalState() ).toHaveProperty(
			'editorState'
		);
		expect( alice.session.getLocalAwareness() ).toEqual( {
			collaboratorInfo: { id: 7, name: 'Editor' },
		} );
	} );

	it( 'draws the tab’s own caret where the editor has it, while its typing is unanswered', async () => {
		const { alice } = await openAliceAndBob();

		alice.select( caretAt( 'a-1', 0 ) );
		alice.type( 'a-1', 'Hello world', 'abcHello world', 3 );
		// Left arrow: the caret is inside the text the server has not
		// answered.
		alice.select( caretAt( 'a-1', 2 ) );

		expect( alice.locate( alice ) ).toEqual( {
			localClientId: 'a-1',
			richTextOffset: 2,
			attributeKey: 'content',
		} );
	} );

	it( 'changes the tab’s own state when its text changes under a caret that stays', async () => {
		const { alice } = await openAliceAndBob();

		alice.select( caretAt( 'a-1', 5 ) );

		const before = alice.presence.localChanges;

		// Forward Delete: the caret stays at 5, and every caret behind it
		// has to be drawn again.
		alice.type( 'a-1', 'Hello world', 'Helloworld', 5 );

		expect( alice.presence.localChanges ).toBeGreaterThan( before );
	} );

	it( 'leaves the tab’s own state alone while the person is alone, and catches up when someone joins', async () => {
		// Every change of that state makes Gutenberg draw the whole
		// editor frame again.
		const alice = await openTab( [
			paragraph( 'a-1', 'Hello world', 'p1' ),
			paragraph( 'a-2', 'Two', 'p2' ),
		] );

		alice.select( caretAt( 'a-1', 0 ) );
		alice.type( 'a-1', 'Hello world', 'aHello world', 1 );
		alice.sync();
		alice.type( 'a-1', 'aHello world', 'abHello world', 2 );
		alice.sync();

		expect( alice.presence.localChanges ).toBe( 0 );

		const bob = await openTab( [
			paragraph( 'b-1', 'abHello world', 'p1' ),
			paragraph( 'b-2', 'Two', 'p2' ),
		] );

		connectTabs();
		jest.runOnlyPendingTimers();

		expect( alice.presence.localChanges ).toBe( 1 );
		expect( alice.locate( alice ).richTextOffset ).toBe( 2 );

		bob.session.receiveCaret(
			alice.session.clientId,
			alice.session.getCaretToSend()
		);
		expect( bob.locate( alice ).richTextOffset ).toBe( 2 );
	} );

	it( 'changes the tab’s own state once for a key press, and not again for the answer', async () => {
		const { alice, bob } = await openAliceAndBob();

		bob.select( caretAt( 'b-2', 1 ) );
		alice.select( caretAt( 'a-1', 0 ) );

		const before = alice.presence.localChanges;
		const bobsState = alice.caretOf( bob );

		alice.type( 'a-1', 'Hello world', 'aHello world', 1 );
		expect( alice.presence.localChanges ).toBe( before + 1 );

		alice.sync();
		expect( alice.presence.localChanges ).toBe( before + 1 );
		// Bob's caret is in another paragraph and did not move.
		expect( alice.caretOf( bob ) ).toBe( bobsState );
	} );

	it( 'measures the caret again when the answer arrives', async () => {
		const { alice, bob } = await openAliceAndBob();

		alice.select( caretAt( 'a-1', 0 ) );
		alice.type( 'a-1', 'Hello world', 'abcHello world', 3 );
		// Left arrow, into text only her tab has.
		alice.select( caretAt( 'a-1', 2 ) );
		alice.sync();
		bob.sync();

		expect( bob.locate( alice ).richTextOffset ).toBe( 2 );
	} );

	it.each( [
		[ 'a caret', caretAt( 'a-1', 5 ), 5 ],
		[
			'a selected block',
			{
				selectionStart: { clientId: 'a-1' },
				selectionEnd: { clientId: 'a-1' },
			},
			null,
		],
	] )(
		'keeps %s when only this tab reads the room again',
		async ( _name, selection, offset ) => {
			const { alice, bob } = await openAliceAndBob();

			alice.select( selection );

			// Bob's tab missed a row. Alice's tab never hears of it.
			bob.session.onRoomRestart();
			bob.session.receiveUpdates( wire.rowsAfter( 0 ) );
			jest.runOnlyPendingTimers();

			expect( bob.locate( alice ) ).toMatchObject( {
				localClientId: 'b-1',
				richTextOffset: offset,
			} );
		}
	);

	it( 'takes the same message again after the server started the room over', async () => {
		const { alice, bob } = await openAliceAndBob();

		alice.select( caretAt( 'a-1', 5 ) );

		const message = alice.session.getCaretToSend();

		// Alice's caret moves with Bob's text, on Bob's side to 9.
		bob.select( caretAt( 'b-1', 0 ) );
		bob.type( 'b-1', 'Hello world', 'Oh, Hello world', 4 );
		bob.sync();
		expect( bob.locate( alice ).richTextOffset ).toBe( 9 );

		// The new room has the text without it. Her message reads exactly
		// as the first one did.
		wire = createWireServer( [
			roomParagraph( 'p1', 'Hello world' ),
			roomParagraph( 'p2', 'Two' ),
		] );
		bob.session.onRoomRestart();
		bob.session.receiveUpdates( wire.rowsAfter( 0 ) );
		bob.session.receiveCaret( alice.session.clientId, message );
		jest.runOnlyPendingTimers();

		// Her caret is at 5 in the new room. Bob's tab sends his text
		// again and still shows it, so on his screen she is behind it.
		expect( bob.caretOf( alice )?.selection ).toMatchObject( {
			cursorPosition: { offset: 5 },
		} );
		expect( bob.locate( alice ).richTextOffset ).toBe( 9 );
	} );

	it( 'keeps working when a peer sends a presence entry that is no object', async () => {
		const { alice, bob } = await openAliceAndBob();

		alice.select( caretAt( 'a-1', 5 ) );

		const list = {
			[ alice.session.clientId ]: { collaboratorInfo: { id: 7 } },
			[ bob.session.clientId ]: { collaboratorInfo: { id: 7 } },
		};

		for ( const broken of [ 7, 'x', true ] ) {
			expect( () =>
				bob.session.applyRemoteAwareness( {
					...list,
					// What arrives is not what the type promises.
					999: broken as never,
				} )
			).not.toThrow();
		}

		expect( bob.locate( alice ).richTextOffset ).toBe( 5 );
	} );

	it( 'corrects a caret from a slow tab when it is sent again', async () => {
		const { alice, bob } = await openAliceAndBob();
		const carol = await openTab( [
			paragraph( 'c-1', 'Hello world', 'p1' ),
			paragraph( 'c-2', 'Two', 'p2' ),
		] );

		connectTabs();
		bob.select( caretAt( 'b-1', 0 ) );

		for ( const [ before, after ] of [
			[ 'Hello world', 'aHello world' ],
			[ 'aHello world', 'abHello world' ],
			[ 'abHello world', 'abcHello world' ],
		] ) {
			bob.type( 'b-1', before, after, after.indexOf( 'H' ) );
			bob.sync();
			carol.sync();
		}

		// Alice has none of Bob's text yet. Carol only reads, so her tab
		// no longer holds the rows behind Alice's caret.
		alice.select( caretAt( 'a-1', 5 ) );
		alice.sync();
		carol.sync();

		expect( alice.locate( alice ).richTextOffset ).toBe( 8 );

		// What the socket does every ten seconds.
		carol.session.receiveCaret(
			alice.session.clientId,
			alice.session.getCaretToSend()
		);

		expect( carol.locate( alice ).richTextOffset ).toBe( 8 );
	} );

	it( 'gives a person who joins later the caret as it is now', async () => {
		const { alice, bob } = await openAliceAndBob();

		alice.select( caretAt( 'a-1', 0 ) );
		alice.type( 'a-1', 'Hello world', 'abcHello world', 3 );
		alice.sync();
		bob.sync();

		// Carol opens the post after Alice's typing was stored. Her tab
		// holds none of those rows.
		const carol = await openTab( [
			paragraph( 'c-1', 'abcHello world', 'p1' ),
			paragraph( 'c-2', 'Two', 'p2' ),
		] );

		connectTabs();
		carol.session.receiveCaret(
			alice.session.clientId,
			alice.session.getCaretToSend()
		);

		expect( carol.locate( alice ) ).toEqual( {
			localClientId: 'c-1',
			richTextOffset: 3,
			attributeKey: 'content',
		} );
	} );

	it( 'removes a caret when its owner leaves', async () => {
		const { alice, bob } = await openAliceAndBob();

		alice.select( caretAt( 'a-1', 5 ) );
		expect( bob.caretOf( alice ) ).toBeDefined();

		// The server's list no longer has Alice.
		bob.session.applyRemoteAwareness( {
			[ bob.session.clientId ]: { collaboratorInfo: { id: 7 } },
		} );

		expect( bob.presence.getStates().has( alice.session.clientId ) ).toBe(
			false
		);

		// She is listed again, and has no caret until she sends one.
		bob.session.applyRemoteAwareness( {
			[ alice.session.clientId ]: { collaboratorInfo: { id: 7 } },
			[ bob.session.clientId ]: { collaboratorInfo: { id: 7 } },
		} );

		expect( bob.caretOf( alice ) ).toBeUndefined();
	} );

	it( 'draws the same caret again when its owner leaves and comes back', async () => {
		const { alice, bob } = await openAliceAndBob();
		const person = { collaboratorInfo: { id: 7, name: 'Editor' } };

		alice.select( caretAt( 'a-1', 5 ) );
		bob.session.applyRemoteAwareness( {
			[ bob.session.clientId ]: person,
		} );
		bob.session.applyRemoteAwareness( {
			[ alice.session.clientId ]: person,
			[ bob.session.clientId ]: person,
		} );
		bob.session.receiveCaret(
			alice.session.clientId,
			alice.session.getCaretToSend()
		);

		expect( bob.locate( alice ).richTextOffset ).toBe( 5 );
	} );

	it( 'keeps a caret when the server sends its list again', async () => {
		const { alice, bob } = await openAliceAndBob();

		alice.select( caretAt( 'a-1', 5 ) );
		bob.session.applyRemoteAwareness( {
			[ alice.session.clientId ]: {
				collaboratorInfo: { id: 7, name: 'Editor' },
			},
			[ bob.session.clientId ]: {
				collaboratorInfo: { id: 7, name: 'Editor' },
			},
		} );

		expect( bob.locate( alice ).richTextOffset ).toBe( 5 );
	} );

	it( 'takes a caret that arrives inside a presence entry, as the browser link carries it', async () => {
		const { alice, bob } = await openAliceAndBob();

		alice.session.onCaretWaiting( null );
		alice.select( caretAt( 'a-1', 5 ) );
		bob.session.applyRemoteAwareness( {
			[ alice.session.clientId ]: {
				collaboratorInfo: { id: 7, name: 'Editor' },
				editorState: alice.session.getCaretToSend(),
			},
			[ bob.session.clientId ]: {
				collaboratorInfo: { id: 7, name: 'Editor' },
			},
		} );

		expect( bob.locate( alice ).richTextOffset ).toBe( 5 );
	} );
} );

describe( 'live carets: when a tab shares none', () => {
	it( 'sends nothing more once the post is closed', async () => {
		const { alice } = await openAliceAndBob();

		// The caret moved a moment ago, and waits to be worked out.
		alice.provider.applyEditBatch( 'postType', 'post', 1, {
			operations: [],
			options: { isCached: false, undoIgnore: true },
			selection: caretAt( 'a-1', 5 ),
		} );
		alice.provider.unloadAll();

		const before = alice.presence.localChanges;

		jest.runOnlyPendingTimers();

		expect( alice.sent ).toEqual( [] );
		expect( alice.presence.localChanges ).toBe( before );
	} );

	it( 'neither sends nor shows a caret in block presence mode', async () => {
		const alice = await openTab( postBlocks( 'a' ), { liveCarets: false } );
		const bob = await openTab( postBlocks( 'b' ) );

		connectTabs();
		alice.select( caretAt( 'a-1', 5 ) );
		bob.select( caretAt( 'b-1', 3 ) );

		// Alice sends nothing, keeps nothing, and ignores Bob's caret.
		expect( alice.sent ).toEqual( [] );
		expect( alice.session.getCaretToSend() ).toBeNull();
		expect( alice.presence.getLocalState() ).not.toHaveProperty(
			'editorState'
		);
		expect( bob.sent ).toHaveLength( 1 );
		expect( alice.caretOf( bob ) ).toBeUndefined();
	} );

	it( 'shows no carets, and does not break, with a presence object that cannot show them', async () => {
		presenceShowsCarets = false;

		const alice = await openTab( postBlocks( 'a' ) );

		presenceShowsCarets = true;

		const bob = await openTab( postBlocks( 'b' ) );

		connectTabs();
		bob.select( caretAt( 'b-1', 3 ) );
		alice.select( caretAt( 'a-1', 5 ) );
		alice.type( 'a-1', 'Hello world', 'Hello, world', 6 );
		alice.sync();
		bob.sync();

		// Polling says "no caret" in the entry itself.
		alice.session.applyRemoteAwareness( {
			[ alice.session.clientId ]: { collaboratorInfo: { id: 7 } },
			[ bob.session.clientId ]: {
				collaboratorInfo: { id: 7 },
				editorState: null,
			},
		} );

		// An unknown field in a state would make that Gutenberg throw.
		expect(
			alice.presence.getStates().get( bob.session.clientId )
		).toEqual( { collaboratorInfo: { id: 7 } } );
		expect( alice.sent ).toEqual( [] );
		expect( bob.blocks()[ 0 ].attributes.content ).toBe( 'Hello, world' );
	} );
} );

describe( 'live carets: a post shown inside its template', () => {
	it( 'finds a block inside another block', async () => {
		const group = ( id: string ): EditorBlock => ( {
			clientId: `${ id }-g`,
			name: 'core/group',
			attributes: { metadata: { syncId: 'g1' } },
			innerBlocks: [
				paragraph( `${ id }-c1`, 'One', 'c1' ),
				paragraph( `${ id }-c2`, 'Two', 'c2' ),
			],
		} );

		wire = createWireServer( [
			roomParagraph( 'p1', 'Top' ),
			{
				syncId: 'g1',
				blockType: 'core/group',
				children: [
					roomParagraph( 'c1', 'One' ),
					roomParagraph( 'c2', 'Two' ),
				],
			},
		] );

		const alice = await openTab( [
			paragraph( 'a-1', 'Top', 'p1' ),
			group( 'a' ),
		] );
		const bob = await openTab( [
			paragraph( 'b-1', 'Top', 'p1' ),
			group( 'b' ),
		] );

		connectTabs();
		alice.select( caretAt( 'a-c2', 1 ) );

		expect(
			bob.locate( alice, [
				{ clientId: 'copy-1', innerBlocks: [] },
				{
					clientId: 'copy-g',
					innerBlocks: [
						{ clientId: 'copy-c1', innerBlocks: [] },
						{ clientId: 'copy-c2', innerBlocks: [] },
					],
				},
			] ).localClientId
		).toBe( 'copy-c2' );
	} );

	it( 'finds the block by where it sits when the editor’s ids differ', async () => {
		const { alice, bob } = await openAliceAndBob();

		alice.select( caretAt( 'a-2', 1 ) );

		// "Show Template": the blocks on screen are copies with ids of
		// their own.
		const onScreen: PresenceBlock[] = [
			{ clientId: 'copy-1', innerBlocks: [] },
			{ clientId: 'copy-2', innerBlocks: [] },
		];

		expect( bob.locate( alice, onScreen ) ).toEqual( {
			localClientId: 'copy-2',
			richTextOffset: 1,
			attributeKey: 'content',
		} );
		// Without a template, the id table's answer is on screen.
		expect(
			bob.locate( alice, [
				{ clientId: 'b-1', innerBlocks: [] },
				{ clientId: 'b-2', innerBlocks: [] },
			] ).localClientId
		).toBe( 'b-2' );
	} );
} );

describe( 'live carets: outside the blocks', () => {
	type AreaListener = Parameters<
		NonNullable< IntentLogProviderOptions[ 'watchAreas' ] >
	>[ 0 ];

	/** Opens the post for both, with a way to put Alice into an area. */
	async function openWithAreas() {
		let report: AreaListener = () => {};
		const alice = await openTab( postBlocks( 'a' ), {
			watchAreas: ( listener ) => {
				report = listener;
			},
		} );
		const bob = await openTab( postBlocks( 'b' ) );

		connectTabs();

		return {
			alice,
			bob,
			goTo: ( area: Parameters< AreaListener >[ 2 ], postId = '1' ) => {
				report( 'postType/post', postId, area );
				jest.runOnlyPendingTimers();
			},
		};
	}

	it( 'shares a caret in the title, and tells the overlay to draw none', async () => {
		const { alice, bob, goTo } = await openWithAreas();
		const area = { area: 'post-title', start: 3 };

		goTo( area );

		expect( alice.sent ).toEqual( [ area ] );
		expect( bob.caretOf( alice ) ).toEqual( {
			selection: { type: 'none' },
			area,
		} );
	} );

	it( 'puts the area before the selected block, and goes back to the block after it', async () => {
		const { alice, bob, goTo } = await openWithAreas();

		// The sidebar keeps the block selected while the person is in it.
		alice.select( caretAt( 'a-1', 5 ) );
		goTo( { area: 'sidebar' } );
		expect( bob.caretOf( alice ) ).toEqual( {
			selection: { type: 'none' },
			area: { area: 'sidebar' },
		} );

		goTo( null );
		expect( bob.caretOf( alice ) ).not.toHaveProperty( 'area' );
		expect( bob.locate( alice ).richTextOffset ).toBe( 5 );
	} );

	it( 'keeps an area caret as it is when text in the blocks changes', async () => {
		const { alice, bob, goTo } = await openWithAreas();

		goTo( { area: 'post-title', start: 3 } );
		bob.type( 'b-1', 'Hello world', 'XHello world', 1 );
		bob.sync();
		alice.sync();

		expect( bob.caretOf( alice ) ).toMatchObject( {
			area: { area: 'post-title', start: 3 },
		} );
		expect( alice.sent ).toHaveLength( 1 );
	} );

	it( 'ignores an area of a post it does not hold', async () => {
		const { alice, goTo } = await openWithAreas();

		goTo( { area: 'post-title', start: 3 }, '2' );

		expect( alice.sent ).toEqual( [] );
	} );
} );

describe( 'live carets: a click the editor reports without a letter', () => {
	/** Alice's page, and where its caret is. */
	async function openWithPage() {
		let caret: { attributeKey: string; offset: number } | null = null;
		let moved = () => {};
		const alice = await openTab( postBlocks( 'a' ), {
			blockCaret: {
				read: ( clientId ) => ( 'a-1' === clientId ? caret : null ),
				watch: ( listener ) => {
					moved = listener;
				},
			},
		} );
		const bob = await openTab( postBlocks( 'b' ) );

		connectTabs();

		return {
			alice,
			bob,
			movePageCaret: ( offset: number ) => {
				caret = { attributeKey: 'content', offset };
				moved();
				jest.runOnlyPendingTimers();
			},
		};
	}

	const wholeBlock: EditorSelection = {
		selectionStart: { clientId: 'a-1' },
		selectionEnd: { clientId: 'a-1' },
	};

	it( 'takes the letter from the page, also when the page knows it later', async () => {
		const { alice, bob, movePageCaret } = await openWithPage();

		alice.select( wholeBlock );
		expect( bob.locate( alice ).richTextOffset ).toBeNull();

		movePageCaret( 4 );
		expect( bob.locate( alice ) ).toEqual( {
			localClientId: 'b-1',
			richTextOffset: 4,
			attributeKey: 'content',
		} );
	} );

	it( 'believes the editor when it does name a letter', async () => {
		const { alice, bob, movePageCaret } = await openWithPage();

		movePageCaret( 4 );
		alice.select( caretAt( 'a-1', 7 ) );
		movePageCaret( 2 );

		expect( bob.locate( alice ).richTextOffset ).toBe( 7 );
		expect( alice.sent ).toHaveLength( 1 );
	} );
} );
