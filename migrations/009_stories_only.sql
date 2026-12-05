-- "Story pages only" in the issue reader (covers and story pages, no adverts or editorial), remembered per account.
ALTER TABLE account ADD COLUMN stories_only INTEGER NOT NULL DEFAULT 0;
