<?php
/**
 * Writes scores back into Yoast's storage so the SEO dashboard / Posts Overview
 * reflects an optimization without re-opening each post in the editor.
 *
 * WHY THIS EXISTS. Yoast's SEO analysis runs ONLY in JavaScript in the editor;
 * there is no supported server-side recompute (Yoast deprecated the PHP scoring
 * path in 10.0 and declined to add one — wordpress-seo issue #6168). The stored
 * score (`_yoast_wpseo_linkdex` postmeta) and the indexable table the dashboard
 * counts read from (`primary_focus_keyword_score`) only ever change when that JS
 * runs. A programmatic `wp_update_post()` does NOT recompute — Yoast's indexable
 * watcher just copies the existing stored score across.
 *
 * So after we optimize a post we (a) ESTIMATE a SEO score from our own
 * approximations of some Yoast checks (see CQC_YO_Yoast_Reader::assess) and write
 * it to postmeta, and (b) sync the Yoast indexable so the dashboard moves. The
 * score is our estimate from the enabled checks only, not Yoast's own result. It
 * can land in the bad, ok or good band, or be 0 when there is no focus keyphrase
 * ("good" needs no high or medium issues). Yoast replaces it with its exact value
 * the next time the post is opened in the editor.
 *
 * @package CQC_Yoast_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes estimated SEO scores into Yoast postmeta and the indexable table.
 */
class CQC_YO_Yoast_Writer {

	/**
	 * Estimate a Yoast-style SEO score (0-100) from an assessment's issue list.
	 *
	 * The bands are pinned to our issue severities so the result lines up with the
	 * way the rest of the plugin reasons about "bad/ok/good":
	 *  - any high-severity issue   → capped in the "bad"  range (1-40)
	 *  - any medium-severity issue → capped in the "ok"   range (41-70)
	 *  - only low / no issues      → floored into "good"  (71-100)
	 *
	 * A post with no focus keyphrase returns 0 ("not analysed"), matching Yoast.
	 *
	 * @param array $assessment Result of CQC_YO_Yoast_Reader::assess().
	 * @return int
	 */
	public static function estimate_score( array $assessment ) {
		$meta = isset( $assessment['meta'] ) ? $assessment['meta'] : array();
		if ( '' === trim( (string) ( $meta['focus_keyphrase'] ?? '' ) ) ) {
			return 0;
		}

		$high   = 0;
		$medium = 0;
		$low    = 0;
		foreach ( (array) ( $assessment['issues'] ?? array() ) as $issue ) {
			$severity = isset( $issue['severity'] ) ? $issue['severity'] : 'low';
			if ( 'high' === $severity ) {
				++$high;
			} elseif ( 'medium' === $severity ) {
				++$medium;
			} else {
				++$low;
			}
		}

		$score = 100 - ( $high * 30 ) - ( $medium * 12 ) - ( $low * 5 );

		if ( $high > 0 ) {
			$score = min( $score, 40 );
			$score = max( $score, 1 );
		} elseif ( $medium > 0 ) {
			$score = min( $score, 70 );
			$score = max( $score, 41 );
		} else {
			$score = max( $score, 71 );
			$score = min( $score, 100 );
		}

		return (int) $score;
	}

	/**
	 * Refresh Yoast's stored data for a post so the dashboard reflects reality.
	 *
	 * Writes the estimated SEO score to postmeta (when provided) and always syncs
	 * the Yoast indexable from current postmeta — the latter is what fixes the
	 * focus-keyphrase count and the dashboard SEO-score totals.
	 *
	 * @param int      $post_id Post ID.
	 * @param int|null $score   Estimated SEO score, or null to leave the score as-is.
	 * @return void
	 */
	public static function refresh( $post_id, $score = null ) {
		$post_id = (int) $post_id;
		if ( null !== $score ) {
			update_post_meta( $post_id, '_yoast_wpseo_linkdex', (int) $score );
		}
		self::sync_indexable( $post_id );
	}

	/**
	 * Push the post's current Yoast postmeta into its indexable row so the SEO
	 * dashboard / Posts Overview (which read the indexable table) stay in sync.
	 *
	 * No-op when Yoast's indexable layer is unavailable. Failures are swallowed —
	 * postmeta remains the source of truth, and Yoast will rebuild the indexable
	 * from it on the next save.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	private static function sync_indexable( $post_id ) {
		if ( ! function_exists( 'YoastSEO' ) || ! class_exists( '\Yoast\WP\SEO\Repositories\Indexable_Repository' ) ) {
			return;
		}

		try {
			$repository = YoastSEO()->classes->get( \Yoast\WP\SEO\Repositories\Indexable_Repository::class );
			$indexable  = $repository->find_by_id_and_type( $post_id, 'post', true );
			if ( ! $indexable ) {
				return;
			}

			$focus_kw      = (string) get_post_meta( $post_id, '_yoast_wpseo_focuskw', true );
			$linkdex       = get_post_meta( $post_id, '_yoast_wpseo_linkdex', true );
			$content_score = get_post_meta( $post_id, '_yoast_wpseo_content_score', true );

			$indexable->primary_focus_keyword       = '' !== $focus_kw ? $focus_kw : null;
			$indexable->primary_focus_keyword_score = ( '' !== $linkdex && null !== $linkdex ) ? (int) $linkdex : null;
			if ( '' !== $content_score && null !== $content_score ) {
				$indexable->readability_score = (int) $content_score;
			}

			$indexable->save();
		} catch ( \Throwable $e ) {
			// Yoast internals changed or the row could not be saved — postmeta is
			// still authoritative and the dashboard will catch up on next rebuild.
			return;
		}
	}
}
