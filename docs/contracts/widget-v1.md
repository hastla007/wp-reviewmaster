# Widget- und Shortcode-Vertrag v1

| | |
|---|---|
| Status | **verbindlich**, an den implementierten Stand angeglichen (`src/Widgets/WidgetDefinition.php`, `src/Widgets/WidgetRegistry.php`, `src/Frontend/*`, `blocks/*/block.json`), Stand 2026-11-16. Wo dieses Dokument und der Code abweichen, gilt der Code. Attributlisten nur per ADR ändern |
| Shortcodes | `[review_captain v="1" …]`, `[review_captain_form v="1" …]`, `[review_captain_cta v="1" profile="…"]` |
| Blöcke | `review-captain/reviews`, `review-captain/form` (dynamisch, serverseitig gerendert) |
| Registry | `review_captain_widgets_v1` (zusätzliche Widget-Typen, RC-118) |
| Bezug | TODO RC-049–RC-055, RC-039, RC-117, RC-118, SEO-015; konzept.md 8.6, 9; conventions.md „Öffentliche Ausgabe“ |

Alle drei Shortcodes und beide Blöcke werden auf **eine** normalisierte Struktur `ReviewCaptain\Widgets\WidgetDefinition` abgebildet (`WidgetDefinition::from_atts()` für Shortcodes, `WidgetDefinition::from_block_attributes()` bzw. `block_to_atts()` für Blöcke) und von `WidgetRegistry::render()` an den Renderer des Widget-Typs übergeben.

## 1. Review-Widget `[review_captain]`

### Attribute (vollständig für v1)

```
[review_captain v="1" type="reviews" layout="grid|list" columns="3" platform="" kind="all|review|testimonial" min_rating="" limit="6" context_type="" context_id="" show_source="1" show_date="" show_author="" show_summary="1" paginate="0" profile="" new_tab="0" heading_level="3"]
```

Defaults exakt nach `WidgetDefinition`. Ungültige Werte fallen auf den Default zurück und werden in `WidgetDefinition::$notices` (nur für Admins/Debug) vermerkt.

| Attribut | Typ / Werte | Default | Leer `""` bedeutet | Validierung, Verhalten bei ungültigem Wert |
|---|---|---|---|---|
| `v` | Vertragsversion, Format `^\d+(\.\d+)*$` | `1` | `1` | Major ≠ `1` oder ungültiges Format → `compatible = false`: keine Ausgabe außer einem HTML-Kommentar „Widget-Vertragsversion … wird nicht unterstützt“ |
| `type` | Widget-Typ (`sanitize_key`): `reviews` \| `form` \| `cta` (Core) oder ein über `review_captain_widgets_v1` registrierter Typ | `reviews` (beim Shortcode `[review_captain]`) | Default | unbekannter Typ → nur HTML-Kommentar „unbekannter Widget-Typ“. `[review_captain_form]`/`[review_captain_cta]` und die Blöcke setzen den Typ fest |
| `layout` | `grid` \| `list` | `grid` | Default | unbekannt → `grid` |
| `columns` | Ganzzahl 1–4 | `3` | Default | außerhalb/nicht numerisch → `3`; wird als CSS-Variable `--rc-columns` ausgegeben |
| `platform` | **kommagetrennte Liste** aus `local`, `google`, `trustpilot`, `trusted_shops`, `app_store`, `google_play`, `other` (Groß-/Kleinschreibung egal, Leerzeichen erlaubt) | `""` | alle Plattformen | unbekannte Einträge werden verworfen, Duplikate entfernt. Bleibt **kein** gültiger Eintrag übrig, entfällt der Filter (= alle Plattformen) |
| `kind` | `review` \| `testimonial` \| `all` | `all` | Default | unbekannt → `all` |
| `min_rating` | Zahl 1–5 (Dezimalpunkt oder -komma) | `""` | kein Filter | Vergleich auf normalisierter Skala (`(min_rating − 1) / 4` gegen `(rating_value − scale_min) / (scale_max − scale_min)`), `>=`. Ungültig/außerhalb → ignoriert. Mit `display.allow_min_rating = false` (Filter `review_captain_allow_min_rating`) immer ignoriert. Ein Filter > 1 (wie `platform`) zeigt den Hinweis `rc-filter-notice` (SET-RC-03); die Zusammenfassung rechnet nie über die Sternauswahl |
| `limit` | Ganzzahl 1–50 (`WidgetDefinition::MAX_LIMIT`) | `6` (`DEFAULT_LIMIT`) | Default | außerhalb/nicht numerisch → `6` (kein Clamp); bei `paginate="1"` = Einträge pro Seite |
| `context_type` | `post` \| `product` \| `event` \| `voucher` \| `app` \| `form` \| `course` \| `organization` (`WidgetDefinition::CONTEXT_TYPES`) | `""` | kein Kontextfilter | unbekannt → ignoriert |
| `context_id` | String ≤ 64, `[A-Za-z0-9_.:-]`, oder `current` (= ID des aktuellen Beitrags) | `""` | kein Filter auf ID | nur wirksam mit gültigem `context_type`, sonst ignoriert. Mit `context_type`, aber ohne `context_id` → alle Datensätze dieses Typs |
| `show_source` | `1`/`true`/`yes`/`on` \| `0`/`false`/`no`/`off` | `1` | Default | gilt nur für lokale Datensätze. **Externe Reviews zeigen Quelle immer** (Attribution nicht abschaltbar, SET-014) |
| `show_date` | wie `show_source` | leer = Einstellung `display.show_date` (Default `true`) | Einstellung | ungültig → Einstellung |
| `show_author` | wie `show_source` | leer = Einstellung `display.show_author` (Default `true`) | Einstellung | ungültig → Einstellung |
| `show_summary` | wie `show_source` | `1` | Default | Zusammenfassung je Plattform über der Liste; nicht bei `kind="testimonial"` und nicht ohne Treffer |
| `paginate` | wie `show_source` | `0` | Default | `1` → Links „Vorherige/Nächste Seite“ über den Query-Parameter `rc_page` (2–1000); `rc_page`-Seiten sind `noindex` ([indexing-rules.md](../seo/indexing-rules.md)) |
| `profile` | **eine** positive Ganzzahl (`profiles.id`) | `""` | alle Profile | nicht numerisch/≤ 0 → ignoriert. UND-Verknüpfung mit `platform` |
| `new_tab` | wie `show_source` | `0` | Default | nur für den CTA-Typ ausgewertet (`target="_blank"` + Hinweis „öffnet in neuem Tab“) |

