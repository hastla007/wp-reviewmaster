<?php
/**
 * SET-RC-15: country profiles DE, AT, CH, EU, OTHER (S8/S9) – values, guards, filter, preview.
 */

declare(strict_types=1);

namespace ReviewCaptain\Tests\Unit\Settings;

use ReviewCaptain\Settings\CountryPresets;
use ReviewCaptain\Settings\Settings;
use ReviewCaptain\Settings\SettingsSchema;
use ReviewCaptain\Tests\Support\ProRequestsFields;
use ReviewCaptain\Tests\TestCase;

final class CountryPresetsTest extends TestCase {

	public function test_the_five_suite_wide_profiles_exist(): void {
		$this->assertSame( array( 'DE', 'AT', 'CH', 'EU', 'OTHER' ), array_keys( CountryPresets::all() ) );
		$this->assertNull( CountryPresets::get( 'FR' ) );
		$this->assertSame( 'DE', CountryPresets::get( 'de' )['key'] );
	}

	public function test_every_profile_value_validates_against_the_schema(): void {
		$schema = SettingsSchema::fields();
		foreach ( CountryPresets::all() as $key => $profile ) {
			$this->assertGreaterThan( 20, count( $profile['rows'] ), $key );
			foreach ( $profile['rows'] as $id => $row ) {
				$this->assertSame( $row['tab'] . '.' . $row['key'], $id );
				$this->assertArrayHasKey( $row['key'], $schema[ $row['tab'] ] ?? array(), $id );
				$field             = $schema[ $row['tab'] ][ $row['key'] ];
				[ $value, $error ] = SettingsSchema::validate_value( $field, $row['value'] );
				$this->assertNull( $error, "{$key} {$id}" );
				$this->assertSame( $row['value'], $value, "{$key} {$id}" );
				$this->assertSame( 'core', $field['owner'], 'the core proposes only its own settings' );
				$this->assertNotSame( '', $row['hint'], "{$key} {$id} has a hint" );
			}
		}
	}

	public function test_legal_values_are_not_reviewed_and_technical_values_need_no_review(): void {
		foreach ( CountryPresets::all() as $key => $profile ) {
			foreach ( $profile['rows'] as $id => $row ) {
				$this->assertArrayHasKey( 'reviewed', $row );
				$this->assertSame( '', $row['reviewed'], "{$key} {$id}: nothing is legally released yet" );
				if ( $row['legal'] ) {
					$this->assertTrue( CountryPresets::unreviewed( $row ), "{$key} {$id}" );
				}
			}
			foreach ( array( 'privacy.retention_contact_days', 'submissions.consent_text', 'display.verification_notice_show', 'general.new_review_status' ) as $id ) {
				$this->assertTrue( $profile['rows'][ $id ]['legal'], "{$key} {$id} has legal weight" );
			}
			$this->assertFalse( $profile['rows']['general.date_format']['legal'] );
			$this->assertFalse( CountryPresets::unreviewed( $profile['rows']['general.date_format'] ) );
		}
	}

	public function test_profile_values_follow_the_draft_and_s9(): void {
		$all = CountryPresets::all();
		foreach ( array( 'DE', 'AT', 'CH' ) as $key ) {
			$this->assertSame( 'd.m.Y', $all[ $key ]['rows']['general.date_format']['value'] );
		}
		foreach ( array( 'EU', 'OTHER' ) as $key ) {
			$this->assertSame( '', $all[ $key ]['rows']['general.date_format']['value'], 'neutral: WordPress date format' );
		}
		foreach ( $all as $key => $profile ) {
			$rows = $profile['rows'];
			$this->assertSame( 365, $rows['privacy.retention_contact_days']['value'], "{$key}: 12 months proposed (S9)" );
			$this->assertTrue( $rows['submissions.require_consent']['value'] );
			$this->assertFalse( $rows['display.show_avatar']['value'] );
			$this->assertSame( '', $rows['submissions.consent_text']['value'], 'never a fixed legal wording' );
			$this->assertSame( 'anonymize', $rows['privacy.erase_mode']['value'] );
			$this->assertFalse( $rows['submissions.captcha_provider']['preselect'] );
			foreach ( array_keys( $rows ) as $id ) {
				$this->assertFalse( str_starts_with( $id, 'access.' ), 'never roles' );
				$this->assertNotContains( $id, array( 'privacy.delete_data_on_uninstall', 'privacy.delete_data_confirmed_at', 'general.brand_name', 'submissions.notify_recipients' ) );
			}
		}
	}

