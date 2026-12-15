/**
 * The revisions block differ, unlocked ONCE from `@wordpress/editor`'s
 * private APIs and re-exported for the review components. Every review
 * component imports these names from here, never from the subtree by
 * relative path. The names are the one change the bundled Gutenberg
 * carries on top of its pin (see AGENTS.md, "The gutenberg/ subtree").
 *
 * A standalone Gutenberg wins over the bundled one, and it does not carry
 * that change: every name below is then undefined. A component must check
 * `hasBlockDiff` or `hasCodeDiff` before it uses a name, and show the
 * plain text comparison (components/plain-text-diff.jsx) when the answer
 * is no.
 */

/**
 * WordPress dependencies
 */
// eslint-disable-next-line import/no-unresolved -- Provided at runtime as wp.editor.
import { privateApis } from '@wordpress/editor';

/**
 * Internal dependencies
 */
import { unlockEditor } from '../editor/lock-unlock';

const api = unlockEditor( privateApis );

/** Diffs two serialized block lists, registering the diff formats while mounted. */
export const useRevisionDiffBlocks = api.useRevisionDiffBlocks;
/** The styles, removed-block filter and descriptions diffed blocks need. */
export const RevisionDiffResources = api.RevisionDiffResources;
/** The presentational line-by-line code diff. */
export const RevisionsCodeDiff = api.RevisionsCodeDiff;

/**
 * Whether the editor exports everything the block panes need. The panes
 * use both names together, so one missing name means neither can be used.
 */
export const hasBlockDiff: boolean =
	undefined !== useRevisionDiffBlocks && undefined !== RevisionDiffResources;

/** Whether the editor exports the line-by-line code diff. */
export const hasCodeDiff: boolean = undefined !== RevisionsCodeDiff;
