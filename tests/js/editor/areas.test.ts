/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it } from '@jest/globals';

/**
 * WordPress dependencies
 */
import { createReduxStore, register } from '@wordpress/data';

/**
 * Internal dependencies
 */
import {
	findAreaElement,
	findFieldElement,
	registerCaretArea,
} from '../../../plugins/real-time-collaboration/src/editor/areas/registry';
import { readAreaCaret } from '../../../plugins/real-time-collaboration/src/editor/areas/watch';
import type { EditorField } from '../../../plugins/real-time-collaboration/src/editor/gutenberg-contract';
import { unlockEditor } from '../../../plugins/real-time-collaboration/src/editor/lock-unlock';
import {
	rangeOfText,
	readTextSelection,
	writeTextSelection,
} from '../../../plugins/real-time-collaboration/src/editor/text-offset';

/** The fields the editor of the page under test lists for its post. */
let listedFields: EditorField[] = [];

const editorStore = createReduxStore( 'core/editor', {
	reducer: ( state: number = 0 ) => state,
	selectors: {
		getCurrentPostType: () => 'post',
	},
} );

unlockEditor< {
	registerPrivateSelectors: ( selectors: object ) => void;
} >( editorStore ).registerPrivateSelectors( {
	getEntityFields: () => listedFields,
} );
register( editorStore );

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

	it( 'gives the place in a text field of an area', () => {
		const field = get( '#field' );

		field.focus();

		if ( field instanceof HTMLInputElement ) {
			field.setSelectionRange( 1, 3, 'backward' );
		}

		expect( readAreaCaret() ).toEqual( {
			area: 'panel',
			start: 1,
			end: 3,
			direction: 'b',
		} );
	} );

	it( 'gives only the name for anything else', () => {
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

describe( 'a plain text field', () => {
	it( 'reads and writes the caret as a count of letters', () => {
		document.body.innerHTML = '<textarea>One\ntwo</textarea>';

		const field = get( 'textarea' );

		field.focus();
		writeTextSelection( field, { start: 5 } );
		expect( readTextSelection( field ) ).toEqual( { start: 5 } );

		writeTextSelection( field, { start: 1, end: 5, direction: 'b' } );
		expect( readTextSelection( field ) ).toEqual( {
			start: 1,
			end: 5,
			direction: 'b',
		} );
	} );
} );

describe( 'an element marked with its post field', () => {
	beforeEach( () => {
		document.body.innerHTML = `
			<input id="marked" data-wp-rtc-field="meta.subtitle" value="Sub" />
			<div id="box" data-wp-rtc-field="meta.summary">
				<label>Summary</label><textarea>Sum</textarea>
			</div>`;
	} );

	it( 'is an area that names the field', () => {
		const field = get( '#marked' );

		field.focus();

		if ( field instanceof HTMLInputElement ) {
			field.setSelectionRange( 2, 2 );
		}

		expect( readAreaCaret() ).toEqual( {
			area: 'field:meta.subtitle',
			field: 'meta.subtitle',
			start: 2,
		} );
	} );

	it( 'can be the box around the field', () => {
		const field = get( 'textarea' );

		field.focus();

		if ( field instanceof HTMLTextAreaElement ) {
			field.setSelectionRange( 1, 1 );
		}

		expect( readAreaCaret() ).toEqual( {
			area: 'field:meta.summary',
			field: 'meta.summary',
			start: 1,
		} );
	} );

	it( 'is found by its field', () => {
		expect( findFieldElement( 'meta.subtitle' ) ).toBe( get( '#marked' ) );
		expect( findFieldElement( 'meta.summary' ) ).toBe( get( '#box' ) );
		expect( findFieldElement( 'meta.other' ) ).toBeNull();
	} );
} );

describe( 'an area with a place to show people while it is closed', () => {
	let remove = () => {};

	beforeEach( () => {
		document.body.innerHTML = `
			<button id="opener">Edit excerpt</button>
			<p tabindex="0">Elsewhere</p>`;
		remove = registerCaretArea( {
			name: 'post-excerpt',
			field: 'excerpt',
			find: () => document.querySelector( 'textarea' ),
			findClosed: () => document.querySelector( '#opener' ),
		} );
	} );

	afterEach( () => {
		remove();
	} );

	it( 'shows them there', () => {
		expect( findFieldElement( 'excerpt' ) ).toBe( get( '#opener' ) );
		expect( findAreaElement( 'post-excerpt' ) ).toBe( get( '#opener' ) );
	} );

	it( 'shows them in its own element once that is on the page', () => {
		document.body.insertAdjacentHTML(
			'beforeend',
			'<textarea></textarea>'
		);

		expect( findFieldElement( 'excerpt' ) ).toBe( get( 'textarea' ) );
		expect( findAreaElement( 'post-excerpt' ) ).toBe( get( 'textarea' ) );
	} );

	it( 'does not count a person on that place as in the area', () => {
		get( '#opener' ).focus();
		expect( readAreaCaret() ).toBeNull();
	} );

	it( 'gives way to an element marked with the field', () => {
		document.body.insertAdjacentHTML(
			'beforeend',
			'<input id="marked" data-wp-rtc-field="excerpt" />'
		);

		expect( findFieldElement( 'excerpt' ) ).toBe( get( '#marked' ) );
	} );
} );

describe( 'an element that does not show on the screen', () => {
	it( 'gives way to one that does', () => {
		document.body.innerHTML = `
			<input id="hidden" data-wp-rtc-field="meta.subtitle" />
			<input id="shown" data-wp-rtc-field="meta.subtitle" />`;

		// jsdom lays nothing out, so every element counts as hidden.
		Object.defineProperty( get( '#shown' ), 'getClientRects', {
			value: () => ( { length: 1 } ),
		} );

		expect( findFieldElement( 'meta.subtitle' ) ).toBe( get( '#shown' ) );
		expect( findAreaElement( 'field:meta.subtitle' ) ).toBe(
			get( '#shown' )
		);
	} );
} );

describe( 'a field of the editor’s settings panel', () => {
	/**
	 * Opens the box of a field, as its row's button does.
	 *
	 * @param label    The label the box shows.
	 * @param contents What is in the box.
	 */
	function openBox( label: string, contents: string ): void {
		document.body.insertAdjacentHTML(
			'beforeend',
			`<div class="dataforms-layouts-panel__field-dropdown">
				<div class="dataforms-layouts-panel__dropdown-header">
					<h2>${ label }</h2><button aria-label="Close"></button>
				</div>
				${ contents }
			</div>`
		);
	}

	/**
	 * The label in the row of a field.
	 *
	 * @param id The id the page under test gives the row.
	 * @return The label's element.
	 */
	function rowLabel( id: string ): HTMLElement {
		return get( `#${ id } .dataforms-layouts-panel__field-label` );
	}

	beforeEach( () => {
		listedFields = [
			{ id: 'excerpt', label: 'Excerpt' },
			{ id: 'status', label: 'Status' },
			{ id: 'one', label: 'Twin' },
			{ id: 'other', label: 'Twin' },
			{ id: 'unnamed' },
		];
		document.body.innerHTML = `
			<div id="excerpt-row" class="dataforms-layouts-panel__field-dropdown-anchor">
				<span class="dataforms-layouts-panel__field-label"> Excerpt </span>
				<span>An excerpt</span>
				<button id="edit-excerpt" aria-label="Edit Excerpt"></button>
			</div>
			<div id="status-row" class="dataforms-layouts-panel__field-dropdown-anchor">
				<span class="dataforms-layouts-panel__field-label">Status</span>
			</div>
			<div id="twin-row" class="dataforms-layouts-panel__field-dropdown-anchor">
				<span class="dataforms-layouts-panel__field-label">Twin</span>
			</div>
			<div id="unknown-row" class="dataforms-layouts-panel__field-dropdown-anchor">
				<span class="dataforms-layouts-panel__field-label">Unknown</span>
			</div>`;
	} );

	afterEach( () => {
		listedFields = [];
	} );

	it( 'is the area of a person who is in the field’s open box', () => {
		openBox( 'Excerpt', '<textarea>An excerpt</textarea>' );

		const field = get( 'textarea' );

		field.focus();

		if ( field instanceof HTMLTextAreaElement ) {
			field.setSelectionRange( 2, 2 );
		}

		expect( readAreaCaret() ).toEqual( {
			area: 'field:excerpt',
			field: 'excerpt',
			start: 2,
		} );
	} );

	it( 'is the area of a person in a box that holds no text', () => {
		openBox( 'Status', '<input type="radio" />' );
		get( 'input' ).focus();

		expect( readAreaCaret() ).toEqual( {
			area: 'field:status',
			field: 'status',
		} );
	} );

	it( 'is no area for a person on the button that opens the box', () => {
		get( '#edit-excerpt' ).focus();
		expect( readAreaCaret() ).toBeNull();
	} );

	it( 'is no area when the box shows a label the editor does not list', () => {
		openBox( 'Unknown', '<textarea></textarea>' );
		get( 'textarea' ).focus();

		expect( readAreaCaret() ).toBeNull();
	} );

	it( 'is no area when two fields have the label', () => {
		openBox( 'Twin', '<textarea></textarea>' );
		get( 'textarea' ).focus();

		expect( readAreaCaret() ).toBeNull();
		expect( findFieldElement( 'one' ) ).toBeNull();
		expect( findFieldElement( 'other' ) ).toBeNull();
	} );

	it( 'is shown at the label of its row while its box is closed', () => {
		expect( findFieldElement( 'excerpt' ) ).toBe(
			rowLabel( 'excerpt-row' )
		);
		expect( findAreaElement( 'field:status' ) ).toBe(
			rowLabel( 'status-row' )
		);
	} );

	it( 'is shown in the text field of its box while the box is open', () => {
		openBox( 'Excerpt', '<textarea>An excerpt</textarea>' );

		expect( findFieldElement( 'excerpt' ) ).toBe( get( 'textarea' ) );
	} );

	it( 'is shown at its row when its open box holds no text field', () => {
		openBox( 'Status', '<input type="radio" />' );

		expect( findAreaElement( 'field:status' ) ).toBe(
			rowLabel( 'status-row' )
		);
	} );

	it( 'is found nowhere when the editor lists no fields', () => {
		listedFields = [];

		expect( findFieldElement( 'excerpt' ) ).toBeNull();
	} );

	it( 'gives way to an element a plugin marked with the field', () => {
		document.body.insertAdjacentHTML(
			'beforeend',
			'<textarea id="marked" data-wp-rtc-field="excerpt"></textarea>'
		);

		expect( findFieldElement( 'excerpt' ) ).toBe( get( '#marked' ) );
	} );
} );
