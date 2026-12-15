/**
 * Internal dependencies
 */
import { getBlock, locateBlock } from '../engines/intent-log/document.js';
import type {
	EngineDocument,
	IntentEnvelope,
} from '../engines/intent-log/engine-types';
import {
	placeInConfirmed,
	placeOnScreen,
	readCaretPosition,
	type CaretBlockPosition,
	type CaretDirection,
	type CaretEndpoint,
	type CaretPosition,
	type CaretSelection,
	type CaretState,
	type SeqRow,
	type TextPlace,
} from '../engines/intent-log-carets';
import type {
	EditorSelection,
	PostEditorPresenceObject,
	PresenceBlock,
	ResolvedCaret,
	SelectionEnd,
} from './gutenberg-contract';
import type { BlockIdentityTable } from './identity';

/*
 * Live carets for one record: this tab's caret out, everyone's carets in.
 *
 * Out: the provider reports every selection the editor hands it. This
 * module turns it into a place in the confirmed document, gives it to the
 * session (which a transport sends from), and keeps a copy in the tab's
 * own presence state.
 *
 * In: Gutenberg's overlay draws every person's caret from the
 * `editorState` field of their presence state, and asks the presence
 * object where a selection is. This module answers that question from the
 * engine's document. The session puts the other tabs' carets into the
 * presence states.
 *
 * Nothing here is stored or sent to the server. See docs/protocol.md.
 */

/**
 * How long a selection change waits before it is worked out. A click
 * reports two changes in a row, and the first has no offset.
 */
const SETTLE_MS = 5;

/** The answer that draws nothing. */
const NOWHERE: ResolvedCaret = {
	richTextOffset: null,
	localClientId: null,
	attributeKey: null,
};

/** A presence object that has what live carets need. */
export interface CaretPresenceObject extends PostEditorPresenceObject {
	equalityFieldChecks: Record<
		string,
		( a?: unknown, b?: unknown ) => boolean
	>;
	convertSelectionStateToAbsolute: (
		selection: object,
		blocks: PresenceBlock[]
	) => ResolvedCaret;
}

/**
 * Whether a presence object can show carets: it is the one Gutenberg
 * builds for a post, with a caret field and a way to ask where a
 * selection is. Another Gutenberg may lack them, and then the tab shows
 * no carets.
 *
 * @param awareness The presence object, if any.
 * @return Whether it has the three members live carets use.
 */
export function canShowCarets(
	awareness: PostEditorPresenceObject | undefined
): awareness is CaretPresenceObject {
	return (
		!! awareness &&
		'function' === typeof awareness.setLocalStateField &&
		'function' === typeof awareness.convertSelectionStateToAbsolute &&
		!! awareness.equalityFieldChecks &&
		'editorState' in awareness.equalityFieldChecks
	);
}

/** The part of the session this module reads and writes. */
export interface CaretSession {
	authorTabId: string;
	getSeq: () => number;
	getRetainedFloor: () => number;
	getLogSince: ( seq: number ) => SeqRow[];
	getUnshown: () => IntentEnvelope[];
	getUnansweredEdits: () => IntentEnvelope[];
	setCaret: ( state: CaretState | null ) => void;
}

/** What live carets need for one record. */
export interface RecordCaretsOptions {
	session: CaretSession;

	/** The id table of the record. */
	ids: BlockIdentityTable;

	/** The record's presence object. */
	awareness: CaretPresenceObject;

	/** The document the editor shows, or null before the first one. */
	getShown: () => EngineDocument | null;
}

/** Live carets for one record. */
export interface RecordCarets {
	/**
	 * The person changed the selection, or made an edit.
	 *
	 * @param selection   The editor's selection after it.
	 * @param textChanged Whether the edit changed what the editor shows.
	 */
	selectionChanged: (
		selection: EditorSelection | undefined,
		textChanged: boolean
	) => void;

