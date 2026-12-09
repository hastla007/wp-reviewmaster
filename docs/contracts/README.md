# Review Captain – Verträge und Spezifikationen (Index)

Stand: 2026-11-23. Alle Dokumente sind **Spezifikationen im Entwurf zur Abnahme**, sofern nicht anders markiert. Verbindliche Namen, Tabellen, Hooks, Statuswerte und das Fehlercode-Format stammen aus [`../architecture/conventions.md`](../architecture/conventions.md); bei Widerspruch gilt conventions.md. Anbieterspezifische Werte (Auth, Scopes, Limits, Cache-Fristen) sind hier **nicht bestätigt** und werden in den Auth-/Provider-Records (RC-010–RC-013, RC-026) festgelegt.

## Dokumente

| Dokument | TODO | Inhalt | Status |
|---|---|---|---|
| [system-of-record.md](system-of-record.md) | RC-017 | Eigentumsmatrix je Datenart, Regeln gegen Doppelführung | Entwurf |
| [review-schema-v1.md](review-schema-v1.md) + [schema/review.v1.json](schema/review.v1.json) | RC-018 | Feldliste (= Spalten `reviews`), Skalen, Sprache, externe ID/Dedupe, Kontext, Cachezeit, Tombstone, Sichtbarkeitslogik | Entwurf |
| [testimonial-schema-v1.md](testimonial-schema-v1.md) | RC-019 | Core-Text-Testimonials (`kind=testimonial`), Pro-Medien-/Rechtetabellen, Ablauf, Widerruf | Entwurf; Rechtetexte hängen an RC-015 |
| [provider-v1.md](provider-v1.md) | RC-020 | Provider-Interface, Registry `review_captain_providers_v1`, `SyncService`, Fixtures (`demo`) | an Implementierung angeglichen |
| [experience-event-v1.md](experience-event-v1.md) + [schema/experience-event.v1.json](schema/experience-event.v1.json) | RC-021, CON-004 | Ereignisvertrag `review_captain.experience_event.v1` | Entwurf |
| [experience-ownership.md](experience-ownership.md) | RC-022 | ID-Verantwortliche und Dedupe je Quelle (WooCommerce, Voucher, Pass, Form) | **Spezifikation; Bestätigung durch Quell-Plugins offen** |
| [recipient-resolver-v1.md](recipient-resolver-v1.md) | RC-023 | Kontaktauflösung nur zur Versandzeit | Entwurf |
| [request-lifecycle.md](request-lifecycle.md) | RC-024 | Zustände, Mermaid-Diagramm, Übergangstabelle, Pro-Tabelle `requests` | Entwurf |
| [invitation-rule.md](invitation-rule.md) | RC-025 | Einladungsschlüssel, Suite-Sperre, Versand-Ledger, Empfänger-Guard, SQL | Entwurf |
| [../architecture/error-codes.md](../architecture/error-codes.md) | RC-030 | Fehlercodes, Retry-Klassen, Integrationsstatus | an Implementierung angeglichen; nicht implementierte Codes „geplant“ |
| [workflow-provider-v1.md](workflow-provider-v1.md) | RC-WF-01, -02, -03, -06 | Trigger, Payload-Allowlists, Services, zulässige Auslöser | **nicht normativ** (F-12, 16.11.2026); maßgeblich ist `docs/SPEC-suite-events.md` in `wp-workflowmaster` |
| [author-reviews-v1.md](author-reviews-v1.md) | – | Lesefunktion `review_captain_get_reviews_by_author_v1()`: Bewertungen einer Person ohne Text und Kontaktdaten (Vertrag 1.4.0) | **verbindlich**, implementiert |
| [race-conditions.md](race-conditions.md) | TEC-005 | 12 Szenarien mit erwartetem Verhalten und Testfällen | Entwurf |
| [cross-site-interfaces.md](cross-site-interfaces.md) | TEC-011 | Voraussetzungen für spätere signierte REST/Webhooks | Entwurf (v1: nicht implementiert) |
| [widget-v1.md](widget-v1.md) | RC-049–RC-055, RC-039, RC-118 | Shortcode-/Block-/Formularvertrag | **verbindlich**, an Implementierung angeglichen |
| [../settings/pro-matrix.md](../settings/pro-matrix.md) | SET-RC-06, SET-RC-07 | Add-on-Felder (`review_captain_settings_schema`, `owner => 'pro'`, `replaces_hint`), Schreibrecht je Feld (`review_captain_pro_field_writable`, Vorgabe aus `review_captain_pro_settings_writable`), Hinweiszeilen `{id, tab, title, text, link}` (`review_captain_settings_hints`) mit festen Kennungen | Entwurf; Kennungen geprüft durch `tests/Unit/Admin/SettingsHintsContractTest.php` |
| [../hooks.md](../hooks.md) | – | generierte Referenz aller `review_captain_*`-Hooks (`bin/list-hooks.php`) | generiert; Stabilitätsstufe jedes Hooks in [conventions.md](../architecture/conventions.md) (`tests/Unit/Support/HookTiersTest.php`) |

