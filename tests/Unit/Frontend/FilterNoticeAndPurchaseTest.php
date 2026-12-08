<?php
/**
 * SET-RC-03 (owner decision E3) and SET-RC-32 (owner decision E6), 24.11.2026.
 *
 * Minimal WooCommerce stand-ins (wc_get_orders and order/item objects) live in the global
 * namespace; without orders registered in $GLOBALS['rc_test_wc_orders'] they find nothing.
 */

declare(strict_types=1);

namespace {
	if ( ! function_exists( 'wc_get_orders' ) ) {
		/**
		 * Test stand-in: orders of $args['customer_id'], newest first.
		 *
		 * @param array<string, mixed> $args Query.
		 * @return list<object>
		 */
		function wc_get_orders( $args ) {
			$GLOBALS['rc_test_wc_queries'][] = $args;
			return $GLOBALS['rc_test_wc_orders'][ (int) ( $args['customer_id'] ?? 0 ) ] ?? array();
		}
	}

	/**
	 * Test stand-in for WC_Order.
	 */
	final class RC_Test_WC_Order {
		/**
		 * @param list<RC_Test_WC_Item> $items Items.
		 * @param int                   $paid  Paid timestamp.
		 * @param int                   $id    Order ID.
		 */
		public function __construct( private array $items, private int $paid, private int $id = 0 ) {}
		public function get_id(): int {
			return $this->id;
		}
		public function get_items(): array {
			return $this->items;
		}
		public function get_date_paid(): \DateTimeImmutable {
			return ( new \DateTimeImmutable() )->setTimestamp( $this->paid );
		}
	}

	/**
	 * Test stand-in for WC_Order_Item_Product.
	 */
	final class RC_Test_WC_Item {
		public function __construct( private int $product, private int $variation = 0, private int $id = 0 ) {}
		public function get_id(): int {
			return $this->id;
		}
		public function get_product_id(): int {
			return $this->product;
		}
		public function get_variation_id(): int {
			return $this->variation;
		}
	}
}

namespace ReviewCaptain\Tests\Unit\Frontend {

	use ReviewCaptain\Admin\ConfigTransfer;
	use ReviewCaptain\Domain\Platform;
	use ReviewCaptain\Domain\Verification;
	use ReviewCaptain\Frontend\FormHandler;
	use ReviewCaptain\Frontend\PurchaseGate;
	use ReviewCaptain\Plugin;
	use ReviewCaptain\Settings\Settings;
	use ReviewCaptain\Tests\Unit\M7\M7TestCase;
	use ReviewCaptain\Widgets\WidgetDefinition;

	final class FilterNoticeAndPurchaseTest extends M7TestCase {

		protected function setUp(): void {
			parent::setUp();
			update_option( 'admin_email', 'admin@example.test' );
			$GLOBALS['rc_test_wc_orders']  = array();
			$GLOBALS['rc_test_wc_queries'] = array();
		}

		protected function tearDown(): void {
			$GLOBALS['rc_test_wc_orders'] = array();
			parent::tearDown();
		}

		// ------------------------------------------------------------ settings

		public function test_defaults_sanitize_export_and_reset(): void {
			$s = new Settings();
			$this->assertTrue( $s->get( 'display', 'allow_min_rating' ) );
			$this->assertSame( '', $s->get( 'display', 'filter_notice' ) );
			$this->assertFalse( $s->get( 'submissions', 'require_purchase' ) );
			$this->assertSame( 0, $s->get( 'submissions', 'purchase_max_age_days' ) );

			$out = $s->sanitize(
				array(
					'display'     => array( 'filter_notice' => '<b>Nur</b> ' . str_repeat( 'x', 400 ) ),
					'submissions' => array( 'purchase_max_age_days' => 99999 ),
				)
			);
			$this->assertStringNotContainsString( '<b>', $out['display']['filter_notice'] );
			$this->assertSame( 300, mb_strlen( $out['display']['filter_notice'] ) );
			$this->assertSame( 3650, $out['submissions']['purchase_max_age_days'] );
			$low = $s->sanitize( array( 'submissions' => array( 'purchase_max_age_days' => -3 ) ) );
			$this->assertGreaterThanOrEqual( 0, $low['submissions']['purchase_max_age_days'] );

			$this->enable(
				array(
					'display'     => array( 'allow_min_rating' => false, 'filter_notice' => 'Gefiltert ab {stars}' ),
					'submissions' => array( 'require_purchase' => true, 'purchase_max_age_days' => 30 ),
				)
			);
			$doc = ( new ConfigTransfer( Plugin::instance()->settings() ) )->export();
			$this->assertFalse( $doc['settings']['display']['allow_min_rating'] );
			$this->assertSame( 'Gefiltert ab {stars}', $doc['settings']['display']['filter_notice'] );
			$this->assertTrue( $doc['settings']['submissions']['require_purchase'] );
			$this->assertSame( 30, $doc['settings']['submissions']['purchase_max_age_days'] );

			$settings = Plugin::instance()->settings();
			$settings->reset( array( 'display', 'submissions' ) );
			$settings->flush();
			$this->assertTrue( $settings->get( 'display', 'allow_min_rating' ) );
			$this->assertSame( '', $settings->get( 'display', 'filter_notice' ) );
			$this->assertFalse( $settings->get( 'submissions', 'require_purchase' ) );
			$this->assertSame( 0, $settings->get( 'submissions', 'purchase_max_age_days' ) );
		}

