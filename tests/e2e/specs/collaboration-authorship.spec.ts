/**
 * External dependencies
 */
import { spawnSync } from 'node:child_process';
import path from 'node:path';
import type { Page } from '@playwright/test';

/**
 * Internal dependencies
 */
import { test, expect } from '../config/collaboration-fixtures';
import { SECOND_USER } from '../config/collaboration-utils';

/**
 * Each revision saved while two people edit a post carries a record of
 * who wrote what (docs/attribution.md). The record is written on the
 * server and no browser receives it, so the test reads it with
 * `wp eval`.
 */
const ENGINES = [ 'intent-log' ] as const;

const SAVED_PARAGRAPH =
	'<!-- wp:paragraph -->\n<p>Saved paragraph</p>\n<!-- /wp:paragraph -->';

// Playwright transpiles this file as CommonJS (no import.meta).
const CHECKOUT = path.resolve( __dirname, '../../..' );

interface Run {
	len: number;
	by: number;
	new?: boolean;
}

interface RevisionRecord {
	seq: number;
	exact: boolean;
	blocks: Record< string, { fields: { content: Run[] } } >;
	removed: Array< {
		len?: number;
		wroteBy?: number;
		removedBy: number;
	} >;
}

/**
 * Reads the record of the post's newest revision that has one.
 *
 * @param postId The post.
 * @return The record.
 */
function readRecord( postId: number ): RevisionRecord {
	// The newest revision comes first. The JSON is the record as
	// wp_rtc_get_revision_authorship() gives it.
	const code = `
		$ids = wp_get_post_revisions( ${ postId }, array( 'fields' => 'ids', 'check_enabled' => false ) );
		foreach ( $ids as $id ) {
			$record = wp_rtc_get_revision_authorship( (int) $id );
			if ( null !== $record ) {
				echo WP_RTC_Revision_Authorship::encode( $record, 0, false );
				break;
			}
		}
	`;
	const { status, stdout, stderr } = spawnSync(
		'npx',
		[
			'@wordpress/env',
			'--config',
			'.wp-env.tests.json',
			'run',
			'cli',
			'wp',
			'eval',
			code.replace( /\s+/g, ' ' ).trim(),
		],
		{ cwd: CHECKOUT, encoding: 'utf8' }
	);

	if ( 0 !== status || ! stdout.includes( '{' ) ) {
		throw new Error( `Could not read the record: ${ stderr }` );
	}

	return JSON.parse( stdout.slice( stdout.indexOf( '{' ) ) );
}

/**
 * The units each user wrote in the post's first block.
 *
 * @param record  The record.
 * @param onlyNew Count only what was added in this revision.
 * @return The units by user id.
 */
function unitsByUser(
	record: RevisionRecord,
	onlyNew = false
): Record< number, number > {
	const units: Record< number, number > = {};
	const [ block ] = Object.values( record.blocks );

	for ( const run of block.fields.content ) {
		if ( onlyNew && ! run.new ) {
			continue;
		}

		units[ run.by ] = ( units[ run.by ] ?? 0 ) + run.len;
	}

	return units;
}

/**
 * Saves the draft and gives the body of the save request.
 *
 * @param page   The page.
 * @param postId The post.
 * @param save   Presses the save button.
 * @return The request's body.
 */
async function saveAndReadRequest(
	page: Page,
	postId: number,
	save: () => Promise< void >
): Promise< Record< string, unknown > > {
	const isSave = ( url: string, method: string ) => {
		const decoded = decodeURIComponent( url );

		return (
			'POST' === method &&
			decoded.includes( `/wp/v2/posts/${ postId }` ) &&
			! decoded.includes( 'autosaves' )
		);
	};
	const request = page.waitForRequest( ( candidate ) =>
		isSave( candidate.url(), candidate.method() )
	);
	const response = page.waitForResponse( ( candidate ) =>
		isSave( candidate.url(), candidate.request().method() )
	);

	await save();
	await response;

	return ( await request ).postDataJSON();
}

for ( const engine of ENGINES ) {
	test.describe( `Who wrote what (${ engine }) @engine-${ engine }`, () => {
		test( 'a revision names who wrote, added and removed the text', async ( {
			collaborationUtils,
			editor,
			page,
			requestUtils,
		} ) => {
			test.setTimeout( 120_000 );

			const post = await requestUtils.createPost( {
				title: 'Who wrote what',
				status: 'draft',
				content: SAVED_PARAGRAPH,
				date_gmt: new Date().toISOString(),
			} );
			const me = await requestUtils.rest< { id: number } >( {
				path: '/wp/v2/users/me',
			} );
			const others = await requestUtils.rest< Array< { id: number } > >( {
				path: '/wp/v2/users',
				params: { search: SECOND_USER.username, context: 'edit' },
			} );
			const ana = me.id;
			const ben = others[ 0 ].id;

			await collaborationUtils.openCollaborativeSession( post.id );
			const { editor2, page2 } = collaborationUtils;
			const paragraph = editor.canvas.getByRole( 'document', {
				name: 'Block: Paragraph',
			} );
			const paragraph2 = editor2.canvas.getByRole( 'document', {
				name: 'Block: Paragraph',
			} );

			// Ana types, and saves.
			await paragraph.click();
			await page.keyboard.press( 'End' );
			await page.keyboard.type( ' alpha' );
			await expect( paragraph2 ).toHaveText( 'Saved paragraph alpha' );

			const firstSave = await saveAndReadRequest( page, post.id, () =>
				editor.saveDraft()
			);

			// The tab names the position its content is at.
			expect( firstSave.collaboration_seq ).toEqual(
				expect.any( Number )
			);

			const first = readRecord( post.id );
			expect( first.exact ).toBe( true );
			expect( unitsByUser( first ) ).toEqual( {
				0: 'Saved paragraph'.length,
				[ ana ]: ' alpha'.length,
			} );
			expect( unitsByUser( first, true ) ).toEqual( {
				[ ana ]: ' alpha'.length,
			} );
			expect( first.removed ).toEqual( [] );

			// Ben removes three of Ana's letters, types his own, and
			// saves.
			await paragraph2.click();
			await page2.keyboard.press( 'End' );
			await page2.keyboard.press( 'Backspace' );
			await page2.keyboard.press( 'Backspace' );
			await page2.keyboard.press( 'Backspace' );
			await page2.keyboard.type( ' beta' );
			await expect( paragraph ).toHaveText( 'Saved paragraph al beta' );

			const secondSave = await saveAndReadRequest( page2, post.id, () =>
				editor2.saveDraft()
			);

			expect( secondSave.collaboration_seq ).toEqual(
				expect.any( Number )
			);

			const second = readRecord( post.id );
			expect( second.exact ).toBe( true );
			expect( second.seq ).toBeGreaterThan( first.seq );

			// Who wrote each letter of the saved text.
			expect( unitsByUser( second ) ).toEqual( {
				0: 'Saved paragraph'.length,
				[ ana ]: ' al'.length,
				[ ben ]: ' beta'.length,
			} );
			// What this revision added: Ben's word only. Ana's letters
			// were new in the revision before.
			expect( unitsByUser( second, true ) ).toEqual( {
				[ ben ]: ' beta'.length,
			} );
			// What this revision removed: three letters Ana wrote, and
			// Ben removed them.
			expect(
				second.removed.map( ( entry ) => [
					entry.wroteBy,
					entry.removedBy,
				] )
			).toEqual( second.removed.map( () => [ ana, ben ] ) );
			expect(
				second.removed.reduce(
					( sum, entry ) => sum + ( entry.len ?? 0 ),
					0
				)
			).toBe( 'pha'.length );
		} );
	} );
}
