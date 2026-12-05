-- A better copy of a page from another edition (a collected edition's scan of a page first printed in an issue): the reader shows it
-- instead unless the reader asks for original scans. Filled by bin/alt-pages.php (AltPages); page ids are stable.
CREATE TABLE page_alt (
    page_id INTEGER PRIMARY KEY REFERENCES page(id) ON DELETE CASCADE,
    alt_id  INTEGER NOT NULL REFERENCES page(id) ON DELETE CASCADE,
    score   REAL NOT NULL
);
CREATE INDEX page_alt_alt ON page_alt(alt_id);
