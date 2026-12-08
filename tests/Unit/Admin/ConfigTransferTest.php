<?php
declare(strict_types=1);

namespace ReviewCaptain\Tests\Unit\Admin;

use ReviewCaptain\Admin\ConfigTransfer;
use ReviewCaptain\Audit\SettingsChanges;
use ReviewCaptain\Admin\SettingsPage;
use ReviewCaptain\Security\Capabilities;
use ReviewCaptain\Settings\Settings;
use ReviewCaptain\Settings\SettingsSchema;
use ReviewCaptain\Tests\Support\ProRequestsFields;

final class ConfigTransferTest extends AdminTestCase {

	private function add_sensitive_fields(): void {
		add_filter(
			'review_captain_settings_schema',
			static function ( $schema ) {
				$schema['sources']['api_token']     = array( 'type' => 'string', 'default' => '', 'owner' => 'pro', 'privacy' => 'none', 'advanced' => false, 'scope' => 'site' );
				$schema['sources']['client_secret'] = array( 'type' => 'string', 'default' => '', 'owner' => 'pro', 'privacy' => 'none', 'advanced' => false, 'scope' => 'site' );
				$schema['general']['owner_phone']   = array( 'type' => 'string', 'default' => '', 'owner' => 'core', 'privacy' => 'personal', 'advanced' => false, 'scope' => 'site' );
				return $schema;
			}
		);
	}

	public function test_export_contains_schema_version_and_no_secrets_or_personal_data(): void {
		$this->add_sensitive_fields();
		update_option(
			Settings::OPTION,
			array(
				'sources' => array( 'api_token' => 'tok_live_123', 'client_secret' => 's3cr3t' ),
				'general' => array( 'owner_phone' => '+43 1 234', 'brand_name' => 'Laden' ),
			)
		);
		$doc  = ( new ConfigTransfer( new Settings() ) )->export();
		$json = wp_json_encode( $doc );

		$this->assertSame( ConfigTransfer::SCHEMA, $doc['schema'] );
		$this->assertSame( SettingsSchema::VERSION, $doc['schema_version'] );
		$this->assertArrayNotHasKey( 'api_token', $doc['settings']['sources'] );
		$this->assertArrayNotHasKey( 'client_secret', $doc['settings']['sources'] );
		$this->assertArrayNotHasKey( 'owner_phone', $doc['settings']['general'] );
		$this->assertStringNotContainsString( 'tok_live_123', $json );
		$this->assertStringNotContainsString( 's3cr3t', $json );
		$this->assertStringNotContainsString( '+43 1 234', $json );
		$this->assertSame( 5, $doc['settings']['sources']['max_pages_per_run'] );
	}

	public function test_preview_validates_and_builds_diff(): void {
		$this->add_sensitive_fields();
		$transfer = new ConfigTransfer( new Settings() );
		$doc      = $transfer->export();
		$doc['settings']['submissions']['rate_limit_per_hour'] = 99999;
		$doc['settings']['display']['date_style']               = 'nonsense';
		$doc['settings']['display']['show_avatar']              = true;
		$doc['settings']['requests']['daily_limit']             = 1;
		$doc['settings']['sources']['api_token']                = 'injected';
		$doc['settings']['access']['moderate_roles']            = array( 'author', 'ghost' );
		$doc['settings']['unknown_tab']                         = array( 'x' => 1 );

		$preview = $transfer->preview( (string) wp_json_encode( $doc ) );
		$this->assertNotNull( $preview );
		$diff = array();
		foreach ( $preview['diff'] as $row ) {
			$diff[ $row['tab'] . '.' . $row['key'] ] = array( $row['old'], $row['new'] );
		}
		$this->assertSame( array( 5, 1000 ), $diff['submissions.rate_limit_per_hour'], 'clamped by sanitize' );
		$this->assertSame( array( false, true ), $diff['display.show_avatar'] );
		$this->assertSame( array( array( 'administrator', 'editor' ), array( 'administrator', 'author' ) ), $diff['access.moderate_roles'] );
		$this->assertArrayNotHasKey( 'display.date_style', $diff, 'invalid enum falls back to current/default' );
		$this->assertArrayNotHasKey( 'requests.daily_limit', $diff, 'pro fields are never imported' );
		$this->assertArrayNotHasKey( 'sources.api_token', $diff, 'secrets never imported' );
		$this->assertArrayNotHasKey( 'display.show_date', $diff, 'bools missing in file keep current value' );

		$this->assertNull( $transfer->preview( '{"schema":"other"}' ) );
		$this->assertNull( $transfer->preview( 'not json' ) );
		$newer                   = $doc;
		$newer['schema_version'] = SettingsSchema::VERSION + 1;
		$this->assertNull( $transfer->preview( (string) wp_json_encode( $newer ) ) );
	}

