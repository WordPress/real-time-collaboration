/**
 * Internal dependencies
 */
import type {
	AwarenessState,
	ConnectionStatus,
	EngineSessionCodec,
	EngineUpdate,
} from '../../registry/types';
import {
	ConnectionError,
	ConnectionErrorCode,
} from '../../registry/connection-error';
import type { TransportSessionCodec } from '../session-extensions';
import {
	installSyncDebug,
	isSyncDebugEnabled,
	recordPoll,
	registerDebugSession,
	unregisterDebugSession,
} from '../../debug/inspector';
import { pollingManager } from '../http-polling/polling-manager';
import { getClientLimitPerRoom } from '../connection-limit';
import {
	getPresenceRoom,
	getPresenceToken,
	installSignalingLifecycle,
	setSyncClientId,
} from '../advisory/signaling';

/**
 * A codec-driven WebSocket transport, symmetric with the HTTP polling
 * manager but PUSH-based: one shared socket carries every room, the server
 * pushes peers' updates the instant they arrive, and the client speaks the
 * same room-request/room-response shape the REST endpoints use (wrapped in a
 * `{type:'sync'}` frame). The transport never interprets update payloads —
 * it moves the engine session codec's opaque updates and awareness, exactly
 * like the polling transport.
 *
 * The daemon checks the WordPress login cookie, Origin, and editing
 * permission during the handshake. The browser sends the cookie and Origin.
 *
 * A PREFERRED TRANSPORT (docs/transports.md): the socket
 * carries everything while it is open, and short polling, the base
 * transport, is the fallback whenever it is not — the daemon unreachable, authentication
 * refused, the socket dropped. A room the socket cannot serve is HELD
 * with the polling manager at the cursor the socket had reached; when the
 * socket (re)opens, the room is reclaimed at the cursor polling reached.
 * Rows are therefore delivered by exactly one lane at a time and never
 * replayed across the handoff.
 *
 * Neither lane keeps a queue. The session holds every update the server
 * has not answered, and whichever lane serves the room asks it what to
 * send. When a socket closes, the session is told, and the updates that
 * were on their way go out again on the next lane.
 *
 * Carets (where each person is in the text) travel in a message of their
 * own, `{type:'caret'}`, which the daemon passes on to the room's other
 * sockets and never stores. Nothing remembers a caret, so this file sends
 * the tab's caret again when a new person shows up in a room, when the
 * socket opens again, and with the presence every ten seconds. The last
 * one is for a person who comes back from polling: they never left the
 * presence list, so nothing else tells that they need it.
 * See docs/protocol.md.
 */

const RECONNECT_BASE_MS = 1000;
const RECONNECT_MAX_MS = 30000;
// A connection attempt that has not opened by then hands the rooms to
// short polling while it keeps trying (a black-holed port can take the
// browser tens of seconds to give up on; a refused one fails at once).
const CONNECT_ATTEMPT_MS = 5000;
const AWARENESS_INTERVAL_MS = 10000;
// The shortest time between two caret messages of one room. The last
// position is always sent.
const CARET_SEND_INTERVAL_MS = 250;
// The message type a daemon lists when it passes carets on.
const CARET_FEATURE = 'caret';

interface RoomState {
	room: string;
	isPrimaryRoom: boolean;
	session: EngineSessionCodec;
	cursor: number;
	/** The room generation this session bootstrapped under. */
	generation?: string;
	onStatusChange: ( status: ConnectionStatus ) => void;
	/** Whether short polling currently serves this room (socket down). */
	held: boolean;
	/** The client ids of the room's last presence list. */
	knownClients: Set< string >;
	/** When the room's last caret message went out. */
	caretSentAt: number;
	/**
	 * Whether other tabs may hold a caret of this tab: the last caret
	 * sent was a real one. A tab with no caret says so only then.
	 */
	caretShared: boolean;
	/** The timer of a caret that waits for its turn. */
	caretTimer: ReturnType< typeof setTimeout > | null;
}

/** A caret message, in either direction. */
interface CaretMessage {
	type: 'caret';
	room: string;
	client_id: number;
	state: object | null;
}

