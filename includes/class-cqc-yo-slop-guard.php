<?php
/**
 * AI-style phrase guard.
 *
 * Adds writing rules to the system prompt, then checks the text the model ADDED
 * (never the author's own wording) for stock phrases that read as machine-written.
 * The optimizer uses the result to retry once and to keep flagged changes from
 * being written live automatically.
 *
 * This makes copy read less machine-written to people. It is not designed to
 * defeat AI-detection tools.
 *
 * @package CQC_Yoast_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Phrase list, prompt rules and the added-text scanner.
 */
class CQC_YO_Slop_Guard {

	/**
	 * Key under which flags are stored in a change set. Anything that iterates a
	 * change set must treat this key as metadata, not as a field to write.
	 */
	const FLAGS_KEY = '_slop_flags';

	/**
	 * The em dash character (UTF-8). Also stands for a spaced en dash used as a
	 * dash, which reads the same to a person.
	 */
	const EM_DASH = "\xE2\x80\x94";

	/**
	 * Match label used when added text contains more "?" than the original.
	 */
	const QUESTION_MATCH = 'rhetorical question';

	/**
	 * Limits for the settings textarea.
	 */
	const MAX_EXTRA_LINES = 100;
	const MAX_EXTRA_LEN   = 60;

	/**
	 * Built-in banned phrases: common AI tells, kept conservative on purpose.
	 *
	 * @return string[]
	 */
	public static function default_phrases() {
		return array(
			'delve',
			'delves',
			'delving',
			'tapestry',
			'testament to',
			"in today's fast-paced",
			'ever-evolving',
			'navigate the complexities',
			'unlock the power',
			'unleash',
			'elevate your',
			'game-changer',
			'game changer',
			'seamlessly',
			'cutting-edge',
			'harness the power',
			'look no further',
			'dive into',
			'deep dive',
			'embark',
			'realm',
			'pivotal',
			'paramount',
			'meticulous',
			"it's important to note",
			'it is worth noting',
			'in conclusion',
			'in summary',
			'furthermore',
			'moreover',
			self::EM_DASH,
		);
	}

	/**
	 * Whether the guard is switched on in the given settings.
	 *
	 * @param array $settings Plugin settings.
	 * @return bool
	 */
	public static function enabled( $settings ) {
		return ! empty( $settings['slop_guard'] );
	}

