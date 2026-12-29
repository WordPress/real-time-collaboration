/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';

/**
 * WordPress dependencies
 */
import { parse, serialize, type Block } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import { createEditorBlockBuilder } from '../../../plugins/real-time-collaboration/src/editor/apply';
import {
	rawContent,
	richTextFields,
	savedMarkup,
	withAttributeDefaults,
} from '../../../plugins/real-time-collaboration/src/editor/block-types';
import { createBlockIdentityTable } from '../../../plugins/real-time-collaboration/src/editor/identity';
import { withCoreBlocks } from '../editor/core-blocks';
import { firstDocument } from '../editor/first-document';

/*
 * Known defect. A post whose blocks were saved by an older WordPress, or
 * by a plugin that is no longer active, does not open as it was saved.
 *
 * The browser reads a block's saved markup with the block type as it is
 * registered now (`savedMarkup`). The editor's parser does more with
 * saved content:
 *
 * - it gives a block that was saved under an old name its new name,
 * - it keeps a block whose type is not registered, markup and all,
 * - it reads markup an older version of the block type wrote, and brings
 *   the block to the current form. That can rename an attribute, or turn
 *   markup into blocks inside the block (the items of a list).
 *
 * None of that happens for a block built from the shared document. In a
 * browser the Quote, List, Paragraph and Heading blocks correct
 * themselves when they are shown, because this Gutenberg still does that
 * in their editing code. Where a block is never shown, the content is
 * what these tests get.
 */

const OLDER: Record< string, string > = {
	'a quote saved before WordPress 6.0':
		'<!-- wp:quote -->\n<blockquote class="wp-block-quote"><p>Quoted</p><cite>Someone</cite></blockquote>\n<!-- /wp:quote -->',
	'a list saved before WordPress 6.1':
		'<!-- wp:list -->\n<ul><li>One</li><li>Two</li></ul>\n<!-- /wp:list -->',
	'a gallery saved before WordPress 5.9':
		'<!-- wp:gallery {"ids":[1,2],"linkTo":"none"} -->\n<figure class="wp-block-gallery columns-2 is-cropped"><ul class="blocks-gallery-grid"><li class="blocks-gallery-item"><figure><img src="https://example.com/1.jpg" alt="one" data-id="1" data-full-url="https://example.com/1.jpg" data-link="https://example.com/?p=1" class="wp-image-1"/></figure></li><li class="blocks-gallery-item"><figure><img src="https://example.com/2.jpg" alt="two" data-id="2" data-full-url="https://example.com/2.jpg" data-link="https://example.com/?p=2" class="wp-image-2"/></figure></li></ul></figure>\n<!-- /wp:gallery -->',
	'a centered paragraph with the old attribute':
		'<!-- wp:paragraph {"align":"center"} -->\n<p class="has-text-align-center">Centered</p>\n<!-- /wp:paragraph -->',
	'a centered heading with the old attribute':
		'<!-- wp:heading {"textAlign":"center"} -->\n<h2 class="wp-block-heading has-text-align-center">Title</h2>\n<!-- /wp:heading -->',
	'an embed saved under its old name':
		'<!-- wp:core-embed/youtube {"url":"https://www.youtube.com/watch?v=x","type":"video","providerNameSlug":"youtube"} -->\n<figure class="wp-block-embed-youtube wp-block-embed is-type-video is-provider-youtube"><div class="wp-block-embed__wrapper">\nhttps://www.youtube.com/watch?v=x\n</div></figure>\n<!-- /wp:core-embed/youtube -->',
	'a block whose type is not registered':
		'<!-- wp:acme/notice {"tone":"warning"} -->\n<div class="wp-block-acme-notice">Keep me</div>\n<!-- /wp:acme/notice -->',
};

/**
 * The content the editor would save for a post that is opened with
 * collaboration on, without the lasting block ids.
 *
 * @param content The post's saved content.
 * @return The content.
 */
function openedAndSaved( content: string ): string {
	const blocks = createEditorBlockBuilder( {
		ids: createBlockIdentityTable(),
		richTextFields,
		rawContent,
		savedMarkup,
		withAttributeDefaults,
	} ).build( firstDocument( content ) );

	return serialize( blocks as Block[] )
		.replace( / \{"metadata":\{"syncId":"[^"]+"\}\}/g, '' )
		.replace( /,"metadata":\{"syncId":"[^"]+"\}/g, '' )
		.replace( /"metadata":\{"syncId":"[^"]+"\},/g, '' );
}

describe( 'known defect: older saved content opened with collaboration on', () => {
	withCoreBlocks();

	it.failing.each( Object.keys( OLDER ) )(
		'is saved again as the editor alone saves it: %s',
		( name ) => {
			const content = OLDER[ name ];

			expect( openedAndSaved( content ) ).toBe(
				// The parser logs each block it brings to the current
				// form. That is not what is tested here.
				serialize(
					parse( content, { __unstableSkipMigrationLogs: true } )
				)
			);
		}
	);
} );