/** A message from the daemon, before its members are checked. */
interface ServerMessage {
	type?: string;
	/** In a `sync` message. */
	rooms?: ServerRoom[];
	/** In a `sync` message: the other message types the daemon knows. */
	features?: string[];
	/** In a `caret` message. */
	room?: string;
	client_id?: number;
	state?: object | null;
}

interface ServerRoom {
	room: string;
	awareness: AwarenessState;
	updates: EngineUpdate[];
	lastRowId: number;
	/** Changes whenever the server restarts the room (fresh genesis). */
	roomResetId?: string;
	verdicts?: unknown[];
	/** The room's newest position, sent when the request stored updates. */
	headSeq?: number;
}

const rooms = new Map< string, RoomState >();

// Console stub for the sync inspector (wpSync.enable() and friends).
installSyncDebug();

let socket: WebSocket | null = null;
let reconnectAttempts = 0;
let reconnectTimer: ReturnType< typeof setTimeout > | null = null;
let awarenessTimer: ReturnType< typeof setInterval > | null = null;
let connecting = false;
let connectAttemptTimer: ReturnType< typeof setTimeout > | null = null;
let hasCheckedConnectionLimit = false;
// Whether the daemon behind the open socket passes carets on. A daemon
// with older code does not know the message and would answer with an
// error, which makes this file leave the socket. So no caret is sent
// until the daemon has said that it knows them.
let daemonRelaysCarets = false;

function clearConnectAttemptTimer(): void {
	if ( connectAttemptTimer ) {
		clearTimeout( connectAttemptTimer );
		connectAttemptTimer = null;
	}
}

/**
 * The announced socket URL.
 *
 * @return {string} Socket URL.
 */
function socketUrl(): string {
	const base = announcedSocketUrl();
	if ( ! base ) {
		throw new Error( 'WebSocket URL is not configured' );
	}
	return base;
}

/**
 * The socket address the server printed, or an empty string. The server
 * prints none when the site has no sync daemon address set. WebSocket is
 * the default transport and most sites run no daemon, so this is the
 * usual case there: the rooms stay on polling.
 *
 * @return The address, or an empty string.
 */
function announcedSocketUrl(): string {
	// Announced through the framework's `wp_rtc_transport_client_config`
	// filter (hooked by this plugin's PHP half).
	const transportConfig = (
		window as Window & {
			_wpCollaborationTransportConfig?: {
				websocket?: { url?: string };
			};
		}
	 )._wpCollaborationTransportConfig;
	return transportConfig?.websocket?.url ?? '';
}

/**
 * Builds the sync frame for a set of rooms, optionally carrying each room's
 * queued local update.
 *
 * @param {Map<string, EngineUpdate[]>} pending Per-room updates to send.
 * @return {string} JSON frame.
 */
function buildSyncFrame( pending: Map< string, EngineUpdate[] > ): string {
	const payloadRooms = [];
	for ( const state of rooms.values() ) {
		payloadRooms.push( {
			afterRowId: state.cursor,
			awareness: state.session.getLocalAwareness(),
			client_id: state.session.clientId,
			room: state.room,
			updates: pending.get( state.room ) ?? [],
			...( state.session.engineSlug
				? {
						engine: state.session.engineSlug,
						engine_protocol: state.session.engineProtocol,
				  }
				: {} ),
			// This tab's presence token, on its post's room only (see the
			// polling manager's twin).
			...( getPresenceRoom() === state.room && getPresenceToken()
				? { presence_token: getPresenceToken()! }
				: {} ),
			// The inspector's server-envelope opt-in (see debug/inspector.ts).
			...( isSyncDebugEnabled() ? { debug: true } : {} ),
		} );
	}
	return JSON.stringify( { type: 'sync', rooms: payloadRooms } );
}

/**
 * Sends a frame carrying the given per-room updates, feeding the inspector's
 * wire tap. The socket is push-based, so sends and receives are recorded as
 * separate one-directional entries (unlike the polling transport's paired
 * request/response records).
 *
 * @param {Map<string, EngineUpdate[]>} pending Per-room updates to send.
 */
function sendFrame( pending: Map< string, EngineUpdate[] > ): void {
	if ( ! socket || WebSocket.OPEN !== socket.readyState ) {
		return;
	}
	socket.send( buildSyncFrame( pending ) );
	if ( ! isSyncDebugEnabled() ) {
		return;
	}
	for ( const [ room, updates ] of pending ) {
		recordPoll( {
			room,
			sent: updates,
			received: [],
			cursorBefore: rooms.get( room )?.cursor,
		} );
	}
}

