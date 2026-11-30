<?php
/**
 * SET-RC-15: applying a country profile on the settings page – only ticked rows, explicit
 * confirmation, rights per tab, backup, audit with old and new values.
 */

declare(strict_types=1);

namespace ReviewCaptain\Tests\Unit\Admin;

use ReviewCaptain\Admin\ConfigTransfer;
use ReviewCaptain\Admin\SettingsPage;
use ReviewCaptain\Security\Capabilities;
use ReviewCaptain\Settings\CountryPresets;
use ReviewCaptain\Settings\Settings;
use ReviewCaptain\Tests\Support\ProRequestsFields;

final class CountryProfileTest extends AdminTestCase {

	private function page(): SettingsPage {
		return new SettingsPage( $this->plugin() );
	}

	private function settings(): Settings {
		$s = $this->plugin()->settings();
		$s->flush();
		return $s;
	}

	private function seed(): void {
		update_option(
			Settings::OPTION,
			array(
				'general' => array( 'date_format' => '' ),
				'display' => array( 'date_style' => 'relative' ),
				'privacy' => array( 'retention_contact_days' => 0 ),
			)
		);
		update_option( Settings::OPTION_VERSION, \ReviewCaptain\Settings\SettingsSchema::VERSION );
		$this->settings();
	}

