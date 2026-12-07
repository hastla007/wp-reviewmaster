<?php
/**
 * Activation, upgrade and multisite installation.
 *
 * @package ReviewCaptain
 */

declare(strict_types=1);

namespace ReviewCaptain\Install;

use ReviewCaptain\Security\Capabilities;

/**
 * Installer. Schema work never runs on frontend requests.
 */
final class Installer {

	/**
	 * Activation hook.
	 *
	 * @param bool $network_wide Network activation.
	 */
	public static function activate( bool $network_wide = false ): void {
		// When activated by WP-CLI or network-wide, plugins_loaded has already passed without this
		// plugin, so no module listens to review_captain_installed yet (QA F-02). Boot is idempotent.
		\ReviewCaptain\Plugin::boot();
		if ( is_multisite() && $network_wide ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::install_site();
				restore_current_blog();
			}
			return;
		}
		self::install_site();
	}

	/**
	 * Sites the network deactivation cleans up synchronously (multisite.md §3); the rest is left to
	 * `wp review-captain cleanup-cron --network` or the next activation.
	 */
	public const NETWORK_CRON_LIMIT = 100;

	/**
	 * Sites read per get_sites() call when cleaning up the network.
	 */
	private const SITE_BATCH = 100;

	/**
	 * Deactivation hook: stop scheduled events, keep all data. Network-wide: on up to
	 * NETWORK_CRON_LIMIT sites (R7-07).
	 *
	 * @param bool $network_wide Network deactivation.
	 */
	public static function deactivate( bool $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			// During the hook the plugin is still listed as network-active; only a separate site
			// activation keeps the events on a site.
			self::clear_cron_network( self::NETWORK_CRON_LIMIT, false );
			return;
		}
		self::clear_cron();
	}

	/**
	 * Remove the plugin's WP-Cron events and Action Scheduler actions on the current site.
	 */
	public static function clear_cron(): void {
		wp_clear_scheduled_hook( 'review_captain_run_jobs' );
		wp_clear_scheduled_hook( 'review_captain_daily_maintenance' );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'review_captain_run_jobs', array(), 'review-captain' );
			as_unschedule_all_actions( 'review_captain_daily_maintenance', array(), 'review-captain' );
		}
	}

	/**
	 * Remove the events on the sites of the network, skipping sites where the plugin stays active
	 * (there the events are needed and would be scheduled again on the next admin request).
	 *
	 * @param int  $limit           Max. sites to visit (0 = all).
	 * @param bool $network_counts  Whether a network activation counts as "active" (false during
	 *                              the network deactivation hook, true for WP-CLI).
	 * @return array{cleaned: int, skipped: int, more: bool} Sites cleaned, sites skipped, whether
	 *                                                      sites beyond $limit were left out.
	 */
	public static function clear_cron_network( int $limit = 0, bool $network_counts = true ): array {
		$result = array(
			'cleaned' => 0,
			'skipped' => 0,
			'more'    => false,
		);
		if ( ! is_multisite() ) {
			++$result[ self::clear_cron_unless_active( $network_counts ) ? 'cleaned' : 'skipped' ];
			return $result;
		}
		$offset = 0;
		while ( true ) {
			$number = self::SITE_BATCH;
			if ( $limit > 0 ) {
				// One more than allowed, to know whether sites were left out.
				$number = min( self::SITE_BATCH, $limit - $offset + 1 );
			}
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => $number,
					'offset' => $offset,
				)
			);
			foreach ( $site_ids as $site_id ) {
				if ( $limit > 0 && $offset >= $limit ) {
					$result['more'] = true;
					return $result;
				}
				++$offset;
				switch_to_blog( (int) $site_id );
				++$result[ self::clear_cron_unless_active( $network_counts ) ? 'cleaned' : 'skipped' ];
				restore_current_blog();
			}
			if ( count( $site_ids ) < $number ) {
				return $result;
			}
		}
	}

	/**
	 * Remove the events on the current site unless the plugin is active there (site activation,
	 * optionally network activation).
	 *
	 * @param bool $network_counts Whether a network activation counts as active.
	 * @return bool Whether the events were removed.
	 */
	public static function clear_cron_unless_active( bool $network_counts = true ): bool {
		$basename = plugin_basename( REVIEW_CAPTAIN_FILE );
		$active   = in_array( $basename, (array) get_option( 'active_plugins', array() ), true )
			|| ( $network_counts && is_multisite() && array_key_exists( $basename, (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		if ( $active ) {
			return false;
		}
		self::clear_cron();
		return true;
	}

	/**
	 * New site in a network where the plugin is network-active.
	 *
	 * @param \WP_Site $site Site.
	 */
	public static function on_new_site( $site ): void {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( plugin_basename( REVIEW_CAPTAIN_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::install_site();
		restore_current_blog();
	}

	/**
	 * Upgrade on admin_init if schema version is behind.
	 */
	public static function maybe_upgrade(): void {
		$installed = (int) get_option( Schema::OPTION_VERSION, 0 );
		if ( $installed >= Schema::VERSION ) {
			return;
		}
		// Lock against concurrent upgrades.
		if ( ! add_option( 'review_captain_upgrade_lock', time(), '', false ) ) {
			$since = (int) get_option( 'review_captain_upgrade_lock', 0 );
			if ( $since > time() - 300 ) {
				return;
			}
			update_option( 'review_captain_upgrade_lock', time(), false );
		}
		try {
			self::install_site();
		} finally {
			delete_option( 'review_captain_upgrade_lock' );
		}
	}

	/**
	 * Install/upgrade the current site (idempotent).
	 */
	public static function install_site(): void {
		$from = (int) get_option( Schema::OPTION_VERSION, 0 );
		// Settings migration first: before the DB version is written, a new site is still recognisable (E5).
		\ReviewCaptain\Settings\SettingsMigrator::maybe_run();
		Schema::install();
		Migrator::run( $from, Schema::VERSION );
		Capabilities::install();
		update_option( Schema::OPTION_VERSION, Schema::VERSION, false );
		if ( false === get_option( 'review_captain_installed_at', false ) ) {
			add_option( 'review_captain_installed_at', gmdate( 'Y-m-d H:i:s' ), '', false );
		}
		/**
		 * Fires after the core schema is installed/upgraded for the current site.
		 *
		 * @param int $from Previous schema version.
		 * @param int $to   New schema version.
		 */
		do_action( 'review_captain_installed', $from, Schema::VERSION );
	}
}
