-- A story renamed or merged on the site (Editor::renameStory): imports that still name it the old way (the contents
-- list, auto pages) go to the story it became, instead of bringing the old one back.
CREATE TABLE arc_alias (
    id        INTEGER PRIMARY KEY,
    series_id INTEGER NOT NULL REFERENCES series(id) ON DELETE CASCADE,
    title     TEXT NOT NULL,
    arc_id    INTEGER NOT NULL REFERENCES arc(id) ON DELETE CASCADE,
    UNIQUE (series_id, title)
);
