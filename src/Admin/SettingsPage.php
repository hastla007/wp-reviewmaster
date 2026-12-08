<?php
/**
 * Settings page with tabs (SET-007, SET-009..SET-019).
 *
 * @package ReviewCaptain
 */

declare(strict_types=1);

namespace ReviewCaptain\Admin;

use ReviewCaptain\Audit\SettingsChanges;
use ReviewCaptain\Plugin;
use ReviewCaptain\Security\Capabilities;
use ReviewCaptain\Settings\CountryPresets;
use ReviewCaptain\Settings\Settings;
use ReviewCaptain\Settings\SettingsSchema;

/**
 * Renders fields from SettingsSchema automatically; saves only the submitted tab.
 */
final class SettingsPage {

	public const SLUG = 'review-captain-settings';

	/**
	 * Input name of the settings array.
	 */
	public const INPUT = 'review_captain_settings';

	/**
	 * Transient prefix for a pending import preview.
	 */
	private const IMPORT_TRANSIENT = 'review_captain_import_';

	/**
	 * Max import size in bytes.
	 */
	private const IMPORT_MAX_BYTES = 200000;

	/**
	 * Transient prefix for field errors of the last save (SET-RC-19).
	 */
	private const ERRORS_TRANSIENT = 'review_captain_settings_errors_';

	/**
	 * Characters of a refused input kept to show it again (longer than every text field's limit).
	 */
	private const GIVEN_MAX = 20000;

	/**
	 * Role keys of the access tab and the capability each one grants (SET-RC-16: all seven).
	 */
	private const ROLE_CAPS = Capabilities::ROLE_KEYS;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( private Plugin $plugin ) {}

	/**
	 * Field errors of the last save of the rendered tab: errors and given values by key (SET-RC-19).
	 *
	 * @var array{errors: array<string, string>, given: array<string, string>}
	 */
	private array $field_errors = array(
		'errors' => array(),
		'given'  => array(),
	);

	/**
	 * Settings service.
	 */
	private function settings(): Settings {
		return $this->plugin->settings();
	}

	/**
	 * Transfer helper.
	 */
	private function transfer(): ConfigTransfer {
		return new ConfigTransfer( $this->settings() );
	}

	/**
	 * Whether add-on fields (owner 'pro') may be written (the add-on opts in; the core never does).
	 */
	public static function pro_writable(): bool {
		/**
		 * Filter whether add-on settings fields (owner 'pro') are editable on the settings page.
		 * The add-on that registered them answers; the core has no opinion of its own.
		 *
		 * @param bool $writable Default false.
		 */
		return (bool) apply_filters( 'review_captain_pro_settings_writable', false );
	}

	/**
	 * Whether one add-on field (owner 'pro') may be written. Each add-on feature answers for its
	 * own fields only; the answer of the shared filter above is the default, so an add-on that
	 * only knows the shared filter keeps working (decision of 24.11.2026: write permission per field).
	 *
	 * @param string    $tab           Tab key.
	 * @param string    $key           Field key.
	 * @param bool|null $shared_answer Answer of the shared filter (null = ask it now).
	 */
	public static function pro_field_writable( string $tab, string $key, ?bool $shared_answer = null ): bool {
		/**
		 * Filter whether one add-on settings field (owner 'pro') may be written – on the settings
		 * page, by the import (page and WP-CLI) and by `wp review-captain settings set`. The
		 * manage_settings check and the tab rights stay in force regardless of the answer.
		 *
		 * @param bool   $writable Default: answer of `review_captain_pro_settings_writable`.
		 * @param string $tab      Tab key.
		 * @param string $key      Field key.
		 */
		return (bool) apply_filters( 'review_captain_pro_field_writable', $shared_answer ?? self::pro_writable(), $tab, $key );
	}

	/**
	 * Per-field write check for add-on fields as a callable (tab, key) → bool. The shared filter
	 * is asked once per call of this method; the per-field filter once per field.
	 *
	 * @return \Closure(string, string): bool
	 */
	public static function pro_field_gate(): \Closure {
		$shared = self::pro_writable();
		$schema = SettingsSchema::fields();
		return static fn( string $tab, string $key ): bool => self::pro_field_writable( $tab, $key, $shared )
			&& self::capability_allows( (array) ( $schema[ $tab ][ $key ] ?? array() ) );
	}

	/**
	 * Second check for add-on fields that name their own capability (K-CAP): writing needs it as
	 * well, whatever the add-on's filter answers. Fields without one rely on the filter alone.
	 *
	 * @param array<string, mixed> $field Field definition.
	 */
	private static function capability_allows( array $field ): bool {
		$cap = $field['capability'] ?? null;
		return ! is_string( $cap ) || '' === $cap || ConfigTransfer::readable( $field );
	}

