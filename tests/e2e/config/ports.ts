/**
 * Picks the ports of a test run, before a config reads them.
 *
 * The site is this checkout's own tests site, wherever it runs. The sync
 * daemon gets a free port, so the dev site's daemon can keep running.
 * Both can be set by hand: `WP_BASE_URL` and `RTC_E2E_WS_PORT`.
 *
 * Playwright's workers load the config again. They inherit the variables,
 * so the ports are picked once.
 *
 * External dependencies
 */
import { spawnSync } from 'node:child_process';
import path from 'node:path';

interface Ports {
	site: number;
	socket: number;
}

// Playwright transpiles this file as CommonJS (no import.meta).
const SCRIPT = path.resolve( __dirname, '../bin/tests-env.mjs' );

/** Runs the script that looks for the ports. */
function findPorts(): Ports {
	const { status, stdout, stderr } = spawnSync(
		process.execPath,
		[ SCRIPT ],
		{ encoding: 'utf8' }
	);

	if ( 0 !== status ) {
		throw new Error( `Could not pick the ports of the run: ${ stderr }` );
	}

	return JSON.parse( stdout );
}

if ( ! process.env.WP_BASE_URL || ! process.env.RTC_E2E_WS_PORT ) {
	const { site, socket } = findPorts();

	process.env.WP_BASE_URL ||= `http://localhost:${ site }`;
	process.env.RTC_E2E_WS_PORT ||= String( socket );
}
