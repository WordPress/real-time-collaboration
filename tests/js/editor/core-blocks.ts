/**
 * External dependencies
 */
import { afterAll, beforeAll, jest } from '@jest/globals';

/**
 * WordPress dependencies
 */
import { getBlockTypes, unregisterBlockType } from '@wordpress/blocks';

/**
 * Registers the core blocks for the tests of one file, and unregisters
 * every block type after them. For tests that read real saved content
 * with the rules of the real block types.
 */
export function withCoreBlocks(): void {
	beforeAll( () => {
		// The block library has no type declarations in this program.
		jest.requireActual< { registerCoreBlocks: () => void } >(
			'@wordpress/block-library'
		).registerCoreBlocks();
	} );

	afterAll( () => {
		getBlockTypes().forEach( ( { name } ) => unregisterBlockType( name ) );
	} );
}
