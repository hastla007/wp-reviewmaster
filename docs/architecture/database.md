# Datenbank- und Migrationsplan (RC-028)

Status: an den implementierten Stand angeglichen (Schema v6, `src/Install/Schema.php`), Stand 2026-12-09. Grundlage: [`conventions.md`](conventions.md) Abschnitt Datenbank, [ADR-0001](../adr/0001-custom-tables-statt-cpt.md).
Wo dieses Dokument und der Code abweichen, gilt `src/Install/Schema.php`. Nicht umgesetzte Teile früherer Fassungen sind als „Ausblick (nicht in Schema v1)“ markiert; Änderungen am Schema nur per neuem Migrationsschritt und ADR.

## 1. Grundregeln

- Präfix: `{$wpdb->prefix}review_captain_` (z. B. `wp_review_captain_reviews`, Multisite `wp_3_review_captain_reviews`).
- Engine/Charset: InnoDB, `$wpdb->get_charset_collate()` (in der Regel `utf8mb4_unicode_520_ci`). Indizierte VARCHAR-Spalten max. 191 Zeichen.
- Zeiten: `DATETIME` in UTC, Format `Y-m-d H:i:s`, gesetzt aus PHP (`gmdate()`), **nicht** über MySQL `NOW()`/`CURRENT_TIMESTAMP` (Session-Zeitzone ist auf vielen Hosts nicht UTC). Wo `conventions.md` „NOW“ schreibt, ist ein per `$wpdb->prepare` übergebener UTC-Zeitstempel gemeint.
- Enums als `VARCHAR(20…40)` statt MySQL-`ENUM` (dbDelta-freundlich, erweiterbar ohne ALTER). Zulässige Werte erzwingt PHP (Value Objects).
- JSON-Spalten (`reviews.meta`, `jobs.payload`, `profiles.settings`, `profiles.sync_cursor`, `audit_log.context`) als `LONGTEXT`, geschrieben mit `wp_json_encode()`; **niemals Secrets** außer in `profiles.credentials_enc` (verschlüsselt, siehe [secrets.md](secrets.md)).
- Alle SQL über `$wpdb->prepare()`. Keine Fremdschlüssel-Constraints (dbDelta/Hosting-Kompatibilität); referentielle Integrität per Code und [Reconciliation](reconciliation.md).

## 2. Tabellen

Maßgeblich ist `src/Install/Schema.php` (`Schema::VERSION = 6`, Option `review_captain_db_version`; Änderungen von v2 siehe 2.8, v3: Spalte `reviews.sorted_at` + Index `status_sorted`, ADR-0010; v4: Tabelle `review_revisions` siehe 2.10; v5: `reviews.incentivised`, `reply_body`, `reply_at` siehe 2.9; v6: Index `author_user_id` siehe 2.11). Die Tabellen unten geben das dbDelta-SQL von Schema v1 **exakt** wieder (Typen in der Schreibweise des Codes). Spalten, die frühere Fassungen dieses Dokuments vorgesehen hatten, die aber nicht in Schema v1 enthalten sind, stehen jeweils unter „Ausblick (nicht in Schema v1)“; sie dürfen nur über einen neuen Migrationsschritt (`Schema::VERSION` erhöhen, Schritt in `Migrator::steps()`) eingeführt werden.

Logische Tabellenschlüssel (`Schema::TABLES`): `reviews`, `review_events`, `profiles`, `jobs`, `import_batches`, `audit_log`, ab v2 zusätzlich `review_tags`, `review_reports`, `review_media`, `questions` (2.8), ab v4 `review_revisions` (2.10). Der volle Name ergibt sich aus `Schema::table( $key )` = `$wpdb->prefix . 'review_captain_' . $key`.

### 2.1 `reviews`

