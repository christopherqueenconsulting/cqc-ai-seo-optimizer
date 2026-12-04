<?php
/**
 * Reads Yoast SEO data for a post and reconstructs the most impactful Yoast
 * checks on the server.
 *
 * WHY RECONSTRUCT? Yoast computes its per-check recommendations (the bullet list
 * you see in the metabox: "meta description too short", "keyphrase not in
 * introduction", etc.) in JavaScript in the editor. Those individual results are
 * NOT persisted to the database — only the final numeric scores are
 * (_yoast_wpseo_linkdex for SEO, _yoast_wpseo_content_score for readability).
 *
 * So a server-side optimizer cannot read the literal recommendation text. Instead
 * we (a) use the stored score to decide a post is "ok" rated, and (b) run our own
 * approximations of some of Yoast's checks here to produce a concrete issue list
 * the LLM can act on. They follow Yoast's published guidance but are not Yoast's
 * code, so their results can differ from what the editor shows.
 *
 * @package CQC_Yoast_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads Yoast SEO data for a post and reconstructs the most impactful Yoast
 * checks on the server.
 */
class CQC_YO_Yoast_Reader {

	// Yoast rating buckets (matches WPSEO_Rank).
	const RANK_NONE = 'none'; // 0 / not analysed
	const RANK_BAD  = 'bad';  // 1-40
	const RANK_OK   = 'ok';   // 41-70
	const RANK_GOOD = 'good'; // 71-100

	/**
	 * Map a numeric Yoast score to its rating bucket.
	 *
	 * @param int|null $score 0-100.
	 * @return string
	 */
	public static function rank( $score ) {
		$score = (int) $score;
		if ( $score <= 0 ) {
			return self::RANK_NONE;
		}
		if ( $score <= 40 ) {
			return self::RANK_BAD;
		}
		if ( $score <= 70 ) {
			return self::RANK_OK;
		}
		return self::RANK_GOOD;
	}

	/**
	 * Pull the raw Yoast meta for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return array
	 */
	public static function get_meta( $post_id ) {
		return array(
			'focus_keyphrase'   => (string) get_post_meta( $post_id, '_yoast_wpseo_focuskw', true ),
			'meta_description'  => (string) get_post_meta( $post_id, '_yoast_wpseo_metadesc', true ),
			'seo_title'         => (string) get_post_meta( $post_id, '_yoast_wpseo_title', true ),
			'seo_score'         => get_post_meta( $post_id, '_yoast_wpseo_linkdex', true ),
			'readability_score' => get_post_meta( $post_id, '_yoast_wpseo_content_score', true ),
			'is_cornerstone'    => (bool) get_post_meta( $post_id, '_yoast_wpseo_is_cornerstone', true ),
		);
	}

	/**
	 * Build the rendered SEO title Yoast would output, resolving the template if
	 * the post has no explicit title override.
	 *
	 * @param WP_Post $post Post.
	 * @param array   $meta Yoast meta.
	 * @return string
	 */
	public static function effective_title( $post, $meta ) {
		if ( ! empty( $meta['seo_title'] ) ) {
			// Yoast title can contain %%vars%%; do a best-effort resolve.
			$title = $meta['seo_title'];
			$title = str_replace( array( '%%title%%', '%%sitename%%' ), array( get_the_title( $post ), get_bloginfo( 'name' ) ), $title );
			return trim( wp_strip_all_tags( $title ) );
		}
		return get_the_title( $post );
	}

