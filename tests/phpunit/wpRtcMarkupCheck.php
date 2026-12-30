<?php
/**
 * Tests for WP_RTC_Markup_Check, called directly.
 *
 * - Markup that is not written plainly needs the capability, and the
 *   filter is never asked about it.
 * - Plain markup that the filter only rewrites needs none.
 * - A piece that other content follows must not end with a `<`.
 * - Each half of a wrapper must be whole markup alone.
 * - Some wrappers change how a browser reads their content.
 * - A fragment with very many `&` is compared as it is written.
 *
 * What the check answers for each kind of edit is tested through the
 * engine, in wpIntentLogEngine.php.
 *
 * @package Gutenberg
 */

/**
 * @group collaboration
 */
class Tests_Collaboration_WpRtcMarkupCheck extends WP_UnitTestCase {

	/**
	 * How many times the filter was asked during a test.
	 *
	 * @var int
	 */
	private $filter_runs = 0;

	public function set_up() {
		parent::set_up();
		$this->filter_runs = 0;
		add_filter( 'pre_kses', array( $this, 'count_filter_run' ) );
	}

	/**
	 * Counts one run of the filter.
	 *
	 * @param string $content What the filter was asked about.
	 * @return string The same content.
	 */
	public function count_filter_run( $content ) {
		++$this->filter_runs;

		return $content;
	}

	/**
	 * Markup that a browser and this plugin's text codec could split
	 * into different tags or attributes.
	 *
	 * @return array[] Fragments.
	 */
	public static function data_markup_that_is_not_plain(): array {
		return array(
			'an attribute named twice'                  => array( '<a href="/safe" href="/other">x</a>' ),
			'an attribute named twice in another case'  => array( '<a href="/safe" HREF="/other">x</a>' ),
			'a quote in a value without quotes'         => array( '<img alt=5"nails src=a.jpg>' ),
			'a space only the codec reads'              => array( "<a href=/a\vhref=/b>x</a>" ),
			'no space before an attribute'              => array( '<a href="/a"title="b">x</a>' ),
			'a closing tag with an attribute'           => array( '<p>x</p class="x">' ),
			'a comment that holds a less-than sign'     => array( '<!-- <b>x</b> -->' ),
			'a comment that ends early'                 => array( '<!--> x -->' ),
			'a comment with no end'                     => array( '<!-- x' ),
			'a closing tag inside a quoted value'       => array( '<img alt="</textarea><img src=a.jpg>" src="a.jpg">' ),
			'a textarea with no end'                    => array( '<textarea>x' ),
			'a textarea that holds a less-than sign'    => array( '<textarea>1 < 2</textarea>' ),
			'an element that nothing ends'              => array( '<plaintext>x</plaintext>' ),
			'a null byte'                               => array( "<\0b>x</b>" ),
			'a tag with no end'                         => array( '<a href="/a"' ),
			'a value with no end'                       => array( '<div title="' ),
			'a closing tag with no end'                 => array( 'x</' ),
			'a closing tag with no name'                => array( '</ x>' ),
			'a declaration'                             => array( '<!x>' ),
			'a processing instruction'                  => array( '<?x ?>' ),
			'a slash between a tag name and attributes' => array( '<a/href="/a">x</a>' ),
		);
	}

	/**
	 * @dataProvider data_markup_that_is_not_plain
	 *
	 * @param string $html The fragment.
	 */
	public function test_markup_that_is_not_plain_is_held_and_the_filter_is_not_asked( string $html ) {
		$this->assertTrue( WP_RTC_Markup_Check::fragment_requires_unfiltered_html( $html ), 'Alone.' );
		$this->assertTrue( WP_RTC_Markup_Check::joined_fragment_requires_unfiltered_html( $html ), 'Next to other content.' );
		$this->assertTrue( WP_RTC_Markup_Check::wrapper_requires_unfiltered_html( $html, '' ), 'As the opening half of a wrapper.' );
		$this->assertTrue( WP_RTC_Markup_Check::wrapper_requires_unfiltered_html( '', $html ), 'As the closing half of a wrapper.' );
		$this->assertSame( 0, $this->filter_runs );
	}

	/**
	 * Plain markup, in the ways it can be written.
	 *
	 * @return array[] Fragments.
	 */
	public static function data_plain_markup_the_filter_only_rewrites(): array {
		return array(
			'nothing'                               => array( '' ),
			'text'                                  => array( 'Salt & pepper, 1 < 2 and 3 > 2' ),
			'the slash of a void element'           => array( '<img src="a.jpg" alt=""/>' ),
			'single quotes'                         => array( "<p class='x'>Tom & Jerry</p>" ),
			'a value without quotes'                => array( '<p class=x>x</p>' ),
			'capital letters'                       => array( '<P CLASS="x">x</P>' ),
			'spaces around the equals sign'         => array( '<p class = "x">x</p>' ),
			'a line break between attributes'       => array( "<a href=\"/a\"\n\ttitle=\"b\">x</a>" ),
			'a greater-than sign in a quoted value' => array( '<img alt="1 &gt; 0" src="a.jpg">' ),
			'a less-than sign in a quoted value'    => array( '<img alt="1 < 2" src="a.jpg">' ),
			'a last semicolon in a style'           => array( '<p style="color: red;">x</p>' ),
			'a comment'                             => array( '<!-- a note -->' ),
			'a closing br'                          => array( 'One</br>two' ),
			'a closing tag with a space'            => array( '<p>x</p >' ),
		);
	}

