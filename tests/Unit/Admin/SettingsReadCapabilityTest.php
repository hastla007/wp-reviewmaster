<?php
/**
 * K-CAP (owner decision 08.12.2026): the core checks the read right of each add-on setting
 * itself. Export and diagnostics report leave out fields the user may not read; an add-on field
 * that names its capability also needs it to be written.
 */

declare(strict_types=1);

namespace ReviewCaptain\Tests\Unit\Admin;

use ReviewCaptain\Admin\ConfigTransfer;
use ReviewCaptain\Admin\DiagnosticsPage;
use ReviewCaptain\Admin\SettingsPage;
use ReviewCaptain\Security\Capabilities;
use ReviewCaptain\Settings\Settings;

final class SettingsReadCapabilityTest extends AdminTestCase {

	/**
	 * One add-on field with its own capability, one without, as the add-on registers them.
	 */
	private function register_fields(): void {
		add_filter(
			'review_captain_settings_schema',
			static function ( array $schema ): array {
				$schema['requests']['daily_limit']   = array( 'type' => 'int', 'default' => 200, 'min' => 1, 'max' => 100000, 'owner' => 'pro', 'capability' => Capabilities::MANAGE_REQUESTS );
				$schema['requests']['cooldown_days'] = array( 'type' => 'int', 'default' => 90, 'min' => 0, 'max' => 3650, 'owner' => 'pro' );
				return $schema;
			}
		);
		update_option(
			Settings::OPTION,
			array(
				'general'  => array( 'date_format' => 'd.m.Y' ),
				'requests' => array(
					'daily_limit'   => 77,
					'cooldown_days' => 30,
				),
			)
		);
	}

	/**
	 * Keys of the requests tab in an export.
	 *
	 * @param array<string, mixed> $settings Exported settings.
	 * @return list<string>
	 */
	private static function request_keys( array $settings ): array {
		$keys = array_keys( (array) ( $settings['requests'] ?? array() ) );
		sort( $keys );
		return $keys;
	}

	public function test_read_capability_and_readable(): void {
		$this->assertSame( Capabilities::MANAGE_REQUESTS, ConfigTransfer::read_capability( array( 'owner' => 'pro', 'capability' => Capabilities::MANAGE_REQUESTS ) ) );
		$this->assertSame( 'manage_options', ConfigTransfer::read_capability( array( 'owner' => 'pro' ) ), 'add-on fields without own capability: administrators only' );
		$this->assertSame( 'manage_options', ConfigTransfer::read_capability( array( 'owner' => 'pro', 'capability' => '' ) ) );
		$this->assertSame( '', ConfigTransfer::read_capability( array( 'owner' => 'core' ) ), 'core fields: the right of the screen is enough' );
		$this->assertSame( 'promote_users', ConfigTransfer::read_capability( array( 'owner' => 'core', 'capability' => 'promote_users' ) ) );

		$this->login_with( Capabilities::MANAGE_SETTINGS );
		$this->assertTrue( ConfigTransfer::readable( array( 'owner' => 'core' ) ) );
		$this->assertFalse( ConfigTransfer::readable( array( 'owner' => 'pro' ) ) );
		$this->assertFalse( ConfigTransfer::readable( array( 'owner' => 'pro', 'capability' => Capabilities::MANAGE_REQUESTS ) ) );
		$this->login_with( Capabilities::MANAGE_SETTINGS, Capabilities::MANAGE_REQUESTS );
		$this->assertTrue( ConfigTransfer::readable( array( 'owner' => 'pro', 'capability' => Capabilities::MANAGE_REQUESTS ) ) );
		$this->assertFalse( ConfigTransfer::readable( array( 'owner' => 'pro' ) ) );
	}