	public function test_apply_takes_only_selected_rows_and_records_profile_backup_and_audit(): void {
		$this->seed();
		$this->login_with( Capabilities::MANAGE_SETTINGS, Capabilities::MANAGE_PRIVACY );
		$result = $this->page()->apply_country_profile( 'DE', array( 'general.date_format', 'privacy.retention_contact_days' ) );

		$this->assertSame( array( 'general.date_format', 'privacy.retention_contact_days' ), $result['changed'] );
		$this->assertSame( array( 'privacy.retention_contact_days' ), $result['unreviewed'] );
		$s = $this->settings();
		$this->assertSame( 'd.m.Y', $s->get( 'general', 'date_format' ) );
		$this->assertSame( 365, $s->get( 'privacy', 'retention_contact_days' ) );
		$this->assertSame( 'relative', $s->get( 'display', 'date_style' ), 'not selected = unchanged' );
		$this->assertSame( 'DE', $s->get( 'general', 'country_profile' ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $s->get( 'general', 'country_profile_applied_at' ) );

		$backup = ( new ConfigTransfer( $s ) )->get_backup();
		$this->assertNotNull( $backup );
		$this->assertSame( 'relative', $backup['settings']['display']['date_style'] );
		$this->assertSame( 0, $backup['settings']['privacy']['retention_contact_days'] );

		$rows = $this->audit_rows( 'settings.country_profile' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'DE', $rows[0]['object_id'] );
		$context = json_decode( (string) $rows[0]['context'], true );
		$this->assertSame( 'DE', $context['profile'] );
		$this->assertSame( array( 'privacy.retention_contact_days' ), $context['unreviewed'] );
		$changes = array();
		foreach ( $context['changes'] as $change ) {
			$changes[ $change['field'] ] = array( $change['from'], $change['to'] );
		}
		$this->assertSame( array( 0, 365 ), $changes['privacy.retention_contact_days'] );
		$this->assertSame( array( '', 'd.m.Y' ), $changes['general.date_format'] );
		$this->assertArrayNotHasKey( 'display.date_style', $changes );

		// Restoring the backup undoes the profile, marker included.
		$this->login_with( Capabilities::MANAGE_SETTINGS, Capabilities::MANAGE_PRIVACY, 'promote_users' );
		( new ConfigTransfer( $s ) )->rollback();
		$s->flush();
		$this->assertSame( '', $s->get( 'general', 'country_profile' ) );
		$this->assertSame( 0, $s->get( 'privacy', 'retention_contact_days' ) );
	}

	public function test_privacy_rows_need_manage_privacy(): void {
		$this->seed();
		$this->login_with( Capabilities::MANAGE_SETTINGS );
		$result = $this->page()->apply_country_profile( 'AT', array( 'general.date_format', 'privacy.retention_contact_days' ) );
		$this->assertSame( array( 'general.date_format' ), $result['changed'] );
		$this->assertSame( array( 'privacy.retention_contact_days' ), $result['skipped'] );
		$this->assertSame( 0, $this->settings()->get( 'privacy', 'retention_contact_days' ) );
		$this->assertSame( 'AT', $this->settings()->get( 'general', 'country_profile' ) );
	}

	public function test_nothing_selected_or_nothing_changed_writes_nothing(): void {
		$this->seed();
		$this->login_with( Capabilities::MANAGE_SETTINGS, Capabilities::MANAGE_PRIVACY );
		$this->assertSame( array(), $this->page()->apply_country_profile( 'CH', array() )['changed'] );
		$this->assertSame( array(), $this->page()->apply_country_profile( 'CH', array( 'submissions.require_consent', 'access.settings_roles', 'privacy.delete_data_on_uninstall' ) )['changed'] );
		$this->assertNull( $this->page()->apply_country_profile( 'XX', array( 'general.date_format' ) ) );
		$this->assertSame( '', $this->settings()->get( 'general', 'country_profile' ) );
		$this->assertSame( array(), $this->audit_rows( 'settings.country_profile' ) );
		$this->assertNull( ( new ConfigTransfer( $this->settings() ) )->get_backup() );
	}

	public function test_handler_needs_nonce_capability_selection_and_confirmation_of_unreviewed_values(): void {
		$this->seed();
		$this->login_with();
		$this->post( 'country_profile', array( 'profile' => 'DE', 'rows' => array( 'general.date_format' ) ) );
		$this->assertNotSame( '', $this->run_handler( array( $this->page(), 'handle_country_profile' ) ) );
		$this->assertSame( '', $this->settings()->get( 'general', 'date_format' ), 'no capability, nothing applied' );

		$this->login_with( Capabilities::MANAGE_SETTINGS, Capabilities::MANAGE_PRIVACY );
		$this->post( 'country_profile', array( 'profile' => 'DE', 'rows' => array( 'general.date_format' ) ), false );
		$this->assertSame( 'nonce_failed', $this->run_handler( array( $this->page(), 'handle_country_profile' ) ) );

		$this->post( 'country_profile', array( 'profile' => 'DE' ) );
		$this->assertStringContainsString( 'rc_notice=country_profile_none', $this->run_handler( array( $this->page(), 'handle_country_profile' ) ) );

		$this->post( 'country_profile', array( 'profile' => 'DE', 'rows' => array( 'general.date_format', 'privacy.retention_contact_days' ) ) );
		$this->assertStringContainsString( 'rc_notice=country_profile_unconfirmed', $this->run_handler( array( $this->page(), 'handle_country_profile' ) ) );
		$this->assertSame( '', $this->settings()->get( 'general', 'date_format' ), 'unreviewed value without confirmation: nothing applied' );

		$this->post( 'country_profile', array( 'profile' => 'DE', 'rows' => array( 'general.date_format', 'privacy.retention_contact_days' ), 'acknowledge_unreviewed' => '1' ) );
		$msg = $this->run_handler( array( $this->page(), 'handle_country_profile' ) );
		$this->assertStringContainsString( 'rc_notice=country_profile_applied', $msg );
		$this->assertStringContainsString( 'rc_count=2', $msg );
		$this->assertSame( 365, $this->settings()->get( 'privacy', 'retention_contact_days' ) );

		$this->post( 'country_profile', array( 'profile' => 'nope', 'rows' => array( 'general.date_format' ) ) );
		$this->assertStringContainsString( 'rc_notice=country_profile_unknown', $this->run_handler( array( $this->page(), 'handle_country_profile' ) ) );
	}

	public function test_technical_rows_need_no_confirmation(): void {
		$this->seed();
		$this->login_with( Capabilities::MANAGE_SETTINGS );
		$this->post( 'country_profile', array( 'profile' => 'DE', 'rows' => array( 'general.date_format', 'display.date_style' ) ) );
		$this->assertStringContainsString( 'country_profile_applied', $this->run_handler( array( $this->page(), 'handle_country_profile' ) ) );
		$this->assertSame( 'absolute', $this->settings()->get( 'display', 'date_style' ) );
	}

	public function test_addon_rows_only_while_the_addon_allows_writes(): void {
		ProRequestsFields::register( false );
		update_option( Settings::OPTION, array( 'requests' => array( 'cooldown_days' => 30 ) ) );
		add_filter(
			CountryPresets::FILTER,
			static function ( array $profiles ): array {
				$profiles['EU']['rows']['requests.cooldown_days'] = array( 'value' => 90, 'legal' => true, 'hint' => 'Pro' );
				return $profiles;
			}
		);
		$this->login_with( Capabilities::MANAGE_SETTINGS );
		$result = $this->page()->apply_country_profile( 'EU', array( 'requests.cooldown_days' ) );
		$this->assertSame( array(), $result['changed'] );
		$this->assertSame( 30, $this->settings()->get( 'requests', 'cooldown_days' ) );

		add_filter( 'review_captain_pro_settings_writable', '__return_true' );
		$result = $this->page()->apply_country_profile( 'EU', array( 'requests.cooldown_days' ) );
		$this->assertSame( array( 'requests.cooldown_days' ), $result['changed'] );
		$this->assertSame( 90, $this->settings()->get( 'requests', 'cooldown_days' ) );
	}

	public function test_marker_is_internal_never_exported_imported_or_saved_from_input(): void {
		$this->seed();
		$this->login_with( Capabilities::MANAGE_SETTINGS );
		$this->page()->apply_country_profile( 'DE', array( 'general.date_format' ) );
		$transfer = new ConfigTransfer( $this->settings() );
		$doc      = $transfer->export( true );
		$this->assertArrayNotHasKey( 'country_profile', $doc['settings']['general'] );
		$this->assertArrayNotHasKey( 'country_profile_applied_at', $doc['settings']['general'] );

		$doc['settings']['general']['country_profile'] = 'CH';
		$preview = $transfer->preview( (string) wp_json_encode( $doc ) );
		$this->assertSame( 'DE', $preview['values']['general']['country_profile'] );

		$this->page()->save_tab( 'general', array( 'general' => array( 'country_profile' => 'OTHER', 'show_pro_hints' => '1' ) ) );
		$this->assertSame( 'DE', $this->settings()->get( 'general', 'country_profile' ) );
	}

	public function test_general_tab_shows_preview_with_badges_and_only_safe_rows_ticked(): void {
		update_option(
			Settings::OPTION,
			array(
				'submissions' => array( 'consent_text' => 'Eigener Text' ),
				'privacy'     => array( 'retention_logs_days' => 30 ),
			)
		);
		$this->login_with( Capabilities::MANAGE_SETTINGS );
		$_GET = array( 'page' => SettingsPage::SLUG, 'tab' => 'general', 'country_profile' => 'CH' );
		ob_start();
		$this->page()->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="rc-country-profile"', $html );
		$this->assertStringContainsString( 'value="review_captain_country_profile"', $html );
		$this->assertStringContainsString( 'not legally reviewed', $html );
		$this->assertStringContainsString( 'name="acknowledge_unreviewed"', $html );
		$this->assertMatchesRegularExpression( '/value="general\.date_format" checked="checked"/', $html );
		$this->assertDoesNotMatchRegularExpression( '/value="submissions\.consent_text" checked/', $html, 'own text not ticked' );
		$this->assertMatchesRegularExpression( '/value="privacy\.retention_logs_days" disabled="disabled"/', $html, 'privacy rows locked without manage_privacy' );
		$this->assertStringContainsString( 'Needs the “Manage privacy” permission.', $html );

		// Without a chosen profile: only the chooser, no table, nothing applied.
		$_GET = array( 'page' => SettingsPage::SLUG, 'tab' => 'general' );
		ob_start();
		$this->page()->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'id="rc-country-profile-select"', $html );
		$this->assertStringNotContainsString( 'rc-admin-profile-table', $html );
		$this->assertSame( '', $this->settings()->get( 'general', 'country_profile' ) );
	}

