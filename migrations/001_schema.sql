-- The library: imprints hold issues, issues hold pages. Series hold story arcs, and an arc's episodes are runs of
-- pages in issues. The scanner fills these through the importer; edits on the site set source = 'manual'.

CREATE TABLE imprint (
    id           INTEGER PRIMARY KEY,
    code         TEXT NOT NULL UNIQUE,
    name         TEXT NOT NULL,
    number_label TEXT NOT NULL DEFAULT 'Issue'
);

CREATE TABLE issue (
    id          INTEGER PRIMARY KEY,
    imprint_id  INTEGER NOT NULL REFERENCES imprint(id),
    number      INTEGER NOT NULL,
    file        TEXT NOT NULL,                 -- relative to the imprint's library folder
    size        INTEGER,
    mtime       INTEGER,
    status      TEXT NOT NULL DEFAULT 'auto',  -- auto | review | verified
    flags       TEXT NOT NULL DEFAULT '[]',    -- the scanner's doubts, as JSON
    contents    TEXT,                          -- the contents list the scanner had, as JSON
    src_hash    TEXT,                          -- of the scanner's index file, to skip unchanged ones
    imported_at TEXT,
    missing     INTEGER NOT NULL DEFAULT 0,
    UNIQUE (imprint_id, number)
);

CREATE TABLE page (
    id       INTEGER PRIMARY KEY,
    issue_id INTEGER NOT NULL REFERENCES issue(id) ON DELETE CASCADE,
    entry    TEXT NOT NULL,                    -- name inside the archive
    pos      INTEGER NOT NULL,                 -- 0-based reading order
    w        INTEGER,
    h        INTEGER,
    spread   INTEGER NOT NULL DEFAULT 0,
    kind     TEXT NOT NULL,                    -- PageKind
    thumb    TEXT,
    source   TEXT NOT NULL DEFAULT 'auto',     -- auto | guess | manual
    missing  INTEGER NOT NULL DEFAULT 0,       -- gone from the archive
    hidden   INTEGER NOT NULL DEFAULT 0,       -- never shown to readers (scanner credits and the like)
    UNIQUE (issue_id, entry)
);
CREATE INDEX page_issue_pos ON page(issue_id, pos);

CREATE TABLE series_group (
    id   INTEGER PRIMARY KEY,
    name TEXT NOT NULL UNIQUE
);

CREATE TABLE series (
    id         INTEGER PRIMARY KEY,
    imprint_id INTEGER NOT NULL REFERENCES imprint(id),
    code       TEXT NOT NULL,
    name       TEXT NOT NULL,
    sort_name  TEXT NOT NULL,
    group_id   INTEGER REFERENCES series_group(id) ON DELETE SET NULL,
    source     TEXT NOT NULL DEFAULT 'auto',
    UNIQUE (imprint_id, code)
);

CREATE TABLE arc (
    id          INTEGER PRIMARY KEY,
    series_id   INTEGER NOT NULL REFERENCES series(id),
    title       TEXT NOT NULL,
    number_from INTEGER,                       -- first and last issue, when a contents list gives them
    number_to   INTEGER,
    episodes    INTEGER,
    pages       INTEGER,
    skip        TEXT NOT NULL DEFAULT '[]',    -- issue numbers in that span the story is not in
    creators    TEXT NOT NULL DEFAULT '[]',
    source      TEXT NOT NULL DEFAULT 'auto',
    UNIQUE (series_id, title)
);

CREATE TABLE episode (
    id       INTEGER PRIMARY KEY,
    arc_id   INTEGER NOT NULL REFERENCES arc(id),
    issue_id INTEGER NOT NULL REFERENCES issue(id) ON DELETE CASCADE,
    number   INTEGER,
    source   TEXT NOT NULL DEFAULT 'auto',
    UNIQUE (arc_id, issue_id)
);
CREATE INDEX episode_issue ON episode(issue_id);

CREATE TABLE episode_page (
    episode_id INTEGER NOT NULL REFERENCES episode(id) ON DELETE CASCADE,
    page_id    INTEGER NOT NULL UNIQUE REFERENCES page(id) ON DELETE CASCADE,
    ord        INTEGER NOT NULL
);
CREATE INDEX episode_page_ep ON episode_page(episode_id, ord);

CREATE TABLE meta (
    key   TEXT PRIMARY KEY,
    value TEXT
);

-- Accounts. Superusers manage accounts and see everything; editors (can_edit) fix the library.

