/**
 * Draws other people's carets outside the post's blocks (see registry.ts).
 *
 * Gutenberg's overlay draws the carets in the blocks. It finds a place by
 * its block and covers the editor canvas only, so it can draw neither the
 * title nor the sidebar. This layer measures the area's own element and
 * draws into the document that holds it. The caret, the colored text and
 * the avatar look like Gutenberg's.
 */

/**
 * WordPress dependencies
 */
import {
	createPortal,
	useEffect,
	useLayoutEffect,
	useState,
} from '@wordpress/element';

/**
 * Internal dependencies
 */
import {
	identityFromState,
	type AwarenessHost,
	type AwarenessPeerState,
} from '../../awareness/channels/sync-channel';
import { getPeerColor } from '../../awareness/colors';
import type { PeerIdentity } from '../../awareness/types';
import {
	ensureCanvasStyles,
	getCanvasDocument,
} from '../../awareness/ui/canvas-styles';
import { Badge } from '../../awareness/ui/presence-badges';
import type { AreaCaret } from '../../engines/intent-log-carets';
import { hasEditableText, rangeOfText } from '../text-offset';
import { findAreaElement } from './registry';

/** A person in an area. */
interface AreaPeer {
	key: string;
	identity: PeerIdentity;
	color: string;
	caret: AreaCaret;
}

interface Box {
	left: number;
	top: number;
	width: number;
	height: number;
}

/** Where a person is drawn, in pixels from the corner of the layer. */
interface Drawing {
	/** The selected text, or none. */
	text: Box[];
	/** The caret. Null when the person is in no text. */
	caret: Omit< Box, 'width' > | null;
	/** The outline around the area, when there is no caret to draw. */
	outline: Box | null;
}

interface PlacedPeer extends AreaPeer {
	doc: Document;
	drawing: Drawing;
}

/**
 * The other people who are in an area.
 *
 * @param states Every presence state.
 * @return The people.
 */
function peersIn( states: AwarenessPeerState[] ): AreaPeer[] {
	const peers: AreaPeer[] = [];

	for ( const state of states ) {
		const caret = state.editorState?.area;

		if ( state.isMe || ! state.isConnected || ! caret ) {
			continue;
		}

		const identity = identityFromState( state );

		peers.push( {
			key: String( state.clientId ),
			identity,
			color: getPeerColor( identity.userId, state.clientId ),
			caret,
		} );
	}

	return peers;
}

/**
 * Where pixel 0,0 of something placed in a document's body is, seen from
 * the window.
 *
 * @param doc The document.
 * @return The corner.
 */
function cornerOf( doc: Document ): { left: number; top: number } {
	const view = doc.defaultView;

	if ( view && 'static' !== view.getComputedStyle( doc.body ).position ) {
		return doc.body.getBoundingClientRect();
	}

	return { left: -( view?.scrollX ?? 0 ), top: -( view?.scrollY ?? 0 ) };
}

/**
 * Measures where to draw a person.
 *
 * @param element The area's element.
 * @param caret   Where the person is in it.
 * @return What to draw.
 */
function measure( element: HTMLElement, caret: AreaCaret ): Drawing | null {
	const area = element.getBoundingClientRect();

	// The area is not on the screen, for example in a closed panel.
	if ( 0 === area.width && 0 === area.height ) {
		return null;
	}

	const corner = cornerOf( element.ownerDocument );
	const toBox = ( rect: DOMRect ): Box => ( {
		left: rect.left - corner.left,
		top: rect.top - corner.top,
		width: rect.width,
		height: rect.height,
	} );

	if ( undefined === caret.start || ! hasEditableText( element ) ) {
		return { text: [], caret: null, outline: toBox( area ) };
	}

	const { start, end = start, direction } = caret;
	const text = Array.from(
		rangeOfText( element, start, end ).getClientRects()
	)
		.filter( ( rect ) => rect.width > 0 )
		.map( toBox );
	const at = 'b' === direction ? start : end;
	let spot = rangeOfText( element, at, at ).getBoundingClientRect();

	// The browser does not measure a spot in an element with no text.
	if ( 0 === spot.height ) {
		const style =
			element.ownerDocument.defaultView?.getComputedStyle( element );
		const lineHeight = parseFloat( style?.lineHeight ?? '' );

		spot = new DOMRect(
			area.left,
			area.top,
			0,
			Number.isNaN( lineHeight ) ? area.height : lineHeight
		);
	}

	return { text, caret: toBox( spot ), outline: null };
}

/**
 * Measures everyone.
 *
 * @param peers The people.
 * @return The ones whose area is on this page.
 */