/**
 * Sends what a room's session has waiting over the socket, or opens the
 * socket first. The first frame on a new socket carries it then.
 *
 * @param state The room.
 */
function sendWaiting( state: RoomState ): void {
	if ( ! socket || WebSocket.OPEN !== socket.readyState ) {
		connect();
		return;
	}

	const updates = state.session.takeUpdatesToSend( {
		maxBytes: Infinity,
	} );

	if ( updates.length > 0 ) {
		sendFrame( new Map( [ [ state.room, updates ] ] ) );
	}
}

/**
 * Whether the room's last presence list has someone besides this tab.
 *
 * @param state The room.
 * @return Whether someone else is there.
 */
function hasCompany( state: RoomState ): boolean {
	const own = String( state.session.clientId );

	return Array.from( state.knownClients ).some( ( id ) => id !== own );
}

/**
 * Sends a room's caret now. A tab that is alone sends none: the first
 * person to join gets it (see `noteClients`).
 *
 * @param state The room.
 */
function sendCaret( state: RoomState ): void {
	const session: TransportSessionCodec = state.session;

	if (
		! daemonRelaysCarets ||
		state.held ||
		! socket ||
		WebSocket.OPEN !== socket.readyState ||
		! session.getCaretToSend ||
		! hasCompany( state )
	) {
		return;
	}

	const caret = session.getCaretToSend();

	if ( null === caret && ! state.caretShared ) {
		// Nobody holds a caret of this tab, so there is none to take away.
		return;
	}

	const message: CaretMessage = {
		type: 'caret',
		room: state.room,
		client_id: session.clientId,
		state: caret,
	};

	socket.send( JSON.stringify( message ) );
	state.caretSentAt = Date.now();
	state.caretShared = null !== caret;
}

/**
 * A room's caret should be sent. It goes at once when the room sent none
 * for a while, and otherwise when its turn comes. The session keeps only
 * the newest caret, so the last position is always the one sent.
 *
 * @param state The room.
 */
function caretWaiting( state: RoomState ): void {
	if ( ! daemonRelaysCarets || state.held || state.caretTimer ) {
		return;
	}

	const wait = state.caretSentAt + CARET_SEND_INTERVAL_MS - Date.now();

	if ( wait <= 0 ) {
		sendCaret( state );
		return;
	}

	state.caretTimer = setTimeout( () => {
		state.caretTimer = null;
		sendCaret( state );
	}, wait );
}

/**
 * Drops a room's caret that waits for its turn.
 *
 * @param state The room.
 */
function clearCaretTimer( state: RoomState ): void {
	if ( state.caretTimer ) {
		clearTimeout( state.caretTimer );
		state.caretTimer = null;
	}
}

/**
 * Notes who is in a room, and sends the tab's caret again when someone
 * new appeared. Nothing stores a caret, so a person who joins has none
 * until each tab sends its own again.
 *
 * @param state     The room.
 * @param awareness The room's presence list.
 */
function noteClients( state: RoomState, awareness: AwarenessState ): void {
	if ( ! awareness ) {
		// A message with no presence list says nothing about who is here.
		return;
	}

	const own = String( state.session.clientId );
	const listed = new Set( Object.keys( awareness ) );
	let hasNewClient = false;

	for ( const id of listed ) {
		if ( id !== own && ! state.knownClients.has( id ) ) {
			hasNewClient = true;
		}
	}

	state.knownClients = listed;

	if ( hasNewClient ) {
		caretWaiting( state );
	}
}

/**
 * Hands a caret that arrived to its room's session.
 *
 * @param message The message.
 */
function applyCaret( message: ServerMessage ): void {
	const state =
		'string' === typeof message.room
			? rooms.get( message.room )
			: undefined;
	const session: TransportSessionCodec | undefined = state?.session;

	if (
		! state ||
		state.held ||
		! session?.receiveCaret ||
		'number' !== typeof message.client_id
	) {
		return;
	}

	let caret: object | null = null;

	if ( message.state && 'object' === typeof message.state ) {
		caret = message.state;
	}

	try {
		session.receiveCaret( message.client_id, caret );
	} catch {
		// A malformed caret must not tear down the socket.
	}
}