	/**
	 * @dataProvider data_plain_markup_the_filter_only_rewrites
	 *
	 * @param string $html The fragment.
	 */
	public function test_plain_markup_the_filter_only_rewrites_is_not_held( string $html ) {
		$this->assertFalse( WP_RTC_Markup_Check::fragment_requires_unfiltered_html( $html ), 'Alone.' );
		$this->assertFalse( WP_RTC_Markup_Check::joined_fragment_requires_unfiltered_html( $html ), 'Next to other content.' );
		$this->assertGreaterThan( 0, $this->filter_runs );
	}

	/**
	 * Plain markup with something the filter removes.
	 *
	 * @return array[] Fragments.
	 */
	public static function data_plain_markup_the_filter_changes(): array {
		return array(
			'an event attribute'             => array( '<img src="a.jpg" onerror="alert(1)">' ),
			'a script address'               => array( '<a href="javascript:alert(1)">x</a>' ),
			'a script'                       => array( '<script>alert(1)</script>' ),
			'a style declaration'            => array( '<p style="color: red; behavior: url(x.htc)">x</p>' ),
			'a space in a quoted style text' => array( '<p style="--label:\'Buy; Now\';">x</p>' ),
			/*
			 * Chromium reads the first of these two as blue and the second,
			 * which is what the filter writes, as no colour at all:
			 *
			 *     background-color:blue;background-color:{"var("}var(--y,")") ;
			 *     background-color:blue;background-color:{"var("}var(--y,")")
			 */
			'a space after a style block'    => array( '<p style="background-color:blue;background-color:{&quot;var(&quot;}var(--y,&quot;)&quot;) ;">x</p>' ),
			'a style with a closing brace'   => array( '<p style="color: red; } ;">x</p>' ),
		);
	}

	/**
	 * @dataProvider data_plain_markup_the_filter_changes
	 *
	 * @param string $html The fragment.
	 */
	public function test_plain_markup_the_filter_changes_is_held( string $html ) {
		$this->assertTrue( WP_RTC_Markup_Check::fragment_requires_unfiltered_html( $html ), 'Alone.' );
		$this->assertTrue( WP_RTC_Markup_Check::joined_fragment_requires_unfiltered_html( $html ), 'Next to other content.' );
		$this->assertGreaterThan( 0, $this->filter_runs );
	}

	/**
	 * A value that stands alone ends with a `<` while its author types
	 * `1 < 2`. Next to other content, the same piece could start a tag.
	 */
	public function test_only_a_piece_that_other_content_follows_may_not_end_with_a_less_than_sign() {
		$this->assertFalse( WP_RTC_Markup_Check::fragment_requires_unfiltered_html( '1 <' ) );
		$this->assertTrue( WP_RTC_Markup_Check::joined_fragment_requires_unfiltered_html( '1 <' ) );
		$this->assertFalse( WP_RTC_Markup_Check::joined_fragment_requires_unfiltered_html( '<p>1 < 2' ) );
	}

	/**
	 * The server writes a block's content between the two halves of its
	 * wrapper, so a half must not leave a tag or a text element open.
	 */
	public function test_each_half_of_a_wrapper_must_be_whole_markup_alone() {
		$this->assertFalse( WP_RTC_Markup_Check::wrapper_requires_unfiltered_html( '<p class="x">', '</p>' ) );
		$this->assertFalse( WP_RTC_Markup_Check::wrapper_requires_unfiltered_html( '', '' ) );

		$this->assertTrue( WP_RTC_Markup_Check::wrapper_requires_unfiltered_html( '<div title="', '"></div>' ), 'The opening half ends inside a tag.' );
		$this->assertTrue( WP_RTC_Markup_Check::wrapper_requires_unfiltered_html( '<p>1 <', '</p>' ), 'The opening half ends with a less-than sign.' );
		$this->assertTrue( WP_RTC_Markup_Check::wrapper_requires_unfiltered_html( '<textarea>', '</textarea>' ), 'The content would be read as text.' );
		$this->assertTrue( WP_RTC_Markup_Check::wrapper_requires_unfiltered_html( '<p onclick="alert(1)">', '</p>' ), 'The filter removes an attribute.' );
	}

