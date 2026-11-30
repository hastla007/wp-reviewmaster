<?php
/**
 * Country profiles (SET-RC-15, owner decisions S8/S9).
 *
 * @package ReviewCaptain
 */

declare(strict_types=1);

namespace ReviewCaptain\Settings;

use ReviewCaptain\Admin\ConfigTransfer;

/**
 * Proposed setting values per country profile. A profile is always a PROPOSAL: it never writes
 * anything by itself; SettingsPage::apply_country_profile() applies selected rows after an explicit
 * confirmation, through the same validation, rights, backup and audit as the configuration import.
 *
 * Profile keys are the same in the whole suite: DE, AT, CH, EU (EU in general), OTHER (all other
 * countries). Every row carries:
 * - value:     proposed value (validated against SettingsSchema; invalid rows are dropped),
 * - legal:     whether the value has legal weight,
 * - reviewed:  date (Y-m-d) on which the owner released the value after the legal review of that
 *              country, or '' = not reviewed. Values without legal weight need no release.
 *              No value with legal weight is reviewed yet (legal review per country pending, S8).
 * - hint:      short reason shown in the preview,
 * - preselect: whether the row is ticked by default in the preview (see preview()).
 *
 * Profiles never set: consent off, data deletion on uninstall, roles (access tab), a legal basis,
 * the sender, contact data of the operator, personal or internal fields, credentials. Such rows are
 * dropped even when a filter adds them.
 */
final class CountryPresets {

	/**
	 * Profile keys (suite-wide, S8).
	 */
	public const KEYS = array( 'DE', 'AT', 'CH', 'EU', 'OTHER' );

	/**
	 * Filter for the profiles (versioned contract).
	 */
	public const FILTER = 'review_captain_country_presets_v1';

	/**
	 * Settings that only ever move in one direction through a profile (key => the only value allowed).
	 */
	private const ONE_WAY = array(
		'submissions.require_consent'      => true,
		'display.show_avatar'              => false,
		// Transparency notice (P3-12): a profile may propose it, never switch it off.
		'display.verification_notice_show' => true,
	);

	/**
	 * Settings a profile never sets.
	 */
	private const NEVER = array(
		'privacy.delete_data_on_uninstall',
		'privacy.delete_data_confirmed_at',
		'general.country_profile',
		'general.country_profile_applied_at',
	);

	/**
	 * Name of a profile.
	 *
	 * @param string $key Profile key.
	 */
	public static function label( string $key ): string {
		$labels = array(
			'DE'    => __( 'Germany', 'review-captain' ),
			'AT'    => __( 'Austria', 'review-captain' ),
			'CH'    => __( 'Switzerland', 'review-captain' ),
			'EU'    => __( 'EU (general)', 'review-captain' ),
			'OTHER' => __( 'Other countries', 'review-captain' ),
		);
		return $labels[ $key ] ?? $key;
	}

