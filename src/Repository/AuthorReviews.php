<?php
/**
 * Read-only list of the reviews of one person (public function review_captain_get_reviews_by_author_v1()).
 *
 * @package ReviewCaptain
 */

declare(strict_types=1);

namespace ReviewCaptain\Repository;

use ReviewCaptain\Admin\ReviewsPage;
use ReviewCaptain\Admin\View;
use ReviewCaptain\Domain\Kind;
use ReviewCaptain\Domain\ReviewStatus;
use ReviewCaptain\Install\Schema;

/**
 * Reviews of a person for other plugins (e.g. the Customer 360 sidebar of Support Captain Pro),
 * contract 1.4.0, docs/contracts/author-reviews-v1.md.
 *
 * A person is found like the privacy exporter does it ({@see \ReviewCaptain\Privacy\PersonalData::find()}):
 * by the author e-mail address or by the WordPress account – an account ID also finds reviews
 * written with the account's e-mail address, an e-mail address also those of the account with
 * that address. Both columns are indexed (`author_email`, `author_user_id` since schema v6).
 *
 * Only what a support view needs leaves the plugin: IDs, kind, platform, status, stars with scale,
 * verification, the reviewed object, dates and the admin link. Never the text, the title, the
 * name, the e-mail address, the IP or other meta data. Rights are not checked here: the caller
 * checks them (e.g. `review_captain_moderate`) before it shows the list.
 */
final class AuthorReviews {

	public const SCHEMA = 'review_captain.author_reviews.v1';

	public const DEFAULT_LIMIT = 20;

	public const MAX_LIMIT = 100;

	/** Context types whose ID is a WordPress post (title and link resolved). */
	private const POST_CONTEXTS = array( 'post', 'product', 'course', 'event' );

	/** Columns read; nothing personal beyond the match itself. */
	private const COLUMNS = 'id, uuid, kind, platform, status, rating_value, rating_scale_min, rating_scale_max, verification, context_type, context_id, created_at, published_at';

	/**
	 * Reviews of a person, newest first.
	 *
	 * Args: `limit` (1…100, default 20; clamped), `status` (status or list; unknown values are
	 * ignored; default all), `kind` (`review`|`testimonial`; default both).
	 *
	 * @param int|string           $who  WordPress user ID (> 0) or e-mail address.
	 * @param array<string, mixed> $args Args.
	 * @return array{schema: string, total: int, truncated: bool, items: list<array<string, mixed>>}
	 */
	public static function find( int|string $who, array $args = array() ): array {
		global $wpdb;
		$out = array(
			'schema'    => self::SCHEMA,
			'total'     => 0,
			'truncated' => false,
			'items'     => array(),
		);

		[ $user_id, $email ] = self::person( $who );
		if ( $user_id < 1 && '' === $email ) {
			return $out;
		}

		$where  = array();
		$params = array();
		if ( $user_id > 0 && '' !== $email ) {
			$where[]  = '(author_user_id = %d OR author_email = %s)';
			$params[] = $user_id;
			$params[] = $email;
		} elseif ( $user_id > 0 ) {
			$where[]  = 'author_user_id = %d';
			$params[] = $user_id;
		} else {
			$where[]  = 'author_email = %s';
			$params[] = $email;
		}
		$statuses = array_values( array_intersect( array_map( 'strval', (array) ( $args['status'] ?? array() ) ), ReviewStatus::values() ) );
		if ( array() !== $statuses ) {
			$where[] = 'status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			$params  = array_merge( $params, $statuses );
		}
		if ( isset( $args['kind'] ) && in_array( $args['kind'], Kind::values(), true ) ) {
			$where[]  = 'kind = %s';
			$params[] = (string) $args['kind'];
		}
		$limit = max( 1, min( self::MAX_LIMIT, (int) ( $args['limit'] ?? self::DEFAULT_LIMIT ) ) );
		$table = Schema::table( 'reviews' );
		$sql   = implode( ' AND ', $where );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are in $sql.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$sql}", $params ) );
		if ( $total < 1 ) {
			return $out;
		}
		$params[] = $limit;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . self::COLUMNS . " FROM {$table} WHERE {$sql} ORDER BY created_at DESC, id DESC LIMIT %d", $params ), ARRAY_A );

		$out['total']     = $total;
		$out['truncated'] = $total > $limit;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out['items'][] = self::item( $row );
		}
		return $out;
	}

	/**
	 * User ID and normalised e-mail address of the person; each side found from the other.
	 *
	 * @param int|string $who User ID or e-mail address.
	 * @return array{0: int, 1: string}
	 */
	private static function person( int|string $who ): array {
		if ( is_int( $who ) || ctype_digit( (string) $who ) ) {
			$user_id = (int) $who;
			if ( $user_id < 1 ) {
				return array( 0, '' );
			}
			$user = get_userdata( $user_id );
			return array( $user_id, $user && isset( $user->user_email ) ? strtolower( trim( (string) $user->user_email ) ) : '' );
		}
		$email = strtolower( trim( (string) $who ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return array( 0, '' );
		}
		$user = get_user_by( 'email', $email );
		return array( $user && isset( $user->ID ) ? (int) $user->ID : 0, $email );
	}

	/**
	 * Public item of one row.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	private static function item( array $row ): array {
		$context_type = null === $row['context_type'] ? null : (string) $row['context_type'];
		$context_id   = null === $row['context_id'] ? null : (string) $row['context_id'];
		$title        = '';
		$url          = '';
		if ( null !== $context_id && in_array( $context_type, self::POST_CONTEXTS, true ) && ctype_digit( $context_id ) ) {
			$post = get_post( (int) $context_id );
			if ( $post instanceof \WP_Post ) {
				$title = (string) get_the_title( $post );
				$url   = 'publish' === $post->post_status ? (string) get_permalink( $post ) : '';
			}
		}
		return array(
			'id'               => (int) $row['id'],
			'uuid'             => (string) $row['uuid'],
			'kind'             => (string) $row['kind'],
			'platform'         => (string) $row['platform'],
			'status'           => (string) $row['status'],
			'rating_value'     => null === $row['rating_value'] ? null : (float) $row['rating_value'],
			'rating_scale_min' => (float) $row['rating_scale_min'],
			'rating_scale_max' => (float) $row['rating_scale_max'],
			'verification'     => (string) $row['verification'],
			'context_type'     => $context_type,
			'context_id'       => $context_id,
			'context_title'    => $title,
			'context_url'      => $url,
			'created_at'       => (string) $row['created_at'],
			'published_at'     => null === $row['published_at'] ? null : (string) $row['published_at'],
			'admin_url'        => View::page_url(
				ReviewsPage::SLUG,
				array(
					'action' => 'edit',
					'id'     => (int) $row['id'],
				)
			),
		);
	}
}