	/**
	 * A site can let authors write an element the filter removes by
	 * default. The filter then changes nothing in this fragment. How it
	 * is written is judged all the same.
	 */
	/**
	 * The opening half of a wrapper.
	 *
	 * @return array[] Opening half, whether a browser reads the content
	 *                 after it by other rules than HTML content.
	 */
	public static function data_opening_halves(): array {
		return array(
			'no wrapper'                      => array( '', false ),
			'a paragraph'                     => array( '<p class="a">', false ),
			'a figure with an image'          => array( '<figure class="wp-block-image"><img src="a.jpg" alt=""/><figcaption>', false ),
			'a script'                        => array( '<script>', true ),
			'a script with a type'            => array( '<script type="module">', true ),
			'a style sheet'                   => array( '<style>', true ),
			'a textarea'                      => array( '<textarea rows="2">', true ),
			'an iframe'                       => array( '<iframe src="https://example.com/">', true ),
			'a script inside a paragraph'     => array( '<p><script>', true ),
			'plain text to the end'           => array( '<plaintext>', true ),
			'a math element'                  => array( '<math display="block">', true ),
			'a math element in capitals'      => array( '<MATH>', true ),
			'a math element in a figure'      => array( "<figure class='wp-block-math'><math><mrow>", true ),
			'a drawing'                       => array( '<svg viewBox="0 0 1 1">', true ),
			'a math element that has ended'   => array( '<div><math><mi>x</mi></math>', false ),
			'a math element ended by its /'   => array( '<div><math/>', false ),
			'a second math element left open' => array( '<math></math><math>', true ),
			'a half that cannot be read'      => array( '<div title="', true ),
			'a script that has ended'         => array( '<div><script>x()</script>', false ),
		);
	}

	/**
	 * @dataProvider data_opening_halves
	 *
	 * @param string $open    The opening half.
	 * @param bool   $changes Whether the content is read by other rules.
	 */
	public function test_some_wrappers_change_how_their_content_is_read( string $open, bool $changes ) {
		$this->assertSame( $changes, WP_RTC_Markup_Check::wrapper_changes_how_content_is_read( $open ) );
		$this->assertSame( 0, $this->filter_runs, 'The filter was asked.' );
	}

	public function test_a_fragment_with_very_many_references_is_compared_as_it_is_written() {
		$limit = WP_RTC_Markup_Check::MAX_DECODED_REFERENCES;

		// The filter writes `&gt;` for each `>`. At the limit the two are still read decoded.
		$this->assertFalse( WP_RTC_Markup_Check::fragment_requires_unfiltered_html( str_repeat( '>', $limit ) ), 'At the limit.' );
		$this->assertTrue( WP_RTC_Markup_Check::fragment_requires_unfiltered_html( str_repeat( '>', $limit + 1 ) ), 'Past the limit.' );

		// Past the limit, markup the filter leaves alone is not held.
		$many = str_repeat( 'a &amp; b ', $limit + 1 );
		$this->assertSame( $many, wp_kses_post( $many ) );
		$this->assertFalse( WP_RTC_Markup_Check::fragment_requires_unfiltered_html( $many ), 'Left alone.' );

		// And a tag the filter only rewrites still reads the same.
		$this->assertFalse( WP_RTC_Markup_Check::fragment_requires_unfiltered_html( '<br/>' . $many ), 'A tag rewritten.' );
		$this->assertTrue( WP_RTC_Markup_Check::fragment_requires_unfiltered_html( '<br onclick="x()"/>' . $many ), 'A tag changed.' );

		// A text the filter writes in another way is held there, though it reads the same.
		$this->assertTrue( WP_RTC_Markup_Check::fragment_requires_unfiltered_html( '1 > 0 ' . $many ), 'A text rewritten.' );

		// A quote written as a reference hides the text in quotes, so a style is not divided there.
		$this->assertTrue( WP_RTC_Markup_Check::fragment_requires_unfiltered_html( '<p style="--label:&quot;Buy; Now&quot;">x</p>' . $many ), 'A space in a quoted style text.' );
		$this->assertTrue( WP_RTC_Markup_Check::fragment_requires_unfiltered_html( '<p style="--label:&quot;Buy; Now&quot;">x</p>' ), 'The same, read decoded.' );
	}

	public function test_a_megabyte_of_greater_than_signs_costs_what_the_filter_costs() {
		$dense = str_repeat( '>', 1048576 );

		$start = microtime( true );
		wp_kses_post( $dense );
		$filter = microtime( true ) - $start;

		$start = microtime( true );
		$this->assertTrue( WP_RTC_Markup_Check::fragment_requires_unfiltered_html( $dense ) );
		$check = microtime( true ) - $start;

		// Decoding a million references took about thirty times the filter's time.
		$this->assertLessThan( 5 * $filter + 0.2, $check );
	}

	public function test_markup_the_filter_leaves_alone_is_still_judged_by_how_it_is_written() {
		$allow_style = static function ( $tags, $context ) {
			if ( 'post' === $context ) {
				$tags['style'] = array();
			}

			return $tags;
		};
		$html        = '<style></textarea><img src=x onerror=alert(1)></style>';

		add_filter( 'wp_kses_allowed_html', $allow_style, 10, 2 );
		try {
			$unchanged = wp_kses_post( $html ) === $html;
			$held      = WP_RTC_Markup_Check::fragment_requires_unfiltered_html( $html );
		} finally {
			remove_filter( 'wp_kses_allowed_html', $allow_style, 10 );
		}

		if ( ! $unchanged ) {
			$this->markTestSkipped( 'The filter changed this fragment, so it tests nothing.' );
		}
		$this->assertTrue( $held );
	}
}
