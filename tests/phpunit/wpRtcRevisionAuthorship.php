<?php
/**
 * Tests for the record of who wrote what that is saved with each
 * revision of a post.
 *
 * @package WPRealTimeCollaboration
 */

/**
 * @group collaboration
 */
class Tests_Collaboration_WpRtcRevisionAuthorship extends WP_UnitTestCase {
	/**
	 * User IDs.
	 *
	 * @var int
	 */
	protected static $ana;
	protected static $ben;

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$ana = $factory->user->create( array( 'role' => 'editor' ) );
		self::$ben = $factory->user->create( array( 'role' => 'editor' ) );
	}

	public static function wpTearDownAfterClass() {
		self::delete_user( self::$ana );
		self::delete_user( self::$ben );
	}

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::$ana );
		do_action( 'rest_api_init' );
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
	 * Creates a post with one paragraph. Returns its id, its room and
	 * the paragraph's id. The room is not started.
	 *
	 * @return array{int, string, string} Post id, room, block id.
	 */
	private function make_post(): array {
		$post_id = self::factory()->post->create(
			array(
				'post_author'  => self::$ana,
				'post_title'   => 'A title',
				'post_content' => "<!-- wp:paragraph -->\n<p>Hello world</p>\n<!-- /wp:paragraph -->",
			)
		);

		return array( $post_id, 'postType/post:' . $post_id, WP_Intent_Log_Planner::genesis_sync_id( $post_id, 0, array( 0 ) ) );
	}

	/**
	 * Creates a post and starts its room, as the first editor tab does.
	 *
	 * @return array{int, string, string} Post id, room, block id.
	 */
	private function make_room(): array {
		$made = $this->make_post();
		$this->assertSame( 0, self::engine()->head_seq( $made[1] ) );

		return $made;
	}

	/**
	 * Stores one text change as a user's editor tab would.
	 *
	 * @param string $room     Room.
	 * @param int    $user_id  The user.
	 * @param string $block_id The paragraph.
	 * @param int    $start    Where the change starts.
	 * @param int    $removed  Units removed there.
	 * @param string $inserted Text inserted there.
	 */
	private function change( string $room, int $user_id, string $block_id, int $start, int $removed, string $inserted ): void {
		wp_set_current_user( $user_id );
		$engine = self::engine();
		$result = $engine->handle_updates(
			$room,
			300 + $user_id,
			0,
			array(
				array(
					'type' => WP_Intent_Log_Engine::UPDATE_TYPE_INTENT,
					'data' => wp_json_encode(
						array(
							'intentId' => wp_generate_uuid4(),
							'baseSeq'  => (int) $engine->head_seq( $room ),
							'type'     => 'edit_text',
							'payload'  => array(
								'syncId' => $block_id,
								'field'  => 'content',
								'ops'    => WP_Intent_Log_Text_Ops::change_ops( $start, $removed, $inserted ),
							),
						)
					),
				),
			),
			array()
		);
		$this->assertSame( 'applied', $result['verdicts'][0]['status'] );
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
		$this->change( $room, $user_id, $block_id, $length, 0, $text );
	}

	/**
	 * Saves a post over REST as an editor tab does: the content its
	 * editor shows, and the position that content is at.
	 *
	 * @param int      $post_id The post.
	 * @param int      $user_id The user who saves.
	 * @param string   $content The content.
	 * @param int|null $seq     The position, or null to name none.
	 * @return int The newest revision of the post.
	 */
	private function save( int $post_id, int $user_id, string $content, ?int $seq ): int {
		wp_set_current_user( $user_id );
		$body = array( 'content' => $content );
		if ( null !== $seq ) {
			$body['collaboration_seq'] = $seq;
		}
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );

		return self::newest_revision( $post_id );
	}

	/**
	 * The newest revision of a post that is not an autosave.
	 *
	 * @param int $post_id The post.
	 * @return int The revision's id, or 0.
	 */
	private static function newest_revision( int $post_id ): int {
		$newest = 0;
		foreach ( wp_get_post_revisions( $post_id, array( 'check_enabled' => false ) ) as $revision ) {
			if ( ! wp_is_post_autosave( $revision ) && $revision->ID > $newest ) {
				$newest = (int) $revision->ID;
			}
		}

		return $newest;
	}

	/**
	 * The runs of the paragraph in a revision's record.
	 *
	 * @param int    $revision_id The revision.
	 * @param string $block_id    The paragraph.
	 * @return array The runs.
	 */
	private static function runs( int $revision_id, string $block_id ): array {
		$record = wp_rtc_get_revision_authorship( $revision_id );
		self::assertIsArray( $record );

		return $record['blocks'][ $block_id ]['fields']['content'];
	}

	public function test_a_save_writes_who_wrote_what_on_the_revision() {
		list( $post_id, $room, $block_id ) = $this->make_room();

		$this->type( $room, self::$ana, $block_id, ' from Ana' );
		$this->type( $room, self::$ben, $block_id, ' and Ben' );
		$revision_id = $this->save( $post_id, self::$ben, self::engine()->materialize( $room ), 2 );

		$record = wp_rtc_get_revision_authorship( $revision_id );
		$this->assertSame( 1, $record['v'] );
		$this->assertSame( 2, $record['seq'] );
		$this->assertTrue( $record['exact'] );
		$this->assertSame( array(), $record['removed'] );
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

		// The record is on the revision, not on the post.
		$this->assertSame( '', get_post_meta( $post_id, WP_RTC_Revision_Authorship::META_KEY, true ) );
	}

	public function test_removed_text_is_listed_in_one_revision_only() {
		list( $post_id, $room, $block_id ) = $this->make_room();

		// Ben removes "Hello ", which nobody in this room wrote.
		$this->change( $room, self::$ben, $block_id, 0, 6, '' );
		$first = $this->save( $post_id, self::$ben, self::engine()->materialize( $room ), 1 );

		$this->assertSame(
			array(
				array(
					'block'     => $block_id,
					'field'     => 'content',
					'at'        => 0,
					'len'       => 6,
					'wroteBy'   => 0,
					'removedBy' => self::$ben,
				),
			),
			wp_rtc_get_revision_authorship( $first )['removed']
		);

		$this->type( $room, self::$ana, $block_id, '!' );
		$second = $this->save( $post_id, self::$ana, self::engine()->materialize( $room ), 2 );

		$this->assertNotSame( $first, $second );
		$this->assertSame( array(), wp_rtc_get_revision_authorship( $second )['removed'] );
		$this->assertSame(
			array(
				array(
					'len' => 5,
					'by'  => 0,
				),
				array(
					'len' => 1,
					'by'  => self::$ana,
					'new' => true,
				),
			),
			self::runs( $second, $block_id )
		);
	}

	public function test_text_is_new_in_one_revision_only() {
		list( $post_id, $room, $block_id ) = $this->make_room();

		$this->type( $room, self::$ana, $block_id, ' one' );
		$this->save( $post_id, self::$ana, self::engine()->materialize( $room ), 1 );
		$this->type( $room, self::$ben, $block_id, ' two' );
		$second = $this->save( $post_id, self::$ben, self::engine()->materialize( $room ), 2 );

		$this->assertSame(
			array(
				array(
					'len' => 11,
					'by'  => 0,
				),
				array(
					'len' => 4,
					'by'  => self::$ana,
				),
				array(
					'len' => 4,
					'by'  => self::$ben,
					'new' => true,
				),
			),
			self::runs( $second, $block_id )
		);
	}

	public function test_an_autosave_gets_no_record() {
		list( $post_id, $room, $block_id ) = $this->make_room();
		$this->type( $room, self::$ben, $block_id, ' draft' );

		wp_set_current_user( self::$ben );
		$autosave_id = wp_create_post_autosave(
			array(
				'post_ID'      => $post_id,
				'post_type'    => 'post',
				'post_title'   => 'A title',
				'post_content' => self::engine()->materialize( $room ),
				'post_excerpt' => '',
			)
		);

		$this->assertIsInt( $autosave_id );
		$this->assertNull( wp_rtc_get_revision_authorship( $autosave_id ) );
		// The saved position is still the one the room started with.
		$this->assertSame( 0, ( new WP_RTC_Table_Storage() )->get_room_meta( $room, WP_Intent_Log_Room_Authorship::SAVED_META_KEY ) );
	}

	public function test_a_post_with_no_room_gets_no_record_and_no_room() {
		list( $post_id, $room ) = $this->make_post();

		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => "<!-- wp:paragraph -->\n<p>Changed</p>\n<!-- /wp:paragraph -->",
			)
		);

		$revision_id = self::newest_revision( $post_id );
		$this->assertGreaterThan( 0, $revision_id );
		$this->assertNull( wp_rtc_get_revision_authorship( $revision_id ) );
		$this->assertNull( ( new WP_RTC_Table_Storage() )->peek_room_engine( $room ) );
	}

	public function test_a_save_that_names_no_position_credits_the_difference_to_the_saver() {
		list( $post_id, $room, $block_id ) = $this->make_room();
		$this->type( $room, self::$ana, $block_id, ' from Ana' );

		// Ben saves other content from outside the editor. The block has
		// no id in it, so it gets the id of the first block of the post.
		wp_set_current_user( self::$ben );
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => "<!-- wp:paragraph -->\n<p>Hello world from Ana and more</p>\n<!-- /wp:paragraph -->",
			)
		);

		$revision_id = self::newest_revision( $post_id );
		$record      = wp_rtc_get_revision_authorship( $revision_id );
		$this->assertFalse( $record['exact'] );
		$this->assertSame( 1, $record['seq'] );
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
					'len' => 9,
					'by'  => self::$ben,
					'new' => true,
				),
			),
			$record['blocks'][ $block_id ]['fields']['content']
		);

		// The room was not changed.
		$this->assertSame( 1, self::engine()->head_seq( $room ) );
	}

	public function test_a_save_with_no_position_that_equals_the_room_is_exact() {
		list( $post_id, $room, $block_id ) = $this->make_room();
		$this->type( $room, self::$ana, $block_id, ' from Ana' );

		wp_set_current_user( self::$ben );
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => wp_slash( self::engine()->materialize( $room ) ),
			)
		);

		$record = wp_rtc_get_revision_authorship( self::newest_revision( $post_id ) );
		$this->assertTrue( $record['exact'] );
		$this->assertSame( 1, $record['seq'] );
		$this->assertSame( self::$ana, $record['blocks'][ $block_id ]['fields']['content'][1]['by'] );
	}

	public function test_a_title_change_from_outside_keeps_unsaved_text_out_of_the_record() {
		list( $post_id, $room, $block_id ) = $this->make_room();
		$this->type( $room, self::$ana, $block_id, ' saved' );
		$this->save( $post_id, self::$ana, self::engine()->materialize( $room ), 1 );

		// Ben types, and does not save.
		$this->type( $room, self::$ben, $block_id, ' unsaved' );

		// Quick Edit changes the title. The content is the saved one.
		wp_set_current_user( self::$ana );
		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Another title',
			)
		);

		$record = wp_rtc_get_revision_authorship( self::newest_revision( $post_id ) );
		$this->assertTrue( $record['exact'] );
		$this->assertSame( 1, $record['seq'] );
		$this->assertSame(
			array(
				array(
					'len' => 11,
					'by'  => 0,
				),
				array(
					'len' => 6,
					'by'  => self::$ana,
				),
			),
			$record['blocks'][ $block_id ]['fields']['content']
		);
		$this->assertSame(
			array(
				'by'  => self::$ana,
				'new' => true,
			),
			$record['props']['title']
		);
	}

	public function test_a_title_someone_changed_in_the_room_is_not_credited_to_the_saver() {
		list( $post_id, $room ) = $this->make_room();

		// Ana changes only the title, in the room.
		wp_set_current_user( self::$ana );
		$result = self::engine()->handle_updates(
			$room,
			300 + self::$ana,
			0,
			array(
				array(
					'type' => WP_Intent_Log_Engine::UPDATE_TYPE_INTENT,
					'data' => wp_json_encode(
						array(
							'intentId' => wp_generate_uuid4(),
							'baseSeq'  => 0,
							'type'     => 'edit_text',
							'payload'  => array(
								'syncId' => WP_Intent_Log_Document::ENTITY_ID,
								'field'  => 'title',
								'ops'    => WP_Intent_Log_Text_Ops::change_ops( 7, 0, ' world' ),
							),
						)
					),
				),
			),
			array()
		);
		$this->assertSame( 'applied', $result['verdicts'][0]['status'] );

		// Ben saves that title and names no position. The blocks are the
		// same at the save before and at the newest position, and only
		// the newest position has the saved title.
		wp_set_current_user( self::$ben );
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'title'   => 'A title world',
					'content' => self::engine()->materialize( $room ),
				)
			)
		);
		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );

		$record = wp_rtc_get_revision_authorship( self::newest_revision( $post_id ) );
		$this->assertSame( 1, $record['seq'] );
		$this->assertTrue( $record['exact'] );
		$this->assertSame(
			array(
				'by'  => self::$ana,
				'new' => true,
			),
			$record['props']['title']
		);
	}

	public function test_a_tab_that_is_behind_saves_a_record_without_changes() {
		list( $post_id, $room, $block_id ) = $this->make_room();

		$this->type( $room, self::$ana, $block_id, ' from Ana' );
		$behind = self::engine()->materialize( $room );
		$this->type( $room, self::$ben, $block_id, ' and Ben' );

		// Ben's tab is ahead and saves first. Ana's tab saves after it,
		// and has not shown Ben's edit yet.
		$this->save( $post_id, self::$ben, self::engine()->materialize( $room ), 2 );
		$revision_id = $this->save( $post_id, self::$ana, $behind, 1 );

		$record = wp_rtc_get_revision_authorship( $revision_id );
		$this->assertSame( 1, $record['seq'] );
		$this->assertFalse( $record['changes'] );
		$this->assertSame( array(), $record['removed'] );
		$this->assertSame(
			array(
				array(
					'len' => 11,
					'by'  => 0,
				),
				array(
					'len' => 9,
					'by'  => self::$ana,
				),
			),
			$record['blocks'][ $block_id ]['fields']['content']
		);

		// The next save from the newest position counts from this one.
		$next = $this->save( $post_id, self::$ben, self::engine()->materialize( $room ), 2 );
		$this->assertSame(
			array(
				'len' => 8,
				'by'  => self::$ben,
				'new' => true,
			),
			self::runs( $next, $block_id )[2]
		);
	}

	public function test_the_savers_own_edit_after_the_named_position_is_not_counted_twice() {
		list( $post_id, $room, $block_id ) = $this->make_room();

		// Ana's edit is stored, and her tab has not shown the answer yet:
		// it still names the position before the edit.
		$this->type( $room, self::$ana, $block_id, ' from Ana' );
		$first = $this->save( $post_id, self::$ana, self::engine()->materialize( $room ), 0 );

		$record = wp_rtc_get_revision_authorship( $first );
		$this->assertSame( 1, $record['seq'] );
		$this->assertTrue( $record['exact'] );

		$this->type( $room, self::$ben, $block_id, '!' );
		$second = $this->save( $post_id, self::$ben, self::engine()->materialize( $room ), 2 );
		$this->assertSame(
			array(
				array(
					'len' => 11,
					'by'  => 0,
				),
				array(
					'len' => 9,
					'by'  => self::$ana,
				),
				array(
					'len' => 1,
					'by'  => self::$ben,
					'new' => true,
				),
			),
			self::runs( $second, $block_id )
		);
	}

	public function test_naming_an_old_position_does_not_turn_other_peoples_text_into_the_savers() {
		list( $post_id, $room, $block_id ) = $this->make_room();
		$this->type( $room, self::$ben, $block_id, ' from Ben' );

		// Ana saves the newest content and says it is from position 0,
		// where Ben's words were not there yet.
		$revision_id = $this->save( $post_id, self::$ana, self::engine()->materialize( $room ), 0 );

		$record = wp_rtc_get_revision_authorship( $revision_id );
		$this->assertSame( 1, $record['seq'] );
		$this->assertSame( 1, $record['head'] );
		$this->assertTrue( $record['exact'] );
		$this->assertSame(
			array(
				'len' => 9,
				'by'  => self::$ben,
				'new' => true,
			),
			$record['blocks'][ $block_id ]['fields']['content'][1]
		);
	}

	public function test_content_that_equals_no_position_is_matched_to_the_nearest_one() {
		list( $post_id, $room, $block_id ) = $this->make_room();
		$this->type( $room, self::$ben, $block_id, ' from Ben' );

		// The newest content plus one word of Ana's own, named as
		// position 0. Only that word is Ana's.
		$content     = str_replace( 'from Ben', 'from Ben, really', self::engine()->materialize( $room ) );
		$revision_id = $this->save( $post_id, self::$ana, $content, 0 );

		$record = wp_rtc_get_revision_authorship( $revision_id );
		$this->assertSame( 1, $record['seq'] );
		$this->assertFalse( $record['exact'] );
		$this->assertSame(
			array(
				array(
					'len' => 11,
					'by'  => 0,
				),
				array(
					'len' => 9,
					'by'  => self::$ben,
					'new' => true,
				),
				array(
					'len' => 8,
					'by'  => self::$ana,
					'new' => true,
				),
			),
			$record['blocks'][ $block_id ]['fields']['content']
		);
	}

	public function test_a_title_change_right_after_the_room_starts_credits_no_text() {
		list( $post_id, $room, $block_id ) = $this->make_room();

		// The first save of the room is made from outside the editor.
		wp_set_current_user( self::$ben );
		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Another title',
			)
		);

		$record = wp_rtc_get_revision_authorship( self::newest_revision( $post_id ) );
		$this->assertTrue( $record['exact'] );
		$this->assertSame(
			array(
				array(
					'len' => 11,
					'by'  => 0,
				),
			),
			$record['blocks'][ $block_id ]['fields']['content']
		);
		$this->assertSame( self::$ben, $record['props']['title']['by'] );
	}

	public function test_what_the_html_filter_rewrites_is_not_credited_to_the_saver() {
		// An author may not save unfiltered HTML, so WordPress filters
		// what they save. The filter writes "&" as "&amp;" in a block's
		// settings and in the title. The author cannot put such a value
		// into the room (the edit waits for approval), but can save a
		// room that holds one: here the post's own embed, and a title
		// that Ana typed.
		$author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id = self::factory()->post->create(
			array(
				'post_author'  => $author,
				'post_title'   => 'Draft',
				'post_content' => wp_slash( "<!-- wp:embed {\"url\":\"https://example.com/watch?v=abc&t=10\",\"type\":\"video\"} -->\n<figure class=\"wp-block-embed is-type-video\"><div class=\"wp-block-embed__wrapper\">\nhttps://example.com/watch?v=abc&amp;t=10\n</div></figure>\n<!-- /wp:embed -->" ),
			)
		);
		$room    = 'postType/post:' . $post_id;
		$embed   = WP_Intent_Log_Planner::genesis_sync_id( $post_id, 0, array( 0 ) );
		$this->assertSame( 0, self::engine()->head_seq( $room ) );
		$this->assertSame( 'https://example.com/watch?v=abc&t=10', self::engine()->document_at( $room, 0 )['root'][0]['attrs']['url'] );

		wp_set_current_user( self::$ana );
		$result = self::engine()->handle_updates(
			$room,
			300 + self::$ana,
			0,
			array(
				array(
					'type' => WP_Intent_Log_Engine::UPDATE_TYPE_INTENT,
					'data' => wp_json_encode(
						array(
							'intentId' => wp_generate_uuid4(),
							'baseSeq'  => 0,
							'type'     => 'edit_text',
							'payload'  => array(
								'syncId' => WP_Intent_Log_Document::ENTITY_ID,
								'field'  => 'title',
								'ops'    => WP_Intent_Log_Text_Ops::change_ops( 0, 5, 'Q & A' ),
							),
						)
					),
				),
			),
			array()
		);
		$this->assertSame( 'applied', $result['verdicts'][0]['status'], wp_json_encode( $result['verdicts'][0] ) );

		$save = function ( string $excerpt ) use ( $post_id, $author, $room ): array {
			wp_set_current_user( $author );
			$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body(
				wp_json_encode(
					array(
						'title'             => 'Q & A',
						'excerpt'           => $excerpt,
						'content'           => self::engine()->materialize( $room ),
						'collaboration_seq' => 1,
					)
				)
			);
			$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );

			return wp_rtc_get_revision_authorship( self::newest_revision( $post_id ) );
		};

		$first = $save( 'One' );
		// The filter did rewrite both.
		$this->assertSame( 'Q &amp; A', get_post( $post_id )->post_title );
		$this->assertStringContainsString( 'abc\u0026amp;t=10', get_post( $post_id )->post_content );

		$this->assertTrue( $first['exact'] );
		$this->assertArrayNotHasKey( 'attrs', $first['blocks'][ $embed ] );
		// The title is still Ana's, from her edit in the room.
		$this->assertSame(
			array(
				'by'  => self::$ana,
				'new' => true,
			),
			$first['props']['title']
		);

		// The next save changes only the excerpt, so it has a revision
		// and a record of its own. The filter rewrites the same values
		// again, and they are still not the author's.
		$second = $save( 'Two' );
		$this->assertArrayHasKey( 'prev', $second );
		$this->assertSame( $author, $second['props']['excerpt']['by'] );
		$this->assertTrue( $second['exact'] );
		$this->assertArrayNotHasKey( 'attrs', $second['blocks'][ $embed ] );
		$this->assertSame( array( 'by' => self::$ana ), $second['props']['title'] );
	}

	public function test_a_setting_the_html_filter_cuts_is_credited_to_the_saver() {
		// The filter removes the markup from this setting when an author
		// saves. The revision then holds another value than the room, and
		// that is this save's doing.
		$author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id = self::factory()->post->create(
			array(
				'post_author'  => $author,
				'post_content' => wp_slash( "<!-- wp:paragraph {\"placeholder\":\"Type \\u003cscript\\u003ex()\\u003c/script\\u003e here\"} -->\n<p>Hello world</p>\n<!-- /wp:paragraph -->" ),
			)
		);
		$room    = 'postType/post:' . $post_id;
		$block   = WP_Intent_Log_Planner::genesis_sync_id( $post_id, 0, array( 0 ) );
		$this->assertSame( 0, self::engine()->head_seq( $room ) );

		$record = wp_rtc_get_revision_authorship( $this->save( $post_id, $author, self::engine()->materialize( $room ), 0 ) );

		$this->assertStringNotContainsString( 'script', get_post( $post_id )->post_content );
		$this->assertFalse( $record['exact'] );
		$this->assertSame( $author, $record['blocks'][ $block ]['attrs']['placeholder']['by'] );
	}

	public function test_a_setting_changed_from_outside_is_still_credited_to_the_saver() {
		list( $post_id, $room, $block_id ) = $this->make_room();

		wp_set_current_user( self::$ben );
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => wp_slash( "<!-- wp:paragraph {\"align\":\"center\"} -->\n<p class=\"has-text-align-center\">Hello world</p>\n<!-- /wp:paragraph -->" ),
			)
		);

		$record = wp_rtc_get_revision_authorship( self::newest_revision( $post_id ) );
		$this->assertFalse( $record['exact'] );
		$this->assertSame( self::$ben, $record['blocks'][ $block_id ]['attrs']['align']['by'] );
		$this->assertSame( 0, self::engine()->head_seq( $room ) );
	}

	public function test_a_save_does_not_reset_a_room_of_an_older_protocol() {
		list( $post_id, $room, $block_id ) = $this->make_room();
		$this->type( $room, self::$ana, $block_id, ' unsaved' );
		$storage = new WP_RTC_Table_Storage();
		$storage->set_room_meta( $room, WP_Intent_Log_Engine::PROTOCOL_META_KEY, WP_Intent_Log_Engine::PROTOCOL_VERSION - 1 );
		$rows = count( $storage->get_updates_after_cursor( $room, 0 ) );

		$revision_id = $this->save( $post_id, self::$ben, get_post( $post_id )->post_content, null );

		$this->assertNull( wp_rtc_get_revision_authorship( $revision_id ) );
		$this->assertCount( $rows, ( new WP_RTC_Table_Storage() )->get_updates_after_cursor( $room, 0 ) );
	}

	public function test_each_record_can_be_checked_against_its_revision_and_the_record_before() {
		list( $post_id, $room, $block_id ) = $this->make_room();

		$this->type( $room, self::$ana, $block_id, ' one' );
		$first = $this->save( $post_id, self::$ana, self::engine()->materialize( $room ), 1 );
		$this->type( $room, self::$ben, $block_id, ' two' );
		$second = $this->save( $post_id, self::$ben, self::engine()->materialize( $room ), 2 );

		$record = wp_rtc_get_revision_authorship( $second );
		$this->assertSame( hash( 'sha256', get_post( $second )->post_content ), $record['contentHash'] );
		$this->assertSame(
			array(
				'revision' => $first,
				'hash'     => hash( 'sha256', get_metadata( 'post', $first, WP_RTC_Revision_Authorship::META_KEY, true ) ),
			),
			$record['prev']
		);
		$this->assertArrayNotHasKey( 'prev', wp_rtc_get_revision_authorship( $first ) );

		$checks = array();
		foreach ( WP_RTC_Revision_Authorship::verify( $post_id ) as $row ) {
			if ( 'yes' === $row['record'] ) {
				$checks[ $row['revision'] ] = array( $row['content'], $row['chain'] );
			}
		}
		$this->assertSame(
			array(
				$first  => array( 'ok', 'start' ),
				$second => array( 'ok', 'ok' ),
			),
			$checks
		);

		// Someone rewrites the first record: Ana's words become Ben's.
		$forged = str_replace( '[4,' . self::$ana . ',1]', '[4,' . self::$ben . ',1]', get_metadata( 'post', $first, WP_RTC_Revision_Authorship::META_KEY, true ) );
		update_metadata( 'post', $first, WP_RTC_Revision_Authorship::META_KEY, wp_slash( $forged ) );
		// And the content of the second revision.
		wp_update_post(
			array(
				'ID'           => $second,
				'post_content' => 'Something else',
			)
		);

		$checks = array();
		foreach ( WP_RTC_Revision_Authorship::verify( $post_id ) as $row ) {
			if ( in_array( $row['revision'], array( $first, $second ), true ) ) {
				$checks[ $row['revision'] ] = array( $row['content'], $row['chain'] );
			}
		}
		$this->assertSame(
			array(
				$first  => array( 'ok', 'start' ),
				$second => array( 'changed', 'broken' ),
			),
			$checks
		);
	}

	public function test_an_action_hands_each_record_to_the_site() {
		list( $post_id, $room, $block_id ) = $this->make_room();
		$this->type( $room, self::$ana, $block_id, ' one' );

		$seen   = array();
		$listen = static function ( $revision_id, $record, $json, $recorded_post_id, $replaces ) use ( &$seen ) {
			$seen[] = array( $revision_id, $record['seq'], $json, $recorded_post_id, $replaces );
		};
		add_action( 'wp_rtc_authorship_recorded', $listen, 10, 5 );

		try {
			$revision_id = $this->save( $post_id, self::$ana, self::engine()->materialize( $room ), 1 );
		} finally {
			remove_action( 'wp_rtc_authorship_recorded', $listen );
		}

		$this->assertSame(
			array( array( $revision_id, 1, get_metadata( 'post', $revision_id, WP_RTC_Revision_Authorship::META_KEY, true ), $post_id, false ) ),
			$seen
		);
	}

	public function test_the_action_says_when_a_restore_replaces_the_record_of_its_save() {
		list( $post_id, $room, $block_id ) = $this->make_room();
		$this->type( $room, self::$ana, $block_id, ' from Ana' );
		$old = $this->save( $post_id, self::$ana, self::engine()->materialize( $room ), 1 );
		$this->type( $room, self::$ben, $block_id, ' and Ben' );
		$this->save( $post_id, self::$ben, self::engine()->materialize( $room ), 2 );

		$seen   = array();
		$listen = static function ( $revision_id, $record, $json, $recorded_post_id, $replaces ) use ( &$seen ) {
			$seen[] = array( $revision_id, isset( $record['restoredFrom'] ), $replaces );
		};
		add_action( 'wp_rtc_authorship_recorded', $listen, 10, 5 );

		try {
			wp_set_current_user( self::$ben );
			wp_restore_post_revision( $old );
		} finally {
			remove_action( 'wp_rtc_authorship_recorded', $listen );
		}

		// The record of the save first, then the one that takes its
		// place, marked as such.
		$restored = self::newest_revision( $post_id );
		$this->assertSame(
			array(
				array( $restored, false, false ),
				array( $restored, true, true ),
			),
			$seen
		);
	}

	public function test_a_restore_writes_no_record_while_recording_is_off() {
		list( $post_id, $room, $block_id ) = $this->make_room();
		$this->type( $room, self::$ana, $block_id, ' from Ana' );
		$old = $this->save( $post_id, self::$ana, self::engine()->materialize( $room ), 1 );
		$this->type( $room, self::$ben, $block_id, ' and Ben' );
		$this->save( $post_id, self::$ben, self::engine()->materialize( $room ), 2 );

		$fired  = 0;
		$listen = static function () use ( &$fired ) {
			++$fired;
		};
		add_filter( 'wp_rtc_record_authorship', '__return_false' );
		add_action( 'wp_rtc_authorship_recorded', $listen );

		try {
			wp_set_current_user( self::$ben );
			wp_restore_post_revision( $old );
		} finally {
			remove_filter( 'wp_rtc_record_authorship', '__return_false' );
			remove_action( 'wp_rtc_authorship_recorded', $listen );
		}

		$restored = self::newest_revision( $post_id );
		$this->assertNotSame( $old, $restored );
		$this->assertNull( wp_rtc_get_revision_authorship( $restored ) );
		$this->assertSame( 0, $fired );
	}

	public function test_a_restored_revision_keeps_who_wrote_it_and_names_who_restored() {
		list( $post_id, $room, $block_id ) = $this->make_room();

		$this->type( $room, self::$ana, $block_id, ' from Ana' );
		$old = $this->save( $post_id, self::$ana, self::engine()->materialize( $room ), 1 );
		$this->type( $room, self::$ben, $block_id, ' and Ben' );
		$this->save( $post_id, self::$ben, self::engine()->materialize( $room ), 2 );

		wp_set_current_user( self::$ben );
		wp_restore_post_revision( $old );

		$restored = self::newest_revision( $post_id );
		$this->assertNotSame( $old, $restored );
		$record = wp_rtc_get_revision_authorship( $restored );
		$this->assertSame( $old, $record['restoredFrom'] );
		$this->assertSame( self::$ben, $record['restoredBy'] );
		$this->assertFalse( $record['changes'] );
		$this->assertSame( array(), $record['removed'] );
		$this->assertSame(
			array(
				array(
					'len' => 11,
					'by'  => 0,
				),
				array(
					'len' => 9,
					'by'  => self::$ana,
				),
			),
			$record['blocks'][ $block_id ]['fields']['content']
		);
	}

	public function test_a_new_room_starts_from_the_newest_revisions_record() {
		list( $post_id, $room, $block_id ) = $this->make_room();

		$this->type( $room, self::$ana, $block_id, ' from Ana' );
		$this->save( $post_id, self::$ana, self::engine()->materialize( $room ), 1 );

		// The room is reset: its rows and its working record are gone.
		$this->assertTrue( ( new WP_RTC_Table_Storage() )->reset_room( $room ) );
		$this->assertSame( 0, self::engine()->head_seq( $room ) );

		$this->assertSame(
			array(
				array(
					'len' => 11,
					'by'  => 0,
				),
				array(
					'len' => 9,
					'by'  => self::$ana,
				),
			),
			self::engine()->authorship_at( $room, 0 )['blocks'][ $block_id ]['fields']['content']
		);

		$this->type( $room, self::$ben, $block_id, ' and Ben' );
		$revision_id = $this->save( $post_id, self::$ben, self::engine()->materialize( $room ), 1 );
		$this->assertSame(
			array(
				array(
					'len' => 11,
					'by'  => 0,
				),
				array(
					'len' => 9,
					'by'  => self::$ana,
				),
				array(
					'len' => 8,
					'by'  => self::$ben,
					'new' => true,
				),
			),
			self::runs( $revision_id, $block_id )
		);
	}

	public function test_a_new_room_ignores_a_record_that_does_not_fit_the_content() {
		list( $post_id, $room, $block_id ) = $this->make_room();

		$this->type( $room, self::$ana, $block_id, ' from Ana' );
		$revision_id = $this->save( $post_id, self::$ana, self::engine()->materialize( $room ), 1 );

		// The content changes with the revisions turned off, so the
		// newest record describes other content.
		remove_action( 'post_updated', 'wp_save_post_revision' );
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => "<!-- wp:paragraph -->\n<p>Other</p>\n<!-- /wp:paragraph -->",
			)
		);
		add_action( 'post_updated', 'wp_save_post_revision', 10, 1 );
		$this->assertSame( $revision_id, self::newest_revision( $post_id ) );

		( new WP_RTC_Table_Storage() )->reset_room( $room );
		$this->assertSame( 0, self::engine()->head_seq( $room ) );

		$this->assertSame(
			array(
				array(
					'len' => 5,
					'by'  => 0,
				),
			),
			self::engine()->authorship_at( $room, 0 )['blocks'][ $block_id ]['fields']['content']
		);
	}

	public function test_the_filter_turns_the_record_off() {
		add_filter( 'wp_rtc_record_authorship', '__return_false' );

		try {
			list( $post_id, $room, $block_id ) = $this->make_room();
			$this->type( $room, self::$ana, $block_id, ' from Ana' );
			$revision_id = $this->save( $post_id, self::$ana, self::engine()->materialize( $room ), 1 );

			$this->assertNull( wp_rtc_get_revision_authorship( $revision_id ) );
		} finally {
			remove_filter( 'wp_rtc_record_authorship', '__return_false' );
		}
	}

	public function test_a_failure_in_the_record_does_not_fail_the_save() {
		$fail = static function () {
			throw new RuntimeException( 'broken' );
		};

		list( $post_id, $room, $block_id ) = $this->make_room();
		$this->type( $room, self::$ana, $block_id, ' from Ana' );
		$content = self::engine()->materialize( $room );
		add_filter( 'wp_rtc_record_authorship', $fail );

		try {
			$revision_id = $this->save( $post_id, self::$ana, $content, 1 );

			$this->assertGreaterThan( 0, $revision_id );
			$this->assertNull( wp_rtc_get_revision_authorship( $revision_id ) );
			$this->assertStringContainsString( 'from Ana', get_post( $post_id )->post_content );
		} finally {
			remove_filter( 'wp_rtc_record_authorship', $fail );
		}
	}

	public function test_the_stored_json_writes_empty_maps_as_objects() {
		list( $post_id, $room ) = $this->make_room();

		// A save that changes nothing in the room: no title change, and
		// the block has no changed settings.
		$revision_id = $this->save( $post_id, self::$ana, self::engine()->materialize( $room ), 0 );

		$stored = get_metadata( 'post', $revision_id, WP_RTC_Revision_Authorship::META_KEY, true );
		$this->assertStringContainsString( '"props":{}', $stored );
		$this->assertStringContainsString( '"removed":{}', $stored );
		$this->assertStringContainsString( '"removedBlocks":[]', $stored );
		// A run is stored as a short list: its length and its writer.
		$this->assertStringContainsString( '"content":[[11,0]]', $stored );
		$this->assertSame( array(), wp_rtc_get_revision_authorship( $revision_id )['removed'] );
		$this->assertSame( array(), wp_rtc_get_revision_authorship( $revision_id )['props'] );

		// An empty post has no blocks.
		$this->assertStringContainsString(
			'"blocks":{}',
			WP_RTC_Revision_Authorship::encode(
				array(
					'v'       => 1,
					'blocks'  => array(),
					'props'   => array(),
					'removed' => array(),
				)
			)
		);
	}

	public function test_the_numbers_per_user_of_a_record() {
		list( $post_id, $room, $block_id ) = $this->make_room();

		$this->type( $room, self::$ana, $block_id, ' from Ana' );
		$this->change( $room, self::$ben, $block_id, 0, 6, '' );
		$revision_id = $this->save( $post_id, self::$ben, self::engine()->materialize( $room ), 2 );

		$this->assertSame(
			array(
				0          => array(
					'wrote'              => 5,
					'added'              => 0,
					'removed'            => 0,
					'blocks_added'       => 0,
					'attributes_changed' => 0,
				),
				self::$ana => array(
					'wrote'              => 9,
					'added'              => 9,
					'removed'            => 0,
					'blocks_added'       => 0,
					'attributes_changed' => 0,
				),
				self::$ben => array(
					'wrote'              => 0,
					'added'              => 0,
					'removed'            => 6,
					'blocks_added'       => 0,
					'attributes_changed' => 0,
				),
			),
			WP_RTC_Revision_Authorship::summarize( wp_rtc_get_revision_authorship( $revision_id ) )
		);
	}

	public function test_deleting_the_plugin_deletes_the_records() {
		list( $post_id, $room, $block_id ) = $this->make_room();
		$this->type( $room, self::$ana, $block_id, ' from Ana' );
		$revision_id = $this->save( $post_id, self::$ana, self::engine()->materialize( $room ), 1 );
		$this->assertIsArray( wp_rtc_get_revision_authorship( $revision_id ) );

		WP_RTC_Revision_Authorship::delete_all();

		$this->assertNull( wp_rtc_get_revision_authorship( $revision_id ) );
	}
}
