/**
 * External dependencies
 */
import type { Page } from '@playwright/test';

/**
 * Internal dependencies
 */
import { test, expect } from '../config/collaboration-fixtures';

/**
 * A post that was saved outside a collaboration session: written with
 * collaboration off, or by the REST API, WP-CLI or an import. The first
 * time it is opened with collaboration on, the server builds the shared
 * document from the saved content, and the editor's blocks are built from
 * that document. Opening the post must change nothing in it.
 */
const ENGINES = [ 'intent-log' ] as const;

/*
 * One block of each kind that reads something from its markup: an
 * address, a caption, rows, a link. The media addresses are on the site
 * itself, so no request leaves it.
 */
const SAVED: Record< string, string > = {
	image: '<!-- wp:image -->\n<figure class="wp-block-image"><img src="/wp-includes/images/w-logo-blue.png" alt="A photo"/><figcaption class="wp-element-caption">Image caption</figcaption></figure>\n<!-- /wp:image -->',
	gallery:
		'<!-- wp:gallery {"linkTo":"none"} -->\n<figure class="wp-block-gallery has-nested-images columns-default is-cropped"><!-- wp:image -->\n<figure class="wp-block-image"><img src="/wp-includes/images/w-logo-blue.png" alt="one"/></figure>\n<!-- /wp:image -->\n\n<!-- wp:image -->\n<figure class="wp-block-image"><img src="/wp-includes/images/w-logo-blue.png" alt="two"/></figure>\n<!-- /wp:image --></figure>\n<!-- /wp:gallery -->',
	table: '<!-- wp:table -->\n<figure class="wp-block-table"><table class="has-fixed-layout"><tbody><tr><td>a1</td><td>b1</td></tr><tr><td>a2</td><td>b2</td></tr></tbody></table><figcaption class="wp-element-caption">Table caption</figcaption></figure>\n<!-- /wp:table -->',
	buttons:
		'<!-- wp:buttons -->\n<div class="wp-block-buttons"><!-- wp:button -->\n<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.com/go">Click me</a></div>\n<!-- /wp:button --></div>\n<!-- /wp:buttons -->',
	video: '<!-- wp:video -->\n<figure class="wp-block-video"><video controls src="/wp-content/uploads/none.mp4"></video><figcaption class="wp-element-caption">Video caption</figcaption></figure>\n<!-- /wp:video -->',
	audio: '<!-- wp:audio -->\n<figure class="wp-block-audio"><audio controls src="/wp-content/uploads/none.mp3"></audio></figure>\n<!-- /wp:audio -->',
	file: '<!-- wp:file {"href":"/wp-content/uploads/none.pdf"} -->\n<div class="wp-block-file"><a href="/wp-content/uploads/none.pdf">A file</a><a href="/wp-content/uploads/none.pdf" class="wp-block-file__button wp-element-button" download>Download</a></div>\n<!-- /wp:file -->',
	'media and text':
		'<!-- wp:media-text {"mediaType":"image"} -->\n<div class="wp-block-media-text is-stacked-on-mobile"><figure class="wp-block-media-text__media"><img src="/wp-includes/images/w-logo-blue.png" alt="media"/></figure><div class="wp-block-media-text__content"><!-- wp:paragraph -->\n<p>Beside media</p>\n<!-- /wp:paragraph --></div></div>\n<!-- /wp:media-text -->',
	shortcode:
		'<!-- wp:shortcode -->\n[gallery ids="1,2"]\n<!-- /wp:shortcode -->',
	pullquote:
		'<!-- wp:pullquote -->\n<figure class="wp-block-pullquote"><blockquote><p>Pulled</p><cite>Cite</cite></blockquote></figure>\n<!-- /wp:pullquote -->',
	quote: '<!-- wp:quote -->\n<blockquote class="wp-block-quote"><!-- wp:paragraph -->\n<p>Quoted</p>\n<!-- /wp:paragraph --><cite>Someone</cite></blockquote>\n<!-- /wp:quote -->',
	details:
		'<!-- wp:details -->\n<details class="wp-block-details"><summary>Summary text</summary><!-- wp:paragraph -->\n<p>Hidden</p>\n<!-- /wp:paragraph --></details>\n<!-- /wp:details -->',
	code: '<!-- wp:code -->\n<pre class="wp-block-code"><code>const a = 1 &lt; 2;</code></pre>\n<!-- /wp:code -->',
	'custom HTML':
		'<!-- wp:html -->\n<div class="x">Raw <em>html</em></div>\n<!-- /wp:html -->',
	heading:
		'<!-- wp:heading -->\n<h2 class="wp-block-heading" id="the-anchor">A heading</h2>\n<!-- /wp:heading -->',
	paragraph:
		'<!-- wp:paragraph -->\n<p>Plain text</p>\n<!-- /wp:paragraph -->',
};

const CONTENT = Object.values( SAVED ).join( '\n\n' );

