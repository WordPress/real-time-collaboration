/**
 * Internal dependencies
 */
import { getCanvasDocument } from '../../awareness/ui/canvas-styles';
import { findPanelField, panelFieldOf } from './settings-panel';

/*
 * The named places outside the post's blocks where a person is shown to
 * the others: the title, the excerpt, a field in the sidebar or any other
 * part of the editor.
 *
 * An area is a name and a way to find its element on this page. The rest
 * is the same for every area: watch.ts sees when the person is in it and
 * where, the caret message carries the name, and area-carets.tsx draws
 * the other people on the element of the same name.
 *
 * There are three ways to make one.
 *
 * A plugin marks the element it renders, or the box around it, with the
 * post field the element edits. Nothing else is needed, and no script of
 * this plugin has to be there:
 *
 *   <TextControl
 *       data-wp-rtc-field="meta.subtitle"
 *       value={ meta.subtitle }
 *       onChange={ ( subtitle ) => setMeta( { ...meta, subtitle } ) }
 *   />
 *
 * An element somebody else renders is registered with a way to find it,
 * as the title is (index.ts).
 *
 * A field of the editor's own settings panel needs neither. Its row and
 * its box are found by the label they show (settings-panel.ts).
 *
 * What the others see depends on the element. Rich text, as the title is,
 * shows the person's caret and the text they selected. Anything else (an
 * `input`, a `textarea`, a row of the settings panel) shows the person's
 * avatar in front of its label, or on its corner when it has no label:
 * the browser does not say where the letters of a plain text field are,
 * and a person who looks at the sidebar wants to know that someone is in
 * a field more than at which letter.
 *
 * An area that names a post field the server made a text field
 * (`wp_rtc_text_fields`) also keeps this tab's own caret at its letter
 * when someone else types in front of it, in either kind of element.
 */

/** A place outside the blocks. */
export interface CaretArea {
	/**
	 * What other tabs call it, for example `post-title`. It travels in the
	 * caret message, so it must be the same in every tab.
	 */
	name: string;

	/**
	 * The post field the area's element edits, by the name the shared
	 * document knows it by: `title`, `excerpt`, `meta.<key>`.
	 */
	field?: string;

	/**
	 * Finds the area's element now, in the page or in the editor canvas:
	 * the element the person is in while they are in the area.
	 *
	 * It is called often, so it must be quick. Null when the area is not
	 * on the page.
	 */
	find: () => HTMLElement | null;

	/**
	 * Finds where to show the other people while `find` gives nothing,
	 * for example the button that opens the area's box. A person who has
	 * the focus in this element is not in the area.
	 */
	findClosed?: () => HTMLElement | null;
}

/** An area and its element on this page. */
export interface FoundArea {
	name: string;
	field?: string;
	element: HTMLElement;
}

/** The attribute that marks an element with the post field it edits. */
export const FIELD_ATTRIBUTE = 'data-wp-rtc-field';

/** The start of the name of an area that was marked with its post field. */
const FIELD_AREA_PREFIX = 'field:';

const areas = new Map< string, CaretArea >();

/**
 * Adds an area. One with the same name is replaced.
 *
 * @param area The area.
 * @return Removes it again.
 */
export function registerCaretArea( area: CaretArea ): () => void {
	areas.set( area.name, area );

	return () => {
		if ( areas.get( area.name ) === area ) {
			areas.delete( area.name );
		}
	};
}

/**
 * The areas that were registered.
 *
 * @return The areas, in the order they were added.
 */
export function getCaretAreas(): CaretArea[] {
	return [ ...areas.values() ];
}

/**
 * Whether an element takes up room on the screen. One in a closed panel
 * does not.
 *
 * @param element The element.
 * @return Whether it does.
 */
function isShown( element: HTMLElement ): boolean {
	return element.getClientRects().length > 0;
}

/**
 * The first of some elements that shows on the screen.
 *
 * @param elements The elements, the best one first.
 * @return The element, or the first one when none shows, or null.
 */
function firstShown(
	elements: Array< HTMLElement | null | undefined >
): HTMLElement | null {
	let first: HTMLElement | null = null;

	for ( const element of elements ) {
		if ( ! element ) {
			continue;
		}

		if ( isShown( element ) ) {
			return element;
		}

		first ??= element;
	}

	return first;
}

/**
 * The elements on this page that are marked with a post field.
 *
 * @param field The post field.
 * @return The elements.
 */
function markedElements( field: string ): HTMLElement[] {
	const found: HTMLElement[] = [];

	for ( const doc of new Set( [ document, getCanvasDocument() ] ) ) {
		for ( const element of doc.querySelectorAll< HTMLElement >(
			`[${ FIELD_ATTRIBUTE }]`
		) ) {
			if ( field === element.getAttribute( FIELD_ATTRIBUTE ) ) {
				found.push( element );
			}
		}
	}

	return found;
}

/**
 * The marked area an element is in.
 *
 * @param element The element.
 * @return The area, or null when no element around it is marked.
 */
export function markedAreaOf( element: Element ): FoundArea | null {
	const marked = element.closest< HTMLElement >( `[${ FIELD_ATTRIBUTE }]` );
	const field = marked?.getAttribute( FIELD_ATTRIBUTE );

	if ( ! marked || ! field ) {
		return null;
	}

	return { name: FIELD_AREA_PREFIX + field, field, element: marked };
}

/**
 * The area of a field of the editor's settings panel.
 *
 * @param element The element, usually the one that has focus.
 * @return The area, or null when the element is in no field's open box.
 */
export function panelAreaOf( element: Element ): FoundArea | null {
	const found = panelFieldOf( element );

	if ( ! found ) {
		return null;
	}

	return {
		name: FIELD_AREA_PREFIX + found.field,
		field: found.field,
		element: found.box,
	};
}

/**
 * The elements that show a post field without an area registered for it.
 *
 * @param field The post field.
 * @return The elements, the best one first.
 */
function unregisteredElements( field: string ): Array< HTMLElement | null > {
	return [ ...markedElements( field ), findPanelField( field ) ];
}

/**
 * Finds the element of an area another tab named.
 *
 * @param name The area's name.
 * @return The element, or null when this tab does not know the area or
 *         does not show it.
 */
export function findAreaElement( name: string ): HTMLElement | null {
	const registered = areas.get( name );

	if ( registered ) {
		return firstShown( [ registered.find(), registered.findClosed?.() ] );
	}

	if ( name.startsWith( FIELD_AREA_PREFIX ) ) {
		return firstShown(
			unregisteredElements( name.slice( FIELD_AREA_PREFIX.length ) )
		);
	}

	return null;
}

/**
 * Finds the element that shows a post field.
 *
 * @param field The post field.
 * @return The element, or null when this tab does not show one.
 */
export function findFieldElement( field: string ): HTMLElement | null {
	const registered = getCaretAreas().filter(
		( area ) => field === area.field
	);

	return firstShown( [
		...registered.map( ( area ) => area.find() ),
		...unregisteredElements( field ),
		...registered.map( ( area ) => area.findClosed?.() ),
	] );
}
