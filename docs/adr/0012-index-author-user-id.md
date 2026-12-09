# ADR-0012: Index `author_user_id` für die Bewertungen einer Person

- **Status:** Angenommen
- **Datum:** 2026-12-09
- **Autor:in / Entscheider:** Claude (Vorschlag) / Core-Maintainer
- **Betrifft:** Vertrag 1.4.0 (`review_captain_get_reviews_by_author_v1`), Datenschutz-Export und -Löschung; [database.md](../architecture/database.md)
- **Ersetzt:** –

## Kontext

Die neue Lesefunktion und `PersonalData::find()` suchen mit `author_email = %s OR author_user_id = %d`. `author_email` hat einen Index, `author_user_id` nicht. Ohne Index liest die Datenbank für jede Kontosuche die ganze Tabelle.

## Entscheidung

Schema v6: `KEY author_user_id (author_user_id)` auf `reviews`. dbDelta legt den Index additiv an; Migrationsschritt 6 hat keinen Datenteil. Mit beiden Indizes kann MySQL/MariaDB die ODER-Bedingung als Index-Merge lesen.

## Konsequenzen

- Positiv: Kontosuche und Datenschutz-Export ohne Full Scan.
- Negativ: ein Index mehr bei jedem Schreibvorgang (eine Ganzzahlspalte, gering).
- Rollback auf v5 bleibt lesbar (der Index wird ignoriert).

## Abnahme

- [x] Test `tests/Unit/Repository/AuthorReviewsTest.php::test_schema_v6_indexes_author_user_id`.
