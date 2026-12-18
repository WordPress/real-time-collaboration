import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
	getCursorPosition,
	getNearestVisibleBlockAncestor,
	getOrderedBlockRange,
	getSelectionRects,
} from '../cursor-dom-utils';

const OVERLAY_RECT = {
	left: 0,
	top: 0,
	right: 0,
	bottom: 0,
	width: 0,
	height: 0,
	x: 0,
	y: 0,
} as DOMRect;

function mockRect( element: HTMLElement, rect: Partial< DOMRect > ) {
	vi.spyOn( element, 'getBoundingClientRect' ).mockReturnValue( {
		left: 0,
		top: 0,
		right: 0,
		bottom: 0,
		width: 0,
		height: 0,
		x: 0,
		y: 0,
		...rect,
	} as DOMRect );
}

// Supplied rectangles exercise the fallback and ancestor-selection algorithms.
// Keep native Range construction and DOM traversal, without measuring layout.
beforeEach( () => {
	const createRange = document.createRange.bind( document );
	vi.spyOn( document, 'createRange' ).mockImplementation( () =>
		Object.assign( createRange(), {
			getBoundingClientRect: () => new DOMRect(),
			getClientRects: () => [],
		} )
	);
} );

afterEach( () => {
	vi.restoreAllMocks();
} );

describe( 'cursor-dom-utils', () => {
	// A closed <details>/collapsed core/accordion panel produces a target
	// element with a zero-size bounding rect (no layout box), exactly like
	// this mock. Both functions must suppress the result rather than draw a
	// cursor/selection at a fallback position derived from that zero rect.
	describe( 'hidden target element (zero-size bounding rect)', () => {
		it( 'getCursorPosition returns null instead of a fallback position', () => {
			const blockElement = document.createElement( 'p' );
			blockElement.textContent = 'hidden text';
			mockRect( blockElement, { width: 0, height: 0 } );

			const result = getCursorPosition(
				0,
				blockElement,
				document,
				OVERLAY_RECT
			);

			expect( result ).toBeNull();
		} );

		it( 'getSelectionRects returns null instead of an empty/misplaced selection', () => {
			const blockElement = document.createElement( 'p' );
			blockElement.textContent = 'hidden text';
			mockRect( blockElement, { width: 0, height: 0 } );

			const result = getSelectionRects(
				blockElement,
				0,
				5,
				document,
				OVERLAY_RECT
			);

			expect( result ).toBeNull();
			expect( document.createRange ).not.toHaveBeenCalled();
		} );
	} );

	describe( 'visible target element', () => {
		it( 'getCursorPosition still returns a position for a visible block', () => {
			const blockElement = document.createElement( 'p' );
			blockElement.textContent = 'visible text';
			mockRect( blockElement, {
				left: 10,
				top: 20,
				width: 100,
				height: 20,
			} );

			const result = getCursorPosition(
				0,
				blockElement,
				document,
				OVERLAY_RECT
			);

			// jsdom performs no layout, so Range.getBoundingClientRect() is
			// always zero regardless of visibility — this falls through to
			// the pre-existing empty-block fallback, which derives coords
			// from the (visible, non-zero) blockElement rect.
			expect( result ).not.toBeNull();
			expect( result ).toEqual( { x: 10, y: 20, height: 20 } );
		} );
	} );

	describe( 'getNearestVisibleBlockAncestor', () => {
		// Build: visible outer [data-block] > hidden inner [data-block] > el.
		// Mirrors a closed core/details block containing a paragraph.
		function buildNestedBlocks( {
			outerVisible,
			innerVisible,
		}: {
			outerVisible: boolean;
			innerVisible: boolean;
		} ) {
			const outer = document.createElement( 'div' );
			outer.setAttribute( 'data-block', 'outer-clientid' );
			mockRect(
				outer,
				outerVisible
					? { width: 100, height: 20 }
					: { width: 0, height: 0 }
			);

			const inner = document.createElement( 'div' );
			inner.setAttribute( 'data-block', 'inner-clientid' );
			mockRect(
				inner,
				innerVisible
					? { width: 100, height: 20 }
					: { width: 0, height: 0 }
			);

			const el = document.createElement( 'p' );
			inner.appendChild( el );
			outer.appendChild( inner );

			return { outer, inner, el };
		}

		it( 'returns the element itself when its own block is already visible', () => {
			const { inner, el } = buildNestedBlocks( {
				outerVisible: true,
				innerVisible: true,
			} );

			expect( getNearestVisibleBlockAncestor( el ) ).toBe( inner );
		} );

		it( 'walks up past a hidden block to the nearest visible ancestor', () => {
			const { outer, el } = buildNestedBlocks( {
				outerVisible: true,
				innerVisible: false,
			} );

			expect( getNearestVisibleBlockAncestor( el ) ).toBe( outer );
		} );

		it( 'returns null when no ancestor is visible', () => {
			const { el } = buildNestedBlocks( {
				outerVisible: false,
				innerVisible: false,
			} );

			expect( getNearestVisibleBlockAncestor( el ) ).toBeNull();
		} );

		it( 'returns null when the element has no [data-block] ancestor at all', () => {
			const el = document.createElement( 'p' );

			expect( getNearestVisibleBlockAncestor( el ) ).toBeNull();
		} );
	} );

	describe( 'getOrderedBlockRange', () => {
		const ids = ( elements: HTMLElement[] ) =>
			elements.map( ( el ) => el.dataset.block );

		beforeEach( () => {
			document.body.innerHTML = `
				<p data-block="before"></p>
				<ul data-block="list">
					<li data-block="one"></li>
					<li data-block="two">
						<ul data-block="sublist">
							<li data-block="inner-one"></li>
							<li data-block="inner-two"></li>
						</ul>
					</li>
					<li data-block="three"></li>
				</ul>
				<p data-block="after"></p>`;
		} );

		afterEach( () => {
			document.body.innerHTML = '';
		} );

		it( 'keeps two inner blocks of one container apart', () => {
			const range = getOrderedBlockRange( 'one', 'two', document )!;

			expect( range.firstId ).toBe( 'one' );
			expect( range.lastId ).toBe( 'two' );
			expect( range.middleEls ).toEqual( [] );
			expect( range.partialEls ).toEqual( [] );
		} );

		it( 'returns the same range for either order of the ends', () => {
			const range = getOrderedBlockRange( 'three', 'one', document )!;

			expect( range.firstId ).toBe( 'one' );
			expect( range.lastId ).toBe( 'three' );
			// The blocks inside "two" come with it.
			expect( ids( range.middleEls ) ).toEqual( [ 'two' ] );
		} );

		it( 'tells whole blocks from the ones that hold the last block', () => {
			const range = getOrderedBlockRange(
				'before',
				'inner-two',
				document
			)!;

			expect( ids( range.middleEls ) ).toEqual( [ 'one', 'inner-one' ] );
			expect( ids( range.partialEls ) ).toEqual( [
				'list',
				'two',
				'sublist',
			] );
		} );

		it( 'counts a container as a whole when the range goes past it', () => {
			const range = getOrderedBlockRange( 'before', 'after', document )!;

			expect( ids( range.middleEls ) ).toEqual( [ 'list' ] );
		} );

		it( 'returns null when a block is not in the document', () => {
			expect(
				getOrderedBlockRange( 'one', 'gone', document )
			).toBeNull();
		} );
	} );
} );
