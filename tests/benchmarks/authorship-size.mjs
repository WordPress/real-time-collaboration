/**
 * Runs the authorship size benchmark in the tests environment and prints
 * a table. See tests/benchmarks/authorship-size.php for what it measures.
 *
 *   npm run bench -- --suite=authorship-size
 *   npm run bench -- --suite=authorship-size --chars=50000 --people=3 --json=out.json
 *
 * Arguments (bare key=value tokens, as bench.mjs forwards them):
 *   chars=      how many units of text to write in all (default 20000)
 *   people=     how many people take turns (default 2)
 *   paragraph=  how many units one paragraph holds (default 500)
 *   json=       also write the full report to this file
 *
 * Needs the tests wp-env running. Override the wp-env config with
 * BENCH_WPENV_CONFIG (default .wp-env.tests.json).
 */

import { spawnSync } from 'node:child_process';
import { writeFileSync } from 'node:fs';

const options = {};
for ( const token of process.argv.slice( 2 ) ) {
	const match = /^-{0,2}([a-z0-9-]+)=(.*)$/.exec( token );
	if ( match ) {
		options[ match[ 1 ] ] = match[ 2 ];
	}
}

const ENV_CONFIG = process.env.BENCH_WPENV_CONFIG ?? '.wp-env.tests.json';
const ENV_CWD = 'real-time-collaboration';

function wp( wpArgs ) {
	return spawnSync(
		'npx',
		[
			'@wordpress/env',
			'--config',
			ENV_CONFIG,
			'run',
			'cli',
			`--env-cwd=${ ENV_CWD }`,
			'wp',
			...wpArgs,
		],
		{ encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }
	);
}

// PHPUnit leaves both plugins inactive, and the benchmark needs them.
wp( [ 'plugin', 'activate', 'presence-api', 'real-time-collaboration' ] );

const forwarded = [];
for ( const key of [ 'chars', 'people', 'paragraph' ] ) {
	if ( options[ key ] !== undefined ) {
		forwarded.push( `${ key }=${ options[ key ] }` );
	}
}

const run = wp( [
	'eval-file',
	'tests/benchmarks/authorship-size.php',
	...forwarded,
] );
const line = ( run.stdout || '' )
	.split( '\n' )
	.find( ( candidate ) => candidate.startsWith( '{"scope"' ) );
if ( 0 !== run.status || ! line ) {
	console.error( run.stdout );
	console.error( run.stderr );
	console.error( 'authorship-size: the benchmark did not finish.' );
	process.exit( 1 );
}

const report = JSON.parse( line );
console.log( report.scope );
console.log( '' );
console.log(
	'| who takes turns by | text units | edits | runs | first revision bytes | later revision bytes | bytes per text unit | replay ms | replay ms per edit |'
);
console.log( '|---|---|---|---|---|---|---|---|---|' );
for ( const row of report.results ) {
	console.log(
		`| ${ row.pattern } | ${ row.text_units } | ${ row.edits } | ${ row.runs } | ${ row.first_revision_bytes } | ${ row.later_revision_bytes } | ${ row.bytes_per_text_unit } | ${ row.replay_ms } | ${ row.replay_ms_per_edit } |`
	);
}

if ( options.json ) {
	writeFileSync( options.json, JSON.stringify( report, null, 2 ) + '\n' );
	console.log( `\nfull report: ${ options.json }` );
}
