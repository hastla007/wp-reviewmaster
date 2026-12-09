<?php
declare(strict_types=1);

namespace ReviewCaptain\Tests\Unit\Repository;

use ReviewCaptain\Domain\Kind;
use ReviewCaptain\Domain\Origin;
use ReviewCaptain\Domain\Platform;
use ReviewCaptain\Domain\Review;
use ReviewCaptain\Domain\ReviewStatus;
use ReviewCaptain\Install\Migrator;
use ReviewCaptain\Install\Schema;
use ReviewCaptain\Plugin;
use ReviewCaptain\Repository\AuthorReviews;
use ReviewCaptain\Tests\TestCase;

require_once dirname( __DIR__, 3 ) . '/src/functions.php';

/**
 * Contract 1.4.0: review_captain_get_reviews_by_author_v1() (docs/contracts/author-reviews-v1.md).
 */
final class AuthorReviewsTest extends TestCase {

	/**
	 * Insert a review.
	 *
	 * @param array<string, mixed> $props Properties.
	 */
	private function review( array $props = array() ): Review {
		$r               = new Review();
		$r->origin       = Origin::LOCAL_SUBMISSION;
		$r->body         = 'Geheimer Text';
		$r->title        = 'Geheimer Titel';
		$r->rating_value = 4;
		$r->author_name  = 'Max Geheim';
		$r->author_email = 'max@example.test';
		$r->context_type = 'product';
		$r->context_id   = '42';
		$r->meta         = array( 'ip_hash' => 'abc', 'user_agent' => 'UA' );
		foreach ( $props as $k => $v ) {
			$r->$k = $v;
		}
		return Plugin::instance()->reviews()->insert( $r );
	}

	public function test_function_and_contract_version(): void {
		$this->assertTrue( function_exists( 'review_captain_get_reviews_by_author_v1' ) );
		$main = (string) file_get_contents( dirname( __DIR__, 3 ) . '/review-captain.php' );
		$this->assertStringContainsString( "define( 'REVIEW_CAPTAIN_CONTRACT_VERSION', '1.4.0' );", $main );
		$this->assertStringContainsString( "require_once REVIEW_CAPTAIN_DIR . 'src/functions.php';", $main );
	}

	public function test_by_email_lists_items_newest_first_without_personal_data(): void {
		$old = $this->review( array( 'created_at' => '2026-01-01 10:00:00' ) );
		$new = $this->review(
			array(
				'created_at'   => '2026-02-01 10:00:00',
				'rating_value' => null,
				'kind'         => Kind::TESTIMONIAL,
				'context_type' => null,
				'context_id'   => null,
			)
		);
		$this->review( array( 'author_email' => 'other@example.test' ) );

		$out = review_captain_get_reviews_by_author_v1( 'Max@Example.test ' );
		$this->assertSame( AuthorReviews::SCHEMA, $out['schema'] );
		$this->assertSame( 2, $out['total'] );
		$this->assertFalse( $out['truncated'] );
		$this->assertSame( array( $new->id, $old->id ), array_column( $out['items'], 'id' ) );

		$item = $out['items'][1];
		$this->assertSame( $old->uuid, $item['uuid'] );
		$this->assertSame( 'review', $item['kind'] );
		$this->assertSame( 'local', $item['platform'] );
		$this->assertSame( 4.0, $item['rating_value'] );
		$this->assertSame( 1.0, $item['rating_scale_min'] );
		$this->assertSame( 5.0, $item['rating_scale_max'] );
		$this->assertSame( 'product', $item['context_type'] );
		$this->assertSame( '42', $item['context_id'] );
		$this->assertSame( '2026-01-01 10:00:00', $item['created_at'] );
		$this->assertStringContainsString( 'page=review-captain-reviews', $item['admin_url'] );
		$this->assertStringContainsString( 'id=' . $old->id, $item['admin_url'] );
		$this->assertNull( $out['items'][0]['rating_value'], 'No stars stay null.' );
		$this->assertSame( 'testimonial', $out['items'][0]['kind'] );

		$json = (string) wp_json_encode( $out );
		foreach ( array( 'Geheim', 'max@example.test', 'ip_hash', 'UA', 'body', 'author_name', 'author_email', '"title"' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $json );
		}
	}

