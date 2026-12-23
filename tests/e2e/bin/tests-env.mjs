/**
 * Where this checkout's tests site is, and which ports a test run can use.
 *
 * Other programs can hold the usual ports: the dev site's sync daemon has
 * 8787, and the tests site of another checkout can have 8889. A test run
 * never stops them. It takes the next free port.
 *
 * Run as a script, it prints both ports as JSON. The Playwright configs
 * read that, because they are loaded without a chance to wait:
 *
 *     $ node tests/e2e/bin/tests-env.mjs
 *     {"site":8889,"socket":8788}
 */

/**
 * External dependencies
 */
import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

const SCRIPT = fileURLToPath( import.meta.url );
const REPO_ROOT = path.resolve( path.dirname( SCRIPT ), '../../..' );

export const TESTS_CONFIG = '.wp-env.tests.json';
const SITE_PORT = 8889;
const SOCKET_PORT = 8787;
/** How many ports after the usual one are tried. */
const PORTS_TO_TRY = 50;

/**
 * Names something after this checkout, so that the runs of two checkouts
 * do not share it.
 *
 * @param {string} name The name.
 * @return {string} The name with a short hash of the checkout's path.
 */
export function nameForCheckout( name ) {
	const hash = createHash( 'md5' ).update( REPO_ROOT ).digest( 'hex' );

	return `${ name }-${ hash.slice( 0, 8 ) }`;
}

/**
 * The tests env's wp-env work directory (legacy md5 name, descriptive
 * name, then a compose-file scan), mirroring wp-env's own naming.
 *
 * @return {string|null} The directory, or null when there is none yet.
 */
export function wpEnvWorkDirectory() {
	// Mirror wp-env's own home derivation (get-cache-directory.js): with
	// snap installed it uses PUBLIC ~/wp-env, not ~/.wp-env. GitHub's
	// Ubuntu runners ship snapd, which is how CI ended up looking in the
	// wrong place while every macOS checkout worked.
	const home =
		process.env.WP_ENV_HOME ||
		path.join( os.homedir(), existsSync( '/snap' ) ? 'wp-env' : '.wp-env' );
	const configFilePath = path.join( REPO_ROOT, TESTS_CONFIG );
	const hash = createHash( 'md5' ).update( configFilePath ).digest( 'hex' );

	const legacy = path.join( home, hash );
	if ( existsSync( legacy ) ) {
		return legacy;
	}

	// wp-env-<project-dir>[-<variant>]-<hash8>, where the variant comes from
	// the config filename (.wp-env.tests.json -> "tests").
	const descriptive = path.join(
		home,
		`wp-env-${ path.basename( REPO_ROOT ) }-tests-${ hash.slice( 0, 8 ) }`
	);
	if ( existsSync( descriptive ) ) {
		return descriptive;
	}

	const needle = `${ REPO_ROOT }:`;
	try {
		for ( const entry of readdirSync( home ) ) {
			const composeFile = path.join( home, entry, 'docker-compose.yml' );
			try {
				if ( readFileSync( composeFile, 'utf8' ).includes( needle ) ) {
					return path.join( home, entry );
				}
			} catch {
				// Not a work directory; keep scanning.
			}
		}
	} catch {
		// No wp-env home yet.
	}

	return null;
}

/**
 * The port this checkout's tests site answers on now.
 *
 * @return {number|null} The port, or null when the site is not running.
 */
export function runningSitePort() {
	const workDirectory = wpEnvWorkDirectory();

	if ( ! workDirectory ) {
		return null;
	}

	// Prints "0.0.0.0:8889".
	const { status, stdout } = spawnSync(
		'docker',
		[
			'compose',
			'-f',
			path.join( workDirectory, 'docker-compose.yml' ),
			'port',
			'wordpress',
			'80',
		],
		{ encoding: 'utf8' }
	);

	if ( 0 !== status ) {
		return null;
	}

	return Number.parseInt( stdout.trim().split( ':' ).pop(), 10 ) || null;
}

/**
 * Whether a program listens on a port at one address.
 *
 * @param {number} port The port.
 * @param {string} host The address.
 * @return {Promise<boolean>} Whether the port is taken there.
 */
function isTaken( port, host ) {
	return new Promise( ( resolve ) => {
		const server = net.createServer();

		// Any other error means this machine lacks the address (no IPv6).
		server.once( 'error', ( error ) =>
			resolve( 'EADDRINUSE' === error.code )
		);
		server.listen( { port, host, exclusive: true }, () =>
			server.close( () => resolve( false ) )
		);
	} );
}

/**
 * The first free port, starting at the usual one.
 *
 * @param {number} usual The port to prefer.
 * @return {Promise<number>} A free port.
 */
export async function findFreePort( usual ) {
	for ( let port = usual; port < usual + PORTS_TO_TRY; port++ ) {
		let taken = false;

		// A program can listen on one of these addresses only, and macOS
		// then still gives out the others.
		for ( const host of [ '0.0.0.0', '::', '127.0.0.1', '::1' ] ) {
			taken = taken || ( await isTaken( port, host ) );
		}

		if ( ! taken ) {
			return port;
		}
	}

	throw new Error(
		`No free port from ${ usual } to ${ usual + PORTS_TO_TRY - 1 }.`
	);
}

/**
 * A port for the sync daemon of a test run.
 *
 * @return {Promise<number>} A free port, 8787 when it is free.
 */
export function findSocketPort() {
	return findFreePort( SOCKET_PORT );
}

if ( process.argv[ 1 ] === SCRIPT ) {
	const site = runningSitePort() ?? ( await findFreePort( SITE_PORT ) );
	const socket = await findSocketPort();

	process.stdout.write( JSON.stringify( { site, socket } ) + '\n' );
}