Attributnamen werden kleingeschrieben, Werte getrimmt. Unbekannte Attribute bleiben (als String) in `WidgetDefinition::$raw` für Pro-Widget-Typen erhalten und werden vom Core ignoriert.

Ergänzung (Stand 2026-11-16, QA F-07): `heading_level` – Ganzzahl 2–6, Standard `3`; Überschriftenebene der Kartentitel (`<h3 class="rc-card__title">`), damit die Gliederung unter der Seitenüberschrift stimmt. Ungültige Werte → Standard + Hinweis. Block-Attribut `headingLevel` (integer, Standard 3).

### Normalisierte Struktur (`WidgetDefinition::to_array()`)

```json
{
  "type": "reviews",
  "v": "1",
  "layout": "grid",
  "columns": 3,
  "platforms": ["local", "google"],
  "kind": "all",
  "min_rating": 4.0,
  "limit": 6,
  "context_type": "product",
  "context_id": "123",
  "show_source": true,
  "show_date": null,
  "show_author": null,
  "show_summary": true,
  "paginate": false,
  "profile_id": null,
  "new_tab": false
}
```

`show_date`/`show_author` sind dreiwertig (`null` = Einstellung verwenden).

### Datenauswahl (`WidgetDefinition::query_args()`, `Renderer::select_reviews()`)

1. Nur `status = approved` und `removed_at IS NULL` (zusätzlich nach der Abfrage erneut geprüft).
2. Filter: `kind` (`all` = beide), `platform` (Liste), `profile_id`, `context_type`/`context_id`, `min_rating`.
3. Sortierung fest: `COALESCE(published_at, created_at) DESC, id DESC`.
4. `LIMIT limit`, bei `paginate` mit `OFFSET (rc_page − 1) × limit`.
5. Kein Frontend-API-Aufruf; keine externen Ressourcen.

### Ausgabe (SSR, ohne JavaScript)

Templates (Theme-Override unter `{theme}/review-captain/…`, siehe `Frontend\TemplateLoader`): `templates/reviews-grid.php` (Container für `grid` und `list`), `templates/review-card.php` (eine Karte), `templates/review-form.php`, `templates/cta.php`. Template-Variable ist jeweils `$rc` (vorbereitete, escapte Daten). Struktur (gekürzt):