/**
 * Test/diagnostic observability: mirrors the socket and per-room sync
 * state onto a window global, the way the retired test WS provider
 * exposed `__gutenbergTestWebSocketSync`. The websocket lane has no HTTP
 * responses to await, so the e2e fixtures (and humans in devtools) read
 * this instead. Cheap: a plain object rebuilt on lifecycle edges.
 */
function publishDebugState(): void {
	const roomsState: Record< string, { synced: boolean } > = {};
	for ( const state of rooms.values() ) {
		roomsState[ state.room ] = { synced: state.cursor > 0 };
	}
	(
		window as Window & {
			__wpSyncWsState?: {
				open: boolean;
				rooms: typeof roomsState;
				held: string[];
			};
		}
	 ).__wpSyncWsState = {
		open: !! socket && WebSocket.OPEN === socket.readyState,
		rooms: roomsState,
		held: Array.from( rooms.values() )
			.filter( ( state ) => state.held )
			.map( ( state ) => state.room ),
	};
}

/**
 * Applies a server room response to its room's codec.
 *
 * @param serverRoom One room's response.
 */
function applyServerRoom( serverRoom: ServerRoom ): void {
	const state = rooms.get( serverRoom.room );
	if ( ! state ) {
		return;
	}
	// Match polling: check the first room's initial response only.
	// Awareness includes this editor, so five means five total peers.
	if ( state.isPrimaryRoom && ! hasCheckedConnectionLimit ) {
		hasCheckedConnectionLimit = true;
		if (
			Object.keys( serverRoom.awareness ).length >
			getClientLimitPerRoom( state.room )
		) {
			state.onStatusChange( {
				status: 'disconnected',
				error: new ConnectionError(
					ConnectionErrorCode.CONNECTION_LIMIT_EXCEEDED,
					'Connection limit exceeded'
				),
			} );
			unregisterRoom( state.room );
			return;
		}
	}

	// The inspector's wire tap: pushed traffic, decoded.
	if ( isSyncDebugEnabled() ) {
		recordPoll( {
			room: serverRoom.room,
			sent: [],
			received: serverRoom.updates ?? [],
			verdicts: serverRoom.verdicts as
				| Array< Record< string, unknown > >
				| undefined,
			cursorBefore: state.cursor,
			cursorAfter: serverRoom.lastRowId,
			serverDebug: (
				serverRoom as {
					_debug?: Record< string, unknown >;
				}
			 )._debug,
		} );
	}

	/*
	 * Room generation: a changed token means the server reset the room to
	 * a fresh genesis. The session decides whether it can re-bootstrap
	 * (cursor 0, initial sync re-sent) or must leave; the rows in this
	 * frame belong to the new room and are re-delivered from cursor 0.
	 */
	if ( 'string' === typeof serverRoom.roomResetId ) {
		if ( undefined === state.generation ) {
			state.generation = serverRoom.roomResetId;
		} else if ( state.generation !== serverRoom.roomResetId ) {
			restartRoom(
				state,
				serverRoom.roomResetId,
				serverRoom.updates ?? []
			);
			return;
		}
	}

	state.session.applyRemoteAwareness( serverRoom.awareness );
	noteClients( state, serverRoom.awareness );

	try {
		state.session.receiveUpdates( serverRoom.updates ?? [] );
	} catch {
		// A malformed update must not tear down the socket.
	}
	if ( serverRoom.verdicts && state.session.receiveVerdicts ) {
		state.session.receiveVerdicts( serverRoom.verdicts as never );
	}
	state.cursor = serverRoom.lastRowId;
	publishDebugState();

	if ( 'number' === typeof serverRoom.headSeq ) {
		state.session.receiveHeadSeq?.( serverRoom.headSeq );
	}

	// The session found that it missed a row: read the room again from
	// its first row, as after a restart of the room by the server.
	if ( state.session.takeRestartRequest?.() ) {
		restartRoom( state, state.generation, [] );
	}
}

/**
 * Handles a room whose generation changed: see the polling manager's twin.
 * Re-bootstrapping re-sends the room's initial sync at cursor 0 so the
 * daemon delivers the new room from its genesis.
 *
 * @param state      The room's state.
 * @param generation The new generation token.
 * @param updates    The rows the frame carried for the new room.
 */
