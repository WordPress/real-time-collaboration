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
			// One record is stored, for the position the history starts at.
			$stored = $storage->get_room_meta( $room, WP_Intent_Log_Room_Authorship::META_KEY );
			$this->assertSame( 5, $stored['seq'] );
			$this->assertTrue( WP_Intent_Log_Authorship::is_valid( $stored['record'] ) );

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
					$storage->set_room_meta( $room, WP_Intent_Log_Room_Authorship::SAVED_META_KEY, 3 );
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

			// A later save names a position after the start of the
			// history. The stored record is from before it, so the
			// clean-up happens on the way.
			$storage->set_room_meta( $room, WP_Intent_Log_Room_Authorship::SAVED_META_KEY, 7 );
			$this->assertEquals(
				self::full_replay( $genesis, $this->logs[ $room ], 7 ),
				self::engine()->authorship_at( $room, 12 )
			);

			// A save that names the checkpoint's own position.
			$storage->set_room_meta( $room, WP_Intent_Log_Room_Authorship::SAVED_META_KEY, 10 );
			$this->assertEquals(
				self::full_replay( $genesis, $this->logs[ $room ], 10 ),
				self::engine()->authorship_at( $room, 12 )
			);
		} finally {
			remove_filter( 'wp_rtc_intent_log_checkpoint_interval', $interval );
		}
	}

	public function test_a_room_starts_with_a_record_and_a_saved_position() {
		list( , $room ) = $this->make_room();
		self::engine()->head_seq( $room );

		$storage = new WP_RTC_Table_Storage();
		$stored  = $storage->get_room_meta( $room, WP_Intent_Log_Room_Authorship::META_KEY );
		$this->assertSame( 0, $stored['seq'] );
		// The room starts from the saved post, so its start is a save.
		$this->assertSame( 0, $storage->get_room_meta( $room, WP_Intent_Log_Room_Authorship::SAVED_META_KEY ) );
	}

	public function test_a_room_that_was_never_recorded_is_unknown_and_not_lost() {
		list( , $room, $block_id ) = $this->make_room();
		$this->type( $room, self::$ana, $block_id, ' one' );
		// As in a room that is older than the feature.
		$storage = new WP_RTC_Table_Storage();
		$storage->set_room_meta( $room, WP_Intent_Log_Room_Authorship::META_KEY, null );
		$this->assertNull( $storage->get_room_meta( $room, WP_Intent_Log_Room_Authorship::META_KEY ) );

		$lost   = 0;
		$listen = static function () use ( &$lost ) {
			++$lost;
		};
		add_action( 'wp_rtc_authorship_lost', $listen );

		try {
			$record = self::engine()->authorship_at( $room, 1 );
		} finally {
			remove_action( 'wp_rtc_authorship_lost', $listen );
		}

		$this->assertSame( 0, $lost );
		$this->assertArrayNotHasKey( 'lostAt', $record['blocks'][ $block_id ] );
		$this->assertSame( 0, $record['blocks'][ $block_id ]['fields']['content'][0]['by'] );
	}

	public function test_a_record_that_is_gone_starts_over_as_unknown_and_says_so() {
		list( , $room, $block_id ) = $this->make_room();
		$this->type( $room, self::$ana, $block_id, ' one' );
		( new WP_RTC_Table_Storage() )->set_room_meta( $room, WP_Intent_Log_Room_Authorship::META_KEY, 'not a record' );

		$lost   = array();
		$listen = static function ( $lost_room, $problems, $seq ) use ( &$lost ) {
			$lost[] = array( $lost_room, array_keys( $problems ), $seq );
		};
		add_action( 'wp_rtc_authorship_lost', $listen, 10, 3 );

		try {
			$record = self::engine()->authorship_at( $room, 1 );
		} finally {
			remove_action( 'wp_rtc_authorship_lost', $listen );
		}

		$this->assertSame( array( array( $room, array( $block_id ), 0 ) ), $lost );
		$this->assertSame( 0, $record['blocks'][ $block_id ]['lostAt'] );
		// What was typed after the loss is still known.
		$this->assertSame(
			array(
				array(
					'len' => 11,
					'by'  => 0,
				),
				array(
					'len' => 4,
					'by'  => self::$ana,
					'new' => true,
				),
			),
			$record['blocks'][ $block_id ]['fields']['content']
		);
	}

	/**
	 * Sends one edit made at the room's first position, and returns its
	 * id and the server's answer.
	 *
	 * @param string $room    Room.
	 * @param int    $user_id The user.
	 * @param string $type    Edit type.
	 * @param array  $payload Edit payload.
	 * @return array{string, string} The edit's id and its verdict.
	 */
	private function send_at_start( string $room, int $user_id, string $type, array $payload ): array {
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
							'type'     => $type,
							'payload'  => $payload,
						)
					),
				),
			),
			array()
		);

		return array( $intent_id, $result['verdicts'][0]['status'] );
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
		$payload = array(
			'syncId'      => $block_id,
			'key'         => 'align',
			'seenVersion' => 0,
		);

		self::engine()->head_seq( $room );
		list( , $first )       = $this->send_at_start( $room, self::$ana, 'set_attr', array_merge( $payload, array( 'value' => 'wide' ) ) );
		list( $held, $second ) = $this->send_at_start( $room, self::$ben, 'set_attr', array_merge( $payload, array( 'value' => 'full' ) ) );
		$this->assertSame( 'applied', $first );
		$this->assertSame( 'held', $second );

		return $held;
	}

	/**
	 * Sets words that Ben typed aside for review and returns the edit's
	 * id: Ana removes "world" while Ben types "brave " inside it. The
	 * paragraph is "Hello " afterwards.
	 *
	 * @param string $room     Room.
	 * @param string $block_id The paragraph.
	 * @return string The id of Ben's set-aside edit.
	 */
	private function hold_bens_words( string $room, string $block_id ): string {
		$payload = array(
			'syncId' => $block_id,
			'field'  => 'content',
		);

		self::engine()->head_seq( $room );
		list( , $first )       = $this->send_at_start( $room, self::$ana, 'edit_text', array_merge( $payload, array( 'ops' => array( array( 'retain' => 6 ), array( 'delete' => 5 ) ) ) ) );
		list( $held, $second ) = $this->send_at_start( $room, self::$ben, 'edit_text', array_merge( $payload, array( 'ops' => array( array( 'retain' => 8 ), array( 'insert' => 'brave ' ) ) ) ) );
		$this->assertSame( 'applied', $first );
		$this->assertSame( 'held', $second );

		return $held;
	}

	/**
	 * The stored rows of one type of a room, decoded.
	 *
	 * @param string $room Room.
	 * @param string $type The row type.
	 * @return array[] The rows.
	 */
	private static function rows( string $room, string $type ): array {
		$rows = array();
		foreach ( ( new WP_RTC_Table_Storage() )->get_updates_after_cursor( $room, 0 ) as $row ) {
			if ( $type === $row['type'] ) {
				$rows[] = json_decode( $row['data'], true );
			}
		}

		return $rows;
	}

	/**
	 * The newest stored edit of a room.
	 *
	 * @param string $room Room.
	 * @return array The decoded edit row.
	 */
	private static function newest_edit( string $room ): array {
		$edits = self::rows( $room, WP_Intent_Log_Engine::UPDATE_TYPE_INTENT );

		return (array) end( $edits );
	}

	public function test_an_accepted_review_item_credits_the_words_its_writer_typed() {
		list( , $room, $block_id ) = $this->make_room();
		$held                      = $this->hold_bens_words( $room, $block_id );

		// Ana accepts Ben's words and adds one of her own.
		$answer = $this->edit(
			$room,
			self::$ana,
			'edit_text',
			array(
				'syncId' => $block_id,
				'field'  => 'content',
				'ops'    => array( array( 'retain' => 6 ), array( 'insert' => 'brave new' ) ),
			),
			array( 'accepts' => array( $held ) )
		);
		$this->assertSame( 'applied', $answer['status'] );

		$stored = self::newest_edit( $room );
		$this->assertSame(
			array(
				'by'    => self::$ben,
				'texts' => array( 'brave ' ),
			),
			$stored['credit']
		);
		$this->assertSame( 'u' . self::$ana . 'c' . ( 300 + self::$ana ), $stored['authorTabId'] );

		$runs = self::engine()->authorship_at( $room, 2 )['blocks'][ $block_id ]['fields']['content'];
		$this->assertSame(
			array(
				array(
					'len' => 6,
					'by'  => self::$ben,
					'via' => self::$ana,
					'new' => true,
				),
				array(
					'len' => 3,
					'by'  => self::$ana,
					'new' => true,
				),
			),
			array_slice( $runs, 1, 2 )
		);
	}

	public function test_an_accepted_setting_is_credited_to_its_writer() {
		list( , $room, $block_id ) = $this->make_room();
		$held                      = $this->hold_bens_edit( $room, $block_id );

		$this->edit(
			$room,
			self::$ana,
			'set_attr',
			array(
				'syncId'      => $block_id,
				'key'         => 'align',
				'value'       => 'full',
				'seenVersion' => 1,
			),
			array( 'accepts' => array( $held ) )
		);

		$this->assertSame(
			array(
				'by'    => self::$ben,
				'whole' => true,
			),
			self::newest_edit( $room )['credit']
		);
		$this->assertSame(
			array(
				'by'  => self::$ben,
				'via' => self::$ana,
				'new' => true,
			),
			self::engine()->authorship_at( $room, 2 )['blocks'][ $block_id ]['attrs']['align']
		);
	}

	public function test_naming_a_review_item_does_not_credit_text_its_writer_did_not_write() {
		list( , $room, $block_id ) = $this->make_room();
		$held                      = $this->hold_bens_words( $room, $block_id );

		$this->edit(
			$room,
			self::$ana,
			'edit_text',
			array(
				'syncId' => $block_id,
				'field'  => 'content',
				'ops'    => array( array( 'insert' => 'Words Ben never wrote. ' ) ),
			),
			array( 'accepts' => array( $held ) )
		);

		$this->assertArrayNotHasKey( 'credit', self::newest_edit( $room ) );
		// The item gave no credit, so it is still open.
		$this->assertSame( array(), self::rows( $room, WP_Intent_Log_Engine::UPDATE_TYPE_DECIDED ) );
	}

	public function test_a_review_item_gives_credit_once() {
		list( , $room, $block_id ) = $this->make_room();
		$held                      = $this->hold_bens_words( $room, $block_id );
		$accept                    = function () use ( $room, $block_id, $held ): void {
			$this->edit(
				$room,
				self::$ana,
				'edit_text',
				array(
					'syncId' => $block_id,
					'field'  => 'content',
					'ops'    => array( array( 'insert' => 'brave ' ) ),
				),
				array( 'accepts' => array( $held ) )
			);
		};

		$accept();
		$this->assertArrayHasKey( 'credit', self::newest_edit( $room ) );

		// The edit that drew the credit closed the item as accepted.
		$decided = self::rows( $room, WP_Intent_Log_Engine::UPDATE_TYPE_DECIDED );
		$this->assertCount( 1, $decided );
		$this->assertSame( $held, $decided[0]['heldEditId'] );
		$this->assertSame( 'accepted', $decided[0]['decision'] );

		$accept();
		$this->assertArrayNotHasKey( 'credit', self::newest_edit( $room ) );

		// The tab's own decision for the item changes nothing.
		wp_set_current_user( self::$ana );
		$result = self::engine()->handle_updates(
			$room,
			300 + self::$ana,
			0,
			array(
				array(
					'type' => WP_Intent_Log_Engine::UPDATE_TYPE_DECIDED,
					'data' => wp_json_encode(
						array(
							'heldEditId' => $held,
							'decision'   => 'accepted',
						)
					),
				),
			),
			array()
		);
		$this->assertIsArray( $result );
		$this->assertCount( 1, self::rows( $room, WP_Intent_Log_Engine::UPDATE_TYPE_DECIDED ) );
	}

	public function test_an_edit_that_is_thrown_away_leaves_its_review_item_open() {
		list( , $room, $block_id ) = $this->make_room();
		$held                      = $this->hold_bens_words( $room, $block_id );

		// Ana accepts Ben's words at a place the paragraph does not have.
		$answer = $this->edit(
			$room,
			self::$ana,
			'edit_text',
			array(
				'syncId' => $block_id,
				'field'  => 'content',
				'ops'    => array( array( 'retain' => 50 ), array( 'insert' => 'brave ' ) ),
			),
			array( 'accepts' => array( $held ) )
		);
		$this->assertSame( 'discarded', $answer['status'] );

		// The words are not in the post, so the item is still open.
		$this->assertSame( array(), self::rows( $room, WP_Intent_Log_Engine::UPDATE_TYPE_DECIDED ) );
		foreach ( self::rows( $room, WP_Intent_Log_Engine::UPDATE_TYPE_INTENT ) as $stored ) {
			$this->assertArrayNotHasKey( 'credit', $stored );
		}
	}

	public function test_two_lists_that_share_a_review_item_credit_its_text_once() {
		list( , $room, $block_id ) = $this->make_room();
		$payload                   = array(
			'syncId' => $block_id,
			'field'  => 'content',
		);

		// Ana removes "world" while Ben types "cat" and "dog" inside it.
		// Both of Ben's edits are set aside.
		self::engine()->head_seq( $room );
		$this->send_at_start( $room, self::$ana, 'edit_text', array_merge( $payload, array( 'ops' => array( array( 'retain' => 6 ), array( 'delete' => 5 ) ) ) ) );
		wp_set_current_user( self::$ben );
		$ids   = array( wp_generate_uuid4(), wp_generate_uuid4() );
		$words = array( 'cat', 'dog' );
		$rows  = array();
		foreach ( $ids as $index => $id ) {
			$rows[] = array(
				'type' => WP_Intent_Log_Engine::UPDATE_TYPE_INTENT,
				'data' => wp_json_encode(
					array(
						'intentId' => $id,
						'baseSeq'  => 0,
						'txnId'    => $id,
						'type'     => 'edit_text',
						'payload'  => array_merge( $payload, array( 'ops' => array( array( 'retain' => 8 ), array( 'insert' => $words[ $index ] ) ) ) ),
					)
				),
			);
		}
		$result = self::engine()->handle_updates( $room, 300 + self::$ben, 0, $rows, array() );
		$this->assertSame( array( 'held', 'held' ), wp_list_pluck( $result['verdicts'], 'status' ) );

		// Ana inserts "cat" twice in one request. The first edit names
		// the first item, the second names both.
		wp_set_current_user( self::$ana );
		$rows = array();
		foreach ( array( array( $ids[0] ), $ids ) as $accepts ) {
			$rows[] = array(
				'type' => WP_Intent_Log_Engine::UPDATE_TYPE_INTENT,
				'data' => wp_json_encode(
					array(
						'intentId' => wp_generate_uuid4(),
						'baseSeq'  => 1,
						'type'     => 'edit_text',
						'payload'  => array_merge( $payload, array( 'ops' => array( array( 'insert' => 'cat' ) ) ) ),
						'accepts'  => $accepts,
					)
				),
			);
		}
		$result = self::engine()->handle_updates( $room, 300 + self::$ana, 0, $rows, array() );
		$this->assertSame( array( 'applied', 'applied' ), wp_list_pluck( $result['verdicts'], 'status' ) );

		$edits = self::rows( $room, WP_Intent_Log_Engine::UPDATE_TYPE_INTENT );
		$this->assertSame(
			array(
				'by'    => self::$ben,
				'texts' => array( 'cat' ),
			),
			$edits[1]['credit']
		);
		// The second "cat" is Ana's own: the first item gave its text
		// already, and the second item holds "dog".
		$this->assertArrayNotHasKey( 'credit', $edits[2] );

		$by_ben = 0;
		foreach ( self::engine()->authorship_at( $room, 3 )['blocks'][ $block_id ]['fields']['content'] as $run ) {
			if ( self::$ben === $run['by'] ) {
				$by_ben += $run['len'];
			}
		}
		$this->assertSame( 3, $by_ben );
	}

	/**
	 * Creates a post with two paragraphs, each "Hello world", and returns
	 * its room and the paragraphs' ids.
	 *
	 * @return array{string, string, string} Room, first and second block id.
	 */
	private function make_room_of_two(): array {
		$paragraph = "<!-- wp:paragraph -->\n<p>Hello world</p>\n<!-- /wp:paragraph -->";
		$post_id   = self::factory()->post->create(
			array(
				'post_author'  => self::$ana,
				'post_content' => $paragraph . "\n\n" . $paragraph,
			)
		);

		return array(
			'postType/post:' . $post_id,
			WP_Intent_Log_Planner::genesis_sync_id( $post_id, 0, array( 0 ) ),
			WP_Intent_Log_Planner::genesis_sync_id( $post_id, 0, array( 1 ) ),
		);
	}

	/**
	 * Sends several edits in one request and returns their ids and the
	 * server's answers.
	 *
	 * @param string  $room    Room.
	 * @param int     $user_id The user.
	 * @param int     $base    The position the edits were made at.
	 * @param array[] $edits   The edits: `type`, `payload` and more fields.
	 * @return array{string[], string[]} The edits' ids and their verdicts.
	 */
	private function send_together( string $room, int $user_id, int $base, array $edits ): array {
		wp_set_current_user( $user_id );
		$ids  = array();
		$rows = array();
		foreach ( $edits as $edit ) {
			$id     = wp_generate_uuid4();
			$ids[]  = $id;
			$rows[] = array(
				'type' => WP_Intent_Log_Engine::UPDATE_TYPE_INTENT,
				'data' => wp_json_encode(
					array_merge(
						array(
							'intentId' => $id,
							'baseSeq'  => $base,
							'txnId'    => $id,
						),
						$edit
					)
				),
			);
		}
		$result = self::engine()->handle_updates( $room, 300 + $user_id, 0, $rows, array() );
		$this->assertIsArray( $result );

		return array( $ids, wp_list_pluck( $result['verdicts'], 'status' ) );
	}

	/**
	 * A text edit of a paragraph, for send_together().
	 *
	 * @param string $block_id The paragraph.
	 * @param array  $ops      The steps.
	 * @param array  $extra    More fields of the edit.
	 * @return array The edit.
	 */
	private static function text_edit( string $block_id, array $ops, array $extra = array() ): array {
		return array_merge(
			array(
				'type'    => 'edit_text',
				'payload' => array(
					'syncId' => $block_id,
					'field'  => 'content',
					'ops'    => $ops,
				),
			),
			$extra
		);
	}

	/**
	 * Sets a word that Ben typed aside for review in each given
	 * paragraph, and returns the edits' ids: Ana removes "world" while
	 * Ben types inside it. Each paragraph is "Hello " afterwards.
	 *
	 * @param string   $room  Room.
	 * @param string[] $words Block id => the word Ben types there.
	 * @return string[] The ids of Ben's set-aside edits, in that order.
	 */
	private function hold_bens_words_in( string $room, array $words ): array {
		$removals = array();
		$typed    = array();
		foreach ( $words as $block_id => $word ) {
			$removals[] = self::text_edit( $block_id, array( array( 'retain' => 6 ), array( 'delete' => 5 ) ) );
			$typed[]    = self::text_edit( $block_id, array( array( 'retain' => 8 ), array( 'insert' => $word ) ) );
		}

		self::engine()->head_seq( $room );
		list( , $first )       = $this->send_together( $room, self::$ana, 0, $removals );
		list( $held, $second ) = $this->send_together( $room, self::$ben, 0, $typed );
		$this->assertSame( array_fill( 0, count( $words ), 'applied' ), $first );
		$this->assertSame( array_fill( 0, count( $words ), 'held' ), $second );

		return $held;
	}

	/**
	 * How many units of a room's newest record each user wrote, over
	 * all paragraphs.
	 *
	 * @param string $room Room.
	 * @return array<int, int> User id => units.
	 */
	private static function units_by_user( string $room ): array {
		$units  = array();
		$record = self::engine()->authorship_at( $room, (int) self::engine()->head_seq( $room ) );
		foreach ( $record['blocks'] as $block ) {
			foreach ( $block['fields']['content'] as $run ) {
				if ( empty( $run['removed'] ) ) {
					$units[ $run['by'] ] = ( $units[ $run['by'] ] ?? 0 ) + $run['len'];
				}
			}
		}

		return $units;
	}

	public function test_an_edit_in_several_parts_gives_a_set_aside_text_once() {
		list( $room, $first, $second ) = $this->make_room_of_two();
		list( $held )                  = $this->hold_bens_words_in( $room, array( $first => 'cat' ) );

		// One edit of Ana's inserts "cat" into both paragraphs. Ben
		// wrote it once.
		$insert               = array( array( 'insert' => 'cat' ) );
		$edit                 = self::text_edit( $first, $insert, array( 'accepts' => array( $held ) ) );
		$edit['payloadParts'] = array(
			$edit['payload'],
			array_merge( $edit['payload'], array( 'syncId' => $second ) ),
		);
		list( , $answers )    = $this->send_together( $room, self::$ana, 1, array( $edit ) );
		$this->assertSame( array( 'applied' ), $answers );

		$stored = self::newest_edit( $room );
		$this->assertCount( 2, $stored['payloadParts'] );
		$this->assertSame(
			array(
				'by'    => self::$ben,
				'texts' => array( 'cat' ),
			),
			$stored['credit']
		);

		$units = self::units_by_user( $room );
		$this->assertSame( 3, $units[ self::$ben ] );
		$this->assertSame( 3, $units[ self::$ana ] );
	}

	public function test_an_edit_that_is_thrown_away_does_not_use_up_the_credit_of_a_later_one() {
		list( , $room, $block_id ) = $this->make_room();
		$held                      = $this->hold_bens_words( $room, $block_id );

		// Ana accepts Ben's words twice in one request. The first edit
		// names a place the paragraph does not have.
		$accepts           = array( 'accepts' => array( $held ) );
		list( , $answers ) = $this->send_together(
			$room,
			self::$ana,
			1,
			array(
				self::text_edit( $block_id, array( array( 'retain' => 50 ), array( 'insert' => 'brave ' ) ), $accepts ),
				self::text_edit( $block_id, array( array( 'insert' => 'brave ' ) ), $accepts ),
			)
		);
		$this->assertSame( array( 'discarded', 'applied' ), $answers );

		// The edit that put the words into the post gives them to Ben,
		// and closes the item.
		$this->assertSame(
			array(
				'by'    => self::$ben,
				'texts' => array( 'brave ' ),
			),
			self::newest_edit( $room )['credit']
		);
		$this->assertSame( 6, self::units_by_user( $room )[ self::$ben ] );
		$this->assertSame( array( $held ), wp_list_pluck( self::rows( $room, WP_Intent_Log_Engine::UPDATE_TYPE_DECIDED ), 'heldEditId' ) );
	}

	public function test_a_named_review_item_that_gave_nothing_stays_open() {
		list( $room, $first, $second ) = $this->make_room_of_two();
		list( $cat, $dog )             = $this->hold_bens_words_in(
			$room,
			array(
				$first  => 'cat',
				$second => 'dog',
			)
		);

		// Ana's first edit names the "cat" item and inserts another
		// word. Her second edit names both items and inserts "dog".
		list( , $answers ) = $this->send_together(
			$room,
			self::$ana,
			2,
			array(
				self::text_edit( $first, array( array( 'insert' => 'none' ) ), array( 'accepts' => array( $cat ) ) ),
				self::text_edit( $second, array( array( 'insert' => 'dog' ) ), array( 'accepts' => array( $cat, $dog ) ) ),
			)
		);
		$this->assertSame( array( 'applied', 'applied' ), $answers );
		$this->assertSame(
			array(
				'by'    => self::$ben,
				'texts' => array( 'dog' ),
			),
			self::newest_edit( $room )['credit']
		);

		// Only the item that gave its text is closed.
		$this->assertSame( array( $dog ), wp_list_pluck( self::rows( $room, WP_Intent_Log_Engine::UPDATE_TYPE_DECIDED ), 'heldEditId' ) );

		// Ana can still accept "cat".
		list( , $answers ) = $this->send_together(
			$room,
			self::$ana,
			4,
			array( self::text_edit( $first, array( array( 'insert' => 'cat' ) ), array( 'accepts' => array( $cat ) ) ) )
		);
		$this->assertSame( array( 'applied' ), $answers );
		$this->assertSame(
			array(
				'by'    => self::$ben,
				'texts' => array( 'cat' ),
			),
			self::newest_edit( $room )['credit']
		);
		$this->assertSame( array( $dog, $cat ), wp_list_pluck( self::rows( $room, WP_Intent_Log_Engine::UPDATE_TYPE_DECIDED ), 'heldEditId' ) );
		$this->assertSame( 6, self::units_by_user( $room )[ self::$ben ] );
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
			array(
				'credit' => array(
					'by'    => self::$ben,
					'texts' => array( 'X' ),
				),
			)
		);

		$this->assertSame( 'discarded', $answer['status'] );
		$this->assertSame( 'invalid-payload', $answer['reason'] );
	}

	public function test_an_edit_is_not_credited_for_an_item_that_is_not_open() {
		list( , $room, $block_id ) = $this->make_room();
		$held                      = $this->hold_bens_words( $room, $block_id );
		$insert                    = array(
			'syncId' => $block_id,
			'field'  => 'content',
			'ops'    => array( array( 'insert' => 'brave ' ) ),
		);

		// No such review item.
		$this->edit( $room, self::$ana, 'edit_text', $insert, array( 'accepts' => array( 'no-such-item' ) ) );
		$this->assertArrayNotHasKey( 'credit', self::newest_edit( $room ) );

		// Ben names his own set-aside edit: the words are his already.
		$this->edit( $room, self::$ben, 'edit_text', $insert, array( 'accepts' => array( $held ) ) );
		$this->assertArrayNotHasKey( 'credit', self::newest_edit( $room ) );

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
		$this->edit( $room, self::$ana, 'edit_text', $insert, array( 'accepts' => array( $held ) ) );
		$this->assertArrayNotHasKey( 'credit', self::newest_edit( $room ) );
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