```html
<div id="rc-widget-1" class="rc-widget rc-widget--grid rc-widget--reduced-motion" style="--rc-columns: 3">
  <p class="rc-filter-notice">Es werden nur Bewertungen ab 4 Sternen angezeigt.</p>  <!-- nur mit min_rating > 1 oder platform -->
  <ul class="rc-summary" aria-label="Zusammenfassung je Plattform">
    <li class="rc-summary__item rc-source--google">…</li>
  </ul>
  <div class="rc-widget__items">
    <article class="rc-card rc-card--review rc-card--external" data-rc-review="…uuid…">
      <header class="rc-card__header">
        <div class="rc-rating" role="img" aria-label="4 von 5 Sternen">
          <span class="rc-stars" aria-hidden="true"><svg class="rc-star rc-star--full">…</svg>…</span>
          <span class="rc-rating__value" aria-hidden="true">4 / 5</span>
        </div>
        <h3 class="rc-card__title">Schnelle Lieferung</h3>
      </header>
      <div class="rc-card__body"><p>Alles wie beschrieben, gerne wieder.</p></div>
      <footer class="rc-card__footer rc-card__meta">
        <span class="rc-author">M. K.</span>
        <time class="rc-date" datetime="2026-11-10T09:12:00+00:00">10. November 2026</time>
        <span class="rc-source rc-source--google">Google</span>
        <a class="rc-source__link" href="https://…" rel="nofollow noopener noreferrer ugc">…</a>
      </footer>
    </article>
  </div>
  <nav class="rc-pagination" aria-label="Weitere Bewertungen">…</nav>
</div>
```

Leerzustand: `<p class="rc-empty">` mit dem Text aus `display.empty_text` (Fallback „Es sind noch keine Bewertungen vorhanden.“). Die vollständige Klassenliste steht in [design-system.md](../ux/design-system.md).

| Regel | Umsetzung |
|---|---|
| Escaping | Text mit `esc_html`, Body über `wp_kses` mit Allowlist, URLs `esc_url`, Attribute `esc_attr`; nie rohes HTML aus Reviews |
| Sterne | `aria-label` mit Originalskala; Sterne nicht nur über Farbe; abschaltbar über `display.show_stars` |
| Quelle extern | Plattformlabel + Link `source_url` mit Link-Attributen aus `Security\EmbedPolicy` |
| Testimonial | Badge „Erfahrungsbericht“, nie Plattformlogo |
| Datum | `published_at` (Fallback `created_at`), Format nach `display.date_style` (`absolute` \| `relative`) |
| CSS | `assets/css/frontend.css` nur, wenn `display.load_css = true` |
| Schema-Markup | nicht im Widget-Template; SEO-Modul entscheidet separat (nur `platform=local`, `kind=review`, `approved`, sichtbar; abschaltbar über `display.schema_enabled`) |

### Block `review-captain/reviews`

`block.json`-Attribute; `render_callback` = derselbe Renderer. Block-Attribute sind camelCase und werden über `WidgetDefinition::block_to_atts()` auf die Shortcode-Attribute abgebildet (Boolesche Werte → `1`/`0`, Arrays → Kommaliste; `minRating`/`profile` mit Wert `0` gelten als „nicht gesetzt“).

| Block-Attribut | Typ, Default (`block.json`) | ↔ Shortcode |
|---|---|---|
| `v` | string, `"1"` | `v` |
| `layout` | string (`grid`\|`list`), `grid` | `layout` |
| `columns` | number, `3` | `columns` |
| `platform` | string (kommagetrennt), `""` | `platform` |
| `kind` | string (`all`\|`review`\|`testimonial`), `all` | `kind` |
| `minRating` | number, `0` (= kein Filter) | `min_rating` |
| `limit` | number, `6` | `limit` |
| `contextType` | string, `""` | `context_type` |
| `contextId` | string, `""` | `context_id` |
| `profile` | number, `0` (= kein Filter) | `profile` |
| `showSource` | boolean, `true` | `show_source` |
| `showDate` | boolean, ohne Default (= Einstellung) | `show_date` |
| `showAuthor` | boolean, ohne Default (= Einstellung) | `show_author` |
| `showSummary` | boolean, `true` | `show_summary` |
| `paginate` | boolean, `false` | `paginate` |