	public function test_filter_adds_and_overrides_rows_but_never_forbidden_values(): void {
		ProRequestsFields::register();
		add_filter(
			CountryPresets::FILTER,
			static function ( array $profiles ): array {
				$profiles['AT']['label']                                   = 'Österreich (Test)';
				$profiles['AT']['rows']['privacy.retention_contact_days']  = array( 'value' => 180, 'legal' => true, 'reviewed' => '2027-01-15', 'hint' => 'Freigegeben' );
				$profiles['AT']['rows']['requests.cooldown_days']          = array( 'value' => 120, 'legal' => true, 'hint' => 'Pro' );
				$profiles['AT']['rows']['requests.sender_email']           = array( 'value' => 'shop@example.test' );
				$profiles['AT']['rows']['submissions.require_consent']     = array( 'value' => false );
				$profiles['AT']['rows']['display.show_avatar']             = array( 'value' => true );
				$profiles['AT']['rows']['privacy.delete_data_on_uninstall'] = array( 'value' => true );
				$profiles['AT']['rows']['access.settings_roles']           = array( 'value' => array( 'administrator', 'editor' ) );
				$profiles['AT']['rows']['display.widget_limit']            = array( 'value' => 999 );
				$profiles['AT']['rows']['unknown.key']                     = array( 'value' => 1 );
				$profiles['XX']                                            = array( 'label' => 'Unknown', 'rows' => array() );
				return $profiles;
			}
		);
		$all = CountryPresets::all();
		$this->assertArrayNotHasKey( 'XX', $all, 'only the suite-wide keys' );
		$at = $all['AT'];
		$this->assertSame( 'Österreich (Test)', $at['label'] );
		$this->assertSame( 180, $at['rows']['privacy.retention_contact_days']['value'], 'filter wins' );
		$this->assertSame( '2027-01-15', $at['rows']['privacy.retention_contact_days']['reviewed'] );
		$this->assertFalse( CountryPresets::unreviewed( $at['rows']['privacy.retention_contact_days'] ) );
		$this->assertSame( 120, $at['rows']['requests.cooldown_days']['value'], 'add-on rows via the filter' );
		$this->assertTrue( CountryPresets::unreviewed( $at['rows']['requests.cooldown_days'] ) );
		foreach ( array( 'submissions.require_consent', 'display.show_avatar', 'requests.sender_email', 'privacy.delete_data_on_uninstall', 'access.settings_roles', 'display.widget_limit', 'unknown.key' ) as $id ) {
			$this->assertArrayNotHasKey( $id, $at['rows'], $id );
		}
		$this->assertSame( 365, $all['DE']['rows']['privacy.retention_contact_days']['value'], 'other profiles unchanged' );
	}

	public function test_filter_cannot_overwrite_consent_by_replacing_the_row(): void {
		add_filter(
			CountryPresets::FILTER,
			static function ( array $profiles ): array {
				unset( $profiles['DE']['rows']['submissions.require_consent'] );
				$profiles['DE']['rows']['submissions.require_consent'] = array( 'value' => '0' );
				return $profiles;
			}
		);
		$this->assertArrayNotHasKey( 'submissions.require_consent', CountryPresets::get( 'DE' )['rows'] );
	}

	public function test_preview_shows_current_and_proposed_and_preselects_safely(): void {
		update_option(
			Settings::OPTION,
			array(
				'general' => array( 'date_format' => 'Y-m-d' ),
				'submissions' => array( 'consent_text' => 'Mein eigener Text' ),
				'privacy' => array(
					'retention_contact_days' => 0,
					'retention_logs_days'    => 30,
					'erase_mode'             => 'delete',
				),
			)
		);
		$rows = array();
		foreach ( (array) CountryPresets::preview( 'DE', ( new Settings() )->all() ) as $row ) {
			$rows[ $row['id'] ] = $row;
		}
		$this->assertSame( 'Y-m-d', $rows['general.date_format']['current'] );
		$this->assertSame( 'd.m.Y', $rows['general.date_format']['proposed'] );
		$this->assertFalse( $rows['general.date_format']['selected'], 'an own date format is kept by default' );
		$this->assertSame( 'custom_text', $rows['general.date_format']['held'] );
		$this->assertTrue( $rows['display.verification_notice_show']['legal'] );

		$this->assertSame( 0, $rows['privacy.retention_contact_days']['current'] );
		$this->assertSame( 365, $rows['privacy.retention_contact_days']['proposed'] );
		$this->assertTrue( $rows['privacy.retention_contact_days']['selected'], 'setting a period protects more' );

		$this->assertFalse( $rows['privacy.retention_logs_days']['selected'], '90 days keeps logs longer than 30' );
		$this->assertSame( 'weakens_privacy', $rows['privacy.retention_logs_days']['held'] );
		$this->assertFalse( $rows['privacy.erase_mode']['selected'] );
		$this->assertSame( 'weakens_privacy', $rows['privacy.erase_mode']['held'] );

		$this->assertFalse( $rows['submissions.consent_text']['selected'], 'own texts are kept by default' );
		$this->assertSame( 'custom_text', $rows['submissions.consent_text']['held'] );

		$this->assertFalse( $rows['submissions.captcha_provider']['selected'] );
		$this->assertSame( 'not_preselected', $rows['submissions.captcha_provider']['held'] );

		$this->assertFalse( $rows['submissions.require_consent']['changes'], 'already on' );
		$this->assertFalse( $rows['submissions.require_consent']['selected'] );

		$locked = CountryPresets::preview( 'DE', ( new Settings() )->all(), static fn( string $tab ): bool => 'privacy' !== $tab );
		foreach ( (array) $locked as $row ) {
			if ( 'privacy' === $row['tab'] ) {
				$this->assertFalse( $row['writable'] );
				$this->assertSame( 'permission', $row['locked'] );
				$this->assertFalse( $row['selected'] );
			}
		}
		$this->assertNull( CountryPresets::preview( 'FR', array() ) );

		update_option( Settings::OPTION, array() );
		foreach ( (array) CountryPresets::preview( 'AT', ( new Settings() )->all() ) as $row ) {
			if ( 'general.date_format' === $row['id'] ) {
				$this->assertSame( '', $row['current'] );
				$this->assertTrue( $row['selected'], 'empty format: the proposal is ticked' );
			}
		}
	}

