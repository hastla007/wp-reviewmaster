<?php
declare(strict_types=1);

namespace ReviewCaptain\Tests\Unit\Install;

use ReviewCaptain\Cli\Commands;
use ReviewCaptain\Cli\Output;
use ReviewCaptain\Install\Installer;
use ReviewCaptain\Plugin;
use ReviewCaptain\Tests\TestCase;

/**
 * R7-07: network deactivation removes the cron events on up to 100 sites; `cleanup-cron [--network]`
 * removes the rest and keeps the events where the plugin is still active.
 */
final class InstallerCronCleanupTest extends TestCase {

	private const HOOKS = array( 'review_captain_run_jobs', 'review_captain_daily_maintenance' );

	/**
	 * Network with $count sites, each with both events scheduled.
	 *
	 * @param int $count Sites.
	 */
	private function network( int $count ): void {
		\RC_Test_State::$multisite = true;
		\RC_Test_State::$sites     = range( 1, $count );
		foreach ( \RC_Test_State::$sites as $id ) {
			switch_to_blog( $id );
			foreach ( self::HOOKS as $hook ) {
				wp_schedule_event( time(), 'hourly', $hook );
			}
			restore_current_blog();
		}
	}

	/**
	 * Sites that still have an event.
	 *
	 * @return list<int>
	 */
	private function sites_with_events(): array {
		$out = array();
		foreach ( \RC_Test_State::$sites as $id ) {
			switch_to_blog( $id );
			foreach ( self::HOOKS as $hook ) {
				if ( false !== wp_next_scheduled( $hook ) ) {
					$out[] = $id;
					break;
				}
			}
			restore_current_blog();
		}
		return $out;
	}

	private function commands(): array {
		$out = new class() implements Output {
			public array $lines = array();
			public function log( string $m ): void { $this->lines[] = array( 'log', $m ); }
			public function success( string $m ): void { $this->lines[] = array( 'success', $m ); }
			public function warning( string $m ): void { $this->lines[] = array( 'warning', $m ); }
			public function error( string $m ): void { throw new \RuntimeException( 'cli-error: ' . $m ); }
			public function table( array $rows, array $fields, string $format = 'table' ): void {}
		};
		return array( new Commands( Plugin::instance(), $out ), $out );
	}

	public function test_single_site_deactivation_clears_the_current_site(): void {
		foreach ( self::HOOKS as $hook ) {
			wp_schedule_event( time(), 'hourly', $hook );
		}
		update_option( 'active_plugins', array( plugin_basename( REVIEW_CAPTAIN_FILE ) ) );
		Installer::deactivate();
		foreach ( self::HOOKS as $hook ) {
			$this->assertFalse( wp_next_scheduled( $hook ) );
		}
	}

	public function test_network_deactivation_clears_all_sites_and_restores_the_current_site(): void {
		$this->network( 5 );
		update_site_option( 'active_sitewide_plugins', array( plugin_basename( REVIEW_CAPTAIN_FILE ) => time() ) );
		switch_to_blog( 3 );
		Installer::deactivate( true );
		$this->assertSame( 3, get_current_blog_id() );
		restore_current_blog();
		$this->assertSame( array(), $this->sites_with_events() );
	}

	public function test_network_deactivation_stops_after_the_limit_and_keeps_site_activations(): void {
		$this->network( Installer::NETWORK_CRON_LIMIT + 5 );
		switch_to_blog( 2 );
		update_option( 'active_plugins', array( plugin_basename( REVIEW_CAPTAIN_FILE ) ) );
		restore_current_blog();

		$result = Installer::clear_cron_network( Installer::NETWORK_CRON_LIMIT, false );
		$this->assertTrue( $result['more'] );
		$this->assertSame( Installer::NETWORK_CRON_LIMIT - 1, $result['cleaned'] );
		$this->assertSame( 1, $result['skipped'] );
		$this->assertSame( array_merge( array( 2 ), range( Installer::NETWORK_CRON_LIMIT + 1, Installer::NETWORK_CRON_LIMIT + 5 ) ), $this->sites_with_events() );
		$this->assertSame( 1, get_current_blog_id() );
	}

	public function test_exactly_the_limit_reports_nothing_left(): void {
		$this->network( 3 );
		$result = Installer::clear_cron_network( 3, false );
		$this->assertFalse( $result['more'] );
		$this->assertSame( 3, $result['cleaned'] );
	}

	public function test_cli_network_cleans_the_remaining_sites_beyond_the_limit(): void {
		$this->network( 250 );
		Installer::deactivate( true );
		$this->assertCount( 150, $this->sites_with_events() );

		switch_to_blog( 7 );
		update_option( 'active_plugins', array( plugin_basename( REVIEW_CAPTAIN_FILE ) ) );
		wp_schedule_event( time(), 'hourly', 'review_captain_run_jobs' );
		restore_current_blog();

		list( $c, $out ) = $this->commands();
		$result          = $c->cleanup_cron( array(), array( 'network' => true ) );
		$this->assertSame( array( 7 ), $this->sites_with_events() );
		$this->assertSame( 249, $result['cleaned'] );
		$this->assertSame( 1, $result['skipped'] );
		$this->assertFalse( $result['more'] );
		$this->assertSame( 'success', end( $out->lines )[0] );
	}

	public function test_cli_network_skips_everything_while_network_active(): void {
		$this->network( 3 );
		update_site_option( 'active_sitewide_plugins', array( plugin_basename( REVIEW_CAPTAIN_FILE ) => time() ) );
		list( $c ) = $this->commands();
		$result    = $c->cleanup_cron( array(), array( 'network' => true ) );
		$this->assertSame( 0, $result['cleaned'] );
		$this->assertSame( 3, $result['skipped'] );
		$this->assertSame( array( 1, 2, 3 ), $this->sites_with_events() );
	}

	public function test_cli_current_site_only(): void {
		$this->network( 3 );
		list( $c ) = $this->commands();
		switch_to_blog( 2 );
		$result = $c->cleanup_cron( array(), array() );
		restore_current_blog();
		$this->assertSame( 1, $result['cleaned'] );
		$this->assertSame( array( 1, 3 ), $this->sites_with_events() );
	}

	public function test_cli_network_needs_multisite(): void {
		list( $c ) = $this->commands();
		$this->expectExceptionMessage( 'cli-error' );
		$c->cleanup_cron( array(), array( 'network' => true ) );
	}
}