	/**
	 * Built-in rows of one profile ('tab.key' => row), before the filter.
	 *
	 * @param string $profile Profile key.
	 * @return array<string, array{value: mixed, legal: bool, reviewed: string, hint: string, preselect: bool}>
	 */
	private static function core_rows( string $profile ): array {
		$dach    = in_array( $profile, array( 'DE', 'AT', 'CH' ), true );
		$default = __( 'Empty = default text of the language file. No fixed wording until the text is legally released.', 'review-captain' );
		$row     = static function ( mixed $value, bool $legal, string $hint, bool $preselect = true ): array {
			return array(
				'value'     => $value,
				'legal'     => $legal,
				'reviewed'  => '',
				'hint'      => $hint,
				'preselect' => $preselect,
			);
		};
		return array(
			'general.date_format'                  => $dach
				? $row( 'd.m.Y', false, __( 'Day.month.year, as usual in German-speaking countries.', 'review-captain' ) )
				: $row( '', false, __( 'Empty = date format of WordPress.', 'review-captain' ) ),
			'general.new_review_status'            => $row( 'pending', true, __( 'New reviews wait for moderation before they appear.', 'review-captain' ) ),
			'submissions.require_consent'          => $row( true, true, __( 'Asks for consent to publication. A profile never switches it off.', 'review-captain' ) ),
			'submissions.consent_text'             => $row( '', true, $default ),
			'submissions.email_hint'               => $row( '', true, $default ),
			'submissions.name_label'               => $row( '', false, $default ),
			'submissions.captcha_provider'         => $row( 'pow', true, __( 'Built-in check without third parties. The form then needs JavaScript, so this row is not ticked by default.', 'review-captain' ), false ),
			'display.verification_notice_show'     => $row( true, true, __( 'Tells visitors whether and how reviews are checked (transparency).', 'review-captain' ) ),
			'display.verification_notice_title'    => $row( '', true, $default ),
			'display.verification_notice'          => $row( '', true, $default ),
			'display.verification_notice_position' => $row( 'below', true, __( 'Position of the notice next to the list.', 'review-captain' ) ),
			'display.show_unverified_label'        => $row( false, true, __( 'The notice explains the levels; no extra label on every card.', 'review-captain' ) ),
			'display.label_purchase_verified'      => $row( '', true, $default ),
			'display.label_attendance_confirmed'   => $row( '', true, $default ),
			'display.label_unverified'             => $row( '', true, $default ),
			'display.label_incentivised'           => $row( '', true, $default ),
			'display.allow_min_rating'             => $row( true, true, __( 'The star filter stays allowed and is disclosed by the filter notice.', 'review-captain' ) ),
			'display.filter_notice'                => $row( '', true, $default ),
			'display.show_avatar'                  => $row( false, true, __( 'No Gravatar, so no transfer to a third party. A profile never switches it on.', 'review-captain' ) ),
			'display.date_style'                   => $row( 'absolute', false, __( 'Shows the date itself instead of “3 days ago”.', 'review-captain' ) ),
			'privacy.retention_contact_days'       => $row( 365, true, __( 'Proposal: remove the email address after 12 months.', 'review-captain' ) ),
			'privacy.retention_approved_days'      => $row( 0, true, __( '0 = published reviews stay until consent is withdrawn.', 'review-captain' ) ),
			'privacy.retention_rejected_days'      => $row( 90, true, __( 'Rejected submissions are deleted after this period.', 'review-captain' ) ),
			'privacy.retention_corrections_days'   => $row( 90, true, __( 'Earlier versions of corrected reviews are deleted after this period.', 'review-captain' ) ),
			'privacy.retention_logs_days'          => $row( 90, true, __( 'Logs without content are deleted after this period.', 'review-captain' ) ),
			'privacy.retention_audit_days'         => $row( 365, true, __( 'Proof of settings and role changes.', 'review-captain' ) ),
			'privacy.retention_jobs_days'          => $row( 30, false, __( 'Finished background tasks are deleted after this period.', 'review-captain' ) ),
			'privacy.retention_external_days'      => $row( 30, true, __( 'Platform reviews no longer confirmed by the source are deleted after this period.', 'review-captain' ) ),
			'privacy.erase_mode'                   => $row( 'anonymize', true, __( 'On an erasure request the review stays without personal data.', 'review-captain' ) ),
		);
	}

