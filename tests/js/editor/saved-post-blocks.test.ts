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
import type { EditorBlock } from '../../../plugins/real-time-collaboration/src/editor/gutenberg-contract';
import { createBlockIdentityTable } from '../../../plugins/real-time-collaboration/src/editor/identity';
import { serializeAttribute } from '../../../plugins/real-time-collaboration/src/engines/intent-log-bridge';
import type { EngineDocument } from '../../../plugins/real-time-collaboration/src/engines/intent-log/engine-types';
import { withCoreBlocks } from './core-blocks';
import { firstDocument } from './first-document';

/*
 * A post that was saved outside a collaboration session: written with
 * collaboration off, or by the REST API, WP-CLI or an import.
 *
 * The server builds the room's first document from the saved content
 * without knowing any block type. The editor's blocks are then built from
 * that document. Opening the post must change nothing in it, so each
 * block built here has to equal the block the editor's own parser makes
 * from the same content.
 */

const SAVED: Record< string, string > = {
	paragraph:
		'<!-- wp:paragraph -->\n<p>Plain <strong>bold</strong> <a href="https://example.com/?a=1&amp;b=2">link</a></p>\n<!-- /wp:paragraph -->',
	'paragraph with inline formats':
		'<!-- wp:paragraph -->\n<p>Sup<sup>2</sup> and <code>code</code> and <mark class="has-inline-color" style="background-color:#fcb900">mark</mark></p>\n<!-- /wp:paragraph -->',
	'heading with an anchor':
		'<!-- wp:heading {"level":3} -->\n<h3 class="wp-block-heading" id="the-anchor">A heading</h3>\n<!-- /wp:heading -->',
	list: '<!-- wp:list -->\n<ul class="wp-block-list"><!-- wp:list-item -->\n<li>One</li>\n<!-- /wp:list-item -->\n\n<!-- wp:list-item -->\n<li>Two</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->',
	quote: '<!-- wp:quote -->\n<blockquote class="wp-block-quote"><!-- wp:paragraph -->\n<p>Quoted</p>\n<!-- /wp:paragraph --><cite>Someone</cite></blockquote>\n<!-- /wp:quote -->',
	pullquote:
		'<!-- wp:pullquote -->\n<figure class="wp-block-pullquote"><blockquote><p>Pulled</p><cite>Cite</cite></blockquote></figure>\n<!-- /wp:pullquote -->',
	code: '<!-- wp:code -->\n<pre class="wp-block-code"><code>const a = 1 &lt; 2;</code></pre>\n<!-- /wp:code -->',
	preformatted:
		'<!-- wp:preformatted -->\n<pre class="wp-block-preformatted">Pre  formatted</pre>\n<!-- /wp:preformatted -->',
	verse: '<!-- wp:verse -->\n<pre class="wp-block-verse">A verse<br>line two</pre>\n<!-- /wp:verse -->',
	table: '<!-- wp:table -->\n<figure class="wp-block-table"><table class="has-fixed-layout"><tbody><tr><td>a1</td><td>b1</td></tr><tr><td>a2</td><td>b2</td></tr></tbody></table><figcaption class="wp-element-caption">Table caption</figcaption></figure>\n<!-- /wp:table -->',
	image: '<!-- wp:image -->\n<figure class="wp-block-image"><img src="https://example.com/photo.jpg" alt="A photo"/><figcaption class="wp-element-caption">Image caption</figcaption></figure>\n<!-- /wp:image -->',
	'image with a link':
		'<!-- wp:image {"linkDestination":"custom"} -->\n<figure class="wp-block-image"><a href="https://example.com/to" target="_blank" rel="noreferrer noopener"><img src="https://example.com/photo.jpg" alt=""/></a></figure>\n<!-- /wp:image -->',
	gallery:
		'<!-- wp:gallery {"linkTo":"none"} -->\n<figure class="wp-block-gallery has-nested-images columns-default is-cropped"><!-- wp:image -->\n<figure class="wp-block-image"><img src="https://example.com/1.jpg" alt="one"/></figure>\n<!-- /wp:image -->\n\n<!-- wp:image -->\n<figure class="wp-block-image"><img src="https://example.com/2.jpg" alt="two"/></figure>\n<!-- /wp:image --><figcaption class="blocks-gallery-caption wp-element-caption">Gallery caption</figcaption></figure>\n<!-- /wp:gallery -->',
	buttons:
		'<!-- wp:buttons -->\n<div class="wp-block-buttons"><!-- wp:button -->\n<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.com/go">Click me</a></div>\n<!-- /wp:button --></div>\n<!-- /wp:buttons -->',
	columns:
		'<!-- wp:columns -->\n<div class="wp-block-columns"><!-- wp:column -->\n<div class="wp-block-column"><!-- wp:paragraph -->\n<p>Left</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:column -->\n\n<!-- wp:column -->\n<div class="wp-block-column"><!-- wp:paragraph -->\n<p>Right</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:column --></div>\n<!-- /wp:columns -->',
	group: '<!-- wp:group -->\n<div class="wp-block-group"><!-- wp:paragraph -->\n<p>In a group</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:group -->',
	details:
		'<!-- wp:details -->\n<details class="wp-block-details"><summary>Summary text</summary><!-- wp:paragraph -->\n<p>Hidden</p>\n<!-- /wp:paragraph --></details>\n<!-- /wp:details -->',
	separator:
		'<!-- wp:separator -->\n<hr class="wp-block-separator has-alpha-channel-opacity"/>\n<!-- /wp:separator -->',
	spacer: '<!-- wp:spacer {"height":"40px"} -->\n<div style="height:40px" aria-hidden="true" class="wp-block-spacer"></div>\n<!-- /wp:spacer -->',
	embed: '<!-- wp:embed {"url":"https://www.youtube.com/watch?v=dQw4w9WgXcQ","type":"video","providerNameSlug":"youtube"} -->\n<figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube"><div class="wp-block-embed__wrapper">\nhttps://www.youtube.com/watch?v=dQw4w9WgXcQ\n</div><figcaption class="wp-element-caption">Embed caption</figcaption></figure>\n<!-- /wp:embed -->',
	video: '<!-- wp:video -->\n<figure class="wp-block-video"><video controls src="https://example.com/v.mp4"></video><figcaption class="wp-element-caption">Video caption</figcaption></figure>\n<!-- /wp:video -->',
	audio: '<!-- wp:audio -->\n<figure class="wp-block-audio"><audio controls src="https://example.com/a.mp3"></audio></figure>\n<!-- /wp:audio -->',
	file: '<!-- wp:file {"href":"https://example.com/f.pdf"} -->\n<div class="wp-block-file"><a href="https://example.com/f.pdf">A file</a><a href="https://example.com/f.pdf" class="wp-block-file__button wp-element-button" download>Download</a></div>\n<!-- /wp:file -->',
	cover: '<!-- wp:cover {"url":"https://example.com/c.jpg","dimRatio":50} -->\n<div class="wp-block-cover"><img class="wp-block-cover__image-background" alt="" src="https://example.com/c.jpg" data-object-fit="cover"/><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><div class="wp-block-cover__inner-container"><!-- wp:paragraph -->\n<p>On a cover</p>\n<!-- /wp:paragraph --></div></div>\n<!-- /wp:cover -->',
	'media and text':
		'<!-- wp:media-text {"mediaType":"image"} -->\n<div class="wp-block-media-text is-stacked-on-mobile"><figure class="wp-block-media-text__media"><img src="https://example.com/m.jpg" alt="media"/></figure><div class="wp-block-media-text__content"><!-- wp:paragraph -->\n<p>Beside media</p>\n<!-- /wp:paragraph --></div></div>\n<!-- /wp:media-text -->',
	shortcode:
		'<!-- wp:shortcode -->\n[gallery ids="1,2"]\n<!-- /wp:shortcode -->',
	more: '<!-- wp:more -->\n<!--more-->\n<!-- /wp:more -->',
	'custom HTML':
		'<!-- wp:html -->\n<div class="x">Raw <em>html</em></div>\n<!-- /wp:html -->',
	'custom HTML with two elements':
		'<!-- wp:html -->\n<p>One</p><p>Two</p>\n<!-- /wp:html -->',
};

