<?php
/**
 * Tests for the Settings → Collaboration screen's model: the "Transport"
 * list that stands for a (transport, advisory channel) pair and stores
 * nothing itself, the WebSocket server URLs, and the polling interval's
 * default.
 *
 * @package WPRealTimeCollaboration
 *
 * @group collaboration
 */
class Tests_Collaboration_WpRtcSettings extends WP_UnitTestCase {
	public function tear_down() {
		foreach (
			array(
				WP_RTC_Settings::TRANSPORT_OPTION,
				WP_RTC_Settings::ADVISORY_OPTION,
				WP_RTC_Settings::DELIVERY_FIELD,
				WP_RTC_Settings::WEBSOCKET_URL_OPTION,
				WP_RTC_Settings::POLLING_INTERVAL_OPTION,
				WP_RTC_Settings::AWARENESS_INTERVAL_OPTION,
			) as $option
		) {
			delete_option( $option );
		}
		parent::tear_down();
	}

	public function test_the_transport_list_reads_the_stored_pair() {
		$cases = array(
			array( 'http-polling', '', WP_RTC_Settings::DELIVERY_POLLING ),
			array( 'http-polling', 'webrtc-advisory', WP_RTC_Settings::DELIVERY_POLLING_WEBRTC ),
			array( 'http-polling', 'websocket-advisory', WP_RTC_Settings::DELIVERY_POLLING ),
			// A preferred transport maps to its entry whatever fallback
			// channel is stored.
			array( 'websocket', '', WP_RTC_Settings::DELIVERY_WEBSOCKET ),
			// A transport the site does not offer reads as polling, with
			// the stored channel.
			array( 'no-such-transport', 'websocket-advisory', WP_RTC_Settings::DELIVERY_POLLING ),
		);
		foreach ( $cases as list( $transport, $advisory, $expected ) ) {
			update_option( WP_RTC_Settings::TRANSPORT_OPTION, $transport );
			update_option( WP_RTC_Settings::ADVISORY_OPTION, $advisory );
			$this->assertSame( $expected, WP_RTC_Settings::delivery(), "$transport + $advisory" );
		}

		// Nothing stored: the list shows what the site really uses. The
		// plugin's own default is WebSocket with polling as its backup,
		// and the tests site sets polling with a constant.
		delete_option( WP_RTC_Settings::TRANSPORT_OPTION );
		delete_option( WP_RTC_Settings::ADVISORY_OPTION );
		$this->assertSame( 'http-polling', WP_COLLABORATION_TRANSPORT );
		$this->assertSame( 'http-polling', wp_rtc_get_default_transport_slug() );
		$this->assertSame( WP_RTC_Settings::DELIVERY_POLLING_WEBRTC, WP_RTC_Settings::delivery() );
	}

	public function test_saving_the_transport_list_writes_the_pair_and_stores_nothing_itself() {
		$settings = new WP_RTC_Settings();

		$this->assertSame( 'polling-webrtc', $settings->sanitize_delivery( 'polling-webrtc' ) );
		$this->assertSame( 'http-polling', get_option( WP_RTC_Settings::TRANSPORT_OPTION ) );
		$this->assertSame( 'webrtc-advisory', get_option( WP_RTC_Settings::ADVISORY_OPTION ) );

		// WebSocket keeps WebRTC as the fallback channel.
		$settings->sanitize_delivery( 'websocket' );
		$this->assertSame( 'websocket', get_option( WP_RTC_Settings::TRANSPORT_OPTION ) );
		$this->assertSame( 'webrtc-advisory', get_option( WP_RTC_Settings::ADVISORY_OPTION ) );

		$settings->sanitize_delivery( 'polling' );
		$this->assertSame( 'http-polling', get_option( WP_RTC_Settings::TRANSPORT_OPTION ) );
		$this->assertSame( '', get_option( WP_RTC_Settings::ADVISORY_OPTION ) );

		// An unknown value falls back to the default pair.
		$this->assertSame( 'websocket', $settings->sanitize_delivery( 'carrier-pigeon' ) );
		$this->assertSame( 'websocket', get_option( WP_RTC_Settings::TRANSPORT_OPTION ) );
		$this->assertSame( 'webrtc-advisory', get_option( WP_RTC_Settings::ADVISORY_OPTION ) );

		// The field's own name is never stored: the plugin short-circuits
		// its update (the sanitize callback has already written the pair).
		$this->assertNotFalse( has_filter( 'pre_update_option_' . WP_RTC_Settings::DELIVERY_FIELD ) );
		update_option( WP_RTC_Settings::DELIVERY_FIELD, 'websocket' );
		$this->assertFalse( get_option( WP_RTC_Settings::DELIVERY_FIELD ) );
		$this->assertSame( 'websocket', get_option( WP_RTC_Settings::TRANSPORT_OPTION ) );

		// The two options stay scriptable on their own (WP-CLI, the e2e
		// specs): writing one never touches the other.
		update_option( WP_RTC_Settings::ADVISORY_OPTION, 'websocket-advisory' );
		$this->assertSame( 'websocket', get_option( WP_RTC_Settings::TRANSPORT_OPTION ) );
	}