	/**
	 * The editor was brought to a newer document, which can move the
	 * selection and every caret drawn in it.
	 *
	 * @param selection The editor's selection after it.
	 */
	shownChanged: ( selection: EditorSelection | undefined ) => void;

	/** Rows were stored. The caret is measured again in the new document. */
	rowsStored: () => void;

	/** Stops the timers. */
	stop: () => void;
}

/**
 * A text position in the tab's own presence state: the position as it
 * travels, and the place on this tab's screen it was worked out from.
 * The tab's own caret is drawn from the screen place.
 */
interface OwnPosition extends CaretPosition {
	screen: TextPlace;
}

/** One end of the selection, as it travels and as this tab keeps it. */
interface BuiltEnd {
	sent: CaretEndpoint;
	own: CaretEndpoint;
}

/** A selection, as it travels and as this tab keeps it. */
interface BuiltSelection {
	sent: CaretSelection;
	own: CaretSelection;
}

const NOTHING_SELECTED: BuiltSelection = {
	sent: { type: 'none' },
	own: { type: 'none' },
};

/**
 * Whether two selection ends name the same place.
 *
 * @param a An end.
 * @param b Another end.
 * @return Whether they are the same.
 */
function isSameEnd(
	a: SelectionEnd | undefined,
	b: SelectionEnd | undefined
): boolean {
	return (
		a?.clientId === b?.clientId &&
		a?.attributeKey === b?.attributeKey &&
		a?.offset === b?.offset
	);
}

/**
 * Which end of a range holds the caret, from how the range changed. A
 * range whose first end moved while its last end stayed was stretched
 * backward. This is the rule Gutenberg's `detectSelectionDirection` uses.
 *
 * @param before   The selection before the change.
 * @param after    The selection after it.
 * @param fallback The direction to keep when neither end moved.
 * @return The direction.
 */
function directionOf(
	before: EditorSelection | undefined,
	after: EditorSelection | undefined,
	fallback: CaretDirection
): CaretDirection {
	const startMoved = ! isSameEnd(
		before?.selectionStart,
		after?.selectionStart
	);
	const endMoved = ! isSameEnd( before?.selectionEnd, after?.selectionEnd );

	if ( ! startMoved && ! endMoved ) {
		return fallback;
	}

	if ( startMoved && ! endMoved ) {
		return 'b';
	}

	return 'f';
}

/**
 * Whether a presence block list holds an editor id.
 *
 * @param blocks   The blocks.
 * @param clientId The editor id.
 * @return Whether a block in the tree has it.
 */
function holdsBlock( blocks: PresenceBlock[], clientId: string ): boolean {
	return blocks.some(
		( block ) =>
			block.clientId === clientId ||
			holdsBlock( block.innerBlocks, clientId )
	);
}

/**
 * Where a block sits in a document: the index at each level, from the
 * top.
 *
 * @param doc    The document.
 * @param syncId The block.
 * @return The indexes, or null when the document does not hold the block.
 */
function pathOf( doc: EngineDocument, syncId: string ): number[] | null {
	const path: number[] = [];
	let current: string | null = syncId;

	while ( null !== current ) {
		const location = locateBlock( doc, current );

		if ( ! location ) {
			return null;
		}

		path.unshift( location.index );
		current = location.parentId;
	}

	return path;
}

/**
 * The editor id of the block at a path.
 *
 * @param blocks The blocks.
 * @param path   The index at each level, from the top.
 * @return The id, or null when the path leads nowhere.
 */
function clientIdAt( blocks: PresenceBlock[], path: number[] ): string | null {
	let level = blocks;
	let found: PresenceBlock | undefined;

	for ( const index of path ) {
		found = level[ index ];

		if ( ! found ) {
			return null;
		}

		level = found.innerBlocks;
	}

	return found?.clientId ?? null;
}

/**
 * Whether a value is an object with named members.
 *
 * @param value Any value.
 * @return Whether it is one.
 */
