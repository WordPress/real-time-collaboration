/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it } from '@jest/globals';

/**
 * Internal dependencies
 */
import { blockCaret } from '../../../plugins/real-time-collaboration/src/editor/block-caret';

/*
 * The caret in a block, read from a page as the block editor builds it: a
 * list item's text is an element inside the block's own.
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

beforeEach( () => {
	document.body.innerHTML = `
		<button>Toolbar</button>
		<div id="canvas" contenteditable="true" tabindex="0">
			<li data-block="one"><div id="text" contenteditable="true" data-wp-block-attribute-key="content">First<br data-rich-text-line-break="true">bullet</div></li>
			<li data-block="two">Two</li>
		</div>`;
	get( '#canvas' ).focus();
} );

afterEach( () => {
	document.body.innerHTML = '';
} );

describe( 'the caret in a block, read from the page', () => {
	it( 'counts letters as the editor does, with a line break as one', () => {
		document.getSelection()?.collapse( get( '#text' ).childNodes[ 2 ], 3 );

		expect( blockCaret.read( 'one' ) ).toEqual( {
			attributeKey: 'content',
			offset: 9,
		} );
	} );

	it( 'is none in another block', () => {
		document.getSelection()?.collapse( get( '#text' ).childNodes[ 0 ], 3 );

		expect( blockCaret.read( 'two' ) ).toBeNull();
	} );

	it( 'is none when the person works somewhere else, and an old caret is left in the text', () => {
		document.getSelection()?.collapse( get( '#text' ).childNodes[ 0 ], 3 );
		get( 'button' ).focus();

		expect( blockCaret.read( 'one' ) ).toBeNull();
	} );

	it( 'is none when text is selected', () => {
		document.getSelection()?.selectAllChildren( get( '#text' ) );

		expect( blockCaret.read( 'one' ) ).toBeNull();
	} );
} );