	/**
	 * Whether the current user may write a tab. Privacy needs manage_privacy, access needs
	 * promote_users in addition to manage_settings (no privilege escalation via roles tab).
	 *
	 * @param string $tab Tab.
	 */
	public static function can_write_tab( string $tab ): bool {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return false;
		}
		if ( 'privacy' === $tab ) {
			return current_user_can( Capabilities::MANAGE_PRIVACY );
		}
		if ( 'access' === $tab ) {
			return current_user_can( 'promote_users' );
		}
		return true;
	}

	/**
	 * Tabs the current user may write.
	 *
	 * @return list<string>
	 */
	public static function writable_tabs(): array {
		return array_values( array_filter( array_keys( SettingsSchema::tabs() ), array( self::class, 'can_write_tab' ) ) );
	}

	/**
	 * Current tab from request.
	 */
	public static function current_tab(): string {
		$tab = View::req( $_GET, 'tab', 'general' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return array_key_exists( $tab, SettingsSchema::tabs() ) ? $tab : 'general';
	}

	/**
	 * Tab URL.
	 *
	 * @param string               $tab  Tab.
	 * @param array<string, mixed> $args Extra args.
	 */
	public static function tab_url( string $tab, array $args = array() ): string {
		return View::page_url( self::SLUG, array_merge( array( 'tab' => $tab ), $args ) );
	}

	// ---------------------------------------------------------------------------------------------
	// Write logic.

	/**
	 * Fill role lists of the access tab that are not stored yet from the roles that hold the
	 * capability today (SET-RC-16). Older versions stored only moderate_roles and settings_roles;
	 * mapping the others from the real role state keeps later imports, resets and saves from
	 * revoking a capability granted outside the plugin. Runs once per missing key; no audit entry,
	 * because no right changes.
	 *
	 * @param Settings $settings Settings.
	 * @return bool Whether the option was written.
	 */
	public static function migrate_access( Settings $settings ): bool {
		$stored = get_option( Settings::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$access = isset( $stored['access'] ) && is_array( $stored['access'] ) ? $stored['access'] : array();
		$filled = false;
		foreach ( self::ROLE_CAPS as $key => $cap ) {
			if ( array_key_exists( $key, $access ) ) {
				continue;
			}
			$access[ $key ] = array_values( array_unique( array_merge( array( 'administrator' ), Capabilities::holders( $cap ) ) ) );
			$filled         = true;
		}
		if ( ! $filled ) {
			return false;
		}
		$stored['access'] = $access;
		update_option( Settings::OPTION, $stored, true );
		$settings->flush();
		return true;
	}

	/**
	 * Save one tab. Only the given tab is processed; Pro fields stay untouched unless Pro opts in.
	 * Invalid values are not corrected but reported per field and keep their stored value
	 * (SET-RC-19); fields of a failed cross-check keep their stored values together.
	 *
	 * @param string               $tab   Tab key.
	 * @param array<string, mixed> $input Raw (unslashed) input keyed by tab.
	 * @return array{changed: list<string>, invalid: list<string>, errors: array<string, string>, given: array<string, string>}
	 */
	public function save_tab( string $tab, array $input ): array {
		if ( 'access' === $tab ) {
			self::migrate_access( $this->settings() );
		}
		$fields  = SettingsSchema::fields()[ $tab ] ?? array();
		$raw     = isset( $input[ $tab ] ) && is_array( $input[ $tab ] ) ? $input[ $tab ] : array();
		$pro     = self::pro_field_gate();
		$current = $this->settings()->all();
		$values  = $current;
		$errors  = array();
		$given   = array();
		$open    = array();

		foreach ( $fields as $key => $field ) {
			if ( ( 'pro' === $field['owner'] && ! $pro( $tab, $key ) ) || ! empty( $field['internal'] ) ) {
				continue;
			}
			$open[] = $key;
			if ( 'bool' === $field['type'] ) {
				$values[ $tab ][ $key ] = SettingsSchema::sanitize_value( $field, $raw[ $key ] ?? false );
				continue;
			}
			if ( ! array_key_exists( $key, $raw ) ) {
				continue;
			}
			[ $value, $error ] = SettingsSchema::validate_value( $field, $raw[ $key ] );
			if ( null !== $error ) {
				$errors[ $key ] = $error;
				$given[ $key ]  = is_scalar( $raw[ $key ] ) ? mb_substr( (string) $raw[ $key ], 0, self::GIVEN_MAX ) : '';
				continue;
			}
			$values[ $tab ][ $key ] = $value;
		}

		foreach ( SettingsSchema::cross_check( $tab, (array) ( $values[ $tab ] ?? array() ) ) as $check ) {
			$involved = array_values( array_map( 'strval', (array) ( $check['fields'] ?? array() ) ) );
			if ( ! $involved || array_diff( $involved, $open ) ) {
				continue; // Never report on fields the user cannot change here.
			}
			foreach ( $involved as $key ) {
				$values[ $tab ][ $key ] = $current[ $tab ][ $key ] ?? null;
				$errors[ $key ]       ??= (string) ( $check['message'] ?? '' );
				if ( ! isset( $given[ $key ] ) && array_key_exists( $key, $raw ) && is_scalar( $raw[ $key ] ) ) {
					$given[ $key ] = mb_substr( (string) $raw[ $key ], 0, self::GIVEN_MAX );
				}
			}
		}

		if ( 'privacy' === $tab ) {
			[ $values['privacy'], $error ] = SettingsSchema::guard_uninstall( (array) $values['privacy'], (array) ( $current['privacy'] ?? array() ), $raw['uninstall_confirm_word'] ?? null );
			if ( null !== $error ) {
				$errors['delete_data_on_uninstall'] = $error;
			}
		}

		if ( 'access' === $tab ) {
			$existing = array_keys( wp_roles()->role_objects );
			foreach ( array_keys( self::ROLE_CAPS ) as $key ) {
				$roles                    = array_values( array_intersect( (array) ( $values['access'][ $key ] ?? array() ), $existing ) );
				$values['access'][ $key ] = array_values( array_unique( array_merge( array( 'administrator' ), $roles ) ) );
			}
			$values['access'] = self::keep_unheld_role_keys( $values['access'], $current['access'] ?? array() );
		}

		$changed = $this->settings()->save( $values );
		if ( 'access' === $tab ) {
			$this->sync_roles( $values['access'] );
		}
		if ( $changed ) {
			$this->plugin->audit()->record(
				'settings.changed',
				'settings',
				$tab,
				array(
					'tab'     => $tab,
					'fields'  => $changed,
					'changes' => SettingsChanges::between( $current, $values, $changed ),
				)
			);
		}
		$ids = array();
		foreach ( $errors as $key => $message ) {
			$ids[ $tab . '-' . $key ] = $message;
		}
		return array(
			'changed' => $changed,
			'invalid' => array_keys( $ids ),
			'errors'  => $ids,
			'given'   => $given,
		);
	}

	/**
	 * Apply role selections to capabilities (administrator always keeps everything). Only
	 * capabilities the acting user holds are touched; one audit entry per capability whose
	 * holders actually changed (SET-RC-16).
	 *
	 * @param array<string, mixed> $access Access tab values.
	 */
	private function sync_roles( array $access ): void {
		foreach ( self::ROLE_CAPS as $key => $cap ) {
			if ( ! current_user_can( $cap ) ) {
				// Only capabilities the acting user holds may be (re)assigned (capabilities.md §3).
				continue;
			}
			$roles  = array_values( array_unique( array_merge( array( 'administrator' ), array_map( 'strval', (array) ( $access[ $key ] ?? array() ) ) ) ) );
			$before = Capabilities::holders( $cap );
			Capabilities::sync_roles( $cap, $roles );
			$after = Capabilities::holders( $cap );
			$a     = $before;
			$b     = $after;
			sort( $a );
			sort( $b );
			if ( $a === $b ) {
				continue;
			}
			$this->plugin->audit()->record(
				'roles.capabilities_changed',
				'capability',
				$cap,
				array(
					'capability' => $cap,
					'from'       => $before,
					'roles'      => $after,
				)
			);
		}
	}

	/**
	 * Keep the stored role list for every capability the acting user does not hold, so the roles
	 * tab (save, import, reset, restore) can never hand out a capability its user lacks.
	 *
	 * @param array<string, mixed> $access  New access tab values.
	 * @param array<string, mixed> $current Stored access tab values.
	 * @return array<string, mixed>
	 */
	public static function keep_unheld_role_keys( array $access, array $current ): array {
		$defaults = SettingsSchema::defaults()['access'] ?? array();
		foreach ( self::ROLE_CAPS as $key => $cap ) {
			if ( ! current_user_can( $cap ) ) {
				$access[ $key ] = $current[ $key ] ?? ( $defaults[ $key ] ?? array( 'administrator' ) );
			}
		}
		return $access;
	}

	/**
	 * After a bulk write (reset/import/restore): put back role lists the user may not change.
	 *
	 * @param array<string, mixed> $before Access tab values before the write.
	 */
	private function restore_unheld_role_keys( array $before ): void {
		$all  = $this->settings()->all();
		$kept = self::keep_unheld_role_keys( (array) ( $all['access'] ?? array() ), $before );
		if ( $kept !== ( $all['access'] ?? array() ) ) {
			$all['access'] = $kept;
			$this->settings()->save( $all );
		}
	}

	/**
	 * Reset tabs to defaults (reviews untouched). Returns reset tabs.
	 *
	 * @param list<string> $tabs Requested tabs.
	 * @return list<string>
	 */
	public function reset_tabs( array $tabs ): array {
		$tabs = array_values( array_intersect( $tabs, self::writable_tabs(), self::resettable_tabs() ) );
		if ( ! $tabs ) {
			return array();
		}
		self::migrate_access( $this->settings() );
		$this->transfer()->backup();
		$all    = $this->settings()->all();
		$before = (array) ( $all['access'] ?? array() );
		$this->settings()->reset( $tabs );
		if ( in_array( 'access', $tabs, true ) ) {
			$this->restore_unheld_role_keys( $before );
			$this->sync_roles( $this->settings()->all()['access'] ?? array() );
		}
		$after = $this->settings()->all();
		$this->plugin->audit()->record(
			'settings.reset',
			'settings',
			implode( ',', $tabs ),
			array(
				'fields'  => $tabs,
				'changes' => SettingsChanges::between( $all, $after, self::changed_keys( $all, $after ) ),
			)
		);
		return $tabs;
	}

	/**
	 * Tabs with own (core) fields; a reset never touches add-on fields, so other tabs (requests)
	 * have nothing to reset.
	 *
	 * @return list<string>
	 */
	public static function resettable_tabs(): array {
		$out = array();
		foreach ( SettingsSchema::fields() as $tab => $fields ) {
			foreach ( $fields as $field ) {
				if ( 'core' === $field['owner'] && empty( $field['internal'] ) ) {
					$out[] = (string) $tab;
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * "tab.key" names whose value differs between two settings states.
	 *
	 * @param array<string, mixed> $before Before.
	 * @param array<string, mixed> $after  After.
	 * @return list<string>
	 */
	public static function changed_keys( array $before, array $after ): array {
		$out = array();
		foreach ( SettingsSchema::fields() as $tab => $fields ) {
			foreach ( array_keys( $fields ) as $key ) {
				if ( ( $before[ $tab ][ $key ] ?? null ) !== ( $after[ $tab ][ $key ] ?? null ) ) {
					$out[] = $tab . '.' . $key;
				}
			}
		}
		return $out;
	}

	// ---------------------------------------------------------------------------------------------
	// Handlers (admin-post).

	/**
	 * Handler: save current tab.
	 */
	public function handle_save(): void {
		Capabilities::verify_request( Capabilities::MANAGE_SETTINGS, 'save_settings' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$tab   = sanitize_key( wp_unslash( (string) ( $_POST['tab'] ?? '' ) ) );
		$input = isset( $_POST[ self::INPUT ] ) && is_array( $_POST[ self::INPUT ] ) ? wp_unslash( $_POST[ self::INPUT ] ) : array();
		// phpcs:enable
		if ( ! array_key_exists( $tab, SettingsSchema::tabs() ) ) {
			$tab = 'general';
		}
		if ( ! self::can_write_tab( $tab ) ) {
			View::redirect( Notices::url( self::tab_url( $tab ), 'tab_forbidden' ) );
			return;
		}
		$result = $this->save_tab( $tab, $input );
		if ( $result['invalid'] ) {
			set_transient(
				self::ERRORS_TRANSIENT . get_current_user_id(),
				array(
					'tab'    => $tab,
					'errors' => $result['errors'],
					'given'  => $result['given'],
				),
				10 * MINUTE_IN_SECONDS
			);
			View::redirect( Notices::url( self::tab_url( $tab ), 'saved_invalid', $result['invalid'] ) );
			return;
		}
		$code = $result['changed'] ? 'saved' : 'unchanged';
		if ( in_array( 'submissions.captcha_provider', $result['changed'], true ) ) {
			// Cached pages keep the old form until the page cache is cleared (P2-17).
			$code = 'saved_captcha_cache';
		}
		View::redirect( Notices::url( self::tab_url( $tab ), $code ) );
	}

	/**
	 * Handler: reset settings (tab or all) – requires confirmation.
	 */
	public function handle_reset(): void {
		Capabilities::verify_request( Capabilities::MANAGE_SETTINGS, 'reset_settings' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$tab     = sanitize_key( wp_unslash( (string) ( $_POST['tab'] ?? 'privacy' ) ) );
		$scope   = sanitize_key( wp_unslash( (string) ( $_POST['scope'] ?? 'tab' ) ) );
		$confirm = ! empty( $_POST['confirm'] );
		// phpcs:enable
		$back = self::tab_url( array_key_exists( $tab, SettingsSchema::tabs() ) ? $tab : 'privacy' );
		if ( ! $confirm ) {
			View::redirect( Notices::url( $back, 'confirm_required' ) );
			return;
		}
		$tabs = 'all' === $scope ? array_keys( SettingsSchema::tabs() ) : array( $tab );
		$done = $this->reset_tabs( $tabs );
		View::redirect( Notices::url( $back, $done ? 'reset_done' : 'tab_forbidden' ) );
	}

	/**
	 * Handler: download configuration export (JSON).
	 */
	public function handle_export(): void {
		Capabilities::verify_request( Capabilities::MANAGE_SETTINGS, 'export_settings' );
		// P1-8: contact data of the operator only when the box was ticked.
		$with_contacts = '1' === View::req( $_POST, 'with_contacts' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$doc           = $this->transfer()->export( $with_contacts );
		$this->plugin->audit()->record(
			'settings.exported',
			'settings',
			'',
			array(
				'version'       => SettingsSchema::VERSION,
				'with_contacts' => $with_contacts,
			)
		);
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="review-captain-settings-' . gmdate( 'Y-m-d' ) . '.json"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo wp_json_encode( $doc, JSON_PRETTY_PRINT ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download.
		exit;
	}

	/**
	 * Handler: upload/paste a configuration and create a preview.
	 */
	public function handle_import_preview(): void {
		Capabilities::verify_request( Capabilities::MANAGE_SETTINGS, 'import_settings' );
		$json = $this->read_import_payload();
		$back = self::tab_url( 'advanced' );
		if ( null === $json ) {
			View::redirect( Notices::url( $back, 'import_invalid' ) );
			return;
		}
		$preview = $this->transfer()->preview( $json, self::writable_tabs(), self::pro_field_gate() );
		if ( null === $preview ) {
			View::redirect( Notices::url( $back, 'import_invalid' ) );
			return;
		}
		if ( self::migrate_access( $this->settings() ) ) {
			// Role lists missing in the file must keep today's roles, not the defaults.
			$preview = (array) $this->transfer()->preview( $json, self::writable_tabs(), self::pro_field_gate() );
		}
		if ( ! $preview['diff'] ) {
			View::redirect( Notices::url( $back, 'import_empty' ) );
			return;
		}
		set_transient( self::IMPORT_TRANSIENT . get_current_user_id(), $preview, 15 * MINUTE_IN_SECONDS );
		View::redirect( Notices::url( self::tab_url( 'advanced', array( 'import' => 'preview' ) ), 'import_preview' ) );
	}

	/**
	 * Handler: apply or discard a pending import.
	 */
	public function handle_import_apply(): void {
		Capabilities::verify_request( Capabilities::MANAGE_SETTINGS, 'import_apply' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$decision = sanitize_key( wp_unslash( (string) ( $_POST['decision'] ?? '' ) ) );
		$key      = self::IMPORT_TRANSIENT . get_current_user_id();
		$preview  = get_transient( $key );
		delete_transient( $key );
		$back = self::tab_url( 'advanced' );
		if ( 'apply' !== $decision ) {
			View::redirect( Notices::url( $back, 'import_discarded' ) );
			return;
		}
		if ( ! is_array( $preview ) || ! isset( $preview['values'], $preview['tabs'] ) ) {
			View::redirect( Notices::url( $back, 'import_expired' ) );
			return;
		}
		// Re-check permissions per tab at apply time.
		$tabs = array_values( array_intersect( (array) $preview['tabs'], self::writable_tabs() ) );
		$changed = $this->apply_import( (array) $preview['values'], $tabs );
		View::redirect( Notices::url( $back, $changed ? 'import_applied' : 'import_empty' ) );
	}

	/**
	 * Apply a previewed import: backup, save, sync roles, audit.
	 *
	 * @param array<string, array<string, mixed>> $values Previewed values.
	 * @param list<string>                        $tabs   Tabs to apply.
	 * @return list<string> Changed keys.
	 */
	public function apply_import( array $values, array $tabs ): array {
		self::migrate_access( $this->settings() );
		$before  = $this->settings()->all();
		$current = $before;
		$pro     = self::pro_field_gate();
		$schema  = SettingsSchema::fields();
		foreach ( $tabs as $tab ) {
			if ( isset( $values[ $tab ] ) && is_array( $values[ $tab ] ) ) {
				$current[ $tab ] = $values[ $tab ];
				foreach ( $schema[ $tab ] ?? array() as $key => $field ) {
					if ( 'pro' === $field['owner'] && ! $pro( $tab, $key ) && array_key_exists( $key, (array) ( $before[ $tab ] ?? array() ) ) ) {
						// The add-on stopped allowing writes since the preview: keep its stored value.
						$current[ $tab ][ $key ] = $before[ $tab ][ $key ];
					}
				}
			}
		}
		if ( in_array( 'access', $tabs, true ) ) {
			foreach ( array_keys( self::ROLE_CAPS ) as $role_key ) {
				$current['access'][ $role_key ] = array_values( array_unique( array_merge( array( 'administrator' ), (array) ( $current['access'][ $role_key ] ?? array() ) ) ) );
			}
			$current['access'] = self::keep_unheld_role_keys( $current['access'], $this->settings()->all()['access'] ?? array() );
		}
		$changed = $this->transfer()->apply( $current );
		if ( in_array( 'access', $tabs, true ) ) {
			$this->sync_roles( $current['access'] );
		}
		$this->plugin->audit()->record(
			'settings.imported',
			'settings',
			'',
			array(
				'fields'  => $changed,
				'changes' => SettingsChanges::between( $before, $current, $changed ),
			)
		);
		return $changed;
	}

	/**
	 * Apply selected rows of a country profile (SET-RC-15). Never silent: only rows named in $ids are
	 * taken, and only those that change something and that the user may write (privacy rows need
	 * manage_privacy, add-on rows the add-on's consent). The rows run through the import preview
	 * (ConfigTransfer::preview(): sanitizing, cross-checks, uninstall guard), a backup is made, the
	 * profile key and time are stored (general.country_profile, general.country_profile_applied_at)
	 * and one audit entry `settings.country_profile` lists old and new values and the applied rows
	 * that are not legally reviewed yet.
	 *
	 * @param string       $profile Profile key.
	 * @param list<string> $ids     Selected row ids ('tab.key').
	 * @return array{changed: list<string>, skipped: list<string>, unreviewed: list<string>}|null Null for an unknown profile.
	 */
	public function apply_country_profile( string $profile, array $ids ): ?array {
		$profile = strtoupper( trim( $profile ) );
		$rows    = CountryPresets::preview( $profile, $this->settings()->all(), array( self::class, 'can_write_tab' ), self::pro_field_gate() );
		if ( null === $rows ) {
			return null;
		}
		$ids        = array_values( array_unique( array_map( 'strval', $ids ) ) );
		$take       = array();
		$unreviewed = array();
		foreach ( $rows as $row ) {
			if ( ! in_array( $row['id'], $ids, true ) || ! $row['changes'] || ! $row['writable'] ) {
				continue;
			}
			$take[] = $row['id'];
			if ( CountryPresets::unreviewed( $row ) ) {
				$unreviewed[] = $row['id'];
			}
		}
		$skipped = array_values( array_diff( $ids, $take ) );
		$none    = array(
			'changed'    => array(),
			'skipped'    => $skipped,
			'unreviewed' => array(),
		);
		if ( ! $take ) {
			return $none;
		}
		$preview = $this->transfer()->preview( (string) wp_json_encode( CountryPresets::document( $profile, $take ) ), self::writable_tabs(), self::pro_field_gate() );
		if ( null === $preview || ! $preview['diff'] ) {
			return $none;
		}
		$before = $this->settings()->all();
		$values = $preview['values'];
		// Only the selected rows: anything else the preview touched (none expected) keeps its value.
		foreach ( $preview['diff'] as $diff ) {
			if ( ! in_array( $diff['tab'] . '.' . $diff['key'], $take, true ) ) {
				$values[ $diff['tab'] ][ $diff['key'] ] = $before[ $diff['tab'] ][ $diff['key'] ] ?? null;
			}
		}
		$values['general']['country_profile']            = $profile;
		$values['general']['country_profile_applied_at'] = gmdate( 'Y-m-d H:i:s' );
		$changed = $this->transfer()->apply( $values );
		$applied = array_values( array_intersect( $changed, $take ) );
		$this->plugin->audit()->record(
			'settings.country_profile',
			'settings',
			$profile,
			array(
				'profile'    => $profile,
				'fields'     => $changed,
				'changes'    => SettingsChanges::between( $before, $values, $changed ),
				'unreviewed' => array_values( array_intersect( $unreviewed, $applied ) ),
			)
		);
		return array(
			'changed'    => $applied,
			'skipped'    => $skipped,
			'unreviewed' => array_values( array_intersect( $unreviewed, $applied ) ),
		);
	}

	/**
	 * Handler: restore the settings backup.
	 */
	public function handle_rollback(): void {
		Capabilities::verify_request( Capabilities::MANAGE_SETTINGS, 'rollback_settings' );
		$back = self::tab_url( 'advanced' );
		if ( count( self::writable_tabs() ) < count( SettingsSchema::tabs() ) ) {
			// A full restore touches every tab; only users who may write all tabs may do it.
			View::redirect( Notices::url( $back, 'tab_forbidden' ) );
			return;
		}
		self::migrate_access( $this->settings() );
		$all     = $this->settings()->all();
		$before  = (array) ( $all['access'] ?? array() );
		$changed = $this->transfer()->rollback();
		if ( null === $changed ) {
			View::redirect( Notices::url( $back, 'rollback_missing' ) );
			return;
		}
		$this->settings()->flush();
		// A backup from before the role matrix lacks some role lists: map them from today's roles.
		self::migrate_access( $this->settings() );
		$this->restore_unheld_role_keys( $before );
		$this->sync_roles( $this->settings()->all()['access'] ?? array() );
		$after = $this->settings()->all();
		$this->plugin->audit()->record(
			'settings.restored',
			'settings',
			'',
			array(
				'fields'  => $changed,
				'changes' => SettingsChanges::between( $all, $after, self::changed_keys( $all, $after ) ),
			)
		);
		View::redirect( Notices::url( $back, 'rollback_done' ) );
	}

	/**
	 * Handler: apply the selected rows of a country profile (SET-RC-15). Needs the nonce,
	 * manage_settings, at least one ticked row and, when a ticked row is not legally reviewed, the
	 * tick "I have noted …". Rows of tabs the user may not write are skipped.
	 */
	public function handle_country_profile(): void {
		Capabilities::verify_request( Capabilities::MANAGE_SETTINGS, 'country_profile' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$profile = strtoupper( sanitize_key( wp_unslash( (string) ( $_POST['profile'] ?? '' ) ) ) );
		$raw     = isset( $_POST['rows'] ) && is_array( $_POST['rows'] ) ? wp_unslash( $_POST['rows'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per item below.
		$ids     = array_values( array_filter( array_map( static fn( $id ): string => is_scalar( $id ) ? sanitize_text_field( (string) $id ) : '', (array) $raw ) ) );
		$ack     = ! empty( $_POST['acknowledge_unreviewed'] );
		// phpcs:enable
		$data = CountryPresets::get( $profile );
		if ( null === $data ) {
			View::redirect( Notices::url( self::tab_url( 'general' ), 'country_profile_unknown' ) );
			return;
		}
		// Errors come back with the visitor's own selection and at the form (P5-13).
		$back = self::tab_url(
			'general',
			array(
				'country_profile' => $profile,
				'rows'            => implode( ',', $ids ),
			)
		);
		if ( ! $ids ) {
			View::redirect( Notices::url( $back, 'country_profile_none' ) . '#rc-country-profile-form' );
			return;
		}
		foreach ( $ids as $id ) {
			if ( isset( $data['rows'][ $id ] ) && CountryPresets::unreviewed( $data['rows'][ $id ] ) && ! $ack ) {
				View::redirect( Notices::url( $back, 'country_profile_unconfirmed' ) . '#rc-country-profile-form' );
				return;
			}
		}
		$result = $this->apply_country_profile( $profile, $ids );
		if ( null === $result || ! $result['changed'] ) {
			View::redirect( Notices::url( $back, 'country_profile_empty' ) . '#rc-country-profile-form' );
			return;
		}
		View::redirect( Notices::url( self::tab_url( 'general' ), 'country_profile_applied', array(), count( $result['changed'] ) ) );
	}

	/**
	 * Read import JSON from upload or textarea.
	 */
	private function read_import_payload(): ?string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by caller.
		if ( ! empty( $_FILES['config_file']['tmp_name'] ) && is_string( $_FILES['config_file']['tmp_name'] ) && is_uploaded_file( $_FILES['config_file']['tmp_name'] ) ) {
			$size = (int) ( $_FILES['config_file']['size'] ?? 0 );
			if ( $size <= 0 || $size > self::IMPORT_MAX_BYTES ) {
				return null;
			}
			$json = file_get_contents( $_FILES['config_file']['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			return is_string( $json ) ? $json : null;
		}
		$json = isset( $_POST['config_json'] ) && is_string( $_POST['config_json'] ) ? wp_unslash( $_POST['config_json'] ) : '';
		// phpcs:enable
		$json = trim( $json );
		return '' === $json || strlen( $json ) > self::IMPORT_MAX_BYTES ? null : $json;
	}

	// ---------------------------------------------------------------------------------------------
	// Rendering.

	/**
	 * Page callback.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'review-captain' ), '', array( 'response' => 403 ) );
		}
		$tab = self::current_tab();
		if ( 'access' === $tab ) {
			self::migrate_access( $this->settings() );
		}
		$tabs   = SettingsSchema::tabs();
		$schema = SettingsSchema::fields();
		$values = $this->settings()->all();
		$pro    = self::pro_field_gate();

		$this->field_errors = $this->pending_errors( $tab );

		echo '<div class="wrap rc-admin">';
		echo View::header( __( 'Settings', 'review-captain' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( $this->field_errors['errors'] ) {
			$this->render_error_summary( $tab );
		} else {
			echo Notices::render_current(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Settings sections', 'review-captain' ) . '">';
		foreach ( $tabs as $key => $label ) {
			$active = $key === $tab;
			echo '<a href="' . esc_url( self::tab_url( $key ) ) . '" class="nav-tab' . ( $active ? ' nav-tab-active' : '' ) . '"' . ( $active ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';

		$this->render_tab_notes( $tab );

		$writable = self::can_write_tab( $tab );
		if ( ! $writable ) {
			echo View::notice( 'warning', 'access' === $tab ? __( 'Only users who can assign user roles can change roles.', 'review-captain' ) : __( 'Only users with the “Manage privacy” permission can change these settings.', 'review-captain' ), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		$fields = array_filter( $schema[ $tab ] ?? array(), static fn( $f ) => empty( $f['internal'] ) );
		$hints  = SettingsHints::for_tab( $tab, $this->settings() );
		if ( ! $fields ) {
			// A tab whose fields all come from add-ons (requests): no empty form, no save button.
			echo $hints ? SettingsHints::render( $hints ) : '<p class="description rc-admin-empty-tab">' . esc_html__( 'Settings of extensions appear here.', 'review-captain' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '</div>';
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rc-admin-settings-form">';
		echo View::form_fields( 'save_settings' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="hidden" name="tab" value="' . esc_attr( $tab ) . '" />';

		$sections = 'access' === $tab ? array() : ( SettingsFields::sections()[ $tab ] ?? array() );
		$placed   = array();
		$advanced = array();
		if ( 'access' === $tab ) {
			$placed = $this->render_access_matrix( $fields, (array) ( $values['access'] ?? array() ), $writable );
		}
		foreach ( $fields as $key => $field ) {
			if ( ! empty( $field['advanced'] ) && ! in_array( $key, $placed, true ) ) {
				$advanced[] = $key;
			}
		}
		foreach ( $sections as $heading => $keys ) {
			$keys   = array_values( array_filter( $keys, static fn( $k ) => isset( $fields[ $k ] ) && empty( $fields[ $k ]['advanced'] ) ) );
			$placed = array_merge( $placed, $keys );
			if ( $keys ) {
				$this->render_section( $heading, $tab, $keys, $fields, $values, $writable, $pro );
			}
		}
		// Add-on fields may name their own section heading ('section').
		$own = array();
		foreach ( array_diff( array_keys( $fields ), $placed, $advanced ) as $key ) {
			$heading = $fields[ $key ]['section'] ?? '';
			if ( is_string( $heading ) && '' !== trim( $heading ) ) {
				$own[ trim( $heading ) ][] = $key;
			}
		}
		foreach ( $own as $heading => $keys ) {
			$placed = array_merge( $placed, $keys );
			$this->render_section( (string) $heading, $tab, $keys, $fields, $values, $writable, $pro );
		}
		$rest = array_values( array_diff( array_keys( $fields ), $placed, $advanced ) );
		if ( $rest ) {
			$this->render_section( __( 'More options', 'review-captain' ), $tab, $rest, $fields, $values, $writable, $pro );
		}
		if ( $advanced ) {
			$open = 'advanced' === $tab;
			foreach ( $advanced as $key ) {
				if ( ( $values[ $tab ][ $key ] ?? null ) !== $fields[ $key ]['default'] || isset( $this->field_errors['errors'][ $key ] ) ) {
					$open = true;
				}
			}
			echo '<details class="rc-admin-advanced"' . ( $open ? ' open' : '' ) . '><summary>' . esc_html__( 'Show advanced', 'review-captain' ) . '</summary>';
			$this->render_section( '', $tab, $advanced, $fields, $values, $writable, $pro );
			echo '</details>';
		}

		$any_writable = $writable && array_filter( $fields, static fn( $f, $k ) => 'pro' !== $f['owner'] || $pro( $tab, (string) $k ), ARRAY_FILTER_USE_BOTH );
		if ( $any_writable ) {
			echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__( 'Save changes', 'review-captain' ) . '</button></p>';
		}
		echo '</form>';
		echo SettingsHints::render( $hints ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		if ( 'general' === $tab ) {
			$this->render_country_profile();
		}
		if ( 'privacy' === $tab ) {
			$this->render_privacy_actions();
		}
		if ( 'advanced' === $tab ) {
			$this->render_maintenance();
		}
		echo '</div>';
	}

	/**
	 * Field errors stored by the last save of this tab, shown once (SET-RC-19).
	 *
	 * @param string $tab Tab.
	 * @return array{errors: array<string, string>, given: array<string, string>}
	 */
	private function pending_errors( string $tab ): array {
		$none = array(
			'errors' => array(),
			'given'  => array(),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( 'saved_invalid' !== View::req( $_GET, Notices::PARAM ) ) {
			return $none;
		}
		$key     = self::ERRORS_TRANSIENT . get_current_user_id();
		$pending = get_transient( $key );
		delete_transient( $key );
		if ( ! is_array( $pending ) || ( $pending['tab'] ?? '' ) !== $tab || empty( $pending['errors'] ) || ! is_array( $pending['errors'] ) ) {
			return $none;
		}
		$out = $none;
		foreach ( $pending['errors'] as $id => $message ) {
			$prefix = $tab . '-';
			if ( is_string( $id ) && str_starts_with( $id, $prefix ) ) {
				$out['errors'][ substr( $id, strlen( $prefix ) ) ] = (string) $message;
			}
		}
		foreach ( (array) ( $pending['given'] ?? array() ) as $field => $value ) {
			$out['given'][ (string) $field ] = (string) $value;
		}
		return $out;
	}

	/**
	 * Error list with jump links to the fields (SET-RC-19).
	 *
	 * @param string $tab Tab.
	 */
	private function render_error_summary( string $tab ): void {
		$fields = SettingsSchema::fields()[ $tab ] ?? array();
		echo '<div class="notice notice-error rc-admin-errors" id="rc-settings-errors" role="alert" tabindex="-1" autofocus><p>' . esc_html__( 'Some values were not saved because they are invalid. All other changes are saved. Please check:', 'review-captain' ) . '</p><ul>';
		foreach ( $this->field_errors['errors'] as $key => $message ) {
			$anchor = 'access' === $tab ? 'rc-access-' . $key . '-col' : 'rc-' . $tab . '-' . $key;
			echo '<li><a href="#' . esc_attr( $anchor ) . '">' . esc_html( SettingsFields::label( $tab, $key, $fields[ $key ] ?? array() ) ) . '</a>: ' . esc_html( $message ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Access tab as a role × capability matrix (SET-RC-16). Administrators always keep every
	 * capability; columns of capabilities the acting user does not hold are read-only.
	 *
	 * @param array<string, array<string, mixed>> $fields   Access fields.
	 * @param array<string, mixed>                $access   Access values.
	 * @param bool                                $writable Tab writable.
	 * @return list<string> Keys rendered by the matrix.
	 */
	private function render_access_matrix( array $fields, array $access, bool $writable ): array {
		$keys = array_values( array_filter( array_keys( self::ROLE_CAPS ), static fn( $k ) => isset( $fields[ $k ] ) ) );
		echo '<h2>' . esc_html__( 'Rights per role', 'review-captain' ) . '</h2>';
		echo '<p>' . esc_html__( 'Tick which role gets which right. Administrators always keep all rights. You can neither grant nor revoke rights you do not hold yourself; every change is logged.', 'review-captain' ) . '</p>';
		echo '<div class="rc-admin-matrix-wrap"><table class="widefat striped rc-admin-matrix"><caption class="screen-reader-text">' . esc_html__( 'Rights per role', 'review-captain' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Role', 'review-captain' ) . '</th>';
		foreach ( $keys as $key ) {
			$held = current_user_can( self::ROLE_CAPS[ $key ] );
			echo '<th scope="col" id="' . esc_attr( 'rc-access-' . $key . '-col' ) . '">' . esc_html( SettingsFields::label( 'access', $key, $fields[ $key ] ) );
			if ( $writable && ! $held ) {
				echo '<br /><span class="description">' . esc_html__( '(read only)', 'review-captain' ) . '</span>';
			}
			echo '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( wp_roles()->role_names as $role => $role_label ) {
			$role  = (string) $role;
			$label = function_exists( 'translate_user_role' ) ? translate_user_role( (string) $role_label ) : (string) $role_label;
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th>';
			foreach ( $keys as $key ) {
				$name     = self::INPUT . '[access][' . $key . '][]';
				$id       = 'rc-access-' . $key . '-' . sanitize_html_class( $role );
				$disabled = ! $writable || ! current_user_can( self::ROLE_CAPS[ $key ] );
				$locked   = 'administrator' === $role;
				$on       = $locked || in_array( $role, array_map( 'strval', (array) ( $access[ $key ] ?? array() ) ), true );
				echo '<td><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $role ) . '"' . checked( $on, true, false ) . ( $locked || $disabled ? ' disabled="disabled"' : '' ) . ' />';
				/* translators: 1: role, 2: capability */
				echo '<label for="' . esc_attr( $id ) . '" class="screen-reader-text">' . esc_html( sprintf( __( '%1$s: %2$s', 'review-captain' ), $label, SettingsFields::label( 'access', $key, $fields[ $key ] ) ) ) . '</label>';
				if ( $locked ) {
					echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="administrator"' . ( $disabled ? ' disabled="disabled"' : '' ) . ' /> <span class="description">' . esc_html__( '(always)', 'review-captain' ) . '</span>';
				}
				echo '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
		foreach ( $keys as $key ) {
			// Empty marker so "nothing checked" is submitted as an empty list.
			$disabled = ! $writable || ! current_user_can( self::ROLE_CAPS[ $key ] );
			echo '<input type="hidden" name="' . esc_attr( self::INPUT . '[access][' . $key . '][]' ) . '" value=""' . ( $disabled ? ' disabled="disabled"' : '' ) . ' />';
		}
		echo '<dl class="rc-admin-matrix-help">';
		foreach ( $keys as $key ) {
			echo '<dt>' . esc_html( SettingsFields::label( 'access', $key, $fields[ $key ] ) ) . ' <code>' . esc_html( self::ROLE_CAPS[ $key ] ) . '</code></dt><dd>' . esc_html( SettingsFields::description( 'access', $key, $fields[ $key ] ) ) . '</dd>';
		}
		echo '</dl>';
		return $keys;
	}

	/**
	 * Context notes per tab.
	 *
	 * @param string $tab Tab.
	 */
	private function render_tab_notes( string $tab ): void {
		$notes = array();
		if ( 'requests' === $tab && array_filter( SettingsSchema::fields()['requests'] ?? array(), static fn( $f ) => empty( $f['internal'] ) ) ) {
			$notes[] = array( 'info', __( 'Always applies: at most one invitation per actual experience and recipient, no sending without known consent, unsubscribes block any further invitation, no filtering by satisfaction.', 'review-captain' ) );
		}
		if ( 'sources' === $tab ) {
			$notes[] = array( 'info', __( 'These values only take effect when a source is synced automatically (Review Captain Pro or a connector). Manage profiles and links under “Sources & profiles”.', 'review-captain' ) );
		}
		if ( 'display' === $tab ) {
			$notes[] = array( 'info', __( 'Default for new widgets. Source attribution for external reviews is always shown and cannot be turned off.', 'review-captain' ) );
		}
		if ( 'submissions' === $tab && false === $this->settings()->get( 'submissions', 'require_consent' ) ) {
			$notes[] = array( 'warning', __( 'Consent to publication is not requested. Make sure the legal basis is covered another way.', 'review-captain' ) );
		}
		if ( 'advanced' === $tab && defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			$notes[] = array( 'warning', __( 'WP-Cron is disabled. Set up a server cron, e.g. “wp cron event run --due-now” every 5 minutes.', 'review-captain' ) );
		}
		if ( 'privacy' === $tab ) {
			// SET-RC-08: preview of the next retention runs (two COUNT queries).
			$contact_days  = (int) $this->settings()->get( 'privacy', 'retention_contact_days', 0 );
			$approved_days = (int) $this->settings()->get( 'privacy', 'retention_approved_days', 0 );
			$preview       = \ReviewCaptain\Maintenance\Retention::preview( $contact_days, $approved_days );
			if ( $contact_days > 0 ) {
				/* translators: %s: number of reviews */
				$notes[] = array( 'info', sprintf( _n( 'Contact address: the next clean-up removes the email address from %s review. The review stays.', 'Contact address: the next clean-up removes the email address from %s reviews. The reviews stay.', $preview['contacts'], 'review-captain' ), number_format_i18n( $preview['contacts'] ) ) );
				if ( $preview['questions'] > 0 ) {
					/* translators: %s: number of product questions */
					$notes[] = array( 'info', sprintf( _n( 'Contact address: the next clean-up also removes the email address from %s product question. The question stays.', 'Contact address: the next clean-up also removes the email address from %s product questions. The questions stay.', $preview['questions'], 'review-captain' ), number_format_i18n( $preview['questions'] ) ) );
				}
			} else {
				// S9: remind while no period is set (existing installations keep "unlimited", E5).
				$notes[] = array( 'warning', __( 'No retention period is set for the email addresses of reviews and product questions; they are stored without a time limit. New installations remove them after 365 days. Please have the right period reviewed legally.', 'review-captain' ) );
			}
			if ( $approved_days > 0 ) {
				/* translators: %s: number of reviews */
				$notes[] = array( 'warning', sprintf( _n( 'Approved reviews: the next clean-up deletes %s review for good.', 'Approved reviews: the next clean-up deletes %s reviews for good.', $preview['approved'], 'review-captain' ), number_format_i18n( $preview['approved'] ) ) );
			}
		}
		if ( in_array( $tab, array( 'access', 'privacy' ), true ) && is_multisite() ) {
			$notes[] = array( 'info', __( 'Multisite: These settings apply only to this site. Each site in the network has its own settings, roles, and data; network administrators change them per site.', 'review-captain' ) );
		}
		foreach ( $notes as [ $type, $text ] ) {
			echo View::notice( $type, $text, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * Render a section with a form-table.
	 *
	 * @param string                              $heading  Heading (empty = none).
	 * @param string                              $tab      Tab.
	 * @param list<string>                        $keys     Keys.
	 * @param array<string, array<string, mixed>> $fields   Fields.
	 * @param array<string, array<string, mixed>> $values   Values.
	 * @param bool                                $writable Tab writable.
	 * @param \Closure                            $pro      Per-field write check for add-on fields (tab, key) → bool.
	 */
	private function render_section( string $heading, string $tab, array $keys, array $fields, array $values, bool $writable, \Closure $pro ): void {
		if ( '' !== $heading ) {
			echo '<h2>' . esc_html( $heading ) . '</h2>';
		}
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( $keys as $key ) {
			$field    = $fields[ $key ];
			$locked   = 'pro' === $field['owner'] && ! $pro( $tab, $key );
			$disabled = ! $writable || $locked;
			$this->render_field( $tab, $key, $field, $values[ $tab ][ $key ] ?? $field['default'], $disabled, $locked );
		}
		echo '</tbody></table>';
	}

	/**
	 * Render one field row (type → control).
	 *
	 * @param string               $tab      Tab.
	 * @param string               $key      Key.
	 * @param array<string, mixed> $field    Field.
	 * @param mixed                $value    Value.
	 * @param bool                 $disabled Disabled.
	 * @param bool                 $pro_lock Add-on field that is not writable right now (neutral lock note).
	 */
	public function render_field( string $tab, string $key, array $field, mixed $value, bool $disabled, bool $pro_lock ): void {
		$id    = 'rc-' . $tab . '-' . $key;
		$name  = self::INPUT . '[' . $tab . '][' . $key . ']';
		$label = SettingsFields::label( $tab, $key, $field );
		$desc  = SettingsFields::description( $tab, $key, $field );
		$dis   = $disabled ? ' disabled="disabled"' : '';
		$error = $this->field_errors['errors'][ $key ] ?? null;
		$ids   = array();
		if ( '' !== $desc || $pro_lock ) {
			$ids[] = $id . '-desc';
		}
		if ( null !== $error ) {
			$ids[] = $id . '-error';
			if ( isset( $this->field_errors['given'][ $key ] ) && 'bool' !== $field['type'] ) {
				$value = $this->field_errors['given'][ $key ]; // Show what was typed, so it can be fixed.
			}
		}
		$descr = ( $ids ? ' aria-describedby="' . esc_attr( implode( ' ', $ids ) ) . '"' : '' ) . ( null !== $error ? ' aria-invalid="true"' : '' );

		echo '<tr><th scope="row">';
		// A checkbox gets the row label as a second <label>, so its accessible name is "<label> Aktiv", not only "Aktiv".
		echo 'array' === $field['type'] ? esc_html( $label ) : '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '</th><td>';

		switch ( $field['type'] ) {
			case 'bool':
				echo '<label for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . checked( (bool) $value, true, false ) . $dis . $descr . ' /> ' . esc_html__( 'Active', 'review-captain' ) . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'int':
				$min = isset( $field['min'] ) ? ' min="' . esc_attr( (string) $field['min'] ) . '"' : '';
				$max = isset( $field['max'] ) ? ' max="' . esc_attr( (string) $field['max'] ) . '"' : '';
				echo '<input type="number" step="1" class="small-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '"' . $min . $max . $dis . $descr . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'enum':
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $dis . $descr . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				foreach ( (array) ( $field['choices'] ?? array() ) as $choice ) {
					echo '<option value="' . esc_attr( (string) $choice ) . '"' . selected( (string) $choice, (string) $value, false ) . '>' . esc_html( SettingsFields::choice_label( $tab, $key, (string) $choice ) ) . '</option>';
				}
				echo '</select>';
				break;
			case 'time':
				echo '<input type="time" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '"' . $dis . $descr . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'email':
				echo '<input type="email" class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '"' . $dis . $descr . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'email_list':
				echo '<textarea class="regular-text" rows="3" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $dis . $descr . '>' . esc_textarea( implode( "\n", array_map( 'strval', (array) $value ) ) ) . '</textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'textarea':
				echo '<textarea class="large-text" rows="4" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $dis . $descr . '>' . esc_textarea( (string) $value ) . '</textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'array':
				$this->render_array_field( $tab, $key, $field, (array) $value, $name, $disabled, $descr );
				break;
			case 'string':
			default:
				echo '<input type="text" class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( is_scalar( $value ) ? (string) $value : '' ) . '"' . $dis . $descr . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
		}

		if ( null !== $error ) {
			echo '<p class="rc-admin-field-error" id="' . esc_attr( $id . '-error' ) . '"><strong>' . esc_html__( 'Error:', 'review-captain' ) . '</strong> ' . esc_html( $error ) . '</p>';
		}
		if ( 'privacy' === $tab && 'delete_data_on_uninstall' === $key ) {
			$this->render_uninstall_confirmation( (bool) $value, $disabled );
		}
		if ( '' !== $desc || $pro_lock ) {
			echo '<p class="description" id="' . esc_attr( $id . '-desc' ) . '">' . esc_html( $desc );
			if ( $pro_lock ) {
				echo ( '' !== $desc ? ' ' : '' ) . View::pro_lock( __( 'Managed by an extension; cannot be changed right now.', 'review-captain' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * Array field: role checkboxes for *_roles, otherwise checkboxes from 'choices'.
	 *
	 * @param string               $tab      Tab.
	 * @param string               $key      Key.
	 * @param array<string, mixed> $field    Field.
	 * @param array<int, mixed>    $value    Value.
	 * @param string               $name     Input name.
	 * @param bool                 $disabled Disabled.
	 * @param string               $descr    aria-describedby/aria-invalid attributes of the field (help text, error).
	 */
	private function render_array_field( string $tab, string $key, array $field, array $value, string $name, bool $disabled, string $descr = '' ): void {
		$roles   = str_ends_with( $key, '_roles' );
		// Choice labels come from SettingsFields::choice_label() (falls back to the raw value).
		$choices = array();
		if ( $roles ) {
			foreach ( wp_roles()->role_names as $role => $role_label ) {
				$choices[ (string) $role ] = function_exists( 'translate_user_role' ) ? translate_user_role( (string) $role_label ) : (string) $role_label;
			}
		} else {
			foreach ( (array) ( $field['choices'] ?? array() ) as $choice ) {
				$choices[ (string) $choice ] = SettingsFields::choice_label( $tab, $key, (string) $choice );
			}
		}
		$dis = $disabled ? ' disabled="disabled"' : '';
		// The fieldset carries the field id (target of the error list) and the help/error text.
		echo '<fieldset id="' . esc_attr( 'rc-' . $tab . '-' . $key ) . '" tabindex="-1"' . $descr . '><legend class="screen-reader-text">' . esc_html( SettingsFields::label( $tab, $key, $field ) ) . '</legend>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $descr is escaped in render_field().
		// Empty marker so "nothing checked" is submitted as an empty list.
		echo '<input type="hidden" name="' . esc_attr( $name . '[]' ) . '" value=""' . $dis . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		foreach ( $choices as $choice => $label ) {
			$id     = 'rc-' . $tab . '-' . $key . '-' . sanitize_html_class( $choice );
			$locked = $roles && 'administrator' === $choice;
			$on     = $locked || in_array( $choice, array_map( 'strval', $value ), true );
			echo '<label for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name . '[]' ) . '" value="' . esc_attr( $choice ) . '"' . checked( $on, true, false ) . ( $locked || $disabled ? ' disabled="disabled"' : '' ) . ' /> ' . esc_html( $label ) . '</label>';
			if ( $locked ) {
				echo '<input type="hidden" name="' . esc_attr( $name . '[]' ) . '" value="administrator"' . $dis . ' /> <span class="description">' . esc_html__( '(always)', 'review-captain' ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '<br />';
		}
		echo '</fieldset>';
	}

	/**
	 * Confirmation for "Beim Löschen des Plugins alle Daten entfernen" (SET-RC-20, S10): a typed word, stored as time.
	 *
	 * @param bool $on       Switch state.
	 * @param bool $disabled Read-only.
	 */
	private function render_uninstall_confirmation( bool $on, bool $disabled ): void {
		$confirmed = (string) $this->settings()->get( 'privacy', 'delete_data_confirmed_at', '' );
		if ( $on && '' !== $confirmed && ! isset( $this->field_errors['errors']['delete_data_on_uninstall'] ) ) {
			/* translators: %s: date and time */
			echo '<p class="rc-admin-confirmed">' . esc_html( sprintf( __( 'Confirmed on %s. Deleting the plugin removes all Review Captain data of this site.', 'review-captain' ), View::date( $confirmed, true ) ) ) . '</p>';
			return;
		}
		if ( $on ) {
			echo '<p class="rc-admin-field-error">' . esc_html__( 'Switched on but not confirmed yet: the data is kept on uninstall until you type DELETE and save.', 'review-captain' ) . '</p>';
		}
		echo '<p><label for="rc-privacy-uninstall-confirm">' . esc_html__( 'Type DELETE to confirm (only needed when switching on)', 'review-captain' ) . '</label><br />';
		echo '<input type="text" class="regular-text" id="rc-privacy-uninstall-confirm" name="' . esc_attr( self::INPUT . '[privacy][uninstall_confirm_word]' ) . '" value="" autocomplete="off" spellcheck="false" placeholder="' . esc_attr_x( 'DELETE', 'confirmation word; must be DELETE, LÖSCHEN or LOESCHEN', 'review-captain' ) . '"' . ( $disabled ? ' disabled="disabled"' : '' ) . ' /></p>';
	}

	/**
	 * Privacy tab: reset settings vs. full data deletion (separate, clearly labelled).
	 */
	private function render_privacy_actions(): void {
		echo '<hr /><h2>' . esc_html__( 'Reset settings', 'review-captain' ) . '</h2>';
		echo '<p>' . esc_html__( 'Resets settings to their defaults. Reviews, profiles, history, and logs are kept. The previous state is backed up and can be restored under “Advanced”.', 'review-captain' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo View::form_fields( 'reset_settings' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="hidden" name="tab" value="privacy" />';
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Scope', 'review-captain' ) . '</legend>';
		echo '<label><input type="radio" name="scope" value="tab" checked="checked" /> ' . esc_html__( 'Only “Privacy & retention”', 'review-captain' ) . '</label><br />';
		echo '<label><input type="radio" name="scope" value="all" /> ' . esc_html__( 'All settings (Pro settings remain unchanged)', 'review-captain' ) . '</label></fieldset>';
		echo '<p><label><input type="checkbox" name="confirm" value="1" required /> ' . esc_html__( 'I want to reset the settings.', 'review-captain' ) . '</label></p>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Reset settings', 'review-captain' ) . '</button></p></form>';

		echo '<div class="rc-admin-danger"><h2>' . esc_html__( 'Delete all plugin data', 'review-captain' ) . '</h2>';
		echo '<p>' . esc_html__( 'Reviews, profiles, history, and settings are not deleted here. All Review Captain data on this site is only fully deleted if “Remove all data when the plugin is deleted” is enabled and you then deactivate and delete the plugin under “Plugins”. Export your reviews first.', 'review-captain' ) . '</p>';
		echo '<p>' . esc_html__( 'Handle erasure requests for individual people under', 'review-captain' ) . ' <a href="' . esc_url( admin_url( 'erase-personal-data.php' ) ) . '">' . esc_html__( 'Tools › Erase Personal Data', 'review-captain' ) . '</a>.</p></div>';
	}

	/**
	 * General tab: choose a country profile, see "current / proposed / legal review" per value and
	 * apply only the ticked rows (SET-RC-15). Choosing a profile (GET) never changes anything.
	 */
	private function render_country_profile(): void {
		$applied = (string) $this->settings()->get( 'general', 'country_profile', '' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$chosen = strtoupper( View::req( $_GET, 'country_profile' ) );
		$data   = '' === $chosen ? null : CountryPresets::get( $chosen );

		echo '<hr /><h2 id="rc-country-profile">' . esc_html__( 'Country profile', 'review-captain' ) . '</h2>';
		echo '<p id="rc-country-profile-help">' . esc_html__( 'A country profile proposes values for the date format, retention periods, texts and display. It is only a proposal: nothing changes until you tick values and apply them. Values marked “not legally reviewed” have not been checked by a lawyer for that country yet.', 'review-captain' ) . '</p>';
		if ( '' !== $applied ) {
			$at = (string) $this->settings()->get( 'general', 'country_profile_applied_at', '' );
			/* translators: 1: country profile, 2: key, 3: date and time */
			echo '<p>' . esc_html( sprintf( __( 'Last applied: %1$s (%2$s) on %3$s. Values may have been changed since.', 'review-captain' ), CountryPresets::label( $applied ), $applied, '' !== $at ? View::date( $at, true ) : '–' ) ) . '</p>';
		}
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" /><input type="hidden" name="tab" value="general" />';
		echo '<p><label for="rc-country-profile-select">' . esc_html__( 'Profile', 'review-captain' ) . '</label> <select id="rc-country-profile-select" name="country_profile" aria-describedby="rc-country-profile-help">';
		foreach ( CountryPresets::KEYS as $key ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $key, null !== $data ? $data['key'] : $applied, false ) . '>' . esc_html( CountryPresets::label( $key ) ) . '</option>';
		}
		echo '</select> <button type="submit" class="button">' . esc_html__( 'Show proposal', 'review-captain' ) . '</button></p></form>';
		if ( null === $data ) {
			return;
		}

		$rows    = (array) CountryPresets::preview( $data['key'], $this->settings()->all(), array( self::class, 'can_write_tab' ), self::pro_field_gate() );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$notice = View::req( $_GET, Notices::PARAM );
		$kept   = isset( $_GET['rows'] ) ? array_filter( explode( ',', View::req( $_GET, 'rows' ) ) ) : null;
		// phpcs:enable
		if ( null !== $kept ) {
			foreach ( $rows as $i => $row ) {
				$rows[ $i ]['selected'] = $row['changes'] && $row['writable'] && in_array( $row['id'], $kept, true );
			}
		}
		$ack_error  = 'country_profile_unconfirmed' === $notice;
		$none_error = 'country_profile_none' === $notice;
		$tabs    = SettingsSchema::tabs();
		$pending = array_filter( $rows, static fn( array $row ): bool => $row['changes'] && $row['writable'] && CountryPresets::unreviewed( $row ) );
		/* translators: %s: country profile */
		echo '<h3>' . esc_html( sprintf( __( 'Proposal: %s', 'review-captain' ), $data['label'] ) ) . '</h3>';
		echo '<form method="post" id="rc-country-profile-form" tabindex="-1" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo View::form_fields( 'country_profile' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( $none_error ) {
			echo '<p class="rc-admin-field-error" id="rc-country-profile-none" role="alert" tabindex="-1" autofocus>' . esc_html__( 'Please tick at least one value.', 'review-captain' ) . '</p>';
		}
		echo '<input type="hidden" name="profile" value="' . esc_attr( $data['key'] ) . '" />';
		echo '<div class="rc-admin-matrix-wrap" role="region" tabindex="0" aria-label="' . esc_attr__( 'Proposed values of the country profile', 'review-captain' ) . '"><table class="widefat striped rc-admin-profile-table"><caption class="screen-reader-text">' . esc_html__( 'Proposed values of the country profile', 'review-captain' ) . '</caption><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Apply', 'review-captain' ) . '</th><th scope="col">' . esc_html__( 'Setting', 'review-captain' ) . '</th><th scope="col">' . esc_html__( 'Current', 'review-captain' ) . '</th><th scope="col">' . esc_html__( 'Proposed', 'review-captain' ) . '</th><th scope="col">' . esc_html__( 'Legal review', 'review-captain' ) . '</th><th scope="col">' . esc_html__( 'Note', 'review-captain' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$id    = 'rc-profile-' . sanitize_html_class( str_replace( '.', '-', $row['id'] ) );
			$label = ( $tabs[ $row['tab'] ] ?? $row['tab'] ) . ' › ' . SettingsFields::label( $row['tab'], $row['key'] );
			$can   = $row['changes'] && $row['writable'];
			echo '<tr><td><input type="checkbox" id="' . esc_attr( $id ) . '" name="rows[]" value="' . esc_attr( $row['id'] ) . '"' . checked( $row['selected'], true, false ) . ( $can ? '' : ' disabled="disabled"' ) . ' /></td>';
			echo '<th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th>';
			echo '<td data-label="' . esc_attr__( 'Current', 'review-captain' ) . '">' . esc_html( self::profile_value( $row['tab'], $row['key'], $row['current'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Proposed', 'review-captain' ) . '">' . ( $row['changes'] ? '<strong>' . esc_html( self::profile_value( $row['tab'], $row['key'], $row['proposed'] ) ) . '</strong>' : esc_html__( 'unchanged', 'review-captain' ) ) . '</td><td data-label="' . esc_attr__( 'Legal review', 'review-captain' ) . '">';
			if ( CountryPresets::unreviewed( $row ) ) {
				echo '<span class="rc-admin-badge-unreviewed">' . esc_html__( 'not legally reviewed', 'review-captain' ) . '</span>';
			} elseif ( $row['legal'] ) {
				/* translators: %s: date */
				echo esc_html( sprintf( __( 'released on %s', 'review-captain' ), $row['reviewed'] ) );
			} else {
				echo esc_html__( 'not needed', 'review-captain' );
			}
			echo '</td><td data-label="' . esc_attr__( 'Note', 'review-captain' ) . '">' . esc_html( $row['hint'] );
			$note = self::profile_note( $row );
			if ( '' !== $note ) {
				echo ( '' !== $row['hint'] ? '<br />' : '' ) . '<em>' . esc_html( $note ) . '</em>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		if ( $pending ) {
			$ack_attrs = $ack_error ? ' aria-invalid="true" aria-describedby="rc-country-profile-ack-error"' : '';
			echo '<p><label><input type="checkbox" id="rc-country-profile-ack" name="acknowledge_unreviewed" value="1"' . $ack_attrs . ' /> ' . esc_html__( 'I have noted that values marked “not legally reviewed” are proposals without a legal review for this country and that I am responsible for them.', 'review-captain' ) . '</label></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes.
			if ( $ack_error ) {
				echo '<p class="rc-admin-field-error" id="rc-country-profile-ack-error" role="alert" tabindex="-1" autofocus>' . esc_html__( 'Please confirm this, or untick the values that are not legally reviewed.', 'review-captain' ) . '</p>';
			}
		}
		echo '<p>' . esc_html__( 'Only ticked values are applied. A backup is made first, and the change log records old and new values.', 'review-captain' ) . '</p>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Apply selected values', 'review-captain' ) . '</button></p></form>';
	}

	/**
	 * Printable value of a profile row (enum choices with their labels).
	 *
	 * @param string $tab   Tab.
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 */
	private static function profile_value( string $tab, string $key, mixed $value ): string {
		$field = SettingsSchema::fields()[ $tab ][ $key ] ?? array();
		if ( 'enum' === ( $field['type'] ?? '' ) && is_string( $value ) && '' !== $value ) {
			return SettingsFields::choice_label( $tab, $key, $value );
		}
		if ( in_array( $field['type'] ?? '', array( 'string', 'textarea' ), true ) && '' === $value ) {
			$defaults = \ReviewCaptain\Frontend\PublicTexts::defaults();
			if ( isset( $defaults[ $tab . '.' . $key ] ) ) {
				/* translators: %s: default wording of the language file */
				return sprintf( __( '(default: %s)', 'review-captain' ), $defaults[ $tab . '.' . $key ] );
			}
			return __( '(default)', 'review-captain' );
		}
		return ConfigTransfer::display_value( $value );
	}

	/**
	 * What a shorter retention period deletes at the next clean-up (P3-14): counts where available.
	 *
	 * @param string $key  privacy.* key.
	 * @param int    $days Proposed period.
	 */
	private static function retention_note( string $key, int $days ): string {
		$note = __( 'Data older than the new period is deleted at the next daily clean-up and cannot be restored.', 'review-captain' );
		if ( 'retention_contact_days' === $key ) {
			$count = \ReviewCaptain\Maintenance\Retention::preview( $days, 0 );
			/* translators: 1: number of reviews, 2: number of product questions */
			$note .= ' ' . sprintf( __( 'Affected now: email addresses of %1$s reviews and %2$s product questions.', 'review-captain' ), number_format_i18n( $count['contacts'] ), number_format_i18n( $count['questions'] ) );
		} elseif ( 'retention_approved_days' === $key ) {
			$count = \ReviewCaptain\Maintenance\Retention::preview( 0, $days );
			/* translators: %s: number of reviews */
			$note .= ' ' . sprintf( __( 'Affected now: %s approved reviews.', 'review-captain' ), number_format_i18n( $count['approved'] ) );
		}
		return $note;
	}

	/**
	 * Why a row is not ticked or cannot be ticked.
	 *
	 * @param array<string, mixed> $row Preview row.
	 */
	private static function profile_note( array $row ): string {
		if ( ! $row['changes'] ) {
			return '';
		}
		if ( 'permission' === $row['locked'] ) {
			return __( 'Needs the “Manage privacy” permission.', 'review-captain' );
		}
		if ( 'extension' === $row['locked'] ) {
			return __( 'Managed by an extension; cannot be changed right now.', 'review-captain' );
		}
		if ( 'custom_text' === $row['held'] ) {
			return __( 'Your own text is kept unless you tick this row.', 'review-captain' );
		}
		if ( 'weakens_privacy' === $row['held'] ) {
			return __( 'Would keep data longer or protect it less than now, so it is not ticked by default.', 'review-captain' );
		}
		if ( 'weakens_transparency' === $row['held'] ) {
			return __( 'Would tell visitors less about how reviews are checked than now, so it is not ticked by default.', 'review-captain' );
		}
		if ( CountryPresets::shortens_retention( $row['tab'], $row['key'], $row['current'], $row['proposed'] ) ) {
			return self::retention_note( $row['key'], (int) $row['proposed'] );
		}
		return '';
	}

	/**
	 * Advanced tab: config export/import with preview and rollback.
	 */
	private function render_maintenance(): void {
		echo '<hr /><h2>' . esc_html__( 'Export configuration', 'review-captain' ) . '</h2>';
		echo '<p>' . esc_html__( 'Downloads the settings as a JSON file – without credentials or personal data. Reviews are not included.', 'review-captain' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo View::form_fields( 'export_settings' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<p><label><input type="checkbox" name="with_contacts" value="1" aria-describedby="rc-export-contacts-help" /> ' . esc_html__( 'Export with contact details', 'review-captain' ) . '</label></p>';
		echo '<p class="description" id="rc-export-contacts-help">' . esc_html__( 'Includes the notification recipients, the brand name and the sender details in the file. Without the tick these fields are left out; an import then leaves them unchanged. Credentials are never exported.', 'review-captain' ) . '</p>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Download configuration', 'review-captain' ) . '</button></p></form>';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$preview = 'preview' === View::req( $_GET, 'import' ) ? get_transient( self::IMPORT_TRANSIENT . get_current_user_id() ) : false;
		echo '<h2>' . esc_html__( 'Import configuration', 'review-captain' ) . '</h2>';
		if ( is_array( $preview ) && ! empty( $preview['diff'] ) ) {
			echo '<p>' . esc_html__( 'The following values will be changed. All other settings remain unchanged.', 'review-captain' ) . '</p>';
			foreach ( (array) ( $preview['kept'] ?? array() ) as $kept ) {
				/* translators: 1: fields, 2: reason */
				echo View::notice( 'warning', sprintf( __( 'Not applied, previous values are kept: %1$s. %2$s', 'review-captain' ), implode( ', ', array_map( static fn( $key ): string => SettingsFields::label( (string) $kept['tab'], (string) $key ), (array) $kept['fields'] ) ), (string) $kept['message'] ), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '<table class="widefat striped rc-admin-diff"><thead><tr><th scope="col">' . esc_html__( 'Section', 'review-captain' ) . '</th><th scope="col">' . esc_html__( 'Setting', 'review-captain' ) . '</th><th scope="col">' . esc_html__( 'Current', 'review-captain' ) . '</th><th scope="col">' . esc_html__( 'New', 'review-captain' ) . '</th></tr></thead><tbody>';
			$tabs = SettingsSchema::tabs();
			foreach ( (array) $preview['diff'] as $row ) {
				echo '<tr><td>' . esc_html( $tabs[ $row['tab'] ] ?? (string) $row['tab'] ) . '</td><td>' . esc_html( SettingsFields::label( (string) $row['tab'], (string) $row['key'] ) ) . '</td><td>' . esc_html( ConfigTransfer::display_value( $row['old'] ) ) . '</td><td><strong>' . esc_html( ConfigTransfer::display_value( $row['new'] ) ) . '</strong></td></tr>';
			}
			echo '</tbody></table>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo View::form_fields( 'import_apply' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<p><button type="submit" name="decision" value="apply" class="button button-primary">' . esc_html__( 'Apply import', 'review-captain' ) . '</button> ';
			echo '<button type="submit" name="decision" value="discard" class="button">' . esc_html__( 'Discard', 'review-captain' ) . '</button></p></form>';
		} else {
			echo '<p>' . esc_html__( 'Upload an export or paste its contents. Before applying, you’ll see a preview of all changes; invalid values are corrected as when saving.', 'review-captain' ) . '</p>';
			echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo View::form_fields( 'import_settings' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<p><label for="rc-config-file">' . esc_html__( 'File (JSON)', 'review-captain' ) . '</label><br /><input type="file" id="rc-config-file" name="config_file" accept="application/json,.json" /></p>';
			echo '<p><label for="rc-config-json">' . esc_html__( 'or paste contents', 'review-captain' ) . '</label><br /><textarea id="rc-config-json" name="config_json" rows="6" class="large-text code"></textarea></p>';
			echo '<p><button type="submit" class="button">' . esc_html__( 'Show preview', 'review-captain' ) . '</button></p></form>';
		}

		$backup = $this->transfer()->get_backup();
		echo '<h2>' . esc_html__( 'Restore backup', 'review-captain' ) . '</h2>';
		if ( null === $backup ) {
			echo '<p>' . esc_html__( 'No backup yet. One is created automatically before every import and reset.', 'review-captain' ) . '</p>';
			return;
		}
		/* translators: %s: date */
		echo '<p>' . esc_html( sprintf( __( 'Backup from %s. Restoring backs up the current state first.', 'review-captain' ), View::date( (string) $backup['created_at'], true ) ) ) . '</p>';
		// P3-11: show what a restore would change before it is done.
		$diff = (array) $this->transfer()->rollback_preview();
		if ( ! $diff ) {
			echo '<p>' . esc_html__( 'The backup matches the current settings; restoring would change nothing.', 'review-captain' ) . '</p>';
		} else {
			$tabs = SettingsSchema::tabs();
			/* translators: %s: number of settings */
			echo '<details class="rc-admin-rollback-preview"><summary>' . esc_html( sprintf( _n( 'Restoring changes %s setting – show', 'Restoring changes %s settings – show', count( $diff ), 'review-captain' ), number_format_i18n( count( $diff ) ) ) ) . '</summary>';
			echo '<table class="widefat striped rc-admin-diff"><caption class="screen-reader-text">' . esc_html__( 'Settings changed by restoring the backup', 'review-captain' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Section', 'review-captain' ) . '</th><th scope="col">' . esc_html__( 'Setting', 'review-captain' ) . '</th><th scope="col">' . esc_html__( 'Current', 'review-captain' ) . '</th><th scope="col">' . esc_html__( 'Backup', 'review-captain' ) . '</th></tr></thead><tbody>';
			foreach ( $diff as $row ) {
				[ $tab, $key ] = array_pad( explode( '.', (string) $row['field'], 2 ), 2, '' );
				echo '<tr><td>' . esc_html( $tabs[ $tab ] ?? $tab ) . '</td><td>' . esc_html( SettingsFields::label( $tab, $key ) ) . '</td><td>' . esc_html( \ReviewCaptain\Audit\SettingsChanges::display( $row['from'] ) ) . '</td><td><strong>' . esc_html( \ReviewCaptain\Audit\SettingsChanges::display( $row['to'] ) ) . '</strong></td></tr>';
			}
			echo '</tbody></table></details>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo View::form_fields( 'rollback_settings' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<p><button type="submit" class="button">' . esc_html__( 'Restore backup', 'review-captain' ) . '</button></p></form>';
	}
}
