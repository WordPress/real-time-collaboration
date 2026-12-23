/**
 * Internal dependencies
 */
import type { EngineSessionCodec, EngineUpdate } from '../registry/types';

/**
 * What a session wants the transport to do after the server restarted the
 * room underneath it (the room's generation changed):
 *
 * - `rebootstrap`: the session dropped its room-bound state and is ready to
 *   receive the new room from cursor 0. The transport resets its cursor
 *   and fetches again at once.
 * - `disconnect`: the session cannot safely rejoin (its local state would
 *   collide with the new room). The transport unregisters the room with a
 *   disconnected status; the editor keeps its local edits as ordinary
 *   unsaved changes.
 */
export type RoomRestartDecision = 'rebootstrap' | 'disconnect';

/**
 * Plugin-side additions to the framework's `EngineSessionCodec`. The
 * framework interface is vendored and human-owned, so every plugin-specific
 * capability lives here as an OPTIONAL member the transports feature-detect.
 */
export interface TransportSessionExtensions {
	/**
	 * Called when the transport gives a room up while the session still
	 * holds updates it could not send.
	 */
	onUpdatesDiscarded?: () => void;

	/**
	 * The server restarted this room: its generation token changed, so every
	 * row and cursor this session knew is gone and a fresh genesis (built
	 * from the saved post) took its place. Receives the rows the response
	 * carried for the NEW room (usually starting with its genesis snapshot)
	 * so the session can decide without another round trip. Sessions that
	 * omit this are re-bootstrapped blindly.
	 */
	onRoomRestart?: ( updates: EngineUpdate[] ) => RoomRestartDecision;

	/*
	 * Carets: where this person is in the text. A caret is never stored.
	 * A transport that can carry one hands it straight to the other tabs
	 * of the room, and never reads it. A session without the three
	 * members below has no carets.
	 */

	/** This tab's caret as it is now, or null when it has none to share. */
	getCaretToSend?: () => object | null;

	/**
	 * Subscribes to "the caret changed and should be sent", replacing any
	 * earlier listener. Null detaches.
	 */
	onCaretWaiting?: ( listener: ( () => void ) | null ) => void;

	/**
	 * Hands over another tab's caret. Null removes that tab's caret. The
	 * session checks the content itself.
	 */
	receiveCaret?: ( clientId: number, state: object | null ) => void;
}

export type TransportSessionCodec = EngineSessionCodec &
	TransportSessionExtensions;