`WidgetDefinition::BLOCK_MAP` kennt zusätzlich `type` und `newTab` (↔ `type`, `new_tab`); diese sind in `blocks/reviews/block.json` nicht deklariert und werden vom Block-Renderer überschrieben (`type`) bzw. nur von Pro-Blöcken genutzt.

### Beispiele

```
[review_captain v="1"]
[review_captain v="1" layout="list" platform="local" limit="5"]
[review_captain v="1" kind="testimonial" context_type="event" context_id="OCC-55" show_date="0"]
[review_captain v="1" platform="google,trustpilot" min_rating="4" limit="12" columns="4" show_summary="0"]
[review_captain v="1" kind="review" context_type="product" context_id="current" profile="3" paginate="1"]
```

### Bewertungs-CTA `[review_captain_cta]`

```
[review_captain_cta v="1" profile="3" new_tab="1"]
```

Zeigt einen Button „Bewerte uns auf {Plattform}“ mit dem Link des Profils (`profile` = `profiles.id`, Pflicht). Fehlt das Profil, hat es die Plattform `local` oder keine gültige https-Adresse, sehen Nutzer mit `review_captain_moderate` einen Hinweis, alle anderen nur einen HTML-Kommentar. Link-Attribute `rel="nofollow noopener noreferrer"` (Betreiberinhalt, kein `ugc`); `new_tab="1"` ergänzt `target="_blank"` und einen Screenreader-Hinweis.

## 2. Formular `[review_captain_form]`

### Attribute (vollständig)

```
[review_captain_form v="1" context_type="" context_id="" context_ids=""]
```

| Attribut | Werte | Default | Validierung |
|---|---|---|---|
| `v` | `1` | `1` | wie oben |
| `context_type` | wie beim Review-Widget (`WidgetDefinition::CONTEXT_TYPES`) | `""` (kein Kontext) | unbekannt → kein Kontext |
| `context_id` | String ≤ 64, `[A-Za-z0-9_.:-]` | `""` | nur mit `context_type`; bei `post`/`product`: muss existierender, veröffentlichter Beitrag des passenden Typs sein (`product` nur wenn WooCommerce aktiv), sonst kein Kontext. Andere Typen: nur Formatprüfung (keine fremden Tabellen) |
| `context_ids` | kommagetrennte Liste, je `[A-Za-z0-9_.:-]{1,64}` | `""` | nur mit `context_type` und `submissions.multi_product_enabled` (Schema v2, standardmäßig aus): Mehrproduktformular mit Sternen und Text je Kontext (`rc_items`, siehe Felder); ungültige Einträge und Doppelte werden verworfen |

Block `review-captain/form` mit Attributen `v` (Default `"1"`), `contextType`, `contextId` (Default jeweils `""`).

Die Feldnamen, die Aktion und die Nonce unten sind die des Codes (`src/Frontend/FormHandler.php`, `src/Frontend/Renderer.php`, `templates/review-form.php`) und für eigene Formularvorlagen verbindlich (R7-05, Abgleich 07.12.2026; `tests/Unit/Frontend/FormContractTest.php` hält Tabelle und Code gleich). Ein früherer Entwurf mit `rc_author_name`, `rc_author_email`, `rc_consent_publish`, `rc_ctx` und der Aktion `review_captain_submit_review` wurde nie ausgeliefert.

### Eigene Vorlage

Theme-Vorlage `review-captain/review-form.php` im (Child-)Theme oder Filter `review_captain_template` (`$file`, `$name`). Die Vorlage erhält die Daten in `$rc` (u. a. `hidden`, `nonce_action`, `nonce_name`, `honeypot_name`, `values`, `errors`, `items`, `photos`, `pow`) und muss alle Felder aus `$rc['hidden']` sowie Nonce, Honeypot und `$rc['pow']` unverändert ausgeben; nur dann nimmt `FormHandler` die Einreichung an.

`limit` (1–50, Standard 10) gilt je Seite; ältere Fragen erreicht der Link „More questions“ (Query-Parameter `rc_qa_page`, unabhängig von `rc_page`). Nach einem Validierungsfehler bleiben Frage und Name per Entwurf (`rc_question_draft`, 10 Minuten, ohne E-Mail) erhalten; die betroffenen Felder tragen `aria-invalid`/`aria-describedby` und eine eigene Meldung (R7-18).

### Felder

