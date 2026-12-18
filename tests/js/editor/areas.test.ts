/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it } from '@jest/globals';

/**
 * Internal dependencies
 */
import { registerCaretArea } from '../../../plugins/real-time-collaboration/src/editor/areas/registry';
import { readAreaCaret } from '../../../plugins/real-time-collaboration/src/editor/areas/watch';
import {
	rangeOfText,
	readTextSelection,
} from '../../../plugins/real-time-collaboration/src/editor/text-offset';

/*
 * Where a person is outside the blocks, read from the page: the same
 * count of letters in every tab, whatever elements hold the text.
 */

/**
 * Finds an element of the page under test.
 *
 * @param selector The selector.
 * @return The element.
 */
function get( selector: string ): HTMLElement {
	const element = document.querySelector< HTMLElement >( selector );

	if ( ! element ) {
		throw new Error( `No ${ selector } on the page.` );
	}

	return element;
}

/**
 * Makes a selection as the browser does.
 *
 * @param anchor The node and offset it starts from.
 * @param focus  The node and offset the caret is at.
 */
function select( anchor: [ Node, number ], focus = anchor ): void {
	document.getSelection()?.setBaseAndExtent( ...anchor, ...focus );
}

beforeEach( () => {
	document.body.innerHTML = `
		<h1 contenteditable="true" tabindex="0">Hello <em>big</em> world</h1>
		<div id="panel"><input id="field" value="text" /><button>Go</button></div>
		<p tabindex="0">Elsewhere</p>`;
} );

afterEach( () => {
	document.body.innerHTML = '';
} );

describe( 'offsets in an element’s text', () => {
	it( 'counts letters across the elements the text is split into', () => {
		const title = get( 'h1' );

		select( [ title.childNodes[ 2 ], 3 ] );
		expect( readTextSelection( title ) ).toEqual( { start: 12 } );
	} );

	it( 'says which end of the selected text holds the caret', () => {
		const title = get( 'h1' );
		const first: [ Node, number ] = [ title.childNodes[ 0 ], 2 ];
		const last: [ Node, number ] = [ title.childNodes[ 2 ], 0 ];

		select( first, last );
		expect( readTextSelection( title ) ).toEqual( {
			start: 2,
			end: 9,
			direction: 'f',
		} );

		select( last, first );
		expect( readTextSelection( title ) ).toEqual( {
			start: 2,
			end: 9,
			direction: 'b',
		} );
	} );

	it( 'finds the same text again', () => {
		const title = get( 'h1' );

		expect( rangeOfText( title, 4, 11 ).toString() ).toBe( 'o big w' );
	} );

	it( 'stops at the end of a text that is shorter', () => {
		const title = get( 'h1' );

		expect( rangeOfText( title, 10, 99 ).toString() ).toBe( 'world' );
	} );

	it( 'counts a line break as one letter, both ways', () => {
		const title = get( 'h1' );

		title.innerHTML =
			'One<br data-rich-text-line-break="true"><br data-rich-text-line-break="true">two';
		select( [ title.childNodes[ 3 ], 2 ] );

		expect( readTextSelection( title ) ).toEqual( { start: 7 } );

		const { startContainer, startOffset } = rangeOfText( title, 7, 7 );

		expect( [ startContainer, startOffset ] ).toEqual( [
			title.childNodes[ 3 ],
			2,
		] );
		// In front of the first line break, and not behind it.
		expect( rangeOfText( title, 3, 3 ).startContainer ).toBe(
			title.childNodes[ 0 ]
		);
	} );

	it( 'does not count the character that holds an empty text open', () => {
		const title = get( 'h1' );

		title.textContent = '\uFEFF';
		select( [ title.childNodes[ 0 ], 1 ] );
		expect( readTextSelection( title ) ).toEqual( { start: 0 } );
	} );

	it( 'knows no place when the selection is somewhere else', () => {
		select( [ get( 'p' ).childNodes[ 0 ], 2 ] );
		expect( readTextSelection( get( 'h1' ) ) ).toBeNull();
	} );
} );

describe( 'the area the person is in', () => {
	let removeAreas: Array< () => void > = [];

	beforeEach( () => {
		removeAreas = [
			registerCaretArea( {
				name: 'post-title',
				find: () => document.querySelector( 'h1' ),
			} ),
			registerCaretArea( {
				name: 'panel',
				find: () => document.querySelector( '#panel' ),
			} ),
		];
	} );

	afterEach( () => {
		removeAreas.forEach( ( remove ) => remove() );
	} );

	it( 'gives the place in an area that is edited as text', () => {
		const title = get( 'h1' );

		title.focus();
		select( [ title.childNodes[ 0 ], 4 ] );
		expect( readAreaCaret() ).toEqual( { area: 'post-title', start: 4 } );
	} );

	it( 'gives only the name for anything else', () => {
		get( '#field' ).focus();
		expect( readAreaCaret() ).toEqual( { area: 'panel' } );

		get( 'button' ).focus();
		expect( readAreaCaret() ).toEqual( { area: 'panel' } );
	} );

	it( 'is none when the person is somewhere else', () => {
		get( 'p' ).focus();
		expect( readAreaCaret() ).toBeNull();
	} );

	it( 'is none once the area is removed', () => {
		removeAreas.forEach( ( remove ) => remove() );
		get( '#field' ).focus();
		expect( readAreaCaret() ).toBeNull();
	} );
} );
