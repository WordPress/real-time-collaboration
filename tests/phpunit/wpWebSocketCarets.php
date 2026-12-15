<?php
/**
 * Tests for the daemon's caret relay: a caret message goes to the room's
 * other sockets and nowhere else, and nothing is stored or read for it.
 *
 * @package gutenberg
 * @subpackage Collaboration
 *
 * @group collaboration
 */
class Tests_Collaboration_WpWebSocketCarets extends WP_UnitTestCase {

	protected static int $editor_id;
	protected static int $post_id;
	protected static int $other_post_id;

	/**
	 * Recording connections by name.
	 *
	 * @var array<string, WP_WebSocket_Connection>
	 */
	private $connections = array();

	/**
	 * Registers the opaque-relay fixture engine.
	 *
	 * @param WP_RTC_Engine[] $engines Engines to register.
	 * @param WP_RTC_Storage  $storage Storage backend.
	 * @return WP_RTC_Engine[] Engines including the fixture.
	 */
	public static function register_fixture_engine( array $engines, WP_RTC_Storage $storage ): array {
		$engines[] = new Test_Opaque_Relay_Engine( $storage );
		return $engines;
	}

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$editor_id     = $factory->user->create( array( 'role' => 'editor' ) );
		self::$post_id       = $factory->post->create( array( 'post_author' => self::$editor_id ) );
		self::$other_post_id = $factory->post->create( array( 'post_author' => self::$editor_id ) );
	}

	public static function wpTearDownAfterClass() {
		self::delete_user( self::$editor_id );
		wp_delete_post( self::$post_id, true );
		wp_delete_post( self::$other_post_id, true );
	}

	public function set_up() {
		parent::set_up();
		add_filter( 'wp_rtc_engines', array( self::class, 'register_fixture_engine' ), 10, 2 );
		add_filter( 'wp_rtc_engine_for_room', static fn() => Test_Opaque_Relay_Engine::SLUG );
		wp_set_current_user( self::$editor_id );
	}

	/**
	 * Builds a daemon with a fresh storage object.
	 *
	 * @return WP_WebSocket_Sync_Server The daemon.
	 */
	private function daemon(): WP_WebSocket_Sync_Server {
		return new WP_WebSocket_Sync_Server( new WP_RTC_HTTP_Polling_Sync_Server( new WP_RTC_Table_Storage() ), '127.0.0.1', 0 );
	}

	/**
	 * The room of a post.
	 *
	 * @param int|null $post_id The post. The first test post when null.
	 * @return string The room name.
	 */
	private function room( ?int $post_id = null ): string {
		return 'postType/post:' . ( $post_id ?? self::$post_id );
	}

	/**
	 * Adds an authenticated socket to a daemon; every text frame the
	 * daemon sends it is recorded.
	 *
	 * @param WP_WebSocket_Sync_Server $server The daemon.
	 * @param string                   $name   A name for the socket.
	 * @param int                      $key    Client key.
	 */
	private function add_socket( WP_WebSocket_Sync_Server $server, string $name, int $key ): void {
		$conn = new class() extends WP_WebSocket_Connection {
			/**
			 * Captured text frames.
			 *
			 * @var string[]
			 */
			public $sent        = array();
			public bool $closed = false;

			// phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found -- No network socket in this test.
			public function __construct() {
			}

			public function is_open(): bool {
				return ! $this->closed;
			}

			public function has_pending_writes(): bool {
				return false;
			}

			public function send_text( string $payload ): void {
				$this->sent[] = $payload;
			}

			public function send_ping( string $payload = '' ): void {
			}

			public function send_close( int $code = 1000, string $reason = '' ): void {
			}

			public function close(): void {
				$this->closed = true;
			}
		};

		$this->connections[ $name ] = $conn;
		$clients                    = new ReflectionProperty( WP_WebSocket_Sync_Server::class, 'clients' );
		$clients->setAccessible( true );
		$all         = $clients->getValue( $server );
		$all[ $key ] = array(
			'closing'       => false,
			'conn'          => $conn,
			'connected_at'  => microtime( true ),
			'cookie'        => wp_generate_auth_cookie( self::$editor_id, time() + 3600, 'logged_in' ),
			'ip'            => '127.0.0.1',
			'last_seen'     => microtime( true ),
			'message_times' => array(),
			'rooms'         => array(),
			'user_id'       => self::$editor_id,
		);
		$clients->setValue( $server, $all );
	}

	/**
	 * Sends one message from a socket.
	 *
	 * @param WP_WebSocket_Sync_Server $server  The daemon.
	 * @param int                      $key     Client key.
	 * @param array|string             $message The message, or its raw text.
	 */
	private function send( WP_WebSocket_Sync_Server $server, int $key, $message ): void {
		$method = new ReflectionMethod( WP_WebSocket_Sync_Server::class, 'handle_message' );
		$method->setAccessible( true );

		if ( ! is_string( $message ) ) {
			$message = wp_json_encode( $message );
		}

		$method->invoke( $server, $key, $message );
	}

	/**
	 * Joins a room from a socket, then forgets the frames that caused.
	 *
	 * @param WP_WebSocket_Sync_Server $server    The daemon.
	 * @param int                      $key       Client key.
	 * @param int                      $client_id The tab's client id.
	 * @param string|null              $room      The room. The first test post's when null.
	 */
	private function join( WP_WebSocket_Sync_Server $server, int $key, int $client_id, ?string $room = null ): void {
		$this->send( $server, $key, $this->join_message( $client_id, $room ) );

		foreach ( $this->connections as $conn ) {
			$conn->sent = array();
		}
	}

	/**
	 * The message a tab joins a room with.
	 *
	 * @param int         $client_id The tab's client id.
	 * @param string|null $room      The room. The first test post's when null.
	 * @return array The message.
	 */
	private function join_message( int $client_id, ?string $room = null ): array {
		return array(
			'type'  => 'sync',
			'rooms' => array(
				array(
					'room'            => $room ?? $this->room(),
					'client_id'       => $client_id,
					'afterRowId'      => 0,
					'engine_protocol' => Test_Opaque_Relay_Engine::PROTOCOL_VERSION,
					'awareness'       => array( 'user' => 'test' ),
					'presence_token'  => 'caret-test-' . $client_id,
					'updates'         => array(),
				),
			),
		);
	}

	/**
	 * A caret message.
	 *
	 * @param int         $client_id The sender's client id.
	 * @param array|null  $state     The caret, or null to take it away.
	 * @param string|null $room      The room. The first test post's when null.
	 * @return array The message.
	 */
	private function caret( int $client_id, ?array $state, ?string $room = null ): array {
		return array(
			'type'      => 'caret',
			'room'      => $room ?? $this->room(),
			'client_id' => $client_id,
			'state'     => $state,
		);
	}

	/**
	 * A caret at an offset of a paragraph's text.
	 *
	 * @param int $offset The offset.
	 * @return array The caret.
	 */
	private function caret_at( int $offset ): array {
		return array(
			'seq'    => 340,
			'author' => 'tab-a1',
			'start'  => array(
				'syncId' => 'b7',
				'field'  => 'content',
				'offset' => $offset,
			),
		);
	}

	/**
	 * The frames a socket received, decoded.
	 *
	 * @param string $name The socket's name.
	 * @return array[] The frames.
	 */
	private function frames( string $name ): array {
		return array_map(
			static fn( $raw ) => json_decode( $raw, true ),
			$this->connections[ $name ]->sent
		);
	}

	/**
	 * Three sockets: Alice and Bob in the first post, Carol in the other.
	 *
	 * @return WP_WebSocket_Sync_Server The daemon.
	 */
	private function daemon_with_three_people(): WP_WebSocket_Sync_Server {
		$server = $this->daemon();
		$this->add_socket( $server, 'alice', 1 );
		$this->add_socket( $server, 'bob', 2 );
		$this->add_socket( $server, 'carol', 3 );
		$this->join( $server, 1, 11 );
		$this->join( $server, 2, 22 );
		$this->join( $server, 3, 33, $this->room( self::$other_post_id ) );

		return $server;
	}

	public function test_an_answer_to_a_sync_message_lists_the_caret_feature() {
		$server = $this->daemon();
		$this->add_socket( $server, 'alice', 1 );
		$this->send( $server, 1, $this->join_message( 11 ) );

		$frames = $this->frames( 'alice' );

		$this->assertSame( 'sync', $frames[0]['type'] );
		$this->assertSame( array( 'caret' ), $frames[0]['features'], 'A tab sends carets only to a daemon that lists them.' );
	}

	public function test_a_caret_goes_to_the_rooms_other_sockets_only() {
		$server = $this->daemon_with_three_people();

		$this->send( $server, 1, $this->caret( 11, $this->caret_at( 5 ) ) );

		$this->assertSame(
			array(
				array(
					'client_id' => 11,
					'room'      => $this->room(),
					'state'     => $this->caret_at( 5 ),
					'type'      => 'caret',
				),
			),
			$this->frames( 'bob' ),
			'The other person in the room gets the caret, with the sender\'s client id.'
		);
		$this->assertSame( array(), $this->frames( 'alice' ), 'The sender gets no copy and no answer.' );
		$this->assertSame( array(), $this->frames( 'carol' ), 'A socket of another room gets nothing.' );
	}

	public function test_a_caret_is_neither_stored_nor_read() {
		global $wpdb;

		$server = $this->daemon_with_three_people();
		$before = $wpdb->num_queries;

		$this->send( $server, 1, $this->caret( 11, $this->caret_at( 5 ) ) );
		$this->send( $server, 1, $this->caret( 11, null ) );

		$this->assertSame( 0, $wpdb->num_queries - $before, 'A caret message makes no database query.' );
		$this->assertCount( 2, $this->frames( 'bob' ) );

		// A person who joins afterwards gets an answer with no caret in it.
		$this->send( $server, 1, $this->caret( 11, $this->caret_at( 5 ) ) );
		$this->add_socket( $server, 'dave', 4 );
		$this->send( $server, 4, $this->join_message( 44 ) );

		$this->assertSame( array( 'sync' ), array_unique( array_column( $this->frames( 'dave' ), 'type' ) ) );
		$this->assertStringNotContainsString( 'b7', implode( '', $this->connections['dave']->sent ) );
	}

	public function test_a_null_state_takes_the_caret_away() {
		$server = $this->daemon_with_three_people();

		$this->send( $server, 1, $this->caret( 11, null ) );

		$frames = $this->frames( 'bob' );

		$this->assertCount( 1, $frames );
		$this->assertArrayHasKey( 'state', $frames[0] );
		$this->assertNull( $frames[0]['state'] );
	}

	public function test_a_caret_for_a_room_the_socket_does_not_sync_is_dropped() {
		$server = $this->daemon_with_three_people();

		// Carol syncs the other post only.
		$this->send( $server, 3, $this->caret( 33, $this->caret_at( 5 ) ) );
		$this->send( $server, 3, $this->caret( 33, $this->caret_at( 5 ), 'postType/post:999999' ) );
		$this->send(
			$server,
			3,
			array(
				'type'      => 'caret',
				'client_id' => 33,
				'state'     => $this->caret_at( 5 ),
			)
		);

		$this->assertSame( array(), $this->frames( 'alice' ) );
		$this->assertSame( array(), $this->frames( 'bob' ) );
		$this->assertSame( array(), $this->frames( 'carol' ), 'A refused caret gets no error answer: an error makes a tab leave the socket.' );
		$this->assertFalse( $this->connections['carol']->closed );
	}

	public function test_a_caret_with_another_tabs_client_id_is_dropped() {
		$server = $this->daemon_with_three_people();

		// Alice joined as 11. She cannot move the caret of 22.
		$this->send( $server, 1, $this->caret( 22, $this->caret_at( 5 ) ) );
		$this->send(
			$server,
			1,
			array(
				'type'      => 'caret',
				'room'      => $this->room(),
				'client_id' => '11',
				'state'     => $this->caret_at( 5 ),
			)
		);

		$this->assertSame( array(), $this->frames( 'bob' ) );
		$this->assertSame( array(), $this->frames( 'alice' ) );
	}

	public function test_an_oversized_or_malformed_caret_is_dropped() {
		$server = $this->daemon_with_three_people();

		$big = $this->caret_at( 5 );

		$big['start']['syncId'] = str_repeat( 'x', WP_WebSocket_Sync_Server::MAX_CARET_SIZE );

		$this->send( $server, 1, $this->caret( 11, $big ) );
		$this->send(
			$server,
			1,
			array(
				'type'      => 'caret',
				'room'      => $this->room(),
				'client_id' => 11,
				'state'     => 'here',
			)
		);
		// A number PHP cannot write as JSON again.
		$this->send(
			$server,
			1,
			str_replace( '"seq":340', '"seq":1e999', wp_json_encode( $this->caret( 11, $this->caret_at( 5 ) ) ) )
		);

		$this->assertSame( array(), $this->frames( 'bob' ) );
		$this->assertSame( array(), $this->frames( 'alice' ) );
		$this->assertFalse( $this->connections['alice']->closed );

		// A caret of the usual size still goes through afterwards.
		$this->send( $server, 1, $this->caret( 11, $this->caret_at( 5 ) ) );
		$this->assertCount( 1, $this->frames( 'bob' ) );
	}

	public function test_an_old_socket_that_closes_late_does_not_remove_a_tab_that_came_back() {
		$server     = $this->daemon_with_three_people();
		$disconnect = new ReflectionMethod( WP_WebSocket_Sync_Server::class, 'disconnect' );
		$disconnect->setAccessible( true );

		// Alice's tab opens a new socket before the old one is noticed gone.
		$this->add_socket( $server, 'alice again', 4 );
		$this->join( $server, 4, 11 );
		$disconnect->invoke( $server, 1 );

		$this->assertSame( array(), $this->frames( 'bob' ), 'Nobody is told that Alice left.' );

		// When the new socket closes, she is gone.
		$disconnect->invoke( $server, 4 );

		$frames = $this->frames( 'bob' );

		$this->assertNotEmpty( $frames );

		$awareness = end( $frames )['rooms'][0]['awareness'];

		$this->assertArrayNotHasKey( 11, $awareness );
		$this->assertArrayHasKey( 22, $awareness );
	}

	public function test_carets_over_the_rate_limit_are_dropped_and_the_socket_stays_open() {
		$server = $this->daemon_with_three_people();
		$limit  = WP_WebSocket_Sync_Server::CARET_RATE_LIMIT;

		for ( $i = 0; $i < $limit + 10; $i++ ) {
			$this->send( $server, 1, $this->caret( 11, $this->caret_at( $i ) ) );
		}

		$this->assertCount( $limit, $this->frames( 'bob' ), 'Only the limit is passed on within the window.' );
		$this->assertSame( array(), $this->frames( 'alice' ), 'No error answer.' );
		$this->assertFalse( $this->connections['alice']->closed, 'The socket stays open.' );

		// Bob's own carets have their own count.
		$this->send( $server, 2, $this->caret( 22, $this->caret_at( 1 ) ) );
		$this->assertCount( 1, $this->frames( 'alice' ) );
	}

	public function test_a_closed_socket_gets_no_caret() {
		$server = $this->daemon_with_three_people();

		$this->connections['bob']->closed = true;
		$this->send( $server, 1, $this->caret( 11, $this->caret_at( 5 ) ) );

		$this->assertSame( array(), $this->frames( 'bob' ) );
	}

	public function test_the_metrics_count_what_happened_to_each_caret() {
		$server = $this->daemon_with_three_people();

		$this->send( $server, 1, $this->caret( 11, $this->caret_at( 5 ) ) );
		$this->send( $server, 1, $this->caret( 22, $this->caret_at( 5 ) ) );

		$metrics = $server->render_metrics();

		$this->assertStringContainsString( 'wp_rtc_carets_total{server="wp-wss",result="relayed"} 1', $metrics );
		$this->assertStringContainsString( 'wp_rtc_carets_total{server="wp-wss",result="refused"} 1', $metrics );
	}
}
