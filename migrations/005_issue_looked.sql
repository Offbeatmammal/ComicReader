-- "Second look" flags (the Importer: a page a person kept in a story now looks just like an advert marked nearby) an
-- editor has seen and verified again, so they don't reopen the issue. JSON list of flag texts.
ALTER TABLE issue ADD COLUMN looked TEXT NOT NULL DEFAULT '[]';
