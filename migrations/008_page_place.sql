-- A page read somewhere other than where it was scanned (Editor "Move after page"): place is its reading position on
-- the pos scale, set by hand; at is where it reads, used to order pages. pos stays the scan order.
ALTER TABLE page ADD COLUMN place REAL;
ALTER TABLE page ADD COLUMN at REAL GENERATED ALWAYS AS (COALESCE(place, pos)) VIRTUAL;
