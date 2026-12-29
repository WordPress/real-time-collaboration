/**
 * WordPress dependencies
 */
import { parse as parseComments } from '@wordpress/block-serialization-default-parser';

/**
 * Internal dependencies
 */
import {
	createDocument,
	type BlockSpec,
} from '../../../plugins/real-time-collaboration/src/engines/intent-log/document.js';
import { htmlToField } from '../../../plugins/real-time-collaboration/src/engines/intent-log/rich-text.js';
import type { EngineDocument } from '../../../plugins/real-time-collaboration/src/engines/intent-log/engine-types';

/*
 * The server's first document of a post, built in the test.
 *
 * The server reads saved content with `parse_blocks()` and knows no block
 * type. Each block gets the attributes of its block comment, its outer
 * element in the `_wrapper` attribute, and the rest of its markup in the
 * `content` field. This follows `blocks_to_specs()` in
 * `class-wp-intent-log-engine.php`, with the editor's comment parser in
 * the place of `parse_blocks()`: both give the same block tree.
 */

/** A block as the comment parser returns it. */
interface CommentBlock {
	blockName: string | null;
	attrs: Record< string, unknown > | null;
	innerBlocks: CommentBlock[];
	innerHTML: string;
}

function toSpecs( blocks: CommentBlock[], path: number[] ): BlockSpec[] {
	const specs: BlockSpec[] = [];
	let index = 0;

	for ( const block of blocks ) {
		const text = block.innerHTML.trim();
		const blockPath = [ ...path, index ];
		const syncId = `g-${ blockPath.join( '-' ) }`;

		if ( null === block.blockName ) {
			// Text between blocks. Only real text is a (classic) block.
			if ( '' === text ) {
				continue;
			}

			specs.push( {
				syncId,
				blockType: 'core/freeform',
				attrs: {},
				fields: { content: htmlToField( text ) },
				children: [],
			} );
			index++;
			continue;
		}

		const attrs: Record< string, unknown > = { ...( block.attrs ?? {} ) };
		const match =
			/^<([a-zA-Z][a-zA-Z0-9-]*)(\s[^>]*)?>([\s\S]*)<\/\1>$/.exec( text );
		let content = text;

		if ( match ) {
			attrs._wrapper = {
				open: `<${ match[ 1 ] }${ match[ 2 ] ?? '' }>`,
				close: `</${ match[ 1 ] }>`,
			};
			content = match[ 3 ];
		}

		specs.push( {
			syncId,
			blockType: block.blockName,
			attrs,
			fields: { content: htmlToField( content ) },
			children: toSpecs( block.innerBlocks, blockPath ),
		} );
		index++;
	}

	return specs;
}

/**
 * The blocks of the document the server builds for a post when it is
 * first opened with collaboration on.
 *
 * @param content The post's saved content.
 * @return The blocks. Their ids are `g-0`, `g-1`, `g-1-0`: `g-` and the
 *         block's place.
 */
export function firstDocumentBlocks( content: string ): BlockSpec[] {
	return toSpecs( parseComments( content ) as CommentBlock[], [] );
}

/**
 * Builds the document the server builds for a post when it is first
 * opened with collaboration on.
 *
 * @param content The post's saved content.
 * @return The document.
 */
export function firstDocument( content: string ): EngineDocument {
	return createDocument( firstDocumentBlocks( content ) );
}