	/**
	 * A stored transport the site does not offer, such as one a removed
	 * plugin registered, becomes polling.
	 */
	public function test_a_stored_transport_that_is_not_offered_becomes_polling() {
		$settings = new WP_RTC_Settings();
		update_option( WP_RTC_Settings::TRANSPORT_OPTION, 'no-such-transport' );
		$this->assertSame( 'http-polling', wp_rtc_get_transport_registry()->get_active_slug() );
		$this->assertSame( 'http-polling', $settings->sanitize_transport( 'no-such-transport' ) );
	}

	/**
	 * A transport that another plugin registers gets an entry in the
	 * "Transport" list, which the transport names itself. The screen
	 * shows it as the choice, a save keeps it, and the site uses it.
	 * Without the entry, the screen showed such a transport as polling,
	 * and a save stored polling over it.
	 */
	public function test_a_transport_from_another_plugin_is_listed_and_survives_a_save() {
		$outside  = new class() implements WP_RTC_Transport {
			public function get_slug(): string {
				return 'outside';
			}
			public function get_protocol_version(): int {
				return 1;
			}
			public function register_routes(): void {}
			public function get_label(): string {
				return 'Outside transport';
			}
			public function get_description(): string {
				return 'Updates travel outside.';
			}
			public function get_client_config(): array {
				return array();
			}
		};
		$register = static function ( $transports ) use ( $outside ) {
			$transports[] = $outside;
			return $transports;
		};
		add_filter( 'wp_rtc_transports', $register );

		$entry   = WP_RTC_Settings::DELIVERY_OUTSIDE_PREFIX . 'outside';
		$choices = WP_RTC_Settings::delivery_choices();
		$this->assertSame( array( 'polling', 'polling-webrtc', 'websocket', $entry ), array_keys( $choices ) );
		$this->assertSame( 'outside', $choices[ $entry ]['transport'] );
		$this->assertSame( 'Outside transport', $choices[ $entry ]['label'] );
		$this->assertSame( 'Updates travel outside.', $choices[ $entry ]['description'] );

		// The plugin's own transports name their entries the same way.
		$registry = wp_rtc_get_transport_registry();
		$this->assertSame( $registry->get_transport( 'http-polling' )->get_label(), $choices['polling']['label'] );
		$this->assertSame( $registry->get_transport( 'websocket' )->get_description(), $choices['websocket']['description'] );

		// The other plugin selects its transport, and the screen shows it.
		update_option( WP_RTC_Settings::TRANSPORT_OPTION, 'outside' );
		$this->assertSame( 'outside', get_option( WP_RTC_Settings::TRANSPORT_OPTION ) );
		$this->assertSame( $entry, WP_RTC_Settings::delivery() );

		$settings = new WP_RTC_Settings();
		ob_start();
		$settings->render_delivery_field();
		$html = ob_get_clean();
		$this->assertMatchesRegularExpression( '/value="transport:outside"\s+checked=/', $html );
		$this->assertStringContainsString( 'Outside transport', $html );
		$this->assertStringContainsString( 'Updates travel outside.', $html );

		// A save posts the checked entry, and the transport stays.
		$this->assertSame( $entry, $settings->sanitize_delivery( WP_RTC_Settings::delivery() ) );
		$this->assertSame( 'outside', get_option( WP_RTC_Settings::TRANSPORT_OPTION ) );
		$this->assertSame( 'outside', wp_rtc_get_transport_registry()->get_active_slug() );

		// The other plugin is gone. The site uses polling, and the screen
		// shows a polling entry.
		remove_filter( 'wp_rtc_transports', $register );
		$this->assertSame( array( 'polling', 'polling-webrtc', 'websocket' ), array_keys( WP_RTC_Settings::delivery_choices() ) );
		$this->assertSame( 'http-polling', wp_rtc_get_transport_registry()->get_active_slug() );
		$this->assertSame( WP_RTC_Settings::DELIVERY_POLLING_WEBRTC, WP_RTC_Settings::delivery() );
	}

