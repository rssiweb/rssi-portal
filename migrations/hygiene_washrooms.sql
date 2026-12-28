-- Facility hygiene: washrooms are now a list that Admin can manage, and each one belongs to an office location.
-- Safe to run more than once.

CREATE TABLE IF NOT EXISTS hygiene_washrooms (
    id           SERIAL PRIMARY KEY,
    name         TEXT NOT NULL,
    location_id  INTEGER REFERENCES office_locations(id),
    is_active    BOOLEAN NOT NULL DEFAULT TRUE,
    active_from  DATE NOT NULL DEFAULT CURRENT_DATE,   -- days before this are not counted as missed
    sort_order   INTEGER NOT NULL DEFAULT 0,
    created_by   TEXT,
    created_at   TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_by   TEXT,
    updated_at   TIMESTAMP
);
CREATE UNIQUE INDEX IF NOT EXISTS hygiene_washrooms_loc_name ON hygiene_washrooms (COALESCE(location_id, 0), lower(name));

-- The two washrooms used so far, at the Lucknow office (the first office location with "Lucknow" in its name,
-- otherwise the first office location). Admin can change the location on the page afterwards.
INSERT INTO hygiene_washrooms (name, location_id, sort_order, active_from, created_by)
SELECT v.name,
       COALESCE((SELECT id FROM office_locations WHERE name ILIKE '%lucknow%' ORDER BY id LIMIT 1),
                (SELECT id FROM office_locations ORDER BY id LIMIT 1)),
       v.ord,
       COALESCE((SELECT MIN(cleaning_date) FROM washroom_cleaning WHERE washroom_location = v.name), CURRENT_DATE),
       'migration'
FROM (VALUES ('Ground Floor - Student Washroom', 1), ('Ground Floor - Teacher Washroom', 2)) AS v(name, ord)
WHERE NOT EXISTS (SELECT 1 FROM hygiene_washrooms h WHERE lower(h.name) = lower(v.name));

-- Any other washroom names already in the records are kept as inactive washrooms so their history still shows.
INSERT INTO hygiene_washrooms (name, location_id, is_active, sort_order, active_from, created_by)
SELECT x.washroom_location,
       COALESCE((SELECT id FROM office_locations WHERE name ILIKE '%lucknow%' ORDER BY id LIMIT 1),
                (SELECT id FROM office_locations ORDER BY id LIMIT 1)),
       FALSE, 99, MIN(x.cleaning_date), 'migration'
FROM washroom_cleaning x
WHERE COALESCE(x.washroom_location, '') <> ''
  AND NOT EXISTS (SELECT 1 FROM hygiene_washrooms h WHERE lower(h.name) = lower(x.washroom_location))
GROUP BY x.washroom_location;

-- Link each cleaning record to its washroom.
ALTER TABLE washroom_cleaning ADD COLUMN IF NOT EXISTS washroom_id INTEGER REFERENCES hygiene_washrooms(id);
UPDATE washroom_cleaning wc SET washroom_id = h.id
FROM hygiene_washrooms h
WHERE wc.washroom_id IS NULL AND lower(h.name) = lower(wc.washroom_location);
CREATE INDEX IF NOT EXISTS washroom_cleaning_wid_date ON washroom_cleaning (washroom_id, cleaning_date);
