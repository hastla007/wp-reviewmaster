<?php
declare(strict_types=1);

namespace ReviewCaptain\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use ReviewCaptain\Domain\Review;
use ReviewCaptain\Install\Schema;

/**
 * R7-08: the columns of {prefix}review_captain_reviews (Schema::definitions()), the properties of
 * docs/contracts/schema/review.v1.json and the field list of review-schema-v1.md stay identical.
 */
final class ReviewSchemaContractTest extends TestCase {

	private const DOCS = __DIR__ . '/../../../docs/contracts/';

	/**
	 * @return list<string>
	 */
	private static function columns(): array {
		preg_match_all( '/^\s+([a-z_]+) (?:bigint|char|varchar|decimal|longtext|text|datetime|tinyint|int)\b/m', Schema::definitions()['reviews'], $m );
		$cols = $m[1];
		sort( $cols );
		return $cols;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function json(): array {
		return json_decode( (string) file_get_contents( self::DOCS . 'schema/review.v1.json' ), true, 512, JSON_THROW_ON_ERROR );
	}

	public function test_json_schema_properties_match_the_table_columns(): void {
		$props = array_keys( self::json()['properties'] );
		sort( $props );
		$this->assertContains( 'reply_body', self::columns() );
		$this->assertSame( self::columns(), $props, 'docs/contracts/schema/review.v1.json vs. Schema::definitions()[reviews]' );
	}

	public function test_internal_columns_are_marked(): void {
		$props = self::json()['properties'];
		foreach ( array( 'sorted_at', 'submission_key', 'revision' ) as $col ) {
			$this->assertTrue( $props[ $col ]['x-internal'] ?? false, $col );
			$this->assertTrue( $props[ $col ]['readOnly'] ?? false, $col );
		}
	}

	public function test_field_list_of_the_markdown_matches_the_columns(): void {
		$md      = (string) file_get_contents( self::DOCS . 'review-schema-v1.md' );
		$section = substr( $md, (int) strpos( $md, '## Feldliste' ) );
		$section = substr( $section, 0, (int) strpos( $section, '### meta-Schlüssel' ) );
		$fields  = array();
		foreach ( explode( "\n", $section ) as $line ) {
			if ( preg_match( '/^\| ([^|]+) \|/', $line, $m ) && preg_match_all( '/`([a-z_]+)`/', $m[1], $names ) ) {
				$fields = array_merge( $fields, $names[1] );
			}
		}
		sort( $fields );
		$this->assertSame( self::columns(), $fields );
	}

	public function test_meta_keys_and_context_types_match(): void {
		$md      = (string) file_get_contents( self::DOCS . 'review-schema-v1.md' );
		$section = substr( $md, (int) strpos( $md, '### meta-Schlüssel' ) );
		$section = substr( $section, 0, (int) strpos( $section, "\n## " ) );
		$keys    = array();
		foreach ( explode( "\n", $section ) as $line ) {
			if ( preg_match( '/^\| ([^|]+) \|/', $line, $m ) && preg_match_all( '/`([a-z_]+)`/', $m[1], $names ) ) {
				$keys = array_merge( $keys, $names[1] );
			}
		}
		$json = array_keys( self::json()['$defs']['meta']['properties'] );
		sort( $keys );
		sort( $json );
		$this->assertSame( $keys, $json, 'meta allowlist: review-schema-v1.md vs. review.v1.json' );

		$types = array_values( array_filter( self::json()['properties']['context_type']['enum'] ) );
		$this->assertSame( Review::CONTEXT_TYPES, $types );
	}
}