| Spalte | Typ (Schema v1) | Anmerkung |
|---|---|---|
| `id` | `bigint(20) unsigned NOT NULL AUTO_INCREMENT` | PK |
| `uuid` | `char(36) NOT NULL` | öffentliche Referenz in Events/Exporten |
| `kind` | `varchar(20) NOT NULL DEFAULT 'review'` | `review` \| `testimonial` (`Domain\Kind`) |
| `origin` | `varchar(30) NOT NULL DEFAULT 'manual'` | `local_submission` \| `manual` \| `csv_import` \| `provider_sync` \| `connector` (`Domain\Origin`) |
| `platform` | `varchar(30) NOT NULL DEFAULT 'local'` | `local` \| `google` \| `trustpilot` \| `trusted_shops` \| `app_store` \| `google_play` \| `other` (`Domain\Platform`) |
| `profile_id` | `bigint(20) unsigned NULL` | → `profiles.id` |
| `external_id` | `varchar(191) NULL` | stabile Plattform-ID |
| `dedupe_key` | `char(40) NULL` | siehe 2.1.1 |
| `rating_value` | `decimal(6,2) NULL` | |
| `rating_scale_min` | `decimal(6,2) NOT NULL DEFAULT '1.00'` | |
| `rating_scale_max` | `decimal(6,2) NOT NULL DEFAULT '5.00'` | |
| `title` | `varchar(255) NOT NULL DEFAULT ''` | |
| `body` | `longtext NOT NULL` | sanitisiertes Plain-Text/eingeschränktes HTML |
| `language` | `varchar(20) NOT NULL DEFAULT ''` | BCP 47 |
| `author_name` | `varchar(191) NOT NULL DEFAULT ''` | |
| `author_email` | `varchar(191) NULL` | **nur** `origin=local_submission` |
| `author_user_id` | `bigint(20) unsigned NULL` | |
| `verification` | `varchar(30) NOT NULL DEFAULT 'unverified'` | `unverified` \| `purchase_verified` \| `attendance_confirmed` \| `external_platform` (`Domain\Verification`) |
| `status` | `varchar(20) NOT NULL DEFAULT 'pending'` | `pending` \| `approved` \| `rejected` \| `archived` \| `flagged` \| `removed` (`Domain\ReviewStatus`) |
| `context_type` | `varchar(40) NULL` | `post` \| `product` \| `event` \| `voucher` \| `app` \| `form` |
| `context_id` | `varchar(64) NULL` | |
| `source_url` | `text NULL` | nur `https`, validiert (siehe [embed-security.md](embed-security.md)) |
| `published_at` | `datetime NULL` | Originaldatum |
| `sorted_at` | `datetime NULL` | Sortierdatum = `published_at`, sonst `created_at`; vom Repository gepflegt, Index `status_sorted (status, sorted_at)` (Schema v3, ADR-0010) |
| `fetched_at` | `datetime NULL` | letzter erfolgreicher Abruf |
| `refresh_due_at` | `datetime NULL` | Pflicht-Refresh laut [retention-matrix.md](retention-matrix.md) |
| `consent_publish` | `tinyint(1) NOT NULL DEFAULT 0` | |
| `consent_at` | `datetime NULL` | |
| `import_batch_id` | `bigint(20) unsigned NULL` | → `import_batches.id` |
| `experience_id` | `varchar(191) NULL` | Suite-Erlebnis (RC-022) |
| `meta` | `longtext NULL` | JSON, keine Secrets |
| `created_at` | `datetime NOT NULL` | |
| `updated_at` | `datetime NOT NULL` | |
| `removed_at` | `datetime NULL` | Tombstone |

Indizes (exakt Schema v1):

```
PRIMARY KEY  (id)
UNIQUE KEY uuid (uuid)
UNIQUE KEY dedupe_key (dedupe_key)
UNIQUE KEY submission_key (submission_key)   -- ab v2
KEY status_kind_platform (status,kind,platform)
KEY rating_value (rating_value)
KEY created_at (created_at)
KEY context (context_type,context_id)
KEY author_email (author_email)
KEY author_user_id (author_user_id)   -- ab v6
KEY import_batch_id (import_batch_id)
KEY profile_id (profile_id)
KEY refresh_due_at (refresh_due_at)
```

#### 2.1.1 `dedupe_key` (TEC-004)

`dedupe_key` ist eine **gewöhnliche Spalte** `char(40) NULL` mit `UNIQUE KEY dedupe_key`. Sie wird ausschließlich in PHP befüllt: `Review::dedupe_key()` (`src/Domain/Review.php`) liefert

```
sha1( platform . '|' . (string) ( profile_id ?? 0 ) . '|' . external_id )
```

(40 Hex-Zeichen, kleingeschrieben), wenn `external_id` gesetzt und nicht leer ist, sonst `NULL` (mehrere `NULL` sind in UNIQUE zulässig). `Review::to_row()` schreibt den Wert bei jedem Insert/Update mit; es gibt **keine** generierte Spalte, keinen separaten `ALTER TABLE`-Schritt und damit auch keinen „generierten Modus“ bzw. „Fallback-Modus“.

- Upserts aus Sync und CSV-Import laufen über `ReviewRepository::upsert_external()`: Suche per `find_by_dedupe_key()`, sonst Insert; verliert der Insert ein Rennen gegen einen parallelen Lauf (Duplicate-Key-Fehler → `RuntimeException`), wird der vorhandene Datensatz erneut gelesen und aktualisiert. Der Moderationsstatus vorhandener Datensätze bleibt erhalten (außer bei `removed`).
- Direkte SQL-Schreibzugriffe außerhalb des Repositorys (z. B. `DevSeeder`) müssen `dedupe_key` selbst mit derselben Formel setzen.
- Die Reconciliation zählt Zeilen mit `external_id`, aber `dedupe_key IS NULL` (`missing_dedupe_keys`, [reconciliation.md](reconciliation.md) Schritt 8) – solche Zeilen können nur durch Schreibzugriffe am Repository vorbei entstehen.