	/**
	 * All profiles after the filter, normalised and checked.
	 *
	 * @return array<string, array{key: string, label: string, rows: array<string, array{tab: string, key: string, value: mixed, legal: bool, reviewed: string, hint: string, preselect: bool}>}>
	 */
	public static function all(): array {
		$profiles = array();
		foreach ( self::KEYS as $key ) {
			$profiles[ $key ] = array(
				'label' => self::label( $key ),
				'rows'  => self::core_rows( $key ),
			);
		}
		/**
		 * Filter the country profiles (versioned contract, SET-RC-15). Add-ons add rows for their own
		 * settings (e.g. Review Captain Pro: requests.*); the owner releases values after the legal
		 * review by setting `reviewed` to the release date (Y-m-d). Only the keys DE, AT, CH, EU and
		 * OTHER exist; rows for unknown settings, invalid values and settings a profile never sets
		 * (consent off, data deletion, roles, legal basis, sender, contact data) are dropped.
		 *
		 * @param array<string, array{label: string, rows: array<string, array{value: mixed, legal?: bool, reviewed?: string, hint?: string, preselect?: bool}>}> $profiles Profiles by key; rows by 'tab.key'.
		 */
		$filtered = apply_filters( 'review_captain_country_presets_v1', $profiles );
		if ( ! is_array( $filtered ) ) {
			$filtered = $profiles;
		}
		$schema = SettingsSchema::fields();
		$out    = array();
		foreach ( self::KEYS as $key ) {
			$profile = isset( $filtered[ $key ] ) && is_array( $filtered[ $key ] ) ? $filtered[ $key ] : $profiles[ $key ];
			$rows    = array();
			foreach ( (array) ( $profile['rows'] ?? array() ) as $id => $row ) {
				$normal = self::normalise_row( (string) $id, $row, $schema );
				if ( null !== $normal && isset( $profiles[ $key ]['rows'][ (string) $id ] ) ) {
					// Built-in rows keep their legal weight; a filter may only release them via `reviewed` (P3-12).
					$normal['legal'] = $profiles[ $key ]['rows'][ (string) $id ]['legal'] || $normal['legal'];
					if ( $normal['legal'] ) {
						$normal['reviewed'] = is_array( $row ) && is_string( $row['reviewed'] ?? null ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $row['reviewed'] ) ? $row['reviewed'] : '';
					}
				}
				if ( null !== $normal ) {
					$rows[ (string) $id ] = $normal;
				}
			}
			$out[ $key ] = array(
				'key'   => $key,
				'label' => is_string( $profile['label'] ?? null ) && '' !== trim( $profile['label'] ) ? sanitize_text_field( $profile['label'] ) : self::label( $key ),
				'rows'  => $rows,
			);
		}
		return $out;
	}

	/**
	 * One profile, or null for an unknown key.
	 *
	 * @param string $key Profile key (case-insensitive).
	 * @return array{key: string, label: string, rows: array<string, array{tab: string, key: string, value: mixed, legal: bool, reviewed: string, hint: string, preselect: bool}>}|null
	 */
	public static function get( string $key ): ?array {
		$key = strtoupper( trim( $key ) );
		return in_array( $key, self::KEYS, true ) ? self::all()[ $key ] : null;
	}

	/**
	 * Whether a profile may never set this value.
	 *
	 * @param string               $tab   Tab.
	 * @param string               $key   Key.
	 * @param array<string, mixed> $field Field definition.
	 * @param mixed                $value Proposed value.
	 */
	public static function is_forbidden( string $tab, string $key, array $field, mixed $value ): bool {
		$id = $tab . '.' . $key;
		if ( 'access' === $tab || in_array( $id, self::NEVER, true ) ) {
			return true;
		}
		if ( str_starts_with( $key, 'sender_' ) || preg_match( '/legal_basis|allowed_bases/', $key ) ) {
			return true;
		}
		if ( array_key_exists( $id, self::ONE_WAY ) && self::ONE_WAY[ $id ] !== $value ) {
			return true;
		}
		// Contact data, personal and internal fields, credentials: never part of a profile.
		return ConfigTransfer::is_contact( $field ) || ! ConfigTransfer::exportable( $key, $field );
	}