	/**
	 * WebSocket is the default transport, and most sites run no daemon.
	 * The browser is only given a socket address when the site says where
	 * its daemon is. Without one it does not try the socket.
	 */
	public function test_the_browser_gets_a_socket_address_only_when_one_is_set() {
		$websocket = wp_rtc_get_transport_registry()->get_transport( 'websocket' );

		// The tests site defines the host constant, which counts.
		$this->assertTrue( defined( 'WP_RTC_WEBSOCKET_HOST' ) );
		$this->assertTrue( WP_WebSocket_Sync_Transport::has_socket_address() );
		$this->assertSame(
			WP_WebSocket_Sync_Transport::get_socket_url(),
			$websocket->get_client_config()['url']
		);

		update_option( WP_RTC_Settings::WEBSOCKET_URL_OPTION, 'wss://daemon.example.com' );
		$this->assertTrue( WP_WebSocket_Sync_Transport::has_socket_address() );
		$this->assertSame( 'wss://daemon.example.com', $websocket->get_client_config()['url'] );
	}

	public function test_the_polling_interval_defaults_to_five_seconds() {
		$this->assertSame( 5, WP_RTC_Settings::polling_interval() );

		// 0, the first release's "built-in cadence", now means the default.
		update_option( WP_RTC_Settings::POLLING_INTERVAL_OPTION, 0 );
		$this->assertSame( 5, WP_RTC_Settings::polling_interval() );

		update_option( WP_RTC_Settings::POLLING_INTERVAL_OPTION, 3 );
		$this->assertSame( 3, WP_RTC_Settings::polling_interval() );

		update_option( WP_RTC_Settings::POLLING_INTERVAL_OPTION, 99 );
		$this->assertSame( 25, WP_RTC_Settings::polling_interval(), 'Capped below the awareness timeout' );
	}

	public function test_the_awareness_settings_are_off_by_default_and_clamped() {
		$settings = new WP_RTC_Settings();

		$this->assertSame( 0, WP_RTC_Settings::awareness_interval() );

		$this->assertSame( 0, $settings->sanitize_awareness_interval( -3 ) );
		$this->assertSame( 5, $settings->sanitize_awareness_interval( '5' ) );
		$this->assertSame( WP_RTC_Settings::AWARENESS_INTERVAL_MAX, $settings->sanitize_awareness_interval( 9999 ) );

		update_option( WP_RTC_Settings::AWARENESS_INTERVAL_OPTION, 15 );
		$this->assertSame( 15, WP_RTC_Settings::awareness_interval() );

		// A stored value past the cap reads as the cap.
		update_option( WP_RTC_Settings::AWARENESS_INTERVAL_OPTION, 9999 );
		$this->assertSame( WP_RTC_Settings::AWARENESS_INTERVAL_MAX, WP_RTC_Settings::awareness_interval() );
	}

	public function test_only_current_settings_are_registered_and_rendered() {
		$settings = new WP_RTC_Settings();
		$settings->register_options();
		$registered = get_registered_settings();
		$this->assertTrue( $registered[ WP_RTC_Settings::AWARENESS_INTERVAL_OPTION ]['show_in_rest'] );
		$this->assertArrayNotHasKey( 'wp_rtc_engine', $registered );
		$this->assertArrayNotHasKey( 'wp_rtc_awareness_channel', $registered );
		$this->assertArrayNotHasKey( 'wp_rtc_unsaved_policy', $registered );
		$this->assertSame( array( 'polling', 'polling-webrtc', 'websocket' ), array_keys( WP_RTC_Settings::delivery_choices() ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$settings->register_settings();
		ob_start();
		$settings->render_page();
		$html = ob_get_clean();
		foreach ( array( 'Sync engine', 'Polling with a WebSocket advisory channel', 'Awareness channel', 'Discard' ) as $removed ) {
			$this->assertStringNotContainsString( $removed, $html );
		}
	}
}
