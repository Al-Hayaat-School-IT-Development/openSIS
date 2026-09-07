-- 001-alhayaat-field-alignment.sql
--
-- Aligns the openSIS lookup tables and student fields with what the Al-Hayaat
-- website's registration form actually collects, so api/StudentIngest.php can
-- land every field somewhere openSIS displays it.
--
-- Three parts:
--   1. ethnicity  — replace the US-style seed with the school's StatsCan-style
--                   list (the registration form's ETHNICITY_OPTIONS).
--   2. language   — same, for the home-language list (LANGUAGE_OPTIONS).
--   3. custom_fields — add Previous School / How They Heard / Additional Notes
--                   to the General Info tab. openSIS models a custom field as a
--                   `custom_fields` row PLUS a `students.CUSTOM_<id>` column
--                   (see modules/students/StudentFields.php), so both are done
--                   here exactly as that module would.
--
-- Safe to re-run: every statement is guarded or idempotent.
--
-- Preconditions verified against production before writing this (2026-09-07):
--   * no `students` row references ethnicity_id or language_id (all NULL)
--   * the only references are staff_id=1 -> ethnicity 1, languages 1 and 5,
--     which is why those three rows are RENAMED IN PLACE rather than deleted —
--     deleting and re-seeding ids would silently rewrite a staff member's
--     recorded ethnicity and languages.
--   * `custom_fields` is empty, so ids 1-3 below are free and deterministic.

-- ── 1. Ethnicity ─────────────────────────────────────────────────────────────
-- Keep and rename the two rows that are referenced or already correct; drop the
-- rest of the seed; add the remainder of the school's list.
-- id 1 was 'White, Non-Hispanic' and is referenced by staff_id 1; id 11 was
-- already 'Other'. Renaming beats delete + re-seed, which would renumber ids.
UPDATE ethnicity SET ethnicity_name = 'White', sort_order = 4 WHERE ethnicity_id = 1;
UPDATE ethnicity SET ethnicity_name = 'Other', sort_order = 14 WHERE ethnicity_id = 11;

DELETE FROM ethnicity WHERE ethnicity_name IN (
  'Black, Non-Hispanic', 'Hispanic', 'American Indian or Native Alaskan',
  'Pacific Islander', 'Asian', 'Indian', 'Middle Eastern', 'African', 'Mixed Race'
);

INSERT INTO ethnicity (ethnicity_name, sort_order)
SELECT * FROM (
  SELECT 'Arab' AS n, 1 AS s UNION ALL
  SELECT 'South Asian', 2 UNION ALL
  SELECT 'Black', 3 UNION ALL
  SELECT 'Chinese', 5 UNION ALL
  SELECT 'Filipino', 6 UNION ALL
  SELECT 'Latin American', 7 UNION ALL
  SELECT 'Southeast Asian', 8 UNION ALL
  SELECT 'West Asian', 9 UNION ALL
  SELECT 'Korean', 10 UNION ALL
  SELECT 'Japanese', 11 UNION ALL
  SELECT 'Indigenous (First Nations, Métis, Inuit)', 12 UNION ALL
  SELECT 'Mixed heritage', 13 UNION ALL
  SELECT 'Prefer not to say', 15
) AS want
WHERE NOT EXISTS (
  SELECT 1 FROM ethnicity e WHERE LOWER(e.ethnicity_name) = LOWER(want.n)
);

-- ── 2. Language ──────────────────────────────────────────────────────────────
-- English (1) and French (5) are referenced by staff_id 1 and are both on the
-- school's list, so they stay put; the unused seeds go.
DELETE FROM language WHERE language_name IN (
  'Chinese', 'German', 'Haitian Creole', 'Italian', 'Japanese', 'Korean',
  'Malay', 'Polish', 'Portuguese', 'Russian', 'Spanish', 'Thai', 'Vietnamese'
);

INSERT INTO language (language_name, sort_order)
SELECT * FROM (
  SELECT 'Somali' AS n, 4 AS s UNION ALL
  SELECT 'Punjabi', 6 UNION ALL
  SELECT 'Gujarati', 7 UNION ALL
  SELECT 'Persian (Farsi)', 10 UNION ALL
  SELECT 'Pashto', 12 UNION ALL
  SELECT 'Dari', 13 UNION ALL
  SELECT 'Kurdish', 14 UNION ALL
  SELECT 'Tamil', 15 UNION ALL
  SELECT 'Swahili', 16 UNION ALL
  SELECT 'Other', 17
) AS want
WHERE NOT EXISTS (
  SELECT 1 FROM language l WHERE LOWER(l.language_name) = LOWER(want.n)
);

-- Re-sort the survivors to the form's order so the dropdown reads sensibly.
UPDATE language SET sort_order = 1 WHERE language_name = 'English';
UPDATE language SET sort_order = 2 WHERE language_name = 'Arabic';
UPDATE language SET sort_order = 3 WHERE language_name = 'Urdu';
UPDATE language SET sort_order = 5 WHERE language_name = 'French';
UPDATE language SET sort_order = 8 WHERE language_name = 'Bengali';
UPDATE language SET sort_order = 9 WHERE language_name = 'Hindi';
UPDATE language SET sort_order = 11 WHERE language_name = 'Turkish';

-- ── 3. Custom student fields (General Info tab, category_id 1) ───────────────
-- `title` is varchar(30); keep these names in sync with the titles
-- StudentIngest.php looks up (CUSTOM_FIELD_TITLES there).
INSERT INTO custom_fields (id, type, search, title, sort_order, category_id, system_field, required, hide)
SELECT 1, 'text', 'Y', 'Previous School', 1, 1, 'N', NULL, NULL
WHERE NOT EXISTS (SELECT 1 FROM custom_fields WHERE title = 'Previous School');

INSERT INTO custom_fields (id, type, search, title, sort_order, category_id, system_field, required, hide)
SELECT 2, 'text', 'Y', 'How They Heard About Us', 2, 1, 'N', NULL, NULL
WHERE NOT EXISTS (SELECT 1 FROM custom_fields WHERE title = 'How They Heard About Us');

INSERT INTO custom_fields (id, type, search, title, sort_order, category_id, system_field, required, hide)
SELECT 3, 'textarea', NULL, 'Additional Notes', 3, 1, 'N', NULL, NULL
WHERE NOT EXISTS (SELECT 1 FROM custom_fields WHERE title = 'Additional Notes');

-- The matching student columns. MySQL has no ADD COLUMN IF NOT EXISTS on 5.7/8
-- for all versions, so each is wrapped in a prepared no-op when present.
SET @add := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE students ADD CUSTOM_1 VARCHAR(255) NULL', 'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND COLUMN_NAME = 'CUSTOM_1');
PREPARE s FROM @add; EXECUTE s; DEALLOCATE PREPARE s;

SET @add := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE students ADD CUSTOM_2 VARCHAR(255) NULL', 'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND COLUMN_NAME = 'CUSTOM_2');
PREPARE s FROM @add; EXECUTE s; DEALLOCATE PREPARE s;

SET @add := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE students ADD CUSTOM_3 LONGTEXT NULL', 'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND COLUMN_NAME = 'CUSTOM_3');
PREPARE s FROM @add; EXECUTE s; DEALLOCATE PREPARE s;
