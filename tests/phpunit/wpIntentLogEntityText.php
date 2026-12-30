<?php
/**
 * Tests for the post's own text fields in the intent-log engine: the
 * title, the excerpt, and the text meta keys a plugin names.
 *
 * - The room's first document stores them as text outside the blocks,
 *   and not as properties.
 * - An edit names them with a reserved id, and two edits to different
 *   parts of one field are both kept.
 * - The reserved id adds no field.
 *
 * The planner's part is in the frozen vectors (wpIntentLogPlanner.php).
 *
 * @package Gutenberg
 */

/**
 * @group collaboration
 */
class Tests_Collaboration_WpIntentLogEntityText extends WP_UnitTestCase {
	const META_KEY = 'rtc_entity_text_subtitle';

	/**
	 * Editor user ID.
	 *
	 * @var int
	 */
	protected static $editor_id;

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$editor_id = $factory->user->create( array( 'role' => 'editor' ) );
	}

	public static function wpTearDownAfterClass() {
		self::delete_user( self::$editor_id );
	}

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::$editor_id );
		register_post_meta(
			'post',
			self::META_KEY,
			array(
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => true,
			)
		);
	}

	public function tear_down() {
		unregister_post_meta( 'post', self::META_KEY );
		remove_all_filters( 'wp_rtc_text_fields' );
		parent::tear_down();
	}

	/**
	 * A new engine over a new storage, as a web request builds one.
	 *
	 * @return WP_Intent_Log_Engine Engine.
	 */
	private static function engine(): WP_Intent_Log_Engine {
		return new WP_Intent_Log_Engine( new WP_RTC_Table_Storage() );
	}

	/**
	 * Creates a post and opens its room.
	 *
	 * @param array $post The post's fields.
	 * @return array{string, array} Room name, and the room's first document.
	 */
	private static function open_room( array $post ): array {
		$post_id  = self::factory()->post->create(
			array_merge(
				array(
					'post_author'  => self::$editor_id,
					'post_content' => "<!-- wp:paragraph -->\n<p>Body</p>\n<!-- /wp:paragraph -->",
				),
				$post
			)
		);
		$room     = 'postType/post:' . $post_id;
		$response = self::engine()->get_updates_since( $room, 101, 0, array() );

		foreach ( $response['updates'] as $update ) {
			if ( WP_Intent_Log_Engine::UPDATE_TYPE_SNAPSHOT === $update['type'] ) {
				return array( $room, json_decode( $update['data'], true )['doc'] );
			}
		}

		self::fail( 'The first read of a room must hold its first document.' );
	}

	/**
	 * An edit to one of the post's text fields.
	 *
	 * @param string $id       Edit id.
	 * @param string $field    The text field.
	 * @param array  $ops      The steps.
	 * @param int    $base_seq The position the edit was made against.
	 * @return array Typed update.
	 */
	private static function text_edit( string $id, string $field, array $ops, int $base_seq = 0 ): array {
		return array(
			'type' => WP_Intent_Log_Engine::UPDATE_TYPE_INTENT,
			'data' => wp_json_encode(
				array(
					'intentId' => $id,
					'baseSeq'  => $base_seq,
					'txnId'    => null,
					'type'     => 'edit_text',
					'payload'  => array(
						'syncId' => WP_Intent_Log_Document::ENTITY_ID,
						'field'  => $field,
						'ops'    => $ops,
					),
				)
			),
		);
	}

	/**
	 * The verdict for one edit id in an answer.
	 *
	 * @param array|WP_Error $answer The engine's answer.
	 * @param string         $id     Edit id.
	 * @return array|null The verdict without its id, or null when absent.
	 */
	private static function verdict( $answer, string $id ): ?array {
		if ( is_wp_error( $answer ) ) {
			return null;
		}

		foreach ( $answer['verdicts'] ?? array() as $verdict ) {
			if ( ( $verdict['intentId'] ?? null ) === $id ) {
				unset( $verdict['intentId'] );
				return $verdict;
			}
		}

		return Intent_Log_Sent_Verdicts::from_rows( $answer['updates'] ?? array(), $id );
	}

	/**
	 * The room's document now.
	 *
	 * @param string $room Room name.
	 * @return array Document.
	 */
	private static function head( string $room ): array {
		$engine = self::engine();

		return $engine->document_at( $room, $engine->head_seq( $room ) );
	}

	public function test_first_document_holds_the_title_and_the_excerpt_as_text() {
		list( , $doc ) = self::open_room(
			array(
				'post_title'   => 'Hello world',
				'post_excerpt' => 'An excerpt',
			)
		);

		$this->assertSame(
			array(
				'fields' => array(
					'title'   => array(
						'text'    => 'Hello world',
						'formats' => array(),
					),
					'excerpt' => array(
						'text'    => 'An excerpt',
						'formats' => array(),
					),
				),
				'kinds'  => array(
					'title'   => 'rich',
					'excerpt' => 'plain',
				),
			),
			$doc['entity']
		);
		$this->assertArrayNotHasKey( 'title', $doc['props'] );
		$this->assertArrayNotHasKey( 'excerpt', $doc['props'] );
		// Every other property is still a value that is replaced whole.
		$this->assertSame( 'publish', $doc['props']['status'] );
	}

	public function test_title_is_read_as_markup_and_excerpt_letter_for_letter() {
		list( , $doc ) = self::open_room(
			array(
				'post_title'   => 'Tom &amp; <em>Jerry</em>',
				'post_excerpt' => "Tom &amp; <em>Jerry</em>\r\nx",
			)
		);
		$title         = $doc['entity']['fields']['title'];
		$excerpt       = $doc['entity']['fields']['excerpt'];

		// One letter for the `&`, and a format for the tag.
		$this->assertSame( 'Tom & Jerry', $title['text'] );
		$this->assertCount( 1, $title['formats'] );
		$this->assertSame( 6, $title['formats'][0]['start'] );
		$this->assertSame( 11, $title['formats'][0]['end'] );
		// As a `textarea` in the browser holds it.
		$this->assertSame( "Tom &amp; <em>Jerry</em>\nx", $excerpt['text'] );
		$this->assertSame( array(), $excerpt['formats'] );
	}

	public function test_a_meta_key_a_plugin_names_is_a_text_field() {
		add_filter(
			'wp_rtc_text_fields',
			static function ( $fields ) {
				$fields[ 'meta.' . self::META_KEY ] = 'plain';

				return $fields;
			}
		);
		add_action(
			'wp_insert_post',
			static function ( $post_id ) {
				update_post_meta( $post_id, self::META_KEY, 'A subtitle' );
			}
		);

		list( , $doc ) = self::open_room( array() );

		remove_all_actions( 'wp_insert_post' );

		$this->assertSame( 'A subtitle', $doc['entity']['fields'][ 'meta.' . self::META_KEY ]['text'] );
		$this->assertSame( 'plain', $doc['entity']['kinds'][ 'meta.' . self::META_KEY ] );
		$this->assertArrayNotHasKey( 'meta.' . self::META_KEY, $doc['props'] );
	}

	public function test_a_meta_key_nobody_names_stays_a_property() {
		add_action(
			'wp_insert_post',
			static function ( $post_id ) {
				update_post_meta( $post_id, self::META_KEY, 'A subtitle' );
			}
		);

		list( , $doc ) = self::open_room( array() );

		remove_all_actions( 'wp_insert_post' );

		$this->assertSame( 'A subtitle', $doc['props'][ 'meta.' . self::META_KEY ] );
		$this->assertArrayNotHasKey( 'meta.' . self::META_KEY, $doc['entity']['fields'] );
	}

	public function test_two_changes_to_different_ends_of_the_title_are_both_kept() {
		list( $room ) = self::open_room( array( 'post_title' => 'Hello world' ) );

		// Neither tab has seen the other's edit.
		$first  = self::engine()->handle_updates(
			$room,
			201,
			0,
			array( self::text_edit( 'a-1', 'title', WP_Intent_Log_Text_Ops::change_ops( 0, 0, 'Oh, ' ) ) ),
			array()
		);
		$second = self::engine()->handle_updates(
			$room,
			202,
			0,
			array( self::text_edit( 'b-1', 'title', WP_Intent_Log_Text_Ops::change_ops( 11, 0, '!' ) ) ),
			array()
		);

		$this->assertSame( 'applied', self::verdict( $first, 'a-1' )['status'] );
		$this->assertSame( 'applied', self::verdict( $second, 'b-1' )['status'] );
		$this->assertSame( 'Oh, Hello world!', self::head( $room )['entity']['fields']['title']['text'] );
	}

	public function test_two_changes_to_the_same_word_of_the_title_set_the_second_aside() {
		list( $room ) = self::open_room( array( 'post_title' => 'Hello world' ) );

		self::engine()->handle_updates(
			$room,
			201,
			0,
			array( self::text_edit( 'a-1', 'title', WP_Intent_Log_Text_Ops::change_ops( 6, 5, 'planet' ) ) ),
			array()
		);
		$second = self::engine()->handle_updates(
			$room,
			202,
			0,
			array( self::text_edit( 'b-1', 'title', WP_Intent_Log_Text_Ops::change_ops( 6, 5, 'globe' ) ) ),
			array()
		);

		$this->assertSame( 'held', self::verdict( $second, 'b-1' )['status'] );
		$this->assertSame( 'Hello planet', self::head( $room )['entity']['fields']['title']['text'] );
	}

	public function test_held_title_includes_the_authors_field_after_prior_edits() {
		list( $room ) = self::open_room( array( 'post_title' => 'Hello world' ) );
		self::engine()->handle_updates(
			$room,
			201,
			0,
			array( self::text_edit( 'a', 'title', WP_Intent_Log_Text_Ops::change_ops( 6, 5, 'planet' ) ) ),
			array()
		);
		self::engine()->handle_updates(
			$room,
			202,
			0,
			array(
				self::text_edit( 'b1', 'title', WP_Intent_Log_Text_Ops::change_ops( 0, 0, 'Oh, ' ) ),
				self::text_edit( 'b2', 'title', WP_Intent_Log_Text_Ops::change_ops( 10, 5, 'globe' ) ),
			),
			array()
		);
		$response = self::engine()->get_updates_since( $room, 303, 0, array() );
		foreach ( $response['updates'] as $update ) {
			if ( WP_Intent_Log_Engine::UPDATE_TYPE_HELD === $update['type'] ) {
				$held = json_decode( $update['data'], true );
				$this->assertSame( 'Oh, Hello globe', $held['context']['proposedField']['text'] );
				return;
			}
		}
		self::fail( 'The overlapping title edit must be held.' );
	}

	public function test_plain_text_requires_approval_for_protected_markup_after_merging() {
		add_filter(
			'wp_rtc_text_fields',
			static function ( $fields ) {
				$fields[ 'meta.' . self::META_KEY ] = 'plain';
				return $fields;
			}
		);
		list( $room ) = self::open_room( array( 'post_excerpt' => 'Text' ) );
		$meta         = 'meta.' . self::META_KEY;
		$markup       = '<script>example</script>';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertFalse( current_user_can( 'unfiltered_html' ) );

		$answer = self::engine()->handle_updates(
			$room,
			201,
			0,
			array(
				self::text_edit( 'excerpt', 'excerpt', WP_Intent_Log_Text_Ops::change_ops( 4, 0, $markup ) ),
				self::text_edit( 'meta', $meta, WP_Intent_Log_Text_Ops::change_ops( 0, 0, $markup ) ),
				self::text_edit( 'safe', 'title', WP_Intent_Log_Text_Ops::change_ops( 0, 0, $markup ) ),
			),
			array()
		);
		foreach ( array( 'excerpt', 'meta' ) as $id ) {
			$this->assertSame( 'requires-approval', self::verdict( $answer, $id )['reason'] ?? null );
		}
		$this->assertSame( 'applied', self::verdict( $answer, 'safe' )['status'] );
		$fields = self::head( $room )['entity']['fields'];
		$this->assertSame( 'Text', $fields['excerpt']['text'] );
		$this->assertSame( '', $fields[ $meta ]['text'] );
	}

	public function test_plain_text_checks_the_rebased_value_even_when_the_insert_is_safe() {
		list( $room ) = self::open_room( array( 'post_excerpt' => '<em>Text</em>' ) );
		self::engine()->handle_updates(
			$room,
			201,
			0,
			array( self::text_edit( 'prefix', 'excerpt', WP_Intent_Log_Text_Ops::change_ops( 0, 0, 'Intro ' ) ) ),
			array()
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$answer = self::engine()->handle_updates(
			$room,
			202,
			0,
			array( self::text_edit( 'tag', 'excerpt', WP_Intent_Log_Text_Ops::change_ops( 1, 2, 'script' ) ) ),
			array()
		);
		$this->assertSame( 'requires-approval', self::verdict( $answer, 'tag' )['reason'] ?? null );
		$this->assertSame( 'Intro <em>Text</em>', self::head( $room )['entity']['fields']['excerpt']['text'] );
	}

	public function test_a_protected_plain_edit_holds_its_whole_transaction() {
		list( $room ) = self::open_room( array( 'post_excerpt' => 'Text' ) );
		$updates      = array(
			self::text_edit( 'safe', 'excerpt', WP_Intent_Log_Text_Ops::change_ops( 4, 0, ' more' ) ),
			self::text_edit( 'unsafe', 'excerpt', WP_Intent_Log_Text_Ops::change_ops( 9, 0, '<iframe></iframe>' ) ),
		);
		foreach ( $updates as $index => $update ) {
			$edit                      = json_decode( $update['data'], true );
			$edit['txnId']             = 'paste';
			$updates[ $index ]['data'] = wp_json_encode( $edit );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$answer = self::engine()->handle_updates( $room, 201, 0, $updates, array() );

		foreach ( array( 'safe', 'unsafe' ) as $id ) {
			$this->assertSame( 'requires-approval', self::verdict( $answer, $id )['reason'] ?? null );
		}
		$this->assertSame( 'Text', self::head( $room )['entity']['fields']['excerpt']['text'] );
	}

	/**
	 * Text an author types into the excerpt. The filter writes `&` and
	 * `<` another way and removes nothing from the first group.
	 *
	 * @return array[] The typed text, whether it is held.
	 */
	public static function data_plain_text_from_an_author(): array {
		return array(
			'an &'                          => array( ' Salt & pepper', false ),
			'a < and a >'                   => array( ' 1 < 2 and 3 > 2', false ),
			'an address with &'             => array( ' https://example.com/?a=1&b=2', false ),
			'a tag the filter allows'       => array( " <em class='x'>more</em><br />", false ),
			'a tag with an event attribute' => array( ' <em onclick="x()">more</em>', true ),
			'an image with an event'        => array( ' <img src=x onerror=alert(1)>', true ),
			'a link with a script URL'      => array( ' <a href="javascript:alert(1)">more</a>', true ),
			'a link with its address twice' => array( ' <a href="x" href="javascript:alert(1)">more</a>', true ),
			'a tag that does not end'       => array( ' <img src=x onerror=alert(1) ', true ),
			'a null byte after a <'         => array( " <\0img src=x onerror=alert(1)>", true ),
			'a null byte in text'           => array( " Salt \0 pepper", true ),
		);
	}

	/**
	 * @dataProvider data_plain_text_from_an_author
	 *
	 * @param string $typed The typed text.
	 * @param bool   $held  Whether the edit is held.
	 */
	public function test_plain_text_is_held_only_when_the_filter_removes_something( string $typed, bool $held ) {
		list( $room ) = self::open_room( array( 'post_excerpt' => 'Text' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$edit   = self::text_edit( 'typed', 'excerpt', WP_Intent_Log_Text_Ops::change_ops( 4, 0, $typed ) );
		$answer = self::engine()->handle_updates( $room, 201, 0, array( $edit ), array() );

		if ( $held ) {
			$this->assertSame( 'requires-approval', self::verdict( $answer, 'typed' )['reason'] ?? null );
			$this->assertSame( 'Text', self::head( $room )['entity']['fields']['excerpt']['text'] );
		} else {
			$this->assertSame( 'applied', self::verdict( $answer, 'typed' )['status'] );
			$this->assertSame( 'Text' . $typed, self::head( $room )['entity']['fields']['excerpt']['text'] );
		}
	}

	public function test_plain_text_allows_safe_edits_and_respects_unfiltered_html() {
		list( $room ) = self::open_room( array( 'post_excerpt' => 'Text' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$safe   = self::text_edit( 'safe', 'excerpt', WP_Intent_Log_Text_Ops::change_ops( 4, 0, ' <em>more</em>' ) );
		$answer = self::engine()->handle_updates( $room, 201, 0, array( $safe ), array() );
		$this->assertSame( 'applied', self::verdict( $answer, 'safe' )['status'] );

		wp_set_current_user( self::$editor_id );
		$this->assertTrue( current_user_can( 'unfiltered_html' ) );
		$allowed = self::text_edit( 'allowed', 'excerpt', WP_Intent_Log_Text_Ops::change_ops( 0, 0, '<iframe></iframe>' ), 1 );
		$answer  = self::engine()->handle_updates( $room, 202, 0, array( $allowed ), array() );
		$this->assertSame( 'applied', self::verdict( $answer, 'allowed' )['status'] );
		$this->assertSame( '<iframe></iframe>Text <em>more</em>', self::head( $room )['entity']['fields']['excerpt']['text'] );
	}

	public function test_a_split_block_edit_cannot_contain_an_entity_field() {
		list( $room, $doc )   = self::open_room( array( 'post_excerpt' => 'Text' ) );
		$update               = self::text_edit( 'split', 'excerpt', WP_Intent_Log_Text_Ops::change_ops( 0, 0, 'Added' ) );
		$edit                 = json_decode( $update['data'], true );
		$part                 = $edit['payload'];
		$edit['payload']      = array(
			'syncId' => $doc['root'][0]['syncId'],
			'field'  => 'content',
			'ops'    => WP_Intent_Log_Text_Ops::change_ops( 0, 0, 'Body' ),
		);
		$edit['payloadParts'] = array( $edit['payload'], $part );
		$update['data']       = wp_json_encode( $edit );
		$answer               = self::engine()->handle_updates( $room, 201, 0, array( $update ), array() );
		$this->assertSame( 'invalid-payload', self::verdict( $answer, 'split' )['reason'] );
		$this->assertSame( 'Text', self::head( $room )['entity']['fields']['excerpt']['text'] );
	}

	public function test_an_edit_adds_no_text_field() {
		list( $room ) = self::open_room( array( 'post_title' => 'Hello world' ) );

		$answer = self::engine()->handle_updates(
			$room,
			201,
			0,
			array( self::text_edit( 'a-1', 'slug', WP_Intent_Log_Text_Ops::change_ops( 0, 0, 'x' ) ) ),
			array()
		);

		$this->assertSame(
			array(
				'status' => 'discarded',
				'reason' => 'missing-target',
			),
			self::verdict( $answer, 'a-1' )
		);
		$this->assertSame( array( 'title', 'excerpt' ), array_keys( self::head( $room )['entity']['fields'] ) );
	}

	public function test_a_room_that_is_not_a_post_has_no_text_fields() {
		$engine   = self::engine();
		$response = $engine->get_updates_since( 'taxonomy/category:1', 101, 0, array() );
		$doc      = json_decode( $response['updates'][0]['data'], true )['doc'];

		$this->assertArrayNotHasKey( 'entity', $doc );
	}
}
