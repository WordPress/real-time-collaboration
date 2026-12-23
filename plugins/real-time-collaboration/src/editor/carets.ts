/**
 * Internal dependencies
 */
import { CARET_FIELD } from '../awareness/channels/sync-channel';
import { getBlock, locateBlock } from '../engines/intent-log/document.js';
import type { EngineDocument } from '../engines/intent-log/engine-types';
import type { IntentLogSession } from '../engines/intent-log-session';
import {
	haveEndsMet,
	moveEnd,
	presenceCaret,
	placeInConfirmed,
	placeOnScreen,
	type AreaCaret,
	type CaretDirection,
	type CaretEnd,
	type CaretState,
	type FieldCaretOnScreen,
	type OverlayEnd,
	type TextPlace,
} from '../engines/intent-log-carets';
import { ENTITY_ID, textKindOf } from '../engines/intent-log-entity-text';
import type { LocalAreaCaret } from './areas/watch';
import type {
	EditorSelection,
	PostEditorPresenceObject,
	PresenceBlock,
	ResolvedCaret,
	SelectionEnd,
} from './gutenberg-contract';
import type { BlockCaretSource } from './block-caret';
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
 * A caret outside the blocks is in an "area" (src/editor/areas/). It goes
 * out the same way and takes the place of the caret in the blocks. The
 * overlay cannot draw it, so the plugin does.
 *
 * An area that edits one of the post's text fields (the title, the
 * excerpt, a text meta key) has a caret like one in a block: a place in a
 * text of the confirmed document, which every tab moves through the edits
 * made since. Any other area sends the offsets on this tab's screen, or
 * only its name.
 *
 * Nothing here is stored or sent to the server. See docs/protocol.md.
 */

/**
 * How long a selection change waits before it is worked out. A click
 * reports two changes in a row, and the first has no offset.
 */
const SETTLE_MS = 5;

/** What the overlay asks about: a selection `overlaySelection` made. */
interface OverlayQuestion {
	cursorPosition?: OverlayEnd;
	blockPosition?: OverlayEnd;
}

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
	on: ( name: 'change', listener: () => void ) => void;
	off: ( name: 'change', listener: () => void ) => void;
	/**
	 * The plugin's own member, not Gutenberg's: where a caret in one of
	 * the post's text fields is on this screen. The layer that draws the
	 * carets outside the blocks asks it (src/editor/areas/).
	 */
	placeFieldCaret?: ( caret: CaretState ) => FieldCaretOnScreen | null;
}

/**
 * Whether a presence object can show carets: it is the one Gutenberg
 * builds for a post, with a caret field and a way to ask where a
 * selection is. Another Gutenberg may lack them, and then the tab shows
 * no carets.
 *
 * @param awareness The presence object, if any.
 * @return Whether it has the members live carets use.
 */
export function canShowCarets(
	awareness: PostEditorPresenceObject | undefined
): awareness is CaretPresenceObject {
	return (
		!! awareness &&
		'function' === typeof awareness.setLocalStateField &&
		'function' === typeof awareness.convertSelectionStateToAbsolute &&
		'function' === typeof awareness.on &&
		'function' === typeof awareness.off &&
		!! awareness.equalityFieldChecks &&
		CARET_FIELD in awareness.equalityFieldChecks
	);
}

/** The part of the session this module reads and writes. */
export type CaretSession = Pick<
	IntentLogSession,
	'authorTabId' | 'getSeq' | 'getUnshown' | 'getUnansweredEdits' | 'setCaret'
>;

/** What live carets need for one record. */
export interface RecordCaretsOptions {
	session: CaretSession;

	/** The id table of the record. */
	ids: BlockIdentityTable;

	/** The record's presence object. */
	awareness: CaretPresenceObject;

	/** The document the editor shows, or null before the first one. */
	getShown: () => EngineDocument | null;

	/** Reads the letter the editor did not report (src/editor/block-caret.ts). */
	readBlockCaret?: BlockCaretSource[ 'read' ];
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

	/**
	 * The person went into an area outside the blocks, moved in it, or
	 * left it.
	 *
	 * @param area Where they are in it, or null when they are in none.
	 */
	areaChanged: ( area: LocalAreaCaret | null ) => void;

	/** The browser's own selection moved. */
	pageSelectionChanged: () => void;

	/** Rows were stored. The caret is measured again in the new document. */
	rowsStored: () => void;