	public function test_export_and_import_keep_addon_request_values(): void {
		$requests = array(
			'sender_name'       => 'Laden',
			'sender_email'      => 'shop@example.test',
			'send_window_start' => '08:00',
			'send_window_end'   => '20:00',
			'daily_limit'       => 50,
			'cooldown_days'     => 30,
			'reminders_enabled' => true,
		);
		update_option( Settings::OPTION, array( 'requests' => $requests ) );
		// Add-on fields without own capability need manage_options to be read (K-CAP).
		$this->login_with( Capabilities::MANAGE_SETTINGS, 'manage_options' );
		$page = new SettingsPage( $this->plugin() );

		// Without the add-on: nothing of the tab is exported, an import never touches it.
		$transfer = new ConfigTransfer( new Settings() );
		$doc      = $transfer->export();
		$this->assertArrayNotHasKey( 'requests', $doc['settings'] );
		$doc['settings']['requests']               = array( 'daily_limit' => 1 );
		$doc['settings']['display']['show_avatar'] = true;
		$preview = $transfer->preview( (string) wp_json_encode( $doc ) );
		$page->apply_import( $preview['values'], $preview['tabs'] );
		$this->assertSame( $requests, get_option( Settings::OPTION )['requests'] );

		// Add-on registered but not writable (e.g. no license): exported, a re-import keeps them unchanged.
		ProRequestsFields::register( false );
		$transfer = new ConfigTransfer( new Settings() );
		$this->assertArrayNotHasKey( 'sender_email', $transfer->export()['settings']['requests'], 'add-on contact fields (privacy config) only on request (P1-8)' );
		$doc = $transfer->export( true );
		$this->assertEquals( $requests, $doc['settings']['requests'] );
		$doc['settings']['requests']['daily_limit'] = 1;
		$doc['settings']['display']['show_avatar']  = false;
		$preview = $transfer->preview( (string) wp_json_encode( $doc ), null, SettingsPage::pro_writable() );
		$page->apply_import( $preview['values'], $preview['tabs'] );
		$this->assertEquals( $requests, get_option( Settings::OPTION )['requests'], 'add-on fields are not imported while the add-on refuses writes' );
		$this->assertFalse( ( new Settings() )->get( 'display', 'show_avatar' ) );

		// SET-RC-P1: add-on writable – the export/import round trip carries its fields like the settings page does.
		add_filter( 'review_captain_pro_settings_writable', '__return_true' );
		$preview = $transfer->preview( (string) wp_json_encode( $doc ), null, SettingsPage::pro_writable() );
		$this->assertContains( array( 'tab' => 'requests', 'key' => 'daily_limit', 'old' => 50, 'new' => 1 ), $preview['diff'] );
		// The add-on stops allowing writes between preview and apply: its stored value stays.
		remove_all_filters( 'review_captain_pro_settings_writable' );
		$page->apply_import( $preview['values'], $preview['tabs'] );
		$this->assertSame( 50, get_option( Settings::OPTION )['requests']['daily_limit'] );
		add_filter( 'review_captain_pro_settings_writable', '__return_true' );
		$page->apply_import( $preview['values'], $preview['tabs'] );
		$this->assertSame( 1, get_option( Settings::OPTION )['requests']['daily_limit'] );
		$this->assertSame( 'shop@example.test', get_option( Settings::OPTION )['requests']['sender_email'] );
	}

