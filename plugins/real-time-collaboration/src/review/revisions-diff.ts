/**
 * The editor's revision comparison, unlocked once from `@wordpress/editor`'s private APIs for the review components.
 *
 * A standalone Gutenberg lacks these names, so check `hasBlockDiff` or `hasCodeDiff` first and fall back to the plain text comparison.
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