| Feld (`name`) | Typ | Pflicht | Regel |
|---|---|---|---|
| `action` | hidden | ja | `review_captain_submit` (`FormHandler::ACTION`) |
| `_rc_nonce` | hidden | ja | `wp_nonce_field( 'review_captain_submit', '_rc_nonce', false )` (`FormHandler::NONCE_ACTION`, `NONCE_FIELD`); ungültig → `nonce` |
| `rc_form` | hidden | – | Nummer der Formularinstanz auf der Seite (Ziffern, sonst `1`); bestimmt Anker und Fehlerzuordnung |
| `rc_ts` | hidden | ja | signierter Zeitstempel `<unix>:<wp_hash('rc_ts\|<unix>','nonce')>`; frühestens nach `submissions.min_seconds` (Default 3 s, Filter `review_captain_form_min_seconds`, 0–120) → sonst `too_fast`; älter als 24 h oder Signatur falsch → `expired` |
| `rc_context_type` | hidden | – | Kontexttyp aus dem Shortcode (`""` = kein Kontext) |
| `rc_context_id` | hidden | – | Kontext-ID (`""` im Mehrproduktformular) |
| `rc_context_sig` | hidden | ja | Signatur über Typ und ID (`FormHandler::sign_context()`); Manipulation → `context` |
| `rc_return` | hidden | – | Rücksprungadresse (aktuelle Seite); nur Adressen derselben Site (`wp_validate_redirect`), sonst Startseite |
| `rc_rating` | Radio 1–5 in `<fieldset>` mit `<legend>` | ja (Einzelformular) | **keine Vorauswahl**; sonst `rating` |
| `rc_title` | Text ≤ 150 | nein | nur bei `submissions.allow_title`; länger → `title_long` |
| `rc_body` | Textarea | ja (Einzelformular) | Länge `submissions.min_text_length` … `max_text_length` (Default 20 … 5000) → `body_short`/`body_long` |
| `rc_name` | Text ≤ 100 | ja | öffentlicher Anzeigename; leer oder länger → `name` |
| `rc_email` | E-Mail ≤ 191 | ja | nie öffentlich, nie vorbelegt; ungültig → `email`, Domain in `submissions.block_email_domains` → `email_blocked` |
| `rc_consent` | Checkbox (`value="1"`) | bei `submissions.require_consent` (Default ja) | nicht vorausgewählt; Text aus `submissions.consent_text` mit Link zur Datenschutzerklärung; fehlt → `consent` |
| `rc_website` | Honeypot (Text, per CSS ausgeblendet, `tabindex="-1"`, `autocomplete="off"`) | – | nur bei `submissions.honeypot` (Default an); gefüllt → Antwort wie Erfolg, nichts gespeichert |
| `_rc_pow` | hidden | bei `submissions.captcha_provider = pow` | Proof-of-Work-Lösung (`PowCaptcha::FIELD`, SET-RC-11); fehlt/falsch → neutrale Meldung, nichts gespeichert |
| `rc_photo` | Datei (`enctype="multipart/form-data"`, JPG/PNG/WebP) | nein | nur bei `submissions.photos_enabled` und nur im Einzelformular; Größe `submissions.photo_max_kb`; Fehler `photo_upload`, `photo_size`, `photo_type`, `photo_invalid`, `photo_unsupported` |
| `rc_context_ids` | hidden | – | Mehrproduktformular (Schema v2, `submissions.multi_product_enabled`): kommagetrennte, signierte Liste (≤ 20, Filter `review_captain_form_max_items` bis 50; je `[A-Za-z0-9_.:-]{1,64}`) |
| `rc_context_ids_sig` | hidden | mit `rc_context_ids` | Signatur der Liste (`FormHandler::sign_context_list()`); Manipulation → `context` |
| `rc_items[<id>][rating]` | Radio 1–5 je Kontext | – | statt `rc_rating`; nicht bewertete Positionen werden übersprungen; Fehler `item_rating`, keine Position → `items_empty` |
| `rc_items[<id>][body]` | Textarea je Kontext | – | statt `rc_body`; Länge wie `rc_body` → `item_body_short`/`item_body_long` |
| `rc_invite` | hidden | – | Einladungs-Token (`PurchaseGate::INVITE_FIELD`, `[A-Za-z0-9_.:-]{1,191}`) aus der Seitenadresse, nur bei `submissions.require_purchase`; geprüft von einer vertrauenswürdigen Quelle (Filter `review_captain_purchase_proof`; Review Captain Pro als Quelle ist geplant, noch nicht verfügbar) |
| `rc_request` | hidden | – | Token des Einladungslinks (`RequestResponse::FIELD`, `[A-Za-z0-9._~-]{1,200}`, seit Vertrag 1.2.0); der Core prüft nur die Form, Pro die Signatur ([request-lifecycle.md](request-lifecycle.md)) |