	public function test_import_keeps_values_of_a_failed_cross_check(): void {
		// SET-RC-P1: an import could store minimum ≥ maximum text length (every submission refused).
		$this->login_with( Capabilities::MANAGE_SETTINGS );
		$transfer = new ConfigTransfer( new Settings() );
		$doc      = $transfer->export();
		$doc['settings']['submissions']['min_text_length'] = 900;
		$doc['settings']['submissions']['max_text_length'] = 100;
		$doc['settings']['submissions']['photo_max_kb']    = 4096;
		$doc['settings']['sources']['sync_window_start']   = '03:00';
		$doc['settings']['sources']['sync_window_end']     = '03:00';
		$doc['settings']['advanced']['lease_seconds']      = 60;
		$doc['settings']['advanced']['job_time_budget']    = 120;
		$preview = $transfer->preview( (string) wp_json_encode( $doc ) );
		$this->assertSame( array( 'submissions.photo_max_kb' ), array_map( static fn( $row ) => $row['tab'] . '.' . $row['key'], $preview['diff'] ) );
		$this->assertCount( 3, $preview['kept'] );
		$this->assertSame( array( 'min_text_length', 'max_text_length' ), $preview['kept'][1]['fields'] );
		$this->assertSame( 'The minimum length must be smaller than the maximum length.', $preview['kept'][1]['message'] );
		( new SettingsPage( $this->plugin() ) )->apply_import( $preview['values'], $preview['tabs'] );
		$s = new Settings();
		$this->assertSame( 20, $s->get( 'submissions', 'min_text_length' ) );
		$this->assertSame( 5000, $s->get( 'submissions', 'max_text_length' ) );
		$this->assertSame( 4096, $s->get( 'submissions', 'photo_max_kb' ) );
		$this->assertSame( '02:00', $s->get( 'sources', 'sync_window_start' ) );
		$this->assertSame( 300, $s->get( 'advanced', 'lease_seconds' ) );

		// A valid pair is taken.
		$doc['settings']['submissions']['min_text_length'] = 50;
		$doc['settings']['submissions']['max_text_length'] = 800;
		$preview = $transfer->preview( (string) wp_json_encode( $doc ) );
		$this->assertCount( 2, $preview['kept'] );
		$this->assertSame( 800, $preview['values']['submissions']['max_text_length'] );
	}

	public function test_preview_respects_allowed_tabs(): void {
		$transfer = new ConfigTransfer( new Settings() );
		$doc      = $transfer->export();
		$doc['settings']['privacy']['retention_logs_days'] = 7;
		$doc['settings']['display']['show_avatar']         = true;
		$preview = $transfer->preview( (string) wp_json_encode( $doc ), array( 'display' ) );
		$this->assertSame( array( 'display' ), $preview['tabs'] );
		$this->assertCount( 1, $preview['diff'] );
	}

	public function test_import_flow_with_confirmation_backup_and_rollback(): void {
		$this->login_with( Capabilities::MANAGE_SETTINGS, Capabilities::MANAGE_PRIVACY, 'promote_users' );
		update_option( Settings::OPTION, array( 'display' => array( 'show_avatar' => false ) ) );
		$page = new SettingsPage( $this->plugin() );
		$doc  = ( new ConfigTransfer( new Settings() ) )->export();
		$doc['settings']['display']['show_avatar'] = true;

		$this->post( 'import_settings', array( 'config_json' => wp_slash( (string) wp_json_encode( $doc ) ) ) );
		$this->assertStringContainsString( 'import=preview', $this->run_handler( array( $page, 'handle_import_preview' ) ) );
		$this->plugin()->settings()->flush();
		$this->assertFalse( $this->plugin()->settings()->get( 'display', 'show_avatar' ), 'preview changes nothing' );

		// Render shows the diff.
		$_GET = array( 'page' => SettingsPage::SLUG, 'tab' => 'advanced', 'import' => 'preview' );
		ob_start();
		$page->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'rc-admin-diff', $html );
		$this->assertStringContainsString( 'Show profile picture', $html );

		$this->post( 'import_apply', array( 'decision' => 'apply' ) );
		$this->assertStringContainsString( 'import_applied', $this->run_handler( array( $page, 'handle_import_apply' ) ) );
		$this->plugin()->settings()->flush();
		$this->assertTrue( $this->plugin()->settings()->get( 'display', 'show_avatar' ) );
		$this->assertNotEmpty( get_option( ConfigTransfer::BACKUP_OPTION ) );
		$this->assertCount( 1, $this->audit_rows( 'settings.imported' ) );