function restartRoom(
	state: RoomState,
	generation: string | undefined,
	updates: EngineUpdate[]
): void {
	const session = state.session as TransportSessionCodec;
	let decision: 'rebootstrap' | 'disconnect' = 'rebootstrap';
	try {
		decision = session.onRoomRestart?.( updates ) ?? 'rebootstrap';
	} catch {
		decision = 'disconnect';
	}
	if ( 'disconnect' === decision ) {
		state.onStatusChange( {
			status: 'disconnected',
			error: new ConnectionError(
				ConnectionErrorCode.UNKNOWN_ERROR,
				'The shared document was restarted by the server'
			),
		} );
		unregisterRoom( state.room );
		return;
	}
	state.generation = generation;
	state.cursor = 0;
	publishDebugState();
	// Ask for the room again from its first row.
	sendFrame( new Map( [ [ state.room, [] ] ] ) );
}

/**
 * Handles an incoming socket frame.
 *
 * @param {MessageEvent} event Socket message.
 */
function onMessage( event: MessageEvent ): void {
	let parsed: ServerMessage;
	try {
		parsed = JSON.parse( String( event.data ) );
	} catch {
		return;
	}
	if ( 'error' === parsed.type ) {
		// Polling rechecks permissions and retries the session's unanswered work.
		socket?.close();
		return;
	}
	if ( 'caret' === parsed.type ) {
		applyCaret( parsed );
		return;
	}
	if ( 'sync' !== parsed.type || ! Array.isArray( parsed.rooms ) ) {
		return;
	}
	for ( const serverRoom of parsed.rooms ) {
		applyServerRoom( serverRoom );
	}
	if (
		! daemonRelaysCarets &&
		Array.isArray( parsed.features ) &&
		parsed.features.includes( CARET_FEATURE )
	) {
		// The first answer on a socket: the daemon knows carets. Nobody
		// has this tab's caret after a new connection, so every room
		// sends its own now.
		daemonRelaysCarets = true;
		rooms.forEach( sendCaret );
	}
}

/**
 * Sends the first frame on a new socket: every room, each with what its
 * session has waiting.
 */
function sendInitialSync(): void {
	if ( ! socket || WebSocket.OPEN !== socket.readyState ) {
		return;
	}
	const pending = new Map< string, EngineUpdate[] >();
	for ( const state of rooms.values() ) {
		pending.set(
			state.room,
			state.session.takeUpdatesToSend( { maxBytes: Infinity } )
		);
	}
	sendFrame( pending );
}

/**
 * Makes the socket the one that hears when a room has something to send
 * (the polling manager takes that over while it serves the room).
 *
 * @param state The room.
 */
function bindLocalUpdates( state: RoomState ): void {
	const session: TransportSessionCodec = state.session;

	session.onWorkWaiting( () => sendWaiting( state ) );
	session.onCaretWaiting?.( () => caretWaiting( state ) );
}

function log(
	message: string,
	debug: object = {},
	errorLevel: 'log' | 'warn' | 'error' = 'log',
	force = false
): void {
	if ( ! force ) {
		return;
	}
	// eslint-disable-next-line no-console
	( console[ errorLevel ] || console.log )(
		`[WebSocketManager]: ${ message }`,
		debug
	);
}

/**
 * The socket cannot serve the rooms: park each one with short polling at
 * the cursor the socket had reached. Idempotent per room.
 */
function parkRooms(): void {
	for ( const state of rooms.values() ) {
		if ( state.held ) {
			continue;
		}
		state.held = true;
		// Polling carries the caret now, over the browser link. The others
		// may hold one this socket never sent, so the next socket has to
		// say so when there is none any more.
		clearCaretTimer( state );
		state.caretShared = true;
		const session: TransportSessionCodec = state.session;
		session.onCaretWaiting?.( null );
		// Whatever the socket carried and the server did not answer goes
		// out again, over polling. The socket stops listening first, so
		// that this does not make it reconnect at once.
		state.session.onWorkWaiting( () => {} );
		state.session.connectionLost();
		pollingManager.registerRoom( {
			room: state.room,
			session: state.session,
			log,
			onStatusChange: state.onStatusChange,
			initialCursor: state.cursor,
		} );
	}
	publishDebugState();
}

