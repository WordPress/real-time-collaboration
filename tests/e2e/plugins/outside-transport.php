<?php
/**
 * Plugin Name: RTC Test Plugin, Outside Transport
 * Description: Fixture for the browser tests: a transport that another plugin adds, through the hooks of Real-Time Collaboration only. It registers the transport on the server and in the browser, selects it, and names its entry on the settings screen. In the browser it hands each room to polling, so two editors still sync.
 * Version: 0.0.0-fixture
 * Author: Real-Time Collaboration e2e fixtures
 * License: GPL-2.0-or-later
 *
 * @package WPRealTimeCollaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * What a plugin does to add a transport (docs/transports.md, "A transport
 * from another plugin"):
 *
 * 1. Register a `WP_RTC_Transport` on the `wp_rtc_transports` filter.
 * 2. Select it: store its slug in the `wp_rtc_transport` option, which the
 *    settings screen does, or answer the `wp_collaboration_transport`
 *    filter, as here.
 * 3. Give the browser its connection details on the
 *    `wp_rtc_transport_client_config` filter.
 * 4. Register the browser half on the `sync.transports` filter, from a
 *    script that runs before the editor loads its first record.
 *
 * A real transport moves the updates itself. This one has no route and no
 * stream of its own: it finds the polling transport in the filtered list
 * and gives each room to it.
 */

/** The transport's slug, on the server and in the browser. */
const WP_RTC_FIXTURE_OUTSIDE_TRANSPORT = 'outside';

add_filter(
	'wp_rtc_transports',
	static function ( $transports ) {
		$transports[] = new class() implements WP_RTC_Transport {
			/**
			 * The slug the browser registers under too.
			 */
			public function get_slug(): string {
				return WP_RTC_FIXTURE_OUTSIDE_TRANSPORT;
			}

			/**
			 * The same number as the plugin's own transports, so that a
			 * browser without the script below can still use one of them.
			 */
			public function get_protocol_version(): int {
				return 1;
			}

			/**
			 * No route of its own: the rooms use the polling routes.
			 */
			public function register_routes(): void {}
		};

		return $transports;
	}
);

// After the settings screen's answer (priority 10), so this one wins.
add_filter(
	'wp_collaboration_transport',
	static function () {
		return WP_RTC_FIXTURE_OUTSIDE_TRANSPORT;
	},
	20
);

add_filter(
	'wp_rtc_transport_client_config',
	static function ( $config ) {
		$config                                     = is_array( $config ) ? $config : array();
		$config[ WP_RTC_FIXTURE_OUTSIDE_TRANSPORT ] = array( 'from' => 'the outside transport fixture' );

		return $config;
	}
);

add_filter(
	'wp_rtc_settings_transport_entry',
	static function ( $text, $slug ) {
		if ( WP_RTC_FIXTURE_OUTSIDE_TRANSPORT === $slug ) {
			$text['label'] = 'Outside transport (fixture)';
		}

		return $text;
	},
	10,
	2
);

add_action(
	'enqueue_block_editor_assets',
	static function () {
		wp_register_script( 'wp-rtc-fixture-outside-transport', false, array( 'wp-hooks' ), '0.0.0-fixture', true );
		wp_enqueue_script( 'wp-rtc-fixture-outside-transport' );
		wp_add_inline_script(
			'wp-rtc-fixture-outside-transport',
			'( function () {
				var slug  = ' . wp_json_encode( WP_RTC_FIXTURE_OUTSIDE_TRANSPORT ) . ';
				var rooms = [];

				// What the browser test reads.
				window.wpRtcFixtureOutsideTransport = { rooms: rooms };

				wp.hooks.addFilter( "sync.transports", "wp-rtc-fixture/outside-transport", function ( transports ) {
					var polling = transports.find( function ( transport ) {
						return "http-polling" === transport.slug;
					} );

					return transports.concat( [ {
						slug: slug,
						protocolVersion: 1,
						create: function () {
							var connectPolling = polling.create();

							return function ( options ) {
								rooms.push( options.objectId ? options.objectType + ":" + options.objectId : options.objectType );

								return connectPolling( options );
							};
						},
					} ] );
				} );
			} )();'
		);
	}
);