		// ------------------------------------------------------------ SET-RC-03

		public function test_filter_notice_shown_and_summary_over_all_reviews(): void {
			$this->review( array( 'rating_value' => 5.0 ) );
			$this->review( array( 'rating_value' => 5.0 ) );
			$this->review( array( 'rating_value' => 2.0 ) );

			$plain = $this->shortcode( array( 'v' => '1' ) );
			$this->assertStringNotContainsString( 'rc-filter-notice', $plain, 'no filter, no notice' );

			$out = $this->shortcode( array( 'min_rating' => '4' ) );
			$this->assertStringContainsString( '<p class="rc-filter-notice">Only reviews with 4 stars or more are shown.</p>', $out );
			$this->assertSame( 2, substr_count( $out, '<article' ) );
			$this->assertStringContainsString( 'This website: 4 out of 5 (3 reviews)', $out, 'summary unaffected by the star filter' );
			$this->assertLessThan( strpos( $out, 'rc-widget__items' ), strpos( $out, 'rc-filter-notice' ), 'notice above the cards' );

			$this->assertStringContainsString( 'with 4,5 stars or more', $this->shortcode( array( 'min_rating' => '4.5' ) ) );
			$this->assertStringNotContainsString( 'rc-filter-notice', $this->shortcode( array( 'min_rating' => '1' ) ), '1 star = everything' );
		}

		public function test_filter_notice_for_platform_custom_text_and_public_text_filter(): void {
			$this->review( array( 'platform' => Platform::GOOGLE, 'rating_value' => 4.0 ) );
			$this->assertStringContainsString( 'Only reviews from Google are shown.', $this->shortcode( array( 'platform' => 'google' ) ) );
			$this->assertStringContainsString( 'Only reviews from Google with 3 stars or more are shown.', $this->shortcode( array( 'platform' => 'google', 'min_rating' => '3' ) ) );

			$this->enable( array( 'display' => array( 'filter_notice' => 'Auswahl: {platform}, ab {stars} Sternen' ) ) );
			$this->assertStringContainsString( 'Auswahl: Google, ab 1 Sternen', $this->shortcode( array( 'platform' => 'google' ) ) );
			$this->assertStringContainsString( 'Auswahl: all platforms, ab 4 Sternen', $this->shortcode( array( 'min_rating' => '4' ) ) );

			add_filter(
				'review_captain_public_text',
				static fn( string $text, string $id ): string => 'display.filter_notice' === $id ? '<i>Gefiltert</i> {stars}' : $text,
				10,
				2
			);
			$out = $this->shortcode( array( 'min_rating' => '4' ) );
			$this->assertStringContainsString( '&lt;i&gt;Gefiltert&lt;/i&gt; 4', $out, 'filter wins, output escaped' );
		}

		public function test_switch_off_ignores_min_rating_everywhere(): void {
			$this->review( array( 'rating_value' => 5.0 ) );
			$this->review( array( 'rating_value' => 2.0 ) );
			$this->enable( array( 'display' => array( 'allow_min_rating' => false ) ) );

			$out = $this->shortcode( array( 'min_rating' => '4' ) );
			$this->assertSame( 2, substr_count( $out, '<article' ), 'shortcode ignores min_rating' );
			$this->assertStringNotContainsString( 'rc-filter-notice', $out );

			$block = WidgetDefinition::from_block_attributes( array( 'minRating' => 4 ) );
			$this->assertNull( $block->min_rating, 'block (and Elementor, which maps to the same attributes) ignore it' );
			$this->assertContains( 'min_rating_disabled', $block->notices );
			$this->assertArrayNotHasKey( 'min_normalized', $block->query_args() );

			add_filter( 'review_captain_allow_min_rating', '__return_true' );
			$this->assertSame( 4.0, WidgetDefinition::from_atts( array( 'min_rating' => '4' ) )->min_rating, 'filter wins over the setting' );
		}