function hasHeldRooms(): boolean {
	for ( const state of rooms.values() ) {
		if ( state.held ) {
			return true;
		}
	}
	return false;
}

/**
 * The socket is open again: take every held room back from short
 * polling at the cursor polling reached. Resolves once the rooms are the
 * socket's again.
 *
 * @param opened The socket that opened.
 */
async function reclaimRooms( opened: WebSocket ): Promise< void > {
	const held = Array.from( rooms.values() ).filter( ( state ) => state.held );
	await Promise.all(
		held.map( async ( state ) => {
			const released = await pollingManager.releaseRoom( state.room );
			if ( rooms.get( state.room ) !== state ) {
				return; // Unregistered meanwhile.
			}
			state.cursor = Math.max( state.cursor, released.cursor );
			if ( socket !== opened || WebSocket.OPEN !== opened.readyState ) {
				// The socket died while polling finished its request: the
				// room stays held, back with polling at the cursor it
				// reached.
				pollingManager.registerRoom( {
					room: state.room,
					session: state.session,
					log,
					onStatusChange: state.onStatusChange,
					initialCursor: state.cursor,
				} );
				return;
			}
			state.held = false;
			bindLocalUpdates( state );
			registerDebugSession( state.room, state.session );
		} )
	);
	publishDebugState();
}

/**
 * Periodically pushes local awareness so peers see presence and the server
 * keeps this client's entry fresh. The carets go along, for a person who
 * missed one.
 */
function sendAwareness(): void {
	if (
		! socket ||
		WebSocket.OPEN !== socket.readyState ||
		0 === rooms.size
	) {
		return;
	}
	sendFrame( new Map() );
	rooms.forEach( sendCaret );
}

/**
 * Opens (or reuses) the shared socket.
 */
function connect(): void {
	if ( connecting || 0 === rooms.size ) {
		return;
	}
	if ( socket && WebSocket.OPEN === socket.readyState ) {
		return;
	}
	if ( ! announcedSocketUrl() ) {
		// No daemon address: polling serves the rooms, for good. No
		// socket attempt, and nothing to try again later.
		parkRooms();
		return;
	}
	connecting = true;
	rooms.forEach( ( state ) =>
		state.onStatusChange( { status: 'connecting' } )
	);
	clearConnectAttemptTimer();
	connectAttemptTimer = setTimeout( () => {
		connectAttemptTimer = null;
		if ( connecting ) {
			parkRooms();
		}
	}, CONNECT_ATTEMPT_MS );

	try {
		socket = new window.WebSocket( socketUrl(), [ 'wp-rtc' ] );
		socket.addEventListener( 'open', () => {
			const opened = socket;
			publishDebugState();
			connecting = false;
			clearConnectAttemptTimer();
			reconnectAttempts = 0;
			const proceed = () => {
				if ( socket !== opened ) {
					return; // Closed again meanwhile.
				}
				rooms.forEach( ( state ) =>
					state.onStatusChange( { status: 'connected' } )
				);
				sendInitialSync();
				if ( ! awarenessTimer ) {
					awarenessTimer = setInterval(
						sendAwareness,
						AWARENESS_INTERVAL_MS
					);
				}
			};
			// Reclaim held rooms from short polling first, so the
			// initial sync resumes at the cursor polling reached.
			if ( hasHeldRooms() ) {
				void reclaimRooms( opened! ).then( proceed );
			} else {
				proceed();
			}
		} );
		socket.addEventListener( 'message', onMessage );
		socket.addEventListener( 'close', onClose );
		socket.addEventListener( 'error', () => socket?.close() );
	} catch {
		connecting = false;
		clearConnectAttemptTimer();
		parkRooms();
		scheduleReconnect();
	}
}

/**
 * Handles socket close: mark disconnected and schedule a reconnect while any
 * room is still registered.
 */
function onClose(): void {
	publishDebugState();
	connecting = false;
	clearConnectAttemptTimer();
	socket = null;
	daemonRelaysCarets = false;
	if ( awarenessTimer ) {
		clearInterval( awarenessTimer );
		awarenessTimer = null;
	}
	if ( rooms.size > 0 ) {
		// Short polling takes over at once (its own status events follow);
		// the socket keeps trying in the background.
		parkRooms();
		scheduleReconnect();
	}
}

