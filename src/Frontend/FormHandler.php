<?php
/**
 * Local review submission (RC-039, SET-013).
 *
 * @package ReviewCaptain
 */

declare(strict_types=1);

namespace ReviewCaptain\Frontend;

use ReviewCaptain\Domain\Kind;
use ReviewCaptain\Domain\Origin;
use ReviewCaptain\Domain\Platform;
use ReviewCaptain\Domain\Review;
use ReviewCaptain\Domain\ReviewStatus;
use ReviewCaptain\Domain\Verification;
use ReviewCaptain\Media\PhotoStore;
use ReviewCaptain\Moderation\Notifier;
use ReviewCaptain\Plugin;
use ReviewCaptain\Security\PowCaptcha;
use ReviewCaptain\Widgets\WidgetDefinition;

/**
 * Handles POSTs to admin-post.php?action=review_captain_submit (logged-in and anonymous).
 *
 * Protection: nonce, honeypot, signed render timestamp (min. `submissions.min_seconds`, default
 * 3 s), optional proof-of-work check and external spam checks (SET-RC-11, PowCaptcha), rate limit per IP hash (wp_hash; the plain IP is never stored), signed context, strict
 * field validation, blocked e-mail domains, optionally a confirmed purchase (SET-RC-32, PurchaseGate). Moderation rules (hold words, links) only ever hold a
 * review for moderation (SET-RC-10); nothing is silently dropped.
 * Result is communicated via redirect back (rc_submitted / rc_error).
 */
class FormHandler {

	public const ACTION         = 'review_captain_submit';
	public const NONCE_ACTION   = 'review_captain_submit';
	public const NONCE_FIELD    = '_rc_nonce';
	public const HONEYPOT_FIELD = 'rc_website';

	public const MIN_SECONDS = 3;
	public const MAX_AGE     = DAY_IN_SECONDS;

	/**
	 * Draft lifetime (keeps entered values after a validation error; no e-mail stored).
	 */
	public const DRAFT_TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Maximum number of contexts in a multi-product form (RC-123). Default; raisable with the
	 * filter `review_captain_form_max_items` up to MAX_ITEMS_LIMIT (SET-RC-31).
	 */
	public const MAX_ITEMS = 20;

	/**
	 * Upper bound for `review_captain_form_max_items`.
	 */
	public const MAX_ITEMS_LIMIT = 50;

	/**
	 * Upper bound for entries of a moderation list setting (hold words, blocked domains).
	 */
	public const MAX_LIST_ENTRIES = 500;

	/**
	 * Plugin.
	 */
	private Plugin $plugin;

