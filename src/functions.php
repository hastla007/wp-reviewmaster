<?php
/**
 * Public functions of the Review Captain contract (docs/contracts/README.md#vertragsversion).
 *
 * @package ReviewCaptain
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'review_captain_get_reviews_by_author_v1' ) ) {
	/**
	 * Reviews of one person, newest first (contract 1.4.0, docs/contracts/author-reviews-v1.md).
	 *
	 * The person is a WordPress user ID or an e-mail address; each also finds the reviews of the
	 * other (account e-mail address, account with that address). Items carry IDs, kind, platform,
	 * status, stars with scale, verification, the reviewed object, dates and the admin link –
	 * never text, title, name, e-mail address or meta data. Rights are not checked: callers check
	 * a capability (e.g. `review_captain_moderate`) before they show the list.
	 *
	 * @since 1.4.0 (contract)
	 *
	 * @param int|string           $user_id_or_email WordPress user ID (> 0) or e-mail address.
	 * @param array<string, mixed> $args             `limit` (1…100, default 20, clamped), `status` (string|list), `kind` (`review`|`testimonial`).
	 * @return array{schema: string, total: int, truncated: bool, items: list<array<string, mixed>>}
	 */
	function review_captain_get_reviews_by_author_v1( int|string $user_id_or_email, array $args = array() ): array {
		return \ReviewCaptain\Repository\AuthorReviews::find( $user_id_or_email, $args );
	}
}
