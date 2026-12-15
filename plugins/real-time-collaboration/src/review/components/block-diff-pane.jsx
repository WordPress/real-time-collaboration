// @ts-nocheck -- Plain JavaScript. The review components are not type-checked.
import { Disabled } from '@wordpress/components';
import { BlockEditorProvider, BlockList } from '@wordpress/block-editor';
import {
	useRevisionDiffBlocks,
	RevisionDiffResources,
	hasBlockDiff,
} from '../revisions-diff';
import PlainTextDiff, { textByBlock } from './plain-text-diff';
import { ReviewSurface } from './review-surface';

const PANE_EDITOR_SETTINGS = {
	// Read-only rendering: no appenders or inserters.
	templateLock: 'all',
};

/**
 * The document-level resources the panes' diff highlighting depends on:
 * the diff CSS, the SVG filter the removed styles reference by id, and the
 * visually hidden descriptions the diff marks point at via
 * `aria-describedby`. The revisions canvas injects the same resources into
 * its iframe. A dialog renders this component once instead, since the
 * admin stylesheet does not carry them.
 *
 * Renders nothing when the editor does not export its revision comparison:
 * the panes then show a text comparison that needs none of this.
 *
 * @return {?JSX.Element} The style tag, filter, and descriptions.
 */
export function BlockDiffResources() {
	if ( ! hasBlockDiff ) {
		return null;
	}

	return <RevisionDiffResources />;
}

/**
 * One version rendered as real blocks, diffed against the base version
 * with the revisions diff system. Only rendered when the editor exports
 * that system (see BlockDiffPane).
 *
 * @param {Object} props
 * @param {string} props.content     Serialized blocks of this version.
 * @param {string} props.baseContent Serialized blocks of the base version.
 */
function RenderedBlockDiff( { content, baseContent } ) {
	const blocks = useRevisionDiffBlocks( content, baseContent );

	return (
		<ReviewSurface>
			<BlockEditorProvider
				value={ blocks }
				settings={ PANE_EDITOR_SETTINGS }
			>
				<Disabled>
					<BlockList renderAppender={ false } />
				</Disabled>
			</BlockEditorProvider>
		</ReviewSurface>
	);
}

/**
 * A read-only pane rendering one version of some block content, diffed
 * against a base version with the revisions diff system: real rendered
 * blocks, block-level added/removed/modified markers, and inline ins/del
 * highlighting inside rich text. The blocks live in their own store and
 * are not editable, so nothing here can reach the document.
 *
 * The host must render {@link BlockDiffResources} once in the same
 * document for the highlighting to be visible.
 *
 * When the editor does not export the revisions diff system (a standalone
 * Gutenberg without the bundled copy's addition), the pane shows the same
 * comparison as plain text instead: this version's text, one line per
 * block, with the words added to and removed from the base marked.
 *
 * @param {Object} props
 * @param {string} props.content     Serialized blocks of this version.
 * @param {string} props.baseContent Serialized blocks of the base version
 *                                   the diff is computed against.
 */
export default function BlockDiffPane( { content, baseContent } ) {
	let diff = (
		<PlainTextDiff
			from={ textByBlock( baseContent ) }
			to={ textByBlock( content ) }
		/>
	);
	if ( hasBlockDiff ) {
		diff = (
			<RenderedBlockDiff
				content={ content }
				baseContent={ baseContent }
			/>
		);
	}

	return <div className="wp-rtc-review-block-diff">{ diff }</div>;
}