/**
 * Waits until the editor's blocks came from the shared document: each
 * then carries its lasting id.
 *
 * @param page The page.
 */
async function waitForSharedBlocks( page: Page ) {
	await expect
		.poll(
			() =>
				page.evaluate( () => {
					const blocks = ( window as any ).wp.data
						.select( 'core/block-editor' )
						.getBlocks();

					return (
						blocks.length > 0 &&
						blocks.every(
							( block: any ) =>
								!! block.attributes.metadata?.syncId
						)
					);
				} ),
			{ timeout: 15000 }
		)
		.toBe( true );
}

/**
 * Writes content the way the editor of this page writes it, without the
 * lasting block ids.
 *
 * @param page    The page.
 * @param content Saved content, or nothing for the editor's own blocks.
 * @return The content.
 */
async function asTheEditorSaves( page: Page, content?: string ) {
	return page.evaluate( ( saved ) => {
		const { blocks, data } = ( window as any ).wp;
		const written = blocks.serialize(
			undefined === saved
				? data.select( 'core/block-editor' ).getBlocks()
				: blocks.parse( saved )
		);

		return written
			.replace( / \{"metadata":\{"syncId":"[^"]+"\}\}/g, '' )
			.replace( /,"metadata":\{"syncId":"[^"]+"\}/g, '' )
			.replace( /"metadata":\{"syncId":"[^"]+"\},/g, '' );
	}, content );
}

for ( const engine of ENGINES ) {
	test.describe( `A post saved outside a session (${ engine }) @engine-${ engine }`, () => {
		test( 'opens with every block as it was saved', async ( {
			collaborationUtils,
			page,
			requestUtils,
		} ) => {
			const post = await requestUtils.createPost( {
				title: 'Saved outside a session: open',
				status: 'draft',
				content: CONTENT,
				date_gmt: new Date().toISOString(),
			} );

			await collaborationUtils.openPost( post.id );
			await waitForSharedBlocks( page );
			// The first write is done. Give a late one the time to show.
			await page.waitForTimeout( 1000 );

			expect( await asTheEditorSaves( page ) ).toBe(
				await asTheEditorSaves( page, CONTENT )
			);
			expect(
				await page.evaluate( () =>
					( window as any ).wp.data
						.select( 'core/editor' )
						.isEditedPostDirty()
				)
			).toBe( false );
		} );

		test( 'stores every block again after an edit and a save', async ( {
			collaborationUtils,
			editor,
			page,
			requestUtils,
		} ) => {
			const post = await requestUtils.createPost( {
				title: 'Saved outside a session: save',
				status: 'draft',
				content: CONTENT,
				date_gmt: new Date().toISOString(),
			} );

			await collaborationUtils.openPost( post.id );
			await waitForSharedBlocks( page );

			await editor.canvas
				.getByRole( 'document', { name: 'Block: Paragraph' } )
				.filter( { hasText: 'Plain text' } )
				.click();
			await page.keyboard.press( 'End' );
			await page.keyboard.type( '!' );

			const saved = page.waitForResponse(
				( response ) =>
					decodeURIComponent( response.url() ).includes(
						`/wp/v2/posts/${ post.id }`
					) && 'POST' === response.request().method()
			);
			await editor.saveDraft();
			await saved;

			const stored = await requestUtils.rest< {
				content: { raw: string };
			} >( {
				path: `/wp/v2/posts/${ post.id }`,
				params: { context: 'edit' },
			} );

			expect( await asTheEditorSaves( page, stored.content.raw ) ).toBe(
				await asTheEditorSaves(
					page,
					CONTENT.replace( 'Plain text', 'Plain text!' )
				)
			);
		} );

		test( 'shows a second person the same blocks, and a caption the first one types', async ( {
			collaborationUtils,
			editor,
			page,
			requestUtils,
		} ) => {
			const post = await requestUtils.createPost( {
				title: 'Saved outside a session: two people',
				status: 'draft',
				content: CONTENT,
				date_gmt: new Date().toISOString(),
			} );

			await collaborationUtils.openCollaborativeSession( post.id );

			const page2 = collaborationUtils.getPage( 0 );

			await waitForSharedBlocks( page );
			await waitForSharedBlocks( page2 );

			expect( await asTheEditorSaves( page2 ) ).toBe(
				await asTheEditorSaves( page2, CONTENT )
			);

			// The image's caption: a text the shared document did not
			// hold by itself before this edit.
			await editor.canvas
				.locator( '[data-type="core/image"] figcaption' )
				.first()
				.click();
			await page.keyboard.press( 'End' );
			await page.keyboard.type( ' typed' );

			const expected = await asTheEditorSaves(
				page,
				CONTENT.replace( 'Image caption', 'Image caption typed' )
			);

			await expect
				.poll( () => asTheEditorSaves( page2 ), { timeout: 15000 } )
				.toBe( expected );
			expect( await asTheEditorSaves( page ) ).toBe( expected );
		} );
	} );
}
