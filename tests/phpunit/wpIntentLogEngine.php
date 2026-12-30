<?php
/**
 * Route-level tests for the intent-log sync engine over the polling
 * transport.
 *
 * @package Gutenberg
 */

/**
 * @group collaboration
 */
class Tests_Collaboration_WpIntentLogEngine extends WP_Test_REST_TestCase {
	/**
	 * Editor user ID.
	 *
	 * @var int
	 */
	protected static $editor_id;

	/**
	 * Post ID used for room targets.
	 *
	 * @var int
	 */
	protected static $post_id;

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$editor_id = $factory->user->create( array( 'role' => 'editor' ) );
		self::$post_id   = $factory->post->create(
			array(
				'post_author'  => self::$editor_id,
				'post_content' => "<!-- wp:paragraph -->\n<p>Hello world</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	public static function wpTearDownAfterClass() {
		self::delete_user( self::$editor_id );
		wp_delete_post( self::$post_id, true );
	}

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::$editor_id );
		add_filter( 'wp_rtc_engine_for_room', static fn() => 'intent-log' );

		global $wp_rest_server;
		$wp_rest_server = new Spy_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	public function tear_down() {
		remove_all_filters( 'wp_rtc_engine_for_room' );
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function room(): string {
		return 'postType/post:' . self::$post_id;
	}

	/**
	 * Dispatches one room request and returns the room response.
	 *
	 * The server does not send a verdict that a row of the same answer
	 * tells. `verdicts` in the returned array has one verdict per
	 * update all the same, read the way a tab reads them. What the
	 * server sent is in `sent_verdicts`, when it sent any.
	 *
	 * @param array $updates   Typed updates to send.
	 * @param array $overrides Room payload overrides.
	 * @return array|WP_REST_Response Room response array, or the full
	 *                                response object on non-200.
	 */
	private function poll( array $updates = array(), array $overrides = array() ) {
		$room = array_merge(
			array(
				'afterRowId'      => 0,
				'engine_protocol' => WP_Intent_Log_Engine::PROTOCOL_VERSION,
				'awareness'       => array( 'user' => 'test' ),
				'client_id'       => 101,
				'room'            => $this->room(),
				'updates'         => $updates,
			),
			$overrides
		);
		// A null override leaves the field out of the request.
		$room    = array_filter(
			$room,
			static function ( $value ) {
				return null !== $value;
			}
		);
		$request = new WP_REST_Request( 'POST', '/wp-rtc/v1/updates' );
		$request->set_body_params( array( 'rooms' => array( $room ) ) );
		$response = rest_get_server()->dispatch( $request );

		if ( 200 !== $response->get_status() ) {
			return $response;
		}

		$room_response = $response->get_data()['rooms'][0];
		if ( array() === $updates ) {
			return $room_response;
		}

		if ( isset( $room_response['verdicts'] ) ) {
			$room_response['sent_verdicts'] = $room_response['verdicts'];
		}
		$room_response['verdicts'] = Intent_Log_Sent_Verdicts::read( $room['updates'], $room_response );

		return $room_response;
	}

	/**
	 * Builds one intent update row.
	 *
	 * @param array $intent Intent envelope fields.
	 * @return array Typed update.
	 */
	private static function intent_update( array $intent ): array {
		return array(
			'type' => WP_Intent_Log_Engine::UPDATE_TYPE_INTENT,
			'data' => wp_json_encode(
				array_merge(
					array(
						'authorTabId' => 'client-supplied-and-ignored',
						'txnId'       => null,
					),
					$intent
				)
			),
		);
	}

	/**
	 * The deterministic syncId of the seeded paragraph.
	 */
	private static function paragraph_id(): string {
		return WP_Intent_Log_Planner::genesis_sync_id( self::$post_id, 0, array( 0 ) );
	}

	/**
	 * The payload of a text edit that makes one change in the `content`
	 * field: at `$start`, remove `$removed` units and insert `$inserted`.
	 *
	 *     self::text_edit( $id, 4, 0, 'x' );
	 *     // ops: [ { retain: 4 }, { insert: 'x' } ]
	 *
	 * @param string $sync_id  Block id.
	 * @param int    $start    Position of the change.
	 * @param int    $removed  Units removed there.
	 * @param string $inserted Text inserted there.
	 * @return array Payload of an `edit_text` intent.
	 */
	private static function text_edit( string $sync_id, int $start, int $removed, string $inserted ): array {
		return array(
			'syncId' => $sync_id,
			'field'  => 'content',
			'ops'    => WP_Intent_Log_Text_Ops::change_ops( $start, $removed, $inserted ),
		);
	}

	public function test_first_poll_returns_genesis_snapshot_from_post_content() {
		$room_response = $this->poll();

		$this->assertSame( WP_Intent_Log_Engine::UPDATE_TYPE_SNAPSHOT, $room_response['updates'][0]['type'] );
		$snapshot = json_decode( $room_response['updates'][0]['data'], true );
		$block    = $snapshot['doc']['root'][0];
		$this->assertSame( 'core/paragraph', $block['blockType'] );
		$this->assertSame( self::paragraph_id(), $block['syncId'] );
		// Attribute-form content (wrapper stripped into the internal attr),
		// matching what the client bridge captures.
		$this->assertSame( 'Hello world', $block['fields']['content']['text'] );
		$this->assertSame(
			array(
				'open'  => '<p>',
				'close' => '</p>',
			),
			$block['attrs']['_wrapper']
		);
		$this->assertArrayNotHasKey( 'verdicts', $room_response );
	}

	public function test_a_send_is_answered_with_the_verdict_and_the_head_cursor() {
		// The server stores the intent and answers with its verdict and
		// the room's head cursor.
		$insert        = self::intent_update(
			array(
				'intentId' => 'i-1',
				'baseSeq'  => 0,
				'type'     => 'edit_text',
				'payload'  => self::text_edit( self::paragraph_id(), 0, 0, 'x' ),
			)
		);
		$room_response = $this->poll( array( $insert ) );

		$this->assertSame(
			array(
				array(
					'intentId' => 'i-1',
					'status'   => 'applied',
				),
			),
			$room_response['verdicts']
		);
		$this->assertGreaterThan( 0, $room_response['lastRowId'], 'The head this write produced.' );

		// The rows are there for any reader, the author included.
		$author = $this->poll();
		$this->assertSame(
			array( WP_Intent_Log_Engine::UPDATE_TYPE_SNAPSHOT, WP_Intent_Log_Engine::UPDATE_TYPE_INTENT ),
			array_column( $author['updates'], 'type' )
		);
		$this->assertSame( $room_response['lastRowId'], $author['lastRowId'], 'The send reported the head a later read reaches.' );
		$this->assertArrayNotHasKey( 'verdicts', $author );
	}

	public function test_applied_intent_returns_verdict_and_reaches_other_clients_transformed() {
		$insert        = self::intent_update(
			array(
				'intentId' => 'i-1',
				'baseSeq'  => 0,
				'type'     => 'edit_text',
				'payload'  => self::text_edit( self::paragraph_id(), 0, 0, 'x' ),
			)
		);
		$room_response = $this->poll( array( $insert ) );

		$this->assertSame(
			array(
				array(
					'intentId' => 'i-1',
					'status'   => 'applied',
				),
			),
			$room_response['verdicts']
		);

		// A second client (and the author) receive snapshot + the intent row
		// with the server-stamped actor.
		$other = $this->poll( array(), array( 'client_id' => 202 ) );
		$types = array_column( $other['updates'], 'type' );
		$this->assertSame(
			array( WP_Intent_Log_Engine::UPDATE_TYPE_SNAPSHOT, WP_Intent_Log_Engine::UPDATE_TYPE_INTENT ),
			$types
		);
		$stored = json_decode( $other['updates'][1]['data'], true );
		$this->assertSame( 'u' . self::$editor_id . 'c101', $stored['authorTabId'] );
	}

	public function test_accepted_row_the_transform_moved_keeps_the_authored_payload() {
		$target = self::paragraph_id();
		$typed  = function ( string $id, int $offset, string $text, int $base_seq ) use ( $target ): array {
			return self::intent_update(
				array(
					'intentId' => $id,
					'baseSeq'  => $base_seq,
					'type'     => 'edit_text',
					'payload'  => self::text_edit( $target, $offset, 0, $text ),
				)
			);
		};

		// A peer inserts at the start: log 0. The author, unaware, inserts
		// further along: accepted, moved past the peer's text.
		$this->poll( array( $typed( 'p-z', 0, 'Z', 0 ) ), array( 'client_id' => 202 ) );
		$moved = $this->poll( array( $typed( 'a-x', 2, 'x', 0 ) ) );
		$this->assertSame( 'applied', $moved['verdicts'][0]['status'] );
		// A keystroke authored after observing the peer is stored as sent.
		$this->poll( array( $typed( 'a-y', 4, 'y', 2 ) ) );

		$rows = array();
		foreach ( $this->poll( array(), array( 'client_id' => 303 ) )['updates'] as $update ) {
			if ( WP_Intent_Log_Engine::UPDATE_TYPE_INTENT === $update['type'] ) {
				$decoded                      = json_decode( $update['data'], true );
				$rows[ $decoded['intentId'] ] = $decoded;
			}
		}
		$this->assertSame(
			array(
				array( 'retain' => 3 ),
				array( 'insert' => 'x' ),
			),
			$rows['a-x']['payload']['ops']
		);
		$this->assertSame(
			array(
				array( 'retain' => 2 ),
				array( 'insert' => 'x' ),
			),
			$rows['a-x']['payloadAsSent']['ops']
		);
		$this->assertArrayNotHasKey( 'payloadAsSent', $rows['p-z'] );
		$this->assertArrayNotHasKey( 'payloadAsSent', $rows['a-y'] );
	}

	public function test_conflicting_intent_escalates_into_a_delivered_proposal() {
		$target = self::paragraph_id();
		$this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'a-1',
						'baseSeq'  => 0,
						'type'     => 'set_attr',
						'payload'  => array(
							'syncId'      => $target,
							'key'         => 'align',
							'value'       => 'wide',
							'seenVersion' => 0,
						),
					)
				),
			)
		);
		// A second client writes the same register from the same baseSeq.
		$room_response = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'b-1',
						'baseSeq'  => 0,
						'type'     => 'set_attr',
						'payload'  => array(
							'syncId'      => $target,
							'key'         => 'align',
							'value'       => 'full',
							'seenVersion' => 0,
						),
					)
				),
			),
			array( 'client_id' => 202 )
		);

		$this->assertSame( 'held', $room_response['verdicts'][0]['status'] );
		$this->assertSame( 'attr-conflict', $room_response['verdicts'][0]['reason'] );

		$catchup   = $this->poll( array(), array( 'client_id' => 303 ) );
		$proposals = array_values(
			array_filter(
				$catchup['updates'],
				static function ( $update ) {
					return WP_Intent_Log_Engine::UPDATE_TYPE_HELD === $update['type'];
				}
			)
		);
		$this->assertCount( 1, $proposals );
		$proposal = json_decode( $proposals[0]['data'], true );
		$this->assertSame( 'b-1', $proposal['intent']['intentId'] );
		$this->assertSame( 'u' . self::$editor_id . 'c202', $proposal['authorTabId'] );
	}

	/**
	 * Builds one text edit row of the seeded paragraph.
	 *
	 * @param string     $id        Edit id.
	 * @param int        $offset    Where the text goes.
	 * @param string     $text      Inserted text.
	 * @param int        $base_seq  The position the edit was made at.
	 * @param array|null $held_by_tab The tab's own set-aside mark, if any.
	 * @return array Typed update.
	 */
	private static function typed( string $id, int $offset, string $text, int $base_seq, ?array $held_by_tab = null ): array {
		$intent = array(
			'intentId' => $id,
			'baseSeq'  => $base_seq,
			'type'     => 'edit_text',
			'payload'  => self::text_edit( self::paragraph_id(), $offset, 0, $text ),
		);
		if ( null !== $held_by_tab ) {
			$intent['heldByTab'] = $held_by_tab;
		}
		return self::intent_update( $intent );
	}

	/**
	 * The review items stored in the room, as a new tab receives them.
	 *
	 * @return array[] Decoded `held` rows.
	 */
	private function review_items(): array {
		$items = array();
		foreach ( $this->poll( array(), array( 'client_id' => 303 ) )['updates'] as $update ) {
			if ( WP_Intent_Log_Engine::UPDATE_TYPE_HELD === $update['type'] ) {
				$items[] = json_decode( $update['data'], true );
			}
		}
		return $items;
	}

	/**
	 * A typist types on while a peer's edit of the same paragraph is on
	 * its way. The typist's letters were made on the typist's own earlier
	 * letters and without the peer's text. Each letter is placed around the
	 * peer's text, and none goes to review.
	 */
	public function test_letters_typed_before_a_peers_edit_arrived_are_placed_and_none_goes_to_review() {
		// The typist writes "ki" at the start: log 0 and 1.
		$this->poll( array( self::typed( 't-k', 0, 'k', 0 ) ) );
		$this->poll( array( self::typed( 't-i', 1, 'i', 1 ) ) );
		// A peer inserts at the start too, unaware: log 2. The typist's
		// letters were accepted first, so the peer's text goes after them.
		$this->poll( array( self::typed( 'p-z', 0, 'Z', 0 ) ), array( 'client_id' => 202 ) );

		// The typist has not seen the peer. "l" was typed after "ki", and
		// "o" after "l": one request, both made at position 2.
		$answer = $this->poll( array( self::typed( 't-l', 2, 'l', 2 ), self::typed( 't-o', 3, 'o', 2 ) ) );
		$this->assertSame( array( 'applied', 'applied' ), array_column( $answer['verdicts'], 'status' ) );
		$this->assertSame( array(), $this->review_items() );

		// Two inserts at one place keep the order the server took them in.
		$engine = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$this->assertStringContainsString( '<p>kiZloHello world</p>', (string) $engine->materialize( $this->room() ) );
	}

	/**
	 * A tab sends one group of edits, waits for the answer, and only then
	 * sends the next. An edit that names a position with a row of its own
	 * sender after it was sent too early: its positions would count that
	 * row twice. It is refused as `stale-base`, with no stored marker, and
	 * the tab works the edit out again from what its editor shows.
	 */
	public function test_an_edit_sent_before_the_answer_to_the_senders_earlier_edit_is_refused_as_stale_base() {
		$this->poll( array( self::typed( 'h-a', 0, 'a', 0 ) ) );

		// Made at position 0 again, with the sender's own row after it.
		$early   = self::typed( 'h-b', 1, 'b', 0 );
		$refusal = array(
			'intentId' => 'h-b',
			'status'   => 'discarded',
			'reason'   => 'stale-base',
		);
		$first   = $this->poll( array( $early ) );
		$this->assertSame( array( $refusal ), $first['verdicts'] );

		// Sent again, it is refused again, and nothing was stored for it.
		$second = $this->poll( array( $early ) );
		$this->assertSame( array( $refusal ), $second['verdicts'] );
		$this->assertSame( $first['total_updates'], $second['total_updates'] );
		foreach ( $second['updates'] as $update ) {
			$this->assertStringNotContainsString( 'h-b', $update['data'] );
		}

		// Another tab may still name that position: the row after it is
		// not its own.
		$peer = $this->poll( array( self::typed( 'p-c', 0, 'c', 0 ) ), array( 'client_id' => 202 ) );
		$this->assertSame( 'applied', $peer['verdicts'][0]['status'] );

		// Made after the answer, the sender's next edit is taken.
		$next = $this->poll( array( self::typed( 'h-d', 1, 'd', 2 ) ) );
		$this->assertSame( 'applied', $next['verdicts'][0]['status'] );
	}

	/**
	 * A tab had typed inside a word and had not sent it when a peer's
	 * deletion of that word arrived. The server will never see that clash,
	 * because the edit is sent with a position after the deletion. So the
	 * tab marks the edit, and the letters typed on top of it while the
	 * editor still showed it. The server stores them as review items and
	 * does not combine them. It keeps no memory of them for later requests.
	 */
	public function test_edits_the_tab_marked_itself_are_stored_for_review_and_not_combined() {
		// The typist's first letter: log 0. "AHello world".
		$this->poll( array( self::typed( 't-a', 0, 'A', 0 ) ) );
		// A peer deletes "ello" (1 to 5 before the typist's letter): log 1.
		$deleted = self::intent_update(
			array(
				'intentId' => 'p-del',
				'baseSeq'  => 1,
				'type'     => 'edit_text',
				'payload'  => self::text_edit( self::paragraph_id(), 2, 4, '' ),
			)
		);
		$this->poll( array( $deleted ), array( 'client_id' => 202 ) );

		$answer = $this->poll(
			array(
				// Typed inside "ello" before the deletion arrived.
				self::typed(
					't-x',
					4,
					'X',
					1,
					array(
						'reason'   => 'position-in-deleted-range',
						'clashSeq' => 1,
					)
				),
				// Typed on top of it while the editor still showed it.
				self::typed(
					't-y',
					5,
					'Y',
					1,
					array(
						'reason'   => 'dependent-on-held',
						'clashSeq' => 1,
					)
				),
				// Typed after the editor showed the text without them.
				self::typed( 't-b', 0, 'B', 2 ),
			)
		);
		$this->assertSame(
			array(
				array(
					'intentId' => 't-x',
					'status'   => 'held',
					'reason'   => 'position-in-deleted-range',
				),
				array(
					'intentId' => 't-y',
					'status'   => 'held',
					'reason'   => 'dependent-on-held',
				),
				array(
					'intentId' => 't-b',
					'status'   => 'applied',
				),
			),
			$answer['verdicts']
		);

		// Each review item holds the edit as its author sent it, the reason
		// and the row the tab named.
		$items = $this->review_items();
		$this->assertSame( array( 't-x', 't-y' ), array_column( array_column( $items, 'intent' ), 'intentId' ) );
		$this->assertSame( array( 'position-in-deleted-range', 'dependent-on-held' ), array_column( $items, 'reason' ) );
		$this->assertSame( array( 1, 1 ), array_column( $items, 'clashSeq' ) );
		$this->assertSame(
			array(
				array( 'retain' => 4 ),
				array( 'insert' => 'X' ),
			),
			$items[0]['intent']['payload']['ops']
		);

		// Neither marked letter is in the document.
		$engine = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$this->assertStringContainsString( '<p>BAH world</p>', (string) $engine->materialize( $this->room() ) );

		// The next request starts clean: nothing of the set-aside letters
		// is remembered against the typist.
		$next = $this->poll( array( self::typed( 't-c', 1, 'C', 3 ) ) );
		$this->assertSame( 'applied', $next['verdicts'][0]['status'] );
	}

	/**
	 * A tab can only use the mark to keep its own edit out of the document.
	 * A mark that names the tab's own row, or a row that is not there, is
	 * refused. So is a mark of the wrong shape. The refusal is stored, so
	 * the same edit sent again gets the same answer.
	 */
	public function test_a_set_aside_mark_that_cannot_be_taken_is_refused_and_the_refusal_is_stored() {
		// The typist: log 0. A peer: log 1.
		$this->poll( array( self::typed( 't-a', 0, 'A', 0 ) ) );
		$this->poll( array( self::typed( 'p-z', 0, 'Z', 1 ) ), array( 'client_id' => 202 ) );

		$marked  = static function ( string $id, $mark ): array {
			return self::intent_update(
				array(
					'intentId'  => $id,
					'baseSeq'   => 0,
					'type'      => 'edit_text',
					'payload'   => self::text_edit( self::paragraph_id(), 1, 0, 'C' ),
					'heldByTab' => $mark,
				)
			);
		};
		$updates = array(
			// The tab's own row.
			$marked(
				'm-own',
				array(
					'reason'   => 'position-in-deleted-range',
					'clashSeq' => 0,
				)
			),
			// A row that is not there.
			$marked(
				'm-missing',
				array(
					'reason'   => 'position-in-deleted-range',
					'clashSeq' => 99,
				)
			),
			// A reason that is not one.
			$marked(
				'm-reason',
				array(
					'reason'   => 'because',
					'clashSeq' => 1,
				)
			),
			// A reason the planner never gives.
			$marked(
				'm-approval',
				array(
					'reason'   => WP_Intent_Log_Engine::HOLD_REQUIRES_APPROVAL,
					'clashSeq' => 1,
				)
			),
			// An extra member.
			$marked(
				'm-extra',
				array(
					'reason'   => 'position-in-deleted-range',
					'clashSeq' => 1,
					'extra'    => true,
				)
			),
			// A position that is not a whole number, zero or more.
			$marked(
				'm-negative',
				array(
					'reason'   => 'position-in-deleted-range',
					'clashSeq' => -1,
				)
			),
			// Not a mark at all.
			$marked( 'm-true', true ),
			$marked( 'm-null', null ),
		);
		$ids = array( 'm-own', 'm-missing', 'm-reason', 'm-approval', 'm-extra', 'm-negative', 'm-true', 'm-null' );

		$first = $this->poll( $updates );
		$this->assertSame( $ids, array_column( $first['verdicts'], 'intentId' ) );
		$this->assertSame( array_fill( 0, count( $ids ), 'discarded' ), array_column( $first['verdicts'], 'status' ) );
		$this->assertSame( array_fill( 0, count( $ids ), 'invalid-payload' ), array_column( $first['verdicts'], 'reason' ) );
		$this->assertSame( array(), $this->review_items() );

		// Each refusal is stored as a marker.
		$discarded = array();
		foreach ( $this->poll( array(), array( 'client_id' => 303 ) )['updates'] as $update ) {
			if ( WP_Intent_Log_Engine::UPDATE_TYPE_DISCARDED === $update['type'] ) {
				$discarded[] = json_decode( $update['data'], true )['intentId'];
			}
		}
		$this->assertEqualSets( $ids, $discarded );

		// Sent again, each gets the same answer and nothing more is stored.
		$second = $this->poll( $updates );
		$this->assertSame( $first['verdicts'], $second['verdicts'] );
		$this->assertSame( $first['total_updates'], $second['total_updates'] );

		// A mark that names the peer's row is taken.
		$taken = $this->poll(
			array(
				$marked(
					'm-good',
					array(
						'reason'   => 'position-in-deleted-range',
						'clashSeq' => 1,
					)
				),
			)
		);
		$this->assertSame( 'held', $taken['verdicts'][0]['status'] );
		$this->assertSame( 'position-in-deleted-range', $taken['verdicts'][0]['reason'] );
	}

	/**
	 * The sender receives the rows after its position with the answer,
	 * its own among them. A verdict that a row stored by the same request
	 * tells is not sent a second time. One that no such row tells is
	 * sent: an edit that is sent again (its row is from an earlier
	 * request), and an edit that is refused without a row.
	 */
	public function test_a_verdict_is_sent_only_when_no_row_of_the_same_request_tells_it() {
		$edit  = self::typed( 'once-1', 0, 'a', 0 );
		$first = $this->poll( array( $edit ) );

		$this->assertArrayNotHasKey( 'sent_verdicts', $first, 'The stored edit is the answer.' );
		$stored = array();
		foreach ( $first['updates'] as $row ) {
			if ( WP_Intent_Log_Engine::UPDATE_TYPE_INTENT === $row['type'] ) {
				$stored[] = json_decode( $row['data'], true )['intentId'];
			}
		}
		$this->assertSame( array( 'once-1' ), $stored );

		// Sent again, as after a lost connection. Nothing new is stored,
		// so the verdict is sent.
		$again = $this->poll( array( $edit ), array( 'afterRowId' => $first['lastRowId'] ) );
		$this->assertSame(
			array(
				array(
					'intentId' => 'once-1',
					'status'   => 'applied',
				),
			),
			$again['sent_verdicts']
		);
		$this->assertSame( array(), $again['updates'] );

		// Refused without a row, in one request with an edit that is stored.
		$mixed = $this->poll(
			array( self::typed( 'once-2', 1, 'b', 1 ), self::typed( 'once-3', 2, 'c', 0 ) ),
			array( 'afterRowId' => $first['lastRowId'] )
		);
		$this->assertSame(
			array(
				array(
					'intentId' => 'once-3',
					'status'   => 'discarded',
					'reason'   => 'stale-base',
				),
			),
			$mixed['sent_verdicts']
		);
		$this->assertSame( array( 'applied', 'discarded' ), array_column( $mixed['verdicts'], 'status' ) );
	}

	public function test_redelivered_intent_settles_identically_without_growing_the_log() {
		$delete = self::intent_update(
			array(
				'intentId' => 'd-1',
				'baseSeq'  => 0,
				'type'     => 'edit_text',
				'payload'  => self::text_edit( self::paragraph_id(), 0, 3, '' ),
			)
		);
		$first  = $this->poll( array( $delete ) );
		$this->assertSame( 'applied', $first['verdicts'][0]['status'] );
		$total = $first['total_updates'];

		$second = $this->poll( array( $delete ) );
		$this->assertSame( $first['verdicts'], $second['verdicts'] );
		$this->assertSame( $total, $second['total_updates'] );
	}

	public function test_voided_verdict_is_persistent_across_redelivery() {
		$target = self::paragraph_id();
		$this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'r-1',
						'baseSeq'  => 0,
						'type'     => 'remove_block',
						'payload'  => array( 'syncId' => $target ),
					)
				),
			)
		);
		// Another client's concurrent remove of the same block discards clean.
		$void  = self::intent_update(
			array(
				'intentId' => 'r-2',
				'baseSeq'  => 0,
				'type'     => 'remove_block',
				'payload'  => array( 'syncId' => $target ),
			)
		);
		$first = $this->poll( array( $void ), array( 'client_id' => 202 ) );
		$this->assertSame( 'discarded', $first['verdicts'][0]['status'] );
		$this->assertSame( 'already-removed', $first['verdicts'][0]['reason'] );

		$second = $this->poll( array( $void ), array( 'client_id' => 202 ) );
		$this->assertSame( $first['verdicts'], $second['verdicts'] );
	}

	public function test_old_protocol_is_refused_before_reading_rows() {
		$this->assertErrorResponse( 'rest_sync_engine_mismatch', $this->poll( array(), array( 'engine_protocol' => WP_Intent_Log_Engine::PROTOCOL_VERSION - 1 ) ), 409 );
		$this->assertIsArray( $this->poll( array(), array( 'engine_protocol' => WP_Intent_Log_Engine::PROTOCOL_VERSION ) ) );
	}

	public function test_request_with_no_protocol_version_is_refused() {
		// A tab that names no version cannot be told apart from an old one.
		$refused = $this->poll( array(), array( 'engine_protocol' => null ) );

		$this->assertErrorResponse( 'rest_sync_engine_mismatch', $refused, 409 );
		$this->assertSame( WP_Intent_Log_Engine::PROTOCOL_VERSION, $refused->get_data()['data']['engine_protocol'] );
	}

	/**
	 * The steps that turn one format on over a range of a text.
	 *
	 *     self::format_steps( 1, 4, 'bold' );
	 *     // [ { retain: 1 }, { retain: 3, attributes: { bold: true } } ]
	 *
	 * @param int       $start  Range start.
	 * @param int       $end    Range end (exclusive).
	 * @param string    $format Format id.
	 * @param bool|null $value  True turns the format on, null turns it off.
	 * @return array Steps of an `edit_text` intent.
	 */
	private static function format_steps( int $start, int $end, string $format, $value = true ): array {
		$ops = array();
		if ( $start > 0 ) {
			$ops[] = array( 'retain' => $start );
		}
		$ops[] = array(
			'retain'     => $end - $start,
			'attributes' => array( $format => $value ),
		);
		return $ops;
	}

	/**
	 * A format change a tab sends in parts, one per block.
	 *
	 * @param string  $id       Edit id.
	 * @param int     $base_seq The position the edit holds at.
	 * @param array[] $parts    The parts: each an edit_text payload.
	 * @return array Typed update.
	 */
	private static function format_in_parts( string $id, int $base_seq, array $parts ): array {
		return self::intent_update(
			array(
				'intentId'     => $id,
				'baseSeq'      => $base_seq,
				'type'         => 'edit_text',
				'payload'      => array(
					'syncId' => self::paragraph_id(),
					'field'  => 'content',
					'ops'    => self::format_steps( 1, 4, 'bold' ),
				),
				'payloadParts' => $parts,
			)
		);
	}

	public function test_an_edit_a_tab_sends_in_parts_is_applied_to_each_block() {
		// Someone splits the paragraph after its second letter.
		$split = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'peer-split',
						'baseSeq'  => 0,
						'type'     => 'split_block',
						'payload'  => array(
							'syncId'    => self::paragraph_id(),
							'field'     => 'content',
							'offset'    => 2,
							'newSyncId' => 'peer-tail',
						),
					)
				),
			),
			array( 'client_id' => 202 )
		);
		$this->assertSame( 'applied', $split['verdicts'][0]['status'] );

		/*
		 * A tab had made letters 1 to 4 bold and had not sent that yet
		 * when the split arrived. It adjusted its edit around the split:
		 * one part for each block. It sends the edit that way.
		 */
		$result = $this->poll(
			array(
				self::format_in_parts(
					'bold-in-parts',
					1,
					array(
						array(
							'syncId' => self::paragraph_id(),
							'field'  => 'content',
							'ops'    => self::format_steps( 1, 2, 'bold' ),
						),
						array(
							'syncId' => 'peer-tail',
							'field'  => 'content',
							'ops'    => self::format_steps( 0, 2, 'bold' ),
						),
					)
				),
			)
		);
		$this->assertSame( 'applied', $result['verdicts'][0]['status'] );

		$engine = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$doc    = $engine->document_at( $this->room(), 2 );
		$spans  = array();
		foreach ( $doc['root'] as $block ) {
			$spans[ $block['syncId'] ] = $block['fields']['content']['formats'];
		}
		$this->assertSame(
			array(
				array(
					'start'  => 1,
					'end'    => 2,
					'format' => 'bold',
				),
			),
			$spans[ self::paragraph_id() ]
		);
		$this->assertSame(
			array(
				array(
					'start'  => 0,
					'end'    => 2,
					'format' => 'bold',
				),
			),
			$spans['peer-tail']
		);
	}

	public function test_parts_a_tab_sends_are_refused_when_they_cannot_be_used() {
		$part = array(
			'syncId' => self::paragraph_id(),
			'field'  => 'content',
			'ops'    => self::format_steps( 0, 1, 'bold' ),
		);

		$result = $this->poll(
			array(
				// No parts at all.
				self::format_in_parts( 'no-parts', 0, array() ),
				// One part is not an edit in parts.
				self::format_in_parts( 'one-part', 0, array( $part ) ),
				// A part that is not a payload of the edit's type.
				self::format_in_parts( 'bad-part', 0, array( $part, array( 'syncId' => 'x' ) ) ),
			)
		);

		foreach ( $result['verdicts'] as $verdict ) {
			$this->assertSame( 'discarded', $verdict['status'] );
			$this->assertSame( 'invalid-payload', $verdict['reason'] );
		}
		$this->assertCount( 3, $result['verdicts'] );
	}

	/**
	 * The check for markup that needs approval reads every part of an
	 * edit, not only the payload the edit names.
	 */
	public function test_a_part_with_protected_markup_holds_the_edit_for_approval() {
		$this->revoke_unfiltered_html();
		$split = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'peer-split',
						'baseSeq'  => 0,
						'type'     => 'split_block',
						'payload'  => array(
							'syncId'    => self::paragraph_id(),
							'field'     => 'content',
							'offset'    => 2,
							'newSyncId' => 'peer-tail',
						),
					)
				),
			),
			array( 'client_id' => 202 )
		);
		$this->assertSame( 'applied', $split['verdicts'][0]['status'] );

		$result = $this->poll(
			array(
				self::format_in_parts(
					'script-in-a-part',
					1,
					array(
						array(
							'syncId' => self::paragraph_id(),
							'field'  => 'content',
							'ops'    => self::format_steps( 1, 2, 'bold' ),
						),
						array(
							'syncId' => 'peer-tail',
							'field'  => 'content',
							'ops'    => self::format_steps( 0, 2, 'obj|{"html":"<script>x</script>"}' ),
						),
					)
				),
			)
		);
		$this->assertSame(
			array(
				'intentId' => 'script-in-a-part',
				'status'   => 'held',
				'reason'   => WP_Intent_Log_Engine::HOLD_REQUIRES_APPROVAL,
			),
			$result['verdicts'][0]
		);
	}

	public function test_malformed_intent_and_server_emitted_types_are_rejected() {
		$bad_type = $this->poll(
			array(
				array(
					'type' => WP_Intent_Log_Engine::UPDATE_TYPE_SNAPSHOT,
					'data' => wp_json_encode( array( 'doc' => array( 'root' => array() ) ) ),
				),
			)
		);
		// A row of a type only the server writes is refused by itself, by
		// its place in the request. The request is still answered.
		$this->assertSame(
			array(
				array(
					'row'    => 0,
					'status' => 'discarded',
					'reason' => 'invalid-type',
				),
			),
			$bad_type['verdicts']
		);

		// A malformed envelope discards PER-INTENT (a request-level 400 would
		// let one bad row starve every valid edit in the batch and wedge
		// the author's outbox in a permanent retry loop).
		$malformed = $this->poll(
			array(
				array(
					'type' => WP_Intent_Log_Engine::UPDATE_TYPE_INTENT,
					'data' => wp_json_encode( array( 'intentId' => 'x' ) ),
				),
			)
		);
		$this->assertSame(
			array(
				'intentId' => 'x',
				'status'   => 'discarded',
				'reason'   => 'invalid-payload',
			),
			$malformed['verdicts'][0]
		);

		// baseSeq beyond the log head is malformed, not a crash.
		$future = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'f-1',
						'baseSeq'  => 99,
						'type'     => 'remove_block',
						'payload'  => array( 'syncId' => self::paragraph_id() ),
					)
				),
			)
		);
		$this->assertSame( 'invalid-payload', $future['verdicts'][0]['reason'] );

		// A valid intent in the SAME batch as a malformed one still lands.
		$mixed    = $this->poll(
			array(
				array(
					'type' => WP_Intent_Log_Engine::UPDATE_TYPE_INTENT,
					'data' => wp_json_encode( array( 'intentId' => 'bad-1' ) ),
				),
				self::intent_update(
					array(
						'intentId' => 'good-1',
						'baseSeq'  => 0,
						'type'     => 'edit_text',
						'payload'  => self::text_edit( self::paragraph_id(), 0, 0, 'still lands ' ),
					)
				),
			)
		);
		$statuses = array_column( $mixed['verdicts'], 'status', 'intentId' );
		$this->assertSame( 'discarded', $statuses['bad-1'] );
		$this->assertSame( 'applied', $statuses['good-1'] );
	}

	public function test_payload_schema_violations_void_per_intent_not_500() {
		// Unknown vocabulary type.
		$unknown = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'v-1',
						'baseSeq'  => 0,
						'type'     => 'teleport_block',
						'payload'  => array( 'syncId' => self::paragraph_id() ),
					)
				),
			)
		);
		$this->assertSame( 'invalid-payload', $unknown['verdicts'][0]['reason'] );

		// Known type, wrong-typed field (a length must be a whole number
		// above zero). Pre-validation this fataled inside typed planner code.
		$wrong_type = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'v-2',
						'baseSeq'  => 0,
						'type'     => 'edit_text',
						'payload'  => array(
							'syncId' => self::paragraph_id(),
							'field'  => 'content',
							'ops'    => array(
								array( 'retain' => 'NaN' ),
								array( 'insert' => 'x' ),
							),
						),
					)
				),
			)
		);
		$this->assertSame( 'invalid-payload', $wrong_type['verdicts'][0]['reason'] );

		// Missing required field.
		$missing = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'v-3',
						'baseSeq'  => 0,
						'type'     => 'edit_text',
						'payload'  => array(
							'syncId' => self::paragraph_id(),
							'field'  => 'content',
						),
					)
				),
			)
		);
		$this->assertSame( 'invalid-payload', $missing['verdicts'][0]['reason'] );

		// Steps that are not in the one form the library writes: a keep at
		// the end, and an insert after the delete it replaces.
		foreach (
			array(
				'v-ops-1' => array( array( 'insert' => 'x' ), array( 'retain' => 2 ) ),
				'v-ops-2' => array( array( 'delete' => 1 ), array( 'insert' => 'x' ) ),
				'v-ops-3' => array(),
			) as $id => $ops
		) {
			$steps = $this->poll(
				array(
					self::intent_update(
						array(
							'intentId' => $id,
							'baseSeq'  => 0,
							'type'     => 'edit_text',
							'payload'  => array(
								'syncId' => self::paragraph_id(),
								'field'  => 'content',
								'ops'    => $ops,
							),
						)
					),
				)
			);
			$this->assertSame( 'invalid-payload', $steps['verdicts'][0]['reason'], $id );
		}

		// The three text edits of protocol 3 are no longer edit types.
		$removed = array(
			'insert_text'  => array(
				'syncId' => self::paragraph_id(),
				'field'  => 'content',
				'offset' => 0,
				'text'   => 'x',
			),
			'delete_text'  => array(
				'syncId'      => self::paragraph_id(),
				'field'       => 'content',
				'start'       => 0,
				'end'         => 2,
				'removedText' => 'He',
			),
			'replace_text' => array(
				'syncId'      => self::paragraph_id(),
				'field'       => 'content',
				'start'       => 0,
				'end'         => 2,
				'removedText' => 'He',
				'text'        => 'x',
			),
		);
		foreach ( $removed as $type => $payload ) {
			$old = $this->poll(
				array(
					self::intent_update(
						array(
							'intentId' => 'v-old-' . $type,
							'baseSeq'  => 0,
							'type'     => $type,
							'payload'  => $payload,
						)
					),
				)
			);
			$this->assertSame( 'discarded', $old['verdicts'][0]['status'], $type );
			$this->assertSame( 'invalid-payload', $old['verdicts'][0]['reason'], $type );
		}

		// A syncId containing `::` would silently break the frame-key
		// algebra (frame keys are `syncId::field`).
		$frame_breaker = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'v-4',
						'baseSeq'  => 0,
						'type'     => 'insert_block',
						'payload'  => array(
							'block'          => array(
								'syncId'    => 'evil::content',
								'blockType' => 'core/paragraph',
							),
							'parentId'       => null,
							'afterSiblingId' => null,
						),
					)
				),
			)
		);
		$this->assertSame( 'invalid-payload', $frame_breaker['verdicts'][0]['reason'] );

		// Extraneous payload fields are rejected (closed vocabulary).
		$extraneous = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'v-5',
						'baseSeq'  => 0,
						'type'     => 'remove_block',
						'payload'  => array(
							'syncId' => self::paragraph_id(),
							'sneaky' => true,
						),
					)
				),
			)
		);
		$this->assertSame(
			'invalid-payload',
			$extraneous['verdicts'][0]['reason']
		);
	}

	/**
	 * Sends N applied single-character inserts from one client.
	 *
	 * @param int $count     How many intents.
	 * @param int $base_seq  Engine seq the first intent observes.
	 * @param int $client_id Sending client.
	 */
	private function type_intents( int $count, int $base_seq, int $client_id = 101 ): void {
		for ( $i = 0; $i < $count; $i++ ) {
			$response = $this->poll(
				array(
					self::intent_update(
						array(
							'intentId' => "type-{$client_id}-" . ( $base_seq + $i ),
							'baseSeq'  => $base_seq + $i,
							'type'     => 'edit_text',
							'payload'  => self::text_edit( self::paragraph_id(), 0, 0, 'x' ),
						)
					),
				),
				array( 'client_id' => $client_id )
			);
			$this->assertSame( 'applied', $response['verdicts'][0]['status'], "intent at seq {$base_seq}+{$i}" );
		}
	}

	public function test_text_slices_survive_checkpoint_and_fresh_bootstrap() {
		$interval = static function () {
			return 3;
		};
		add_filter( 'wp_rtc_intent_log_checkpoint_interval', $interval );
		try {
			$this->poll();
			$target = self::paragraph_id();
			$this->poll(
				array(
					self::intent_update(
						array(
							'intentId' => 'split-for-checkpoint',
							'baseSeq'  => 0,
							'type'     => 'split_block',
							'payload'  => array(
								'syncId'    => $target,
								'field'     => 'content',
								'offset'    => 5,
								'newSyncId' => 'checkpoint-tail',
							),
						)
					),
				)
			);
			$result = $this->poll(
				array(
					self::intent_update(
						array(
							'intentId' => 'format-for-checkpoint',
							'baseSeq'  => 0,
							'type'     => 'edit_text',
							'payload'  => array(
								'syncId' => $target,
								'field'  => 'content',
								'ops'    => self::format_steps( 3, 8, 'bold' ),
							),
						)
					),
				),
				array( 'client_id' => 202 )
			);
			$this->assertSame( 'applied', $result['verdicts'][0]['status'] );
			$this->type_intents( 7, 2 );
			$join     = $this->poll( array(), array( 'client_id' => 303 ) );
			$snapshot = json_decode( $join['updates'][0]['data'], true );
			$this->assertNotEmpty( $snapshot['checkpoint'] );
			$this->assertGreaterThan( 2, $snapshot['seq'] );
			$head = WP_Intent_Log_Document::get_block( $snapshot['doc'], $target );
			$tail = WP_Intent_Log_Document::get_block( $snapshot['doc'], 'checkpoint-tail' );
			$span = $head['fields']['content']['formats'][0];
			$this->assertSame( 2, $span['end'] - $span['start'] );
			$this->assertSame(
				array(
					array(
						'start'  => 0,
						'end'    => 3,
						'format' => 'bold',
					),
				),
				$tail['fields']['content']['formats']
			);
			$this->assertStringNotContainsString( 'payloadParts', wp_json_encode( $snapshot['doc'] ) );
		} finally {
			remove_filter( 'wp_rtc_intent_log_checkpoint_interval', $interval );
		}
	}

	public function test_checkpoints_bound_history_preserve_proposals_and_reset_stale_clients() {
		$interval = static function () {
			return 3;
		};
		add_filter( 'wp_rtc_intent_log_checkpoint_interval', $interval );

		try {
			// An early escalation parks a proposal (pre-floor content that
			// must survive compaction).
			$this->poll(); // Genesis.
			$target = self::paragraph_id();
			$this->poll(
				array(
					self::intent_update(
						array(
							'intentId' => 'early-a',
							'baseSeq'  => 0,
							'type'     => 'set_attr',
							'payload'  => array(
								'syncId'      => $target,
								'key'         => 'align',
								'value'       => 'wide',
								'seenVersion' => 0,
							),
						)
					),
				)
			);
			$held = $this->poll(
				array(
					self::intent_update(
						array(
							'intentId' => 'early-b',
							'baseSeq'  => 0,
							'type'     => 'set_attr',
							'payload'  => array(
								'syncId'      => $target,
								'key'         => 'align',
								'value'       => 'full',
								'seenVersion' => 0,
							),
						)
					),
				),
				array( 'client_id' => 202 )
			);
			$this->assertSame( 'held', $held['verdicts'][0]['status'] );

			// Cross the interval twice: two checkpoints, one trim.
			$this->type_intents( 4, 1 );
			$this->type_intents( 4, 5 );

			// A fresh joiner bootstraps from a CHECKPOINT, not genesis.
			$join  = $this->poll( array(), array( 'client_id' => 303 ) );
			$types = array_column( $join['updates'], 'type' );
			$first = json_decode( $join['updates'][0]['data'], true );
			$this->assertSame( WP_Intent_Log_Engine::UPDATE_TYPE_SNAPSHOT, $join['updates'][0]['type'] );
			$this->assertNotEmpty( $first['checkpoint'] );
			$this->assertGreaterThan( 0, $first['seq'] );

			// The held proposal SURVIVED the trim.
			$proposals = array();
			foreach ( $join['updates'] as $update ) {
				if ( WP_Intent_Log_Engine::UPDATE_TYPE_HELD === $update['type'] ) {
					$proposals[] = json_decode( $update['data'], true );
				}
			}
			$this->assertCount( 1, $proposals );
			$this->assertSame( 'early-b', $proposals[0]['intent']['intentId'] );

			// History is bounded: far fewer rows than the 11+ ever written.
			$this->assertLessThan( 11, count( $join['updates'] ) );

			// A STALE cursor (below the trim floor) receives the retained
			// checkpoint as its first row — the reset bootstrap.
			$stale = $this->poll(
				array(),
				array(
					'client_id'       => 404,
					'afterRowId'      => 1,
					'engine_protocol' => WP_Intent_Log_Engine::PROTOCOL_VERSION,
				)
			);
			$this->assertSame( WP_Intent_Log_Engine::UPDATE_TYPE_SNAPSHOT, $stale['updates'][0]['type'] );
			$reset = json_decode( $stale['updates'][0]['data'], true );
			$this->assertNotEmpty( $reset['checkpoint'] );

			// An intent authored below the retention horizon settles as a
			// stale void instead of failing the request or mis-rebasing.
			$stale_write = $this->poll(
				array(
					self::intent_update(
						array(
							'intentId' => 'stale-1',
							'baseSeq'  => 0,
							'type'     => 'edit_text',
							'payload'  => self::text_edit( $target, 0, 0, 'late' ),
						)
					),
				),
				array( 'client_id' => 404 )
			);
			$this->assertSame(
				array(
					'intentId' => 'stale-1',
					'status'   => 'discarded',
					'reason'   => 'stale-base',
				),
				$stale_write['verdicts'][0]
			);
		} finally {
			remove_filter( 'wp_rtc_intent_log_checkpoint_interval', $interval );
		}
	}

	/**
	 * Holds one attr conflict and returns the losing intent id.
	 *
	 * @param string $suffix   Unique id suffix.
	 * @param int    $base_seq The room's newest position. Both writers saw
	 *                         it, and neither saw the other's write.
	 * @return string The held proposal id.
	 */
	private function escalate_attr_conflict( string $suffix, int $base_seq = 0 ): string {
		$target = self::paragraph_id();
		$this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => "win-$suffix",
						'baseSeq'  => $base_seq,
						'type'     => 'set_attr',
						'payload'  => array(
							'syncId'      => $target,
							'key'         => "k$suffix",
							'value'       => 'a',
							'seenVersion' => 0,
						),
					)
				),
			)
		);
		$response = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => "lose-$suffix",
						'baseSeq'  => $base_seq,
						'type'     => 'set_attr',
						'payload'  => array(
							'syncId'      => $target,
							'key'         => "k$suffix",
							'value'       => 'b',
							'seenVersion' => 0,
						),
					)
				),
			),
			array( 'client_id' => 202 )
		);
		$this->assertSame( 'held', $response['verdicts'][0]['status'] );
		return "lose-$suffix";
	}

	/**
	 * Builds one decision update row.
	 *
	 * @param string $held_edit_id Proposal id.
	 * @param string $decision  restored|dismissed.
	 * @return array Typed update.
	 */
	private static function decision_update( string $held_edit_id, string $decision ): array {
		return array(
			'type' => WP_Intent_Log_Engine::UPDATE_TYPE_DECIDED,
			'data' => wp_json_encode(
				array(
					'heldEditId' => $held_edit_id,
					'decision'   => $decision,
				)
			),
		);
	}

	public function test_proposals_carry_review_context_and_resolve_idempotently() {
		$held_edit_id = $this->escalate_attr_conflict( '1' );

		// The held row carries review context: settlement seq, server
		// time, and a content excerpt of the target block.
		$catchup   = $this->poll( array(), array( 'client_id' => 303 ) );
		$proposals = array_values(
			array_filter(
				$catchup['updates'],
				static function ( $update ) {
					return WP_Intent_Log_Engine::UPDATE_TYPE_HELD === $update['type'];
				}
			)
		);
		$this->assertCount( 1, $proposals );
		$proposal = json_decode( $proposals[0]['data'], true );
		$this->assertSame( $held_edit_id, $proposal['intent']['intentId'] );
		$this->assertArrayHasKey( 'heldAtSeq', $proposal );
		$this->assertArrayHasKey( 'heldAtTime', $proposal );
		$this->assertSame( 'Hello world', $proposal['context']['excerpt'] );

		// Resolving appends ONE row, stamped server-side, acked as resolved.
		$resolve = $this->poll(
			array( self::decision_update( $held_edit_id, 'dismissed' ) ),
			array( 'client_id' => 303 )
		);
		$this->assertSame(
			array(
				'intentId' => $held_edit_id,
				'status'   => 'decided',
			),
			$resolve['verdicts'][0]
		);
		$after     = $this->poll( array(), array( 'client_id' => 404 ) );
		$decisions = array_values(
			array_filter(
				$after['updates'],
				static function ( $update ) {
					return WP_Intent_Log_Engine::UPDATE_TYPE_DECIDED === $update['type'];
				}
			)
		);
		$this->assertCount( 1, $decisions );
		$decision = json_decode( $decisions[0]['data'], true );
		$this->assertSame( 'dismissed', $decision['decision'] );
		$this->assertSame( 'u' . self::$editor_id . 'c303', $decision['decidedBy'] );

		// Idempotent: re-resolving (or resolving an unknown id) acks
		// without growing the row count.
		$total    = $after['total_updates'];
		$again    = $this->poll(
			array(
				self::decision_update( $held_edit_id, 'accepted' ),
				self::decision_update( 'never-existed', 'dismissed' ),
			),
			array( 'client_id' => 303 )
		);
		$statuses = array_column( $again['verdicts'], 'status' );
		$this->assertSame( array( 'decided', 'decided' ), $statuses );
		$this->assertSame( $total, $again['total_updates'] );
	}

	public function test_compaction_drops_resolved_proposals_and_keeps_open_ones() {
		$interval = static function () {
			return 3;
		};
		add_filter( 'wp_rtc_intent_log_checkpoint_interval', $interval );

		try {
			$this->poll(); // Genesis.
			$kept_id     = $this->escalate_attr_conflict( 'kept' );
			$resolved_id = $this->escalate_attr_conflict( 'done', 1 );
			$this->poll(
				array( self::decision_update( $resolved_id, 'dismissed' ) ),
				array( 'client_id' => 505 )
			);

			// Cross the interval twice: checkpoint + trim.
			$this->type_intents( 4, 2 );
			$this->type_intents( 4, 6 );

			$join          = $this->poll( array(), array( 'client_id' => 606 ) );
			$held_edit_ids = array();
			foreach ( $join['updates'] as $update ) {
				if ( WP_Intent_Log_Engine::UPDATE_TYPE_HELD === $update['type'] ) {
					$decoded         = json_decode( $update['data'], true );
					$held_edit_ids[] = $decoded['intent']['intentId'];
				}
			}
			// The open proposal survives compaction; the resolved pair aged
			// out with the trim.
			$this->assertContains( $kept_id, $held_edit_ids );
			$this->assertNotContains( $resolved_id, $held_edit_ids );
		} finally {
			remove_filter( 'wp_rtc_intent_log_checkpoint_interval', $interval );
		}
	}

	public function test_debug_envelope_is_opt_in_and_gated() {
		$intent = static function ( string $id, int $base_seq = 0 ) {
			return self::intent_update(
				array(
					'intentId' => $id,
					'baseSeq'  => $base_seq,
					'type'     => 'edit_text',
					'payload'  => self::text_edit( self::paragraph_id(), 0, 0, 'x' ),
				)
			);
		};

		// Opt-in without the site gate: no envelope.
		$deny = static function () {
			return false;
		};
		add_filter( 'wp_rtc_debug_enabled', $deny );
		$response = $this->poll( array( $intent( 'dbg-1' ) ), array( 'debug' => true ) );
		$this->assertArrayNotHasKey( '_debug', $response );
		remove_filter( 'wp_rtc_debug_enabled', $deny );

		// Gate open + opt-in: engine facts attached.
		$allow = static function () {
			return true;
		};
		add_filter( 'wp_rtc_debug_enabled', $allow );
		try {
			// Made after the answer to the first: its position is 1.
			$response = $this->poll( array( $intent( 'dbg-2', 1 ) ), array( 'debug' => true ) );
			$this->assertArrayHasKey( '_debug', $response );
			$debug = $response['_debug'];
			$this->assertSame( 1, $debug['plan']['applied'] );
			$this->assertSame( 0, $debug['plan']['held'] );
			$this->assertFalse( $debug['checkpoint'] );
			$this->assertArrayHasKey( 'lock_wait_ms', $debug );
			$this->assertArrayHasKey( 'head_seq', $debug );
			$this->assertArrayHasKey( 'rows_returned', $debug );
			$this->assertArrayHasKey( 'total_rows', $debug );

			// Gate open but no opt-in: still no envelope.
			$response = $this->poll( array(), array( 'client_id' => 202 ) );
			$this->assertArrayNotHasKey( '_debug', $response );
		} finally {
			remove_filter( 'wp_rtc_debug_enabled', $allow );
		}
	}

	public function test_genesis_stamps_engine_lineage_on_a_read_poll() {
		// A pure READ initializes the room (genesis snapshot row). That
		// server-initiated first write must stamp the engine lineage, or a
		// site-level engine flip would let another engine append rows into
		// this room (the lineage check passes on null).
		$this->poll();

		$storage = new WP_RTC_Table_Storage();
		$this->assertSame(
			WP_Intent_Log_Engine::SLUG,
			$storage->get_room_engine( $this->room() )
		);
	}

	public function test_room_lineage_fences_an_engine_flip_with_409() {
		/*
		 * Write under intent-log, then flip the site to another engine.
		 * The plugin ships intent-log alone, so the other engine is the
		 * opaque-relay TEST FIXTURE.
		 */
		add_filter(
			'wp_rtc_engines',
			static function ( array $engines, WP_RTC_Storage $storage ): array {
				$engines[] = new Test_Opaque_Relay_Engine( $storage );
				return $engines;
			},
			10,
			2
		);
		$this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'l-1',
						'baseSeq'  => 0,
						'type'     => 'set_attr',
						'payload'  => array(
							'syncId'      => self::paragraph_id(),
							'key'         => 'align',
							'value'       => 'wide',
							'seenVersion' => 0,
						),
					)
				),
			)
		);
		add_filter( 'wp_rtc_engine_for_room', static fn() => Test_Opaque_Relay_Engine::SLUG );

		// The routes were built in set_up(), before the fixture engine was
		// registered. Build them again so the server knows the engine.
		global $wp_rest_server;
		$wp_rest_server = new Spy_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		$response = $this->poll(
			array(
				array(
					'type' => Test_Opaque_Relay_Engine::UPDATE_TYPE_UPDATE,
					'data' => base64_encode( 'opaque-bytes' ),
				),
			)
		);
		$this->assertErrorResponse( 'rest_sync_engine_mismatch', $response, 409 );
	}

	public function test_materialize_nests_children_inside_their_wrapper() {
		/*
		 * REGRESSION (fuzzer: nested group + save + reload rendered invalid
		 * recovery blocks): innerContent interleaves fragments with one null
		 * per child AT ITS POSITION. The wrapper used to serialize as a
		 * single open+close fragment, pushing every child OUTSIDE its
		 * wrapper element; the block validator rejected the markup on the
		 * next parse.
		 */
		$engine = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'nest-1',
						'baseSeq'  => 0,
						'type'     => 'insert_block',
						'payload'  => array(
							'block'          => array(
								'syncId'    => 'group-1',
								'blockType' => 'core/group',
								'attrs'     => array(
									'_wrapper' => array(
										'open'  => '<div class="wp-block-group">',
										'close' => '</div>',
									),
								),
								'children'  => array(
									array(
										'syncId'    => 'child-1',
										'blockType' => 'core/paragraph',
										'text'      => 'Inside',
										'attrs'     => array(
											'_wrapper' => array(
												'open'  => '<p>',
												'close' => '</p>',
											),
										),
									),
								),
							),
							'parentId'       => null,
							'afterSiblingId' => null,
						),
					)
				),
			)
		);

		$content = (string) $engine->materialize( $this->room() );

		$open  = strpos( $content, '<div class="wp-block-group">' );
		$child = strpos( $content, '<p>Inside</p>' );
		$close = strpos( $content, '</div>', (int) $open );
		$this->assertNotFalse( $open, 'group wrapper must open' );
		$this->assertNotFalse( $child, 'child must materialize' );
		$this->assertNotFalse( $close, 'group wrapper must close' );
		$this->assertLessThan( $child, $open, 'wrapper opens before the child' );
		$this->assertGreaterThan( $child, $close, 'child must sit INSIDE the wrapper element' );
	}

	public function test_materialize_round_trips_content_with_sync_ids() {
		$engine = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'm-1',
						'baseSeq'  => 0,
						'type'     => 'insert_block',
						'payload'  => array(
							'block'          => array(
								'syncId'    => 'fresh-block',
								'blockType' => 'core/paragraph',
								// Codec model: plain text + spans; the
								// wrapper element rides the internal attr.
								'text'      => 'Appended boldly',
								'formats'   => array(
									array(
										'start'  => 9,
										'end'    => 15,
										'format' => 'strong',
									),
								),
								'attrs'     => array(
									'_wrapper' => array(
										'open'  => '<p>',
										'close' => '</p>',
									),
								),
							),
							'parentId'       => null,
							'afterSiblingId' => self::paragraph_id(),
						),
					)
				),
			)
		);

		$content = $engine->materialize( $this->room() );
		$this->assertStringContainsString( '<p>Hello world</p>', $content );
		// Formats serialize back to markup through the codec.
		$this->assertStringContainsString( '<p>Appended <strong>boldly</strong></p>', $content );
		// Serialized attributes write `--` as \u002d\u002d, and an id can hold one.
		$this->assertStringContainsString( str_replace( '--', '\u002d\u002d', self::paragraph_id() ), $content );
		$this->assertStringContainsString( 'fresh-block', $content );
		$this->assertStringContainsString( 'wp:paragraph', $content );

		// The materialized content re-parses into the same document.
		$reparsed = parse_blocks( $content );
		$this->assertCount( 2, array_values( array_filter( array_column( $reparsed, 'blockName' ) ) ) );
	}

	/**
	 * Held rows currently in the room feed, decoded.
	 *
	 * @param int $client_id Polling client.
	 * @return array Decoded proposal payloads.
	 */
	private function proposal_rows( int $client_id = 909 ): array {
		$catchup = $this->poll( array(), array( 'client_id' => $client_id ) );
		$rows    = array();
		foreach ( $catchup['updates'] as $update ) {
			if ( WP_Intent_Log_Engine::UPDATE_TYPE_HELD === $update['type'] ) {
				$rows[] = json_decode( $update['data'], true );
			}
		}
		return $rows;
	}

	/**
	 * An edit_text intent update that puts the given format on "Hello".
	 *
	 * @param string $intent_id Intent id.
	 * @param string $format    Span format id.
	 * @return array Typed update.
	 */
	private static function format_intent( string $intent_id, string $format ): array {
		return self::intent_update(
			array(
				'intentId' => $intent_id,
				'baseSeq'  => 0,
				'type'     => 'edit_text',
				'payload'  => array(
					'syncId' => self::paragraph_id(),
					'field'  => 'content',
					'ops'    => self::format_steps( 0, 5, $format ),
				),
			)
		);
	}

	/**
	 * An edit_text intent update that types "x" inside "Hello", with the
	 * given format on the typed letter.
	 *
	 * @param string $intent_id Intent id.
	 * @param string $format    Span format id.
	 * @return array Typed update.
	 */
	private static function typing_with_format_intent( string $intent_id, string $format ): array {
		return self::intent_update(
			array(
				'intentId' => $intent_id,
				'baseSeq'  => 1,
				'type'     => 'edit_text',
				'payload'  => array(
					'syncId' => self::paragraph_id(),
					'field'  => 'content',
					'ops'    => array(
						array( 'retain' => 2 ),
						array(
							'insert'     => 'x',
							'attributes' => array( $format => true ),
						),
					),
				),
			)
		);
	}

	/**
	 * A link format that needs `unfiltered_html`: the filter for ordinary
	 * authors removes its `onclick`.
	 *
	 * @var string
	 */
	const PROTECTED_LINK = 'a|{"href":"https://example.com/","onclick":"x()"}';

	/**
	 * Revokes unfiltered_html from the current user via map_meta_cap
	 * (deterministic across single site and multisite; the test framework
	 * restores hooks between tests).
	 */
	private function revoke_unfiltered_html() {
		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap ) {
				return 'unfiltered_html' === $cap ? array( 'do_not_allow' ) : $caps;
			},
			10,
			2
		);
		$this->assertFalse( current_user_can( 'unfiltered_html' ) );
	}

	/**
	 * Grants unfiltered_html to the current user (multisite normally
	 * reserves it for super admins).
	 */
	private function grant_unfiltered_html() {
		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap ) {
				return 'unfiltered_html' === $cap ? array( 'exist' ) : $caps;
			},
			10,
			2
		);
		$this->assertTrue( current_user_can( 'unfiltered_html' ) );
	}

	/**
	 * An insert_block intent whose spec smuggles verbatim HTML through an
	 * object span.
	 *
	 * @param string $intent_id Intent id.
	 * @param string $html      The embedded fragment.
	 * @param string $txn_id    Optional unit id.
	 * @return array Typed update.
	 */
	private static function object_block_intent( string $intent_id, string $html, ?string $txn_id = null ): array {
		return self::intent_update(
			array(
				'intentId' => $intent_id,
				'txnId'    => $txn_id,
				'baseSeq'  => 0,
				'type'     => 'insert_block',
				'payload'  => array(
					'block'          => array(
						'syncId'    => 'kses-nb',
						'blockType' => 'core/paragraph',
						'fields'    => array(
							'content' => array(
								'text'    => "\u{FFFC}",
								'formats' => array(
									array(
										'start'  => 0,
										'end'    => 1,
										'format' => 'obj|' . wp_json_encode( array( 'html' => $html ), JSON_UNESCAPED_SLASHES ),
									),
								),
							),
						),
					),
					'parentId'       => null,
					'afterSiblingId' => self::paragraph_id(),
				),
			)
		);
	}

	public function test_protected_markup_from_filtered_author_parks_for_approval() {
		$this->revoke_unfiltered_html();

		$response = $this->poll(
			array( self::object_block_intent( 'kses-1', '<script>alert(1)</script>' ) )
		);
		$this->assertSame(
			array(
				'intentId' => 'kses-1',
				'status'   => 'held',
				'reason'   => WP_Intent_Log_Engine::HOLD_REQUIRES_APPROVAL,
			),
			$response['verdicts'][0]
		);

		// The held proposal is delivered like any other, with the reason,
		// server-side attribution, and review context.
		$proposals = $this->proposal_rows();
		$this->assertCount( 1, $proposals );
		$this->assertSame( 'requires-approval', $proposals[0]['reason'] );
		$this->assertSame( 'u' . self::$editor_id . 'c101', $proposals[0]['authorTabId'] );
		$this->assertArrayHasKey( 'heldAtSeq', $proposals[0] );
		$this->assertArrayHasKey( 'heldAtTime', $proposals[0] );

		// Nothing reached the document.
		$engine = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$this->assertStringNotContainsString( '<script>', (string) $engine->materialize( $this->room() ) );

		// Redelivery acks identically without a second held row.
		$again = $this->poll(
			array( self::object_block_intent( 'kses-1', '<script>alert(1)</script>' ) )
		);
		$this->assertSame( 'held', $again['verdicts'][0]['status'] );
		$this->assertCount( 1, $this->proposal_rows( 910 ) );

		// The proposal resolves like any other (a discard here).
		$resolve = $this->poll( array( self::decision_update( 'kses-1', 'dismissed' ) ) );
		$this->assertSame( 'decided', $resolve['verdicts'][0]['status'] );
	}

	public function test_benign_formats_from_filtered_author_apply() {
		$this->revoke_unfiltered_html();

		$response = $this->poll(
			array( self::format_intent( 'kses-ok', 'a|{"href":"https://example.com/"}' ) )
		);
		$this->assertSame( 'applied', $response['verdicts'][0]['status'] );

		$engine  = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$content = $engine->materialize( $this->room() );
		$this->assertStringContainsString( '<a href="https://example.com/">Hello</a>', $content );
	}

	public function test_a_protected_format_on_kept_text_from_filtered_author_is_held() {
		$this->revoke_unfiltered_html();

		$response = $this->poll( array( self::format_intent( 'kses-keep', self::PROTECTED_LINK ) ) );
		$this->assertSame(
			array(
				'intentId' => 'kses-keep',
				'status'   => 'held',
				'reason'   => WP_Intent_Log_Engine::HOLD_REQUIRES_APPROVAL,
			),
			$response['verdicts'][0]
		);

		$engine = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$this->assertStringNotContainsString( 'onclick', (string) $engine->materialize( $this->room() ) );
	}

	public function test_typing_inside_protected_markup_as_filtered_author_is_held() {
		// An author who may publish any markup puts the link on "Hello".
		$this->grant_unfiltered_html();
		$applied = $this->poll( array( self::format_intent( 'kses-link', self::PROTECTED_LINK ) ) );
		$this->assertSame( 'applied', $applied['verdicts'][0]['status'] );

		// Another author types inside the link. The typed letter carries
		// the protected format, so it is held, although the field has that
		// format already.
		$this->revoke_unfiltered_html();
		$typed = $this->poll( array( self::typing_with_format_intent( 'kses-type', self::PROTECTED_LINK ) ) );
		$this->assertSame(
			array(
				'intentId' => 'kses-type',
				'status'   => 'held',
				'reason'   => WP_Intent_Log_Engine::HOLD_REQUIRES_APPROVAL,
			),
			$typed['verdicts'][0]
		);

		$engine = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$block  = WP_Intent_Log_Document::get_block( $engine->document_at( $this->room(), 1 ), self::paragraph_id() );
		$this->assertSame( 'Hello world', $block['fields']['content']['text'] );
	}

	public function test_typing_inside_ordinary_markup_as_filtered_author_applies() {
		$this->revoke_unfiltered_html();
		$applied = $this->poll( array( self::format_intent( 'kses-strong', 'strong' ) ) );
		$this->assertSame( 'applied', $applied['verdicts'][0]['status'] );

		$typed = $this->poll( array( self::typing_with_format_intent( 'kses-type', 'strong' ) ) );
		$this->assertSame( 'applied', $typed['verdicts'][0]['status'] );

		$engine = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$this->assertStringContainsString( '<strong>Hexllo</strong> world', (string) $engine->materialize( $this->room() ) );
	}

	public function test_typing_inside_protected_markup_as_privileged_author_applies() {
		$this->grant_unfiltered_html();
		$applied = $this->poll( array( self::format_intent( 'kses-link', self::PROTECTED_LINK ) ) );
		$this->assertSame( 'applied', $applied['verdicts'][0]['status'] );

		$typed = $this->poll( array( self::typing_with_format_intent( 'kses-type', self::PROTECTED_LINK ) ) );
		$this->assertSame( 'applied', $typed['verdicts'][0]['status'] );

		$engine = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$block  = WP_Intent_Log_Document::get_block( $engine->document_at( $this->room(), 2 ), self::paragraph_id() );
		$this->assertSame(
			array(
				'text'    => 'Hexllo world',
				'formats' => array(
					array(
						'start'  => 0,
						'end'    => 6,
						'format' => self::PROTECTED_LINK,
					),
				),
			),
			$block['fields']['content']
		);
	}

	public function test_removing_protected_markup_as_filtered_author_parks_for_approval() {
		// A privileged author lands a block whose markup rides an object
		// span over the placeholder character (the custom HTML block shape).
		$this->grant_unfiltered_html();
		$applied = $this->poll(
			array( self::object_block_intent( 'kses-app', '<script>alert(1)</script>' ) )
		);
		$this->assertSame( 'applied', $applied['verdicts'][0]['status'] );

		$engine = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$this->assertStringContainsString( '<script>alert(1)</script>', (string) $engine->materialize( $this->room() ) );

		/*
		 * A filtered author's attempt to REMOVE the protected format parks
		 * instead of applying. This is the off half of a filtered author's
		 * format replacement (a custom HTML block edit turns one off and one on):
		 * letting it apply would strip the approved markup out of the
		 * canonical document without review while the on half parks.
		 */
		$this->revoke_unfiltered_html();
		$protected = 'obj|' . wp_json_encode( array( 'html' => '<script>alert(1)</script>' ), JSON_UNESCAPED_SLASHES );
		$off       = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'kses-off',
						'baseSeq'  => 1,
						'type'     => 'edit_text',
						'payload'  => array(
							'syncId' => 'kses-nb',
							'field'  => 'content',
							'ops'    => self::format_steps( 0, 1, $protected, null ),
						),
					)
				),
			)
		);
		$this->assertSame(
			array(
				'intentId' => 'kses-off',
				'status'   => 'held',
				'reason'   => WP_Intent_Log_Engine::HOLD_REQUIRES_APPROVAL,
			),
			$off['verdicts'][0]
		);

		// The approved markup is still in the canonical document.
		$this->assertStringContainsString( '<script>alert(1)</script>', (string) $engine->materialize( $this->room() ) );
	}

	/**
	 * A set_property intent (entity property register write).
	 *
	 * @param string $intent_id Intent id.
	 * @param string $name      Property name.
	 * @param mixed  $value     Property value.
	 * @return array Typed update.
	 */
	private static function property_intent( string $intent_id, string $name, $value ): array {
		return self::intent_update(
			array(
				'intentId' => $intent_id,
				'baseSeq'  => 0,
				'type'     => 'set_property',
				'payload'  => array(
					'name'        => $name,
					'value'       => $value,
					'seenVersion' => 0,
				),
			)
		);
	}

	public function test_protected_markup_in_a_property_value_parks_for_approval() {
		$this->revoke_unfiltered_html();

		$response = $this->poll(
			array(
				self::property_intent(
					'kses-prop',
					'title',
					'Title <script>alert(1)</script>'
				),
			)
		);
		$this->assertSame(
			array(
				'intentId' => 'kses-prop',
				'status'   => 'held',
				'reason'   => WP_Intent_Log_Engine::HOLD_REQUIRES_APPROVAL,
			),
			$response['verdicts'][0]
		);
	}

	public function test_benign_property_values_from_filtered_author_apply() {
		$this->revoke_unfiltered_html();

		$response = $this->poll(
			array(
				self::property_intent( 'prop-ok-1', 'title', 'Hello <em>world</em>' ),
				self::property_intent( 'prop-ok-2', 'sticky', true ),
				self::property_intent( 'prop-ok-3', 'featured_media', 42 ),
				// Meta registers: object values pass through the same lane;
				// benign string leaves apply.
				self::property_intent(
					'prop-ok-4',
					'meta.settings',
					array(
						'color' => 'red',
						'sizes' => array( 1, 2 ),
					)
				),
			)
		);
		$statuses = wp_list_pluck( $response['verdicts'], 'status' );
		$this->assertSame( array( 'applied', 'applied', 'applied', 'applied' ), $statuses );
	}

	public function test_protected_markup_inside_a_meta_object_value_parks_for_approval() {
		$this->revoke_unfiltered_html();

		$response = $this->poll(
			array(
				self::property_intent(
					'kses-meta-obj',
					'meta.widget',
					array( 'inner' => '<script>alert(1)</script>' )
				),
			)
		);
		$this->assertSame( 'held', $response['verdicts'][0]['status'] );
		$this->assertSame(
			WP_Intent_Log_Engine::HOLD_REQUIRES_APPROVAL,
			$response['verdicts'][0]['reason']
		);
	}

	public function test_plain_text_markup_is_entity_encoded_and_applies() {
		$this->revoke_unfiltered_html();

		$response = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'kses-text',
						'baseSeq'  => 0,
						'type'     => 'edit_text',
						'payload'  => self::text_edit( self::paragraph_id(), 0, 0, '<script>x</script> ' ),
					)
				),
			)
		);
		$this->assertSame( 'applied', $response['verdicts'][0]['status'] );

		$engine  = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$content = $engine->materialize( $this->room() );
		$this->assertStringNotContainsString( '<script>', $content );
		$this->assertStringContainsString( '&lt;script&gt;', $content );
	}

	public function test_protected_insert_block_parks_its_whole_unit() {
		$this->revoke_unfiltered_html();

		$response = $this->poll(
			array(
				self::object_block_intent( 'kses-b1', '<script>x</script>', 'kses-txn' ),
				self::intent_update(
					array(
						'intentId' => 'kses-b2',
						'txnId'    => 'kses-txn',
						'baseSeq'  => 0,
						'type'     => 'edit_text',
						'payload'  => self::text_edit( 'kses-nb', 1, 0, ' benign tail' ),
					)
				),
			)
		);

		// The WHOLE unit parks: the benign member depends on the held
		// block existing, so applying it alone would be meaningless.
		$reasons = array_column( $response['verdicts'], 'reason' );
		$this->assertSame( array( 'requires-approval', 'requires-approval' ), $reasons );
		$this->assertCount( 2, $this->proposal_rows() );

		$engine = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$this->assertStringNotContainsString( 'kses-nb', (string) $engine->materialize( $this->room() ) );
	}

	public function test_wrapper_attr_injection_parks_for_approval() {
		$this->revoke_unfiltered_html();

		$response = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'kses-w1',
						'baseSeq'  => 0,
						'type'     => 'set_attr',
						'payload'  => array(
							'syncId'      => self::paragraph_id(),
							'key'         => '_wrapper',
							'value'       => array(
								'open'  => '<script>',
								'close' => '</script>',
							),
							'seenVersion' => 0,
						),
					)
				),
			)
		);
		$this->assertSame( 'held', $response['verdicts'][0]['status'] );
		$this->assertSame( 'requires-approval', $response['verdicts'][0]['reason'] );

		// A benign wrapper (the codec's own shape for wrapped blocks) is
		// fine.
		$benign = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'kses-w2',
						'baseSeq'  => 0,
						'type'     => 'set_attr',
						'payload'  => array(
							'syncId'      => self::paragraph_id(),
							'key'         => '_wrapper',
							'value'       => array(
								'open'  => '<pre class="wp-block-code">',
								'close' => '</pre>',
							),
							'seenVersion' => 0,
						),
					)
				),
			)
		);
		$this->assertSame( 'applied', $benign['verdicts'][0]['status'] );
	}

	public function test_unfiltered_html_users_author_protected_markup_directly() {
		$this->grant_unfiltered_html();

		$response = $this->poll(
			array( self::object_block_intent( 'kses-priv', '<script>x</script>' ) )
		);
		$this->assertSame( 'applied', $response['verdicts'][0]['status'] );

		$engine = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$this->assertStringContainsString( '<script>x</script>', (string) $engine->materialize( $this->room() ) );
	}

	public function test_raw_attr_markup_parks_for_approval_core_html_shape() {
		$this->revoke_unfiltered_html();

		// A Custom HTML block travels the ATTR lane, not the codec field
		// lane (its content attribute has no html/rich-text source): the
		// script rides insert_block attrs and would be re-emitted as raw
		// markup by the block's save() in every collaborator's editor.
		$response = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'kses-raw1',
						'baseSeq'  => 0,
						'type'     => 'insert_block',
						'payload'  => array(
							'block'          => array(
								'syncId'    => 'kses-raw-nb',
								'blockType' => 'core/html',
								'attrs'     => array(
									'content' => '<script>alert(1)</script>',
								),
							),
							'parentId'       => null,
							'afterSiblingId' => self::paragraph_id(),
						),
					)
				),
			)
		);
		$this->assertSame( 'held', $response['verdicts'][0]['status'] );
		$this->assertSame( 'requires-approval', $response['verdicts'][0]['reason'] );

		// Editing an existing block's raw attr is gated the same way.
		$set_attr = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'kses-raw2',
						'baseSeq'  => 0,
						'type'     => 'set_attr',
						'payload'  => array(
							'syncId'      => self::paragraph_id(),
							'key'         => 'content',
							'value'       => '<script>alert(2)</script>',
							'seenVersion' => 0,
						),
					)
				),
			)
		);
		$this->assertSame( 'held', $set_attr['verdicts'][0]['status'] );
		$this->assertSame( 'requires-approval', $set_attr['verdicts'][0]['reason'] );

		// Benign attr strings — including kses-allowed markup and nested
		// values — still apply for filtered users.
		$benign = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'kses-raw3',
						'baseSeq'  => 0,
						'type'     => 'set_attr',
						'payload'  => array(
							'syncId'      => self::paragraph_id(),
							'key'         => 'metadata',
							'value'       => array(
								'name'    => 'My block',
								'caption' => '<em>fine</em>',
							),
							'seenVersion' => 0,
						),
					)
				),
			)
		);
		$this->assertSame( 'applied', $benign['verdicts'][0]['status'] );
	}

	public function test_attr_value_transitions_are_judged_whole_not_as_deltas() {
		$this->revoke_unfiltered_html();

		// A "near-script" is kses-clean text: it applies for anyone.
		$near = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'kses-t1',
						'baseSeq'  => 0,
						'type'     => 'insert_block',
						'payload'  => array(
							'block'          => array(
								'syncId'    => 'kses-t-nb',
								'blockType' => 'core/html',
								'attrs'     => array(
									'content' => '[script]alert(1);[/script]',
								),
							),
							'parentId'       => null,
							'afterSiblingId' => self::paragraph_id(),
						),
					)
				),
			)
		);
		$this->assertSame( 'applied', $near['verdicts'][0]['status'] );

		/*
		 * Another (filtered) user swaps the square brackets for angle
		 * brackets. Attr writes are register writes carrying the COMPLETE
		 * new value — there is no delta lane for attrs — so the edit is
		 * judged on its full bytes and parks, even though every prior
		 * state of the attr was benign.
		 */
		$swapped = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'kses-t2',
						'baseSeq'  => 1,
						'type'     => 'set_attr',
						'payload'  => array(
							'syncId'      => 'kses-t-nb',
							'key'         => 'content',
							'value'       => '<script>alert(1);</script>',
							'seenVersion' => 0,
						),
					)
				),
			),
			array( 'client_id' => 202 )
		);
		$this->assertSame( 'held', $swapped['verdicts'][0]['status'] );
		$this->assertSame( 'requires-approval', $swapped['verdicts'][0]['reason'] );

		// The document still holds the benign value.
		$engine  = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$content = (string) $engine->materialize( $this->room() );
		$this->assertStringContainsString( '[script]alert(1);[/script]', $content );
		$this->assertStringNotContainsString( '<script>alert(1);</script>', $content );

		// Even a PARTIAL bracket swap parks: kses alters incomplete
		// tag-like fragments too, and any alteration means protected.
		$partial = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'kses-t3',
						'baseSeq'  => 1,
						'type'     => 'set_attr',
						'payload'  => array(
							'syncId'      => 'kses-t-nb',
							'key'         => 'content',
							'value'       => '<script]alert(1);[/script]',
							'seenVersion' => 0,
						),
					)
				),
			),
			array( 'client_id' => 303 )
		);
		$this->assertSame( 'held', $partial['verdicts'][0]['status'] );
	}

	/**
	 * An insert_block intent for a block written as post content, read
	 * the way the server reads a post. `$attrs` adds the attributes the
	 * editor reads out of the markup (an image's `url`), which a tab
	 * sends too.
	 *
	 * @param string $intent_id Intent id.
	 * @param string $markup    The block as post content.
	 * @param array  $attrs     Attributes to add.
	 * @return array Typed update.
	 */
	private static function saved_block_intent( string $intent_id, string $markup, array $attrs = array() ): array {
		$spec           = WP_Intent_Log_Engine::blocks_to_specs( parse_blocks( $markup ), self::$post_id, array( 9 ) )[0];
		$spec['syncId'] = 'saved-nb';
		$spec['attrs']  = array_merge( $spec['attrs'], $attrs );

		return self::intent_update(
			array(
				'intentId' => $intent_id,
				'baseSeq'  => 0,
				'type'     => 'insert_block',
				'payload'  => array(
					'block'          => $spec,
					'parentId'       => null,
					'afterSiblingId' => self::paragraph_id(),
				),
			)
		);
	}

	/**
	 * Blocks as the editor saves them. The filter writes each of them
	 * another way and removes nothing.
	 *
	 * @return array[] Block markup, attributes the editor adds.
	 */
	public static function data_blocks_the_filter_only_rewrites(): array {
		return array(
			'an empty image'                    => array(
				'<!-- wp:image --><figure class="wp-block-image"><img alt=""/></figure><!-- /wp:image -->',
			),
			'an image with a query in its URL'  => array(
				'<!-- wp:image --><figure class="wp-block-image"><img src="https://example.com/photo.jpg?w=800&amp;h=600" alt="Salt &amp; pepper"/></figure><!-- /wp:image -->',
				array(
					'url' => 'https://example.com/photo.jpg?w=800&h=600',
					'alt' => 'Salt & pepper',
				),
			),
			'an image with a caption'           => array(
				'<!-- wp:image --><figure class="wp-block-image"><img src="https://example.com/photo.jpg" alt=""/><figcaption class="wp-element-caption">A caption</figcaption></figure><!-- /wp:image -->',
				array( 'url' => 'https://example.com/photo.jpg' ),
			),
			'a separator'                       => array(
				'<!-- wp:separator --><hr class="wp-block-separator has-alpha-channel-opacity"/><!-- /wp:separator -->',
			),
			'a file with a download button'     => array(
				'<!-- wp:file {"href":"https://example.com/f.pdf"} --><div class="wp-block-file"><a href="https://example.com/f.pdf">A file</a><a href="https://example.com/f.pdf" class="wp-block-file__button wp-element-button" download>Download</a></div><!-- /wp:file -->',
			),
			'a cover with an image'             => array(
				'<!-- wp:cover {"url":"https://example.com/c.jpg","dimRatio":50} --><div class="wp-block-cover"><img class="wp-block-cover__image-background" alt="" src="https://example.com/c.jpg" data-object-fit="cover"/><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><div class="wp-block-cover__inner-container"></div></div><!-- /wp:cover -->',
			),
			'an embed with & in its URL'        => array(
				'<!-- wp:embed {"url":"https://www.youtube.com/watch?v=dQw4w9WgXcQ\u0026t=10s","type":"video","providerNameSlug":"youtube"} --><figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube"><div class="wp-block-embed__wrapper">' . "\n" . 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&amp;t=10s' . "\n" . '</div></figure><!-- /wp:embed -->',
			),
			'an inline image with a style'      => array(
				'<!-- wp:paragraph --><p>Text <img class="wp-image-12" style="width: 150px;" src="https://example.com/a.jpg" alt=""> more</p><!-- /wp:paragraph -->',
			),
			'custom HTML with single quotes'    => array(
				"<!-- wp:html --><p class='x'>Tom & Jerry</p><!-- /wp:html -->",
			),
			'custom HTML with a style'          => array(
				'<!-- wp:html --><p style="color: red;">Styled</p><!-- /wp:html -->',
			),
			'custom HTML as an attribute'       => array(
				'<!-- wp:html --><!-- /wp:html -->',
				array( 'content' => "<p class='x' style=\"color: red;\">Tom & Jerry<br /></p>" ),
			),
			'a link that opens in a new tab'    => array(
				'<!-- wp:paragraph --><p>A <a href="https://example.com/?a=1&amp;b=2" target="_blank" rel="noreferrer noopener">link</a></p><!-- /wp:paragraph -->',
			),
			'text with < and > as an attribute' => array(
				'<!-- wp:image --><figure class="wp-block-image"><img alt="1 &lt; 2 &gt; 0"/></figure><!-- /wp:image -->',
				array( 'alt' => '1 < 2 > 0' ),
			),
		);
	}

	/**
	 * @dataProvider data_blocks_the_filter_only_rewrites
	 *
	 * @param string $markup The block as post content.
	 * @param array  $attrs  Attributes the editor adds.
	 */
	public function test_a_block_the_filter_only_rewrites_applies_for_a_filtered_author( string $markup, array $attrs = array() ) {
		$this->revoke_unfiltered_html();

		$response = $this->poll( array( self::saved_block_intent( 'harmless', $markup, $attrs ) ) );

		$this->assertSame( 'applied', $response['verdicts'][0]['status'] );
		$this->assertCount( 0, $this->proposal_rows() );
	}

	/**
	 * The same blocks with something the filter removes. They stay next
	 * to the blocks above on purpose: a looser comparison must not let
	 * one of these through.
	 *
	 * @return array[] Block markup, attributes the editor adds.
	 */
	public static function data_blocks_the_filter_changes(): array {
		return array(
			'an image with an event attribute'           => array(
				'<!-- wp:image --><figure class="wp-block-image"><img src="https://example.com/photo.jpg" alt="" onerror="alert(1)"/></figure><!-- /wp:image -->',
			),
			'an image wrapper with an event attribute'   => array(
				'<!-- wp:image --><figure class="wp-block-image" onclick="alert(1)"><img alt=""/></figure><!-- /wp:image -->',
			),
			'an image linked to a script URL'            => array(
				'<!-- wp:image --><figure class="wp-block-image"><a href="javascript:alert(1)"><img src="https://example.com/photo.jpg" alt=""/></a></figure><!-- /wp:image -->',
			),
			'an image with a script URL as an attribute' => array(
				'<!-- wp:image --><figure class="wp-block-image"><img alt=""/></figure><!-- /wp:image -->',
				array( 'caption' => '<a href="javascript:alert(1)">x</a>' ),
			),
			'a separator with an event attribute'        => array(
				'<!-- wp:separator --><hr class="wp-block-separator" onmouseover="alert(1)"/><!-- /wp:separator -->',
			),
			'a file button with an event attribute'      => array(
				'<!-- wp:file --><div class="wp-block-file"><a href="https://example.com/f.pdf" class="wp-block-file__button" download onclick="alert(1)">Download</a></div><!-- /wp:file -->',
			),
			'a script'                                   => array(
				'<!-- wp:html --><script>alert(1)</script><!-- /wp:html -->',
			),
			'an iframe'                                  => array(
				'<!-- wp:html --><iframe src="https://example.com/"></iframe><!-- /wp:html -->',
			),
			'a style the filter removes a part of'       => array(
				'<!-- wp:html --><p style="color: red; behavior: url(x.htc);">Styled</p><!-- /wp:html -->',
			),
			'an inline image with an unsafe URL'         => array(
				'<!-- wp:paragraph --><p>Text <img src="javascript:alert(1)" alt=""/> more</p><!-- /wp:paragraph -->',
			),
		);
	}

	/**
	 * @dataProvider data_blocks_the_filter_changes
	 *
	 * @param string $markup The block as post content.
	 * @param array  $attrs  Attributes the editor adds.
	 */
	public function test_a_block_the_filter_changes_is_held_for_a_filtered_author( string $markup, array $attrs = array() ) {
		$this->revoke_unfiltered_html();

		$response = $this->poll( array( self::saved_block_intent( 'unsafe', $markup, $attrs ) ) );

		$this->assertSame(
			array(
				'intentId' => 'unsafe',
				'status'   => 'held',
				'reason'   => WP_Intent_Log_Engine::HOLD_REQUIRES_APPROVAL,
			),
			$response['verdicts'][0]
		);
	}

	/**
	 * One edit for each place an edit can carry markup, each carrying the
	 * given fragment there.
	 *
	 * @param string $html The fragment.
	 * @return array[] Intent envelopes, by the name of the place.
	 */
	private static function edits_carrying( string $html ): array {
		// Raw HTML inside a block's text travels as a format with this name.
		$raw_html = 'obj|' . wp_json_encode( array( 'html' => $html ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$wrapper  = array(
			'open'  => $html,
			'close' => '',
		);

		$set_attr = static function ( string $key, $value ): array {
			return array(
				'intentId' => 'carry',
				'type'     => 'set_attr',
				'payload'  => array(
					'syncId'      => 'carry-nb',
					'key'         => $key,
					'value'       => $value,
					'seenVersion' => 0,
				),
			);
		};

		$insert_block = static function ( array $parts ): array {
			return array(
				'intentId' => 'carry',
				'type'     => 'insert_block',
				'payload'  => array(
					'block'          => array_merge(
						array(
							'syncId'    => 'carry-nb',
							'blockType' => 'core/html',
						),
						$parts
					),
					'parentId'       => null,
					'afterSiblingId' => null,
				),
			);
		};

		$edit_text = static function ( array $ops ): array {
			return array(
				'intentId' => 'carry',
				'type'     => 'edit_text',
				'payload'  => array(
					'syncId' => 'carry-nb',
					'field'  => 'content',
					'ops'    => $ops,
				),
			);
		};

		$text_with_raw_html = array(
			'text'    => "\u{FFFC}",
			'formats' => array(
				array(
					'start'  => 0,
					'end'    => 1,
					'format' => $raw_html,
				),
			),
		);

		return array(
			'an attribute'                         => $set_attr( 'content', $html ),
			'a value deep inside an attribute'     => $set_attr( 'body', array( array( 'cells' => array( array( 'content' => $html ) ) ) ) ),
			'the outer element'                    => $set_attr( '_wrapper', $wrapper ),
			'a post field'                         => array(
				'intentId' => 'carry',
				'type'     => 'set_property',
				'payload'  => array(
					'name'        => 'meta.note',
					'value'       => array( 'note' => $html ),
					'seenVersion' => 0,
				),
			),
			'an attribute of a new block'          => $insert_block( array( 'attrs' => array( 'content' => $html ) ) ),
			'the outer element of a new block'     => $insert_block( array( 'attrs' => array( '_wrapper' => $wrapper ) ) ),
			'raw HTML in the text of a new block'  => $insert_block( array( 'fields' => array( 'content' => $text_with_raw_html ) ) ),
			'raw HTML in the short text form'      => $insert_block( $text_with_raw_html ),
			'a block inside a new block'           => $insert_block(
				array(
					'children' => array(
						array(
							'syncId'    => 'carry-child',
							'blockType' => 'core/html',
							'attrs'     => array( 'content' => $html ),
						),
					),
				)
			),
			'raw HTML put on text'                 => $edit_text( self::format_steps( 0, 1, $raw_html ) ),
			'raw HTML taken off text'              => $edit_text( self::format_steps( 2, 3, $raw_html, null ) ),
			'raw HTML typed as an object'          => $edit_text(
				array(
					array(
						'insert'     => "\u{FFFC}",
						'attributes' => array( $raw_html => true ),
					),
				)
			),
			'raw HTML in one part of a split edit' => array(
				'intentId'     => 'carry',
				'type'         => 'edit_text',
				'payload'      => array(
					'syncId' => 'carry-nb',
					'field'  => 'content',
					'ops'    => array( array( 'retain' => 1 ) ),
				),
				'payloadParts' => array(
					array(
						'syncId' => 'carry-nb',
						'field'  => 'content',
						'ops'    => array( array( 'retain' => 1 ) ),
					),
					array(
						'syncId' => 'carry-other',
						'field'  => 'content',
						'ops'    => self::format_steps( 0, 1, $raw_html ),
					),
				),
			),
		);
	}

	/**
	 * Ways to write markup that the filter writes another way. A browser
	 * reads the same content in both.
	 *
	 * @return array[] Fragments.
	 */
	public static function data_markup_the_filter_only_rewrites(): array {
		return array(
			'a void element closed with /'       => array( '<figure class="wp-block-image"><img alt=""/></figure>' ),
			'a void element closed with space /' => array( 'One<br />two' ),
			'attributes not in a to z order'     => array( '<img src="https://example.com/a.jpg" class="wp-image-12" alt="">' ),
			'a bare & in an attribute'           => array( '<img src="https://example.com/a.jpg?w=800&h=600" alt=""/>' ),
			'a bare & in text'                   => array( 'Salt & pepper' ),
			'a bare & in a URL'                  => array( 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=10s' ),
			'a bare < in text'                   => array( '1 < 2 and 3 > 2' ),
			'single quotes'                      => array( "<p class='x'>Tom</p>" ),
			'a table cell outside a table'       => array( "<td class='a'>cell</td>" ),
			'capital letters'                    => array( '<P CLASS="x">Tom</P>' ),
			'a ; at the end of a style'          => array( '<p style="color: red; background-color: blue;">Styled</p>' ),
			'download with an empty value'       => array( '<a class="b" download="" href="https://example.com/f.pdf">x</a>' ),
			'download in capital letters'        => array( "<a href=\"https://example.com/f.pdf\" DOWNLOAD=''>x</a>" ),
			'a bare & before a reference name'   => array( '<a href="https://example.com/page?id=3&section=2&copy=1">x</a>' ),
			'a value without quotes'             => array( '<a href=https://example.com/>x</a>' ),
			'a space before the end of a tag'    => array( '<p class="x" >Tom</p >' ),
			'a line break between attributes'    => array( "<img alt=\"\"\n\tsrc=\"https://example.com/a.jpg\">" ),
			'a reference the filter writes anew' => array( 'Caf&#x00E9; &#X41; &unknown; &amp; &lt;b&gt;' ),
			'a quote inside single quotes'       => array( "<img alt='5\" nails' src=\"https://example.com/a.jpg\">" ),
			'letters outside ASCII'              => array( '<img alt="Fünf — 五" src="https://example.com/ü.jpg?a=1&b=2"/>' ),
			'spaces around a ; in a style'       => array( '<p style="color: red ; background-color: blue ;;">Styled</p>' ),
			'a ; after a style text in quotes'   => array( '<p style="font-family: \'Open Sans\', sans-serif;">Styled</p>' ),
			'spaces around a ; beside quotes'    => array( "<p style='font-family: \"Open Sans\", sans-serif ; color: red ;'>Styled</p>" ),
			'a ; after an address in quotes'     => array( '<p style="background-image: url(\'https://example.com/a.jpg\') ; color: red;">Styled</p>' ),
			'a ; after an address with no quote' => array( '<p style="background-image:url(https://example.com/a.jpg);color:red;">Styled</p>' ),
			'a ; after brackets in a style'      => array( '<p style="width: calc(100% - 2px);">Styled</p>' ),
			'a bare & in a textarea'             => array( '<textarea>Fish & Chips</textarea>' ),
			'a textarea with attributes'         => array( "<textarea rows='2' name=\"note\">Fish & Chips</textarea >" ),
			'a < in a quoted value'              => array( "<img alt='1 < 2' src=\"https://example.com/a.jpg\"/>" ),
			'a < that starts nothing in a value' => array( '<img alt="I <3 cats, 1 < 2 <" src="https://example.com/a.jpg"/>' ),
			'every one of them together'         => array( "<FIGURE Class='wp-block-image'><IMG SRC=\"https://example.com/a.jpg?w=8&h=6\" Style=\"width: 150px;\" Alt='Salt & pepper'/><br /></FIGURE>" ),
		);
	}

	/**
	 * @dataProvider data_markup_the_filter_only_rewrites
	 *
	 * @param string $html The fragment.
	 */
	public function test_markup_the_filter_only_rewrites_needs_no_approval( string $html ) {
		$this->assertNotSame( $html, wp_kses_post( $html ), 'The filter no longer rewrites this fragment, so it tests nothing.' );

		foreach ( self::edits_carrying( $html ) as $place => $intent ) {
			$this->assertFalse( WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent ), "Held as $place." );
		}
	}

	/**
	 * Markup the filter removes something from, in as many spellings as
	 * the list above allows.
	 *
	 * @return array[] Fragments.
	 */
	public static function data_markup_the_filter_changes(): array {
		return array(
			'a script'                                    => array( '<script>alert(1)</script>' ),
			// A reader that knows where a tag is allowed drops these tags, and the attribute with them.
			'an event attribute on a table cell'          => array( '<td onclick="alert(1)">cell</td>' ),
			'an event attribute on a table row'           => array( '<tr onclick="alert(1)"><td>x</td></tr>' ),
			'an event attribute on a list item'           => array( '<li onclick="alert(1)">x' ),
			'an event attribute on a caption'             => array( '<caption onclick="alert(1)">x</caption>' ),
			'an event attribute'                          => array( '<img src="a.jpg" onerror="alert(1)"/>' ),
			'an event attribute without quotes'           => array( '<img src=a.jpg onerror=alert(1) />' ),
			'an event attribute in single quotes'         => array( "<a href='x' onclick='x()'>y</a>" ),
			'an event attribute in capital letters'       => array( '<A HREF="x" ONCLICK="x()">y</A>' ),
			'a script URL'                                => array( '<a href="javascript:alert(1)">x</a>' ),
			'a script URL written with a reference'       => array( '<a href="&#106;avascript:alert(1)">x</a>' ),
			'a script URL with a tab in it'               => array( '<a href="java&#9;script:alert(1)">x</a>' ),
			'a data URL'                                  => array( '<img src="data:image/png;base64,AAAA" alt=""/>' ),
			'an iframe'                                   => array( '<iframe src="https://example.com/"></iframe>' ),
			'an object'                                   => array( '<object data="x.pdf" type="application/pdf"></object>' ),
			'a form'                                      => array( '<form action="/x"><input name="a"></form>' ),
			'a style element'                             => array( '<style>body{display:none}</style>' ),
			'a meta element'                              => array( '<meta http-equiv="refresh" content="0;url=https://example.com/">' ),
			'a base element'                              => array( '<base href="https://example.com/">' ),
			'an svg that hides an image'                  => array( '<svg><style><img src=x onerror=alert(1)></style></svg>' ),
			'a style with a removed declaration'          => array( '<p style="color:red;behavior:url(x.htc);">x</p>' ),
			'a style with a line break in a value'        => array( '<p style="margin: 0' . "\n" . 'auto">x</p>' ),
			'a tag that does not end'                     => array( '<img src=x onerror=alert(1) ' ),
			'a tag with a wrong bracket'                  => array( '<script]alert(1);[/script]' ),
			'an element that takes the rest as text'      => array( '<textarea><script>x</script>' ),
			'a closing / on an element that is not void'  => array( '<div/>' ),
			'download with a file name'                   => array( '<a download="f.pdf" href="https://example.com/f.pdf">x</a>' ),
			'download beside an event attribute'          => array( '<a download="" onclick="x()" href="f.pdf">x</a>' ),
			// Only `download` on a link may have an empty value where the filter wants none.
			'download named twice'                        => array( '<a download="" href="f.pdf" download="f.pdf">x</a>' ),
			'an empty download on an image'               => array( '<img src="a.jpg" alt="" download="">' ),
			'an empty event attribute'                    => array( '<img src="a.jpg" alt="" onerror="">' ),
			'an empty attribute the filter does not know' => array( '<p contenteditable="">x</p>' ),
			'a block comment the filter closes'           => array( '<p>a</p><!-- wp:foo -->' ),
			'a script in capital letters'                 => array( '<SCRIPT>alert(1)</SCRIPT>' ),
			'a script with a space in its end tag'        => array( '<script >alert(1)</script >' ),
			// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Test data, never printed.
			'a script source'                             => array( '<script src="https://example.com/x.js"></script>' ),
			'an event attribute after a /'                => array( '<img/src="a.jpg"/onerror="alert(1)">' ),
			'an event attribute after a line break'       => array( "<img src=\"a.jpg\"\nonerror=\"alert(1)\">" ),
			'an event attribute on an end tag look-alike' => array( '<p>x</p><p onmouseover="x()">y</p>' ),
			'a script URL in capital letters'             => array( '<a href="JaVaScRiPt:alert(1)">x</a>' ),
			'a script URL after a space'                  => array( '<a href=" javascript:alert(1)">x</a>' ),
			'a script URL with a line break in it'        => array( "<a href=\"java\nscript:alert(1)\">x</a>" ),
			'a script URL with a named reference'         => array( '<a href="javascript&colon;alert(1)">x</a>' ),
			'a script URL with a reference and no ;'      => array( '<a href="&#x6A&#x61vascript:alert(1)">x</a>' ),
			'a vbscript URL'                              => array( '<a href="vbscript:x">x</a>' ),
			'a script URL in an image source'             => array( '<img src="javascript:alert(1)" alt=""/>' ),
			'a script URL in a form action'               => array( '<button formaction="javascript:alert(1)">x</button>' ),
			'a style with an expression'                  => array( '<img src="x.jpg" alt="" style="width: expression(alert(1));">' ),
			'a style with a script URL'                   => array( '<p style="color: red; background-image: url(javascript:alert(1));">x</p>' ),
			'a style with a comment'                      => array( '<p style="color: red; /* x */ width: 5px;">x</p>' ),
			// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Test data, never printed.
			'a link element'                              => array( '<link rel="stylesheet" href="https://example.com/x.css"/>' ),
			'an embed element'                            => array( '<embed src="https://example.com/x.swf"/>' ),
			'an input'                                    => array( '<input type="text" name="a" autofocus onfocus="x()"/>' ),
			'math with a link'                            => array( '<math><mi xlink:href="javascript:alert(1)">x</mi></math>' ),
			'an svg with an event attribute'              => array( '<svg onload="alert(1)"/>' ),
			'an unknown element'                          => array( '<x-widget data-a="1">x</x-widget>' ),
			'an attribute the filter does not know'       => array( '<p contenteditable="true">x</p>' ),
			'a comment that ends early'                   => array( '<!--><script>alert(1)</script>-->' ),
			'a comment that does not end'                 => array( '<p>x</p><!-- <script>alert(1)</script>' ),
			'a character data section'                    => array( '<![CDATA[<script>alert(1)</script>]]>' ),
			'a document type'                             => array( '<!DOCTYPE html><p>x</p>' ),
			'a processing instruction'                    => array( '<?php echo 1; ?>' ),
			'an end tag with no name'                     => array( '<p>x</>y</p>' ),
			'an end tag with an event attribute'          => array( '<p>x</p onclick="x()"><embed src="x.swf">' ),
			'a quote that does not end'                   => array( '<a href="x>y</a>' ),
			'a tag cut after its name'                    => array( 'text <img' ),
			'a tag cut inside a value'                    => array( '<a href="https://example.com/' ),
			'a < before a letter in text'                 => array( '1 <b and no end' ),
			'a null byte in a tag name'                   => array( "<scr\0ipt>alert(1)</scr\0ipt>" ),
			'a null byte in a script URL'                 => array( "<a href=\"java\0script:alert(1)\">x</a>" ),
			/*
			 * A browser reads a `<` before a null byte as text. A program
			 * that removes the null byte (`wp_kses_no_null()`) leaves a tag.
			 */
			'a null byte after a <'                       => array( "<\0img src=x onerror=alert(1)>" ),
			'a null byte after the < of a script'         => array( "<\0script>alert(1)</script>" ),
			'a null byte after the < of an end tag'       => array( "<p>x<\0/p><img src=x onerror=alert(1)>" ),
			'a null byte in a reference'                  => array( "&\0lt;b&\0gt;" ),
			'a null byte in text'                         => array( "Fish \0 Chips" ),
			'a null byte at the end of text'              => array( "Fish & Chips\0" ),
			'a null byte in a value'                      => array( "<img src=\"a.jpg\" alt=\"a\0b\"/>" ),
			'a null byte in a comment'                    => array( "<!-- a\0b -->" ),
			'a null byte in a textarea'                   => array( "<textarea>a\0b</textarea>" ),
			'a title element'                             => array( '<title><script>alert(1)</script></title>' ),
			'an element the browser shows as text'        => array( '<xmp><script>alert(1)</script></xmp>' ),
			'an element with no script support text'      => array( '<noscript><p title="</noscript><img src=x onerror=alert(1)>">' ),
			/*
			 * A browser reads the first of two attributes with one name,
			 * and the text codec reads the last one.
			 */
			'an address named twice'                      => array( '<a href="x" href="javascript:alert(1)">y</a>' ),
			'an address named twice, in capital letters'  => array( '<a href="x" HREF="javascript:alert(1)">y</a>' ),
			'an address named twice, without a space'     => array( '<a href="x"href="javascript:alert(1)">y</a>' ),
			'an address named twice, without quotes'      => array( '<a href=x href=javascript:alert(1)>y</a>' ),
			'an address named twice, after a > in quotes' => array( '<a title=">" href="x" href="javascript:alert(1)">y</a>' ),
			'an image source named twice'                 => array( '<img alt="" src="x.jpg" src="javascript:alert(1)"/>' ),
			'a class named twice'                         => array( '<a class="a" class="a" href="x">y</a>' ),
			'a textarea attribute named twice'            => array( '<textarea name="a" name="b">Fish & Chips</textarea>' ),
			// To a browser each `javascript:` link below is text. This plugin's text codec reads it as a link.
			'a link inside a closing tag'                 => array( '<div></p foo=a"b bar="</div><a href=javascript:alert(1)>x</a><p>"><div></div></p>' ),
			'a link inside a quoted closing tag value'    => array( '<div></p bar="</div><a href=javascript:alert(1)>x</a><p>"><div></div></p>' ),
			'a closing tag with an attribute'             => array( '<p class=\'a\'>x</p class="b">' ),
			'a link after a quote in a bare value'        => array( '<div><img alt=a"b title="</div><a href=\'javascript:alert(1)\'>click</a>"><div></div>' ),
			'a link after attributes parted by a slash'   => array( '<div><img/alt="a"/title="</div><a href=\'javascript:alert(1)\'>click</a>"><div></div>' ),
			'a link after attributes with no space'       => array( '<div><img alt="a"title="</div><a href=\'javascript:alert(1)\'>click</a>"><div></div>' ),
			'a link inside a textarea'                    => array( '<div><textarea></div><a href=javascript:alert(1)>x</a><p></textarea><div></div></p>' ),
			'a quoted link inside a textarea'             => array( '<div class=\'a\'><textarea></div><a href="javascript:alert(1)">x</a><p></textarea><div></div></p>' ),
			'a link inside a comment'                     => array( '<div class=\'a\'><!-- </div><a href="javascript:alert(1)">x</a> --><div></div>' ),
			// Inside `<math>` a browser reads the content of a `<title>` or a `<textarea>` as tags.
			'a tag in a title inside math'                => array( '<math><title><img src=x onerror=alert(1)></title></math>' ),
			'a tag in a textarea inside math'             => array( '<math><textarea><img src=x onerror=alert(1)></textarea></math>' ),
			'a tag in a text inside math'                 => array( '<math><mtext><img src=x onerror=alert(1)></mtext></math>' ),
			'a vertical tab between two addresses'        => array( "<a href=/safe\x0Bhref=javascript:alert(1)>x</a>" ),
			'a no-break space between two addresses'      => array( "<a href=/safe\u{00A0}href=javascript:alert(1)>x</a>" ),
			'a vertical tab before a quoted value'        => array( "<a title=\x0B\"x > y\" href=\"/safe\">x</a>" ),
			// Inside a `<textarea>` or a `<script>` a browser ends the element at its closing tag, in a quoted value too.
			'a textarea end and a tag in a quoted value'  => array( '<a title="</textarea><img src=x onerror=alert(1)>">x</a>' ),
			'a script end and a tag in a quoted value'    => array( "<img alt='</script><img src=x onerror=alert(1)>' src=\"a.jpg\"/>" ),
			'a tag start in a quoted value'               => array( '<img alt="see <figure 2" src="a.jpg"/>' ),
			'a comment start in a quoted value'           => array( '<img alt="<!--" src="a.jpg"/>' ),
			'a < in a value without quotes'               => array( '<a href=/a<b>x</a>' ),
			// The filter divides a style at every `;` and takes the spaces around it out, inside a text too.
			'a ; in a quoted text of a style'             => array( '<p style="--label:\'Buy; Now\';">X</p>' ),
			'a ; in a double-quoted text of a style'      => array( "<p style='--label:\"Buy ; Now\"'>X</p>" ),
			'a ; in a later quoted text of a style'       => array( '<p style="--a:\'x\' ; --b:\'y; z\' ; color: red">X</p>' ),
			'a ; and a tab in a quoted text of a style'   => array( "<p style=\"--label:'Buy;\tNow'\">X</p>" ),
			'a ; in a style text that never ends'         => array( '<p style="--label:\'Buy; Now">X</p>' ),
			'a ; in square brackets of a style'           => array( '<p style="--label:[Buy; Now];">X</p>' ),
			'a quote in a style address without quotes'   => array( '<p style="--x:url(a\'b);--y:\'); color: red; --z:\'q\'">X</p>' ),
			'a vertical tab before a ; in a style'        => array( "<p style=\"color:red\x0B;\">X</p>" ),
		);
	}

	/**
	 * @dataProvider data_markup_the_filter_changes
	 *
	 * @param string $html The fragment.
	 */
	public function test_markup_the_filter_changes_needs_approval( string $html ) {
		foreach ( self::edits_carrying( $html ) as $place => $intent ) {
			$this->assertTrue( WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent ), "Not held as $place." );
		}
	}

	/**
	 * The filter takes the spaces around every `;` of a style out. Inside
	 * a text in quotes that changes what the page shows, so it is not
	 * only another way to write the same style.
	 */
	public function test_a_semicolon_inside_a_quoted_style_text_ends_no_declaration() {
		$changed = '<p style="--label:\'Buy; Now\';">X</p>';
		$this->assertStringContainsString( 'Buy;Now', wp_kses_post( $changed ) );
		foreach ( self::edits_carrying( $changed ) as $place => $intent ) {
			$this->assertTrue( WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent ), "Not held as $place." );
		}

		// The same style with no `;` in the text loses only its last `;`.
		$rewritten = '<p style="--label:\'Buy Now\';">X</p>';
		$this->assertNotSame( $rewritten, wp_kses_post( $rewritten ) );
		$this->assertStringContainsString( 'Buy Now', wp_kses_post( $rewritten ) );
		foreach ( self::edits_carrying( $rewritten ) as $place => $intent ) {
			$this->assertFalse( WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent ), "Held as $place." );
		}
	}

	/**
	 * WordPress has two parsers for its filter. The old one cuts a tag at
	 * the first `>`, a quoted one too, so it changes this image and the
	 * image is held. The new one (WordPress 7.2) only rewrites it.
	 */
	public function test_a_greater_than_sign_in_a_quoted_value_follows_the_filter() {
		if ( ! function_exists( 'wp_sanitize_html_kses' ) ) {
			$this->markTestSkipped( 'This WordPress has only the old parser.' );
		}

		$image = '<img alt="1 > 0" src="example.jpg"/>';

		add_filter( 'wp_kses_force_legacy_parser', '__return_false', 99 );
		$this->assertSame( '<img alt="1 &gt; 0" src="example.jpg">', wp_kses_post( $image ) );
		foreach ( self::edits_carrying( $image ) as $place => $intent ) {
			$this->assertFalse( WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent ), "Held as $place with the new parser." );
		}

		add_filter( 'wp_kses_force_legacy_parser', '__return_true', 100 );
		foreach ( self::edits_carrying( $image ) as $place => $intent ) {
			$this->assertTrue( WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent ), "Not held as $place with the old parser." );
		}
	}

	/**
	 * The same unsafe markup, for the filter's old parser.
	 *
	 * @return array[] Fragments.
	 */
	public static function data_markup_the_old_parser_changes(): array {
		$fragments = self::data_markup_the_filter_changes();

		// The old parser keeps the `/` of `<div/>`, so an author can save it.
		unset( $fragments['a closing / on an element that is not void'] );

		return $fragments;
	}

	/**
	 * @dataProvider data_markup_the_old_parser_changes
	 *
	 * @param string $html The fragment.
	 */
	public function test_markup_the_filter_changes_needs_approval_with_the_old_parser( string $html ) {
		add_filter( 'wp_kses_force_legacy_parser', '__return_true', 100 );

		foreach ( self::edits_carrying( $html ) as $place => $intent ) {
			$this->assertTrue( WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent ), "Not held as $place." );
		}
	}

	/**
	 * This plugin's text codec reads markup with its own rules. What it
	 * writes back for markup that needs no approval must need none
	 * either, or the codec read something a browser does not.
	 *
	 * @dataProvider data_markup_the_filter_only_rewrites
	 *
	 * @param string $html The fragment.
	 */
	public function test_markup_that_needs_no_approval_reads_the_same_in_the_text_codec( string $html ) {
		$written_back = WP_Intent_Log_Rich_Text::field_to_html( WP_Intent_Log_Rich_Text::html_to_field( $html ) );

		foreach ( self::edits_carrying( $written_back ) as $place => $intent ) {
			$this->assertFalse( WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent ), "Held as $place: $written_back" );
		}
	}

	/**
	 * The places of edits_carrying() where this plugin joins the markup
	 * to other content: raw HTML inside a text field, and the opening
	 * half of a block's wrapper.
	 *
	 * @param string $html Markup to carry.
	 * @return array[] Edits, by the name of the place.
	 */
	private static function edits_joining( string $html ): array {
		return array_intersect_key(
			self::edits_carrying( $html ),
			array_flip(
				array(
					'the outer element',
					'the outer element of a new block',
					'raw HTML in the text of a new block',
					'raw HTML in the short text form',
					'raw HTML put on text',
					'raw HTML taken off text',
					'raw HTML typed as an object',
					'raw HTML in one part of a split edit',
				)
			)
		);
	}

	/**
	 * A new block whose text is made of these pieces, in order. A piece
	 * in an array is raw HTML, and a string is typed text.
	 *
	 * @param array $pieces  The pieces.
	 * @param array $formats Formats over the whole text.
	 * @return array Edit.
	 */
	private static function block_of_pieces( array $pieces, array $formats = array() ): array {
		$text  = '';
		$spans = array();
		foreach ( $pieces as $piece ) {
			if ( is_array( $piece ) ) {
				$start   = WP_Intent_Log_Document::text_length( $text );
				$text   .= "\u{FFFC}";
				$spans[] = array(
					'start'  => $start,
					'end'    => $start + 1,
					'format' => 'obj|' . wp_json_encode( array( 'html' => $piece[0] ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
				);
			} else {
				$text .= $piece;
			}
		}
		foreach ( $formats as $format ) {
			$spans[] = array(
				'start'  => 0,
				'end'    => WP_Intent_Log_Document::text_length( $text ),
				'format' => $format,
			);
		}

		return array(
			'intentId' => 'pieces',
			'type'     => 'insert_block',
			'payload'  => array(
				'block'          => array(
					'syncId'    => 'pieces-nb',
					'blockType' => 'core/paragraph',
					'attrs'     => array(
						'_wrapper' => array(
							'open'  => '<p>',
							'close' => '</p>',
						),
					),
					'fields'    => array(
						'content' => array(
							'text'    => $text,
							'formats' => $spans,
						),
					),
				),
				'parentId'       => null,
				'afterSiblingId' => null,
			),
		);
	}

	/**
	 * Each piece of raw HTML is judged alone, and the server writes the
	 * pieces one after the other. Two pieces that are text alone must
	 * not make a tag together.
	 *
	 *     '1 <' . 'img src=x onerror=alert(1)>'
	 */
	public function test_pieces_that_join_into_a_tag_need_approval() {
		$this->assertTrue(
			WP_Intent_Log_Engine::intent_requires_unfiltered_html( self::block_of_pieces( array( array( '1 <' ), array( 'img src=x onerror=alert(1)>' ) ) ) ),
			'Two pieces of raw HTML.'
		);
		$this->assertTrue(
			WP_Intent_Log_Engine::intent_requires_unfiltered_html( self::block_of_pieces( array( array( '1 <' ), 'img src=x onerror=alert(1) x=' ) ) ),
			'A piece of raw HTML and typed text.'
		);
		$this->assertTrue(
			WP_Intent_Log_Engine::intent_requires_unfiltered_html( self::block_of_pieces( array( array( '<b>bold</b> <' ), array( 'script>alert(1)</script>' ) ) ) ),
			'Two pieces that make a script.'
		);

		// The same text in one piece is a real tag, and the filter removes it.
		$this->assertTrue(
			WP_Intent_Log_Engine::intent_requires_unfiltered_html( self::block_of_pieces( array( array( '1 <img src=x onerror=alert(1)>' ) ) ) ),
			'One piece.'
		);
		// A `<` that the next piece cannot continue is only text.
		$this->assertFalse(
			WP_Intent_Log_Engine::intent_requires_unfiltered_html( self::block_of_pieces( array( array( '1 < 2' ), array( 'img src=x onerror=alert(1)>' ) ) ) ),
			'Two pieces of text.'
		);
	}

	/**
	 * Raw HTML that ends with a `<`.
	 *
	 * @return array[] Fragments.
	 */
	public static function data_markup_that_ends_with_a_less_than_sign(): array {
		return array(
			'after text'         => array( '1 <' ),
			'after a tag'        => array( '<b>bold</b> <' ),
			'after another <'    => array( '1 <<' ),
			'after a reference'  => array( 'Fish &amp; Chips <' ),
			'after a line break' => array( "1\n<" ),
		);
	}

	/**
	 * @dataProvider data_markup_that_ends_with_a_less_than_sign
	 *
	 * @param string $html The fragment.
	 */
	public function test_markup_that_ends_with_a_less_than_sign_needs_approval_where_it_is_joined( string $html ) {
		$joined = self::edits_joining( $html );
		$this->assertCount( 8, $joined );
		foreach ( $joined as $place => $intent ) {
			$this->assertTrue( WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent ), "Not held as $place." );
		}

		/*
		 * A value this plugin joins to nothing can end with a `<`. A title
		 * does for a moment while its author types `1 < 2`.
		 */
		foreach ( array_diff_key( self::edits_carrying( $html ), $joined ) as $place => $intent ) {
			$this->assertFalse( WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent ), "Held as $place." );
		}
	}

	/**
	 * Raw HTML that changes how a browser reads the content after it.
	 *
	 * @return array[] Fragments.
	 */
	public static function data_markup_that_is_not_whole(): array {
		return array(
			'an open textarea'                 => array( '<textarea>' ),
			'an open textarea with attributes' => array( '<textarea rows="2" name="note">' ),
			'an open title'                    => array( '<title>' ),
			'a tag that ends inside a value'   => array( '<div title="' ),
			'a tag with no end'                => array( '<p><img alt="a" ' ),
			'a comment with no end'            => array( '<p><!-- ' ),
		);
	}

	/**
	 * @dataProvider data_markup_that_is_not_whole
	 *
	 * @param string $html The fragment.
	 */
	public function test_markup_that_is_not_whole_needs_approval_where_it_is_joined( string $html ) {
		foreach ( array(
			'new' => '__return_false',
			'old' => '__return_true',
		) as $parser => $forced ) {
			add_filter( 'wp_kses_force_legacy_parser', $forced, 100 );
			foreach ( self::edits_joining( $html ) as $place => $intent ) {
				$this->assertTrue( WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent ), "Not held as $place with the $parser parser." );
			}
			remove_filter( 'wp_kses_force_legacy_parser', $forced, 100 );
		}
	}

	/**
	 * Raw HTML at each moment while its author types it, in a block that
	 * holds it as one piece (classic content, a paragraph edited as
	 * HTML). The piece is sent after each key.
	 *
	 * @return array[] The piece so far, whether it needs approval.
	 */
	public static function data_raw_html_while_it_is_typed(): array {
		return array(
			'<'                               => array( '<', true ),
			'<b'                              => array( '<b', true ),
			'<b>'                             => array( '<b>', false ),
			'<b>bold'                         => array( '<b>bold', false ),
			'<b>bold<'                        => array( '<b>bold<', true ),
			'<b>bold</'                       => array( '<b>bold</', true ),
			'<b>bold</b'                      => array( '<b>bold</b', true ),
			'<b>bold</b>'                     => array( '<b>bold</b>', false ),
			'<a href="'                       => array( '<a href="', true ),
			'<a href="https://example.com/"'  => array( '<a href="https://example.com/"', true ),
			'<a href="https://example.com/">' => array( '<a href="https://example.com/">', false ),
			'<!--'                            => array( '<!--', true ),
			'<!-- note'                       => array( '<!-- note', true ),
			'<!-- note -->'                   => array( '<!-- note -->', false ),
			'<img src="a.jpg'                 => array( '<img src="a.jpg', true ),
			'<img src="a.jpg">'               => array( '<img src="a.jpg">', false ),
			'<textarea>'                      => array( '<textarea>', true ),
			'<textarea>abc'                   => array( '<textarea>abc', true ),
			'<textarea>abc</textarea>'        => array( '<textarea>abc</textarea>', false ),
			'1 <'                             => array( '1 <', true ),
			'1 < 2'                           => array( '1 < 2', false ),
			'I <3 WP'                         => array( 'I <3 WP', false ),
			'a<b'                             => array( 'a<b', true ),
			'Fish &'                          => array( 'Fish &', false ),
			'Fish &am'                        => array( 'Fish &am', false ),
			'Fish &amp;'                      => array( 'Fish &amp;', false ),
			'Fish &amp; Chips'                => array( 'Fish &amp; Chips', false ),
		);
	}

	/**
	 * @dataProvider data_raw_html_while_it_is_typed
	 *
	 * @param string $html           The piece so far.
	 * @param bool   $needs_approval Whether it needs approval.
	 */
	public function test_raw_html_is_judged_at_each_moment_while_it_is_typed( string $html, bool $needs_approval ) {
		foreach ( array(
			'new' => '__return_false',
			'old' => '__return_true',
		) as $parser => $forced ) {
			add_filter( 'wp_kses_force_legacy_parser', $forced, 100 );
			foreach ( self::edits_joining( $html ) as $place => $intent ) {
				$this->assertSame( $needs_approval, WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent ), "As $place with the $parser parser." );
			}
			remove_filter( 'wp_kses_force_legacy_parser', $forced, 100 );
		}
	}

	/**
	 * A browser reads `&lt` and `&sect` as one character each, although
	 * no `;` ends them. The filter's new parser reads them the same way
	 * and keeps the character. The old parser writes the `&` as `&amp;`,
	 * and then the page shows other letters (`&section` where it showed
	 * `§ion`), so the text is held.
	 *
	 * Inside an address in a tag, a browser reads no character there,
	 * and neither parser changes one (see `a bare & before a reference
	 * name` in data_markup_the_filter_only_rewrites()).
	 */
	public function test_a_reference_with_no_semicolon_follows_the_filter() {
		if ( ! function_exists( 'wp_sanitize_html_kses' ) ) {
			$this->markTestSkipped( 'This WordPress has only the old parser.' );
		}

		foreach ( array( '1 &lt 2', 'https://example.com/page?id=3&section=2' ) as $text ) {
			add_filter( 'wp_kses_force_legacy_parser', '__return_false', 99 );
			foreach ( self::edits_carrying( $text ) as $place => $intent ) {
				$this->assertFalse( WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent ), "$text is held as $place with the new parser." );
			}

			add_filter( 'wp_kses_force_legacy_parser', '__return_true', 100 );
			$this->assertStringContainsString( '&amp;', wp_kses_post( $text ) );
			foreach ( self::edits_carrying( $text ) as $place => $intent ) {
				$this->assertTrue( WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent ), "$text is not held as $place with the old parser." );
			}
			remove_filter( 'wp_kses_force_legacy_parser', '__return_true', 100 );
		}
	}

	/**
	 * The two halves of a block's wrapper. The server writes the block's
	 * text between them.
	 *
	 * @return array[] Opening half, closing half, whether it needs approval.
	 */
	public static function data_wrapper_halves(): array {
		return array(
			'a paragraph'                       => array( "<p class='a'>", '</p>', false ),
			'an image with a caption'           => array( '<figure class="wp-block-image"><img src="https://example.com/a.jpg?w=8&h=6" alt=""/><figcaption class="wp-element-caption">', '</figcaption></figure>', false ),
			'no wrapper'                        => array( '', '', false ),
			// The text `" onmouseover="alert(1)` would become an attribute.
			'a text that lands in a value'      => array( '<div title="', '"></div>', true ),
			'a text that lands in a tag'        => array( '<p><img alt="a" ', '></p>', true ),
			'a text that lands after a <'       => array( '<p>1 <', '</p>', true ),
			'a text that lands in a comment'    => array( '<p><!-- ', ' --></p>', true ),
			'a text that lands in a textarea'   => array( '<textarea>', '</textarea>', true ),
			'a closing half that ends with a <' => array( '<p>', '</p><', true ),
			'a closing half with an open tag'   => array( '<p>', '</p><div title="', true ),
			'an event attribute'                => array( '<p onclick="alert(1)">', '</p>', true ),
			/*
			 * The filter's new parser deletes a `<math>` that has no end,
			 * so the opening half alone tells nothing. The whole wrapper does.
			 */
			'a math element'                    => array( '<math display="block" class="wp-block-math">', '</math>', false ),
			'a math element in a figure'        => array( "<figure class='wp-block-math'><math display=\"block\"><mrow>", '</mrow></math></figure>', false ),
			'a math element with an event'      => array( '<math display="block" onclick="alert(1)">', '</math>', true ),
			'an unsafe tag before the text'     => array( '<img src=x onerror=alert(1)><p>', '</p>', true ),
			'an unsafe tag after the text'      => array( '<p>', '</p><img src=x onerror=alert(1)>', true ),
			'a script around the text'          => array( '<p><script>', '</script></p>', true ),
			'a title around the text'           => array( '<title>', '</title>', true ),
			'a null byte after a <'             => array( "<p><\0img src=x onerror=alert(1)>", '</p>', true ),
		);
	}

	/**
	 * @dataProvider data_wrapper_halves
	 *
	 * @param string $open           The opening half.
	 * @param string $close          The closing half.
	 * @param bool   $needs_approval Whether an author needs approval for it.
	 */
	public function test_each_half_of_a_wrapper_is_judged_alone( string $open, string $close, bool $needs_approval ) {
		$wrapper  = array(
			'open'  => $open,
			'close' => $close,
		);
		$changed  = array(
			'intentId' => 'wrap',
			'type'     => 'set_attr',
			'payload'  => array(
				'syncId'      => 'wrap-nb',
				'key'         => '_wrapper',
				'value'       => $wrapper,
				'seenVersion' => 0,
			),
		);
		$inserted = array(
			'intentId' => 'wrap',
			'type'     => 'insert_block',
			'payload'  => array(
				'block'          => array(
					'syncId'    => 'wrap-nb',
					'blockType' => 'core/paragraph',
					'attrs'     => array( '_wrapper' => $wrapper ),
					'text'      => '" onmouseover="alert(1)',
				),
				'parentId'       => null,
				'afterSiblingId' => null,
			),
		);

		foreach ( array(
			'new' => '__return_false',
			'old' => '__return_true',
		) as $parser => $forced ) {
			add_filter( 'wp_kses_force_legacy_parser', $forced, 100 );
			$this->assertSame( $needs_approval, WP_Intent_Log_Engine::intent_requires_unfiltered_html( $changed ), "A changed wrapper with the $parser parser." );
			$this->assertSame( $needs_approval, WP_Intent_Log_Engine::intent_requires_unfiltered_html( $inserted ), "A new block with the $parser parser." );
			remove_filter( 'wp_kses_force_legacy_parser', $forced, 100 );
		}
	}

	/**
	 * A browser reads the content of a `<textarea>` as text until the
	 * first `</textarea>`, and it finds that one inside a quoted value.
	 *
	 *     '<textarea><a title="</textarea><img src=x onerror=alert(1)>">x</a></textarea>'
	 *
	 * The piece needs approval by itself, wherever it is written. And a
	 * `<textarea>` is no format: a format is judged around one letter,
	 * and this element changes how the tags inside it are read.
	 */
	public function test_raw_html_inside_a_textarea_cannot_end_it() {
		$this->assertTrue(
			WP_Intent_Log_Engine::intent_requires_unfiltered_html(
				self::block_of_pieces( array( array( '<a title="</textarea><img src=x onerror=alert(1)>">x</a>' ) ) )
			)
		);

		$harmless = array( array( '<a title=\'1 < 2\' href="/a">x</a>' ) );
		$this->assertFalse( WP_Intent_Log_Engine::intent_requires_unfiltered_html( self::block_of_pieces( $harmless ) ) );
		$this->assertTrue(
			WP_Intent_Log_Engine::intent_requires_unfiltered_html(
				self::block_of_pieces( $harmless, array( 'textarea' ) )
			)
		);
	}

	/**
	 * A site can let authors write an element the filter removes by
	 * default. The filter then changes nothing in this piece, and it
	 * must still need approval: inside a `<textarea>` a browser ends the
	 * text at the first `</textarea>`, and the image after it is real.
	 *
	 *     '<textarea><style></textarea><img src=x onerror=alert(1)></style></textarea>'
	 */
	public function test_markup_the_filter_leaves_alone_is_still_judged_by_how_it_is_written() {
		$allow_style = static function ( $tags, $context ) {
			if ( 'post' === $context ) {
				$tags['style'] = array();
			}

			return $tags;
		};
		$piece       = '<style></textarea><img src=x onerror=alert(1)></style>';

		add_filter( 'wp_kses_allowed_html', $allow_style, 10, 2 );
		try {
			$unchanged = wp_kses_post( $piece ) === $piece;
			$held      = WP_Intent_Log_Engine::intent_requires_unfiltered_html( self::block_of_pieces( array( array( $piece ) ), array( 'textarea' ) ) );
		} finally {
			remove_filter( 'wp_kses_allowed_html', $allow_style, 10 );
		}

		if ( ! $unchanged ) {
			$this->markTestSkipped( 'The filter changed this piece, so it tests nothing.' );
		}
		$this->assertTrue( $held );
	}

	/**
	 * Any two pieces of raw HTML that need no approval alone must need
	 * none when one is written after the other.
	 */
	public function test_two_pieces_that_need_no_approval_need_none_joined() {
		$pieces = array_merge(
			array_column( self::data_markup_the_filter_only_rewrites(), 0 ),
			array( '1 <', '<', '</', '<!', '<!-', '<!--a-', '->', '-->', '--', '>', '/>', '"', "'", 'x=', '&', '&l', 't;b', '&#6', '0;', 'amp;', 'img src=x onerror=alert(1)>', 'script>alert(1)</script>', '/script>', '<b>', 'x</b>', '</p>', '<p>', '<a href="/a"', ' onclick="alert(1)">x</a>', '!-- x -->', 'a href="javascript:alert(1)">x</a>' )
		);

		$alone = array();
		foreach ( $pieces as $piece ) {
			if ( ! WP_Intent_Log_Engine::intent_requires_unfiltered_html( self::block_of_pieces( array( array( $piece ) ) ) ) ) {
				$alone[] = $piece;
			}
		}
		$this->assertGreaterThan( 30, count( $alone ) );

		foreach ( $alone as $first ) {
			foreach ( $alone as $second ) {
				$this->assertFalse(
					WP_Intent_Log_Engine::intent_requires_unfiltered_html( self::block_of_pieces( array( array( $first . $second ) ) ) ),
					"These two need no approval alone:\n$first\n$second"
				);
			}
		}
	}

	/**
	 * Every fragment the filter only rewrites, with one unsafe thing
	 * added to it. The comparison is loose about how markup is written,
	 * so each way of writing it is tried with each addition.
	 *
	 * @return array[] Fragments.
	 */
	public static function data_rewritten_markup_with_something_unsafe_added(): array {
		$around       = array(
			'a script after it'            => array( '', '<script>alert(1)</script>' ),
			'an iframe before it'          => array( '<iframe src="https://example.com/"></iframe>', '' ),
			'a script URL around it'       => array( '<a href="javascript:alert(1)">', '</a>' ),
			'an event attribute around it' => array( '<p onclick="alert(1)">', '</p>' ),
			'a cut tag after it'           => array( '', '<img src=x onerror=alert(1) ' ),
			'a cut tag before it'          => array( '<img src=x onerror="', '' ),
		);
		$on_first_tag = array(
			'an event attribute on its first tag'       => ' onclick="alert(1)"',
			'an event attribute without quotes on its first tag' => ' onclick=alert(1)',
			'a script URL on its first tag'             => ' href="javascript:alert(1)"',
			'an attribute named twice on its first tag' => ' title="a" title="b"',
		);

		$cases = array();
		foreach ( self::data_markup_the_filter_only_rewrites() as $name => $arguments ) {
			$html = $arguments[0];
			foreach ( $around as $addition => $parts ) {
				$cases[ "$name, $addition" ] = array( $parts[0] . $html . $parts[1] );
			}
			foreach ( $on_first_tag as $addition => $attribute ) {
				$changed = preg_replace( '/<([a-z]+)/i', '<$1' . $attribute, $html, 1 );
				// Text has no tag to add to.
				if ( $changed !== $html ) {
					$cases[ "$name, $addition" ] = array( $changed );
				}
			}
		}

		return $cases;
	}

	/**
	 * @dataProvider data_rewritten_markup_with_something_unsafe_added
	 *
	 * @param string $html The fragment.
	 */
	public function test_rewritten_markup_with_something_unsafe_added_needs_approval( string $html ) {
		foreach ( self::edits_carrying( $html ) as $place => $intent ) {
			$this->assertTrue( WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent ), "Not held as $place." );
		}
	}

	/**
	 * Inline formats by their id: a tag name, then its attributes. The
	 * engine writes the element itself, so the way it writes an
	 * attribute (`download=""`) is judged here.
	 *
	 * @return array[] Format id, whether it needs approval.
	 */
	public static function data_inline_formats(): array {
		return array(
			'bold'                                   => array( 'strong', false ),
			'a link with & in its address'           => array( 'a|{"href":"https://example.com/?a=1&b=2"}', false ),
			'a link that opens in a new tab'         => array( 'a|{"href":"https://example.com/","rel":"noreferrer noopener","target":"_blank"}', false ),
			'a download link'                        => array( 'a|{"class":"wp-block-file__button","download":"","href":"https://example.com/f.pdf"}', false ),
			'a highlight with a style ending in ;'   => array( 'mark|{"class":"has-inline-color","style":"background-color: rgba(0, 0, 0, 0);"}', false ),
			'a link with an event attribute'         => array( self::PROTECTED_LINK, true ),
			'a link with a script URL'               => array( 'a|{"href":"javascript:alert(1)"}', true ),
			'a download link with a script URL'      => array( 'a|{"download":"","href":"javascript:alert(1)"}', true ),
			'a download link with an event'          => array( 'a|{"download":"","href":"https://example.com/f.pdf","onclick":"x()"}', true ),
			'a download link with a file name'       => array( 'a|{"download":"f.pdf","href":"https://example.com/f.pdf"}', true ),
			'a style the filter removes a part of'   => array( 'span|{"style":"color: red; behavior: url(x.htc);"}', true ),
			'an attribute name that ends the tag'    => array( 'a|{"href":"https://example.com/","x><script>alert(1)</script":"1"}', true ),
			'an attribute value that ends the quote' => array( 'a|{"href":"https://example.com/\\" onclick=\\"x()"}', false ),
			'a script as a format'                   => array( 'script', true ),
			// These three pass the filter around one letter. Around other tags they do not.
			'a math element as a format'             => array( 'math', true ),
			'a textarea as a format'                 => array( 'textarea', true ),
			'a title as a format'                    => array( 'title', true ),
			'a block element as a format'            => array( 'div', true ),
			'an iframe as a format'                  => array( 'iframe|{"src":"https://example.com/"}', true ),
			'a tag name with an attribute in it'     => array( 'a onclick=x()', true ),
			'a tag name that ends with a line break' => array( "strong\n", true ),
			'a tag name in capital letters'          => array( 'STRONG', true ),
			'attributes that cannot be read'         => array( 'a|{"href":', true ),
			'an attribute that is not text'          => array( 'a|{"href":["https://example.com/"]}', true ),
			'raw HTML that cannot be read'           => array( 'obj|{"html":5}', true ),
		);
	}

	/**
	 * @dataProvider data_inline_formats
	 *
	 * @param string $format         The format id.
	 * @param bool   $needs_approval Whether an author without the capability is held.
	 */
	public function test_inline_formats_are_judged_as_the_engine_writes_them( string $format, bool $needs_approval ) {
		$turned_on  = array(
			'intentId' => 'format',
			'type'     => 'edit_text',
			'payload'  => array(
				'syncId' => 'format-nb',
				'field'  => 'content',
				'ops'    => self::format_steps( 0, 5, $format ),
			),
		);
		$turned_off = $turned_on;

		$turned_off['payload']['ops'] = self::format_steps( 0, 5, $format, null );

		$in_a_new_block = array(
			'intentId' => 'format',
			'type'     => 'insert_block',
			'payload'  => array(
				'block'          => array(
					'syncId'    => 'format-nb',
					'blockType' => 'core/paragraph',
					'fields'    => array(
						'content' => array(
							'text'    => 'Hello',
							'formats' => array(
								array(
									'start'  => 0,
									'end'    => 5,
									'format' => $format,
								),
							),
						),
					),
				),
				'parentId'       => null,
				'afterSiblingId' => null,
			),
		);

		$this->assertSame( $needs_approval, WP_Intent_Log_Engine::intent_requires_unfiltered_html( $turned_on ), 'Turned on.' );
		$this->assertSame( $needs_approval, WP_Intent_Log_Engine::intent_requires_unfiltered_html( $turned_off ), 'Turned off.' );
		$this->assertSame( $needs_approval, WP_Intent_Log_Engine::intent_requires_unfiltered_html( $in_a_new_block ), 'In a new block.' );
	}

	public function test_core_blocks_as_the_editor_saves_them_need_no_approval() {
		$fixtures = glob( dirname( __DIR__, 2 ) . '/gutenberg/test/integration/fixtures/blocks/*.serialized.html' );
		if ( ! is_array( $fixtures ) || count( $fixtures ) < 300 ) {
			$this->markTestSkipped( 'The Gutenberg copy has no block fixtures.' );
		}

		$wrapped = new ReflectionMethod( 'WP_Intent_Log_Engine', 'protected_wrapped_edits' );
		$wrapped->setAccessible( true );
		$empty = WP_Intent_Log_Document::create_document();

		$held = array();
		foreach ( $fixtures as $fixture ) {
			/*
			 * The fixtures keep their media inside the address (`data:`),
			 * which the filter removes. A saved post names a file.
			 */
			$markup = preg_replace( '~data:(?:image|audio|video)/[^"\')]*~', 'https://example.com/media.bin', file_get_contents( $fixture ) );

			/*
			 * The filter keeps a PDF preview only for a file in this site's
			 * own uploads. The fixtures name a site on port 8889, and the
			 * tests site can be on another port.
			 */
			$markup = str_replace( 'http://localhost:8889/', self::uploads_origin() . '/', $markup );
			foreach ( WP_Intent_Log_Engine::blocks_to_specs( parse_blocks( $markup ), self::$post_id, array( 9 ) ) as $spec ) {
				$intent = array(
					'intentId' => 'fixture',
					'type'     => 'insert_block',
					'payload'  => array(
						'block'          => $spec,
						'parentId'       => null,
						'afterSiblingId' => null,
					),
				);
				if ( WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent ) ) {
					$held[] = basename( $fixture, '.serialized.html' );
					break;
				}

				// A wrapper that changes how its content is read is judged with that content.
				$rows = array(
					array(
						'accepted' => $intent,
						'verdict'  => array( 'status' => 'applied' ),
					),
				);
				if ( array() !== $wrapped->invoke( null, $rows, $empty ) ) {
					$held[] = basename( $fixture, '.serialized.html' ) . ' (with its wrapper)';
					break;
				}
			}
		}

		// A name in this list is a core block an author cannot add.
		$this->assertSame( array(), $held );
	}

	/**
	 * The editor sends a changed attribute by itself, and it reads many
	 * attributes out of a block's markup (a caption, an address, the
	 * cells of a table). Gutenberg keeps each core block's attributes
	 * beside its markup.
	 */
	public function test_core_block_attributes_as_the_editor_holds_them_need_no_approval() {
		$fixtures = glob( dirname( __DIR__, 2 ) . '/gutenberg/test/integration/fixtures/blocks/*.json' );
		$fixtures = is_array( $fixtures ) ? preg_grep( '~\.parsed\.json$~', $fixtures, PREG_GREP_INVERT ) : array();
		if ( count( $fixtures ) < 300 ) {
			$this->markTestSkipped( 'The Gutenberg copy has no block fixtures.' );
		}

		$held   = array();
		$judged = 0;
		$judge  = null;
		$judge  = static function ( array $blocks, string $fixture ) use ( &$judge, &$held, &$judged ) {
			foreach ( $blocks as $block ) {
				foreach ( $block['attributes'] ?? array() as $key => $value ) {
					++$judged;
					$intent = array(
						'intentId' => 'fixture',
						'type'     => 'set_attr',
						'payload'  => array(
							'syncId'      => 'fixture-nb',
							'key'         => (string) $key,
							'value'       => $value,
							'seenVersion' => 0,
						),
					);
					if ( WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent ) ) {
						$held[] = "$fixture: $key";
					}
				}
				$judge( $block['innerBlocks'] ?? array(), $fixture );
			}
		};
		foreach ( $fixtures as $fixture ) {
			// See test_core_blocks_as_the_editor_saves_them_need_no_approval() for the two changes.
			$json = preg_replace( '~data:(?:image|audio|video)/[^"\')\\\\]*~', 'https://example.com/media.bin', file_get_contents( $fixture ) );
			$json = str_replace( 'http://localhost:8889/', self::uploads_origin() . '/', $json );
			$judge( (array) json_decode( $json, true ), basename( $fixture, '.json' ) );
		}

		$this->assertGreaterThan( 1500, $judged );
		// A name in this list is an attribute of a core block an author cannot change.
		$this->assertSame( array(), $held );
	}

	/**
	 * A File block can show its PDF on the page. The filter keeps that
	 * preview only when the file is in this site's own uploads.
	 */
	public function test_a_pdf_preview_needs_approval_only_for_a_file_from_another_site() {
		$preview = '<object class="wp-block-file__embed" data="%s/wp-content/uploads/2021/04/yolo.pdf" type="application/pdf" style="width:100%%;height:370px" aria-label="yolo"></object>';

		foreach ( self::edits_carrying( sprintf( $preview, self::uploads_origin() ) ) as $place => $intent ) {
			$this->assertFalse( WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent ), "A file in this site's uploads is held as $place." );
		}

		foreach ( self::edits_carrying( sprintf( $preview, 'https://another-site.example' ) ) as $place => $intent ) {
			$this->assertTrue( WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent ), "A file on another site is not held as $place." );
		}
	}

	/**
	 * The filter's old parser gives up on a fragment that is too long for
	 * one of its patterns, and then it returns nothing, not even an empty
	 * text. The pattern's limit is lowered here so a short fragment is
	 * too long.
	 */
	public function test_a_fragment_the_filter_gives_up_on_needs_approval() {
		add_filter( 'wp_kses_force_legacy_parser', '__return_true', 100 );
		$html = '<!-->' . str_repeat( 'a', 20000 ) . '-->';
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Put back below. A fragment long enough for the real limit is a megabyte.
		$limit = ini_set( 'pcre.backtrack_limit', '1000' );
		try {
			$filtered = wp_kses_post( $html );
			$held     = array();
			foreach ( self::edits_carrying( $html ) as $place => $intent ) {
				$held[ $place ] = WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent );
			}
		} finally {
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- The value from before the test.
			ini_set( 'pcre.backtrack_limit', $limit );
		}

		if ( is_string( $filtered ) ) {
			$this->markTestSkipped( 'The filter read this fragment to its end, so it tests nothing.' );
		}
		$this->assertCount( 13, $held );
		$this->assertSame( array(), array_keys( $held, false, true ), 'Not held in these places.' );
	}

	/**
	 * Markup of many small tags that the filter only rewrites. The whole
	 * of a block's markup travels in one edit, and a table of this size
	 * is ordinary. The comparison must not need many times its size.
	 */
	public function test_a_long_fragment_is_compared_without_a_copy_of_every_tag() {
		if ( ! function_exists( 'memory_reset_peak_usage' ) ) {
			$this->markTestSkipped( 'This PHP cannot measure the memory of one call.' );
		}
		// 150 KB. Kept as a list of its tags, this took 40 MB.
		$html   = str_repeat( '<i>a', 37500 ) . ' & <br/>';
		$intent = self::edits_carrying( $html )['an attribute'];

		memory_reset_peak_usage();
		$before = memory_get_usage();
		$held   = WP_Intent_Log_Engine::intent_requires_unfiltered_html( $intent );
		$needed = memory_get_peak_usage() - $before;

		$this->assertFalse( $held );
		$this->assertLessThan( 8 * MB_IN_BYTES, $needed );
	}

	/**
	 * The start of the address of this site's uploads: scheme, host, port.
	 */
	private static function uploads_origin(): string {
		$uploads = wp_parse_url( wp_upload_dir( null, false )['url'] );
		$origin  = $uploads['scheme'] . '://' . $uploads['host'];
		if ( isset( $uploads['port'] ) ) {
			$origin .= ':' . $uploads['port'];
		}

		return $origin;
	}

	public function test_classic_content_syncs_as_freeform_and_materializes_bare() {
		// A post mixing a block with a CLASSIC (comment-less) run.
		$post_id = self::factory()->post->create(
			array(
				'post_author'  => self::$editor_id,
				'post_content' => "<!-- wp:paragraph -->\n<p>Block one</p>\n<!-- /wp:paragraph -->\n\n<div>classic <strong>legacy</strong> run</div>",
			)
		);
		$room    = 'postType/post:' . $post_id;

		// Genesis carries the classic run as a core/freeform spec with a
		// content field (previously it was silently dropped).
		$response = $this->poll( array(), array( 'room' => $room ) );
		$snapshot = json_decode( $response['updates'][0]['data'], true );
		$types    = array_column( $snapshot['doc']['root'], 'blockType' );
		$this->assertSame( array( 'core/paragraph', 'core/freeform' ), $types );
		$freeform = $snapshot['doc']['root'][1];
		$this->assertArrayNotHasKey( '_wrapper', $freeform['attrs'] );
		$this->assertNotSame( '', $freeform['fields']['content']['text'] );

		// Materialize emits the classic run BARE: no comment delimiters,
		// content byte-preserved.
		$engine  = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$content = (string) $engine->materialize( $room );
		$this->assertStringContainsString( '<div>classic <strong>legacy</strong> run</div>', $content );
		$this->assertStringNotContainsString( 'wp:freeform', $content );
		$this->assertStringContainsString( 'wp:paragraph', $content );

		// The materialized content re-parses into the same shapes.
		$reparsed = array_values(
			array_filter(
				parse_blocks( $content ),
				static function ( $block ) {
					return '' !== trim( $block['innerHTML'] );
				}
			)
		);
		$this->assertCount( 2, $reparsed );
		$this->assertNull( $reparsed[1]['blockName'] );

		wp_delete_post( $post_id, true );
	}

	public function test_block_names_outside_the_grammar_are_voided_for_everyone() {
		// Block names materialize into comment delimiters unescaped; a
		// crafted name could close the comment and inject markup.
		$insert = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'name-1',
						'baseSeq'  => 0,
						'type'     => 'insert_block',
						'payload'  => array(
							'block'          => array(
								'syncId'    => 'name-nb',
								'blockType' => 'core/x --><script>',
							),
							'parentId'       => null,
							'afterSiblingId' => null,
						),
					)
				),
			)
		);
		$this->assertSame( 'invalid-payload', $insert['verdicts'][0]['reason'] );

		$transform = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'name-2',
						'baseSeq'  => 0,
						'type'     => 'transform_block',
						'payload'  => array(
							'syncId'       => self::paragraph_id(),
							'newBlockType' => 'evil -->',
						),
					)
				),
			)
		);
		$this->assertSame( 'invalid-payload', $transform['verdicts'][0]['reason'] );
	}

	/**
	 * The text of a new block with its format ranges. The engine writes a
	 * tag where a range starts and where it ends, so a range that ends at
	 * no position of the text leaves its tag open:
	 *
	 *     text 'x', `textarea` from 0 to 9 // '<textarea>x'
	 *
	 * A text edit refuses such a range already (`out-of-range`,
	 * `splits-character`).
	 *
	 * @return array[] Parts of the block, whether the block is refused.
	 */
	public static function data_format_ranges_of_a_new_block(): array {
		$range = static function ( int $start, int $end, string $format = 'strong' ): array {
			return array(
				'start'  => $start,
				'end'    => $end,
				'format' => $format,
			);
		};
		$field = static function ( string $text, array ...$ranges ): array {
			return array(
				'text'    => $text,
				'formats' => $ranges,
			);
		};
		$in    = static function ( array $content ): array {
			return array( 'fields' => array( 'content' => $content ) );
		};
		// One character, two units long.
		$emoji    = "\u{1F600}";
		$raw_html = 'obj|{"html":"<img src=\\"https://example.com/a.jpg\\" alt=\\"\\">"}';

		return array(
			'the whole text'                          => array( $in( $field( 'Hello', $range( 0, 5 ) ) ), false ),
			'the end of the text'                     => array( $in( $field( 'Hello', $range( 2, 5 ) ) ), false ),
			'nothing, at the end of the text'         => array( $in( $field( 'Hello', $range( 5, 5 ) ) ), false ),
			'ranges that overlap'                     => array( $in( $field( 'Hello', $range( 0, 3 ), $range( 2, 5, 'em' ) ) ), false ),
			'a character of two units'                => array( $in( $field( "a{$emoji}b", $range( 1, 3 ) ) ), false ),
			'raw HTML on its character'               => array( $in( $field( "a\u{FFFC}", $range( 1, 2, $raw_html ) ) ), false ),
			'the short form'                          => array( $field( 'Hello', $range( 0, 5 ) ), false ),
			'no ranges and no text'                   => array( array(), false ),
			'an end after the text'                   => array( $in( $field( 'x', $range( 0, 9, 'textarea' ) ) ), true ),
			'an end one after the text'               => array( $in( $field( 'Hello', $range( 0, 6 ) ) ), true ),
			'a start after the text'                  => array( $in( $field( 'x', $range( 7, 9 ) ) ), true ),
			'nothing, after the text'                 => array( $in( $field( 'x', $range( 2, 2 ) ) ), true ),
			'a range of a text that is empty'         => array( $in( $field( '', $range( 0, 1 ) ) ), true ),
			'a range of a field with no text'         => array( $in( array( 'formats' => array( $range( 0, 1 ) ) ) ), true ),
			'an end inside a character'               => array( $in( $field( $emoji, $range( 0, 1 ) ) ), true ),
			'a start inside a character'              => array( $in( $field( "{$emoji}a", $range( 1, 3 ) ) ), true ),
			'an end after the text counted in bytes'  => array( $in( $field( $emoji, $range( 0, 4 ) ) ), true ),
			'raw HTML after the text'                 => array( $in( $field( 'x', $range( 1, 2, $raw_html ) ) ), true ),
			'an end after the text in the short form' => array( $field( 'x', $range( 0, 9 ) ), true ),
			'a range in the short form with no text'  => array( array( 'formats' => array( $range( 0, 1 ) ) ), true ),
			'an end after the text of a second field' => array(
				array(
					'fields' => array(
						'content'  => $field( 'Hello' ),
						'citation' => $field( 'x', $range( 0, 9 ) ),
					),
				),
				true,
			),
			'an end after the text of a block inside' => array(
				array(
					'children' => array(
						array(
							'syncId'    => 'range-child',
							'blockType' => 'core/paragraph',
							'fields'    => array( 'content' => $field( 'x', $range( 0, 9 ) ) ),
						),
					),
				),
				true,
			),
		);
	}

	/**
	 * @dataProvider data_format_ranges_of_a_new_block
	 *
	 * @param array $parts   Parts of the block.
	 * @param bool  $refused Whether the block is refused.
	 */
	public function test_a_format_range_outside_the_text_of_a_new_block_is_refused_for_everyone( array $parts, bool $refused ) {
		$insert = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'range-1',
						'baseSeq'  => 0,
						'type'     => 'insert_block',
						'payload'  => array(
							'block'          => array_merge(
								array(
									'syncId'    => 'range-nb',
									'blockType' => 'core/paragraph',
								),
								$parts
							),
							'parentId'       => null,
							'afterSiblingId' => null,
						),
					)
				),
			)
		);

		if ( $refused ) {
			$this->assertSame( 'discarded', $insert['verdicts'][0]['status'] );
			$this->assertSame( 'invalid-payload', $insert['verdicts'][0]['reason'] );
		} else {
			$this->assertSame( 'applied', $insert['verdicts'][0]['status'] );
		}
	}

	/**
	 * Every tag the engine writes for a new block's text has its end, so
	 * the block cannot take the content after it into an open element.
	 */
	public function test_a_new_block_an_author_may_add_is_written_with_every_tag_closed() {
		$this->revoke_unfiltered_html();
		$engine = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$insert = static function ( string $id, array $formats ): array {
			return self::intent_update(
				array(
					'intentId' => $id,
					'baseSeq'  => 0,
					'type'     => 'insert_block',
					'payload'  => array(
						'block'          => array(
							'syncId'    => $id . '-nb',
							'blockType' => 'core/paragraph',
							'attrs'     => array(
								'_wrapper' => array(
									'open'  => '<p>',
									'close' => '</p>',
								),
							),
							'fields'    => array(
								'content' => array(
									'text'    => 'abcde',
									'formats' => $formats,
								),
							),
						),
						'parentId'       => null,
						'afterSiblingId' => null,
					),
				)
			);
		};
		$range  = static function ( int $start, int $end, string $format ): array {
			return array(
				'start'  => $start,
				'end'    => $end,
				'format' => $format,
			);
		};

		$result = $this->poll(
			array(
				$insert( 'open-tag', array( $range( 0, 9, 'textarea' ) ) ),
				$insert( 'closed-tags', array( $range( 0, 3, 'strong' ), $range( 2, 5, 'em' ) ) ),
			)
		);
		$this->assertSame(
			array(
				'open-tag'    => 'discarded',
				'closed-tags' => 'applied',
			),
			array_column( $result['verdicts'], 'status', 'intentId' )
		);

		$content = $engine->materialize( $this->room() );
		$this->assertStringNotContainsString( '<textarea>', $content );
		$this->assertStringContainsString( '<p><strong>ab<em>c</em></strong><em>de</em></p>', $content );
	}

	/**
	 * Gives the seeded paragraph a wrapper, as a person who may publish
	 * any markup, and then takes the capability away again.
	 *
	 * @param string $open  The opening half.
	 * @param string $close The closing half.
	 */
	private function wrap_the_paragraph_as_a_privileged_person( string $open, string $close ): void {
		$this->grant_unfiltered_html();
		$response = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'wrapped-by-editor',
						'baseSeq'  => 0,
						'type'     => 'set_attr',
						'payload'  => array(
							'syncId'      => self::paragraph_id(),
							'key'         => '_wrapper',
							'value'       => array(
								'open'  => $open,
								'close' => $close,
							),
							'seenVersion' => 0,
						),
					)
				),
			)
		);
		$this->assertSame( 'applied', $response['verdicts'][0]['status'] );
		$this->revoke_unfiltered_html();
	}

	/**
	 * A paragraph block with plain text, for an `insert_block` edit.
	 *
	 * @param string $sync_id Block id.
	 * @param string $text    Its text.
	 * @return array Block spec.
	 */
	private static function plain_paragraph( string $sync_id, string $text ): array {
		return array(
			'syncId'    => $sync_id,
			'blockType' => 'core/paragraph',
			'attrs'     => array(
				'_wrapper' => array(
					'open'  => '<p>',
					'close' => '</p>',
				),
			),
			'text'      => $text,
		);
	}

	/**
	 * The server keeps the tag around a Custom HTML block's markup apart
	 * from its content. For `<script>x()</script>` the content is the
	 * plain text `x()`, and plain text is not markup. Inside that
	 * wrapper it is a script all the same.
	 */
	public function test_every_change_inside_a_script_wrapper_needs_approval() {
		$this->wrap_the_paragraph_as_a_privileged_person( '<script>', '</script>' );
		$script = self::paragraph_id();

		// A paragraph beside the script is an ordinary edit.
		$beside = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'beside',
						'baseSeq'  => 1,
						'type'     => 'insert_block',
						'payload'  => array(
							'block'          => self::plain_paragraph( 'beside-nb', 'alert(1)' ),
							'parentId'       => null,
							'afterSiblingId' => $script,
						),
					)
				),
			)
		);
		$this->assertSame( 'applied', $beside['verdicts'][0]['status'] );

		$edits = array(
			'typed text'             => array( 'edit_text', self::text_edit( $script, 0, 11, 'alert(1)' ) ),
			'one deleted letter'     => array( 'edit_text', self::text_edit( $script, 0, 1, '' ) ),
			'a new text'             => array(
				'set_text',
				array(
					'syncId'      => $script,
					'field'       => 'content',
					'newText'     => 'alert(1)',
					'seenVersion' => 0,
				),
			),
			'a block added inside'   => array(
				'insert_block',
				array(
					'block'          => self::plain_paragraph( 'inside-nb', 'alert(1)' ),
					'parentId'       => $script,
					'afterSiblingId' => null,
				),
			),
			'a block moved inside'   => array(
				'move_block',
				array(
					'syncId'         => 'beside-nb',
					'newParentId'    => $script,
					'afterSiblingId' => null,
				),
			),
			'a block merged into it' => array(
				'merge_blocks',
				array(
					'survivorId' => $script,
					'absorbedId' => 'beside-nb',
					'field'      => 'content',
					'joinOffset' => 11,
				),
			),
			'a split'                => array(
				'split_block',
				array(
					'syncId'    => $script,
					'field'     => 'content',
					'offset'    => 5,
					'newSyncId' => 'tail-nb',
				),
			),
		);
		foreach ( $edits as $name => $edit ) {
			$response = $this->poll(
				array(
					self::intent_update(
						array(
							'intentId' => 'in-script-' . sanitize_title( $name ),
							'baseSeq'  => 2,
							'type'     => $edit[0],
							'payload'  => $edit[1],
						)
					),
				)
			);
			$this->assertSame( 'held', $response['verdicts'][0]['status'], $name );
			$this->assertSame( WP_Intent_Log_Engine::HOLD_REQUIRES_APPROVAL, $response['verdicts'][0]['reason'], $name );
		}

		$engine  = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$content = (string) $engine->materialize( $this->room() );
		$this->assertStringContainsString( '<script>Hello world</script>', $content );
		$this->assertStringContainsString( '<p>alert(1)</p>', $content );
	}

	public function test_an_edit_and_a_later_edit_inside_a_script_wrapper_are_held_in_one_request() {
		$this->wrap_the_paragraph_as_a_privileged_person( '<style>', '</style>' );

		$edit     = static function ( string $id, string $sync_id, string $text ): array {
			return self::intent_update(
				array(
					'intentId' => $id,
					'baseSeq'  => 1,
					'type'     => 'edit_text',
					'payload'  => self::text_edit( $sync_id, 0, 0, $text ),
				)
			);
		};
		$response = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'other-block',
						'baseSeq'  => 1,
						'type'     => 'insert_block',
						'payload'  => array(
							'block'          => self::plain_paragraph( 'other-nb', 'Second' ),
							'parentId'       => null,
							'afterSiblingId' => self::paragraph_id(),
						),
					)
				),
				$edit( 'style-1', self::paragraph_id(), 'body{display:none}' ),
				$edit( 'other-1', 'other-nb', 'The ' ),
				$edit( 'style-2', self::paragraph_id(), '*{color:red}' ),
			)
		);
		$this->assertSame(
			array(
				'other-block' => 'applied',
				'style-1'     => 'held',
				'other-1'     => 'applied',
				'style-2'     => 'held',
			),
			array_column( $response['verdicts'], 'status', 'intentId' )
		);

		$engine  = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$content = (string) $engine->materialize( $this->room() );
		$this->assertStringContainsString( '<style>Hello world</style>', $content );
		$this->assertStringContainsString( '<p>The Second</p>', $content );
	}

	/**
	 * These edits leave the script as it is. Only the place of the block
	 * or the settings in its comment change.
	 */
	public function test_a_change_that_leaves_the_inside_of_a_script_wrapper_alone_applies() {
		$this->wrap_the_paragraph_as_a_privileged_person( '<script>', '</script>' );
		$script = self::paragraph_id();

		$edits = array(
			'a group beside it'  => array(
				'insert_block',
				array(
					'block'          => array(
						'syncId'    => 'group-nb',
						'blockType' => 'core/group',
						'attrs'     => array(
							'_wrapper' => array(
								'open'  => '<div class="wp-block-group">',
								'close' => '</div>',
							),
						),
					),
					'parentId'       => null,
					'afterSiblingId' => $script,
				),
			),
			'a move into it'     => array(
				'move_block',
				array(
					'syncId'         => $script,
					'newParentId'    => 'group-nb',
					'afterSiblingId' => null,
				),
			),
			'another setting'    => array(
				'set_attr',
				array(
					'syncId'      => $script,
					'key'         => 'className',
					'value'       => 'is-wide',
					'seenVersion' => 0,
				),
			),
			'another block type' => array(
				'transform_block',
				array(
					'syncId'       => $script,
					'newBlockType' => 'core/html',
				),
			),
		);
		$sent  = 1;
		foreach ( $edits as $name => $edit ) {
			$response = $this->poll(
				array(
					self::intent_update(
						array(
							'intentId' => 'around-script-' . sanitize_title( $name ),
							'baseSeq'  => $sent,
							'type'     => $edit[0],
							'payload'  => $edit[1],
						)
					),
				)
			);
			$this->assertSame( 'applied', $response['verdicts'][0]['status'], $name );
			++$sent;
		}

		$engine = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$this->assertStringContainsString( '<script>Hello world</script>', (string) $engine->materialize( $this->room() ) );
	}

	public function test_a_change_inside_a_script_wrapper_applies_for_a_privileged_author() {
		$this->wrap_the_paragraph_as_a_privileged_person( '<script>', '</script>' );
		$this->grant_unfiltered_html();

		$response = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'script-by-editor',
						'baseSeq'  => 1,
						'type'     => 'edit_text',
						'payload'  => self::text_edit( self::paragraph_id(), 0, 11, 'x()' ),
					)
				),
			)
		);
		$this->assertSame( 'applied', $response['verdicts'][0]['status'] );

		$engine = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$this->assertStringContainsString( '<script>x()</script>', (string) $engine->materialize( $this->room() ) );
	}

	/**
	 * A wrapper that needs approval for one of its attributes does not
	 * change how its content is read. Text typed inside it is ordinary.
	 */
	public function test_typing_inside_a_wrapper_with_a_protected_attribute_applies() {
		$this->wrap_the_paragraph_as_a_privileged_person( '<p onclick="x()">', '</p>' );

		$response = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'in-onclick',
						'baseSeq'  => 1,
						'type'     => 'edit_text',
						'payload'  => self::text_edit( self::paragraph_id(), 0, 0, 'Oh, ' ),
					)
				),
			)
		);
		$this->assertSame( 'applied', $response['verdicts'][0]['status'] );
	}

	/**
	 * The filter removes a `<math>` that holds an HTML tag, and all the
	 * content after it. So the wrapper of a Math block is judged with
	 * what it holds.
	 */
	public function test_a_math_wrapper_is_judged_with_what_it_holds() {
		$this->revoke_unfiltered_html();

		$math   = array(
			'open'  => '<math display="block">',
			'close' => '</math>',
		);
		$bold   = array(
			'text'    => 'ab',
			'formats' => array(
				array(
					'start'  => 0,
					'end'    => 1,
					'format' => 'strong',
				),
			),
		);
		$insert = static function ( string $id, string $sync_id, array $wrapper, array $content, int $base_seq ): array {
			return self::intent_update(
				array(
					'intentId' => $id,
					'baseSeq'  => $base_seq,
					'type'     => 'insert_block',
					'payload'  => array(
						'block'          => array(
							'syncId'    => $sync_id,
							'blockType' => 'core/math',
							'attrs'     => array( '_wrapper' => $wrapper ),
							'fields'    => array( 'content' => $content ),
						),
						'parentId'       => null,
						'afterSiblingId' => null,
					),
				)
			);
		};

		// What the Math block saves.
		$formula  = array(
			'text'    => "\u{FFFC}",
			'formats' => array(
				array(
					'start'  => 0,
					'end'    => 1,
					'format' => 'obj|' . wp_json_encode( array( 'html' => '<semantics><mrow><mi>x</mi><mo>=</mo><mn>1</mn></mrow><annotation encoding="application/x-tex">x=1</annotation></semantics>' ), JSON_UNESCAPED_SLASHES ),
				),
			),
		);
		$response = $this->poll( array( $insert( 'math-formula', 'formula-nb', $math, $formula, 0 ) ) );
		$this->assertSame( 'applied', $response['verdicts'][0]['status'], 'A formula.' );

		// Bold text inside the same wrapper.
		$response = $this->poll( array( $insert( 'math-bold', 'bold-nb', $math, $bold, 1 ) ) );
		$this->assertSame( 'held', $response['verdicts'][0]['status'], 'Bold text in a new block.' );

		// The same wrapper put around bold text that is already there.
		$paragraph = array(
			'open'  => '<p>',
			'close' => '</p>',
		);
		$response  = $this->poll( array( $insert( 'plain-bold', 'plain-nb', $paragraph, $bold, 1 ) ) );
		$this->assertSame( 'applied', $response['verdicts'][0]['status'], 'Bold text in a paragraph.' );
		$response = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'math-around-bold',
						'baseSeq'  => 2,
						'type'     => 'set_attr',
						'payload'  => array(
							'syncId'      => 'plain-nb',
							'key'         => '_wrapper',
							'value'       => $math,
							'seenVersion' => 1,
						),
					)
				),
			)
		);
		$this->assertSame( 'held', $response['verdicts'][0]['status'], 'The wrapper around bold text.' );

		// Bold text typed into the formula.
		$response = $this->poll(
			array(
				self::intent_update(
					array(
						'intentId' => 'bold-in-formula',
						'baseSeq'  => 2,
						'type'     => 'edit_text',
						'payload'  => array(
							'syncId' => 'formula-nb',
							'field'  => 'content',
							'ops'    => array(
								array( 'retain' => 1 ),
								array(
									'insert'     => 'y',
									'attributes' => array( 'strong' => true ),
								),
							),
						),
					)
				),
			)
		);
		$this->assertSame( 'held', $response['verdicts'][0]['status'], 'Bold text typed into a formula.' );

		$engine  = new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
		$content = (string) $engine->materialize( $this->room() );
		$this->assertStringContainsString( '<math display="block"><semantics>', $content );
		$this->assertStringContainsString( '<p><strong>a</strong>b</p>', $content );
		$this->assertStringNotContainsString( '<strong>y</strong>', $content );
		$this->assertSame( 1, substr_count( $content, '<math' ) );
	}

	public function test_a_block_name_that_ends_with_a_line_break_is_refused() {
		$named    = static function ( string $id, string $name ): array {
			return self::intent_update(
				array(
					'intentId' => $id,
					'baseSeq'  => 0,
					'type'     => 'transform_block',
					'payload'  => array(
						'syncId'       => self::paragraph_id(),
						'newBlockType' => $name,
					),
				)
			);
		};
		$response = $this->poll( array( $named( 'name-with-break', "core/html\n" ), $named( 'name', 'core/heading' ) ) );

		$this->assertSame(
			array(
				'name-with-break' => 'discarded',
				'name'            => 'applied',
			),
			array_column( $response['verdicts'], 'status', 'intentId' )
		);
	}
}