### Verarbeitung

- Ziel: `admin-post.php` (`admin_post_review_captain_submit` und `admin_post_nopriv_review_captain_submit`). Kein REST-Schreibendpunkt.
- Prüfreihenfolge (`FormHandler::process()`): Einreichungen aus (`disabled`) → Nonce (`nonce`) → Honeypot (Antwort wie Erfolg, nichts gespeichert) → Zeitstempel (`too_fast`/`expired`) → Kontext-Signatur (`context`) → Rate-Limit `submissions.rate_limit_per_hour` (Default 5) je IP-Hash (IPv6: /64-Präfix; Transient, IP wird nicht gespeichert; Fehlversuche bis zum Dreifachen; `rate_limited`) → Proof-of-Work und Filter `review_captain_spam_checks_v1` (neutrale Meldung) → signierte Kontextliste (`context`) → Kaufnachweis bei `submissions.require_purchase` (`purchase_login`/`purchase_required`/`purchase_too_old`) → Feldvalidierung → Foto.
- Gespeichert: `kind=review`, `origin=local_submission`, `platform=local`, `status` nach `general.new_review_status` (Default `pending`; Moderationsregeln halten nur zurück), `verification=unverified` (bzw. die Stufe einer vertrauenswürdigen Quelle), `consent_publish`/`consent_at`, `language` aus `determine_locale()`, `author_user_id` wenn eingeloggt, Kontext aus `rc_context_type`/`rc_context_id`. Im Mehrproduktformular entsteht je bewertetem Kontext ein Review; doppelte Bewertung derselben Person (E-Mail, Groß-/Kleinschreibung egal) für denselben Kontext → `duplicate` (UNIQUE `submission_key`).
- Nach Commit: `review_captain_review_created_v1`; über einen Einladungslink zusätzlich `review_captain_request_responded_v1`.
- Antwort: Redirect (303) auf `rc_return` mit `rc_submitted=1` (wartet auf Freigabe) bzw. `2` (veröffentlicht) und `rc_form=<n>`, Anker `#rc-form-<n>`; bei Fehlern `rc_error=<code>[,<code>…]`, `rc_form=<n>`, Anker `#rc-form-<n>-errors` und optional `rc_draft=<token>`: Entwurf mit Bewertung, Titel, Text und Name (ohne E-Mail) als Transient für 10 Minuten, mit dem das Formular nach dem Fehler vorbelegt wird. Keine Eingabewerte oder PII in der URL. Die Fehlerbox hat `role="alert" tabindex="-1" autofocus` (QA F-06).
- Seiten-Caching: Für nicht eingeloggte Besucher ist die Nonce identisch und ≤ 24 h gültig, ebenso der Zeitstempel; Seiten mit Formular sollten nicht länger als 12 h gecacht werden (Hinweis in Doku/Diagnose).

### Ausgabe (Auszug)

```html
<div id="rc-form-1" class="rc-form">
  <form class="rc-form__form" method="post" action="https://example.test/wp-admin/admin-post.php" novalidate>
    <input type="hidden" id="_rc_nonce" name="_rc_nonce" value="…" />
    <input type="hidden" name="action" value="review_captain_submit" />
    <input type="hidden" name="rc_form" value="1" />
    <input type="hidden" name="rc_ts" value="1765100000:…" />
    <input type="hidden" name="rc_context_type" value="product" />
    <input type="hidden" name="rc_context_id" value="123" />
    <input type="hidden" name="rc_context_sig" value="…" />
    <input type="hidden" name="rc_return" value="https://example.test/produkt/" />
    <fieldset class="rc-form__field rc-form__field--rating">
      <legend>Deine Bewertung <span class="rc-form__required">(Pflichtfeld)</span></legend>
      <label class="rc-form__radio"><input type="radio" name="rc_rating" value="5" required /> 5 Sterne</label>
      …
    </fieldset>
    …
    <input type="text" id="rc-form-1-name" name="rc_name" required maxlength="100" autocomplete="name" value="" />
    <input type="email" id="rc-form-1-email" name="rc_email" required maxlength="191" autocomplete="email" value="" />
    <p class="rc-form__hp" aria-hidden="true"><label for="rc-form-1-hp">…</label><input type="text" id="rc-form-1-hp" name="rc_website" value="" tabindex="-1" autocomplete="off" /></p>
    <label><input type="checkbox" name="rc_consent" value="1" required /> …</label>
    <button type="submit" class="rc-form__submit">Bewertung senden</button>
  </form>
</div>
```