## Vertragsversion

`REVIEW_CAPTAIN_CONTRACT_VERSION` (Hauptdatei `review-captain.php`, Anforderung RC-2 aus der Suite-Spezifikation, R-3.1) ist die SemVer-Version des öffentlichen Vertrags von Core v1, unabhängig von der Plugin-Version. Sie umfasst die Hooks der Stufe V aus [ADR-0007](../adr/0007-oeffentliche-hooks-v1.md) (u. a. `review_captain_review_created_v1`, `_status_changed_v1`, `_removed_v1` mit dem Payload `review_captain.review.v1`), den Container-Service `workflow` (`WorkflowService::CONTRACT`) und die öffentlichen Funktionen in `src/functions.php` (seit 1.4.0 `review_captain_get_reviews_by_author_v1()`).

- MAJOR steigt, wenn ein Hook der Stufe V, ein Payload-Feld oder eine öffentliche Methode entfällt oder sich unverträglich ändert; die Hauptversion von `WorkflowService::CONTRACT` ist immer dieselbe.
- MINOR steigt, wenn Hooks, Felder, Methoden oder optionale Argumente dazukommen.
- PATCH steigt bei Klarstellungen ohne Änderung des Verhaltens.

Stand: `1.4.0`.

| Version | Änderung |
|---|---|
| 1.0.0 | erster öffentlicher Vertrag (RC-2) |
| 1.1.0 | Payload `review_captain.review.v1` additiv um `rating_value`, `rating_scale_min`, `rating_scale_max` ergänzt (RC-4); `rating_value` ist `null`, wenn die Bewertung keine Sterne hat; außerdem `removal` (`tombstoned` = Status „entfernt“, Zeile bleibt; `deleted` = Zeile gelöscht) bei `review_captain_review_removed_v1`, sonst `null` |
| 1.2.0 | Antwort über den Einladungslink (P2-10, Entscheidung der Inhaberin 24.11.2026): Filter `review_captain_request_token_v1` (Pro löst ein signiertes Einladungs-Token in die Anfrage-Referenz auf), Aktion `review_captain_request_responded_v1` mit Payload `review_captain.request_response.v1`, Feld `rc_request` des Bewertungsformulars, `meta.request_uuid` an der Bewertung ([request-lifecycle.md](request-lifecycle.md), „Antwort über den Einladungslink“) |
| 1.3.0 | Filter `review_captain_country_presets_v1` (SET-RC-15, P6-9): Add-ons ergänzen die Länderprofile DE, AT, CH, EU, OTHER um Zeilen für eigene Einstellungen und geben geprüfte Werte über `reviewed` frei; Kernzeilen behalten ihr Rechtsgewicht ([country-profiles-draft.md](../settings/country-profiles-draft.md)) |
| 1.4.0 | Öffentliche Funktion `review_captain_get_reviews_by_author_v1( int\|string $user_id_or_email, array $args )` (Customer 360 von Support Captain Pro): Bewertungen einer Person mit ID, UUID, Art, Plattform, Status, Sternen mit Skala, Verifizierung, Objekt (Kontext mit Titel und Link), Datum und Admin-Link; ohne Text, Titel, Name, E-Mail und `meta`; höchstens 100 je Aufruf; Rechte prüft der Aufrufer ([author-reviews-v1.md](author-reviews-v1.md)). Schema v6 mit Index `author_user_id` ([ADR-0012](../adr/0012-index-author-user-id.md)) |