	/**
	 * Normalise one row; null when it must be dropped.
	 *
	 * @param string                                     $id     'tab.key'.
	 * @param mixed                                      $row    Raw row.
	 * @param array<string, array<string, array<mixed>>> $schema Settings schema.
	 * @return array{tab: string, key: string, value: mixed, legal: bool, reviewed: string, hint: string, preselect: bool}|null
	 */
	private static function normalise_row( string $id, mixed $row, array $schema ): ?array {
		[ $tab, $key ] = array_pad( explode( '.', $id, 2 ), 2, '' );
		if ( ! is_array( $row ) || ! array_key_exists( 'value', $row ) || ! isset( $schema[ $tab ][ $key ] ) ) {
			return null;
		}
		$field             = $schema[ $tab ][ $key ];
		[ $value, $error ] = SettingsSchema::validate_value( $field, $row['value'] );
		if ( null !== $error || ( 'bool' === $field['type'] && ! is_bool( $row['value'] ) ) || self::is_forbidden( $tab, $key, $field, $value ) ) {
			return null;
		}
		$legal    = ! array_key_exists( 'legal', $row ) || (bool) $row['legal'];
		$reviewed = is_string( $row['reviewed'] ?? null ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $row['reviewed'] ) ? $row['reviewed'] : '';
		return array(
			'tab'       => $tab,
			'key'       => $key,
			'value'     => $value,
			'legal'     => $legal,
			'reviewed'  => $legal ? $reviewed : '',
			'hint'      => is_string( $row['hint'] ?? null ) ? sanitize_text_field( $row['hint'] ) : '',
			'preselect' => ! array_key_exists( 'preselect', $row ) || (bool) $row['preselect'],
		);
	}

	/**
	 * Whether a row still needs the legal release (legal weight and no release date).
	 *
	 * @param array<string, mixed> $row Normalised row.
	 */
	public static function unreviewed( array $row ): bool {
		return ! empty( $row['legal'] ) && '' === (string) ( $row['reviewed'] ?? '' );
	}

	/**
	 * Preview of a profile against the current values: one entry per row with current and proposed
	 * value. A row is ticked by default (`selected`) only if it changes something, may be written,
	 * is preselected by the profile, keeps the operator's own texts and does not weaken privacy
	 * (`held` names the reason otherwise: custom_text, weakens_privacy, weakens_transparency, not_preselected).
	 *
	 * @param string               $profile   Profile key.
	 * @param array<string, mixed> $current   Current settings (Settings::all()).
	 * @param callable|null        $can_write Tab check (string $tab): bool; null = no check.
	 * @param bool|callable        $allow_pro Whether add-on fields may be written (bool or callable(string $tab, string $key): bool).
	 * @return list<array{id: string, tab: string, key: string, current: mixed, proposed: mixed, legal: bool, reviewed: string, hint: string, changes: bool, writable: bool, locked: string, selected: bool, held: string}>|null
	 */
	public static function preview( string $profile, array $current, ?callable $can_write = null, bool|callable $allow_pro = true ): ?array {
		$data = self::get( $profile );
		if ( null === $data ) {
			return null;
		}
		$schema = SettingsSchema::fields();
		$out    = array();
		foreach ( $data['rows'] as $id => $row ) {
			$tab     = $row['tab'];
			$key     = $row['key'];
			$field   = $schema[ $tab ][ $key ];
			$old     = $current[ $tab ][ $key ] ?? $field['default'];
			$changes = $old !== $row['value'];
			$locked  = '';
			if ( null !== $can_write && ! $can_write( $tab ) ) {
				$locked = 'permission';
			} elseif ( 'pro' === $field['owner'] && ! Settings::pro_allowed( $allow_pro, $tab, $key ) ) {
				$locked = 'extension';
			}
			$held = '';
			if ( ! $row['preselect'] ) {
				$held = 'not_preselected';
			} elseif ( in_array( $field['type'], array( 'string', 'textarea' ), true ) && is_string( $old ) && '' !== trim( $old ) ) {
				$held = 'custom_text';
			} elseif ( self::weakens_privacy( $tab, $key, $old, $row['value'] ) ) {
				$held = 'weakens_privacy';
			} elseif ( self::weakens_transparency( $tab, $key, $old, $row['value'] ) ) {
				$held = 'weakens_transparency';
			}
			$out[] = array(
				'id'       => (string) $id,
				'tab'      => $tab,
				'key'      => $key,
				'current'  => $old,
				'proposed' => $row['value'],
				'legal'    => $row['legal'],
				'reviewed' => $row['reviewed'],
				'hint'     => $row['hint'],
				'changes'  => $changes,
				'writable' => '' === $locked,
				'locked'   => $locked,
				'selected' => $changes && '' === $locked && '' === $held,
				'held'     => $changes ? $held : '',
			);
		}
		return $out;
	}

