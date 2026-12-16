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
import type { EngineSessionCodec } from '../../../../plugins/real-time-collaboration/src/registry/types';
import type { TransportSessionCodec } from '../../../../plugins/real-time-collaboration/src/transports/session-extensions';

/*
 * Carets on the socket. The daemon passes a caret message on and stores
 * nothing, so the tab sends its caret again whenever someone could be
 * without it: a new person in the room, and a new connection.
 */
jest.mock( '@wordpress/api-fetch' );

jest.mock(
	'../../../../plugins/real-time-collaboration/src/transports/http-polling/polling-manager',
	() => ( {
		pollingManager: {
			registerRoom: jest.fn(),
			releaseRoom: jest.fn( async () => ( { cursor: 0 } ) ),
			unregisterRoom: jest.fn(),
		},
	} )
);

const ROOM = 'postType/post:1';

/**
 * The caret messages a socket was asked to carry.
 * @param ws The socket.
 */
const caretsSentOn = (
	ws: FakeWebSocket
): Array< { room: string; client_id: number; state: object | null } > =>
	ws.sent
		.map( ( frame ) => JSON.parse( frame ) )
		.filter( ( frame ) => 'caret' === frame.type );

/**
 * A caret at an offset of the first paragraph.
 * @param offset How many letters are in front of the caret.
 */
const caretAt = ( offset: number ) => ( {
	seq: 4,
	author: 'u1c101',
	start: { syncId: 'p1', field: 'content', offset },
} );

/** A stand-in session with a caret a test can move. */
interface CaretSession {
	session: EngineSessionCodec;
	receiveCaret: jest.Mock;
	/** Moves the caret, as the editor does. */
	move: ( caret: object | null ) => void;
	/** Whether a transport listens for caret changes. */
	isHeard: () => boolean;
}

function caretSession(): CaretSession {
	let caret: object | null = null;
	let listener: ( () => void ) | null = null;
	const receiveCaret = jest.fn();
	const session: TransportSessionCodec = {
		clientId: 101,
		engineSlug: 'intent-log',
		engineProtocol: 1,
		onWorkWaiting: () => {},
		hasUpdatesToSend: () => false,
		takeUpdatesToSend: () => [],
		connectionLost: () => {},
		receiveUpdates: () => {},
		receiveVerdicts: () => {},
		getLocalAwareness: () => ( {} ),
		applyRemoteAwareness: () => {},
		destroy: () => {},
		getCaretToSend: () => caret,
		onCaretWaiting: ( cb ) => {
			listener = cb;
		},
		receiveCaret,
	};

	return {
		session,
		receiveCaret,
		move: ( next ) => {
			caret = next;
			listener?.();
		},
		isHeard: () => null !== listener,
	};
}

/**
 * The daemon's answer to a tab's own request.
 * @param awareness Who is in the room.
 * @param features  The message types the daemon lists, or null for none.
 */
const answer = (
	awareness: object,
	features: string[] | null = [ 'caret' ]
) => {
	const message: Record< string, unknown > = {
		type: 'sync',
		rooms: [ { room: ROOM, awareness, updates: [], lastRowId: 1 } ],
	};

	if ( features ) {
		message.features = features;
	}

	return message;
};

/**
 * What the daemon pushes when someone else's presence changed.
 * @param awareness Who is in the room.
 */
const pushed = ( awareness: object ) => answer( awareness, null );

/**
 * Registers the room and opens the socket.
 *
 * @param tab The session.
 * @return The socket.
 */
async function openSocket( tab: CaretSession ): Promise< FakeWebSocket > {
	websocketManager.registerRoom( {
		room: ROOM,
		session: tab.session,
		onStatusChange: () => {},
	} );
	await Promise.resolve();
	await Promise.resolve();

	const ws = FakeWebSocket.instances[ FakeWebSocket.instances.length - 1 ];

	ws.open();

	return ws;
}