	/**
	 * Is this post a candidate? It must be "ok" rated on SEO (or readability)
	 * within the configured score window.
	 *
	 * @param int   $post_id  Post ID.
	 * @param array $settings Plugin settings.
	 * @return bool
	 */
	public static function is_ok_candidate( $post_id, array $settings ) {
		$meta  = self::get_meta( $post_id );
		$score = (int) $meta['seo_score'];
		$min   = (int) $settings['min_score'];
		$max   = (int) $settings['max_score'];

		// A post with no focus keyphrase usually scores 0 (Yoast cannot analyse
		// without one) and would never fall in the "ok" window. When keyphrase
		// suggestion is enabled, treat it as a candidate so the LLM can propose
		// one — a later pass then optimises the rest against that keyphrase.
		if ( ! empty( $settings['fix_focus_kw'] ) && ! empty( $settings['include_no_keyphrase'] )
			&& '' === trim( (string) $meta['focus_keyphrase'] ) ) {
			return true;
		}

		if ( $score >= $min && $score <= $max ) {
			return true;
		}
		// Also treat "ok" readability as a candidate when body fixes are enabled.
		if ( ! empty( $settings['fix_body'] ) ) {
			$rscore = (int) $meta['readability_score'];
			if ( $rscore >= $min && $rscore <= $max ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Run the reconstructed Yoast checks and return a structured issue list.
	 *
	 * Each issue: array{ id, area, severity, message, current }.
	 *
	 * @param WP_Post $post     Post object.
	 * @param array   $settings Plugin settings.
	 * @return array{meta: array, issues: array, plain_content: string}
	 */
	public static function assess( $post, array $settings ) {
		$meta    = self::get_meta( $post->ID );
		$keyword = trim( $meta['focus_keyphrase'] );
		$issues  = array();

		$title         = self::effective_title( $post, $meta );
		$metadesc      = $meta['meta_description'];
		$content_html  = (string) $post->post_content;
		$plain_content = trim( wp_strip_all_tags( strip_shortcodes( $content_html ) ) );
		$word_count    = self::word_count( $plain_content );
		$kw_lower      = '' !== $keyword ? self::lc( $keyword ) : '';

		// --- Focus keyphrase present at all -----------------------------------
		if ( '' === $keyword && ! empty( $settings['fix_focus_kw'] ) ) {
			$issues[] = self::issue(
				'focus_keyphrase_missing',
				'focus_kw',
				'high',
				'No focus keyphrase is set. Yoast cannot run keyphrase checks without one.',
				''
			);
		}

		// --- Meta description -------------------------------------------------
		if ( ! empty( $settings['fix_meta_desc'] ) ) {
			$len = self::strlen( $metadesc );
			if ( 0 === $len ) {
				$issues[] = self::issue(
					'metadesc_missing',
					'meta_desc',
					'high',
					'The meta description is empty. Add a 120–156 character description that includes the keyphrase.',
					''
				);
			} elseif ( $len < 120 ) {
				$issues[] = self::issue(
					'metadesc_short',
					'meta_desc',
					'medium',
					sprintf( 'The meta description is too short (%d chars). Aim for 120–156 characters.', $len ),
					$metadesc
				);
			} elseif ( $len > 156 ) {
				$issues[] = self::issue(
					'metadesc_long',
					'meta_desc',
					'medium',
					sprintf( 'The meta description is too long (%d chars). Trim to 120–156 characters.', $len ),
					$metadesc
				);
			}
			if ( $kw_lower && $metadesc && false === strpos( self::lc( $metadesc ), $kw_lower ) ) {
				$issues[] = self::issue(
					'metadesc_no_keyphrase',
					'meta_desc',
					'medium',
					'The focus keyphrase does not appear in the meta description.',
					$metadesc
				);
			}
		}

		// --- SEO title --------------------------------------------------------
		if ( ! empty( $settings['fix_seo_title'] ) ) {
			$title_px = self::approx_pixel_width( $title );
			if ( $kw_lower && false === strpos( self::lc( $title ), $kw_lower ) ) {
				$issues[] = self::issue(
					'title_no_keyphrase',
					'seo_title',
					'high',
					'The focus keyphrase does not appear in the SEO title. Yoast prefers it near the start.',
					$title
				);
			}
			if ( $title_px > 600 ) {
				$issues[] = self::issue(
					'title_long',
					'seo_title',
					'low',
					'The SEO title is likely too long and may be truncated in search results.',
					$title
				);
			} elseif ( $title_px > 0 && $title_px < 240 ) {
				$issues[] = self::issue(
					'title_short',
					'seo_title',
					'low',
					'The SEO title is quite short. You have room to add the keyphrase or qualifiers.',
					$title
				);
			}
		}

		// --- Body / keyphrase distribution -----------------------------------
		if ( ! empty( $settings['fix_body'] ) && $kw_lower ) {
			// Keyphrase in introduction (first 100 words / first paragraph).
			$intro = self::first_paragraph_text( $content_html, $plain_content );
			if ( false === strpos( self::lc( $intro ), $kw_lower ) ) {
				$issues[] = self::issue(
					'kw_not_in_intro',
					'body',
					'medium',
					'The keyphrase does not appear in the introduction (first paragraph). Add it naturally near the top.',
					self::snippet( $intro )
				);
			}

			// Keyphrase in subheadings (H2/H3).
			$headings      = self::extract_headings( $content_html );
			$kw_in_heading = false;
			foreach ( $headings as $h ) {
				if ( false !== strpos( self::lc( $h ), $kw_lower ) ) {
					$kw_in_heading = true;
					break;
				}
			}
			if ( ! empty( $headings ) && ! $kw_in_heading ) {
				$issues[] = self::issue(
					'kw_not_in_subheading',
					'body',
					'medium',
					'The keyphrase does not appear in any subheading (H2/H3). Use it in at least one relevant subheading.',
					implode( ' | ', array_slice( $headings, 0, 5 ) )
				);
			} elseif ( empty( $headings ) && $word_count > 300 ) {
				$issues[] = self::issue(
					'no_subheadings',
					'body',
					'low',
					'The post has no subheadings. Long content reads better with H2/H3 subheadings.',
					''
				);
			}

			// Keyphrase density.
			$density = self::keyphrase_density( $plain_content, $keyword, $word_count );
			if ( $word_count >= 100 ) {
				if ( $density < 0.5 ) {
					$issues[] = self::issue(
						'kw_density_low',
						'body',
						'medium',
						sprintf( 'Keyphrase density is low (%.2f%%). Yoast likes 0.5–3%%. Use the keyphrase a few more times where natural.', $density ),
						''
					);
				} elseif ( $density > 3.0 ) {
					$issues[] = self::issue(
						'kw_density_high',
						'body',
						'medium',
						sprintf( 'Keyphrase density is high (%.2f%%) and may read as keyword stuffing. Reduce repetition.', $density ),
						''
					);
				}
			}

			// Content length.
			if ( $word_count < 300 ) {
				$issues[] = self::issue(
					'content_thin',
					'body',
					'medium',
					sprintf( 'The post is short (%d words). Yoast recommends 300+ words; expand with useful detail.', $word_count ),
					''
				);
			}
		}

		// --- Image alt text ---------------------------------------------------
		if ( ! empty( $settings['fix_alt_text'] ) ) {
			$images        = self::extract_images( $content_html );
			$missing_alt   = array();
			$kw_in_any_alt = false;
			foreach ( $images as $img ) {
				if ( '' === trim( $img['alt'] ) ) {
					$missing_alt[] = $img['src'];
				} elseif ( $kw_lower && false !== strpos( self::lc( $img['alt'] ), $kw_lower ) ) {
					$kw_in_any_alt = true;
				}
			}
			if ( ! empty( $missing_alt ) ) {
				$issues[] = self::issue(
					'images_missing_alt',
					'alt_text',
					'medium',
					sprintf( '%d image(s) are missing alt text. Add descriptive alt text (include the keyphrase where relevant).', count( $missing_alt ) ),
					implode( ', ', array_slice( $missing_alt, 0, 5 ) )
				);
			}
			if ( ! empty( $images ) && $kw_lower && ! $kw_in_any_alt ) {
				$issues[] = self::issue(
					'kw_not_in_alt',
					'alt_text',
					'low',
					'No image alt text contains the keyphrase. Add it to one relevant image.',
					''
				);
			}
		}

		return array(
			'meta'            => $meta,
			'issues'          => $issues,
			'plain_content'   => $plain_content,
			'word_count'      => $word_count,
			'effective_title' => $title,
		);
	}

	/*
	 * ------------------------------------------------------------------ *
	 * Helpers
	 * ------------------------------------------------------------------ *
	 */

	/**
	 * Build a single structured issue array.
	 *
	 * @param string $id       Stable issue identifier.
	 * @param string $area     Issue area (e.g. meta_desc, seo_title, body).
	 * @param string $severity Severity bucket (high, medium, low).
	 * @param string $message  Human-readable description of the issue.
	 * @param string $current  The current value the issue refers to.
	 * @return array{id: string, area: string, severity: string, message: string, current: string}
	 */
	private static function issue( $id, $area, $severity, $message, $current ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Parameters are consumed by compact() below.
		return compact( 'id', 'area', 'severity', 'message', 'current' );
	}

	/**
	 * Lowercase a string, preferring multibyte-safe conversion when available.
	 *
	 * @param string $s String to lowercase.
	 * @return string
	 */
	private static function lc( $s ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}

	/**
	 * Measure string length, preferring multibyte-safe counting when available.
	 *
	 * @param string $s String to measure.
	 * @return int
	 */
	private static function strlen( $s ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $s, 'UTF-8' ) : strlen( $s );
	}

	/**
	 * Count the words in a plain-text string.
	 *
	 * @param string $text Plain text to count.
	 * @return int
	 */
	private static function word_count( $text ) {
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) );
		if ( '' === $text ) {
			return 0;
		}
		return count( preg_split( '/\s+/u', $text ) );
	}