Neue Felder in einem Payload sind additiv und optional: Empfänger müssen unbekannte Schlüssel ignorieren (siehe [ADR-0007](../adr/0007-oeffentliche-hooks-v1.md), Ergänzung vom 23.11.2026).

**Verwendungsregel für `rating_value` (Prüfphase SET-RC-P3, 23.11.2026):** Empfänger dürfen die Höhe einer Bewertung nicht nutzen, um Vorteile (Gutschein, Punkte, Provision, Rabatt), weitere Einladungen oder die Sichtbarkeit einer Bewertung davon abhängig zu machen, wie gut sie ausfällt (kein Review-Gating, vgl. [`rc-014`](../m0/rc-014-datenschutz-kommunikation.md), [`invitation-rule.md`](invitation-rule.md) Regel 3). Zulässig sind Auswertungen und Anzeigen, die alle Bewertungen gleich behandeln. Ob und wie ein Vorteil für eine Bewertung überhaupt gewährt und gekennzeichnet werden darf, ist eine Rechtsfrage (Kennzeichen „gegen Vorteil erhalten“, SET-RC-12) und *wartet auf* Rechtsprüfung.

 Ein Test (`tests/Unit/Support/ContractVersionTest.php`) prüft Format und Übereinstimmung der Hauptversion mit `WorkflowService::CONTRACT`. Adapter (z. B. Workflow Captain Pro) melden sich nur bei Hauptversion 1 an.

## Lesereihenfolge für Implementierung

1. Core sofort: `widget-v1.md`, `review-schema-v1.md`, `testimonial-schema-v1.md` (nur Core-Teil), `error-codes.md`, `system-of-record.md`.
2. Core-Verträge (lizenzfrei, Implementierung der Laufzeit in Pro): `provider-v1.md`, `experience-event-v1.md`, `recipient-resolver-v1.md`, `workflow-provider-v1.md` (Service-Funktionen).
3. Pro: `request-lifecycle.md`, `invitation-rule.md`, `race-conditions.md`, `experience-ownership.md`.

## Ergänzungen gegenüber conventions.md (per ADR nachgetragen)