### 2.2 `review_events`

Moderations-/Änderungshistorie je Review, geschrieben von `ReviewRepository::log_event()` (und beim CSV-Rollback gelesen/gelöscht).

| Spalte | Typ (Schema v1) | Anmerkung |
|---|---|---|
| `id` | `bigint(20) unsigned NOT NULL AUTO_INCREMENT` | PK |
| `review_id` | `bigint(20) unsigned NOT NULL` | → `reviews.id` |
| `action` | `varchar(40) NOT NULL` | z. B. `created`, `status_changed`, `edited` |
| `from_status` | `varchar(20) NULL` | |
| `to_status` | `varchar(20) NULL` | |
| `reason` | `varchar(500) NOT NULL DEFAULT ''` | Moderationsnotiz (sanitisiert, max. 500 Zeichen), kein Reviewtext, keine E-Mail |
| `user_id` | `bigint(20) unsigned NULL` | handelnder Benutzer, `NULL` bei System/Job/CLI ohne Benutzer |
| `created_at` | `datetime NOT NULL` | |

Indizes: `PRIMARY KEY (id)`, `KEY review_id (review_id)`, `KEY created_at (created_at)`.

**Ausblick (nicht in Schema v1):** `event_id` CHAR(36) UNIQUE (= `event_id` im Hook-Payload), `actor_type` (`user` \| `system` \| `job` \| `cli` \| `connector`), `reason_code` VARCHAR(64) (z. B. `rc.remote.removed`) und ein zusammengesetzter Index `review_created (review_id, created_at)`. Die früher vorgesehenen Namen `event_type`/`previous_status`/`new_status`/`actor_user_id`/`note` heißen in v1 `action`/`from_status`/`to_status`/`user_id`/`reason`.

### 2.3 `profiles`

| Spalte | Typ (Schema v1) | Anmerkung |
|---|---|---|
| `id` | `bigint(20) unsigned NOT NULL AUTO_INCREMENT` | PK |
| `platform` | `varchar(30) NOT NULL` | Werte wie `reviews.platform` |
| `label` | `varchar(191) NOT NULL DEFAULT ''` | |
| `profile_url` | `text NULL` | öffentlicher Link, nur https |
| `review_url` | `text NULL` | Link „Bewertung schreiben“ (CTA) |
| `external_ref` | `varchar(191) NULL` | Location-Name, Business-Unit-ID, eTrusted-Channel, Apple-App-ID, Paketname |
| `status` | `varchar(20) NOT NULL DEFAULT 'manual'` | Core setzt nur `manual` (`Profiles::STATUS_MANUAL`); weitere Werte setzt Pro |
| `settings` | `longtext NULL` | JSON: Budgets, Refresh-Overrides ([jobs.md](jobs.md) §8) |
| `credentials_enc` | `longtext NULL` | verschlüsselter Envelope ([secrets.md](secrets.md)); nie exportiert |
| `credentials_rev` | `int(10) unsigned NOT NULL DEFAULT 0` | Compare-and-swap bei Tokenrefresh |
| `key_id` | `varchar(16) NULL` | Fingerprint des verwendeten Schlüssels |
| `sync_cursor` | `longtext NULL` | JSON, providerdefiniert |
| `last_sync_at` | `datetime NULL` | |
| `last_error_code` | `varchar(64) NULL` | `rc.*` |
| `created_at` | `datetime NOT NULL` | |
| `updated_at` | `datetime NOT NULL` | |

Indizes: `PRIMARY KEY (id)`, `UNIQUE KEY platform_ref (platform,external_ref)` (mehrere `NULL` erlaubt), `KEY status (status)`.

**Ausblick (nicht in Schema v1):** `uuid` CHAR(36) UNIQUE, `connection_type` (`link` \| `manual` \| `api` \| `connector`), `owner` (`core` \| `pro` \| `connector:<key>`), `state` LONGTEXT (Budgetverbrauch, Backoff-bis, Zähler – in v1 liegen Budgetzähler in Optionen `review_captain_budget_*`, siehe `Jobs\Budget`), `last_success_at`, `next_sync_at`, `disconnected_at` sowie die Statuswerte `active` \| `paused` \| `auth_required` \| `disconnected` \| `archived`.

### 2.4 `jobs`