	/**
	 * Rough pixel-width estimate for a title (Yoast uses ~600px max). Assumes an
	 * average of ~9px per character — good enough to flag obvious problems.
	 *
	 * @param string $text Title text to estimate.
	 * @return int
	 */
	private static function approx_pixel_width( $text ) {
		return (int) round( self::strlen( $text ) * 9 );
	}

	/**
	 * Extract the text of the first paragraph, falling back to the first ~100
	 * words of plain content when no paragraph is found.
	 *
	 * @param string $html           Post content HTML.
	 * @param string $plain_fallback Plain-text fallback content.
	 * @return string
	 */
	private static function first_paragraph_text( $html, $plain_fallback ) {
		if ( preg_match( '/<p[^>]*>(.*?)<\/p>/is', $html, $m ) ) {
			$p = trim( wp_strip_all_tags( $m[1] ) );
			if ( '' !== $p ) {
				return $p;
			}
		}
		// Fallback: first ~100 words of plain content.
		$words = preg_split( '/\s+/u', $plain_fallback );
		return implode( ' ', array_slice( $words, 0, 100 ) );
	}

	/**
	 * Extract the text of H2–H4 subheadings from content HTML.
	 *
	 * @param string $html Post content HTML.
	 * @return array Array of heading text strings.
	 */
	private static function extract_headings( $html ) {
		$out = array();
		if ( preg_match_all( '/<h[2-4][^>]*>(.*?)<\/h[2-4]>/is', $html, $m ) ) {
			foreach ( $m[1] as $h ) {
				$t = trim( wp_strip_all_tags( $h ) );
				if ( '' !== $t ) {
					$out[] = $t;
				}
			}
		}
		return $out;
	}

