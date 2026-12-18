<?php
/**
 * Tests for the record of who wrote what inside the intent-log engine:
 * the record at a position of a room, the records stored with
 * checkpoints, and the credit for the writer of an accepted review item.
 *
 * @package WPRealTimeCollaboration
 */

/**
 * @group collaboration
 */
class Tests_Collaboration_WpIntentLogEngineAuthorship extends WP_UnitTestCase {
	/**
	 * User IDs.
	 *
	 * @var int
	 */
	protected static $ana;
	protected static $ben;

	/**
	 * The edits stored so far, as the server stamped them, by room.
	 *
	 * @var array<string, array[]>
	 */
	private $logs = array();

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$ana = $factory->user->create( array( 'role' => 'editor' ) );
		self::$ben = $factory->user->create( array( 'role' => 'editor' ) );
	}

	public static function wpTearDownAfterClass() {
		self::delete_user( self::$ana );
		self::delete_user( self::$ben );
	}

	/**
	 * A new engine, as each request has its own.
	 *
	 * @return WP_Intent_Log_Engine The engine.
	 */
	private static function engine(): WP_Intent_Log_Engine {
		return new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
	}

	/**
	 * Creates a post with one paragraph and returns its id, its room and
	 * the paragraph's id.
	 *
	 * @return array{int, string, string} Post id, room, block id.
	 */
	private function make_room(): array {
		$post_id = self::factory()->post->create(
			array(
				'post_author'  => self::$ana,
				'post_content' => "<!-- wp:paragraph -->\n<p>Hello world</p>\n<!-- /wp:paragraph -->",
			)
		);

		return array( $post_id, 'postType/post:' . $post_id, WP_Intent_Log_Planner::genesis_sync_id( $post_id, 0, array( 0 ) ) );
	}

	/**
	 * Stores one edit as a user's editor tab would, on the newest
	 * document, and returns the server's answer.
	 *
	 * @param string $room    Room.
	 * @param int    $user_id The user.
	 * @param string $type    Edit type.
	 * @param array  $payload Edit payload.
	 * @param array  $extra   More fields of the edit.
	 * @return array The verdict.
	 */
	private function edit( string $room, int $user_id, string $type, array $payload, array $extra = array() ): array {
		wp_set_current_user( $user_id );
		$engine    = self::engine();
		$head      = (int) $engine->head_seq( $room );
		$client_id = 300 + $user_id;
		$intent    = array_merge(
			array(
				'intentId' => wp_generate_uuid4(),
				'baseSeq'  => $head,
				'type'     => $type,
				'payload'  => $payload,
			),
			$extra
		);
		$result    = $engine->handle_updates(
			$room,
			$client_id,
			0,
			array(
				array(
					'type' => WP_Intent_Log_Engine::UPDATE_TYPE_INTENT,
					'data' => wp_json_encode( $intent ),
				),
			),
			array()
		);
		$this->assertIsArray( $result );
		$verdict = $result['verdicts'][0];

		if ( 'applied' === $verdict['status'] ) {
			$intent['authorTabId'] = 'u' . $user_id . 'c' . $client_id;
			$this->logs[ $room ][] = $intent;
		}

		return array_merge( $verdict, array( 'intentId' => $intent['intentId'] ) );
	}

	/**
	 * Types text at the end of the paragraph.
	 *
	 * @param string $room     Room.
	 * @param int    $user_id  The user.
	 * @param string $block_id The paragraph.
	 * @param string $text     The text.
	 */
	private function type( string $room, int $user_id, string $block_id, string $text ): void {
		$doc    = self::engine()->document_at( $room, (int) self::engine()->head_seq( $room ) );
		$length = WP_Intent_Log_Text_Ops::text_length( $doc['root'][0]['fields']['content']['text'] );
		$answer = $this->edit(
			$room,
			$user_id,
			'edit_text',
			array(
				'syncId' => $block_id,
				'field'  => 'content',
				'ops'    => WP_Intent_Log_Text_Ops::change_ops( $length, 0, $text ),
			)
		);
		$this->assertSame( 'applied', $answer['status'] );
	}

	/**
	 * The record a full replay of a room's edits gives, with a clean-up
	 * after the first `$saved_seq` edits when one is given.
	 *
	 * @param array    $genesis   The room's first document.
	 * @param array    $log       Every edit, in order.
	 * @param int|null $saved_seq The saved position, or null.
	 * @return array The record.
	 */
	private static function full_replay( array $genesis, array $log, ?int $saved_seq ): array {
		$record = WP_Intent_Log_Authorship::from_document( $genesis );
		if ( null === $saved_seq ) {
			return WP_Intent_Log_Authorship::replay( $record, $genesis, $log )['record'];
		}
		$first = WP_Intent_Log_Authorship::replay( $record, $genesis, array_slice( $log, 0, $saved_seq ) );

		return WP_Intent_Log_Authorship::replay(
			WP_Intent_Log_Authorship::clean( $first['record'] ),
			$first['doc'],
			array_slice( $log, $saved_seq )
		)['record'];
	}

	public function test_the_record_at_a_position_names_who_typed() {
		list( , $room, $block_id ) = $this->make_room();

		$this->type( $room, self::$ana, $block_id, ' from Ana' );
		$this->type( $room, self::$ben, $block_id, ' and Ben' );

		$record = self::engine()->authorship_at( $room, 2 );
		$this->assertSame(
			array(
				array(
					'len' => 11,
					'by'  => 0,
				),
				array(
					'len' => 9,
					'by'  => self::$ana,
					'new' => true,
				),
				array(
					'len' => 8,
					'by'  => self::$ben,
					'new' => true,
				),
			),
			$record['blocks'][ $block_id ]['fields']['content']
		);

		// An earlier position gives the record as it was then.
		$earlier = self::engine()->authorship_at( $room, 1 );
		$this->assertCount( 2, $earlier['blocks'][ $block_id ]['fields']['content'] );

		// A position the room does not have gives nothing.
		$this->assertNull( self::engine()->authorship_at( $room, 3 ) );
	}

	public function test_a_stored_record_plus_the_rows_after_it_equals_a_full_replay() {
		$interval = static function () {
			return 5;
		};
		add_filter( 'wp_rtc_intent_log_checkpoint_interval', $interval );

		try {
			list( , $room, $block_id ) = $this->make_room();
			$genesis                   = self::engine()->document_at( $room, 0 );

			// Twelve edits: two checkpoints, and the first rows trimmed.
			for ( $i = 0; $i < 12; $i++ ) {
				$user = 0 === $i % 2 ? self::$ana : self::$ben;
				if ( 0 === $i % 4 && $i > 0 ) {
					// Remove two units from the start now and then.
					$this->edit(
						$room,
						$user,
						'edit_text',
						array(
							'syncId' => $block_id,
							'field'  => 'content',
							'ops'    => array( array( 'delete' => 2 ) ),
						)
					);
					continue;
				}
				$this->type( $room, $user, $block_id, "w{$i} " );
			}

			$storage = new WP_RTC_Table_Storage();
			$stored  = $storage->get_room_meta( $room, WP_Intent_Log_Engine::AUTHORSHIP_META_KEY );
			$this->assertSame( array( 5, 10 ), array_column( $stored, 'seq' ) );

			// The history now starts at the first checkpoint.
			$this->assertNull( self::engine()->document_at( $room, 4 ) );

			$this->assertEquals(
				self::full_replay( $genesis, $this->logs[ $room ], null ),
				self::engine()->authorship_at( $room, 12 )
			);
		} finally {
			remove_filter( 'wp_rtc_intent_log_checkpoint_interval', $interval );
		}
	}

	public function test_a_saved_position_between_checkpoints_cleans_up_the_same_way() {
		$interval = static function () {
			return 5;
		};
		add_filter( 'wp_rtc_intent_log_checkpoint_interval', $interval );

		try {
			list( , $room, $block_id ) = $this->make_room();
			$genesis                   = self::engine()->document_at( $room, 0 );
			$storage                   = new WP_RTC_Table_Storage();

			for ( $i = 0; $i < 12; $i++ ) {
				$user = 0 === $i % 2 ? self::$ana : self::$ben;
				if ( 3 === $i ) {
					// A save matched position 3, before the first checkpoint.
					$storage->set_room_meta( $room, WP_Intent_Log_Engine::AUTHORSHIP_SAVED_META_KEY, 3 );
				}
				if ( 6 === $i ) {
					$this->edit(
						$room,
						$user,
						'edit_text',
						array(
							'syncId' => $block_id,
							'field'  => 'content',
							'ops'    => array( array( 'delete' => 4 ) ),
						)
					);
					continue;
				}
				$this->type( $room, $user, $block_id, "w{$i} " );
			}

			$this->assertEquals(
				self::full_replay( $genesis, $this->logs[ $room ], 3 ),
				self::engine()->authorship_at( $room, 12 )
			);

			// A later save names a position before the newest checkpoint.
			// The record stored with that checkpoint was cleaned up at
			// position 3, so it is not used: the one before it is.
			$storage->set_room_meta( $room, WP_Intent_Log_Engine::AUTHORSHIP_SAVED_META_KEY, 7 );
			$this->assertEquals(
				self::full_replay( $genesis, $this->logs[ $room ], 7 ),
				self::engine()->authorship_at( $room, 12 )
			);

			// A save that names the checkpoint's own position.
			$storage->set_room_meta( $room, WP_Intent_Log_Engine::AUTHORSHIP_SAVED_META_KEY, 10 );
			$this->assertEquals(
				self::full_replay( $genesis, $this->logs[ $room ], 10 ),
				self::engine()->authorship_at( $room, 12 )
			);
		} finally {
			remove_filter( 'wp_rtc_intent_log_checkpoint_interval', $interval );
		}
	}

	public function test_the_filter_turns_recording_off() {
		$interval = static function () {
			return 2;
		};
		add_filter( 'wp_rtc_intent_log_checkpoint_interval', $interval );
		add_filter( 'wp_rtc_record_authorship', '__return_false' );

		try {
			list( , $room, $block_id ) = $this->make_room();
			$this->type( $room, self::$ana, $block_id, ' one' );
			$this->type( $room, self::$ben, $block_id, ' two' );
			$this->type( $room, self::$ana, $block_id, ' three' );

			$this->assertNull( self::engine()->authorship_at( $room, 3 ) );
			$this->assertNull( ( new WP_RTC_Table_Storage() )->get_room_meta( $room, WP_Intent_Log_Engine::AUTHORSHIP_META_KEY ) );
		} finally {
			remove_filter( 'wp_rtc_intent_log_checkpoint_interval', $interval );
			remove_filter( 'wp_rtc_record_authorship', '__return_false' );
		}
	}

	/**
	 * Sets one of Ben's edits aside for review and returns its id: Ana
	 * and Ben set the same setting from the same position.
	 *
	 * @param string $room     Room.
	 * @param string $block_id The paragraph.
	 * @return string The id of Ben's set-aside edit.
	 */
	private function hold_bens_edit( string $room, string $block_id ): string {
		$send = function ( int $user_id, string $value ) use ( $room, $block_id ): array {
			wp_set_current_user( $user_id );
			$intent_id = wp_generate_uuid4();
			$result    = self::engine()->handle_updates(
				$room,
				300 + $user_id,
				0,
				array(
					array(
						'type' => WP_Intent_Log_Engine::UPDATE_TYPE_INTENT,
						'data' => wp_json_encode(
							array(
								'intentId' => $intent_id,
								'baseSeq'  => 0,
								'type'     => 'set_attr',
								'payload'  => array(
									'syncId'      => $block_id,
									'key'         => 'align',
									'value'       => $value,
									'seenVersion' => 0,
								),
							)
						),
					),
				),
				array()
			);

			return array( $intent_id, $result['verdicts'][0]['status'] );
		};

		self::engine()->head_seq( $room );
		list( , $first )       = $send( self::$ana, 'wide' );
		list( $held, $second ) = $send( self::$ben, 'full' );
		$this->assertSame( 'applied', $first );
		$this->assertSame( 'held', $second );

		return $held;
	}

	/**
	 * The newest stored edit of a room.
	 *
	 * @param string $room Room.
	 * @return array The decoded edit row.
	 */
	private static function newest_edit( string $room ): array {
		$rows = ( new WP_RTC_Table_Storage() )->get_updates_after_cursor( $room, 0 );
		$edit = array();
		foreach ( $rows as $row ) {
			if ( WP_Intent_Log_Engine::UPDATE_TYPE_INTENT === $row['type'] ) {
				$edit = json_decode( $row['data'], true );
			}
		}

		return $edit;
	}

	public function test_an_edit_that_accepts_a_review_item_is_credited_to_its_writer() {
		list( , $room, $block_id ) = $this->make_room();
		$held                      = $this->hold_bens_edit( $room, $block_id );

		// Ana accepts Ben's edit as it is, and sends it as her own edit.
		$answer = $this->edit(
			$room,
			self::$ana,
			'edit_text',
			array(
				'syncId' => $block_id,
				'field'  => 'content',
				'ops'    => array( array( 'retain' => 11 ), array( 'insert' => ' by Ben' ) ),
			),
			array( 'accepts' => array( $held ) )
		);
		$this->assertSame( 'applied', $answer['status'] );

		$stored = self::newest_edit( $room );
		$this->assertSame( self::$ben, $stored['creditTo'] );
		$this->assertSame( array( $held ), $stored['accepts'] );
		$this->assertSame( 'u' . self::$ana . 'c' . ( 300 + self::$ana ), $stored['authorTabId'] );

		$record = self::engine()->authorship_at( $room, 2 );
		$this->assertSame(
			array(
				'len' => 7,
				'by'  => self::$ben,
				'via' => self::$ana,
				'new' => true,
			),
			$record['blocks'][ $block_id ]['fields']['content'][1]
		);
	}

	public function test_a_tab_cannot_send_the_credit_itself() {
		list( , $room, $block_id ) = $this->make_room();

		$answer = $this->edit(
			$room,
			self::$ana,
			'edit_text',
			array(
				'syncId' => $block_id,
				'field'  => 'content',
				'ops'    => array( array( 'insert' => 'X' ) ),
			),
			array( 'creditTo' => self::$ben )
		);

		$this->assertSame( 'discarded', $answer['status'] );
		$this->assertSame( 'invalid-payload', $answer['reason'] );
	}

	public function test_an_edit_is_not_credited_for_an_item_that_is_not_open() {
		list( , $room, $block_id ) = $this->make_room();
		$held                      = $this->hold_bens_edit( $room, $block_id );

		// No such review item.
		$this->edit(
			$room,
			self::$ana,
			'edit_text',
			array(
				'syncId' => $block_id,
				'field'  => 'content',
				'ops'    => array( array( 'insert' => 'A' ) ),
			),
			array( 'accepts' => array( 'no-such-item' ) )
		);
		$this->assertArrayNotHasKey( 'creditTo', self::newest_edit( $room ) );

		// Ben names his own set-aside edit: the words are his already.
		$this->edit(
			$room,
			self::$ben,
			'edit_text',
			array(
				'syncId' => $block_id,
				'field'  => 'content',
				'ops'    => array( array( 'insert' => 'B' ) ),
			),
			array( 'accepts' => array( $held ) )
		);
		$this->assertArrayNotHasKey( 'creditTo', self::newest_edit( $room ) );

		// The item is closed. A later edit that names it is the sender's.
		wp_set_current_user( self::$ana );
		self::engine()->handle_updates(
			$room,
			300 + self::$ana,
			0,
			array(
				array(
					'type' => WP_Intent_Log_Engine::UPDATE_TYPE_DECIDED,
					'data' => wp_json_encode(
						array(
							'heldEditId' => $held,
							'decision'   => 'dismissed',
						)
					),
				),
			),
			array()
		);
		$this->edit(
			$room,
			self::$ana,
			'edit_text',
			array(
				'syncId' => $block_id,
				'field'  => 'content',
				'ops'    => array( array( 'insert' => 'C' ) ),
			),
			array( 'accepts' => array( $held ) )
		);
		$this->assertArrayNotHasKey( 'creditTo', self::newest_edit( $room ) );
	}

	public function test_a_malformed_accepts_list_is_refused() {
		list( , $room, $block_id ) = $this->make_room();

		foreach ( array( array(), 'held-1', array( '' ), array( 'a' => 'held-1' ), array( 7 ) ) as $accepts ) {
			$answer = $this->edit(
				$room,
				self::$ana,
				'edit_text',
				array(
					'syncId' => $block_id,
					'field'  => 'content',
					'ops'    => array( array( 'insert' => 'X' ) ),
				),
				array( 'accepts' => $accepts )
			);
			$this->assertSame( 'invalid-payload', $answer['reason'] ?? null, wp_json_encode( $accepts ) );
		}
	}
}