function place( peers: AreaPeer[] ): PlacedPeer[] {
	const placed: PlacedPeer[] = [];

	for ( const peer of peers ) {
		const element = findAreaElement( peer.caret.area );
		const drawing = element && measure( element, peer.caret );

		if ( element && drawing ) {
			placed.push( { ...peer, doc: element.ownerDocument, drawing } );
		}
	}

	return placed;
}

/**
 * Whether two lists would be drawn the same.
 *
 * @param a A list.
 * @param b Another list.
 * @return Whether they would.
 */
function isSameDrawing( a: PlacedPeer[], b: PlacedPeer[] ): boolean {
	const withoutDoc = ( list: PlacedPeer[] ) =>
		JSON.stringify( list.map( ( peer ) => ( { ...peer, doc: null } ) ) );

	return (
		a.length === b.length &&
		a.every( ( peer, index ) => peer.doc === b[ index ].doc ) &&
		withoutDoc( a ) === withoutDoc( b )
	);
}

/**
 * Calls back, at most once per frame, when anything on the page may have
 * moved an area or changed its text.
 *
 * @param docs    The documents to watch.
 * @param changed The callback.
 * @return Stops it.
 */
function watchLayout( docs: Document[], changed: () => void ): () => void {
	let frame: number | null = null;
	const schedule = () => {
		frame ??= requestAnimationFrame( () => {
			frame = null;
			changed();
		} );
	};
	const mutations = new MutationObserver( schedule );
	const sizes = new ResizeObserver( schedule );

	for ( const doc of docs ) {
		mutations.observe( doc.body, {
			subtree: true,
			childList: true,
			characterData: true,
		} );
		sizes.observe( doc.body );
		// A scroll inside a panel does not bubble.
		doc.addEventListener( 'scroll', schedule, true );
	}

	return () => {
		mutations.disconnect();
		sizes.disconnect();
		docs.forEach( ( doc ) =>
			doc.removeEventListener( 'scroll', schedule, true )
		);

		if ( null !== frame ) {
			cancelAnimationFrame( frame );
		}
	};
}

function PeerInArea( { identity, color, drawing }: PlacedPeer ) {
	const { text, caret, outline } = drawing;
	const anchor = caret ?? outline;

	return (
		<>
			{ text.map( ( box, index ) => (
				<div
					key={ index }
					className="wp-rtc-area-text"
					style={ { ...box, backgroundColor: color } }
				/>
			) ) }
			{ outline && (
				<div
					className="wp-rtc-area-outline"
					style={ { ...outline, outlineColor: color } }
				/>
			) }
			{ caret && (
				<div
					className="wp-rtc-area-caret"
					style={ {
						left: caret.left,
						top: caret.top,
						height: caret.height,
						backgroundColor: color,
					} }
				/>
			) }
			{ anchor && (
				<div
					className="wp-rtc-area-badge"
					style={ { left: anchor.left, top: anchor.top } }
				>
					<div className="wp-rtc-avatar-group">
						<Badge peer={ { identity, color } } />
					</div>
				</div>
			) }
		</>
	);
}

/**
 * The carets of everyone who is in an area.
 *
 * @param props           The props.
 * @param props.awareness The post's presence object.
 */
export function AreaCarets( { awareness }: { awareness: AwarenessHost } ) {
	const [ peers, setPeers ] = useState< AreaPeer[] >( [] );
	const [ placed, setPlaced ] = useState< PlacedPeer[] >( [] );
	// Looked up on every render: the editor can replace the canvas.
	const canvas = getCanvasDocument();

	useEffect( () => {
		awareness.setUp?.();

		return awareness.onStateChange?.( ( states ) => {
			const next = peersIn( states );

			// This runs for every key this tab's person presses.
			setPeers( ( current ) =>
				JSON.stringify( current ) === JSON.stringify( next )
					? current
					: next
			);
		} );
	}, [ awareness ] );

	useLayoutEffect( () => {
		const update = () =>
			setPlaced( ( current ) => {
				const next = place( peers );

				if ( isSameDrawing( current, next ) ) {
					return current;
				}

				return next;
			} );

		update();

		// Nobody is in an area: nothing to keep in place.
		if ( 0 === peers.length ) {
			return;
		}

		return watchLayout( [ ...new Set( [ document, canvas ] ) ], update );
	}, [ peers, canvas ] );

	const docs = [ ...new Set( placed.map( ( peer ) => peer.doc ) ) ];

	docs.forEach( ensureCanvasStyles );

	return (
		<>
			{ docs.map( ( doc, index ) =>
				createPortal(
					<div
						className="wp-rtc-area-layer"
						contentEditable={ false }
					>
						{ placed
							.filter( ( peer ) => peer.doc === doc )
							.map( ( peer ) => (
								<PeerInArea { ...peer } key={ peer.key } />
							) ) }
					</div>,
					doc.body,
					String( index )
				)
			) }
		</>
	);
}
