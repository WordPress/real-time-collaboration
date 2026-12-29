<?php
/**
 * Authorship size benchmark: how large the record of who wrote what gets
 * on a long post, and what it costs to work out.
 *
 * The record keeps one run per stretch of text by one person, so its size
 * depends on how people take turns, not on how long the post is. This
 * file writes the same amount of text three ways and compares:
 *
 * - paragraphs: each person writes whole paragraphs.
 * - words: the people take turns word by word.
 * - letters: the people take turns letter by letter. This is the worst
 *   case: one run per letter.
 *
 *   wp eval-file tests/benchmarks/authorship-size.php chars=20000 people=2
 *
 * Use `npm run bench -- --suite=authorship-size`, which runs this file in
 * the tests environment and prints a table.
 *
 * Nothing is stored. The edits are applied in memory, the way the engine
 * replays stored edits (`WP_Intent_Log_Authorship::replay()`).
 *
 * @package gutenberg
 */

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, "Run this through: wp eval-file authorship-size.php <options>\n" );
	exit( 1 );
}

/**
 * Parses `key=value` tokens into an options map.
 *
 * @param array $tokens Argument tokens.
 * @return array Options map.
 */
function wp_rtc_bench_authorship_args( array $tokens ): array {
	$options = array();
	foreach ( $tokens as $token ) {
		if ( preg_match( '/^-{0,2}([a-z0-9-]+)=(.*)$/', (string) $token, $matches ) ) {
			$options[ $matches[1] ] = $matches[2];
		}
	}

	return $options;
}

/**
 * Counts the runs of a record.
 *
 * @param array $record A working record.
 * @return int How many runs its texts have.
 */
function wp_rtc_bench_authorship_runs( array $record ): int {
	$runs = 0;
	foreach ( $record['blocks'] as $block ) {
		foreach ( $block['fields'] as $field ) {
			$runs += count( $field );
		}
	}

	return $runs;
}

/**
 * Writes the text one way and measures the record.
 *
 * @param string $pattern    How the people take turns.
 * @param int    $chars      How many units of text to write in all.
 * @param int    $people     How many people write.
 * @param int    $paragraph  How many units one paragraph holds.
 * @return array The measurements.
 */
function wp_rtc_bench_authorship_measure( string $pattern, int $chars, int $people, int $paragraph ): array {
	$chunks = array(
		'paragraphs' => $paragraph,
		'words'      => 6,
		'letters'    => 1,
	);
	$chunk  = $chunks[ $pattern ];
	$blocks = (int) ceil( $chars / $paragraph );

	$specs = array();
	for ( $index = 0; $index < $blocks; $index++ ) {
		$specs[] = array(
			'syncId'    => 'bench-' . $index,
			'blockType' => 'core/paragraph',
			'text'      => '',
		);
	}
	$doc    = WP_Intent_Log_Document::create_document( $specs, array() );
	$record = WP_Intent_Log_Authorship::from_document( $doc );

	// Every edit adds one chunk at the end of a paragraph. The people
	// take turns, one chunk each.
	$log     = array();
	$turn    = 0;
	$written = 0;
	for ( $index = 0; $index < $blocks; $index++ ) {
		$length = 0;
		while ( $length < $paragraph && $written < $chars ) {
			$size     = min( $chunk, $paragraph - $length, $chars - $written );
			$log[]    = array(
				'intentId'    => 'bench-' . count( $log ),
				'authorTabId' => 'u' . ( 1 + ( $turn % $people ) ) . 'c1',
				'baseSeq'     => count( $log ),
				'txnId'       => null,
				'type'        => 'edit_text',
				'payload'     => array(
					'syncId' => 'bench-' . $index,
					'field'  => 'content',
					'ops'    => WP_Intent_Log_Text_Ops::change_ops( $length, 0, str_repeat( 'x', $size ) ),
				),
			);
			$length  += $size;
			$written += $size;
			++$turn;
		}
	}

	$started = hrtime( true );
	$result  = WP_Intent_Log_Authorship::replay( $record, $doc, $log );
	$elapsed = ( hrtime( true ) - $started ) / 1e6;

	$problems = WP_Intent_Log_Authorship::problems( $result['record'], $result['doc'] );
	if ( array() !== $problems ) {
		fwrite( STDERR, 'The record lost track: ' . reset( $problems ) . "\n" );
		exit( 1 );
	}

	$head = array(
		'seq'   => count( $log ),
		'exact' => true,
	);
	// The first revision lists all of the text as added. A later one that
	// changes nothing has no `new` marks.
	// Both are measured in the short form that is stored.
	$first = WP_Intent_Log_Authorship::pack( WP_Intent_Log_Authorship::to_revision_record( $result['record'], $head ) );
	$later = WP_Intent_Log_Authorship::pack( WP_Intent_Log_Authorship::to_revision_record( WP_Intent_Log_Authorship::clean( $result['record'] ), $head ) );

	return array(
		'pattern'              => $pattern,
		'text_units'           => $written,
		'edits'                => count( $log ),
		'runs'                 => wp_rtc_bench_authorship_runs( $result['record'] ),
		'first_revision_bytes' => strlen( wp_json_encode( $first ) ),
		'later_revision_bytes' => strlen( wp_json_encode( $later ) ),
		'bytes_per_text_unit'  => round( strlen( wp_json_encode( $first ) ) / max( 1, $written ), 2 ),
		'replay_ms'            => round( $elapsed, 1 ),
		'replay_ms_per_edit'   => round( $elapsed / max( 1, count( $log ) ), 4 ),
	);
}

$wp_rtc_bench_options   = wp_rtc_bench_authorship_args(
	isset( $args ) && is_array( $args ) ? $args : ( $argv ?? array() )
);
$wp_rtc_bench_chars     = max( 1, (int) ( $wp_rtc_bench_options['chars'] ?? 20000 ) );
$wp_rtc_bench_people    = max( 1, (int) ( $wp_rtc_bench_options['people'] ?? 2 ) );
$wp_rtc_bench_paragraph = max( 1, (int) ( $wp_rtc_bench_options['paragraph'] ?? 500 ) );

$wp_rtc_bench_results = array();
foreach ( array( 'paragraphs', 'words', 'letters' ) as $wp_rtc_bench_pattern ) {
	$wp_rtc_bench_results[] = wp_rtc_bench_authorship_measure(
		$wp_rtc_bench_pattern,
		$wp_rtc_bench_chars,
		$wp_rtc_bench_people,
		$wp_rtc_bench_paragraph
	);
}

echo wp_json_encode(
	array(
		'scope'   => "Authorship record size: {$wp_rtc_bench_chars} units of text in paragraphs of {$wp_rtc_bench_paragraph}, written by {$wp_rtc_bench_people} people. In memory, no storage.",
		'results' => $wp_rtc_bench_results,
	)
) . "\n";