		// ------------------------------------------------------------ SET-RC-32

		/**
		 * Register a paid order of user 7 for a product.
		 *
		 * @param int $product  Product ID.
		 * @param int $days_ago Paid this many days ago.
		 */
		private function order( int $product, int $days_ago = 2 ): void {
			$GLOBALS['rc_test_wc_orders'][7][] = new \RC_Test_WC_Order( array( new \RC_Test_WC_Item( 99 ), new \RC_Test_WC_Item( $product ) ), time() - $days_ago * DAY_IN_SECONDS );
		}

		public function test_off_by_default_keeps_unverified_form(): void {
			$this->assertStringContainsString( 'name="rc_rating"', $this->module->shortcode_form( array( 'context_type' => 'product', 'context_id' => '42' ) ) );
			$result = $this->form()->process( $this->form_post( array(), 'product', '42' ) );
			$this->assertTrue( $result['ok'] );
			$this->assertSame( Verification::UNVERIFIED, $result['review']->verification );
		}

		public function test_require_purchase_blocks_guests_and_non_buyers_with_message(): void {
			$this->enable( array( 'submissions' => array( 'require_purchase' => true ) ) );

			$form = $this->module->shortcode_form( array( 'context_type' => 'product', 'context_id' => '42' ) );
			$this->assertStringNotContainsString( '<form', $form );
			$this->assertStringContainsString( 'rc-form--disabled', $form );
			$this->assertStringContainsString( 'log in with your customer account', $form );

			$before = $this->rows( 'reviews' );
			$result = $this->form()->process( $this->form_post( array(), 'product', '42' ) );
			$this->assertFalse( $result['ok'] );
			$this->assertSame( array( 'purchase_login' ), $result['errors'] );
			$this->assertStringContainsString( 'rc_error=purchase_login', $result['redirect'] );
			$this->assertSame( $before, $this->rows( 'reviews' ), 'nothing stored, nothing dropped silently' );

			\RC_Test_State::$user_id = 7;
			$this->order( 41 );
			$form = $this->module->shortcode_form( array( 'context_type' => 'product', 'context_id' => '42' ) );
			$this->assertStringContainsString( 'no confirmed purchase', $form, 'logged in, but bought another product' );
			$result = $this->form()->process( $this->form_post( array(), 'product', '42' ) );
			$this->assertSame( array( 'purchase_required' ), $result['errors'] );

			$this->assertStringContainsString( 'no confirmed purchase', $this->module->shortcode_form( array() ), 'form without product only via invitation' );
			$this->assertSame( $before, $this->rows( 'reviews' ) );
		}

		public function test_require_purchase_accepts_buyer_and_marks_purchase_verified(): void {
			$this->enable( array( 'submissions' => array( 'require_purchase' => true ) ) );
			\RC_Test_State::$user_id = 7;
			$this->order( 42 );

			$form = $this->module->shortcode_form( array( 'context_type' => 'product', 'context_id' => '42' ) );
			$this->assertStringContainsString( 'name="rc_rating"', $form );
			$this->assertStringContainsString( '“Verified purchase”', $form, 'verification notice names the confirmed level' );

			$result = $this->form()->process( $this->form_post( array(), 'product', '42' ) );
			$this->assertTrue( $result['ok'] );
			$stored = Plugin::instance()->reviews()->find( (int) $result['review']->id );
			$this->assertSame( Verification::PURCHASE_VERIFIED, $stored->verification );
			$this->assertSame( 'woocommerce', $stored->meta['verification_source'] );
			$this->assertSame( 7, $GLOBALS['rc_test_wc_queries'][0]['customer_id'] );
			$this->assertNotEmpty( $GLOBALS['rc_test_wc_queries'][0]['status'], 'paid statuses only' );
		}