| Spalte | Typ (Schema v1) |
|---|---|
| `id` | `bigint(20) unsigned NOT NULL AUTO_INCREMENT` (PK) |
| `type` | `varchar(100) NOT NULL` |
| `idempotency_key` | `varchar(191) NOT NULL` |
| `payload` | `longtext NULL` (JSON, keine Secrets, keine E-Mails) |
| `status` | `varchar(20) NOT NULL DEFAULT 'queued'` – `queued` \| `running` \| `succeeded` \| `failed` \| `dead` \| `paused` (`JobQueue::STATUSES`) |
| `attempts` | `int(10) unsigned NOT NULL DEFAULT 0` |
| `max_attempts` | `int(10) unsigned NOT NULL DEFAULT 8` |
| `available_at` | `datetime NOT NULL` |
| `lease_owner` | `varchar(64) NULL` |
| `lease_expires_at` | `datetime NULL` |
| `last_error_code` | `varchar(64) NULL` |
| `last_error_message` | `varchar(500) NULL` (sanitisiert) |
| `created_at` | `datetime NOT NULL` |
| `updated_at` | `datetime NOT NULL` |

Indizes: `PRIMARY KEY (id)`, `UNIQUE KEY idempotency_key (idempotency_key)`, `KEY status_available (status,available_at)`, `KEY type_status (type,status)`, `KEY lease_expires_at (lease_expires_at)`. Semantik: [jobs.md](jobs.md).

### 2.5 `import_batches`

| Spalte | Typ (Schema v1) | Anmerkung |
|---|---|---|
| `id` | `bigint(20) unsigned NOT NULL AUTO_INCREMENT` | PK |
| `filename` | `varchar(191) NOT NULL DEFAULT ''` | ursprünglicher Dateiname (nur Anzeige); die Datei selbst wird nach Verarbeitung gelöscht |
| `status` | `varchar(20) NOT NULL DEFAULT 'completed'` | vom Importer gesetzt: `running` → `completed`, nach Rollback `rolled_back`; die Reconciliation setzt hängende `importing`-Batches auf `failed` |
| `rows_total` | `int(10) unsigned NOT NULL DEFAULT 0` | |
| `rows_imported` | `int(10) unsigned NOT NULL DEFAULT 0` | |
| `rows_skipped` | `int(10) unsigned NOT NULL DEFAULT 0` | |
| `created_by` | `bigint(20) unsigned NULL` | |
| `created_at` | `datetime NOT NULL` | |
| `rolled_back_at` | `datetime NULL` | |

Indizes: `PRIMARY KEY (id)`, `KEY status (status)`. Rollback = Löschen der `reviews` mit `import_batch_id` (samt ihrer `review_events`), sofern sie seither nicht moderiert/geändert wurden.

**Ausblick (nicht in Schema v1):** `uuid` CHAR(36) UNIQUE, `source_format` (z. B. `csv_v1`, `play_console_csv`), `file_sha256` CHAR(64) (Wiederholungserkennung), `rows_failed`, `error_summary` LONGTEXT (JSON: Zeilennummer + Fehlercode, keine Zeileninhalte), `completed_at`, Index `status_created (status, created_at)` und der vollständige Statussatz `uploaded` \| `validating` \| `importing` \| `completed` \| `failed` \| `rolled_back`.

### 2.6 `audit_log`

Geschrieben von `Audit\AuditLog::record()`; `context` wird gegen eine Allowlist gefiltert (Filter `review_captain_audit_allowed_keys`), Schlüssel, die nach Secret/Token/E-Mail/Text/IP aussehen, werden nie gespeichert.

| Spalte | Typ (Schema v1) | Anmerkung |
|---|---|---|
| `id` | `bigint(20) unsigned NOT NULL AUTO_INCREMENT` | PK |
| `event` | `varchar(80) NOT NULL` | z. B. `review.status_changed`, `settings.updated`, `reconcile.completed` |
| `object_type` | `varchar(40) NOT NULL DEFAULT ''` | |
| `object_id` | `varchar(64) NOT NULL DEFAULT ''` | UUID/ID, keine PII |
| `user_id` | `bigint(20) unsigned NULL` | |
| `context` | `longtext NULL` | JSON, allowlist-gefiltert: keine Secrets, kein Reviewtext, keine E-Mail, **keine IP** |
| `created_at` | `datetime NOT NULL` | |

Indizes: `PRIMARY KEY (id)`, `KEY event (event)`, `KEY created_at (created_at)`, `KEY object (object_type,object_id)`.

**Ausblick (nicht in Schema v1):** `actor_type` (wie geplant für `review_events`), `result` (`success` \| `failure`), `error_code` VARCHAR(64) und ein Index `action_occurred`. Die früher vorgesehenen Namen `occurred_at`/`actor_user_id`/`action`/`object_ref` heißen in v1 `created_at`/`user_id`/`event`/`object_id`.

