# Bewertungen einer Person lesen (`review_captain_get_reviews_by_author_v1`)

Status: **verbindlich**, implementiert seit Vertrag 1.4.0 (`src/functions.php`, `src/Repository/AuthorReviews.php`). Anlass: Customer-360-Seitenleiste von Support Captain Pro (`captain-pro`, `docs/SUPPORT-PRO.md`, „Braucht von anderen Plugins“).

## Signatur

```php
review_captain_get_reviews_by_author_v1( int|string $user_id_or_email, array $args = array() ): array
```

- `$user_id_or_email`: WordPress-Benutzer-ID (> 0) oder E-Mail-Adresse. Beide Seiten finden sich gegenseitig, wie beim Datenschutz-Export (`PersonalData::find()`): Eine Konto-ID findet auch Bewertungen mit der E-Mail-Adresse des Kontos; eine E-Mail-Adresse findet auch Bewertungen des Kontos mit dieser Adresse. Groß- und Kleinschreibung der Adresse zählt nicht.
- `$args`:
  - `limit`: 1…100, Standard 20. Werte außerhalb werden begrenzt (Clamp), kein Fehler.
  - `status`: Status oder Liste (`pending`, `approved`, `rejected`, `archived`, `flagged`, `removed`). Unbekannte Werte werden ignoriert. Standard: alle.
  - `kind`: `review` oder `testimonial`. Standard: beide.
- Ungültige Person (ID ≤ 0, keine gültige Adresse): leere Liste.

## Rückgabe

```json
{
  "schema": "review_captain.author_reviews.v1",
  "total": 3,
  "truncated": false,
  "items": [
    {
      "id": 981, "uuid": "…", "kind": "review", "platform": "local", "status": "approved",
      "rating_value": 4.0, "rating_scale_min": 1.0, "rating_scale_max": 5.0,
      "verification": "purchase_verified",
      "context_type": "product", "context_id": "42", "context_title": "Produkt", "context_url": "https://…",
      "created_at": "2026-12-01 10:00:00", "published_at": "2026-12-01 12:00:00",
      "admin_url": "https://…/wp-admin/admin.php?page=review-captain-reviews&action=edit&id=981"
    }
  ]
}
```

- Reihenfolge: neueste zuerst (`created_at`, dann `id`). `total` zählt alle Treffer, `truncated` sagt, ob die Liste gekürzt ist.
- `rating_value` ist `null`, wenn die Bewertung keine Sterne hat; Sterne immer mit Skala der Plattform (kein plattformübergreifender Wert, RC-114).
- `context_title` und `context_url` nur für Kontexte, deren ID ein WordPress-Beitrag ist (`post`, `product`, `course`, `event`); `context_url` nur für veröffentlichte Beiträge. Sonst leer.
- Zeiten UTC (`Y-m-d H:i:s`).

## Datenschutz und Rechte

- **Nicht enthalten:** Text, Titel, Name, E-Mail-Adresse, IP, Händlerantwort und alle `meta`-Daten. Nur so viel, wie eine Support-Ansicht braucht.
- **Rechte prüft der Aufrufer.** Die Funktion prüft keine Capability. Wer die Liste anzeigt, prüft vorher ein passendes Recht, z. B. `review_captain_moderate` (Support Captain Pro tut das).
- Keine Verwendung der Sternzahl für Vorteile oder Einladungen (siehe Verwendungsregel für `rating_value` in [README.md](README.md#vertragsversion)).

## Leistung

Zwei Abfragen (Anzahl und Seite) über die Indizes `author_email` und `author_user_id` (Schema v6, [ADR-0012](../adr/0012-index-author-user-id.md)). Der Aufwand hängt nur von der Zahl der Bewertungen der Person ab.

## Tests

`tests/Unit/Repository/AuthorReviewsTest.php`: Suche per Adresse und Konto (gegenseitig), Reihenfolge, keine personenbezogenen Daten, Filter, Clamp, ungültige Eingaben, Schema v6.