Template: `templates/review-form.php` (Formular, Erfolgs- und Fehlermeldungen).

### Produkt-Q&A `[review_captain_qa]` (Schema v2, `submissions.qa_enabled`)

`[review_captain_qa v="1" context_type="product" context_id="123|current" limit="10"]` – listet freigegebene Fragen mit Antwort des Anbieters und ein Frageformular (admin-post `review_captain_question`, Nonce-Feld `_rc_q_nonce`, Honeypot, signierter Zeitstempel und Kontext, Rate-Limit `submissions.rate_limit_per_hour`). Felder `rc_question` (10–1000), `rc_name` (öffentlich), `rc_email` (optional, nie öffentlich), `rc_consent`. Fragen sind keine Reviews: kein Rating, keine Zählung in Übersichten, **kein Schema-Markup**, keine Review-Events. Template `templates/questions.php`.


## 3. Registry `review_captain_widgets_v1`

Pro und andere Add-ons registrieren zusätzliche **Widget-Typen** (Karussell, Badge, Trustbar …) über `do_action( 'review_captain_widgets_v1', WidgetRegistry $registry )` (einmal pro Request, `WidgetRegistry::boot()` auf `init`):

```php
add_action( 'review_captain_widgets_v1', function ( \ReviewCaptain\Widgets\WidgetRegistry $registry ): void {
    $registry->register( 'carousel', fn( \ReviewCaptain\Widgets\WidgetDefinition $d ): string => '…', array( 'label' => 'Karussell' ) );
} );
```

- `register( string $type, callable $render, array $args = array() ): bool` – Typ `^[a-z0-9_-]{1,40}$`; `false`, wenn ungültig, bereits vergeben oder ein Core-Typ (`WidgetRegistry::CORE_TYPES` = `reviews`, `form`, `cta`; Core-Typen sind nicht ersetzbar).
- Aufruf über `[review_captain v="1" type="carousel" …]`; der Renderer erhält die normalisierte `WidgetDefinition` (Pro-spezifische Attribute in `$d->raw`) und muss escaptes HTML liefern.
- Weitere API: `has( string $type ): bool`, `types(): array<string, string>` (Typ → Label), `render( WidgetDefinition $d ): string`.
- Ist ein Typ nicht registriert (z. B. Pro inaktiv), wird nur ein HTML-Kommentar ausgegeben. Ausblick (nicht in v1): Rückfall unbekannter Pro-Typen auf `grid` (RC-061).
- `layout` bleibt in v1 auf `grid`/`list` beschränkt; Registrierungen erweitern die Typen, nicht die Layoutwerte.

## Abnahme

- [ ] Shortcode-Attribute exakt wie oben (Defaults aus `WidgetDefinition`); Unit-Test je Attribut für Default, gültige Werte, ungültige Werte (Fallback laut Tabelle).
- [ ] Block und Shortcode erzeugen für äquivalente Attribute identisches HTML (Snapshot-Test).
- [ ] Ausgabe ohne JavaScript vollständig lesbar; alle Nutzerinhalte escaped (XSS-Testfälle mit `<script>`, Attribut-Injection).
- [ ] Externe Reviews zeigen Quelle auch bei `show_source="0"`.
- [ ] Unbekanntes `v` erzeugt keine öffentliche Ausgabe (nur HTML-Kommentar).
- [ ] Block-Attribute (camelCase) und Shortcode-Attribute (snake_case) ergeben dieselbe `WidgetDefinition::to_array()`.
- [ ] Formular: Nonce, Honeypot, Mindestzeit, Rate-Limit, Kontext-Signatur und Feldvalidierung je mit Negativtest; gespeicherter Datensatz ist `pending`, `unverified`, `local_submission`.
- [ ] Keine Rating-Vorauswahl, Consent-Checkbox nicht vorausgewählt.