### 2.8 Schema v2 (Migrationsschritt 2, Stand 2026-11-16)

Strukturänderungen per dbDelta, Datenschritt `Migrator::steps()[2]` (idempotent: `revision = 0` für Zeilen ohne Wert; `submission_key` wird **nicht** nachgetragen). Alle neuen Funktionen sind standardmäßig aus (Einstellungen siehe [option-schema.md](../settings/option-schema.md) §4.4/4.5); ohne sie bleiben die neuen Tabellen leer.

**`reviews` – neue Spalten**

| Spalte | Typ | Anmerkung |
|---|---|---|
| `submission_key` | `char(40) NULL`, `UNIQUE KEY submission_key` | HMAC-SHA1(`lower(email)|context_type|context_id`, `wp_salt('auth')`) – „eine Bewertung je Person und Kontext“, nur gesetzt bei `submissions.multi_product_enabled` (RC-123); der Eraser setzt sie auf `NULL` |
| `revision` | `int(10) unsigned NOT NULL DEFAULT 0` | Inhaltsrevision; jedes `ReviewRepository::update()` setzt `revision = revision + 1` in SQL. Optimistic Lock des Editors (`update( $r, false, true )` → `WHERE revision = <gelesen>`), TEC-005 R-12a. Statuswechsel ändern sie nicht (Status-CAS ist unabhängig, R-12b). |

**`review_tags`** (RC-124, interne Tags): `id` PK, `review_id` BIGINT, `tag` VARCHAR(40), `created_at`; `UNIQUE KEY review_tag (review_id,tag)`, `KEY tag (tag)`. Eigene Tabelle, damit ein Provider-Sync (der `reviews.meta` neu schreibt) Tags nie verliert. Nie öffentlich, nicht im CSV-Export, nicht in Events.

**`review_reports`** (RC-124, öffentliche Meldungen): `id` PK, `review_id`, `reason` VARCHAR(30) (`spam`\|`offensive`\|`personal_data`\|`fake`\|`other`), `created_at`, `resolved_at` NULL; Indizes `review_id`, `resolved_at`. **Keine Daten zur meldenden Person.** Eine Statusentscheidung auf einem `flagged`-Review setzt `resolved_at`.

**`review_media`** (RC-121, Foto-Reviews): `id` PK, `review_id`, `file` VARCHAR(100) UNIQUE (Zufallsname `photo-<32 hex>.<jpg|png|webp>` im geschützten Verzeichnis `uploads/review-captain-photos/`), `mime`, `bytes`, `width`, `height`, `created_at`; `KEY review_id`. Auslieferung nur über `admin-post.php?action=review_captain_photo`.

**`questions`** (RC-122, Produkt-Q&A – bewusst **nicht** `reviews`): `id` PK, `uuid` CHAR(36) UNIQUE, `context_type` VARCHAR(40), `context_id` VARCHAR(64), `question` TEXT, `answer` TEXT NULL, `author_name`, `author_email` NULL (optional), `status` (`pending`\|`approved`\|`rejected`), `answered_by`, `answered_at`, `created_at`, `updated_at`; Indizes `context_status (context_type,context_id,status)`, `author_email`, `status`. Abgelehnte Fragen löscht die Retention nach `privacy.retention_rejected_days`.

Referentielle Integrität: `ReviewRepository::delete()`/`delete_if_status()` löschen über `purge_related()` Verlauf, Tags, Meldungen und Fotos (inkl. Datei). Verwaiste Zeilen (z. B. ein Moderationsschreibvorgang, der nach einem Löschen ankommt) meldet und entfernt die Reconciliation (`orphan_rows`, `fixed.orphans_removed`).

### 2.10 Schema v4 (Migrationsschritt 4, Stand 2026-11-16)

Korrektur durch die verfassende Person (RC-125A, [author-correction.md](../decisions/author-correction.md)). Strukturänderung per dbDelta (neue Tabelle), Datenschritt `Migrator::steps()[4]` ohne Daten. Die Funktion ist standardmäßig aus (`submissions.corrections_enabled`); ohne sie bleibt die Tabelle leer.

**`review_revisions`** – Fassungen einer Bewertung (Vorschläge und frühere Texte):