	public function test_user_id_and_email_find_each_other(): void {
		$by_account = $this->review( array( 'author_email' => null, 'author_user_id' => 7 ) );
		$by_mail    = $this->review( array( 'author_email' => 'user7@example.test' ) );
		$this->review( array( 'author_email' => null, 'author_user_id' => 8 ) );

		$ids = static fn( array $out ): array => array_map( 'intval', array_column( $out['items'], 'id' ) );
		$this->assertEqualsCanonicalizing( array( $by_account->id, $by_mail->id ), $ids( review_captain_get_reviews_by_author_v1( 7 ) ) );
		$this->assertEqualsCanonicalizing( array( $by_account->id, $by_mail->id ), $ids( review_captain_get_reviews_by_author_v1( '7' ) ) );
		$this->assertEqualsCanonicalizing( array( $by_account->id, $by_mail->id ), $ids( review_captain_get_reviews_by_author_v1( 'user7@example.test' ) ) );
	}

	public function test_invalid_person_returns_empty_list(): void {
		$this->review();
		foreach ( array( 0, -3, '', 'not-an-address', '0' ) as $who ) {
			$out = review_captain_get_reviews_by_author_v1( $who );
			$this->assertSame( 0, $out['total'] );
			$this->assertSame( array(), $out['items'] );
		}
	}

	public function test_filters_and_limit_clamp(): void {
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->review( array( 'created_at' => '2026-03-0' . $i . ' 00:00:00' ) );
		}
		$approved = $this->review( array( 'created_at' => '2026-04-01 00:00:00' ) );
		Plugin::instance()->reviews()->change_status( (int) $approved->id, ReviewStatus::APPROVED );

		$out = review_captain_get_reviews_by_author_v1( 'max@example.test', array( 'limit' => 2 ) );
		$this->assertSame( 4, $out['total'] );
		$this->assertTrue( $out['truncated'] );
		$this->assertCount( 2, $out['items'] );
		$this->assertCount( 1, review_captain_get_reviews_by_author_v1( 'max@example.test', array( 'limit' => 0 ) )['items'] );
		$this->assertCount( 4, review_captain_get_reviews_by_author_v1( 'max@example.test', array( 'limit' => 5000 ) )['items'] );

		$only = review_captain_get_reviews_by_author_v1( 'max@example.test', array( 'status' => array( 'approved', 'bogus' ) ) );
		$this->assertSame( array( $approved->id ), array_column( $only['items'], 'id' ) );
		$this->assertSame( 'approved', $only['items'][0]['status'] );
		$this->assertSame( 4, review_captain_get_reviews_by_author_v1( 'max@example.test', array( 'status' => 'bogus' ) )['total'], 'Unknown statuses are ignored.' );
		$this->assertSame( 0, review_captain_get_reviews_by_author_v1( 'max@example.test', array( 'kind' => 'testimonial' ) )['total'] );
		$this->assertSame( 4, review_captain_get_reviews_by_author_v1( 'max@example.test', array( 'kind' => 'bogus' ) )['total'] );
	}

	public function test_schema_v6_indexes_author_user_id(): void {
		$this->assertGreaterThanOrEqual( 6, Schema::VERSION );
		$this->assertStringContainsString( 'KEY author_user_id (author_user_id)', Schema::definitions()['reviews'] );
		$this->assertArrayHasKey( 6, Migrator::steps() );
		Migrator::run( 5, 6 );
		Migrator::run( 5, 6 );
		$this->assertSame( Platform::LOCAL, $this->review()->platform );
	}
}