	public function test_export_leaves_out_what_the_user_may_not_read(): void {
		$this->register_fields();
		$transfer = new ConfigTransfer( new Settings() );

		$this->login_with( Capabilities::MANAGE_SETTINGS );
		$doc = $transfer->export();
		$this->assertSame( array(), self::request_keys( $doc['settings'] ) );
		$this->assertSame( 'd.m.Y', $doc['settings']['general']['date_format'], 'core fields stay' );
		$this->assertStringNotContainsString( '"daily_limit"', (string) wp_json_encode( $doc ) );

		$this->login_with( Capabilities::MANAGE_SETTINGS, Capabilities::MANAGE_REQUESTS );
		$this->assertSame( array( 'daily_limit' ), self::request_keys( $transfer->export()['settings'] ) );

		$this->login_with( Capabilities::MANAGE_SETTINGS, 'manage_options' );
		$this->assertSame( array( 'cooldown_days' ), self::request_keys( $transfer->export()['settings'] ), 'manage_options does not imply the plugin capability of a field' );

		$this->login_with( 'manage_options', Capabilities::MANAGE_REQUESTS );
		$this->assertSame( array( 'cooldown_days', 'daily_limit' ), self::request_keys( $transfer->export()['settings'] ) );

		// WP-CLI: shell access reads the whole database anyway.
		$this->login_with();
		$this->assertSame( array( 'cooldown_days', 'daily_limit' ), self::request_keys( $transfer->export( false, true )['settings'] ) );
	}

	public function test_diagnostics_report_leaves_out_what_the_reader_may_not_read(): void {
		$this->register_fields();
		$page = new DiagnosticsPage( $this->plugin() );

		$this->login_with( Capabilities::VIEW_REPORTS );
		$report = $page->build_report();
		$this->assertSame( array(), self::request_keys( $report['settings'] ) );
		$this->assertSame( 'd.m.Y', $report['settings']['general']['date_format'] );

		$this->login_with( Capabilities::VIEW_REPORTS, Capabilities::MANAGE_REQUESTS );
		$this->assertSame( array( 'daily_limit' ), self::request_keys( $page->build_report()['settings'] ) );
	}

	public function test_a_named_capability_is_also_needed_to_write(): void {
		$this->register_fields();
		// The add-on's filter says yes to everything; the named capability still decides.
		add_filter( 'review_captain_pro_settings_writable', '__return_true' );

		$this->login_with( Capabilities::MANAGE_SETTINGS );
		$gate = SettingsPage::pro_field_gate();
		$this->assertFalse( $gate( 'requests', 'daily_limit' ) );
		$this->assertTrue( $gate( 'requests', 'cooldown_days' ), 'without a named capability the filter alone decides' );

		$transfer = new ConfigTransfer( new Settings() );
		$doc      = $transfer->export( false, true );
		$doc['settings']['requests']['daily_limit']   = 12;
		$doc['settings']['requests']['cooldown_days'] = 14;
		$preview = $transfer->preview( (string) wp_json_encode( $doc ), array( 'requests' ), SettingsPage::pro_field_gate() );
		$keys    = array_map( static fn( array $row ): string => $row['tab'] . '.' . $row['key'], $preview['diff'] );
		$this->assertSame( array( 'requests.cooldown_days' ), $keys );

		$this->page_save( array( 'daily_limit' => '13' ) );
		$this->assertSame( 77, ( new Settings() )->get( 'requests', 'daily_limit' ) );

		$this->login_with( Capabilities::MANAGE_SETTINGS, Capabilities::MANAGE_REQUESTS );
		$this->assertTrue( SettingsPage::pro_field_gate()( 'requests', 'daily_limit' ) );
		$preview = $transfer->preview( (string) wp_json_encode( $doc ), array( 'requests' ), SettingsPage::pro_field_gate() );
		$keys    = array_map( static fn( array $row ): string => $row['tab'] . '.' . $row['key'], $preview['diff'] );
		sort( $keys );
		$this->assertSame( array( 'requests.cooldown_days', 'requests.daily_limit' ), $keys );
		$this->page_save( array( 'daily_limit' => '13' ) );
		$this->assertSame( 13, ( new Settings() )->get( 'requests', 'daily_limit' ) );

		// The add-on's own answer still counts: no from the filter stays no.
		remove_all_filters( 'review_captain_pro_settings_writable' );
		$this->assertFalse( SettingsPage::pro_field_gate()( 'requests', 'daily_limit' ) );
	}

	/**
	 * Save the requests tab through the settings page.
	 *
	 * @param array<string, string> $values Raw input.
	 */
	private function page_save( array $values ): void {
		( new SettingsPage( $this->plugin() ) )->save_tab( 'requests', array( 'requests' => $values ) );
	}
}