| Spalte | Typ | Anmerkung |
|---|---|---|
| `id` | `bigint(20) unsigned NOT NULL AUTO_INCREMENT` | PK |
| `review_id` | `bigint(20) unsigned NOT NULL` | → `reviews.id` |
| `base_revision` | `int(10) unsigned NOT NULL DEFAULT 0` | `reviews.revision` beim Vorschlag; Freigabe nur, wenn er noch passt (Revisions-CAS) |
| `status` | `varchar(20) NOT NULL DEFAULT 'proposed'` | `proposed` \| `approved` \| `rejected` \| `superseded` (frühere veröffentlichte Fassung oder ersetzter/zurückgenommener Vorschlag) |
| `rating_value` | `decimal(4,2) NULL` | |
| `title` | `varchar(191) NOT NULL DEFAULT ''` | |
| `body` | `text NOT NULL` | |
| `channel` | `varchar(10) NOT NULL DEFAULT 'link'` | `link` (Einmal-Link an die gespeicherte E-Mail) \| `user` (angemeldete verfassende Person) |
| `decided_by` | `bigint(20) unsigned NULL` | WP-User der Entscheidung |
| `decided_at` | `datetime NULL` | |
| `reason` | `varchar(40) NOT NULL DEFAULT ''` | z. B. `replaced`, `new_proposal`, `withdrawn`, `author_withdrawn` |
| `created_at` | `datetime NOT NULL` | |

Indizes: `KEY review_status (review_id,status)`, `KEY status_created (status,created_at)`. Aufbewahrung: entschiedene Fassungen werden nach `privacy.retention_corrections_days` (Standard 90) gelöscht (`CorrectionService::purge_old()`); Löschen der Bewertung entfernt sie über `purge_related()`. Inhalte sind personenbezogen (Datenauskunft „frühere Fassungen“, Eraser).

### 2.9 Schema v5 (Migrationsschritt 5, Stand 2026-11-24)

Entscheidungen der Inhaberin E4 und E7 vom 24.11.2026 (SET-RC-12, SET-RC-13). Strukturänderung per dbDelta, Datenschritt `Migrator::steps()[5]` (idempotent: `incentivised = 0` für Zeilen ohne Wert; nie geraten als `1`; Antworten werden nicht nachgetragen – Plattform-Antworten bleiben in `meta.reply`). Kein neuer Index, keine neue Tabelle, keine neue Option.

**`reviews` – neue Spalten**

| Spalte | Typ | Anmerkung |
|---|---|---|
| `incentivised` | `tinyint(1) NOT NULL DEFAULT 0` | „Gegen einen Vorteil erhalten“. Gesetzt von Moderierenden (Editor), Workflows/Kampagnen (`WorkflowService::create_draft()`, Filter `review_captain_submission_incentivised`) und CSV-Import (Spalte `incentivised`). `upsert_external()` verknüpft per ODER: ein Abgleich entfernt das Merkmal nie. Kein personenbezogenes Datum (bleibt bei der Anonymisierung). |
| `reply_body` | `text NULL` | öffentliche Händlerantwort auf eine **eigene** Bewertung (nur `platform = local`, sonst `reply_on_external`). Zählt nie in Durchschnitte (`summary_by_platform()` liest nur `rating_value`). |
| `reply_at` | `datetime NULL` | Datum der Antwort (UTC), nur mit `reply_body`. |

Datenschutz und Aufbewahrung: Beide Antwortspalten erscheinen in der Datenauskunft („Antwort des Händlers“, „Antwort am (UTC)“) und im CSV-Export (`reply_body`, `reply_at`). Die Anonymisierung des Erasers leert sie (die Antwort kann die Person ansprechen), ebenso der Tombstone (`scrub_removed()`). Aufbewahrungsfristen (`Maintenance\Retention`) löschen ganze Zeilen; Antwort und Merkmal gehen mit der Bewertung, ohne eigene Frist. Deinstallation mit Datenlöschung droppt die Tabelle (§4.4) – nichts Zusätzliches.

### 2.11 Schema v6 (Migrationsschritt 6, Stand 2026-12-09)

Vertrag 1.4.0, [ADR-0012](../adr/0012-index-author-user-id.md). Neuer Index `KEY author_user_id (author_user_id)` auf `reviews` für die Bewertungen einer Person (`review_captain_get_reviews_by_author_v1()`, Datenschutz-Export und -Löschung mit `author_email = … OR author_user_id = …`). Strukturänderung per dbDelta; `Migrator::steps()[6]` hat keinen Datenteil. Keine neue Spalte, Tabelle oder Option.

### 2.7 Kandidaten für weitere Indizes (nicht Teil von v1)

Nur nach Messung ([scaling.md](scaling.md)) und per ADR: `reviews (profile_id, status)`, `reviews (status, created_at)` für sortierte Adminlisten, FULLTEXT `(title, body)` für Suche. (`reviews (refresh_due_at)` und `reviews (profile_id)` sind bereits in Schema v1 enthalten.)

## 3. Optionen (Präfix `review_captain_`)