function isRecord( value: unknown ): value is Record< string, unknown > {
	return !! value && 'object' === typeof value && ! Array.isArray( value );
}

/**
 * Reads the screen place this tab put into one of its own positions.
 *
 * @param position A position from a presence state.
 * @return The place, or null for another tab's position.
 */
function readScreenPlace(
	position: Record< string, unknown >
): TextPlace | null {
	const { screen } = position;

	if (
		! isRecord( screen ) ||
		'string' !== typeof screen.syncId ||
		'string' !== typeof screen.field ||
		'number' !== typeof screen.offset
	) {
		return null;
	}

	return {
		syncId: screen.syncId,
		field: screen.field,
		offset: screen.offset,
	};
}

/**
 * Starts live carets for one record.
 *
 * It makes the three changes to the presence object that the contract
 * file lists (src/editor/gutenberg-contract.ts): this tab's own
 * `editorState`, the check that compares two of them, and the answer to
 * "where is this selection".
 *
 * @param options The session, the id table and the presence object.
 * @return The carets.
 */
export function createRecordCarets(
	options: RecordCaretsOptions
): RecordCarets {
	const { session, ids, awareness, getShown } = options;
	let selection: EditorSelection | undefined;
	/** The selection before the changes that wait to be worked out. */
	let before: EditorSelection | undefined;
	let hasBefore = false;
	let direction: CaretDirection = 'f';
	let timer: ReturnType< typeof setTimeout > | null = null;
	/** Counts the times what the editor shows changed. */
	let shownCount = 0;
	let redraw = false;
	let stopped = false;

	/**
	 * The editor id of a document block. The id table knows it, unless
	 * the editor shows the post inside its template: the blocks on screen
	 * then have other ids, and the block is found by where it sits, as
	 * Gutenberg does it.
	 *
	 * @param syncId The document block.
	 * @param blocks The post's blocks as the overlay sees them.
	 * @return The editor id, or null when the editor does not hold the block.
	 */
	const clientIdOf = (
		syncId: string,
		blocks: PresenceBlock[]
	): string | null => {
		const known = ids.getClientId( syncId );

		if (
			undefined !== known &&
			( 0 === blocks.length || holdsBlock( blocks, known ) )
		) {
			return known;
		}

		const doc = getShown();
		const path = doc ? pathOf( doc, syncId ) : null;
		let atPath: string | null = null;

		if ( path ) {
			atPath = clientIdAt( blocks, path );
		}

		return atPath ?? known ?? null;
	};

	/**
	 * Where a place of the shown document is in the editor.
	 *
	 * @param place  The place.
	 * @param blocks The post's blocks as the overlay sees them.
	 * @return The answer for the overlay.
	 */
	const resolvePlace = (
		place: TextPlace,
		blocks: PresenceBlock[]
	): ResolvedCaret => {
		const doc = getShown();
		const text = doc
			? getBlock( doc, place.syncId )?.fields[ place.field ]?.text
			: undefined;
		const localClientId = clientIdOf( place.syncId, blocks );

		// The editor does not hold the block, or the block has no such
		// text.
		if ( undefined === text || null === localClientId ) {
			return NOWHERE;
		}

		return {
			localClientId,
			// A tab that is behind can hold a shorter text.
			richTextOffset: Math.min( place.offset, text.length ),
			attributeKey: place.field,
		};
	};

	/**
	 * Answers the overlay's question: where is this selection in this
	 * editor? Never throws: a caret that cannot be placed is not drawn.
	 *
	 * @param asked  A whole-block selection, or one text position as a
	 *               `cursor` selection.
	 * @param blocks The post's blocks as the overlay sees them.
	 * @return The block, the field and the offset.
	 */
	const resolve = (
		asked: object,
		blocks: PresenceBlock[] = []
	): ResolvedCaret => {
		try {
			const asRecord: Record< string, unknown > = { ...asked };

			if ( 'whole-block' === asRecord.type ) {
				const block = asRecord.blockPosition;

				if ( ! isRecord( block ) || 'string' !== typeof block.syncId ) {
					return NOWHERE;
				}

				return {
					richTextOffset: null,
					localClientId: clientIdOf( block.syncId, blocks ),
					attributeKey: null,
				};
			}

			// The overlay asks about a range by its first end.
			const askedPosition =
				asRecord.cursorPosition ?? asRecord.cursorStartPosition;

			if ( ! isRecord( askedPosition ) ) {
				return NOWHERE;
			}

			// The tab's own caret is where the editor says it is.
			const screen = readScreenPlace( askedPosition );

			if ( screen ) {
				return resolvePlace( screen, blocks );
			}

			const position = readCaretPosition( askedPosition );

			if ( ! position ) {
				return NOWHERE;
			}

			return resolvePlace(
				placeOnScreen( position, {
					seq: session.getSeq(),
					floor: session.getRetainedFloor(),
					logSince: session.getLogSince,
					unanswered: session.getUnansweredEdits(),
					unshown: session.getUnshown(),
				} ),
				blocks
			);
		} catch {
			return NOWHERE;
		}
	};

	/**
	 * One text end of the selection, measured in the confirmed document.
	 *
	 * @param end        The end the editor reported.
	 * @param rangeStart Whether it is the first end of a range.
	 * @return The end, or null when it is not in a text the table knows.
	 */
	const buildTextEnd = (
		end: SelectionEnd,
		rangeStart: boolean
	): { sent: CaretPosition; own: OwnPosition } | null => {
		if (
			undefined === end.clientId ||
			undefined === end.attributeKey ||
			'number' !== typeof end.offset
		) {
			return null;
		}

		const syncId = ids.getSyncId( end.clientId );

		if ( undefined === syncId ) {
			return null;
		}

		const screen: TextPlace = {
			syncId,
			field: end.attributeKey,
			offset: end.offset,
		};
		const confirmed = placeInConfirmed(
			screen,
			{
				unshown: session.getUnshown(),
				unanswered: session.getUnansweredEdits(),
			},
			rangeStart
		);
		const sent: CaretPosition = {
			syncId: confirmed.syncId,
			attributeKey: confirmed.field,
			offset: confirmed.offset,
			seq: session.getSeq(),
			author: session.authorTabId,
		};

		if ( rangeStart ) {
			sent.rangeStart = true;
		}

		return { sent, own: { ...sent, screen } };
	};

	/**
	 * A whole block.
	 *
	 * @param end The end the editor reported.
	 * @return The block, or null when the table does not know it.
	 */
	const buildBlock = ( end: SelectionEnd ): CaretBlockPosition | null => {
		const syncId =
			undefined === end.clientId
				? undefined
				: ids.getSyncId( end.clientId );

		if ( undefined === syncId ) {
			return null;
		}

		return { syncId };
	};

	/**
	 * One end of a range across blocks: a text position when the end is
	 * in a text, and the whole block otherwise.
	 *
	 * @param end        The end the editor reported.
	 * @param rangeStart Whether it is the first end.
	 * @return The end, or null when the table does not know the block.
	 */
	const buildEnd = (
		end: SelectionEnd,
		rangeStart: boolean
	): BuiltEnd | null => {
		const text = buildTextEnd( end, rangeStart );

		if ( text ) {
			return {
				sent: { type: 'cursor', cursorPosition: text.sent },
				own: { type: 'cursor', cursorPosition: text.own },
			};
		}

		const blockPosition = buildBlock( end );

		if ( ! blockPosition ) {
			return null;
		}

		const endpoint: CaretEndpoint = { type: 'whole-block', blockPosition };

		return { sent: endpoint, own: endpoint };
	};

	/**
	 * The editor's selection as one of the five kinds Gutenberg has:
	 * nothing, a caret, a range in one block, a range across blocks, a
	 * whole block.
	 *
	 * @return The selection as it travels, and as this tab keeps it.
	 */
	const build = (): BuiltSelection => {
		const start = selection?.selectionStart;
		const end = selection?.selectionEnd;

		if ( undefined === start?.clientId || undefined === end?.clientId ) {
			return NOTHING_SELECTED;
		}

		const inOneBlock = start.clientId === end.clientId;

		// A selection with no offset is a whole block.
		if (
			inOneBlock &&
			undefined === start.offset &&
			undefined === end.offset
		) {
			const blockPosition = buildBlock( start );

			if ( ! blockPosition ) {
				return NOTHING_SELECTED;
			}

			const whole: CaretSelection = {
				type: 'whole-block',
				blockPosition,
			};

			return { sent: whole, own: whole };
		}

		if ( inOneBlock && start.offset === end.offset ) {
			const caret = buildTextEnd( start, false );

			if ( ! caret ) {
				return NOTHING_SELECTED;
			}

			return {
				sent: { type: 'cursor', cursorPosition: caret.sent },
				own: { type: 'cursor', cursorPosition: caret.own },
			};
		}

		if ( inOneBlock ) {
			const first = buildTextEnd( start, true );
			const last = buildTextEnd( end, false );

			if ( ! first || ! last ) {
				return NOTHING_SELECTED;
			}

			return {
				sent: {
					type: 'selection-in-one-block',
					cursorStartPosition: first.sent,
					cursorEndPosition: last.sent,
					selectionDirection: direction,
				},
				own: {
					type: 'selection-in-one-block',
					cursorStartPosition: first.own,
					cursorEndPosition: last.own,
					selectionDirection: direction,
				},
			};
		}

		const first = buildEnd( start, true );
		const last = buildEnd( end, false );

		if ( ! first || ! last ) {
			return NOTHING_SELECTED;
		}

		return {
			sent: {
				type: 'selection-in-multiple-blocks',
				startEndpoint: first.sent,
				endEndpoint: last.sent,
				selectionDirection: direction,
			},
			own: {
				type: 'selection-in-multiple-blocks',
				startEndpoint: first.own,
				endEndpoint: last.own,
				selectionDirection: direction,
			},
		};
	};

	/** Works the caret out, hands it to the session, and keeps a copy. */
	const publish = (): void => {
		timer = null;

		if ( stopped ) {
			return;
		}

		if ( hasBefore ) {
			direction = directionOf( before, selection, direction );
		}

		before = undefined;
		hasBefore = false;

		const built = build();

		session.setCaret( { selection: built.sent } );

		if ( redraw ) {
			redraw = false;
			shownCount += 1;
		}

		/*
		 * The tab's own state is what makes the overlay draw again. No
		 * other state changes when this tab types in front of someone
		 * else's caret, and that caret has to move on this screen. The
		 * count changes whenever what the editor shows did.
		 */
		awareness.setLocalStateField( 'editorState', {
			selection: built.own,
			shown: shownCount,
		} );
	};

	const schedule = (): void => {
		if ( stopped || timer ) {
			return;
		}

		timer = setTimeout( publish, SETTLE_MS );
	};

	// Gutenberg's own check compares Yjs positions, which these states do
	// not have. Every member of a state is plain data.
	awareness.equalityFieldChecks.editorState = ( a, b ) =>
		JSON.stringify( a ?? null ) === JSON.stringify( b ?? null );
	awareness.convertSelectionStateToAbsolute = resolve;

	return {
		selectionChanged: ( next, textChanged ) => {
			// The direction of a range is read across every change that
			// waits, from the selection before the first of them.
			if ( ! hasBefore ) {
				before = selection;
				hasBefore = true;
			}

			selection = next;
			redraw = redraw || textChanged;
			schedule();
		},

		shownChanged: ( next ) => {
			selection = next;
			redraw = true;
			schedule();
		},

		rowsStored: schedule,

		stop: () => {
			stopped = true;

			if ( timer ) {
				clearTimeout( timer );
				timer = null;
			}
		},
	};
}
