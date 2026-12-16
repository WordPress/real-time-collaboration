/**
 * Launches the plugin's REAL daemon-served transport lane for the e2e
 * suite: selects the websocket transport on the TESTS site and runs the
 * `wp collaboration sync-server` PHP daemon in the tests env's cli
 * container with its port published (the daemon must bind 0.0.0.0 —
 * a loopback-bound or unpublished daemon is silently unreachable from the
 * browser).
 *
 * The port is RTC_E2E_WS_PORT, or the first free one from 8787. The site's
 * WebSocket address setting tells the browser which.
 *
 * Meant to run as a Playwright webServer command: Playwright waits on the
 * daemon's own `/health` endpoint and terminates this process at teardown,
 * at which point the site's previous settings are restored and the
 * container removed. Mirrors the fuzzer's
 * daemon machinery (tests/fuzzer/run.mjs) and the `npm run rtc:ws` dev
 * flow.
 */

/**
 * External dependencies
 */
import { spawn, spawnSync } from 'node:child_process';
import { readFileSync, rmSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';

/**
 * Internal dependencies
 */
import {
	findSocketPort,
	nameForCheckout,
	wpEnvWorkDirectory,
} from './tests-env.mjs';

const CONTAINER = nameForCheckout( 'rtc-e2e-ws-daemon' );
const TRANSPORT_OPTION = 'wp_rtc_transport';
const URL_OPTION = 'wp_rtc_websocket_url';
// The daemon-served transport this lane runs.
const TRANSPORT = 'websocket';
// The site's settings from before the suite, persisted OUTSIDE this process:
// Playwright may SIGKILL webServer process groups at teardown, so the
// in-process restore below can never be the only path back. The suite's
// globalTeardown re-runs this script with --restore-only against this
// file (per-checkout name — parallel worktrees must not collide).
const STATE_FILE = path.join(
	os.tmpdir(),
	`${ nameForCheckout( 'rtc-e2e-ws-settings' ) }.json`
);

const workDirectory = wpEnvWorkDirectory();
if ( ! workDirectory ) {
	// eslint-disable-next-line no-console
	console.error(
		'[rtc-real-ws-daemon] tests wp-env not found — run `npm run env:tests start` first.'
	);
	process.exit( 1 );
}
const COMPOSE_FILE = path.join( workDirectory, 'docker-compose.yml' );

function wpCli( wpArgs, { allowFailure = false } = {} ) {
	const result = spawnSync(
		'docker',
		[
			'compose',
			'-f',
			COMPOSE_FILE,
			'run',
			'--rm',
			'-T',
			'cli',
			'wp',
			...wpArgs,
		],
		{ encoding: 'utf8' }
	);
	if ( result.status !== 0 && ! allowFailure ) {
		throw new Error(
			`wp ${ wpArgs.join( ' ' ) } failed: ${ result.stderr }`
		);
	}
	return result;
}

function removeContainer() {
	spawnSync( 'docker', [ 'rm', '-f', CONTAINER ], { stdio: 'ignore' } );
}

/**
 * An option of the tests site.
 *
 * @param {string} name The option.
 * @return {string|null} Its value, or null when it is not set.
 */
function readOption( name ) {
	const result = wpCli( [ 'option', 'get', name ], { allowFailure: true } );

	if ( 0 !== result.status ) {
		return null;
	}

	return result.stdout.trim() || null;
}

/**
 * Restores the settings recorded in STATE_FILE and removes the daemon
 * container. Idempotent; a missing state file means a completed (or
 * never-started) run — nothing to do.
 */
function restoreFromStateFile() {
	let previous = null;
	try {
		previous = JSON.parse( readFileSync( STATE_FILE, 'utf8' ) );
	} catch {
		return;
	}

	for ( const [ name, value ] of Object.entries( previous ) ) {
		if ( null === value ) {
			wpCli( [ 'option', 'delete', name ], { allowFailure: true } );
		} else {
			wpCli( [ 'option', 'update', name, value ], {
				allowFailure: true,
			} );
		}
	}

	removeContainer();
	rmSync( STATE_FILE, { force: true } );
	// eslint-disable-next-line no-console
	console.log(
		'[rtc-real-ws-daemon] settings restored from state file; daemon removed.'
	);
}

if ( process.argv.includes( '--restore-only' ) ) {
	restoreFromStateFile();
	process.exit( 0 );
}

// A killed run can leave its settings and its container behind.
restoreFromStateFile();
removeContainer();

const port =
	Number.parseInt( process.env.RTC_E2E_WS_PORT || '', 10 ) ||
	( await findSocketPort() );
const socketUrl = `ws://localhost:${ port }`;

// Remember the settings (null = option unset), then select the transport
// and say where the daemon is.
writeFileSync(
	STATE_FILE,
	JSON.stringify( {
		[ TRANSPORT_OPTION ]: readOption( TRANSPORT_OPTION ),
		[ URL_OPTION ]: readOption( URL_OPTION ),
	} )
);
wpCli( [ 'option', 'update', TRANSPORT_OPTION, TRANSPORT ] );
wpCli( [ 'option', 'update', URL_OPTION, socketUrl ] );
// eslint-disable-next-line no-console
console.log(
	`[rtc-real-ws-daemon] transport → ${ TRANSPORT } at ${ socketUrl }`
);

/*
 * Turn real-time collaboration on before starting the daemon. Playwright
 * starts webServers BEFORE global setup, so the suite's own
 * setCollaboration has not run yet — and `wp collaboration sync-server`
 * refuses to start when collaboration is off. The switch is the plugin's
 * own setting. Global setup switches it on again, harmlessly.
 */
wpCli( [ 'option', 'update', 'wp_rtc_enabled', '1' ] );
// eslint-disable-next-line no-console
console.log( '[rtc-real-ws-daemon] collaboration switched on' );

const daemon = spawn(
	'docker',
	[
		'compose',
		'-f',
		COMPOSE_FILE,
		'run',
		'--rm',
		'--name',
		CONTAINER,
		'-p',
		`${ port }:${ port }`,
		'cli',
		'wp',
		'collaboration',
		'sync-server',
		'--host=0.0.0.0',
		`--port=${ port }`,
	],
	{ stdio: [ 'ignore', 'inherit', 'inherit' ] }
);

daemon.on( 'exit', ( code ) => {
	restoreFromStateFile();
	process.exit( code ?? 0 );
} );
for ( const signal of [ 'SIGINT', 'SIGTERM', 'SIGHUP' ] ) {
	process.on( signal, () => {
		restoreFromStateFile();
		daemon.kill( 'SIGTERM' );
		// docker compose run needs a moment; the container rm in
		// restoreFromStateFile() is the backstop.
		setTimeout( () => process.exit( 0 ), 2000 );
	} );
}
process.on( 'exit', restoreFromStateFile );