describe( 'websocket manager: carets', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		(
			window as Window & { _wpCollaborationTransportConfig?: object }
		 )._wpCollaborationTransportConfig = {
			websocket: { url: 'ws://localhost:8787' },
		};
		Object.assign( window, { WebSocket: FakeWebSocket } );
	} );

	afterEach( () => {
		resetWebSocketManagerForTesting();
		FakeWebSocket.instances = [];
		delete (
			window as Window & { _wpCollaborationTransportConfig?: object }
		 )._wpCollaborationTransportConfig;
		jest.useRealTimers();
	} );

	it( 'sends a caret the moment it moves, with the room and the tab’s client id', async () => {
		const tab = caretSession();
		const ws = await openSocket( tab );

		ws.receive( answer( { 101: {}, 202: {} } ) );
		tab.move( caretAt( 5 ) );

		expect( caretsSentOn( ws ) ).toEqual( [
			{ type: 'caret', room: ROOM, client_id: 101, state: caretAt( 5 ) },
		] );
	} );

	it( 'sends at most one caret per 250 ms, and always the last position', async () => {
		const tab = caretSession();
		const ws = await openSocket( tab );

		ws.receive( answer( { 101: {}, 202: {} } ) );
		tab.move( caretAt( 1 ) );
		tab.move( caretAt( 2 ) );
		tab.move( caretAt( 3 ) );

		expect( caretsSentOn( ws ) ).toHaveLength( 1 );

		jest.advanceTimersByTime( 249 );
		expect( caretsSentOn( ws ) ).toHaveLength( 1 );

		jest.advanceTimersByTime( 1 );
		expect( caretsSentOn( ws ).map( ( frame ) => frame.state ) ).toEqual( [
			caretAt( 1 ),
			caretAt( 3 ),
		] );

		// Nothing more is sent for a caret that stays.
		jest.advanceTimersByTime( 5000 );
		expect( caretsSentOn( ws ) ).toHaveLength( 2 );
	} );

	it( 'sends no caret to a daemon that has not said it passes them on', async () => {
		const tab = caretSession();
		const ws = await openSocket( tab );

		// A daemon with older code: its answer lists no features.
		ws.receive( answer( { 101: {}, 202: {} }, null ) );
		tab.move( caretAt( 5 ) );
		jest.advanceTimersByTime( 1000 );

		expect( caretsSentOn( ws ) ).toEqual( [] );
	} );

	it( 'sends the caret it has when the daemon’s first answer arrives', async () => {
		const tab = caretSession();
		const ws = await openSocket( tab );

		// The person clicked into the text before the socket answered.
		tab.move( caretAt( 5 ) );
		expect( caretsSentOn( ws ) ).toEqual( [] );

		ws.receive( answer( { 101: {}, 202: {} } ) );

		expect( caretsSentOn( ws ).map( ( frame ) => frame.state ) ).toEqual( [
			caretAt( 5 ),
		] );
	} );

	it( 'sends the caret again when a new person appears in the room', async () => {
		const tab = caretSession();
		const ws = await openSocket( tab );

		ws.receive( answer( { 101: {}, 202: {} } ) );
		tab.move( caretAt( 5 ) );
		jest.advanceTimersByTime( 1000 );

		// The same people: nothing to send.
		ws.receive( pushed( { 101: {}, 202: {} } ) );
		expect( caretsSentOn( ws ) ).toHaveLength( 1 );

		// A third person opens the post.
		ws.receive( pushed( { 101: {}, 202: {}, 303: {} } ) );
		expect( caretsSentOn( ws ).map( ( frame ) => frame.state ) ).toEqual( [
			caretAt( 5 ),
			caretAt( 5 ),
		] );

		// A person who leaves needs nothing.
		ws.receive( pushed( { 101: {}, 303: {} } ) );
		jest.advanceTimersByTime( 1000 );
		expect( caretsSentOn( ws ) ).toHaveLength( 2 );
	} );

	it( 'sends nothing while it is alone, and its caret to the first person who joins', async () => {
		const tab = caretSession();
		const ws = await openSocket( tab );

		ws.receive( answer( { 101: {} } ) );
		tab.move( caretAt( 1 ) );
		jest.advanceTimersByTime( 1000 );
		tab.move( caretAt( 2 ) );
		jest.advanceTimersByTime( 11000 );

		expect( caretsSentOn( ws ) ).toEqual( [] );

		ws.receive( pushed( { 101: {}, 202: {} } ) );

		expect( caretsSentOn( ws ).map( ( frame ) => frame.state ) ).toEqual( [
			caretAt( 2 ),
		] );
	} );

	it( 'sends the caret again within ten seconds, for a person who comes back from polling', async () => {
		const tab = caretSession();
		const ws = await openSocket( tab );

		ws.receive( answer( { 101: {}, 202: {} } ) );
		tab.move( caretAt( 5 ) );
		expect( caretsSentOn( ws ) ).toHaveLength( 1 );

		// 202 was on polling for a while and has the socket again. The
		// presence list had them all along, so nobody looks new.
		ws.receive( pushed( { 101: {}, 202: {} } ) );
		jest.advanceTimersByTime( 10000 );

		expect( caretsSentOn( ws ).map( ( frame ) => frame.state ) ).toEqual( [
			caretAt( 5 ),
			caretAt( 5 ),
		] );
	} );

	it( 'says nothing after a reconnect when it has no caret, as in block presence mode', async () => {
		const tab = caretSession();
		const ws = await openSocket( tab );

		ws.receive( answer( { 101: {}, 202: {} } ) );
		ws.close();
		await jest.advanceTimersByTimeAsync( 1000 );

		const ws2 = FakeWebSocket.instances[ 1 ];

		ws2.open();
		await jest.advanceTimersByTimeAsync( 0 );
		ws2.receive( answer( { 101: {}, 202: {} } ) );
		jest.advanceTimersByTime( 11000 );

		expect( caretsSentOn( ws2 ) ).toEqual( [] );
	} );

	it( 'says nothing about a caret it never shared', async () => {
		const tab = caretSession();
		const ws = await openSocket( tab );

		ws.receive( answer( { 101: {}, 202: {} } ) );
		ws.receive( pushed( { 101: {}, 202: {}, 303: {} } ) );
		tab.move( null );
		jest.advanceTimersByTime( 1000 );

		expect( caretsSentOn( ws ) ).toEqual( [] );
	} );

	it( 'takes its caret away once, when the person deselects', async () => {
		const tab = caretSession();
		const ws = await openSocket( tab );

		ws.receive( answer( { 101: {}, 202: {} } ) );
		tab.move( caretAt( 5 ) );
		jest.advanceTimersByTime( 1000 );
		tab.move( null );
		jest.advanceTimersByTime( 1000 );
		ws.receive( pushed( { 101: {}, 202: {}, 303: {} } ) );
		jest.advanceTimersByTime( 1000 );

		expect( caretsSentOn( ws ).map( ( frame ) => frame.state ) ).toEqual( [
			caretAt( 5 ),
			null,
		] );
	} );

	it( 'hands a caret that arrives to the session of its room', async () => {
		const tab = caretSession();
		const ws = await openSocket( tab );

		ws.receive( answer( { 101: {}, 202: {} } ) );
		ws.receive( {
			type: 'caret',
			room: ROOM,
			client_id: 202,
			state: caretAt( 7 ),
		} );
		ws.receive( {
			type: 'caret',
			room: ROOM,
			client_id: 202,
			state: null,
		} );

		expect( tab.receiveCaret.mock.calls ).toEqual( [
			[ 202, caretAt( 7 ) ],
			[ 202, null ],
		] );
	} );

	it( 'ignores a caret it cannot place, and keeps the socket', async () => {
		const tab = caretSession();
		const ws = await openSocket( tab );

		ws.receive( answer( { 101: {}, 202: {} } ) );
		tab.receiveCaret.mockImplementationOnce( () => {
			throw new Error( 'Bad caret' );
		} );

		for ( const message of [
			{
				type: 'caret',
				room: 'postType/post:999',
				client_id: 202,
				state: caretAt( 1 ),
			},
			{ type: 'caret', room: ROOM, client_id: 'x', state: caretAt( 1 ) },
			{ type: 'caret', client_id: 202, state: caretAt( 1 ) },
			{ type: 'caret', room: ROOM, client_id: 202, state: caretAt( 1 ) },
		] ) {
			expect( () => ws.receive( message ) ).not.toThrow();
		}

		// The last one reached the session, which threw.
		expect( tab.receiveCaret ).toHaveBeenCalledTimes( 1 );
		expect( ws.readyState ).toBe( FakeWebSocket.OPEN );
	} );

	it( 'stops sending when the socket closes, and sends the caret again on the next connection', async () => {
		const tab = caretSession();
		const ws = await openSocket( tab );

		ws.receive( answer( { 101: {}, 202: {} } ) );
		tab.move( caretAt( 5 ) );
		expect( caretsSentOn( ws ) ).toHaveLength( 1 );

		// The daemon goes away. Polling has the room, and the socket no
		// longer listens for the caret.
		ws.close();
		expect( tab.isHeard() ).toBe( false );

		tab.move( caretAt( 6 ) );

		await jest.advanceTimersByTimeAsync( 1000 );
		await Promise.resolve();

		const ws2 = FakeWebSocket.instances[ 1 ];

		expect( ws2 ).toBeDefined();
		ws2.open();
		await jest.advanceTimersByTimeAsync( 0 );

		// Nothing goes out before the new daemon says it knows carets.
		expect( caretsSentOn( ws2 ) ).toEqual( [] );

		ws2.receive( answer( { 101: {}, 202: {} } ) );

		expect( caretsSentOn( ws2 ).map( ( frame ) => frame.state ) ).toEqual( [
			caretAt( 6 ),
		] );
		expect( tab.isHeard() ).toBe( true );
	} );

	it( 'takes a caret away on the next connection when it went away while the socket was down', async () => {
		const tab = caretSession();
		const ws = await openSocket( tab );

		ws.receive( answer( { 101: {}, 202: {} } ) );
		tab.move( caretAt( 5 ) );
		ws.close();
		tab.move( null );

		await jest.advanceTimersByTimeAsync( 1000 );
		await Promise.resolve();

		const ws2 = FakeWebSocket.instances[ 1 ];

		ws2.open();
		await jest.advanceTimersByTimeAsync( 0 );
		ws2.receive( answer( { 101: {}, 202: {} } ) );

		// The others still hold the old caret.
		expect( caretsSentOn( ws2 ).map( ( frame ) => frame.state ) ).toEqual( [
			null,
		] );
	} );
} );