	/** Stops the timer and the listener. */
	stop: () => void;
}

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
	const { session, ids, awareness, getShown, readBlockCaret } = options;
	let selection: EditorSelection | undefined;
	/**
	 * Where the person is outside the blocks. It goes before the selection:
	 * the block editor keeps that while the person is in the sidebar.
	 */
	let area: LocalAreaCaret | null = null;
	/** The selection the direction of a waiting change is read from. */
	let before: EditorSelection | undefined;
	let hasBefore = false;
	let direction: CaretDirection = 'f';
	let timer: ReturnType< typeof setTimeout > | null = null;
	/** Counts the times what the editor shows changed. */
	let shownCount = 0;
	let stopped = false;
	/** Whether the tab's own state holds the caret as it is now. */
	let ownStateIsCurrent = false;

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
	 * Answers the overlay's question: where is this end of a selection in
	 * this editor? Only the plugin writes the selections it asks about
	 * (`overlaySelection`), so their content needs no check.
	 *
	 * @param asked  One end: a text position or a whole block.
	 * @param blocks The post's blocks as the overlay sees them.
	 * @return The block, the field and the offset.
	 */
	const resolve = (
		asked: OverlayQuestion,
		blocks: PresenceBlock[] = []
	): ResolvedCaret => {
		const end = asked.cursorPosition ?? asked.blockPosition;

		if ( ! end ) {
			return NOWHERE;
		}

		if ( undefined === end.field || undefined === end.offset ) {
			return {
				...NOWHERE,
				localClientId: clientIdOf( end.syncId, blocks ),
			};
		}

		const place: TextPlace = {
			syncId: end.syncId,
			field: end.field,
			offset: end.offset,
		};

		// The tab's own caret is where the editor says it is.
		if ( end.onScreen ) {
			return resolvePlace( place, blocks );
		}

		return resolvePlace(
			placeOnScreen( place, walk(), end.rangeEnd ),
			blocks
		);
	};

	/** The rows between the confirmed document and this tab's screen. */
	const walk = () => ( {
		unshown: session.getUnshown(),
		unanswered: session.getUnansweredEdits(),
	} );

	/**
	 * One end of the editor's selection, as this tab shows it: a text
	 * position, or the whole block when the end is in no text the engine
	 * knows. A table keeps its cells in an attribute, so a caret in a cell
	 * shows as the selected table.
	 *
	 * @param end The end the editor reported.
	 * @return The end, or null when the table does not know the block.
	 */
	const readScreenEnd = (
		end: SelectionEnd | undefined
	): CaretEnd | null => {
		const syncId = end?.clientId && ids.getSyncId( end.clientId );

		if ( ! end || ! syncId ) {
			return null;
		}

		const doc = getShown();
		const block = doc && getBlock( doc, syncId );

		if (
			undefined === end.attributeKey ||
			undefined === end.offset ||
			( block && ! block.fields[ end.attributeKey ] )
		) {
			return { syncId };
		}

		return { syncId, field: end.attributeKey, offset: end.offset };
	};

	/**
	 * The one selected block, when the editor named no letter in it.
	 *
	 * @return The block's editor id, or null.
	 */
	const blockWithoutOffset = (): string | null => {
		const start = selection?.selectionStart;

		if (
			! start?.clientId ||
			undefined !== start.offset ||
			! isSameEnd( start, selection?.selectionEnd )
		) {
			return null;
		}

		return start.clientId;
	};

	/**
	 * The editor's selection, measured on this tab's screen.
	 *
	 * @return The selection, or null when nothing the table knows is
	 *         selected.
	 */
	const readScreen = (): CaretState | null => {
		const block = blockWithoutOffset();
		const caret = block && readBlockCaret?.( block );
		let from = selection?.selectionStart;
		let to = selection?.selectionEnd;

		if ( block && caret ) {
			from = { clientId: block, ...caret };
			to = from;
		}

		const start = readScreenEnd( from );
		const end = readScreenEnd( to );

		if ( ! start || ! end ) {
			return null;
		}

		const stamp = { seq: session.getSeq(), author: session.authorTabId };

		if ( start.syncId === end.syncId && start.offset === end.offset ) {
			return { ...stamp, start };
		}

		return { ...stamp, start, end, direction };
	};

	/**
	 * A selection on this tab's screen, measured in the confirmed document.
	 *
	 * @param caret The selection.
	 * @return The caret to send.
	 */
	const toConfirmed = ( caret: CaretState ): CaretState => {
		const rows = walk();
		const sent: CaretState = {
			...caret,
			start: moveEnd( caret.start, ( place ) =>
				placeInConfirmed( place, rows, undefined !== caret.end )
			),
		};

		if ( ! caret.end ) {
			return sent;
		}

		const end = moveEnd( caret.end, ( place ) =>
			placeInConfirmed( place, rows )
		);

		if ( haveEndsMet( sent.start, end ) ) {
			return { seq: caret.seq, author: caret.author, start: end };
		}

		return { ...sent, end };
	};

	/**
	 * The person's place in an area, as a place in one of the post's text
	 * fields on this tab's screen.
	 *
	 * @param place Where the person is.
	 * @return The selection, or null when the area edits no text field of
	 *         the document, or the person is in no text.
	 */
	const readFieldScreen = ( place: LocalAreaCaret ): CaretState | null => {
		const doc = getShown();
		const { field, start, end } = place;

		if (
			! doc ||
			undefined === field ||
			undefined === start ||
			! textKindOf( doc, field )
		) {
			return null;
		}

		const stamp = { seq: session.getSeq(), author: session.authorTabId };
		const at = ( offset: number ): CaretEnd => ( {
			syncId: ENTITY_ID,
			field,
			offset,
		} );

		if ( undefined === end || end === start ) {
			return { ...stamp, start: at( start ) };
		}

		return {
			...stamp,
			start: at( start ),
			end: at( end ),
			direction: place.direction ?? 'f',
		};
	};

	/**
	 * A place in an area as it travels when it is no place in a text
	 * field of the document: the area's name, and the offsets on this
	 * tab's screen when there are any.
	 *
	 * @param place Where the person is.
	 * @return The caret to send.
	 */
	const nameOnly = ( place: LocalAreaCaret ): AreaCaret => {
		const { field: _field, ...sent } = place;

		return sent;
	};

	/**
	 * Where someone's caret in one of the post's text fields is on this
	 * tab's screen.
	 *
	 * @param caret The caret, in the confirmed document.
	 * @return The offsets in the text this tab shows, or null when this
	 *         tab's document has no such field.
	 */
	const placeFieldCaret = (
		caret: CaretState
	): FieldCaretOnScreen | null => {
		const { start, end } = caret;
		const { field, offset } = start;
		const text =
			undefined === field
				? undefined
				: getShown()?.entity?.fields[ field ]?.text;

		if (
			undefined === field ||
			undefined === offset ||
			undefined === text
		) {
			return null;
		}

		const rows = walk();
		// A tab that is behind can hold a shorter text.
		const onScreen = ( place: CaretEnd, rangeEnd?: CaretEnd ): number =>
			Math.min(
				text.length,
				placeOnScreen(
					{ syncId: ENTITY_ID, field, offset: place.offset ?? 0 },
					rows,
					rangeEnd
				).offset
			);
		const first = onScreen( start, end );

		if ( ! end ) {
			return { field, start: first };
		}

		const last = onScreen( end );

		if ( last <= first ) {
			return { field, start: last };
		}

		return { field, start: first, end: last, direction: caret.direction };
	};

	const isAlone = (): boolean => awareness.getStates().size < 2;

	/** Works the caret out, hands it to the session, and keeps a copy. */
	const publish = (): void => {
		timer = null;

		if ( hasBefore ) {
			direction = directionOf( before, selection, direction );
		}

		before = undefined;
		hasBefore = false;

		// In an area, the caret in the blocks does not count: the block
		// editor keeps it while the person is in the sidebar.
		let screen: CaretState | null;
		let named: AreaCaret | null = null;

		if ( area ) {
			screen = readFieldScreen( area );

			// An area that is no text field of the post travels by name.
			if ( ! screen ) {
				named = nameOnly( area );
			}
		} else {
			screen = readScreen();
		}

		session.setCaret( named ?? ( screen && toConfirmed( screen ) ) );

		// Every change of the tab's own state makes Gutenberg draw the
		// whole editor frame again, which costs more than the key press
		// itself in a long post. Alone, there is no caret to draw.
		if ( isAlone() ) {
			ownStateIsCurrent = false;
			return;
		}

		ownStateIsCurrent = true;

		/*
		 * The tab's own state is what makes the overlay draw again. No
		 * other state changes when this tab types in front of someone
		 * else's caret, and that caret has to move on this screen. The
		 * count changes whenever what the editor shows did.
		 */
		awareness.setLocalStateField( CARET_FIELD, {
			...presenceCaret( named ?? screen, true ),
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
	awareness.equalityFieldChecks[ CARET_FIELD ] = ( a, b ) =>
		JSON.stringify( a ?? null ) === JSON.stringify( b ?? null );
	awareness.convertSelectionStateToAbsolute = resolve;
	awareness.placeFieldCaret = placeFieldCaret;

	/** Someone joined: the tab's own state is needed from now on. */
	const presenceChanged = (): void => {
		if ( ! ownStateIsCurrent && ! isAlone() ) {
			schedule();
		}
	};

	awareness.on( 'change', presenceChanged );

	return {
		selectionChanged: ( next, textChanged ) => {
			// The direction of a range is read across every change that
			// waits. A caret among them starts a new range, so the
			// direction is read from the last caret.
			if (
				! hasBefore ||
				isSameEnd( selection?.selectionStart, selection?.selectionEnd )
			) {
				before = selection;
				hasBefore = true;
			}

			selection = next;

			if ( textChanged ) {
				shownCount += 1;
			}

			schedule();
		},

		shownChanged: ( next ) => {
			selection = next;
			shownCount += 1;
			schedule();
		},

		areaChanged: ( next ) => {
			area = next;
			schedule();
		},

		pageSelectionChanged: () => {
			if ( blockWithoutOffset() ) {
				schedule();
			}
		},

		rowsStored: schedule,

		stop: () => {
			stopped = true;
			awareness.off( 'change', presenceChanged );

			if ( timer ) {
				clearTimeout( timer );
				timer = null;
			}
		},
	};
}
