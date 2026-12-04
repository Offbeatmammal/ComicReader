-- An extra issue filed under the number of the issue before it ("1763b", an annual) is stored as 100000 + that number
-- (Numbering::EXTRA). seq is the reading order: each number in tenths, an extra half a step after its issue.
ALTER TABLE issue ADD COLUMN seq INTEGER GENERATED ALWAYS AS
    (CASE WHEN number >= 100000 THEN (number - 100000) * 10 + 5 ELSE number * 10 END) VIRTUAL;
CREATE INDEX issue_seq ON issue(imprint_id, seq);