	public function test_error_keeps_the_selection_and_marks_the_confirmation(): void {
		$this->seed();
		$this->login_with( Capabilities::MANAGE_SETTINGS, Capabilities::MANAGE_PRIVACY );
		$this->post( 'country_profile', array( 'profile' => 'DE', 'rows' => array( 'privacy.retention_contact_days' ) ) );
		$url = $this->run_handler( array( $this->page(), 'handle_country_profile' ) );
		$this->assertStringContainsString( 'rows=privacy.retention_contact_days', $url, 'own selection comes back (P5-13)' );
		$this->assertStringContainsString( '#rc-country-profile-form', $url );

		$_GET = array( 'page' => SettingsPage::SLUG, 'tab' => 'general', 'country_profile' => 'DE', 'rows' => 'privacy.retention_contact_days', 'rc_notice' => 'country_profile_unconfirmed' );
		ob_start();
		$this->page()->render();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/value="privacy\.retention_contact_days" checked="checked"/', $html );
		$this->assertDoesNotMatchRegularExpression( '/value="general\.date_format" checked/', $html, 'preselection does not come back' );
		$this->assertStringContainsString( 'aria-invalid="true" aria-describedby="rc-country-profile-ack-error"', $html );
		$this->assertStringContainsString( 'aria-describedby="rc-country-profile-help"', $html );
	}
}
