<?php
declare(strict_types=1);

namespace ReviewCaptain\Tests\Unit\M7;

use ReviewCaptain\Frontend\FormHandler;
use ReviewCaptain\Plugin;

/**
 * RC-123: one form rates several contexts (signed context_ids), one review per context and no
 * double reviews per author + context (UNIQUE submission_key).
 */
final class MultiProductFormTest extends M7TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->enable( array( 'submissions' => array( 'multi_product_enabled' => true ) ) );
	}

	/**
	 * @param array<string, array<string, string>> $items Items.
	 * @param list<string>                         $ids   Signed IDs.
	 */
	private function multi( array $items, array $ids = array( '11', '12', '13' ), array $o = array() ): array {
		return $this->form()->process(
			$this->form_post(
				$o + array(
					'rc_context_ids'     => implode( ',', $ids ),
					'rc_context_ids_sig' => FormHandler::sign_context_list( 'product', $ids ),
					'rc_items'           => $items,
					'rc_rating'          => '',
					'rc_body'            => '',
				),
				'product',
				''
			)
		);
	}

	private function item( string $rating ): array {
		return array(
			'rating' => $rating,
			'body'   => 'Produkt entspricht der Beschreibung, gute Qualität.',
		);
	}

	public function test_form_renders_one_fieldset_per_signed_context(): void {
		$html = $this->module->shortcode_form( array( 'v' => '1', 'context_type' => 'product', 'context_ids' => '11, 12,bad id,11' ) );
		$this->assertStringContainsString( 'name="rc_items[11][rating]"', $html );
		$this->assertStringContainsString( 'name="rc_items[12][body]"', $html );
		$this->assertStringNotContainsString( 'name="rc_rating"', $html );
		$this->assertStringContainsString( 'name="rc_context_ids" value="11,12"', $html );
		$this->assertStringContainsString( 'value="' . FormHandler::sign_context_list( 'product', array( '11', '12' ) ) . '"', $html );
	}

	public function test_each_rated_context_gets_one_review_unrated_are_skipped(): void {
		$res = $this->multi( array( '11' => $this->item( '5' ), '13' => $this->item( '3' ) ) );
		$this->assertTrue( $res['ok'], implode( ',', $res['errors'] ) );
		$this->assertCount( 2, $res['reviews'] );
		$this->assertSame( array( '11', '13' ), array_map( static fn( $r ) => $r->context_id, $res['reviews'] ) );
		$this->assertSame( 'product', $res['reviews'][0]->context_type );
		$this->assertNotNull( $res['reviews'][0]->submission_key );
		$this->assertStringNotContainsString( 'carla', (string) $res['reviews'][0]->submission_key );
	}

	public function test_no_double_review_per_author_and_context(): void {
		$this->multi( array( '11' => $this->item( '5' ) ) );
		$_SERVER['REMOTE_ADDR'] = '198.51.100.20';
		$again = $this->multi( array( '11' => $this->item( '1' ), '12' => $this->item( '4' ) ) );
		$this->assertTrue( $again['ok'] );
		$this->assertCount( 1, $again['reviews'], 'only the new context is saved' );
		$_SERVER['REMOTE_ADDR'] = '198.51.100.21';
		$only_dup = $this->multi( array( '11' => $this->item( '2' ) ), array( '11', '12', '13' ), array( 'rc_email' => 'CARLA@example.test' ) );
		$this->assertSame( array( 'duplicate' ), $only_dup['errors'], 'e-mail case does not matter' );
		$this->assertSame( 2, $this->rows( 'reviews' ) );

		// The single-context form obeys the same rule while the feature is on.
		$_SERVER['REMOTE_ADDR'] = '198.51.100.22';
		$single = $this->form()->process( $this->form_post( array(), 'product', '12' ) );
		$this->assertSame( array( 'duplicate' ), $single['errors'] );
	}

	public function test_tampered_list_and_invalid_items_are_rejected(): void {
		$tampered = $this->form()->process(
			$this->form_post(
				array(
					'rc_context_ids'     => '11,99',
					'rc_context_ids_sig' => FormHandler::sign_context_list( 'product', array( '11', '12' ) ),
					'rc_items'           => array( '99' => $this->item( '5' ) ),
				),
				'product',
				''
			)
		);
		$this->assertSame( array( 'context' ), $tampered['errors'] );
		$this->assertSame( array( 'items_empty' ), $this->multi( array() )['errors'] );
		$this->assertSame( array( 'item_rating' ), $this->multi( array( '11' => $this->item( '9' ) ) )['errors'] );
		$this->assertSame( array( 'item_body_short' ), $this->multi( array( '11' => array( 'rating' => '4', 'body' => 'kurz' ) ) )['errors'] );
		$foreign = $this->multi( array( '77' => $this->item( '5' ) ) );
		$this->assertSame( array( 'items_empty' ), $foreign['errors'], 'items outside the signed list are ignored' );
		$this->assertSame( 0, $this->rows( 'reviews' ) );
	}

	public function test_anonymisation_clears_the_submission_key(): void {
		$res = $this->multi( array( '11' => $this->item( '5' ) ) );
		( new \ReviewCaptain\Privacy\PersonalData( Plugin::instance()->reviews(), Plugin::instance()->settings() ) )->erase( 'carla@example.test' );
		$this->assertNull( Plugin::instance()->reviews()->find( (int) $res['reviews'][0]->id )->submission_key );
	}

	public function test_draft_keeps_item_ratings_and_texts_and_marks_failed_items(): void {
		$res = $this->multi(
			array(
				'11' => $this->item( '5' ),
				'12' => array( 'rating' => '', 'body' => 'Ohne Sterne, aber mit genug Text für die Prüfung.' ),
				'13' => array( 'rating' => '2', 'body' => 'kurz' ),
				'99' => $this->item( '4' ),
			),
			array( '11', '12', '13' ),
			array( 'rc_consent' => '' )
		);
		$this->assertFalse( $res['ok'] );
		$this->assertSame( array( 'item_rating', 'item_body_short', 'consent' ), $res['errors'] );
		parse_str( (string) parse_url( strtok( $res['redirect'], '#' ), PHP_URL_QUERY ), $query );
		$draft = get_transient( 'review_captain_draft_' . $query['rc_draft'] );
		$this->assertSame( array( '11', '12', '13' ), array_map( 'strval', array_keys( $draft['items'] ) ), 'only signed contexts are kept' );

		$_GET = $query;
		$html = $this->module->shortcode_form( array( 'v' => '1', 'context_type' => 'product', 'context_ids' => '11,12,13' ) );
		$this->assertMatchesRegularExpression( '/name="rc_items\[11\]\[rating\]" value="5" checked=/', $html, 'stars kept (R7-17)' );
		$this->assertMatchesRegularExpression( '/name="rc_items\[13\]\[rating\]" value="2" checked=/', $html );
		$this->assertStringContainsString( '>Produkt entspricht der Beschreibung, gute Qualität.</textarea>', $html );
		$this->assertStringContainsString( '>kurz</textarea>', $html );

		// R7-22: the error codes are shown at the positions they refer to.
		$this->assertStringContainsString( 'aria-invalid="true" aria-describedby="rc-form-1-item-12-rating-error"', $html );
		$this->assertStringContainsString( 'id="rc-form-1-item-12-rating-error"', $html );
		$this->assertStringContainsString( 'aria-invalid="true" aria-describedby="rc-form-1-item-13-body-error"', $html );
		$this->assertStringNotContainsString( 'rc-form-1-item-11-body-error', $html );
		$this->assertStringNotContainsString( 'rc-form-1-items-error', $html, 'marked per item, no extra group message' );

		$_GET = array(
			'rc_form'  => '2', // Second form on this page.
			'rc_error' => 'items_empty',
		);
		$html = $this->module->shortcode_form( array( 'v' => '1', 'context_type' => 'product', 'context_ids' => '11,12' ) );
		$this->assertStringContainsString( 'id="rc-form-2-items-error"', $html );
		$this->assertStringContainsString( 'Please review at least one product.</p>', $html );
	}

	public function test_draft_items_are_bounded_and_sanitised(): void {
		$items = FormHandler::draft_items(
			array(
				'11' => array( 'rating' => '9', 'body' => '<b>Text</b> ' . str_repeat( 'x', 50 ) ),
				'12' => array( 'rating' => '', 'body' => '  ' ),
				'13' => 'kein Array',
			),
			array( '11', '12', '13', 'bad id' ),
			20
		);
		$this->assertSame( array( '11' => array( 'rating' => '', 'body' => 'Text xxxxxxxxxxxxxxx' ) ), $items );
		$this->assertSame( array(), FormHandler::draft_items( 'nichts', array( '11' ), 20 ) );
	}
}
