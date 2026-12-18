<?php
/**
 * WP_RTC_Authorship_CLI_Command class
 *
 * @package WPRealTimeCollaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_RTC_Authorship_CLI_Command' ) && defined( 'WP_CLI' ) && WP_CLI ) {

	/**
	 * Shows who wrote what in a revision of a post, from the record that
	 * is saved with the revision (see WP_RTC_Revision_Authorship).
	 *
	 * Always registered under WP-CLI, like the storage commands: a site
	 * needs it to read its own records.
	 *
	 * @since n.e.x.t
	 */
	final class WP_RTC_Authorship_CLI_Command {

		/**
		 * Shows who wrote what in a revision of a post.
		 *
		 * Without --revision, the newest revision that has a record is
		 * shown.
		 *
		 * ## OPTIONS
		 *
		 * <post>
		 * : The post's ID.
		 *
		 * [--revision=<id>]
		 * : The revision's ID.
		 *
		 * [--format=<format>]
		 * : Output format: table (default), csv, yaml, or json (the whole
		 * record as it is stored).
		 *
		 * ## EXAMPLES
		 *
		 *     wp collaboration authorship show 123
		 *     wp collaboration authorship show 123 --revision=4521
		 *     wp collaboration authorship show 123 --format=json
		 *
		 * @since n.e.x.t
		 *
		 * @param array $args       Positional arguments: the post ID.
		 * @param array $assoc_args Named arguments.
		 * @return void
		 */
		public function show( $args, $assoc_args ) {
			$post_id = (int) $args[0];
			if ( ! get_post( $post_id ) instanceof WP_Post ) {
				WP_CLI::error( "There is no post {$post_id}." );
			}

			$revision_id = 0;
			$record      = null;
			if ( isset( $assoc_args['revision'] ) ) {
				$revision_id = (int) $assoc_args['revision'];
				$revision    = get_post( $revision_id );
				if ( ! $revision instanceof WP_Post || 'revision' !== $revision->post_type || (int) $revision->post_parent !== $post_id ) {
					WP_CLI::error( "{$revision_id} is not a revision of post {$post_id}." );
				}
				$record = WP_RTC_Revision_Authorship::get( $revision_id );
			} else {
				$revision_ids = wp_get_post_revisions(
					$post_id,
					array(
						'fields'        => 'ids',
						'check_enabled' => false,
					)
				);
				foreach ( $revision_ids as $candidate ) {
					$record = WP_RTC_Revision_Authorship::get( (int) $candidate );
					if ( null !== $record ) {
						$revision_id = (int) $candidate;
						break;
					}
				}
			}
			if ( null === $record ) {
				WP_CLI::error( 'No authorship record found. A revision gets one when it is saved while the post has a collaborative editing session.' );
			}

			$format = $assoc_args['format'] ?? 'table';
			if ( 'json' === $format ) {
				WP_CLI::log( (string) WP_RTC_Revision_Authorship::encode( $record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
				return;
			}

			$revision = get_post( $revision_id );
			$saver    = get_userdata( (int) $revision->post_author );
			$saved_by = '(unknown)';
			if ( $saver instanceof WP_User ) {
				$saved_by = $saver->user_login;
			}
			WP_CLI::log( "Revision {$revision_id}, saved by {$saved_by}, {$revision->post_date}" );
			if ( isset( $record['restoredFrom'] ) ) {
				WP_CLI::log( 'Restored from revision ' . (int) $record['restoredFrom'] . '.' );
			}
			if ( empty( $record['exact'] ) ) {
				WP_CLI::log( 'This save did not name the content it was made from, so its changes are credited to the user who saved.' );
			}
			if ( isset( $record['changes'] ) && false === $record['changes'] ) {
				WP_CLI::log( 'What was added and removed is not known for this revision.' );
			}

			$summary = WP_RTC_Revision_Authorship::summarize( $record );
			$total   = 0;
			foreach ( $summary as $numbers ) {
				$total += $numbers['wrote'];
			}

			$items = array();
			foreach ( $summary as $user_id => $numbers ) {
				$name = '(unknown)';
				if ( $user_id > 0 ) {
					$user = get_userdata( $user_id );
					$name = '(deleted user ' . $user_id . ')';
					if ( $user instanceof WP_User ) {
						$name = $user->user_login;
					}
				}
				$share = 0;
				if ( $total > 0 ) {
					$share = (int) round( 100 * $numbers['wrote'] / $total );
				}
				$items[] = array(
					'user'               => $name,
					'wrote'              => $share . '%',
					'added'              => $numbers['added'],
					'removed'            => $numbers['removed'],
					'blocks added'       => $numbers['blocks_added'],
					'attributes changed' => $numbers['attributes_changed'],
				);
			}

			WP_CLI\Utils\format_items( $format, $items, array( 'user', 'wrote', 'added', 'removed', 'blocks added', 'attributes changed' ) );
		}
	}

	WP_CLI::add_command( 'collaboration authorship', 'WP_RTC_Authorship_CLI_Command' );
}