	public function test_weakens_privacy_rules(): void {
		$this->assertTrue( CountryPresets::weakens_privacy( 'privacy', 'retention_contact_days', 90, 365 ) );
		$this->assertTrue( CountryPresets::weakens_privacy( 'privacy', 'retention_approved_days', 365, 0 ) );
		$this->assertFalse( CountryPresets::weakens_privacy( 'privacy', 'retention_contact_days', 0, 365 ) );
		$this->assertFalse( CountryPresets::weakens_privacy( 'privacy', 'retention_rejected_days', 120, 90 ) );
		$this->assertTrue( CountryPresets::weakens_privacy( 'privacy', 'erase_mode', 'delete', 'anonymize' ) );
		$this->assertTrue( CountryPresets::weakens_privacy( 'general', 'new_review_status', 'pending', 'approved' ) );
		$this->assertFalse( CountryPresets::weakens_privacy( 'general', 'date_format', '', 'd.m.Y' ) );
	}

	public function test_document_is_an_import_document_with_only_the_given_rows(): void {
		$doc = CountryPresets::document( 'CH', array( 'general.date_format', 'privacy.retention_contact_days', 'nope.nope' ) );
		$this->assertSame( \ReviewCaptain\Admin\ConfigTransfer::SCHEMA, $doc['schema'] );
		$this->assertSame(
			array(
				'general' => array( 'date_format' => 'd.m.Y' ),
				'privacy' => array( 'retention_contact_days' => 365 ),
			),
			$doc['settings']
		);
	}

	public function test_filter_cannot_remove_legal_weight_or_switch_the_notice_off(): void {
		add_filter(
			CountryPresets::FILTER,
			static function ( array $profiles ): array {
				$profiles['DE']['rows']['submissions.consent_text']['legal']    = false;
				$profiles['DE']['rows']['display.verification_notice_show']     = array( 'value' => false, 'legal' => false );
				$profiles['DE']['rows']['privacy.retention_logs_days']          = array( 'value' => 60, 'legal' => false, 'reviewed' => '2027-02-01' );
				return $profiles;
			}
		);
		$de = CountryPresets::get( 'DE' )['rows'];
		$this->assertTrue( $de['submissions.consent_text']['legal'], 'built-in rows keep their legal weight (P3-12)' );
		$this->assertTrue( CountryPresets::unreviewed( $de['submissions.consent_text'] ) );
		$this->assertArrayNotHasKey( 'display.verification_notice_show', $de, 'the notice is never switched off by a profile' );
		$this->assertSame( 60, $de['privacy.retention_logs_days']['value'] );
		$this->assertTrue( $de['privacy.retention_logs_days']['legal'] );
		$this->assertSame( '2027-02-01', $de['privacy.retention_logs_days']['reviewed'], 'release via reviewed still works' );
	}

	public function test_preview_holds_rows_that_weaken_transparency(): void {
		update_option(
			Settings::OPTION,
			array(
				'display' => array(
					'allow_min_rating'             => false,
					'show_unverified_label'        => true,
					'verification_notice_position' => 'above',
				),
			)
		);
		$rows = array_column( (array) CountryPresets::preview( 'DE', ( new Settings() )->all() ), null, 'id' );
		foreach ( array( 'display.allow_min_rating', 'display.show_unverified_label', 'display.verification_notice_position' ) as $id ) {
			$this->assertTrue( $rows[ $id ]['changes'], $id );
			$this->assertFalse( $rows[ $id ]['selected'], $id . ' is not ticked by default (P3-13)' );
			$this->assertSame( 'weakens_transparency', $rows[ $id ]['held'], $id );
		}
		$this->assertTrue( CountryPresets::shortens_retention( 'privacy', 'retention_contact_days', 0, 365 ) );
		$this->assertTrue( CountryPresets::shortens_retention( 'privacy', 'retention_rejected_days', 365, 90 ) );
		$this->assertFalse( CountryPresets::shortens_retention( 'privacy', 'retention_rejected_days', 90, 365 ) );
		$this->assertFalse( CountryPresets::shortens_retention( 'privacy', 'retention_approved_days', 90, 0 ) );
	}
}