/**
 * Builds the editor's blocks from a document, as the provider does.
 *
 * @param doc The document.
 * @return The blocks.
 */
function buildBlocks( doc: EngineDocument ): EditorBlock[] {
	let next = 0;

	return createEditorBlockBuilder( {
		ids: createBlockIdentityTable(),
		richTextFields,
		rawContent,
		savedMarkup,
		withAttributeDefaults,
		mintClientId: () => `c${ ++next }`,
	} ).build( doc );
}

/**
 * What a block holds, without the ids the editor and the engine give it.
 *
 * @param block The block.
 * @return The name, the attributes as plain values, and the same for the
 *         blocks inside.
 */
function contentOf( block: Block | EditorBlock ): Record< string, unknown > {
	const attributes: Record< string, unknown > = {};

	for ( const [ name, value ] of Object.entries( block.attributes ) ) {
		const plain = serializeAttribute( value );

		if ( undefined !== plain && 'metadata' !== name ) {
			attributes[ name ] = plain;
		}
	}

	return {
		name: block.name,
		attributes,
		innerBlocks: block.innerBlocks.map( contentOf ),
	};
}

/**
 * Removes the lasting block ids from serialized content.
 *
 * @param content The content.
 * @return The content as it is without the ids.
 */
function withoutIds( content: string ): string {
	return content
		.replace( / \{"metadata":\{"syncId":"[^"]+"\}\}/g, '' )
		.replace( /,"metadata":\{"syncId":"[^"]+"\}/g, '' )
		.replace( /"metadata":\{"syncId":"[^"]+"\},/g, '' );
}

describe( 'a post saved outside a collaboration session', () => {
	withCoreBlocks();

	it.each( Object.keys( SAVED ) )(
		'opens with the block the editor parses: %s',
		( name ) => {
			const content = SAVED[ name ];
			const parsed = parse( content );
			const built = buildBlocks( firstDocument( content ) );

			expect( built.map( contentOf ) ).toEqual( parsed.map( contentOf ) );
		}
	);

	it.each( Object.keys( SAVED ) )(
		'is saved again as it was: %s',
		( name ) => {
			const content = SAVED[ name ];
			const built = buildBlocks( firstDocument( content ) );

			expect( withoutIds( serialize( built as Block[] ) ) ).toBe(
				serialize( parse( content ) )
			);
		}
	);
} );
