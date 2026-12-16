/*
 * The named places outside the post's blocks where a person's caret is
 * shared: the title now, a field in the sidebar or any other part of the
 * editor later.
 *
 * An area is a name and a way to find its element on this page. The rest
 * is the same for every area: watch.ts sees when the person is in it and
 * where, the caret message carries the name, and area-carets.tsx draws
 * the other people in the element of the same name.
 */

/** A place outside the blocks. */
export interface CaretArea {
	/**
	 * What other tabs call it, for example `post-title`. It travels in the
	 * caret message, so it must be the same in every tab.
	 */
	name: string;

	/**
	 * Finds the area's element now, in the page or in the editor canvas.
	 * An element that can be edited as rich text shows the caret and the
	 * selected text. Any other one shows an outline.
	 *
	 * It is called often, so it must be quick. Null when the area is not
	 * on the page.
	 */
	find: () => HTMLElement | null;
}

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
 * The areas there are.
 *
 * @return The areas, in the order they were added.
 */
export function getCaretAreas(): CaretArea[] {
	return [ ...areas.values() ];
}

/**
 * Finds the element of an area another tab named.
 *
 * @param name The area's name.
 * @return The element, or null when this tab does not know the area or
 *         does not show it.
 */
export function findAreaElement( name: string ): HTMLElement | null {
	return areas.get( name )?.find() ?? null;
}
