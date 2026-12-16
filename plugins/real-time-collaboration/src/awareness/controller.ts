/**
 * The slow-awareness controller: for the post being edited, run the
 * publisher on the sync channel and feed peers' blocks into the store.
 */

/**
 * WordPress dependencies
 */
import { dispatch } from '@wordpress/data';

/**
 * Internal dependencies
 */
import type { BlockTreeReader } from './block-id';
import {
	createSyncChannel,
	suppressRealtimeSelection,
} from './channels/sync-channel';
import type { AwarenessHost } from './channels/sync-channel';
import { createPresencePublisher } from './publisher';
import { selectStore, withPostAwareness } from './post-awareness';
import { store } from './store';
import type { SlowAwarenessSettings } from './types';

/**
 * Starts slow awareness for the editor on this page, as soon as the post's
 * presence object is there, and runs until stopped.
 *
 * @param settings The mode settings (interval).
 * @return A stop function.
 */
export function startSlowAwareness(
	settings: SlowAwarenessSettings
): () => void {
	return withPostAwareness( ( awareness ) => {
		const reader = selectStore< BlockTreeReader >( 'core/block-editor' );

		if ( ! reader ) {
			return () => {};
		}

		return startSession( settings, awareness, reader );
	} );
}

function startSession(
	settings: SlowAwarenessSettings,
	awareness: AwarenessHost,
	reader: BlockTreeReader
): () => void {
	const { setPeers: onPeers, reset } = dispatch( store );

	// Slow awareness replaces live cursors with block presence.
	const restoreSelection = suppressRealtimeSelection( awareness );
	const channel = createSyncChannel( { awareness, onPeers } );
	const publisher = createPresencePublisher( {
		reader,
		intervalMs: settings.intervalMs,
		onPublish: channel.publish,
	} );

	channel.start();
	publisher.start();

	return () => {
		publisher.stop();
		channel.stop();
		restoreSelection();
		reset();
	};
}