	/**
	 * Require is_uploaded_file() for photos (false only in tests/CLI).
	 */
	private bool $require_upload = true;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * admin-post handler: process and redirect.
	 */
	public function handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in process().
		$files  = isset( $_FILES['rc_photo'] ) && is_array( $_FILES['rc_photo'] ) ? array( 'rc_photo' => $_FILES['rc_photo'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by PhotoStore.
		$result = $this->process( wp_unslash( $_POST ), $files ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in process().
		$this->redirect( $result['redirect'] );
	}

	/**
	 * Allow photo files that were not uploaded via HTTP (tests/CLI only).
	 *
	 * @param bool $require Require is_uploaded_file().
	 */
	public function set_require_upload( bool $require ): void {
		$this->require_upload = $require;
	}

	/**
	 * Process a submission. Returns the outcome and redirect target (no output, no exit).
	 *
	 * @param array<string, mixed> $post  Unslashed POST data.
	 * @param array<string, mixed> $files Upload entries (key rc_photo, RC-121).
	 * @return array{ok: bool, errors: list<string>, review: ?Review, redirect: string, reviews?: list<Review>}
	 */
	public function process( array $post, array $files = array() ): array {
		$settings = $this->plugin->settings();
		$return   = $this->return_url( $post );
		$form     = isset( $post['rc_form'] ) && ctype_digit( (string) $post['rc_form'] ) ? (string) $post['rc_form'] : '1';

		$fail = function ( array $errors, array $draft = array() ) use ( $return, $form ): array {
			$args = array(
				'rc_error' => implode( ',', $errors ),
				'rc_form'  => $form,
			);
			if ( $draft ) {
				$this->rate_hit( 'fails' );
				$token = strtolower( wp_generate_password( 20, false, false ) );
				$token = preg_replace( '/[^a-z0-9]/', '', $token );
				set_transient( 'review_captain_draft_' . $token, $draft, self::DRAFT_TTL );
				$args['rc_draft'] = $token;
			}
			return array(
				'ok'       => false,
				'errors'   => $errors,
				'review'   => null,
				// Anchor on the error box, which takes focus on load (QA F-06).
				'redirect' => add_query_arg( $args, $return ) . '#rc-form-' . $form . '-errors',
			);
		};

		if ( ! $settings->get( 'submissions', 'enabled', true ) ) {
			return $fail( array( 'disabled' ) );
		}
		if ( ! wp_verify_nonce( (string) ( $post[ self::NONCE_FIELD ] ?? '' ), self::NONCE_ACTION ) ) {
			return $fail( array( 'nonce' ) );
		}

		$success = function ( ?Review $review, bool $approved ) use ( $return, $form ): array {
			return array(
				'ok'       => true,
				'errors'   => array(),
				'review'   => $review,
				'redirect' => add_query_arg(
					array(
						'rc_submitted' => $approved ? '2' : '1',
						'rc_form'      => $form,
					),
					$return
				) . '#rc-form-' . $form,
			);
		};

		// Honeypot: silently pretend success, store nothing.
		if ( $settings->get( 'submissions', 'honeypot', true ) && '' !== trim( (string) ( $post[ self::HONEYPOT_FIELD ] ?? '' ) ) ) {
			return $success( null, false );
		}

		$ts_error = self::verify_timestamp( (string) ( $post['rc_ts'] ?? '' ) );
		if ( null !== $ts_error ) {
			return $fail( array( $ts_error ) );
		}

		$type = (string) ( $post['rc_context_type'] ?? '' );
		$cid  = (string) ( $post['rc_context_id'] ?? '' );
		if ( ! self::verify_context( $type, $cid, (string) ( $post['rc_context_sig'] ?? '' ) ) ) {
			return $fail( array( 'context' ) );
		}

		// Accepted submissions count fully; failed validations (which store a short-lived
		// draft) are limited to three times the hourly limit.
		$limit = (int) $settings->get( 'submissions', 'rate_limit_per_hour', 5 );
		if ( $this->rate_count() >= $limit || $this->rate_count( 'fails' ) >= 3 * $limit ) {
			return $fail( array( 'rate_limited' ) );
		}

		// SET-RC-11: proof-of-work check and external spam checks. Neutral message, nothing stored.
		// Only after the cheap context and rate checks, so rejected requests leave no single-use entry (P4-9).
		$spam = PowCaptcha::check( 'review', $post );
		// A correct but already used solution (double click, back button): only the replay of a
		// stored submission is answered like the first time; nothing new is stored (P2-16).
		$replay_only = PowCaptcha::REASON_REPLAYED === $spam;
		if ( null !== $spam && ! $replay_only ) {
			return $fail( array( PowCaptcha::public_code( $spam ) ) );
		}

		// Multi-product form (RC-123): signed list of context IDs, one review per rated context.
		$multi = null;
		if ( '' !== (string) ( $post['rc_context_ids'] ?? '' ) ) {
			if ( ! $settings->get( 'submissions', 'multi_product_enabled', false ) ) {
				return $fail( array( 'context' ) );
			}
			$multi = self::verify_context_list( $type, (string) $post['rc_context_ids'], (string) ( $post['rc_context_ids_sig'] ?? '' ) );
			if ( null === $multi ) {
				return $fail( array( 'context' ) );
			}
		}

		// SET-RC-32: only confirmed buyers/participants (trusted source). Clear message, nothing stored.
		$proofs = array();
		$gate   = new PurchaseGate( $this->plugin );
		if ( $gate->required() ) {
			$invite = PurchaseGate::invite_token( $post );
			foreach ( null === $multi ? array( $cid ) : $multi as $check_id ) {
				$check = $gate->check( $type, (string) $check_id, $invite );
				if ( ! $check['ok'] ) {
					return $fail( array( $check['code'] ) );
				}
				$proofs[ (string) $check_id ] = $check;
			}
		}

		// Field validation.
		$errors  = array();
		$rating  = (string) ( $post['rc_rating'] ?? '' );
		$title   = $settings->get( 'submissions', 'allow_title', true ) ? sanitize_text_field( (string) ( $post['rc_title'] ?? '' ) ) : '';
		$body    = sanitize_textarea_field( (string) ( $post['rc_body'] ?? '' ) );
		$name    = sanitize_text_field( (string) ( $post['rc_name'] ?? '' ) );
		$email   = sanitize_email( (string) ( $post['rc_email'] ?? '' ) );
		$consent = ! empty( $post['rc_consent'] );
		$limits  = self::text_limits( $settings );
		$min     = $limits[0];
		$max     = $limits[1];
		$len     = mb_strlen( $body );
		$items   = array();

		if ( null === $multi ) {
			if ( ! in_array( $rating, array( '1', '2', '3', '4', '5' ), true ) ) {
				$errors[] = 'rating';
			}
			if ( $len < $min ) {
				$errors[] = 'body_short';
			} elseif ( $len > $max ) {
				$errors[] = 'body_long';
			}
		} else {
			$raw_items = isset( $post['rc_items'] ) && is_array( $post['rc_items'] ) ? $post['rc_items'] : array();
			foreach ( $multi as $item_id ) {
				$raw         = isset( $raw_items[ $item_id ] ) && is_array( $raw_items[ $item_id ] ) ? $raw_items[ $item_id ] : array();
				$item_rating = (string) ( $raw['rating'] ?? '' );
				$item_body   = sanitize_textarea_field( (string) ( $raw['body'] ?? '' ) );
				if ( '' === $item_rating && '' === trim( $item_body ) ) {
					continue; // Not rated: customers may rate only some positions.
				}
				if ( ! in_array( $item_rating, array( '1', '2', '3', '4', '5' ), true ) ) {
					$errors[] = 'item_rating';
				}
				$item_len = mb_strlen( $item_body );
				if ( $item_len < $min ) {
					$errors[] = 'item_body_short';
				} elseif ( $item_len > $max ) {
					$errors[] = 'item_body_long';
				}
				$items[ $item_id ] = array(
					'rating' => $item_rating,
					'body'   => $item_body,
				);
			}
			if ( ! $items && ! $errors ) {
				$errors[] = 'items_empty';
			}
		}
		if ( mb_strlen( $title ) > 150 ) {
			$errors[] = 'title_long';
		}
		if ( '' === $name || mb_strlen( $name ) > 100 ) {
			$errors[] = 'name';
		}
		if ( '' === $email || ! is_email( $email ) || strlen( $email ) > 191 ) {
			$errors[] = 'email';
		} elseif ( self::email_domain_blocked( $email, self::list_setting( (string) $settings->get( 'submissions', 'block_email_domains', '' ) ) ) ) {
			$errors[] = 'email_blocked';
		}
		if ( $settings->get( 'submissions', 'require_consent', true ) && ! $consent ) {
			$errors[] = 'consent';
		}

		// Optional photo (RC-121): validated before anything is stored; single-context form only.
		$photo = null;
		$file  = isset( $files['rc_photo'] ) && is_array( $files['rc_photo'] ) ? $files['rc_photo'] : null;
		if ( $replay_only ) {
			$existing = $errors ? null : $this->find_replay( $settings, $post, $multi, $type, $cid, $rating, $title, $body, $email, $file, $proofs[ $cid ] ?? null );
			if ( null !== $existing ) {
				return $success( $existing, ReviewStatus::APPROVED === $existing->status ) + array( 'reviews' => array( $existing ) );
			}
			return $fail( array( PowCaptcha::public_code( PowCaptcha::REASON_REPLAYED ) ) );
		}
		if ( null !== $file && UPLOAD_ERR_NO_FILE !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) && null === $multi && $settings->get( 'submissions', 'photos_enabled', false ) ) {
			$photo_error = PhotoStore::validate( $file, 1024 * (int) $settings->get( 'submissions', 'photo_max_kb', 2048 ), $this->require_upload );
			if ( null !== $photo_error ) {
				$errors[] = $photo_error;
			} elseif ( ! $errors ) {
				$photo = PhotoStore::process( (string) $file['tmp_name'] );
				if ( null === $photo ) {
					$errors[] = 'photo_invalid';
				}
			}
		}

		$errors = array_values( array_unique( $errors ) );
		if ( $errors ) {
			return $fail(
				$errors,
				array(
					'rating' => in_array( $rating, array( '1', '2', '3', '4', '5' ), true ) ? $rating : '',
					'title'  => mb_substr( $title, 0, 150 ),
					'body'   => mb_substr( $body, 0, $max ),
					'name'   => mb_substr( $name, 0, 100 ),
					// R7-17: ratings and texts of a multi-product form (signed IDs only, bounded).
					'items'  => null === $multi ? array() : self::draft_items( $post['rc_items'] ?? null, $multi, $max ),
				)
			);
		}

		$unique  = (bool) $settings->get( 'submissions', 'multi_product_enabled', false ) && '' !== $type;
		$targets = null === $multi
			? array(
				( '' !== $cid ? $cid : '' ) => array(
					'rating' => $rating,
					'body'   => $body,
				),
			)
			: $items;
		$saved      = array();
		$duplicates = 0;
		$consent_v  = $consent ? PublicTexts::consent_version( $settings ) : '';
		// Request reference of an invitation link, resolved once: set on the review before the
		// incentive filter runs and reused when the response is recorded.
		$request_ref = RequestResponse::resolve( (string) ( $post[ RequestResponse::FIELD ] ?? '' ) );
		foreach ( $targets as $target_id => $item ) {
			$target_id = (string) $target_id;
			$review    = $this->build_review( $settings, $item['rating'], $title, $item['body'], $name, $email, $consent, $type, $target_id, $request_ref );
			$proof_key = null;
			if ( isset( $proofs[ $target_id ] ) && null !== $proofs[ $target_id ]['level'] ) {
				// Level confirmed by a trusted source (SET-RC-32, RC-041) – never by the visitor's input.
				$review->verification                = $proofs[ $target_id ]['level'];
				$review->meta['verification_source'] = $proofs[ $target_id ]['source'];
				$proof_key                           = self::proof_key( $proofs[ $target_id ], $type, $target_id );
			}
			if ( null !== $proof_key ) {
				// R7-03: one review per order line item (proof reference) and context, whatever name
				// or e-mail address is entered; the UNIQUE key rejects a second one as a duplicate.
				$review->submission_key = $proof_key;
			} elseif ( $unique && '' !== $target_id ) {
				$review->submission_key = self::submission_key( $email, $type, $target_id );
			} elseif ( null === $multi ) {
				// Double click / resent POST (review P2): the same rendered form with the same content
				// is stored once; the UNIQUE key makes this hold for parallel requests, too.
				$photo_sum              = null !== $photo && is_string( $file['tmp_name'] ?? null ) && is_readable( $file['tmp_name'] ) ? (string) sha1_file( $file['tmp_name'] ) : '';
				$review->submission_key = self::replay_key( (string) ( $post['rc_ts'] ?? '' ), $email, $type, $target_id, $item['rating'] . '|' . $title . '|' . $item['body'] . '|' . $photo_sum );
			}
			if ( ReviewStatus::PENDING === $review->status && self::auto_approve( $review ) ) {
				$review->status = ReviewStatus::APPROVED; // SET-RC-35: moderation rules below still hold it.
			}
			$hold = self::hold_reasons( $review, $settings );
			if ( $hold ) {
				$review->status = ReviewStatus::PENDING; // Moderation rules only hold, never drop (SET-RC-10).
			}
			try {
				$inserted = $this->plugin->reviews()->insert( $review );
				if ( $hold && null !== $inserted->id ) {
					$this->plugin->reviews()->record_hold( $inserted->id, $hold );
				}
				if ( '' !== $consent_v && null !== $inserted->id ) {
					$this->plugin->reviews()->record_consent( $inserted->id, $consent_v );
				}
				$saved[] = $inserted;
			} catch ( \Throwable $e ) {
				$existing = null !== $review->submission_key ? $this->plugin->reviews()->find_by_submission_key( $review->submission_key ) : null;
				$replay   = null !== $proof_key
					? self::same_submission( $existing, $item['rating'], $title, $item['body'], $email )
					: ! ( $unique && '' !== $target_id );
				if ( null !== $existing && null === $multi && $replay ) {
					// Replay of a stored submission: answer like the first request, store and notify nothing.
					return $success( $existing, ReviewStatus::APPROVED === $existing->status ) + array( 'reviews' => array( $existing ) );
				}
				if ( null !== $existing ) {
					++$duplicates; // UNIQUE submission_key: this person already rated this context.
					continue;
				}
				if ( ! $saved ) {
					return $fail( array( 'save' ) );
				}
			}
		}
		if ( ! $saved ) {
			return $fail( array( $duplicates > 0 ? 'duplicate' : 'save' ) );
		}
		$first = $saved[0];
		if ( null !== $photo && null !== $first->id ) {
			PhotoStore::store( $first->id, $photo );
		}

		$this->rate_hit();
		if ( $settings->get( 'submissions', 'notify_admin', true ) ) {
			$this->notify_admin( $first );
		}
		RequestResponse::record_ref( $this->plugin, $saved, $request_ref ); // P2-10: review over an invitation link.
		$out            = $success( $first, ReviewStatus::APPROVED === $first->status );
		$out['reviews'] = $saved;
		return $out;
	}

	/**
	 * Build a local submission record.
	 *
	 * @param \ReviewCaptain\Settings\Settings $settings Settings.
	 * @param string                          $rating   Rating 1–5.
	 * @param string                          $title    Title.
	 * @param string                          $body     Body.
	 * @param string                          $name     Name.
	 * @param string                          $email    E-mail.
	 * @param bool                            $consent  Consent.
	 * @param string                          $type     Context type.
	 * @param string                          $cid      Context ID.
	 * @param string|null                     $ref      Request reference of an invitation link, or null.
	 */
	private function build_review( $settings, string $rating, string $title, string $body, string $name, string $email, bool $consent, string $type, string $cid, ?string $ref = null ): Review {
		$now                     = gmdate( 'Y-m-d H:i:s' );
		$review                  = new Review();
		$review->kind            = Kind::REVIEW;
		$review->origin          = Origin::LOCAL_SUBMISSION;
		$review->platform        = Platform::LOCAL;
		$review->verification    = Verification::UNVERIFIED;
		$review->status          = 'approved' === $settings->get( 'general', 'new_review_status', 'pending' ) ? ReviewStatus::APPROVED : ReviewStatus::PENDING;
		$review->rating_value    = (float) $rating;
		$review->title           = $title;
		$review->body            = $body;
		$review->author_name     = $name;
		$review->author_email    = $email;
		$review->language        = substr( (string) determine_locale(), 0, 20 );
		$review->consent_publish = $consent;
		$review->consent_at      = $consent ? $now : null;
		$review->author_user_id  = is_user_logged_in() ? (int) get_current_user_id() : null;
		$review->context_type    = '' !== $type ? $type : null;
		$review->context_id      = '' !== $type && '' !== $cid ? $cid : null;
		if ( null !== $ref ) {
			$review->meta[ RequestResponse::META_KEY ] = $ref; // Readable by the incentive filter.
		}
		/**
		 * Whether this submission was received in exchange for a benefit (SET-RC-12), e.g. when an
		 * invitation campaign of an add-on promised a voucher. Only strict `true` sets the flag.
		 *
		 * The review meta `request_uuid` is already set for a submission over an invitation
		 * link, and the reference is passed as third argument (additive; older callbacks with two
		 * parameters keep working).
		 *
		 * @param bool        $incentivised Default false.
		 * @param Review      $review       Review (not yet stored).
		 * @param string|null $request_ref  Request reference (request UUID) of the invitation link, or null.
		 */
		$review->incentivised = true === apply_filters( 'review_captain_submission_incentivised', false, $review, $ref );
		return $review;
	}

	/**
	 * Whether a review that would wait for moderation is published at once (SET-RC-35, owner
	 * decision 08.12.2026: only "approve confirmed buyers immediately", Review Captain Pro). Asked
	 * only for reviews whose purchase or attendance a trusted source confirmed; moderation rules
	 * (hold_reasons()) still hold the review afterwards. Rules by star rating are not offered: a
	 * callback must never decide by the rating (no suppression of negative reviews).
	 *
	 * @param Review $review Review (not yet stored, status pending).
	 */
	public static function auto_approve( Review $review ): bool {
		if ( ! $review->verification->requires_source_contract() ) {
			return false;
		}
		/**
		 * Publish a new submission of a confirmed buyer or participant without moderation
		 * (SET-RC-35). Only strict `true` approves; moderation rules still hold the review. Must
		 * not depend on the star rating.
		 *
		 * @param bool   $approve Default false.
		 * @param Review $review  Review (not yet stored; verification purchase_verified or attendance_confirmed).
		 */
		return true === apply_filters( 'review_captain_submission_auto_approve', false, $review );
	}

	/**
	 * Moderation rules that hold this review (SET-RC-10): `hold_words` (whole words or phrases,
	 * case-insensitive, in title, text or name) and `hold_links` (http(s):// or www.). Returns rule
	 * codes only – never the matched content.
	 *
	 * @param Review                           $review   Review about to be stored.
	 * @param \ReviewCaptain\Settings\Settings $settings Settings.
	 * @return list<string>
	 */
	public static function hold_reasons( Review $review, $settings ): array {
		$text    = $review->title . "\n" . $review->body . "\n" . $review->author_name;
		$reasons = array();
		foreach ( self::list_setting( (string) $settings->get( 'submissions', 'hold_words', '' ) ) as $word ) {
			if ( preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $word, '/' ) . '(?![\p{L}\p{N}])/iu', $text ) ) {
				$reasons[] = 'hold_words';
				break;
			}
		}
		if ( $settings->get( 'submissions', 'hold_links', false ) && preg_match( '#(?:https?://|\bwww\.)\S#i', $text ) ) {
			$reasons[] = 'hold_links';
		}
		/**
		 * Reasons to hold a new submission for moderation (codes, no content). Returning a
		 * non-empty list holds the review (status pending); an empty list releases it.
		 *
		 * @param list<string> $reasons Reasons found by the settings.
		 * @param Review       $review  Review (not yet stored).
		 */
		$filtered = apply_filters( 'review_captain_submission_hold_reasons', $reasons, $review );
		return is_array( $filtered ) ? array_values( array_filter( array_map( 'sanitize_key', array_filter( $filtered, 'is_string' ) ) ) ) : $reasons;
	}

	/**
	 * Whether the e-mail domain (or a parent domain) is on the block list.
	 *
	 * @param string       $email   E-mail.
	 * @param list<string> $domains Blocked domains (lower case).
	 */
	public static function email_domain_blocked( string $email, array $domains ): bool {
		$at = strrpos( $email, '@' );
		if ( false === $at ) {
			return false;
		}
		$domain = strtolower( rtrim( substr( $email, $at + 1 ), '.' ) );
		/**
		 * Blocked e-mail domains for submissions (filter wins over the setting).
		 *
		 * @param list<string> $domains Domains.
		 */
		$domains = (array) apply_filters( 'review_captain_blocked_email_domains', $domains );
		foreach ( $domains as $blocked ) {
			$blocked = ltrim( strtolower( trim( (string) $blocked ) ), '@.' );
			if ( '' !== $blocked && ( $domain === $blocked || str_ends_with( $domain, '.' . $blocked ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Parse a list setting (one entry per line or comma separated): trimmed, lower case, unique.
	 *
	 * @param string $raw Raw setting.
	 * @return list<string>
	 */
	public static function list_setting( string $raw ): array {
		$out = array();
		$parts = preg_split( '/[\r\n,]+/', $raw );
		foreach ( false === $parts ? array() : $parts as $entry ) {
			$entry = mb_strtolower( trim( $entry ) );
			if ( '' !== $entry ) {
				$out[ $entry ] = $entry;
			}
		}
		return array_slice( array_values( $out ), 0, self::MAX_LIST_ENTRIES );
	}

	/**
	 * Effective text length limits of a review text (form, correction, workflow draft). The text is
	 * never empty (minimum 1 even with min_text_length 0), and a contradictory stored pair (minimum
	 * not below the maximum, e.g. from an import or an old backup, which skip the cross-field check)
	 * never makes every text invalid: the minimum is lowered to the maximum (review P2).
	 *
	 * @param \ReviewCaptain\Settings\Settings $settings Settings.
	 * @return array{0: int, 1: int} Minimum and maximum characters.
	 */
	public static function text_limits( $settings ): array {
		$max = max( 1, (int) $settings->get( 'submissions', 'max_text_length', 5000 ) );
		$min = max( 1, (int) $settings->get( 'submissions', 'min_text_length', 20 ) );
		return array( min( $min, $max ), $max );
	}

	/**
	 * Effective maximum of contexts per multi-product form (SET-RC-31).
	 */
	public static function max_items(): int {
		/**
		 * Maximum number of products in one multi-product form (1–50, default 20).
		 *
		 * @param int $max Maximum.
		 */
		return max( 1, min( self::MAX_ITEMS_LIMIT, (int) apply_filters( 'review_captain_form_max_items', self::MAX_ITEMS ) ) );
	}

	/**
	 * Effective minimum fill-in time in seconds (SET-RC-10; filter wins).
	 */
	public static function min_seconds(): int {
		$value = (int) Plugin::instance()->settings()->get( 'submissions', 'min_seconds', self::MIN_SECONDS );
		/**
		 * Minimum seconds between rendering and submitting the form (0–120).
		 *
		 * @param int $value Seconds from the setting.
		 */
		return max( 0, min( 120, (int) apply_filters( 'review_captain_form_min_seconds', $value ) ) );
	}

	/**
	 * Uniqueness key author + context (HMAC; the e-mail itself is not derivable from it).
	 *
	 * @param string $email E-mail.
	 * @param string $type  Context type.
	 * @param string $cid   Context ID.
	 */
	public static function submission_key( string $email, string $type, string $cid ): string {
		return hash_hmac( 'sha1', strtolower( trim( $email ) ) . '|' . $type . '|' . $cid, wp_salt( 'auth' ) );
	}

	/**
	 * Uniqueness key of a confirmed purchase proof (R7-03): one review per proof reference (order
	 * line item, customer account or invitation) and context. Null when the proof names nothing.
	 * HMAC: neither the order nor the customer is derivable from it.
	 *
	 * @param array<string, mixed> $proof Result of PurchaseGate::check().
	 * @param string               $type  Context type.
	 * @param string               $cid   Context ID.
	 */
	public static function proof_key( array $proof, string $type, string $cid ): ?string {
		$reference = (string) ( $proof['reference'] ?? '' );
		if ( '' === $reference ) {
			return null;
		}
		return hash_hmac( 'sha1', 'proof|' . (string) ( $proof['source'] ?? '' ) . '|' . $reference . '|' . $type . '|' . $cid, wp_salt( 'auth' ) );
	}

	/**
	 * Whether a stored review is the same submission again (resent form), not a second review.
	 *
	 * @param Review|null $existing Stored review.
	 * @param string      $rating   Rating as posted.
	 * @param string      $title    Title.
	 * @param string      $body     Text.
	 * @param string      $email    E-mail.
	 */
	private static function same_submission( ?Review $existing, string $rating, string $title, string $body, string $email ): bool {
		return null !== $existing
			&& (float) $rating === (float) $existing->rating_value
			&& $title === $existing->title
			&& $body === $existing->body
			&& strtolower( trim( $email ) ) === strtolower( trim( (string) $existing->author_email ) );
	}

	/**
	 * The stored review of a resent single-context submission (same form, same content), or null.
	 *
	 * @param \ReviewCaptain\Settings\Settings $settings Settings.
	 * @param array<string, mixed>             $post     Unslashed POST data.
	 * @param list<string>|null                $multi    Multi-product context IDs.
	 * @param string                           $type     Context type.
	 * @param string                           $cid      Context ID.
	 * @param string                           $rating   Rating as posted.
	 * @param string                           $title    Title.
	 * @param string                           $body     Text.
	 * @param string                           $email    Email address.
	 * @param array<string, mixed>|null        $file     Photo upload.
	 * @param array|null                       $proof    Confirmed purchase proof of the context (R7-03).
	 */
	private function find_replay( \ReviewCaptain\Settings\Settings $settings, array $post, ?array $multi, string $type, string $cid, string $rating, string $title, string $body, string $email, ?array $file, ?array $proof = null ): ?Review {
		$proof_key = null === $multi && null !== $proof && null !== ( $proof['level'] ?? null ) ? self::proof_key( $proof, $type, $cid ) : null;
		if ( null !== $proof_key ) {
			$existing = $this->plugin->reviews()->find_by_submission_key( $proof_key );
			return self::same_submission( $existing, $rating, $title, $body, $email ) ? $existing : null;
		}
		if ( null !== $multi || ( $settings->get( 'submissions', 'multi_product_enabled', false ) && '' !== $type && '' !== $cid ) ) {
			return null;
		}
		$photo_sum = '';
		if ( null !== $file && UPLOAD_ERR_OK === (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) && $settings->get( 'submissions', 'photos_enabled', false ) && is_string( $file['tmp_name'] ?? null ) && is_readable( $file['tmp_name'] ) ) {
			$photo_sum = (string) sha1_file( $file['tmp_name'] );
		}
		$key = self::replay_key( (string) ( $post['rc_ts'] ?? '' ), $email, $type, $cid, $rating . '|' . $title . '|' . $body . '|' . $photo_sum );
		return $this->plugin->reviews()->find_by_submission_key( $key );
	}

	/**
	 * Key of one rendered form submitted with one content (double-click protection, review P2).
	 * Stored in the UNIQUE submission_key column like the multi-product key, so retention and
	 * erasure clear it together with the e-mail; the e-mail is not derivable from it.
	 *
	 * @param string $ts      Signed render timestamp of the form (rc_ts).
	 * @param string $email   E-mail.
	 * @param string $type    Context type.
	 * @param string $cid     Context ID.
	 * @param string $content Rating, title and text.
	 */
	public static function replay_key( string $ts, string $email, string $type, string $cid, string $content ): string {
		return hash_hmac( 'sha1', 'once|' . $ts . '|' . strtolower( trim( $email ) ) . '|' . $type . '|' . $cid . '|' . $content, wp_salt( 'auth' ) );
	}

	/**
	 * Signature of a context list (multi-product form).
	 *
	 * @param string       $type Context type.
	 * @param list<string> $ids  Context IDs.
	 */
	public static function sign_context_list( string $type, array $ids ): string {
		return wp_hash( 'rc_ctxl|' . $type . '|' . implode( ',', $ids ), 'nonce' );
	}

	/**
	 * Normalise a context ID list (comma separated). Invalid IDs are dropped.
	 *
	 * @param string $raw Raw list.
	 * @return list<string>
	 */
	public static function parse_context_list( string $raw ): array {
		$ids = array();
		foreach ( explode( ',', $raw ) as $id ) {
			$id = trim( $id );
			if ( '' !== $id && preg_match( '/^[A-Za-z0-9_.:-]{1,64}$/', $id ) ) {
				$ids[ $id ] = $id;
			}
		}
		return array_slice( array_values( $ids ), 0, self::max_items() );
	}

	/**
	 * Verify a signed context list. Returns the IDs or null.
	 *
	 * @param string $type Context type (required).
	 * @param string $raw  Comma separated IDs.
	 * @param string $sig  Signature.
	 * @return list<string>|null
	 */
	public static function verify_context_list( string $type, string $raw, string $sig ): ?array {
		if ( '' === $type || ! in_array( $type, WidgetDefinition::CONTEXT_TYPES, true ) ) {
			return null;
		}
		$ids = self::parse_context_list( $raw );
		if ( ! $ids || implode( ',', $ids ) !== $raw || '' === $sig || ! hash_equals( self::sign_context_list( $type, $ids ), $sig ) ) {
			return null;
		}
		return $ids;
	}

	/**
	 * Messages/draft for a rendered form instance (from the redirect query).
	 *
	 * @param int $number Form instance number.
	 * @return array{success: string, errors: list<string>, draft: array<string, mixed>}
	 */
	public static function request_state( int $number ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$state = array(
			'success' => '',
			'errors'  => array(),
			'draft'   => array(),
		);
		$form  = isset( $_GET['rc_form'] ) ? sanitize_key( wp_unslash( (string) $_GET['rc_form'] ) ) : '1';
		if ( (string) $number !== $form ) {
			return $state;
		}
		if ( isset( $_GET['rc_submitted'] ) ) {
			$state['success'] = '2' === $_GET['rc_submitted']
				? __( 'Thank you! Your review is now visible.', 'review-captain' )
				: __( 'Thank you! Your review will be published after moderation.', 'review-captain' );
		}
		if ( isset( $_GET['rc_error'] ) ) {
			$codes           = explode( ',', sanitize_text_field( wp_unslash( (string) $_GET['rc_error'] ) ) );
			$state['errors'] = array_values( array_intersect( $codes, array_keys( self::error_messages() ) ) );
		}
		if ( isset( $_GET['rc_draft'] ) ) {
			$token = preg_replace( '/[^a-z0-9]/', '', (string) wp_unslash( $_GET['rc_draft'] ) );
			$draft = '' !== $token ? get_transient( 'review_captain_draft_' . $token ) : false;
			if ( is_array( $draft ) ) {
				$state['draft'] = array_map( 'strval', array_intersect_key( array_filter( $draft, 'is_scalar' ), array_flip( array( 'rating', 'title', 'body', 'name' ) ) ) );
				if ( isset( $draft['items'] ) && is_array( $draft['items'] ) ) {
					$state['draft']['items'] = self::draft_items( $draft['items'], array_slice( array_map( 'strval', array_keys( $draft['items'] ) ), 0, self::max_items() ), self::text_limits( Plugin::instance()->settings() )[1] );
				}
			}
		}
		// phpcs:enable
		return $state;
	}

	/**
	 * Draft values of a multi-product form (R7-17): per signed context ID the rating (1–5 or '')
	 * and the text (cut to the maximum length). Unknown IDs and empty positions are dropped.
	 *
	 * @param mixed    $raw Posted rc_items (or a stored draft).
	 * @param string[] $ids Allowed context IDs.
	 * @param int      $max Maximum text length.
	 * @return array<string, array{rating: string, body: string}>
	 */
	public static function draft_items( $raw, array $ids, int $max ): array {
		$out = array();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( $ids as $id ) {
			$item = isset( $raw[ $id ] ) && is_array( $raw[ $id ] ) ? $raw[ $id ] : array();
			if ( '' === $id || ! preg_match( '/^[A-Za-z0-9_.:-]{1,64}$/', $id ) ) {
				continue;
			}
			$rating = is_scalar( $item['rating'] ?? null ) ? (string) $item['rating'] : '';
			$body   = is_scalar( $item['body'] ?? null ) ? sanitize_textarea_field( (string) $item['body'] ) : '';
			$rating = in_array( $rating, array( '1', '2', '3', '4', '5' ), true ) ? $rating : '';
			if ( '' === $rating && '' === trim( $body ) ) {
				continue;
			}
			$out[ $id ] = array(
				'rating' => $rating,
				'body'   => mb_substr( $body, 0, max( 1, $max ) ),
			);
		}
		return $out;
	}

	/**
	 * All error messages.
	 *
	 * @return array<string, string>
	 */
	public static function error_messages(): array {
		$days = max( 1, ( new PurchaseGate( Plugin::instance() ) )->max_age_days() );
		return array(
			'disabled'     => __( 'Reviews cannot be submitted at this time.', 'review-captain' ),
			'nonce'        => __( 'Your session has expired. Please reload the page and submit the form again.', 'review-captain' ),
			'too_fast'     => __( 'The form was submitted too quickly. Please try again.', 'review-captain' ),
			'expired'      => __( 'The form has expired. Please reload the page.', 'review-captain' ),
			'context'      => __( 'The form is invalid. Please reload the page.', 'review-captain' ),
			'rate_limited' => __( 'You have already submitted several reviews. Please try again later.', 'review-captain' ),
			'rating'       => __( 'Please select a rating from 1 to 5 stars.', 'review-captain' ),
			'title_long'   => __( 'The title is too long (maximum 150 characters).', 'review-captain' ),
			'body_short'   => __( 'The review text is too short.', 'review-captain' ),
			'body_long'    => __( 'The review text is too long.', 'review-captain' ),
			'name'         => __( 'Please enter your name (maximum 100 characters).', 'review-captain' ),
			'email'        => __( 'Please enter a valid email address.', 'review-captain' ),
			'email_blocked' => __( 'A review cannot be submitted with this email address. Please use a different address.', 'review-captain' ),
			'consent'      => __( 'Please confirm your consent to publication.', 'review-captain' ),
			'save'         => __( 'Your review could not be saved. Please try again later.', 'review-captain' ),
			'duplicate'       => __( 'You have already reviewed this product.', 'review-captain' ),
			'items_empty'     => __( 'Please review at least one product.', 'review-captain' ),
			'item_rating'     => __( 'Please select 1 to 5 stars for each reviewed product.', 'review-captain' ),
			'item_body_short' => __( 'The text for a reviewed product is too short.', 'review-captain' ),
			'item_body_long'  => __( 'The text for a reviewed product is too long.', 'review-captain' ),
			'purchase_login'    => __( 'Only customers with a confirmed purchase can leave a review here. Please log in with your customer account or open the link from your review invitation.', 'review-captain' ),
			'purchase_required' => __( 'There is no confirmed purchase for this review. Reviews are only possible here after a confirmed purchase or through the link from a review invitation.', 'review-captain' ),
			'purchase_too_old'  => sprintf(
				/* translators: %s: number of days */
				_n( 'Reviews are only possible here up to %s day after the purchase. Your purchase was longer ago.', 'Reviews are only possible here up to %s days after the purchase. Your purchase was longer ago.', $days, 'review-captain' ),
				number_format_i18n( $days )
			),
			'photo_upload'      => PhotoStore::message( 'photo_upload' ),
			'photo_size'        => PhotoStore::message( 'photo_size' ),
			'photo_type'        => PhotoStore::message( 'photo_type' ),
			'photo_invalid'     => PhotoStore::message( 'photo_invalid' ),
			'photo_unsupported' => PhotoStore::message( 'photo_unsupported' ),
		) + PowCaptcha::messages();
	}

	/**
	 * Message for an error code.
	 *
	 * @param string $code Code.
	 */
	public static function error_message( string $code ): string {
		return self::error_messages()[ $code ] ?? '';
	}

	/**
	 * Signed render timestamp "ts:sig".
	 *
	 * @param int $ts Unix time.
	 */
	public static function sign_timestamp( int $ts ): string {
		return $ts . ':' . wp_hash( 'rc_ts|' . $ts, 'nonce' );
	}

	/**
	 * Verify timestamp. Returns error code or null.
	 *
	 * @param string $value Value.
	 */
	public static function verify_timestamp( string $value ): ?string {
		if ( ! preg_match( '/^(\d{9,11}):([a-f0-9]{32,64})$/', $value, $m ) || ! hash_equals( wp_hash( 'rc_ts|' . $m[1], 'nonce' ), $m[2] ) ) {
			return 'expired';
		}
		$age = time() - (int) $m[1];
		if ( $age < self::min_seconds() ) {
			return 'too_fast';
		}
		return $age > self::MAX_AGE ? 'expired' : null;
	}

	/**
	 * Signature for the form context (prevents visitors from choosing arbitrary contexts).
	 *
	 * @param string $type Context type.
	 * @param string $id   Context ID.
	 */
	public static function sign_context( string $type, string $id ): string {
		return wp_hash( 'rc_ctx|' . $type . '|' . $id, 'nonce' );
	}

	/**
	 * Verify context: whitelist + signature.
	 *
	 * @param string $type Type.
	 * @param string $id   ID.
	 * @param string $sig  Signature.
	 */
	public static function verify_context( string $type, string $id, string $sig ): bool {
		if ( '' !== $type && ! in_array( $type, WidgetDefinition::CONTEXT_TYPES, true ) ) {
			return false;
		}
		if ( '' !== $id && ! preg_match( '/^[A-Za-z0-9_.:-]{1,64}$/', $id ) ) {
			return false;
		}
		if ( '' === $type && '' !== $id ) {
			return false;
		}
		return '' !== $sig && hash_equals( self::sign_context( $type, $id ), $sig );
	}

	/**
	 * Rate-limit key from the hashed IP (never the plain IP).
	 */
	public static function rate_key(): string {
		return 'review_captain_rl_' . substr( wp_hash( 'rc_ip|' . self::rate_subject( \ReviewCaptain\Security\RateLimiter::client_ip() ), 'nonce' ), 0, 24 );
	}

	/**
	 * Rate-limit subject for an address: IPv4 as is, IPv6 reduced to its /64 prefix. A single
	 * IPv6 connection usually owns a whole /64, so per-address counting could be bypassed by
	 * rotating addresses (security review 2026-11).
	 *
	 * @param string $ip Remote address.
	 */
	public static function rate_subject( string $ip ): string {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $ip;
		}
		$packed = inet_pton( $ip );
		if ( false === $packed || 16 !== strlen( $packed ) ) {
			return $ip;
		}
		// IPv4-mapped addresses (::ffff:a.b.c.d) count as the IPv4 address.
		if ( str_starts_with( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return (string) inet_ntop( substr( $packed, 12 ) );
		}
		return (string) inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
	}

	/**
	 * Counter value in the current window.
	 *
	 * @param string $counter count|fails.
	 */
	private function rate_count( string $counter = 'count' ): int {
		$v = get_transient( self::rate_key() );
		return is_array( $v ) && isset( $v[ $counter ], $v['start'] ) && (int) $v['start'] > time() - HOUR_IN_SECONDS ? (int) $v[ $counter ] : 0;
	}

	/**
	 * Increment a counter (fixed one-hour window).
	 *
	 * @param string $counter count|fails.
	 */
	private function rate_hit( string $counter = 'count' ): void {
		$key = self::rate_key();
		$v   = get_transient( $key );
		if ( ! is_array( $v ) || ! isset( $v['start'] ) || (int) $v['start'] <= time() - HOUR_IN_SECONDS ) {
			$v = array(
				'count' => 0,
				'fails' => 0,
				'start' => time(),
			);
		}
		$v[ $counter ] = (int) ( $v[ $counter ] ?? 0 ) + 1;
		set_transient( $key, $v, max( 60, HOUR_IN_SECONDS - ( time() - (int) $v['start'] ) ) );
	}

	/**
	 * Notify moderators (SET-RC-09) – no review text, no e-mail address, only a hint and a link.
	 *
	 * @param Review $review Review.
	 */
	private function notify_admin( Review $review ): void {
		/**
		 * Filter the moderation URL used in notification mails.
		 *
		 * @param string $url    URL.
		 * @param Review $review Review.
		 */
		$url = (string) apply_filters( 'review_captain_moderation_url', admin_url( 'admin.php?page=review-captain' ), $review );
		( new Notifier( $this->plugin->settings() ) )->notify(
			Notifier::EVENT_REVIEW,
			array(
				'moderation_url' => $url,
				'approved'       => ReviewStatus::APPROVED === $review->status,
			)
		);
	}

	/**
	 * Validated return URL without previous rc_* parameters.
	 *
	 * @param array<string, mixed> $post POST.
	 */
	private function return_url( array $post ): string {
		$fallback = home_url( '/' );
		$url      = isset( $post['rc_return'] ) ? esc_url_raw( (string) $post['rc_return'] ) : '';
		$url      = '' !== $url ? wp_validate_redirect( $url, $fallback ) : $fallback;
		$url      = strtok( (string) $url, '#' );
		return remove_query_arg( array( 'rc_submitted', 'rc_error', 'rc_form', 'rc_draft' ), false !== $url ? $url : $fallback );
	}

	/**
	 * Redirect and stop.
	 *
	 * @param string $url URL.
	 */
	protected function redirect( string $url ): void {
		wp_safe_redirect( $url, 303 );
		exit;
	}
}