		public function test_purchase_age_limit(): void {
			$this->enable( array( 'submissions' => array( 'require_purchase' => true, 'purchase_max_age_days' => 30 ) ) );
			\RC_Test_State::$user_id = 7;
			$this->order( 42, 40 );

			$form = $this->module->shortcode_form( array( 'context_type' => 'product', 'context_id' => '42' ) );
			$this->assertStringNotContainsString( '<form', $form );
			$this->assertStringContainsString( 'only possible here up to 30 days after the purchase', $form );
			$result = $this->form()->process( $this->form_post( array(), 'product', '42' ) );
			$this->assertSame( array( 'purchase_too_old' ), $result['errors'] );

			$GLOBALS['rc_test_wc_orders'] = array();
			$this->order( 42, 10 );
			$this->assertTrue( $this->form()->process( $this->form_post( array( 'rc_email' => 'neu@example.test' ), 'product', '42' ) )['ok'] );

			$this->enable( array( 'submissions' => array( 'purchase_max_age_days' => 0 ) ) );
			$GLOBALS['rc_test_wc_orders'] = array();
			$this->order( 42, 2000 );
			$this->assertTrue( ( new PurchaseGate( Plugin::instance() ) )->check( 'product', '42' )['ok'], '0 = unlimited' );
		}

		public function test_invitation_link_via_trusted_source_filter(): void {
			$this->enable( array( 'submissions' => array( 'require_purchase' => true, 'purchase_max_age_days' => 30 ) ) );
			add_filter(
				'review_captain_purchase_proof',
				static function ( $proof, array $context ) {
					if ( 'tok-123' === $context['invite'] ) {
						return array( 'level' => 'attendance_confirmed', 'confirmed_at' => time() - DAY_IN_SECONDS, 'source' => 'invitation' );
					}
					if ( 'tok-forged' === $context['invite'] ) {
						return array( 'level' => 'unverified' );
					}
					if ( 'tok-nodate' === $context['invite'] ) {
						return array( 'level' => 'purchase_verified' );
					}
					return $proof;
				},
				10,
				2
			);

			$_GET[ PurchaseGate::INVITE_FIELD ] = 'tok-123';
			$form                              = $this->module->shortcode_form( array( 'context_type' => 'event', 'context_id' => 'e1' ) );
			$this->assertStringContainsString( 'name="rc_invite" value="tok-123"', $form );

			$result = $this->form()->process( $this->form_post( array( 'rc_invite' => 'tok-123' ), 'event', 'e1' ) );
			$this->assertTrue( $result['ok'] );
			$this->assertSame( Verification::ATTENDANCE_CONFIRMED, Plugin::instance()->reviews()->find( (int) $result['review']->id )->verification );

			$forged = $this->form()->process( $this->form_post( array( 'rc_invite' => 'tok-forged', 'rc_email' => 'b@example.test' ), 'event', 'e1' ) );
			$this->assertSame( array( 'purchase_required' ), $forged['errors'], 'only purchase/attendance levels count' );
			$nodate = $this->form()->process( $this->form_post( array( 'rc_invite' => 'tok-nodate', 'rc_email' => 'c@example.test' ), 'event', 'e1' ) );
			$this->assertSame( array( 'purchase_required' ), $nodate['errors'], 'an age limit needs a purchase date' );
			$this->assertSame( '', PurchaseGate::invite_token( array( 'rc_invite' => '<script>' ) ) );
		}

		public function test_purchase_proof_counts_once_per_order_line_item(): void {
			$this->enable( array( 'submissions' => array( 'require_purchase' => true ) ) );
			\RC_Test_State::$user_id = 7;
			$GLOBALS['rc_test_wc_orders'][7][] = new \RC_Test_WC_Order( array( new \RC_Test_WC_Item( 42, 0, 9001 ), new \RC_Test_WC_Item( 43, 0, 9002 ) ), time() - DAY_IN_SECONDS, 501 );

			$proof = PurchaseGate::woocommerce_proof( 7, 42 );
			$this->assertSame( 'wc-order:501:9001', $proof['reference'] );

			$post  = $this->form_post( array(), 'product', '42' );
			$first = $this->form()->process( $post );
			$this->assertTrue( $first['ok'] );
			$stored = Plugin::instance()->reviews()->find( (int) $first['review']->id );
			$check  = ( new PurchaseGate( Plugin::instance() ) )->check( 'product', '42' );
			$this->assertSame( FormHandler::proof_key( $check, 'product', '42' ), $stored->submission_key );
			$rows = $this->rows( 'reviews' );

			$second = $this->form()->process(
				$this->form_post(
					array(
						'rc_name'  => 'Jemand anders',
						'rc_email' => 'anders@example.test',
						'rc_body'  => 'Noch eine Bewertung für denselben Kauf, diesmal mit anderem Namen.',
					),
					'product',
					'42'
				)
			);
			$this->assertFalse( $second['ok'] );
			$this->assertSame( array( 'duplicate' ), $second['errors'], 'the same order line item counts once' );
			$this->assertSame( $rows, $this->rows( 'reviews' ) );

			$resent = $this->form()->process( $post );
			$this->assertTrue( $resent['ok'], 'a resent identical form is answered like the first request' );
			$this->assertSame( $first['review']->id, $resent['review']->id );
			$this->assertSame( $rows, $this->rows( 'reviews' ) );

			$this->assertTrue( $this->form()->process( $this->form_post( array(), 'product', '43' ) )['ok'], 'another line item of the order' );

			array_unshift( $GLOBALS['rc_test_wc_orders'][7], new \RC_Test_WC_Order( array( new \RC_Test_WC_Item( 42, 0, 9100 ) ), time() - 3600, 502 ) );
			$again = $this->form()->process( $this->form_post( array( 'rc_body' => 'Zweiter Kauf, wieder sehr zufrieden mit dem Produkt.' ), 'product', '42' ) );
			$this->assertTrue( $again['ok'], 'a new order of the product allows one more review' );
		}

