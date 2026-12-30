<?php
/**
 * WP_RTC_Markup_Check class
 *
 * @package gutenberg
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_RTC_Markup_Check' ) ) {

	/**
	 * Decides whether markup needs the `unfiltered_html` capability: the
	 * kses post filter would remove or change something in it.
	 *
	 * The filter also rewrites safe markup into the form it prefers. The
	 * block editor writes `<img/>` and the filter writes `<img>`, for
	 * example. So the answer is not "did the filter change a letter".
	 * It comes from three questions, asked in this order:
	 *
	 * 1. Shape. Is the markup written plainly? read() is this class's
	 *    own reader, and it accepts only markup that a browser and this
	 *    plugin's text codec (WP_Intent_Log_Rich_Text) split into the
	 *    same tags and attributes. Markup it cannot read needs the
	 *    capability, and the filter is not asked.
	 * 2. Context. May other content follow this markup? A piece that is
	 *    written next to other content must not end with a `<`.
	 * 3. Policy. Does the filter's answer read the same? Both writings
	 *    go through read(), and the two results must be equal.
	 *
	 *     '<img src="a.jpg?w=8&h=6" alt=""/>'      // Not needed: the filter writes
	 *                                              // '<img alt="" src="a.jpg?w=8&amp;h=6">'.
	 *     '<img src="a.jpg" onerror="x()"/>'       // Needed: the filter removes onerror.
	 *     '<a href="/safe" href="javascript:x()">' // Needed: not written plainly.
	 *
	 * The first question is asked first on purpose. A way of writing
	 * markup that read() does not know costs its author an approval. It
	 * cannot let markup through.
	 *
	 * `WP_HTML_Processor::normalize()` cannot do this work. It reads a
	 * fragment as the content of a `<body>`, where a table cell is not
	 * allowed, and drops the cell's tag with its attributes. A block's
	 * wrapper is judged outside its table, so these two would look the
	 * same:
	 *
	 *     '<td onclick="x()">cell</td>' // normalize() gives 'cell'
	 *     '<td>cell</td>'               // normalize() gives 'cell'
	 *
	 * @since n.e.x.t
	 * @access private
	 */
	class WP_RTC_Markup_Check {

		/**
		 * Elements whose content a browser reads as text and never as
		 * markup, up to their closing tag.
		 *
		 * @since n.e.x.t
		 * @var string[]
		 */
		const TEXT_ELEMENTS = array( 'iframe', 'noembed', 'noframes', 'noscript', 'script', 'style', 'textarea', 'title', 'xmp' );

		/**
		 * Elements whose content a browser reads as MathML or SVG, by
		 * other rules than HTML content.
		 *
		 * @since n.e.x.t
		 * @var string[]
		 */
		const FOREIGN_ELEMENTS = array( 'math', 'svg' );

		/**
		 * The most `&` characters a fragment can have and still be read
		 * with its character references decoded. A fragment with more is
		 * compared as it is written.
		 *
		 * Decoding is the slow part of read(): about two seconds for a
		 * million references. The filter writes one for every `<`, `>`
		 * and `&` of a text, so a megabyte of `>` would cost that much
		 * each time it is judged. With this limit it costs what the
		 * filter costs.
		 *
		 * @since n.e.x.t
		 * @var int
		 */
		const MAX_DECODED_REFERENCES = 10000;

		/**
		 * Whether a fragment that stands alone needs the capability. An
		 * attribute value and the post's title stand alone: nothing is
		 * written before or after them.
		 *
		 * Such a value can end with a `<`, as it does for a moment while
		 * its author types `1 < 2`.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $html Fragment.
		 * @return bool True when the capability is needed.
		 */
		public static function fragment_requires_unfiltered_html( string $html ): bool {
			return self::requires_unfiltered_html( $html, false );
		}

		/**
		 * Whether a piece of markup that is written next to other content
		 * needs the capability. The raw HTML inside a text field is such
		 * a piece.
		 *
		 * A piece is judged alone, so it must read the same whatever
		 * comes after it:
		 *
		 *     '1 <'          // Needed: then 'img src=x onerror=x()>' makes a tag.
		 *     '<div title="' // Needed: then '" onmouseover="x()' makes an attribute.
		 *     '<textarea>'   // Needed: then a tag is read as text.
		 *     '<p>1 < 2'     // Not needed.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $html The piece.
		 * @return bool True when the capability is needed.
		 */
		public static function joined_fragment_requires_unfiltered_html( string $html ): bool {
			return self::requires_unfiltered_html( $html, true );
		}

		/**
		 * Whether the two halves of a block's wrapper need the
		 * capability. The server writes the opening half, the block's
		 * content, and the closing half.
		 *
		 * The content is not known here, so each half must be whole
		 * markup alone. An opening half that ends inside a tag would
		 * take the content for its attributes:
		 *
		 *     '<div title="' and '"></div>' // Needed.
		 *
		 * The filter is asked about the two halves together and not
		 * about one alone. It deletes some elements that have no end, so
		 * the opening half of this wrapper alone would tell nothing:
		 *
		 *     '<math display="block">' and '</math>'
		 *
		 * @since n.e.x.t
		 *
		 * @param string $open  The opening half.
		 * @param string $close The closing half.
		 * @return bool True when the capability is needed.
		 */
		public static function wrapper_requires_unfiltered_html( string $open, string $close ): bool {
			foreach ( array( $open, $close ) as $half ) {
				$read = self::read( $half );
				if ( null === $read || $read['ends_with_less_than'] ) {
					return true;
				}
			}

			return self::requires_unfiltered_html( $open . 'x' . $close, false );
		}

		/**
		 * Whether a browser reads the content after a wrapper's opening
		 * half by other rules than HTML content: as text, as MathML or as
		 * SVG.
		 *
		 *     '<script>'               // True: the content is a script.
		 *     '<math display="block">' // True: the content is MathML.
		 *     '<div class="a">'        // False.
		 *
		 * Inside such a wrapper, content that is harmless alone can be
		 * something else. Text becomes a script. A `<br>` inside `<math>`
		 * makes the filter remove everything from the `<math>` on. So the
		 * two halves and the content cannot be judged apart, and the
		 * caller judges the markup they make together with
		 * fragment_requires_unfiltered_html().
		 *
		 * An opening half that read() cannot read gets the same answer.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $open The opening half.
		 * @return bool Whether the content must be judged with the wrapper.
		 */
		public static function wrapper_changes_how_content_is_read( string $open ): bool {
			$read = self::read( $open );

			return null === $read || $read['leaves_foreign_open'];
		}

		/**
		 * The three questions, in order.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $html   Fragment.
		 * @param bool   $joined Whether other content is written after it.
		 * @return bool True when the capability is needed.
		 */
		private static function requires_unfiltered_html( string $html, bool $joined ): bool {
			// Shape.
			$read = self::read( $html );
			if ( null === $read ) {
				return true;
			}

			// Context.
			if ( $joined && $read['ends_with_less_than'] ) {
				return true;
			}

			// Policy.
			$filtered = wp_kses_post( $html );
			if ( ! is_string( $filtered ) ) {
				// The filter gave up, on a fragment too long for it.
				return true;
			}
			if ( $filtered === $html || self::reads_as( $filtered, $read ) ) {
				return false;
			}

			/*
			 * The filter keeps a link's `download` attribute only when it
			 * is written without a value, and the text codec writes it as
			 * `download=""`. A browser reads both the same, so the filter
			 * is asked about the form without a value too.
			 */
			if ( ! $read['has_empty_value'] ) {
				return true;
			}
			$filtered = wp_kses_post( self::with_valueless_attributes( $html ) );

			return ! is_string( $filtered ) || ! self::reads_as( $filtered, $read );
		}

		/**
		 * Whether a fragment reads the same as one that was read before.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $html Fragment.
		 * @param array  $read What read() gave for the other fragment.
		 * @return bool Whether the two read the same.
		 */
		private static function reads_as( string $html, array $read ): bool {
			$other = self::read( $html );

			return null !== $other && $other['digest'] === $read['digest'];
		}

		/**
		 * An HTML fragment with every attribute that has an empty value
		 * written without a value.
		 *
		 *     '<a download="" href="f.pdf">' // '<a download href="f.pdf">'
		 *
		 * The result is only another writing to ask the filter about.
		 * What the filter answers is compared with the fragment itself.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $html Fragment.
		 * @return string The fragment, written again.
		 */
		private static function with_valueless_attributes( string $html ): string {
			$processor = new WP_HTML_Tag_Processor( $html );
			while ( $processor->next_tag() ) {
				foreach ( $processor->get_attribute_names_with_prefix( '' ) ?? array() as $name ) {
					if ( '' === $processor->get_attribute( $name ) ) {
						$processor->set_attribute( $name, true );
					}
				}
			}

			return $processor->get_updated_html();
		}

		/**
		 * Reads a fragment that is written plainly: its tags with their
		 * attributes, its text and its comments, in order. Two fragments
		 * with the same result give a browser the same content.
		 *
		 * Markup can be written in many ways that a browser accepts.
		 * This plugin's text codec reads fewer (`TAG_RE` in
		 * WP_Intent_Log_Rich_Text). Where the codec cannot read a tag it
		 * looks for the next `<`, and that one can be inside an attribute
		 * value. Its JavaScript copy also takes more characters for a
		 * space than a browser does. Plain markup is markup that a
		 * browser and both copies of the codec split into the same tags
		 * and attributes. It is made of these parts and nothing else:
		 *
		 * - Text. A `<` is text when no letter, `/`, `!` or `?` comes
		 *   after it.
		 * - An opening tag. A space, a tab or a line break comes before
		 *   each attribute, and no attribute is named twice. A value is
		 *   in double quotes, in single quotes, or it is ASCII letters,
		 *   digits and punctuation with no quote, no `<` and no `>`. A
		 *   quoted value can hold a `<`, but not one that could start a
		 *   tag or a comment.
		 * - A closing tag with nothing but its name.
		 * - A comment with no `<` in it.
		 * - An element whose content is text (TEXT_ELEMENTS), whole, from
		 *   its opening tag to its closing tag, with no `<` in between.
		 *
		 *     '<img alt="1 > 0" src=a.jpg />'  // Plain.
		 *     '<img alt="1 < 2" src="a.jpg">'  // Plain.
		 *     '<a href="/a" href="/b">'        // Not plain: a browser reads the first
		 *                                      // `href`, the codec reads the last.
		 *     '<img alt=5"nails src=a.jpg>'    // Not plain: a quote in a value without quotes.
		 *     "<a href=/a\vhref=/b>"           // Not plain: `\v` is a space to the codec only.
		 *     '</p class="x">'                 // Not plain: a closing tag with an attribute.
		 *     '<!-- <b> -->'                   // Not plain: the codec can read a tag there.
		 *     '<img alt="</textarea><img onerror=x()>" src="a">'
		 *                                      // Not plain: inside a `<textarea>`, a browser
		 *                                      // finds that closing tag in the quoted value.
		 *     "<\0img src=x onerror=x()>"      // Not plain: text to a browser, and a tag to
		 *                                      // a program that removes the null byte.
		 *
		 * How plain markup is written is left out of the result: the
		 * case of a tag or attribute name, the order of the attributes,
		 * the quotes around a value, the `/` that ends a void element
		 * (`<hr/>`), and whether a character is written as itself or as a
		 * reference (`&`, `&amp;`). In a `style` value, empty
		 * declarations and the spaces around a `;` are left out too.
		 * Everything else counts, so a removed tag, attribute or
		 * declaration gives a different result.
		 *
		 * The parts are not kept. A list of them takes many times the
		 * memory of the fragment (a new block can be a megabyte of
		 * markup), so each part goes into a running digest.
		 *
		 * A fragment with more than MAX_DECODED_REFERENCES `&` characters
		 * is read without decoding its references, and its result says
		 * so. It then equals only a fragment whose text and values are
		 * written the same, letter for letter, a `style` value too:
		 *
		 *     str_repeat( '>', 20000 )    // Read decoded. It has no `&`.
		 *     str_repeat( '&gt;', 20000 ) // Not decoded, so the two results differ.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $html Fragment.
		 * @return array|null {
		 *     What was read, or null when the fragment is not plain.
		 *
		 *     @type string $digest              A digest of the parts.
		 *     @type bool   $ends_with_less_than Whether the last character is a `<`.
		 *     @type bool   $has_empty_value     Whether an attribute is written with an empty value.
		 *     @type bool   $leaves_foreign_open Whether a `<math>` or an `<svg>` has no closing tag.
		 * }
		 */
		private static function read( string $html ): ?array {
			if ( false !== strpos( $html, "\0" ) ) {
				return null;
			}

			$space = '[ \t\n\f\r]';
			$tag   = '[a-zA-Z][a-zA-Z0-9-]*';
			$name  = '[a-zA-Z_:][-a-zA-Z0-9_:.]*';
			// Without quotes: the visible ASCII characters but `"`, `'`, `<` and `>`.
			$bare = '[\x21\x23-\x26\x28-\x3B\x3D\x3F-\x7E]+';
			// In quotes, a `<` must not be one that can start a tag or a comment.
			$less   = '<(?![a-zA-Z/!?])';
			$double = '(?>[^"<]+|' . $less . ')*';
			$single = '(?>[^\'<]+|' . $less . ')*';
			$equals = $space . '*=' . $space . '*';

			// One attribute, with its value in the second, third or fourth group.
			$attribute = '~\G' . $space . '+(' . $name . ')(?:' . $equals . '(?:"(' . $double . ')"|\'(' . $single . ')\'|(' . $bare . ')))?~';
			// A whole opening tag: its name, all its attributes, its closing `/`.
			$opening = '~\G<(' . $tag . ')((?:' . $space . '+' . $name . '(?:' . $equals . '(?:"' . $double . '"|\'' . $single . '\'|' . $bare . '))?)*)' . $space . '*(/?)>~';
			$closing = '~\G</(' . $tag . ')' . $space . '*>~';

			$digest = hash_init( 'sha256' );
			$add    = static function ( array $part ) use ( $digest ): void {
				// Each part is written with its length, so two lists never run together.
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Only for the digest. Nothing reads it back.
				hash_update( $digest, serialize( $part ) );
			};

			// Decoding costs time for each `&`. Past the limit, text and values count as they are written.
			$decodes = substr_count( $html, '&' ) <= self::MAX_DECODED_REFERENCES;
			if ( ! $decodes ) {
				$add( array( '#not-decoded' ) );
			}
			$text_of  = static function ( string $written ) use ( $decodes ): string {
				if ( ! $decodes ) {
					return $written;
				}

				return WP_HTML_Decoder::decode_text_node( $written );
			};
			$value_of = static function ( string $written ) use ( $decodes ): string {
				if ( ! $decodes ) {
					return $written;
				}

				return WP_HTML_Decoder::decode_attribute( $written );
			};

			$has_empty_value = false;
			$foreign_open    = 0;
			$text            = '';
			$at              = 0;
			$length          = strlen( $html );
			while ( $at < $length ) {
				// Text, up to the next `<`.
				$run = strcspn( $html, '<', $at );
				if ( $run > 0 ) {
					$text .= substr( $html, $at, $run );
					$at   += $run;
					continue;
				}

				// A `<` that starts nothing is text.
				$next = $html[ $at + 1 ] ?? '';
				if ( '' === $next || 1 !== preg_match( '~^[a-zA-Z/!?]$~D', $next ) ) {
					$text .= '<';
					++$at;
					continue;
				}

				if ( '' !== $text ) {
					$add( array( '#text', $text_of( $text ) ) );
					$text = '';
				}

				if ( '<!--' === substr( $html, $at, 4 ) ) {
					$end = strpos( $html, '-->', $at + 4 );
					if ( false === $end ) {
						return null;
					}
					$comment = substr( $html, $at + 4, $end - $at - 4 );
					// A browser ends a comment early at these.
					if ( '>' === substr( $comment, 0, 1 ) || '->' === substr( $comment, 0, 2 ) || false !== strpos( $comment, '--!>' ) ) {
						return null;
					}
					if ( false !== strpos( $comment, '<' ) ) {
						return null;
					}
					$add( array( '#comment', $comment ) );
					$at = $end + 3;
					continue;
				}

				if ( 1 === preg_match( $closing, $html, $closer, 0, $at ) ) {
					$closed = strtolower( $closer[1] );
					if ( 'br' === $closed ) {
						// A browser reads `</br>` as `<br>`, and the filter writes it so.
						$add( array( '#tag', 'br', false, array() ) );
					} else {
						$add( array( '#closer', $closed ) );
					}

					if ( $foreign_open > 0 && in_array( $closed, self::FOREIGN_ELEMENTS, true ) ) {
						--$foreign_open;
					}
					$at += strlen( $closer[0] );
					continue;
				}

				if ( 1 !== preg_match( $opening, $html, $opener, 0, $at ) ) {
					return null;
				}
				$at        += strlen( $opener[0] );
				$element    = strtolower( $opener[1] );
				$attributes = array();
				$read       = 0;
				$to_read    = strlen( $opener[2] );
				while ( $read < $to_read ) {
					// Each attribute starts where the one before it ended.
					if ( 1 !== preg_match( $attribute, $opener[2], $found, PREG_UNMATCHED_AS_NULL, $read ) ) {
						return null;
					}
					$read          += strlen( $found[0] );
					$attribute_name = strtolower( $found[1] );
					if ( isset( $attributes[ $attribute_name ] ) ) {
						// Named twice.
						return null;
					}

					// An attribute without a value has the empty value.
					$written = $found[2] ?? $found[3] ?? $found[4] ?? null;
					$decoded = null === $written ? '' : $value_of( $written );
					if ( null !== $written && '' === $decoded ) {
						$has_empty_value = true;
					}
					if ( 'style' === $attribute_name ) {
						// A value that is not decoded can hide a quote (`&quot;`), so it is not divided.
						if ( $decodes ) {
							$decoded = self::style_declarations( $decoded );
						} else {
							$decoded = array( 'whole' => $decoded );
						}
					}
					$attributes[ $attribute_name ] = $decoded;
				}
				ksort( $attributes );

				// Only on a void element does the closing `/` mean nothing.
				$self_closing = '/' === $opener[3] && ! WP_HTML_Processor::is_void( strtoupper( $element ) );
				$add( array( '#tag', $element, $self_closing, $attributes ) );

				// A `/` ends a `<math>` or an `<svg>`, as it ends no HTML element.
				if ( ! $self_closing && in_array( $element, self::FOREIGN_ELEMENTS, true ) ) {
					++$foreign_open;
				}

				if ( 'plaintext' === $element ) {
					// Nothing ends this element. All that follows is its text.
					return null;
				}
				if ( in_array( $element, self::TEXT_ELEMENTS, true ) ) {
					$end = strpos( $html, '<', $at );
					if ( false === $end || 1 !== preg_match( $closing, $html, $closer, 0, $end ) || strtolower( $closer[1] ) !== $element ) {
						return null;
					}
					$content = substr( $html, $at, $end - $at );
					if ( 'textarea' === $element ) {
						// A browser drops a line break at the start of this one.
						$content = preg_replace( '~^\r?\n~', '', $content );
					}
					if ( 'textarea' === $element || 'title' === $element ) {
						// In these two a browser reads references, as it does in text.
						$content = $text_of( $content );
					}
					$add( array( '#content', $content ) );
					$add( array( '#closer', $element ) );
					$at = $end + strlen( $closer[0] );
				}
			}
			if ( '' !== $text ) {
				$add( array( '#text', $text_of( $text ) ) );
			}

			return array(
				'digest'              => hash_final( $digest ),
				'ends_with_less_than' => '<' === substr( $html, -1 ),
				'has_empty_value'     => $has_empty_value,
				'leaves_foreign_open' => $foreign_open > 0,
			);
		}

		/**
		 * The declarations of a `style` attribute value, in order. The
		 * filter drops an empty declaration (a `;` at the end makes one)
		 * and the spaces around a `;`.
		 *
		 *     'color: red; width: 5px;' // array( 'color: red', 'width: 5px' )
		 *
		 * Only a `;` that ends a declaration divides the value. The filter
		 * itself divides at every `;`, so it also takes the spaces out of
		 * a text in quotes, and that changes what the page shows:
		 *
		 *     "--label:'Buy; Now';" // array( "--label:'Buy; Now'" )
		 *     "--label:'Buy;Now'"   // array( "--label:'Buy;Now'" ), what the filter writes.
		 *
		 * A `;` in quotes or in brackets ends nothing. Where it is not
		 * sure what a `;` ends, the value is not divided at all, so any
		 * change the filter makes to it counts:
		 *
		 * - The value has a backslash or a comment.
		 * - The value has a `{` or a `}`. No property of a `style`
		 *   attribute takes one, and Chromium reads a value with a `{}`
		 *   block differently when a space follows it.
		 * - A quote or a bracket is not closed, or a text in quotes has a
		 *   line break.
		 * - The value has a quote and also an address without quotes,
		 *   `url(a.jpg)`. A browser reads a quote in such an address as a
		 *   letter of it.
		 *
		 * @since n.e.x.t
		 *
		 * @param string $style The attribute value.
		 * @return string[] The declarations that are not empty, or the whole
		 *                  value under the key `whole`.
		 */
		private static function style_declarations( string $style ): array {
			$whole = array( 'whole' => $style );
			if ( false !== strpbrk( $style, '\\{}' ) || false !== strpos( $style, '/*' ) ) {
				return $whole;
			}
			if ( false !== strpbrk( $style, '"\'' ) && 1 === preg_match( '~url\([ \t\n\f\r]*+(?!["\'])~i', $style ) ) {
				return $whole;
			}

			$closers = array(
				'(' => ')',
				'[' => ']',
			);
			$open    = array();
			$pieces  = array();
			$start   = 0;
			$length  = strlen( $style );
			for ( $at = 0; $at < $length; $at++ ) {
				$character = $style[ $at ];
				if ( '"' === $character || "'" === $character ) {
					// A text in quotes runs to the next quote of the same kind.
					$end = strpos( $style, $character, $at + 1 );
					if ( false === $end || false !== strpbrk( substr( $style, $at, $end - $at ), "\n\f\r" ) ) {
						return $whole;
					}
					$at = $end;
				} elseif ( isset( $closers[ $character ] ) ) {
					$open[] = $closers[ $character ];
				} elseif ( in_array( $character, $closers, true ) ) {
					if ( array_pop( $open ) !== $character ) {
						return $whole;
					}
				} elseif ( ';' === $character && 0 === count( $open ) ) {
					$pieces[] = substr( $style, $start, $at - $start );
					$start    = $at + 1;
				}
			}
			if ( count( $open ) > 0 ) {
				return $whole;
			}
			$pieces[] = substr( $style, $start );

			$declarations = array();
			foreach ( $pieces as $piece ) {
				// The characters that are a space in a style sheet.
				$declaration = trim( $piece, " \t\n\f\r" );
				if ( '' !== $declaration ) {
					$declarations[] = $declaration;
				}
			}

			return $declarations;
		}
	}
}