**Erledigt mit [ADR-0007](../adr/0007-oeffentliche-hooks-v1.md):** Die folgenden Namen stehen jetzt in [`conventions.md`](../architecture/conventions.md) – implementierte als Vertrag (Hook-Tabelle), nicht implementierte als „Reservierte Namen“. Abweichend umgesetzt: Provider-Namespace `ReviewCaptain\Providers\Contract\` (statt `ReviewCaptain\Contracts\Provider\*`), admin-post-Action `review_captain_submit` (statt `review_captain_submit_review`). Die Tabelle bleibt als Herkunftsnachweis erhalten.

Diese Namen wurden konsistent zum Präfix `review_captain_` ergänzt. Hook-Namen aus konzept.md mit `wp_`-Präfix wurden gemäß ADR-0002 ohne `wp_` übernommen.

| Art | Name | Definiert in |
|---|---|---|
| action | `review_captain_experience_event_v1` | experience-event-v1.md |
| action | `review_captain_request_status_changed_v1`, `review_captain_request_reminder_sent_v1`, `review_captain_request_responded_v1` (seit Vertrag 1.2.0 implementiert), `review_captain_recipient_opted_out_v1` | request-lifecycle.md, workflow-provider-v1.md |
| Funktion | `review_captain_submit_experience_event_v1()` | experience-event-v1.md |
| Funktion | `review_captain_plan_request_v1()`, `review_captain_cancel_request_v1()`, `review_captain_create_local_review_v1()`, `review_captain_delete_local_review_draft_v1()`, `review_captain_get_review_summary_v1()` | workflow-provider-v1.md |
| Klasse/API | `ReviewCaptain\Contracts\Provider\*`, `ReviewCaptain\Contracts\Connector\RecipientResolverInterface`, `ReviewCaptain\Api::register_request_service()`, `::workflow_descriptor_v1()` | provider-v1.md, recipient-resolver-v1.md, workflow-provider-v1.md |
| Payload-Schema | `review_captain.experience_event.v1`, `review_captain.request.v1`, `review_captain.recipient.v1`, `review_captain.workflow_provider.v1`, `review_captain.review_record.v1` | jeweilige Dokumente |
| Option | `review_captain_requests_cooldown_days`, `review_captain_data_version`, `review_captain_instance_marker` | invitation-rule.md, widget-v1.md, race-conditions.md |
| Pro-Tabellen (Vorschlag) | `review_captain_requests`, `review_captain_request_log`, `review_captain_request_sends`, `review_captain_recipient_guards`, `review_captain_inbound_events`, `review_captain_experiences`, `review_captain_sync_runs`, `review_captain_testimonial_media`, `review_captain_testimonial_rights`, `review_captain_inbound_nonces` (nur TEC-011) | jeweilige Dokumente |
| admin-post-Action / Nonce | `review_captain_submit_review` | widget-v1.md |
| `meta`-Allowlist für `reviews.meta` | Schlüsselliste | review-schema-v1.md |

Offen für das ADR: Pro-Tabellen nutzen dasselbe Präfix `{$wpdb->prefix}review_captain_` mit eigener Versionsoption (Vorschlag `review_captain_pro_db_version`).

## Offene Produktentscheidungen

| # | Frage | Vorschlag in den Specs | Dokument |
|---|---|---|---|
| P1 | Initialstatus synchronisierter externer Reviews (`pending` vs. `approved`) | Implementierung: `pending`, umstellbar über Filter `review_captain_sync_initial_status` (je Profil: offen) | review-schema-v1.md |
| P2 | Globale Frequenzgrenze (Cooldown) je Kontakt | 30 Tage, `0` = aus | invitation-rule.md |
| P3 | Klickerfassung (`clicked`) überhaupt anbieten? | Default aus, je Kampagne aktivierbar nach Datenschutzprüfung | request-lifecycle.md |
| P4 | Zulässige Versandgrundlagen (`send_permission.basis`) je Markt | Kampagne akzeptiert nur konfigurierte Grundlagen; Entscheidung RC-014 | experience-event-v1.md |
| P5 | Teil-Einlösungen von Wertgutscheinen: jedes Mal ein Erlebnis, nur erste, oder gar nicht? | entschieden laut Voucher-Sitzung (Inhaber, 16.11.2026): nur die erste bestätigte Einlösung je Gutschein; nach Widerruf darf die nächste zählen (Filter `vcap_review_first_redemption_only`) | experience-ownership.md |
| P6 | Pass: Empfängerstrategie (nur Teilnehmer / Teilnehmer, sonst Käufer / nur Käufer) als Default | Teilnehmer bevorzugt (konzept 7.9) | experience-ownership.md |
| P7 | Ablauf von Testimonial-Rechten: unbefristet zulässig? Default-Laufzeit? | `expires_at` nullable; Entscheidung RC-015 | testimonial-schema-v1.md |
| P8 | Speicherort für Rechtebelege/Medien unveröffentlichter Testimonials (nicht öffentlich) | geschützter Pfad, RC-109 | testimonial-schema-v1.md |
| P9 | Aufbewahrung von Tombstones und Suppression nach Privacy-Löschung | Tombstone 30 Tage; Suppression bleibt (Rechtsprüfung) | review-schema-v1.md, invitation-rule.md |
| P10 | Deprecation-Frist öffentlicher Verträge | 12 Monate **und** 2 Minor-Releases | provider-v1.md, workflow-provider-v1.md |
| P11 | Mindeststichprobe für Aggregate an Suite-Plugins | 5 (min. 3) | workflow-provider-v1.md |
| P12 | Restore-Erkennung: wartende Anfragen nach Restore automatisch freigeben oder immer manuell? | manuell | race-conditions.md |
| P13 | E-Mail im lokalen Formular Pflicht oder optional | Implementierung: immer Pflicht (keine Einstellung in v1) | widget-v1.md |
| P14 | Default `kind` im Shortcode (`review` vs. `all`) | entschieden durch Implementierung: `all` | widget-v1.md |
| P15 | Kontext „aktueller Beitrag“ im Shortcode (`context_id="current"`) | entschieden durch Implementierung: in v1 enthalten | widget-v1.md |
| P16 | Anzeige nativer WooCommerce-Produktreviews im Review-Captain-Widget (lesend) – in Widget v1 nicht enthalten; Verhältnis zur Woo-Migration RC-046 | offen | system-of-record.md |
| P17 | Konservativer Default-Cache-TTL für externe Snapshots bis Bestätigung je Anbieter | 24 h | review-schema-v1.md |