		public function test_filter_proof_reference_binds_review_once(): void {
			$this->enable( array( 'submissions' => array( 'require_purchase' => true ) ) );
			add_filter(
				'review_captain_purchase_proof',
				static function ( $proof, array $context ) {
					$refs = array( 'tok-a' => 'booking-1', 'tok-b' => 'booking-1', 'tok-c' => '' );
					if ( isset( $refs[ $context['invite'] ] ) ) {
						return array( 'level' => 'attendance_confirmed', 'source' => 'invitation', 'reference' => $refs[ $context['invite'] ] );
					}
					return $proof;
				},
				10,
				2
			);

			$this->assertTrue( $this->form()->process( $this->form_post( array( 'rc_invite' => 'tok-a' ), 'event', 'e1' ) )['ok'] );
			$dup = $this->form()->process( $this->form_post( array( 'rc_invite' => 'tok-b', 'rc_email' => 'b@example.test', 'rc_rating' => '5' ), 'event', 'e1' ) );
			$this->assertSame( array( 'duplicate' ), $dup['errors'], 'same booking, other token' );

			$this->assertTrue( $this->form()->process( $this->form_post( array( 'rc_invite' => 'tok-c' ), 'event', 'e1' ) )['ok'], 'no reference: bound to the invitation' );
			$dup = $this->form()->process( $this->form_post( array( 'rc_invite' => 'tok-c', 'rc_email' => 'c@example.test', 'rc_rating' => '2' ), 'event', 'e1' ) );
			$this->assertSame( array( 'duplicate' ), $dup['errors'] );
		}

		public function test_auto_approve_filter_only_for_confirmed_buyers_and_holds_still_win(): void {
			// SET-RC-35 (owner decision 08.12.2026): Pro may publish confirmed buyers at once.
			$asked = array();
			add_filter(
				'review_captain_submission_auto_approve',
				static function ( $approve, $review ) use ( &$asked ) {
					$asked[] = $review->verification;
					return true;
				},
				10,
				2
			);

			$plain = $this->form()->process( $this->form_post( array(), 'product', '42' ) );
			$this->assertTrue( $plain['ok'] );
			$this->assertSame( 'pending', Plugin::instance()->reviews()->find( (int) $plain['review']->id )->status->value, 'unverified reviews are never released' );
			$this->assertSame( array(), $asked, 'filter is not asked without a confirmed purchase' );

			$this->enable( array( 'submissions' => array( 'require_purchase' => true, 'hold_links' => true ) ) );
			\RC_Test_State::$user_id = 7;
			$this->order( 42 );
			$buyer = $this->form()->process( $this->form_post( array( 'rc_rating' => '1', 'rc_email' => 'k1@example.test' ), 'product', '42' ) );
			$this->assertTrue( $buyer['ok'] );
			$this->assertSame( 'approved', Plugin::instance()->reviews()->find( (int) $buyer['review']->id )->status->value, 'any star rating' );
			$this->assertSame( array( Verification::PURCHASE_VERIFIED ), $asked );

			$GLOBALS['rc_test_wc_orders'] = array();
			$this->order( 43 );
			$held = $this->form()->process( $this->form_post( array( 'rc_email' => 'k2@example.test', 'rc_body' => 'Mehr unter https://example.test/x – sehr gut, gerne wieder.' ), 'product', '43' ) );
			$this->assertTrue( $held['ok'] );
			$this->assertSame( 'pending', Plugin::instance()->reviews()->find( (int) $held['review']->id )->status->value, 'moderation rules still hold' );
		}

		public function test_messages_exist_for_all_codes(): void {
			foreach ( PurchaseGate::CODES as $code ) {
				$this->assertNotSame( '', FormHandler::error_message( $code ), $code );
			}
		}
	}
}
