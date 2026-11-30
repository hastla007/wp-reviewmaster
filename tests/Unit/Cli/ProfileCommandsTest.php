<?php
/**
 * SET-RC-15: `wp review-captain settings profile list|show|apply`.
 */

declare(strict_types=1);

namespace ReviewCaptain\Tests\Unit\Cli;

use ReviewCaptain\Cli\CliModule;
use ReviewCaptain\Cli\Commands;
use ReviewCaptain\Cli\Output;
use ReviewCaptain\Plugin;
use ReviewCaptain\Security\Capabilities;
use ReviewCaptain\Settings\Settings;
use ReviewCaptain\Settings\SettingsSchema;
use ReviewCaptain\Tests\TestCase;

final class ProfileCommandsTest extends TestCase {

	/** @var object{lines: list<array{0:string,1:string}>, tables: list<array>} */
	private object $out;

	private function commands(): Commands {
		$this->out = new class() implements Output {
			public array $lines  = array();
			public array $tables = array();
			public function log( string $m ): void { $this->lines[] = array( 'log', $m ); }
			public function success( string $m ): void { $this->lines[] = array( 'success', $m ); }
			public function warning( string $m ): void { $this->lines[] = array( 'warning', $m ); }
			public function error( string $m ): void { throw new \RuntimeException( 'cli-error: ' . $m ); }
			public function table( array $rows, array $fields, string $format = 'table' ): void { $this->tables[] = $rows; }
		};
		return new Commands( Plugin::instance(), $this->out );
	}

	private function settings(): Settings {
		$s = Plugin::instance()->settings();
		$s->flush();
		return $s;
	}

	private function seed(): void {
		update_option( Settings::OPTION, array( 'privacy' => array( 'retention_contact_days' => 0 ) ) );
		update_option( Settings::OPTION_VERSION, SettingsSchema::VERSION );
	}

	public function test_definitions(): void {
		$defs = CliModule::definitions();
		foreach ( array( 'list', 'show', 'apply' ) as $sub ) {
			$this->assertArrayHasKey( 'settings profile ' . $sub, $defs );
			$this->assertTrue( method_exists( Commands::class, $defs[ 'settings profile ' . $sub ]['method'] ) );
		}
		$names = array_column( $defs['settings profile apply']['synopsis'], 'name' );
		$this->assertContains( 'dry-run', $names );
		$this->assertContains( 'yes', $names );
	}

	public function test_list_and_show_change_nothing(): void {
		$this->seed();
		$cmd  = $this->commands();
		$list = $cmd->settings_profile_list( array(), array() );
		$this->assertSame( array( 'DE', 'AT', 'CH', 'EU', 'OTHER' ), array_column( $list, 'profile' ) );
		$this->assertGreaterThan( 0, $list[0]['not_reviewed'] );

		$show = array_column( $cmd->settings_profile_show( array( 'ch' ), array() ), null, 'key' );
		$this->assertSame( '0', $show['privacy.retention_contact_days']['current'] );
		$this->assertSame( '365', $show['privacy.retention_contact_days']['proposed'] );
		$this->assertSame( 'not legally reviewed', $show['privacy.retention_contact_days']['review'] );
		$this->assertSame( 'not needed', $show['general.date_format']['review'] );
		$this->assertSame( 0, $this->settings()->get( 'privacy', 'retention_contact_days' ) );

		try {
			$cmd->settings_profile_show( array( 'FR' ), array() );
			$this->fail( 'unknown profile' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'FR', $e->getMessage() );
		}
	}

	public function test_apply_needs_yes_and_user_and_dry_run_saves_nothing(): void {
		$this->seed();
		$cmd = $this->commands();
		foreach ( array( array(), array( 'yes' => true ) ) as $assoc ) {
			try {
				$cmd->settings_profile_apply( array( 'DE' ), $assoc );
				$this->fail( 'needs --yes and --user' );
			} catch ( \RuntimeException $e ) {
				$this->assertStringContainsString( 'cli-error', $e->getMessage() );
			}
		}
		$this->login_with( Capabilities::MANAGE_SETTINGS, Capabilities::MANAGE_PRIVACY );
		$dry = $cmd->settings_profile_apply( array( 'DE' ), array( 'dry-run' => true ) );
		$this->assertContains( 'privacy.retention_contact_days', array_column( $dry['diff'], 'key' ) );
		$this->assertSame( array(), $dry['changed'] );
		$this->assertSame( 0, $this->settings()->get( 'privacy', 'retention_contact_days' ) );
		$this->assertSame( '', $this->settings()->get( 'general', 'country_profile' ) );
	}

	public function test_apply_default_selection_or_given_rows(): void {
		$this->seed();
		$this->login_with( Capabilities::MANAGE_SETTINGS, Capabilities::MANAGE_PRIVACY );
		$cmd    = $this->commands();
		$result = $cmd->settings_profile_apply( array( 'DE' ), array( 'yes' => true, 'rows' => 'general.date_format,access.settings_roles' ) );
		$this->assertSame( array( 'general.date_format' ), $result['changed'] );
		$this->assertSame( 0, $this->settings()->get( 'privacy', 'retention_contact_days' ) );
		$this->assertContains( array( 'warning', 'Skipped (not in the profile, unchanged or without permission): access.settings_roles' ), $this->out->lines );

		$result = $cmd->settings_profile_apply( array( 'DE' ), array( 'yes' => true ) );
		$this->assertContains( 'privacy.retention_contact_days', $result['changed'] );
		$this->assertNotContains( 'submissions.captcha_provider', $result['changed'], 'not ticked by default' );
		$this->assertSame( 365, $this->settings()->get( 'privacy', 'retention_contact_days' ) );
		$this->assertSame( 'none', $this->settings()->get( 'submissions', 'captcha_provider' ) );
		$this->assertSame( 'DE', $this->settings()->get( 'general', 'country_profile' ) );
		$this->assertStringContainsString( 'Not legally reviewed', implode( "\n", array_column( $this->out->lines, 1 ) ) );
	}

	public function test_privacy_rows_are_skipped_without_manage_privacy(): void {
		$this->seed();
		$this->login_with( Capabilities::MANAGE_SETTINGS );
		$result = $this->commands()->settings_profile_apply( array( 'AT' ), array( 'yes' => true ) );
		$this->assertContains( 'general.date_format', $result['changed'] );
		$this->assertSame( 0, $this->settings()->get( 'privacy', 'retention_contact_days' ) );
	}
}