	/**
	 * Whether a proposed value would protect personal data less than the current one.
	 *
	 * @param string $tab      Tab.
	 * @param string $key      Key.
	 * @param mixed  $current  Current value.
	 * @param mixed  $proposed Proposed value.
	 */
	public static function weakens_privacy( string $tab, string $key, mixed $current, mixed $proposed ): bool {
		if ( 'privacy' === $tab && str_starts_with( $key, 'retention_' ) && is_int( $current ) && is_int( $proposed ) ) {
			// 0 = unlimited (contact data, approved reviews): keeping data longer is weaker.
			if ( $current > 0 && ( 0 === $proposed || $proposed > $current ) ) {
				return true;
			}
		}
		if ( 'privacy.erase_mode' === $tab . '.' . $key && 'delete' === $current && 'delete' !== $proposed ) {
			return true;
		}
		return 'general.new_review_status' === $tab . '.' . $key && 'pending' === $current && 'pending' !== $proposed;
	}

	/**
	 * Whether a proposed value would tell visitors less about how reviews are checked than now (P3-13).
	 *
	 * @param string $tab      Tab.
	 * @param string $key      Key.
	 * @param mixed  $current  Current value.
	 * @param mixed  $proposed Proposed value.
	 */
	public static function weakens_transparency( string $tab, string $key, mixed $current, mixed $proposed ): bool {
		switch ( $tab . '.' . $key ) {
			case 'display.allow_min_rating':
				return false === $current && true === $proposed;
			case 'display.show_unverified_label':
			case 'display.verification_notice_show':
				return true === $current && false === $proposed;
			case 'display.verification_notice_position':
				return 'above' === $current && 'above' !== $proposed;
		}
		return false;
	}

	/**
	 * Whether a proposed retention period deletes data sooner than now (0 = unlimited).
	 *
	 * @param string $tab      Tab.
	 * @param string $key      Key.
	 * @param mixed  $current  Current value.
	 * @param mixed  $proposed Proposed value.
	 */
	public static function shortens_retention( string $tab, string $key, mixed $current, mixed $proposed ): bool {
		if ( 'privacy' !== $tab || ! str_starts_with( $key, 'retention_' ) || ! is_int( $current ) || ! is_int( $proposed ) || $proposed <= 0 ) {
			return false;
		}
		return 0 === $current || $proposed < $current;
	}

	/**
	 * Configuration document (ConfigTransfer::SCHEMA) with the given rows of a profile, so applying
	 * a profile runs through the import preview (validation, cross-checks, rights, add-on lock).
	 *
	 * @param string       $profile Profile key.
	 * @param list<string> $ids     Row ids ('tab.key').
	 * @return array<string, mixed>
	 */
	public static function document( string $profile, array $ids ): array {
		$data     = self::get( $profile );
		$settings = array();
		foreach ( $ids as $id ) {
			$row = $data['rows'][ $id ] ?? null;
			if ( null !== $row ) {
				$settings[ $row['tab'] ][ $row['key'] ] = $row['value'];
			}
		}
		return array(
			'schema'         => ConfigTransfer::SCHEMA,
			'schema_version' => SettingsSchema::VERSION,
			'settings'       => $settings,
		);
	}
}
