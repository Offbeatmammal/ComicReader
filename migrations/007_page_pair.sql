-- A spread scanned as two halves with no scan of the whole (Editor "Join as a spread"): the left page names its right
-- half, shows both side by side, and the right half is hidden from reading.
ALTER TABLE page ADD COLUMN pair_with INTEGER REFERENCES page(id) ON DELETE SET NULL;
