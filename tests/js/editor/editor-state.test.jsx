/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, render } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { BlockEditorProvider } from '@wordpress/block-editor';
import { createBlock, registerBlockType } from '@wordpress/blocks';
import { dispatch } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { watchDeselect } from '../../../plugins/real-time-collaboration/src/editor/editor-state';

/*
 * Runs on Gutenberg's real block editor. Which selection changes it
 * reports, and which it does not, is the reason `watchDeselect` exists.
 */
describe( 'watching for the person to leave the blocks', () => {
	const reported = jest.fn();
	const left = jest.fn();
	const block = () => dispatch( 'core/block-editor' );
	let clientId = '';

	/** Lets the stores, the editor and the scheduled check run. */
	const settle = () =>
		act( async () => {
			await new Promise( ( resolve ) => setTimeout( resolve, 5 ) );
		} );

	beforeEach( async () => {
		if ( '' === clientId ) {
			registerBlockType( 'test/text', {
				apiVersion: 3,
				title: 'Text',
				category: 'text',
				attributes: { content: { type: 'string' } },
				edit: () => null,
				save: () => null,
			} );
			watchDeselect( left );
		}

		const first = createBlock( 'test/text', { content: 'Hello' } );

		clientId = first.clientId;
		render(
			<BlockEditorProvider
				value={ [ first ] }
				onInput={ () => {} }
				onChange={ () => {} }
				onChangeSelection={ reported }
				settings={ {} }
				useSubRegistry={ false }
			>
				{ null }
			</BlockEditorProvider>
		);
		await settle();
		block().selectionChange( clientId, 'content', 3, 3 );
		await settle();
		reported.mockClear();
		left.mockClear();
	} );

	it( 'tells when the selection is cleared, which the block editor does not report', async () => {
		block().clearSelectedBlock();
		await settle();

		expect( reported ).not.toHaveBeenCalled();
		expect( left ).toHaveBeenCalledTimes( 1 );

		// Once is enough.
		block().clearSelectedBlock();
		await settle();
		expect( left ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'says nothing for a selection that moves or comes right back', async () => {
		block().selectionChange( clientId, 'content', 1, 1 );
		await settle();
		block().clearSelectedBlock();
		block().selectionChange( clientId, 'content', 2, 2 );
		await settle();

		expect( left ).not.toHaveBeenCalled();
	} );
} );