| Option | Autoload | Inhalt |
|---|---|---|
| `review_captain_db_version` | nein | Integer-Schemaversion (`Schema::VERSION`, beginnt bei `1`), unabhängig von der Plugin-Version |
| `review_captain_installed_at` | nein | Zeitpunkt der Erstinstallation (UTC) |
| `review_captain_settings` | ja | globale Einstellungen (Schema über `review_captain_settings_schema`, siehe [option-schema.md](../settings/option-schema.md)), keine Secrets |
| `review_captain_settings_version` | nein | Version des Einstellungsschemas (`SettingsSchema::VERSION`) |
| `review_captain_caps_installed` | nein | Liste der vom Plugin bereits vergebenen Capabilities je Rolle (siehe [capabilities.md](capabilities.md)) |
| `review_captain_upgrade_lock` | nein | Unix-Zeitstempel – Upgrade-Sperre (`Installer::maybe_upgrade()`), gilt 300 s |
| `review_captain_runner_heartbeat` | nein | letzte Runner-Läufe je Kanal (`wp_cron`, `cli`, `action_scheduler`) |
| `review_captain_instance` | nein | `{home_url_hash, last_seen_at}` für Restore-/Klon-Erkennung ([reconciliation.md](reconciliation.md)) |
| `review_captain_reconcile_required` | nein | Sperre für Jobs mit Außenwirkung bis Reconciliation abgeschlossen |
| `review_captain_key_check` | nein | Schlüssel-Fingerprint + Testchiffrat ([secrets.md](secrets.md)) |
| `review_captain_budget_*` | nein | Budgetzähler je Profil/Fenster (`Jobs\Budget`, [jobs.md](jobs.md) §8) |
| `review_captain_connectors_state` / `review_captain_connectors_known` | nein | Connector-Status und bekannte Connectoren ([contract-v1.md](../connectors/contract-v1.md)) |
| `review_captain_feedback_campaigns` | nein | ab v2: Feedback-Links (RC-126) `{id, label, target, profile_id, target_url, whatsapp_number, whatsapp_text, created_at}`, höchstens 50, keine personenbezogenen Daten |

**Ausblick (nicht in v1 umgesetzt):** `review_captain_migration_error` (letzter Migrationsfehler) und `review_captain_oauth_state_{sha256}` (kurzlebige OAuth-States, [rest-oauth.md](rest-oauth.md), Pro).

Die Datenlösch-Option bei Deinstallation ist Teil von `review_captain_settings` (`privacy.delete_data_on_uninstall`, Default `false`).

## 4. Installation, Upgrade, Rollback

### 4.1 Wann migriert wird

Nur bei (a) Aktivierung, (b) `admin_init`, wenn `review_captain_db_version` < Codeversion, (c) `wp review-captain schema upgrade`. **Nie** bei Frontend-, REST- oder Cron-Requests; der Job-Runner prüft die Version und pausiert sich bei Abweichung (kein Claim), bis migriert ist.

### 4.2 Ablauf

1. Sperre setzen: `add_option( 'review_captain_upgrade_lock', time() )` (atomar, schlägt fehl, wenn vorhanden). Eine Sperre, die älter als 300 s ist, wird übernommen; die Sperre wird im `finally` wieder gelöscht.
2. `Schema::install()` – dbDelta mit allen Tabellen (strenges dbDelta-Format: zwei Leerzeichen nach `PRIMARY KEY`, jede Spalte eigene Zeile, Schlüssel benannt).
3. `Migrator::run( $from, $to )` führt die geordneten, **idempotenten** Schritte aus `Migrator::steps()` (Schlüssel = Zielversion) für `(from, to]` aus. In Schema v1 gibt es nur Schritt `1` (leer). `review_captain_db_version` wird nach allen Schritten auf `Schema::VERSION` gesetzt; da jeder Schritt wiederholbar sein muss, setzt ein abgebrochener Lauf beim nächsten Mal sicher erneut an.
4. Ausblick (nicht in Schema v1): Datenmigrationen über ~5.000 Zeilen sollen nicht synchron, sondern als Job (`maintenance.migrate_backfill`, Batches à 500) laufen.
5. Capabilities nachziehen ([capabilities.md](capabilities.md) §4).
6. Action `review_captain_installed( $from, $to )` auslösen; Reconciliation ([reconciliation.md](reconciliation.md)), Sperre lösen.

Fehler: Ausblick (nicht in v1) – Schritt-ID + Fehlercode in `review_captain_migration_error` und Admin-Hinweis; in v1 wird der nächste `admin_init` den Lauf nach Ablauf der Sperre wiederholen. Das Frontend arbeitet mit dem letzten konsistenten Schema weiter (Schritte sind additiv).

### 4.3 Kompatibilität und Rollback

