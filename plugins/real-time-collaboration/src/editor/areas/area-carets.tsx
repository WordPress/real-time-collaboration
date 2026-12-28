/**
 * Draws the other people who are outside the post's blocks (see
 * registry.ts).
 *
 * Gutenberg's overlay draws the carets in the blocks. It finds a place by
 * its block and covers the editor canvas only, so it can draw neither the
 * title nor the sidebar. This layer measures the area's own element and
 * draws into the document that holds it.
 *
 * In rich text, as the title is, a person is drawn as a caret, with the
 * text they selected and their avatar above it, the way Gutenberg draws
 * them in a block. On any other element, a field of the sidebar for
 * example, a person is drawn as an avatar in front of the element's
 * label, next to the avatars of everyone else who is in it.
 */

/**
 * WordPress dependencies
 */
import {
	createPortal,
	useCallback,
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
import type { AreaCaret, CaretState } from '../../engines/intent-log-carets';
import {
	hasEditableText,
	isTextControl,
	rangeOfText,
	textElementOf,
} from '../text-offset';
import { findAreaElement, findFieldElement } from './registry';

/** Someone to draw. */
interface Person {
	key: string;
	identity: PeerIdentity;
	color: string;
}

/**
 * A person outside the blocks: in an area, or in one of the post's text
 * fields.
 */
interface AreaPeer extends Person {
	/** Where they are in an area, as their own screen shows it. */
	caret?: AreaCaret;
	/** Where they are in a text field, in the confirmed document. */
	field?: CaretState;
}

/** A place in the text of an element, or the element as a whole. */
interface PlaceInElement {
	start?: number;
	end?: number;
	direction?: 'f' | 'b';
}

interface Box {
	left: number;
	top: number;
	width: number;
	height: number;
}

/** A person's caret, in pixels from the corner of the layer. */
interface DrawnCaret extends Person {
	doc: Document;
	/** The selected text, or none. */
	text: Box[];
	caret: Omit< Box, 'width' >;
}

/** Where the avatars of the people on an element go. */
interface AvatarSpot {
	left: number;
	top: number;
	/**
	 * `label`: in front of the element's label, where its text starts.
	 * `corner`: on the top corner of the element at the end of a line,
	 * half over its edge.
	 * `inside`: in that corner of the element.
	 */
	kind: 'label' | 'corner' | 'inside';
	/** Whether the text runs to the left, so it starts on the right. */
	isRtl: boolean;
	/** How far in front of the page the avatars are drawn. */
	zIndex: number;
}

/** The avatars of everyone who is on one element. */
interface DrawnAvatars extends AvatarSpot {
	doc: Document;
	element: HTMLElement;
	people: Person[];
}

/** An element at most this high is one line of text, as a label is. */
const LINE_HEIGHT_LIMIT = 28;

/** How far in front of the page the layer draws. */
const LAYER_Z_INDEX = 20000;

/** Everything this page draws. */
interface Drawn {
	carets: DrawnCaret[];
	avatars: DrawnAvatars[];
}

const NOTHING: Drawn = { carets: [], avatars: [] };

/**
 * The other people who are in an area.
 *
 * @param states Every presence state.
 * @return The people.
 */
function peersIn( states: AwarenessPeerState[] ): AreaPeer[] {
	const peers: AreaPeer[] = [];

	for ( const state of states ) {
		const { area: caret, field } = state.editorState ?? {};

		if ( state.isMe || ! state.isConnected || ( ! caret && ! field ) ) {
			continue;
		}

		const identity = identityFromState( state );

		peers.push( {
			key: String( state.clientId ),
			identity,
			color: getPeerColor( identity.userId, state.clientId ),
			caret,
			field,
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
 * Whether an element is on the screen. One in a closed panel is not.
 *
 * @param element The element.
 * @return Whether it is.
 */
function isOnScreen( element: HTMLElement ): boolean {
	const { width, height } = element.getBoundingClientRect();

	return width > 0 || height > 0;
}

/**
 * Measures a person's caret in an element of rich text.
 *
 * @param element The area's element.
 * @param where   Where the person is in it.
 * @return The caret, or null when the person is in no text or the text is
 *         in a plain text field, where no letter can be measured.
 */
function measureCaret(
	element: HTMLElement,
	where: PlaceInElement
): Pick< DrawnCaret, 'text' | 'caret' > | null {
	const textElement = textElementOf( element );

	if (
		undefined === where.start ||
		! textElement ||
		! hasEditableText( textElement )
	) {
		return null;
	}

	const corner = cornerOf( element.ownerDocument );
	const toBox = ( rect: DOMRect ): Box => ( {
		left: rect.left - corner.left,
		top: rect.top - corner.top,
		width: rect.width,
		height: rect.height,
	} );
	const { start, end = start, direction } = where;
	const text = Array.from(
		rangeOfText( textElement, start, end ).getClientRects()
	)
		.filter( ( rect ) => rect.width > 0 )
		.map( toBox );
	let at = end;

	if ( 'b' === direction ) {
		at = start;
	}

	let spot = rangeOfText( textElement, at, at ).getBoundingClientRect();

	// The browser does not measure a spot in an element with no text.
	if ( 0 === spot.height ) {
		const style =
			element.ownerDocument.defaultView?.getComputedStyle( textElement );
		const box = textElement.getBoundingClientRect();
		let height = parseFloat( style?.lineHeight ?? '' );

		// A line height of `normal` is no number.
		if ( Number.isNaN( height ) ) {
			height = box.height;
		}

		spot = new DOMRect( box.left, box.top, 0, height );
	}

	return { text, caret: toBox( spot ) };
}

/** The class of the element this layer draws into. */
const LAYER_CLASS = 'wp-rtc-area-layer';

/**
 * How far in front of the page an element is drawn: the highest z-index
 * of the boxes around it. An element in a popover is far in front.
 *
 * @param element The element.
 * @return The z-index, or 0.
 */
function depthOf( element: HTMLElement ): number {
	const view = element.ownerDocument.defaultView;
	let depth = 0;
	let box = element.parentElement;

	while ( box && view ) {
		const zIndex = parseInt( view.getComputedStyle( box ).zIndex, 10 );

		// `auto` is no number.
		if ( zIndex > depth ) {
			depth = zIndex;
		}

		box = box.parentElement;
	}

	return depth;
}

/** A background color that lets what is behind it show. */
const SEE_THROUGH_COLOR = /^(transparent|rgba\(.*,\s*0\))$/;

/**
 * Whether an element does not show at a spot of its own: it is scrolled
 * out of its panel there, or under the panel's header, or a popover is in
 * front of it.
 *
 * @param element The element.
 * @param left    A spot in the element, as the window sees it.
 * @param top     The same spot.
 * @return Whether it is hidden there.
 */
function isCovered( element: HTMLElement, left: number, top: number ): boolean {
	const doc = element.ownerDocument;

	// Everything at the spot, what is in front first.
	for ( const drawn of doc.elementsFromPoint( left, top ) ) {
		// What this layer draws does not count.
		if ( drawn.closest( `.${ LAYER_CLASS }` ) ) {
			continue;
		}

		if ( element.contains( drawn ) ) {
			return false;
		}

		const style = doc.defaultView?.getComputedStyle( drawn );

		// Something that can be seen through hides nothing: the button of
		// a row in the settings panel lies over the whole row.
		if (
			! style ||
			'none' !== style.backgroundImage ||
			! SEE_THROUGH_COLOR.test( style.backgroundColor )
		) {
			return true;
		}
	}

	// The element is not at the spot at all.
	return true;
}

/** How far inside an element's edge the element is looked for. */
const EDGE_INSET = 3;

/**
 * The label that tells a person which field an element is.
 *
 * @param element The element.
 * @return The label, or null when the element has none that shows.
 */
function labelOf( element: HTMLElement ): HTMLElement | null {
	if ( ! isTextControl( element ) ) {
		// A line of text is its own label, as the name of a field in a
		// row of the settings panel is.
		if ( element.getBoundingClientRect().height <= LINE_HEIGHT_LIMIT ) {
			return element;
		}
	}

	const labels: HTMLElement[] = [];
	const field = textElementOf( element );

	if ( field && isTextControl( field ) ) {
		labels.push( ...( field.labels ?? [] ) );
	}

	if ( ! isTextControl( element ) ) {
		// A box around a field of another kind.
		labels.push( ...element.querySelectorAll< HTMLElement >( 'label' ) );
	}

	for ( const label of labels ) {
		const { width, height } = label.getBoundingClientRect();

		// A label that is only there to be read aloud is one pixel large.
		if ( width > 1 && height > 1 ) {
			return label;
		}
	}

	return null;
}

/**
 * Measures where the avatars of the people on an element go.
 *
 * They sit in front of the element's label, where a person reads which
 * field it is. An element without a label has them on its top corner at
 * the end of a line: half over the edge of a plain text field, where
 * they cover none of its text, and inside the corner of any other box.
 *
 * @param element The element.
 * @return The spot, or null when the element does not show there.
 */
function measureAvatarSpot( element: HTMLElement ): AvatarSpot | null {
	const doc = element.ownerDocument;
	const label = labelOf( element );
	const anchor = label ?? element;
	const isRtl =
		'rtl' === doc.defaultView?.getComputedStyle( anchor ).direction;
	let box = anchor.getBoundingClientRect();
	let kind: AvatarSpot[ 'kind' ] = 'corner';

	if ( label ) {
		const content = doc.createRange();

		content.selectNodeContents( label );

		const text = content.getBoundingClientRect();

		// A label with nothing in it has no text to measure.
		if ( text.width > 0 ) {
			box = text;
		}

		kind = 'label';
	} else if ( ! isTextControl( element ) ) {
		kind = 'inside';
	}

	// Where the text of a line starts, and where it ends.
	let start = box.left;
	let end = box.right;
	let inward = EDGE_INSET;

	if ( isRtl ) {
		start = box.right;
		end = box.left;
		inward = -EDGE_INSET;
	}

	// The avatars' spot, and a spot of the element itself next to it.
	let left = end;
	let top = box.top;
	let ownLeft = end - inward;
	let ownTop = box.top + EDGE_INSET;

	if ( 'label' === kind ) {
		left = start;
		top = box.top + box.height / 2;
		ownLeft = start + inward;
		ownTop = top;
	}

	if ( isCovered( anchor, ownLeft, ownTop ) ) {
		return null;
	}

	const corner = cornerOf( doc );

	return {
		left: left - corner.left,
		top: top - corner.top,
		kind,
		isRtl,
		zIndex: Math.max( LAYER_Z_INDEX, depthOf( anchor ) ) + 1,
	};
}

/**
 * Measures everyone.
 *
 * @param peers     The people.
 * @param awareness The post's presence object.
 * @return What to draw of the ones whose area is on this page.
 */
function place( peers: AreaPeer[], awareness: AwarenessHost ): Drawn {
	const carets: DrawnCaret[] = [];
	const avatars = new Map< HTMLElement, DrawnAvatars >();

	for ( const { caret, field, ...person } of peers ) {
		let element: HTMLElement | null = null;
		let where: PlaceInElement = {};

		if ( field ) {
			// Asked for each time: this tab's own typing in front of the
			// caret moves it.
			const onScreen = awareness.placeFieldCaret?.( field );

			if ( onScreen ) {
				element = findFieldElement( onScreen.field );
				where = onScreen;
			}
		} else if ( caret ) {
			element = findAreaElement( caret.area );
			where = caret;
		}

		if ( ! element || ! isOnScreen( element ) ) {
			continue;
		}

		const doc = element.ownerDocument;
		const measured = measureCaret( element, where );

		if ( measured ) {
			carets.push( { ...person, doc, ...measured } );

			continue;
		}

		const there = avatars.get( element );

		if ( there ) {
			there.people.push( person );

			continue;
		}

		const spot = measureAvatarSpot( element );

		if ( spot ) {
			avatars.set( element, {
				doc,
				element,
				people: [ person ],
				...spot,
			} );
		}
	}

	return { carets, avatars: [ ...avatars.values() ] };
}

/**
 * Whether two drawings are the same.
 *
 * @param a A drawing.
 * @param b Another drawing.
 * @return Whether they are.
 */
function isSameDrawing( a: Drawn, b: Drawn ): boolean {
	const places = ( drawn: Drawn ) => [
		...drawn.carets.map( ( caret ) => caret.doc ),
		...drawn.avatars.map( ( stack ) => stack.element ),
	];
	// The documents and the elements are compared above, by what they are.
	const numbers = ( drawn: Drawn ) =>
		JSON.stringify( {
			carets: drawn.carets.map( ( caret ) => ( {
				...caret,
				doc: null,
			} ) ),
			avatars: drawn.avatars.map( ( stack ) => ( {
				...stack,
				doc: null,
				element: null,
			} ) ),
		} );
	const placesOfA = places( a );
	const placesOfB = places( b );

	return (
		placesOfA.length === placesOfB.length &&
		placesOfA.every( ( where, index ) => where === placesOfB[ index ] ) &&
		numbers( a ) === numbers( b )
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
		// Typing in a plain text field changes no element, and the field
		// can grow with its text.
		doc.addEventListener( 'input', schedule, true );
	}

	return () => {
		mutations.disconnect();
		sizes.disconnect();
		docs.forEach( ( doc ) => {
			doc.removeEventListener( 'scroll', schedule, true );
			doc.removeEventListener( 'input', schedule, true );
		} );

		if ( null !== frame ) {
			cancelAnimationFrame( frame );
		}
	};
}

function Caret( { identity, color, text, caret }: DrawnCaret ) {
	return (
		<>
			{ text.map( ( box, index ) => (
				<div
					key={ index }
					className="wp-rtc-area-text"
					style={ { ...box, backgroundColor: color } }
				/>
			) ) }
			<div
				className="wp-rtc-area-caret"
				style={ {
					left: caret.left,
					top: caret.top,
					height: caret.height,
					backgroundColor: color,
				} }
			/>
			<div
				className="wp-rtc-area-badge"
				style={ { left: caret.left, top: caret.top } }
			>
				<div className="wp-rtc-avatar-group">
					<Badge peer={ { identity, color } } />
				</div>
			</div>
		</>
	);
}

function Avatars( { people, left, top, kind, isRtl, zIndex }: DrawnAvatars ) {
	let className = `wp-rtc-area-avatars is-${ kind }`;

	if ( isRtl ) {
		className += ' is-rtl';
	}

	return (
		<div className={ className } style={ { left, top, zIndex } }>
			<div className="wp-rtc-avatar-group" role="group">
				{ people.map( ( { key, identity, color } ) => (
					<Badge key={ key } peer={ { identity, color } } />
				) ) }
			</div>
		</div>
	);
}

/**
 * Everyone who is outside the blocks, drawn where they are.
 *
 * @param props           The props.
 * @param props.awareness The post's presence object.
 */
export function AreaCarets( { awareness }: { awareness: AwarenessHost } ) {
	const [ peers, setPeers ] = useState< AreaPeer[] >( [] );
	const [ drawn, setDrawn ] = useState< Drawn >( NOTHING );
	// Looked up on every render: the editor can replace the canvas.
	const canvas = getCanvasDocument();

	useEffect( () => {
		awareness.setUp?.();

		return awareness.onStateChange?.( ( states ) => {
			const next = peersIn( states );

			// This runs for every key this tab's person presses.
			setPeers( ( current ) => {
				if ( JSON.stringify( current ) === JSON.stringify( next ) ) {
					return current;
				}

				return next;
			} );
		} );
	}, [ awareness ] );

	const update = useCallback(
		() =>
			setDrawn( ( current ) => {
				const next = place( peers, awareness );

				if ( isSameDrawing( current, next ) ) {
					return current;
				}

				return next;
			} ),
		[ peers, awareness ]
	);

	// Measured again when the people moved.
	useLayoutEffect( update, [ update ] );

	const isAnyoneThere = peers.length > 0;

	useLayoutEffect( () => {
		// Nobody is in an area: nothing to keep in place.
		if ( ! isAnyoneThere ) {
			return;
		}

		return watchLayout( [ ...new Set( [ document, canvas ] ) ], update );
	}, [ isAnyoneThere, canvas, update ] );

	const docs = [
		...new Set( [
			...drawn.carets.map( ( caret ) => caret.doc ),
			...drawn.avatars.map( ( stack ) => stack.doc ),
		] ),
	];

	docs.forEach( ensureCanvasStyles );

	return (
		<>
			{ docs.map( ( doc, index ) =>
				createPortal(
					<div className={ LAYER_CLASS } contentEditable={ false }>
						{ drawn.carets
							.filter( ( caret ) => caret.doc === doc )
							.map( ( caret ) => (
								<Caret { ...caret } key={ caret.key } />
							) ) }
						{ drawn.avatars
							.filter( ( stack ) => stack.doc === doc )
							.map( ( stack ) => (
								<Avatars
									{ ...stack }
									key={ stack.people[ 0 ].key }
								/>
							) ) }
					</div>,
					doc.body,
					String( index )
				)
			) }
		</>
	);
}