	/**
	 * Extract image tags from content HTML, capturing src and alt attributes.
	 *
	 * @param string $html Post content HTML.
	 * @return array Array of arrays each with 'src', 'alt' and 'tag' keys.
	 */
	private static function extract_images( $html ) {
		$out = array();
		if ( preg_match_all( '/<img[^>]*>/i', $html, $tags ) ) {
			foreach ( $tags[0] as $tag ) {
				$src = '';
				$alt = '';
				if ( preg_match( '/src\s*=\s*("|\')(.*?)\1/i', $tag, $s ) ) {
					$src = $s[2];
				}
				if ( preg_match( '/alt\s*=\s*("|\')(.*?)\1/i', $tag, $a ) ) {
					$alt = $a[2];
				}
				$out[] = array(
					'src' => $src,
					'alt' => $alt,
					'tag' => $tag,
				);
			}
		}
		return $out;
	}

	/**
	 * Calculate the keyphrase density as a percentage of total words.
	 *
	 * @param string $plain      Plain-text content to scan.
	 * @param string $keyword    Focus keyphrase.
	 * @param int    $word_count Total word count of the content.
	 * @return float
	 */
	private static function keyphrase_density( $plain, $keyword, $word_count ) {
		if ( '' === $keyword || $word_count <= 0 ) {
			return 0.0;
		}
		$kw_words = max( 1, self::word_count( $keyword ) );
		$count    = preg_match_all( '/' . preg_quote( self::lc( $keyword ), '/' ) . '/u', self::lc( $plain ), $m );
		return ( ( $count * $kw_words ) / $word_count ) * 100;
	}

	/**
	 * Collapse whitespace and truncate text to a short snippet.
	 *
	 * @param string $text Text to snippet.
	 * @param int    $len  Maximum length before truncation. Default 160.
	 * @return string
	 */
	private static function snippet( $text, $len = 160 ) {
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) );
		if ( self::strlen( $text ) <= $len ) {
			return $text;
		}
		return ( function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $len, 'UTF-8' ) : substr( $text, 0, $len ) ) . '…';
	}
}
