<?php
declare(strict_types=1);

namespace ReviewCaptain\Tests\Unit\Frontend;

use ReviewCaptain\Frontend\FormHandler;
use ReviewCaptain\Frontend\PurchaseGate;
use ReviewCaptain\Frontend\RequestResponse;
use ReviewCaptain\Security\PowCaptcha;
use ReviewCaptain\Tests\Unit\M7\M7TestCase;

/**
 * R7-05: the field table of the form contract (docs/contracts/widget-v1.md §2 „Felder“) names
 * exactly the fields the form renders and FormHandler reads, plus action and nonce of the code.
 */
final class FormContractTest extends M7TestCase {

	private static function doc(): string {
		return (string) file_get_contents( dirname( __DIR__, 3 ) . '/docs/contracts/widget-v1.md' );
	}

	/**
	 * Field names from the first column of the table under „### Felder“ in §2.
	 *
	 * @return list<string>
	 */
	private static function documented_fields(): array {
		$doc     = self::doc();
		$section = substr( $doc, (int) strpos( $doc, '## 2. Formular' ) );
		$section = substr( $section, (int) strpos( $section, "### Felder\n" ) );
		$section = substr( $section, 0, (int) strpos( $section, '### Verarbeitung' ) );
		preg_match_all( '/^\| `([^`]+)` \|/m', $section, $m );
		return $m[1];
	}

	/**
	 * Normalised field names in rendered HTML (rc_items[12][body] → rc_items[<id>][body]).
	 *
	 * @param string $html HTML.
	 * @return list<string>
	 */
	private static function names( string $html ): array {
		preg_match_all( '/<(?:input|textarea|select|button)\b[^>]*\bname="([^"]+)"/', $html, $m );
		return array_map( static fn( string $n ): string => (string) preg_replace( '/^rc_items\[[^\]]+\]/', 'rc_items[<id>]', $n ), $m[1] );
	}

	public function test_table_lists_every_rendered_and_read_field_and_nothing_else(): void {
		$this->enable(
			array(
				'submissions' => array(
					'photos_enabled'        => true,
					'honeypot'              => true,
					'captcha_provider'      => PowCaptcha::PROVIDER,
					'require_purchase'      => true,
					'multi_product_enabled' => true,
				),
			)
		);
		add_filter(
			'review_captain_purchase_proof',
			static fn() => array(
				'level'  => 'purchase_verified',
				'source' => 'invitation',
			)
		);
		$_GET = array(
			PurchaseGate::INVITE_FIELD => 'invite-token.1',
			RequestResponse::FIELD     => 'req-token.abc',
		);
		$single = $this->module->shortcode_form( array( 'v' => '1' ) );
		$multi  = $this->module->shortcode_form( array( 'v' => '1', 'context_type' => 'product', 'context_ids' => '11,12' ) );
		$this->assertStringContainsString( '<form', $single );
		$this->assertStringContainsString( '<form', $multi );
		$rendered = array_unique( array_merge( self::names( $single ), self::names( $multi ) ) );

		// Keys FormHandler reads from the POST data (literal keys and field constants).
		$src = (string) file_get_contents( dirname( __DIR__, 3 ) . '/src/Frontend/FormHandler.php' );
		preg_match_all( '/\$post\[\s*\'([a-z_]+)\'\s*\]/', $src, $m );
		$read = array_merge(
			$m[1],
			array( FormHandler::NONCE_FIELD, FormHandler::HONEYPOT_FIELD, PowCaptcha::FIELD, PurchaseGate::INVITE_FIELD, RequestResponse::FIELD, 'rc_photo', 'action' )
		);
		$read = array_map( static fn( string $n ): string => 'rc_items' === $n ? 'rc_items[<id>][rating]' : $n, $read );
		$read[] = 'rc_items[<id>][body]';

		$code = array_values( array_unique( array_merge( $rendered, $read ) ) );
		$doc  = self::documented_fields();
		sort( $code );
		sort( $doc );
		$this->assertSame( $code, $doc, 'docs/contracts/widget-v1.md §2 Felder vs. form/FormHandler' );
	}

	public function test_action_nonce_and_limits_match_the_code(): void {
		$doc = self::doc();
		$this->assertStringContainsString( '| `action` | hidden | ja | `' . FormHandler::ACTION . '`', $doc );
		$this->assertStringContainsString( "wp_nonce_field( '" . FormHandler::NONCE_ACTION . "', '" . FormHandler::NONCE_FIELD . "', false )", $doc );
		$this->assertStringContainsString( 'admin_post_nopriv_' . FormHandler::ACTION . '`', $doc );
		$this->assertStringContainsString( '| `rc_title` | Text ≤ 150 |', $doc );
		$this->assertStringContainsString( '| `rc_name` | Text ≤ 100 |', $doc );
		$this->assertStringContainsString( '| `rc_email` | E-Mail ≤ 191 |', $doc );
		$template = (string) file_get_contents( dirname( __DIR__, 3 ) . '/templates/review-form.php' );
		$this->assertStringContainsString( 'name="rc_title" maxlength="150"', $template );
		$this->assertStringContainsString( 'name="rc_name" required maxlength="100"', $template );
		$this->assertStringContainsString( 'name="rc_email" required maxlength="191"', $template );
		foreach ( array( 'rc_author_name', 'rc_author_email', 'rc_consent_publish', 'review_captain_submit_review' ) as $stale ) {
			$this->assertStringNotContainsString( '`' . $stale . '` |', $doc, $stale );
		}
	}
}