- **Expand/Contract:** Ein Release fügt nur hinzu (Spalten nullable oder mit Default, neue Indizes, neue Tabellen). Entfernen/Umbenennen erst, wenn mindestens ein Minor-Release lang kein Code die alte Struktur nutzt.
- **Keine automatischen Down-Migrationen.** Downgrade auf eine ältere Plugin-Version innerhalb derselben Major-Version funktioniert, weil das Schema additiv ist; die ältere Version erkennt `db_version` > bekannte Version, zeigt einen Hinweis und führt keine Migration aus (kein dbDelta, das Spalten „zurückbaut“ – dbDelta löscht ohnehin nie Spalten).
- Major-Upgrades mit Contract-Schritten: vorher Backup-Hinweis in der Oberfläche; Ausblick: `wp review-captain schema upgrade --dry-run` soll SQL listen (in v1 nicht vorhanden).
- Restore eines alten Backups: Versionsvergleich + Reconciliation.

### 4.4 Deinstallation (`uninstall.php`)

Nur wenn `privacy.delete_data_on_uninstall = true` **pro Site** (`Privacy\Uninstaller`): Tabellen droppen, Optionen `review_captain_*` löschen, Capabilities entfernen, Cron-Events entfernen. Sonst bleibt alles erhalten. Daten in Quellsystemen (Plattformen) werden nie gelöscht.

## 5. Multisite-Scope

- Jede Site hat eigene Tabellen und Optionen über `$wpdb->prefix`; es gibt **keine** netzwerkweiten Tabellen (`base_prefix`) in v1.
- Netzwerkaktivierung installiert nicht synchron alle Sites, sondern jede Site beim ersten `admin_init`/CLI-Aufruf (Versionsvergleich). Ausblick: eine CLI-Option `--network` für `wp review-captain schema upgrade` (in v1 nicht vorhanden; je Site mit `--url=` aufrufen).
- Neue Site (`wp_initialize_site`): bei netzwerkweit aktivem Plugin sofort installieren.
- Ausblick (nicht in v1): Site-Löschung – Tabellen über den Filter `wpmu_drop_tables` ergänzen, damit WordPress sie mitlöscht.
- Details: [multisite.md](multisite.md).

## 6. Ausblick: Pro-Tabellen (nicht verbindlich)

Pro besitzt eigene Tabellen und eine eigene Schemaversion (`review_captain_pro_db_version`); Core liest sie nie. Vorschlag (Präfix und Spalten entscheidet das Pro-Repository per ADR):

| Tabelle (Vorschlag) | Zweck | Wichtigster Unique-Key |
|---|---|---|
| `{prefix}review_captain_pro_requests` | Einladungs-Lifecycle (RC-024) | `sha1(experience_id|recipient_ref|campaign_id)` (RC-025) |
| `{prefix}review_captain_pro_campaigns` | Kampagnen | `uuid` |
| `{prefix}review_captain_pro_suppressions` | Opt-out/Sperren je Empfängerreferenz | `recipient_ref_hash` |
| `{prefix}review_captain_pro_provider_events` | eingegangene Provider-/Suite-Ereignisse | `(source, event_id)` |
| `{prefix}review_captain_pro_media_testimonials` | Bild/Video/Audio-Testimonials inkl. Rechtebeleg | `uuid` |
| `{prefix}review_captain_pro_trust_assets` | Trustmarks/Auszeichnungen | `uuid` |

Pro-Jobs nutzen die Core-Tabelle `jobs` (eigene `type`-Werte mit Präfix `pro.`).

## Abnahme

- [ ] Frische Installation (MySQL 8.0, MariaDB 10.6) erzeugt alle sechs Tabellen mit exakt den Spalten/Indizes aus `src/Install/Schema.php` bzw. Abschnitt 2 (`SHOW CREATE TABLE` gegen Snapshot-Test).
- [ ] Zweiter Aktivierungslauf und `wp review-captain schema upgrade` ändern nichts (dbDelta-Diff leer).
- [ ] `dedupe_key` wird bei jedem Insert/Update aus `Review::dedupe_key()` gesetzt; zwei Datensätze mit gleicher Plattform/Profil/`external_id` scheitern am UNIQUE-Key bzw. werden per `upsert_external()` zusammengeführt (Test).
- [ ] Abgebrochene Migration (Fehler in Schritt N simuliert) setzt beim nächsten `admin_init` bei Schritt N fort; Frontend bleibt funktionsfähig.
- [ ] Frontend-Request mit veralteter `db_version` löst keine Schemaänderung aus (Test mit Query-Logging).
- [ ] Downgrade um eine Minor-Version erzeugt keinen Fatal Error und keinen Datenverlust.
- [ ] Multisite: Site 2 und Site 3 haben getrennte Tabellen. (Ausblick: Löschen von Site 3 entfernt ihre Tabellen.)
- [ ] Deinstallation ohne Löschoption hinterlässt alle Daten; mit Löschoption sind Tabellen, Optionen, Caps und Cron-Events entfernt.
