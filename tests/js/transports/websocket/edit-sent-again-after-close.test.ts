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
 * Internal dependencies
 */
import {
	websocketManager,
	resetWebSocketManagerForTesting,
} from '../../../../plugins/real-time-collaboration/src/transports/websocket/websocket-manager';
import { FakeWebSocket } from './fake-websocket';
import { postSyncUpdate } from '../../../../plugins/real-time-collaboration/src/transports/http-polling/utils';
import type {
	SyncPayload,
	SyncResponse,
	SyncUpdate,
} from '../../../../plugins/real-time-collaboration/src/transports/http-polling/types';
import {
	createIntentLogSession,
	INTENT_LOG_UPDATE_TYPES,
} from '../../../../plugins/real-time-collaboration/src/engines/intent-log-session';
import { createDocument } from '../../../../plugins/real-time-collaboration/src/engines/intent-log/document.js';

/*
 * An open WebSocket has no queue. An edit is written to the socket once.
 * If the socket closes before the server reads the edit, the session
 * still holds it as unanswered, is told the connection was lost, and
 * hands it out again to whichever route serves the room next.
 */

jest.mock(
	'../../../../plugins/real-time-collaboration/src/transports/http-polling/utils',
	() => ( {
		...( jest.requireActual(
			'../../../../plugins/real-time-collaboration/src/transports/http-polling/utils'
		) as object ),
		postSyncUpdate: jest.fn(),
		postSyncUpdateNonBlocking: jest.fn(),
	} )
);

const mockPostSyncUpdate = jest.mocked( postSyncUpdate );

const ROOM = 'postType/post:1';

/**
 * The edits a socket was asked to carry, across all its frames.
 *
 * @param socket The stand-in socket.
 * @return The updates.
 */
function updatesSentOn( socket: FakeWebSocket ): SyncUpdate[] {
	return socket.sent.flatMap( ( frame ) => {
		const parsed: { rooms: Array< { updates: SyncUpdate[] } > } =
			JSON.parse( frame );
		return parsed.rooms.flatMap( ( room ) => room.updates );
	} );
}

/**
 * The newest stand-in socket.
 *
 * @return The socket.
 */
function latestSocket(): FakeWebSocket {
	const socket = FakeWebSocket.instances.at( -1 );
	if ( ! socket ) {
		throw new Error( 'No socket was opened.' );
	}

	return socket;
}

/**
 * The server's first message: a document with one paragraph, "Hello".
 *
 * @param socket The stand-in socket.
 */
function receiveDocument( socket: FakeWebSocket ): void {
	socket.receive( {
		type: 'sync',
		rooms: [
			{
				room: ROOM,
				awareness: {},
				updates: [
					{
						data: JSON.stringify( {
							doc: createDocument( [
								{
									syncId: 'p1',
									blockType: 'core/paragraph',
									text: 'Hello',
								},
							] ),
						} ),
						type: INTENT_LOG_UPDATE_TYPES.SNAPSHOT,
					},
				],
				lastRowId: 1,
			},
		],
	} );
}

