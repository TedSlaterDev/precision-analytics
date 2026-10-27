<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Clicks;

use OrchardGrove\PrecisionAnalytics\Settings\Options;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Which posts have their outbound links click-tracked.
 *
 * A post is in scope when it is published and matches ANY rule: written by
 * one of the listed authors, or in one of the listed categories, or carrying
 * one of the listed tags. With no rules configured nothing is tracked — click
 * tracking is opt-in per post set, never site-wide by accident.
 */
final class Scope {

	/** @var int[]|null Resolved author IDs, memoized per request. */
	private ?array $author_ids = null;

	public function __construct( private Options $options ) {}

	public function hasRules(): bool {
		return [] !== $this->authorIds() || [] !== $this->categorySlugs() || [] !== $this->tagSlugs();
	}

	public function matches( WP_Post $post ): bool {
		if ( 'publish' !== ( $post->post_status ?? '' ) || ! $this->hasRules() ) {
			return false;
		}

		$authors = $this->authorIds();
		if ( $authors && in_array( (int) $post->post_author, $authors, true ) ) {
			return true;
		}

		$categories = $this->categorySlugs();
		if ( $categories && has_category( $categories, $post ) ) {
			return true;
		}

		$tags = $this->tagSlugs();
		return $tags && has_tag( $tags, $post );
	}

	/**
	 * Authors from the setting — each token may be a user ID, login or
	 * nicename (the slug in /author/<slug>/). Unknown tokens are skipped.
	 *
	 * The resolved list is cached for an hour (persistent object cache), keyed
	 * by the setting's text: WordPress caches found users but not misses, so
	 * an unknown token would otherwise cost user-table queries on every
	 * tracked render and every beacon.
	 *
	 * @return int[]
	 */
	public function authorIds(): array {
		if ( null !== $this->author_ids ) {
			return $this->author_ids;
		}

		$raw    = $this->options->str( 'clicks.authors' );
		$key    = 'authors_' . md5( $raw );
		$cached = wp_cache_get( $key, 'precision_analytics' );
		if ( is_array( $cached ) ) {
			return $this->author_ids = array_map( 'intval', $cached );
		}

		$ids = [];
		foreach ( self::tokens( $raw ) as $token ) {
			if ( ctype_digit( $token ) ) {
				$ids[] = (int) $token;
				continue;
			}
			$user = get_user_by( 'login', $token ) ?: get_user_by( 'slug', $token );
			if ( $user ) {
				$ids[] = (int) $user->ID;
			}
		}

		$this->author_ids = array_values( array_unique( array_filter( $ids ) ) );
		wp_cache_set( $key, $this->author_ids, 'precision_analytics', 3600 );
		return $this->author_ids;
	}

	/** @return string[] */
	public function categorySlugs(): array {
		return self::slugs( $this->options->str( 'clicks.categories' ) );
	}

	/** @return string[] */
	public function tagSlugs(): array {
		return self::slugs( $this->options->str( 'clicks.tags' ) );
	}

	/**
	 * Split a comma/newline separated setting into trimmed, non-empty tokens.
	 *
	 * @return string[]
	 */
	public static function tokens( string $raw ): array {
		$parts = preg_split( '/[\s,]+/', $raw ) ?: [];
		return array_values( array_unique( array_filter( array_map( 'trim', $parts ), static fn( $t ) => '' !== $t ) ) );
	}

	/** @return string[] */
	private static function slugs( string $raw ): array {
		return array_values( array_unique( array_filter( array_map( 'sanitize_title', self::tokens( $raw ) ) ) ) );
	}
}
