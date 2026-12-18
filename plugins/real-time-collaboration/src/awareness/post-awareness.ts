/**
 * The post this editor page has open, and its presence object.
 */

/**
 * WordPress dependencies
 */
import { select, subscribe } from '@wordpress/data';

/**
 * Internal dependencies
 */
import type { AwarenessHost } from './channels/sync-channel';
import { getRegisteredAwareness, onAwarenessRegistered } from './registry';

interface EditorStoreSelectors {
	getCurrentPostId: () => number | string | null | undefined;
	getCurrentPostType: () => string | null | undefined;
}

/** The post being edited, named the way the rooms name it. */
export interface CurrentPost {
	/** For example `postType/post`. */
	objectType: string;
	objectId: string;
}

/**
 * A registered store's selectors, narrowed to the slice a caller reads
 * (`select` types a store named by text as an open record).
 *
 * @param name Store name.
 * @return The selectors, or undefined before the store is registered.
 */
export function selectStore< Selectors >(
	name: string
): Selectors | undefined {
	return select( name ) as Selectors | undefined;
}

/**
 * Reads which post the editor has open.
 *
 * @return The post, or null before the editor knows it.
 */
export function getCurrentPost(): CurrentPost | null {
	const editor = selectStore< EditorStoreSelectors >( 'core/editor' );
	const postId = editor?.getCurrentPostId();
	const postType = editor?.getCurrentPostType();

	if ( ! postId || ! postType ) {
		return null;
	}

	return {
		objectType: `postType/${ postType }`,
		objectId: String( postId ),
	};
}

/**
 * Waits until the editor knows its post and the engine has made the
 * post's presence object, then starts something with it, once.
 *
 * @param start Gets the presence object. Returns its own stop function.
 * @return Stops it, or the waiting.
 */
export function withPostAwareness(
	start: ( awareness: AwarenessHost ) => () => void
): () => void {
	let stopped = false;
	let stopStarted: ( () => void ) | null = null;

	function tryStart(): void {
		if ( stopped || stopStarted || ! select( 'core/block-editor' ) ) {
			return;
		}

		const post = getCurrentPost();
		const awareness =
			post && getRegisteredAwareness( post.objectType, post.objectId );

		if ( awareness ) {
			stopStarted = start( awareness );
		}
	}

	const unsubscribeEditor = subscribe( tryStart, 'core/editor' );
	const unsubscribeRegistry = onAwarenessRegistered( tryStart );

	tryStart();

	return () => {
		stopped = true;
		unsubscribeEditor();
		unsubscribeRegistry();
		stopStarted?.();
		stopStarted = null;
	};
}