	/**
	 * Effective phrase list: defaults + the settings textarea, passed through the
	 * `cqc_yo_slop_phrases` filter, trimmed and de-duplicated (case-insensitive).
	 *
	 * @param array|null $settings Settings (fetched if null).
	 * @return string[]
	 */
	public static function phrases( $settings = null ) {
		if ( null === $settings ) {
			$settings = CQC_YO_Settings::get();
		}

		$list = self::default_phrases();
		if ( ! empty( $settings['slop_extra_phrases'] ) ) {
			$list = array_merge( $list, preg_split( '/\r\n|\r|\n/', (string) $settings['slop_extra_phrases'] ) );
		}

		/**
		 * Filter the banned-phrase list.
		 *
		 * @param string[] $list Phrases (case-insensitive, matched on word boundaries).
		 */
		$list = apply_filters( 'cqc_yo_slop_phrases', $list );

		$out = array();
		foreach ( (array) $list as $phrase ) {
			if ( ! is_string( $phrase ) ) {
				continue;
			}
			$phrase = trim( self::straighten( $phrase ) );
			if ( '' === $phrase ) {
				continue;
			}
			$key = self::lower( $phrase );
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = $phrase;
			}
		}
		return array_values( $out );
	}

	/**
	 * Writing rules appended to the system prompt when the guard is on.
	 *
	 * @return string
	 */
	public static function prompt_rules() {
		$words = array_values( array_diff( self::phrases(), array( self::EM_DASH ) ) );

		return implode(
			"\n",
			array(
				'Writing style rules for every sentence you write (they apply to the meta description, SEO title, alt text and any body edit):',
				'- Do not use em dashes (' . self::EM_DASH . ') or spaced en dashes as punctuation. Use a comma, a colon, brackets or a new sentence.',
				'- Avoid stock phrases that read as machine-written, such as: ' . implode( '; ', $words ) . '.',
				'- Do not open with hype or scene-setting. Start with the point.',
				'- Do not add new rhetorical questions.',
				'- Do not finish with a summary or a conclusion. Stop when the content is done.',
				'- Vary sentence length: mix short sentences with longer ones.',
				'- Prefer plain, specific words over grand or abstract ones.',
			)
		);
	}

	/**
	 * Find AI-style phrases the model ADDED.
	 *
	 * For each text field, a phrase is flagged only when it occurs more often in
	 * the new value than in the original value of that field, so wording the
	 * author already had is never flagged. Added "?" characters in the meta
	 * description and body are flagged as a rhetorical question.
	 *
	 * @param array $changes  Normalised change set.
	 * @param array $original Original values keyed meta_description, seo_title,
	 *                        focus_keyphrase, body_html and image_alts (src => alt).
	 * @return array[] List of array( 'field' => string, 'match' => string ).
	 */
	public static function scan( array $changes, array $original ) {
		$pairs = array();
		foreach ( array( 'meta_description', 'seo_title', 'focus_keyphrase', 'body_html' ) as $field ) {
			if ( isset( $changes[ $field ] ) && is_string( $changes[ $field ] ) ) {
				$pairs[] = array(
					$field,
					$changes[ $field ],
					isset( $original[ $field ] ) ? (string) $original[ $field ] : '',
				);
			}
		}
		if ( isset( $changes['image_alts'] ) && is_array( $changes['image_alts'] ) ) {
			$old_alts = isset( $original['image_alts'] ) && is_array( $original['image_alts'] ) ? $original['image_alts'] : array();
			foreach ( $changes['image_alts'] as $src => $alt ) {
				$pairs[] = array(
					'image_alt',
					(string) $alt,
					isset( $old_alts[ $src ] ) ? (string) $old_alts[ $src ] : '',
				);
			}
		}

		$phrases = self::phrases();
		$flags   = array();
		$seen    = array();

		foreach ( $pairs as $pair ) {
			list( $field, $new_raw, $old_raw ) = $pair;
			$new                               = self::plain_text( $new_raw );
			$old                               = self::plain_text( $old_raw );

			foreach ( $phrases as $phrase ) {
				if ( self::count_phrase( $new, $phrase ) > self::count_phrase( $old, $phrase ) ) {
					self::add_flag( $flags, $seen, $field, $phrase );
				}
			}

			if ( in_array( $field, array( 'meta_description', 'body_html' ), true ) && substr_count( $new, '?' ) > substr_count( $old, '?' ) ) {
				self::add_flag( $flags, $seen, $field, self::QUESTION_MATCH );
			}
		}

		return $flags;
	}

	/**
	 * Alt text of each <img> in some HTML, keyed by src.
	 *
	 * @param string $html Body HTML.
	 * @return array src => alt.
	 */
	public static function existing_alts( $html ) {
		$alts = array();
		if ( preg_match_all( '/<img[^>]*>/i', (string) $html, $tags ) ) {
			foreach ( $tags[0] as $tag ) {
				if ( preg_match( '/src\s*=\s*("|\')(.*?)\1/i', $tag, $s ) ) {
					$alt = '';
					if ( preg_match( '/alt\s*=\s*("|\')(.*?)\1/i', $tag, $a ) ) {
						$alt = $a[2];
					}
					$alts[ $s[2] ] = $alt;
				}
			}
		}
		return $alts;
	}

	/**
	 * Plain-text list of flags, for the retry prompt and tracking messages.
	 *
	 * @param array[] $flags Flags from scan().
	 * @return string e.g. "delve (meta description), em dash (body)".
	 */
	public static function describe_flags( array $flags ) {
		$labels = array(
			'meta_description' => 'meta description',
			'seo_title'        => 'SEO title',
			'focus_keyphrase'  => 'focus keyphrase',
			'body_html'        => 'body',
			'image_alt'        => 'image alt text',
		);
		$out    = array();
		foreach ( $flags as $flag ) {
			$field = isset( $flag['field'] ) ? (string) $flag['field'] : '';
			$match = isset( $flag['match'] ) ? (string) $flag['match'] : '';
			$out[] = ( self::EM_DASH === $match ? 'em dash' : $match ) . ' (' . ( isset( $labels[ $field ] ) ? $labels[ $field ] : $field ) . ')';
		}
		return implode( ', ', $out );
	}

	/**
	 * Escaped HTML notice for flagged rows (Dashboard and preview).
	 *
	 * @param array[] $flags Flags from scan().
	 * @return string Empty string when there are no flags.
	 */
	public static function notice_html( array $flags ) {
		if ( empty( $flags ) ) {
			return '';
		}
		return '<div class="notice notice-warning inline"><p><strong>AI-style phrases found:</strong> '
			. esc_html( self::describe_flags( $flags ) )
			. '. Check the wording before you apply.</p></div>';
	}

	/**
	 * Parse the stored extra-phrases textarea value (used by Settings).
	 *
	 * @param mixed $raw Raw textarea value.
	 * @return string Cleaned value: one phrase per line, no duplicates.
	 */
	public static function sanitize_extra_phrases( $raw ) {
		$lines = preg_split( '/\r\n|\r|\n/', is_scalar( $raw ) ? (string) $raw : '' );
		$out   = array();
		foreach ( $lines as $line ) {
			$line = sanitize_text_field( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( function_exists( 'mb_substr' ) ) {
				$line = mb_substr( $line, 0, self::MAX_EXTRA_LEN );
			} else {
				$line = substr( $line, 0, self::MAX_EXTRA_LEN );
			}
			$key = self::lower( $line );
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = $line;
			}
			if ( count( $out ) >= self::MAX_EXTRA_LINES ) {
				break;
			}
		}
		return implode( "\n", $out );
	}

	/**
	 * Record one flag once per field + match.
	 *
	 * @param array  $flags Flags (by reference).
	 * @param array  $seen  Dedupe keys (by reference).
	 * @param string $field Field name.
	 * @param string $phrase Matched phrase.
	 */
	private static function add_flag( array &$flags, array &$seen, $field, $phrase ) {
		$key = $field . '|' . $phrase;
		if ( isset( $seen[ $key ] ) ) {
			return;
		}
		$seen[ $key ] = true;
		$flags[]      = array(
			'field' => $field,
			'match' => $phrase,
		);
	}

	/**
	 * Count case-insensitive, word-boundary occurrences of a phrase.
	 *
	 * @param string $text   Normalised text.
	 * @param string $phrase Phrase.
	 * @return int
	 */
	private static function count_phrase( $text, $phrase ) {
		if ( '' === $text ) {
			return 0;
		}
		if ( self::EM_DASH === $phrase ) {
			$pattern = '/\x{2014}|\s\x{2013}\s/u';
		} else {
			$parts = array_map(
				static function ( $part ) {
					return preg_quote( $part, '/' );
				},
				preg_split( '/\s+/u', $phrase )
			);
			$start = preg_match( '/^[\p{L}\p{N}_]/u', $phrase ) ? '(?<![\p{L}\p{N}_])' : '';
			$end   = preg_match( '/[\p{L}\p{N}_]$/u', $phrase ) ? '(?![\p{L}\p{N}_])' : '';

			$pattern = '/' . $start . implode( '\s+', $parts ) . $end . '/iu';
		}
		$n = preg_match_all( $pattern, $text );
		return false === $n ? 0 : (int) $n;
	}

	/**
	 * Visible text of a value: tags stripped, entities decoded, quotes straightened.
	 *
	 * @param string $value Raw value (may be HTML).
	 * @return string
	 */
	private static function plain_text( $value ) {
		$text = wp_strip_all_tags( (string) $value );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return self::straighten( $text );
	}

	/**
	 * Turn curly apostrophes into straight ones so "it’s" matches "it's".
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function straighten( $text ) {
		return str_replace( array( "\xE2\x80\x98", "\xE2\x80\x99" ), "'", $text );
	}

	/**
	 * Lower-case a string, multibyte-safe when mbstring is available.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function lower( $text ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}
}
