/**
 * Playwright config for the WebSocket-transport collaboration e2e.
 *
 * Extends the default plugin config (`./playwright.config.ts`) and runs
 * only the specs under `specs/websocket-only/`, against the plugin's REAL
 * websocket transport: a second webServer selects the websocket transport
 * on the tests site and runs the `wp collaboration sync-server` PHP daemon
 * (engine seam and all) with its port published; Playwright waits on the
 * daemon's own /health endpoint and the launcher restores the site's
 * settings at teardown. The default config ignores `websocket-only/` so
 * these specs run only here.
 *
 * The port is the first free one from 8787 (config/ports.ts), so the dev
 * site's daemon can keep running.
 *
 * External dependencies
 */
import { fileURLToPath } from 'node:url';
import { defineConfig, type PlaywrightTestConfig } from '@playwright/test';

/**
 * Internal dependencies
 */
import baseConfig from './playwright.config';

type ArrayElement< T > = T extends Array< infer Item > ? Item : T;
type WebServerConfig = ArrayElement<
	Exclude< PlaywrightTestConfig[ 'webServer' ], undefined >
>;

const baseWebServer: WebServerConfig[] = [];
if ( Array.isArray( baseConfig.webServer ) ) {
	baseWebServer.push( ...baseConfig.webServer );
} else if ( baseConfig.webServer ) {
	baseWebServer.push( baseConfig.webServer );
}

// The plugin-local fixtures switch their sync waits to the websocket
// manager's observability global under this flag.
process.env.GUTENBERG_RTC_REAL_WS = '1';

const config = defineConfig( {
	...baseConfig,
	testMatch: '**/specs/websocket-only/**/*.spec.ts',
	testIgnore: [],
	// Restores the site's transport in the MAIN process: the daemon
	// launcher's own restore dies with the webServer process group when
	// Playwright SIGKILLs it (a killed run once left the site pinned to
	// a daemon-less websocket transport; every later polling suite then
	// timed out at session discovery).
	globalTeardown: fileURLToPath(
		new URL( './config/rtc-daemon-teardown.ts', 'file:' + __filename ).href
	),
	webServer: [
		...baseWebServer,
		{
			command: 'exec node ./bin/rtc-real-ws-daemon.mjs',
			reuseExistingServer: false,
			stderr: 'pipe',
			stdout: 'pipe',
			// The PHP daemon's own health endpoint.
			url: `http://localhost:${ process.env.RTC_E2E_WS_PORT }/health`,
			// Compose pull/spin-up plus the option flip can be slow.
			timeout: 90_000,
		},
	],
} );

export default config;