/**
 * Schedules a reconnect with exponential backoff.
 */
function scheduleReconnect(): void {
	if ( reconnectTimer || 0 === rooms.size ) {
		return;
	}
	const ceiling = Math.min(
		RECONNECT_MAX_MS,
		RECONNECT_BASE_MS * 2 ** reconnectAttempts
	);
	// Spread retries after a shared restart, without exceeding the cap.
	const delay = ceiling * ( 0.5 + Math.random() * 0.5 );
	reconnectAttempts++;
	reconnectTimer = setTimeout( () => {
		reconnectTimer = null;
		connect();
	}, delay );
}

export interface WebSocketRoomOptions {
	room: string;
	session: EngineSessionCodec;
	onStatusChange: ( status: ConnectionStatus ) => void;
}

export interface WebSocketManager {
	registerRoom: ( options: WebSocketRoomOptions ) => void;
	unregisterRoom: ( room: string ) => void;
}

/**
 * Registers a room: track it, forward its local updates to the socket, and
 * ensure the socket is open.
 *
 * @param {WebSocketRoomOptions} options Room options.
 */
function registerRoom( options: WebSocketRoomOptions ): void {
	const state: RoomState = {
		room: options.room,
		isPrimaryRoom: rooms.size === 0,
		session: options.session,
		cursor: 0,
		onStatusChange: options.onStatusChange,
		held: false,
		knownClients: new Set(),
		caretSentAt: 0,
		caretShared: false,
		caretTimer: null,
	};
	rooms.set( options.room, state );
	bindLocalUpdates( state );

	// The leave beacon and this post's session client id, so the server
	// can tell this tab's own awareness entry apart from a peer's when it
	// leaves (see the polling manager's twin).
	installSignalingLifecycle();
	if ( getPresenceRoom() === options.room ) {
		setSyncClientId( options.session.clientId );
	}

	// State accessors for the console inspector (duck-typed; inert unless
	// the inspector is enabled).
	registerDebugSession( options.room, options.session );

	if ( socket && WebSocket.OPEN === socket.readyState ) {
		// Socket already open: ask for this room now, with what its
		// session has waiting.
		sendFrame(
			new Map( [
				[
					options.room,
					options.session.takeUpdatesToSend( {
						maxBytes: Infinity,
					} ),
				],
			] )
		);
	} else if ( socket || connecting ) {
		// A connection attempt is under way; the room joins its outcome.
	} else if ( reconnectTimer ) {
		// The socket is down and a retry is pending: park with polling now.
		parkRooms();
	} else {
		connect();
	}
}

/**
 * Unregisters a room; closes the socket when the last room leaves.
 *
 * @param {string} room Room identifier.
 */
function unregisterRoom( room: string ): void {
	const state = rooms.get( room );
	if ( state ) {
		rooms.delete( room );
		clearCaretTimer( state );
		if ( state.held ) {
			// Polling owns the session: its teardown destroys it.
			pollingManager.unregisterRoom( room );
		} else {
			state.session.destroy();
		}
	}
	unregisterDebugSession( room );
	if ( 0 === rooms.size ) {
		if ( reconnectTimer ) {
			clearTimeout( reconnectTimer );
			reconnectTimer = null;
		}
		if ( awarenessTimer ) {
			clearInterval( awarenessTimer );
			awarenessTimer = null;
		}
		clearConnectAttemptTimer();
		socket?.close();
		socket = null;
	}
}

export const websocketManager: WebSocketManager = {
	registerRoom,
	unregisterRoom,
};

/**
 * Resets the module state. Test use only.
 */
export function resetWebSocketManagerForTesting(): void {
	rooms.forEach( clearCaretTimer );
	rooms.clear();
	hasCheckedConnectionLimit = false;
	daemonRelaysCarets = false;
	if ( reconnectTimer ) {
		clearTimeout( reconnectTimer );
		reconnectTimer = null;
	}
	if ( awarenessTimer ) {
		clearInterval( awarenessTimer );
		awarenessTimer = null;
	}
	socket = null;
	connecting = false;
	clearConnectAttemptTimer();
	reconnectAttempts = 0;
}