describe( 'an edit sent on a WebSocket that dies before the server reads it', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		Object.assign( window, {
			WebSocket: FakeWebSocket,
			_wpCollaborationTransportConfig: {
				websocket: { url: 'ws://localhost:8787' },
			},
		} );
		mockPostSyncUpdate.mockClear();
		// The polling server has nothing new and answers no edit.
		mockPostSyncUpdate.mockImplementation(
			async ( payload: SyncPayload ): Promise< SyncResponse > => ( {
				rooms: payload.rooms.map( ( room ) => ( {
					room: room.room,
					lastRowId: room.afterRowId,
					awareness: {},
					updates: [],
				} ) ),
			} )
		);
	} );

	afterEach( () => {
		websocketManager.unregisterRoom( ROOM );
		resetWebSocketManagerForTesting();
		FakeWebSocket.instances = [];
		jest.clearAllTimers();
		jest.useRealTimers();
	} );

	it( 'is sent again after the socket closes', async () => {
		const session = createIntentLogSession( {
			userId: 1,
			clientId: 11,
		} );
		websocketManager.registerRoom( {
			room: ROOM,
			session,
			onStatusChange: jest.fn(),
		} );
		await jest.advanceTimersByTimeAsync( 0 );

		// The socket opens and the server sends the document.
		const firstSocket = latestSocket();
		firstSocket.open();
		receiveDocument( firstSocket );

		// The person types. The edit is written to the open socket.
		const edit = session.author( 'edit_text', {
			syncId: 'p1',
			field: 'content',
			ops: [ { retain: 5 }, { insert: ' world' } ],
		} );
		const carriesTheEdit = ( update: SyncUpdate ) =>
			update.data.includes( edit.intentId );
		expect( updatesSentOn( firstSocket ).some( carriesTheEdit ) ).toBe(
			true
		);

		// The socket dies before the server reads the edit, so no
		// answer ever arrives. Polling takes the room over at once.
		firstSocket.close();
		await jest.advanceTimersByTimeAsync( 900 );
		expect( session.getPendingCount() ).toBe( 1 );

		// One second after the close, the socket comes back and takes
		// the room back from polling.
		await jest.advanceTimersByTimeAsync( 100 );
		const secondSocket = latestSocket();
		expect( secondSocket ).not.toBe( firstSocket );
		secondSocket.open();
		await jest.advanceTimersByTimeAsync( 30000 );

		// Both routes were used after the close, and one of them
		// carried the edit again.
		const sentAfterTheClose = [
			...mockPostSyncUpdate.mock.calls.flatMap( ( [ payload ] ) =>
				payload.rooms.flatMap( ( room ) => room.updates )
			),
			...updatesSentOn( secondSocket ),
		];
		expect( mockPostSyncUpdate ).toHaveBeenCalled();
		expect( secondSocket.sent.length ).toBeGreaterThan( 0 );
		expect( sentAfterTheClose.some( carriesTheEdit ) ).toBe( true );
	} );

	it( 'is sent after the user logs in again, and the edits of others still arrive', async () => {
		const session = createIntentLogSession( {
			userId: 1,
			clientId: 11,
		} );
		const onChange = jest.fn();
		session.onChange( onChange );
		const onStatusChange = jest.fn();
		websocketManager.registerRoom( {
			room: ROOM,
			session,
			onStatusChange,
		} );
		await jest.advanceTimersByTimeAsync( 0 );
		const firstSocket = latestSocket();
		firstSocket.open();
		receiveDocument( firstSocket );
		const edit = session.author( 'edit_text', {
			syncId: 'p1',
			field: 'content',
			ops: [ { retain: 5 }, { insert: ' world' } ],
		} );

		// The login ends: the server closes the socket, and it refuses
		// the request that polling makes instead. That writes an error to
		// the console.
		const consoleError = jest
			.spyOn( console, 'error' )
			.mockImplementation( () => {} );
		mockPostSyncUpdate.mockRejectedValue( {
			code: 'rest_cookie_invalid_nonce',
			data: { status: 403 },
		} );
		onStatusChange.mockClear();
		firstSocket.close();
		await jest.advanceTimersByTimeAsync( 1000 );
		expect( mockPostSyncUpdate ).toHaveBeenCalledTimes( 1 );

		// The user logs in, so the next socket opens.
		const secondSocket = latestSocket();
		expect( secondSocket ).not.toBe( firstSocket );
		// Until then, polling alone reports: once for its one request.
		expect( onStatusChange.mock.calls ).toEqual( [
			[ { status: 'connecting' } ],
		] );
		secondSocket.open();
		await jest.advanceTimersByTimeAsync( 0 );
		expect(
			updatesSentOn( secondSocket ).filter( ( update ) =>
				update.data.includes( edit.intentId )
			)
		).toHaveLength( 1 );

		onChange.mockClear();
		secondSocket.receive( {
			type: 'sync',
			rooms: [
				{
					room: ROOM,
					awareness: {},
					updates: [
						{
							data: JSON.stringify( {
								intentId: 'u2c22:1',
								authorTabId: 'u2c22',
								baseSeq: 0,
								txnId: null,
								type: 'edit_text',
								payload: {
									syncId: 'p1',
									field: 'content',
									ops: [ { insert: 'Oh. ' } ],
								},
								seq: 1,
							} ),
							type: INTENT_LOG_UPDATE_TYPES.INTENT,
						},
					],
					lastRowId: 2,
				},
			],
		} );
		expect( onChange ).toHaveBeenCalled();
		expect( session.getDocument()!.root[ 0 ].fields.content.text ).toBe(
			'Oh. Hello world'
		);
		consoleError.mockRestore();
	} );
} );