		// P3-11: the Advanced tab shows what a restore would change before it is done.
		$_GET = array( 'page' => SettingsPage::SLUG, 'tab' => 'advanced' );
		ob_start();
		$page->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'rc-admin-rollback-preview', $html );
		$this->assertStringContainsString( 'Restoring changes 1 setting', $html );

		$this->post( 'rollback_settings', array() );
		$this->assertStringContainsString( 'rollback_done', $this->run_handler( array( $page, 'handle_rollback' ) ) );
		$this->plugin()->settings()->flush();
		$this->assertFalse( $this->plugin()->settings()->get( 'display', 'show_avatar' ) );
	}

	public function test_rollback_never_switches_on_data_deletion(): void {
		$on = array(
			'delete_data_on_uninstall' => true,
			'delete_data_confirmed_at' => '2026-11-01 10:00:00',
		);
		update_option( Settings::OPTION, array( 'privacy' => $on ) );
		$transfer = new ConfigTransfer( new Settings() );
		$transfer->apply( array( 'privacy' => $on, 'general' => array( 'date_format' => 'd.m.Y' ) ) );
		// Operator switches deletion off after the backup was taken.
		update_option( Settings::OPTION, array( 'privacy' => array( 'delete_data_on_uninstall' => false ) ) );

		$transfer->rollback();
		$stored = get_option( Settings::OPTION );
		$this->assertFalse( $stored['privacy']['delete_data_on_uninstall'], 'a backup never switches deletion back on' );
		$this->assertSame( '', $stored['privacy']['delete_data_confirmed_at'] );

		// The undo of that rollback (deletion was off before) keeps it off as well.
		$transfer->rollback();
		$stored = get_option( Settings::OPTION );
		$this->assertFalse( $stored['privacy']['delete_data_on_uninstall'] );
	}

	public function test_rollback_preview_lists_what_a_restore_changes_and_changes_nothing(): void {
		update_option( Settings::OPTION, array( 'display' => array( 'show_avatar' => false ), 'general' => array( 'brand_name' => 'Alt' ) ) );
		$transfer = new ConfigTransfer( new Settings() );
		$this->assertNull( $transfer->rollback_preview() );
		$transfer->apply( array( 'display' => array( 'show_avatar' => false ), 'general' => array( 'brand_name' => 'Alt' ) ) );
		update_option( Settings::OPTION, array( 'display' => array( 'show_avatar' => true ), 'general' => array( 'brand_name' => 'Neu' ), 'privacy' => array( 'delete_data_on_uninstall' => false ) ) );

		$preview = array_column( (array) $transfer->rollback_preview(), null, 'field' );
		$this->assertSame( array( 'from' => true, 'to' => false ), array_intersect_key( $preview['display.show_avatar'], array( 'from' => 1, 'to' => 1 ) ) );
		$this->assertSame( SettingsChanges::HIDDEN, $preview['general.brand_name']['to'], 'contact data masked as in the log' );
		$this->assertTrue( get_option( Settings::OPTION )['display']['show_avatar'], 'the preview stores nothing' );
	}

	public function test_rollback_keeps_confirmed_deletion_that_is_still_on(): void {
		$on = array(
			'delete_data_on_uninstall' => true,
			'delete_data_confirmed_at' => '2026-11-01 10:00:00',
		);
		update_option( Settings::OPTION, array( 'privacy' => $on ) );
		$transfer = new ConfigTransfer( new Settings() );
		$transfer->apply( array( 'privacy' => $on ) );
		$transfer->rollback();
		$stored = get_option( Settings::OPTION );
		$this->assertTrue( $stored['privacy']['delete_data_on_uninstall'] );
		$this->assertSame( '2026-11-01 10:00:00', $stored['privacy']['delete_data_confirmed_at'] );
	}

	public function test_import_rejects_invalid_document_and_discard_changes_nothing(): void {
		$this->login_with( Capabilities::MANAGE_SETTINGS );
		$page = new SettingsPage( $this->plugin() );
		$this->post( 'import_settings', array( 'config_json' => '{"schema":"review_captain.settings.v1","schema_version":"1"}' ) );
		$this->assertStringContainsString( 'import_invalid', $this->run_handler( array( $page, 'handle_import_preview' ) ) );

		$this->post( 'import_apply', array( 'decision' => 'discard' ) );
		$this->assertStringContainsString( 'import_discarded', $this->run_handler( array( $page, 'handle_import_apply' ) ) );
		$this->assertFalse( get_option( Settings::OPTION ) );

		$this->post( 'import_settings', array( 'config_json' => '{}' ), false );
		$this->assertSame( 'nonce_failed', $this->run_handler( array( $page, 'handle_import_preview' ) ) );
	}

	public function test_uninstall_switch_is_never_exported_or_imported(): void {
		// Suite uninstall standard S10: the switch and its confirmation time stay on the site.
		update_option( Settings::OPTION, array( 'privacy' => array( 'delete_data_on_uninstall' => true, 'delete_data_confirmed_at' => '2026-11-01 10:00:00' ) ) );
		$transfer = new ConfigTransfer( new Settings() );
		$doc      = $transfer->export();
		$this->assertArrayNotHasKey( 'delete_data_on_uninstall', $doc['settings']['privacy'] );
		$this->assertArrayNotHasKey( 'delete_data_confirmed_at', $doc['settings']['privacy'] );
		$this->assertArrayHasKey( 'erase_mode', $doc['settings']['privacy'] );

		// A file that says "off" does not switch a confirmed deletion off …
		$doc['settings']['privacy']['delete_data_on_uninstall'] = false;
		$preview = $transfer->preview( (string) wp_json_encode( $doc ) );
		$this->assertTrue( $preview['values']['privacy']['delete_data_on_uninstall'] );
		$this->assertSame( '2026-11-01 10:00:00', $preview['values']['privacy']['delete_data_confirmed_at'] );
		$this->assertSame( array(), $preview['diff'] );

		// … and a file that says "on" (with a forged time) never switches it on.
		update_option( Settings::OPTION, array() );
		$transfer = new ConfigTransfer( new Settings() );
		$doc['settings']['privacy']['delete_data_on_uninstall'] = true;
		$doc['settings']['privacy']['delete_data_confirmed_at'] = '2026-11-01 10:00:00';
		$preview = $transfer->preview( (string) wp_json_encode( $doc ) );
		$this->assertFalse( $preview['values']['privacy']['delete_data_on_uninstall'] );
		$this->assertSame( '', $preview['values']['privacy']['delete_data_confirmed_at'] );
	}

	public function test_contact_fields_need_the_checkbox_secrets_never(): void {
		// P1-8: notification recipients, brand name and add-on contact fields (privacy 'config').
		$this->add_sensitive_fields();
		ProRequestsFields::register();
		$this->login_with( 'manage_options' );
		update_option(
			Settings::OPTION,
			array(
				'general'     => array( 'brand_name' => 'Erika Muster', 'owner_phone' => '+43 1 234' ),
				'submissions' => array( 'notify_recipients' => array( 'mod@example.test' ) ),
				'requests'    => array( 'sender_email' => 'shop@example.test' ),
				'sources'     => array( 'api_token' => 'tok_live_123' ),
			)
		);
		$transfer = new ConfigTransfer( new Settings() );
		$plain    = (string) wp_json_encode( $transfer->export() );
		foreach ( array( 'Erika Muster', 'mod@example.test', 'shop@example.test', '+43 1 234', 'tok_live_123' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $plain );
		}
		$full = $transfer->export( true );
		$this->assertTrue( $full['with_contacts'] );
		$this->assertSame( 'Erika Muster', $full['settings']['general']['brand_name'] );
		$this->assertSame( array( 'mod@example.test' ), $full['settings']['submissions']['notify_recipients'] );
		$this->assertSame( 'shop@example.test', $full['settings']['requests']['sender_email'] );
		$json = (string) wp_json_encode( $full );
		$this->assertStringNotContainsString( '+43 1 234', $json, 'privacy personal stays out' );
		$this->assertStringNotContainsString( 'tok_live_123', $json, 'secrets stay out' );
		$this->assertTrue( ConfigTransfer::is_contact( SettingsSchema::fields()['general']['brand_name'] ) );

		// A file without contact data leaves the stored addresses alone.
		update_option( Settings::OPTION, array( 'submissions' => array( 'notify_recipients' => array( 'other@example.test' ) ) ) );
		$preview = ( new ConfigTransfer( new Settings() ) )->preview( $plain );
		$this->assertSame( array( 'other@example.test' ), $preview['values']['submissions']['notify_recipients'] );

		// The page offers the checkbox, unticked.
		$this->login_with( Capabilities::MANAGE_SETTINGS );
		$_GET = array( 'page' => SettingsPage::SLUG, 'tab' => 'advanced' );
		ob_start();
		( new SettingsPage( $this->plugin() ) )->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="with_contacts" value="1"', $html );
		$this->assertStringNotContainsString( 'name="with_contacts" value="1" checked', $html );
		$this->assertStringContainsString( 'Export with contact details', $html );
	}
}