CREATE TABLE account (
    id                  INTEGER PRIMARY KEY,
    username            TEXT NOT NULL UNIQUE COLLATE NOCASE,
    pass_hash           TEXT,                          -- NULL: cannot sign in with a password until one is set
    is_admin            INTEGER NOT NULL DEFAULT 0,
    can_edit            INTEGER NOT NULL DEFAULT 0,
    all_imprints        INTEGER NOT NULL DEFAULT 0,    -- sees every imprint, including ones added later
    must_change         INTEGER NOT NULL DEFAULT 0,    -- set when an admin sets the password
    password_changed_at INTEGER NOT NULL DEFAULT 0,    -- unix time; sessions from before it are signed out
    reader_view         INTEGER NOT NULL DEFAULT 0,    -- an editor seeing the site as a reader
    hide_read           INTEGER NOT NULL DEFAULT 0,    -- hide finished stories and issues
    created_at          TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now'))
);

CREATE TABLE account_imprint (
    account_id INTEGER NOT NULL REFERENCES account(id) ON DELETE CASCADE,
    imprint_id INTEGER NOT NULL REFERENCES imprint(id) ON DELETE CASCADE,
    PRIMARY KEY (account_id, imprint_id)
);

-- "Stay signed in": selector:validator cookie; only a hash of the validator is stored.
CREATE TABLE remember_token (
    selector       TEXT PRIMARY KEY,
    validator_hash TEXT NOT NULL,
    account_id     INTEGER NOT NULL REFERENCES account(id) ON DELETE CASCADE,
    expires_at     INTEGER NOT NULL
);
CREATE INDEX remember_token_account ON remember_token(account_id);

CREATE TABLE edit_log (
    id         INTEGER PRIMARY KEY,
    ts         TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now')),
    action     TEXT NOT NULL,
    payload    TEXT NOT NULL,                  -- what changed, with a before snapshot for undo
    undone     INTEGER NOT NULL DEFAULT 0,
    account_id INTEGER REFERENCES account(id) ON DELETE SET NULL
);

-- Reading: where each account got to in each read (an arc, a whole series or an issue), saved as pages turn.
-- Pinned ones are bookmarks; of the rest only the latest few are kept.
CREATE TABLE bookmark (
    account_id INTEGER NOT NULL REFERENCES account(id) ON DELETE CASCADE,
    base       TEXT NOT NULL,                  -- reader URL prefix, e.g. /read/arc/305/
    title      TEXT NOT NULL,
    page       INTEGER NOT NULL,               -- 1-based position last viewed
    furthest   INTEGER,                        -- furthest page reached; 0 = offered as "up next"
    label      TEXT,                           -- where the furthest page is ("Issue 213 · Ep 11")
    total      INTEGER NOT NULL,
    pinned     INTEGER NOT NULL DEFAULT 0,
    updated_at INTEGER NOT NULL,
    PRIMARY KEY (account_id, base)
);
CREATE INDEX bookmark_recent ON bookmark(account_id, updated_at);

-- Stories and issues read to the end (or marked read). Kept apart from bookmark, which forgets old reads.
CREATE TABLE finished (
    account_id INTEGER NOT NULL REFERENCES account(id) ON DELETE CASCADE,
    kind       TEXT NOT NULL CHECK (kind IN ('arc', 'issue')),
    item_id    INTEGER NOT NULL,
    at         INTEGER NOT NULL,
    PRIMARY KEY (account_id, kind, item_id)
);

-- Where each account last was in each imprint, so going back opens there on any device.
CREATE TABLE imprint_view (
    account_id  INTEGER NOT NULL REFERENCES account(id) ON DELETE CASCADE,
    imprint_id  INTEGER NOT NULL REFERENCES imprint(id) ON DELETE CASCADE,
    view        TEXT NOT NULL,                 -- series | issues
    oldest      INTEGER NOT NULL DEFAULT 0,
    page        INTEGER NOT NULL DEFAULT 1,
    series_sort TEXT NOT NULL DEFAULT 'name',
    series_q    TEXT NOT NULL DEFAULT '',
    PRIMARY KEY (account_id, imprint_id)
);

CREATE TABLE series_search (
    account_id INTEGER NOT NULL REFERENCES account(id) ON DELETE CASCADE,
    series_id  INTEGER NOT NULL REFERENCES series(id) ON DELETE CASCADE,
    q          TEXT NOT NULL,
    PRIMARY KEY (account_id, series_id)
);
