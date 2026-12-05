# Scanning

`bin/scan.php` scans each imprint's library folder and imports the result into the site. Run it as the web server's
user. It only scans issues that are new or have changed since the last run, so it is cheap to run every night.

```sh
php bin/scan.php                    # every imprint
php bin/scan.php planet --only=12   # one issue
php bin/scan.php planet --force     # everything again (OCR is cached, so this is quicker than the first scan)
php bin/scan.php --no-model         # OCR only
```

Progress shows on the site's **Status** page while it runs: the issue it is on and when it last did something, so
a long issue doesn't look like a stopped scan.

## Issue numbers

Each file's issue number is the last number in its name, ignoring anything in brackets, so
`Planet Comics 012 (1941) (digital).cbz` is issue 12. For a title numbered in volumes, set `'numbering' => 'volume'`
and name files with the volume (`Title v2 05.cbz`): that is stored as 2005 and shown as "2.05".

When names don't carry a usable number, list them in `issues.txt` in the imprint's index folder
(`{data}/index/{code}/` unless you set `index`), one per line:

```
Special Edition.cbz = 0
Annual 1985.cbr = 1001
```

## What the scanner writes

In the imprint's index folder:

| Path | What it is |
|---|---|
| `issues/0012.json` | The result for issue 12: every page, what it is, and which story it belongs to. The importer reads these |
| `thumbs/0012/` | Thumbnails |
| `ocr/0012.json` | The words read from each page, kept until the file changes |
| `answers/0012.json` | The model's answers, kept until the prompt or model changes |
| `suggestions/0012.txt` | Story names the model read but could not place, for an editor to accept |
| `progress.json` | Progress of the current or last scan |

The library itself is never written to.

## The first pass

Every page is read by Tesseract and measured (`src/Scan/Features.php`):

- **Story starts:** credit boxes ("script", "art by", creators' names from the contents list) and title words.
- **Story ends:** "the end", "next issue", "continued" at the foot of the page.
- **Not a story:** advert and editorial words ("coupon", "send no money", "subscribe", prices), pages of prose (comic
  lettering is mostly capitals, prose is not), pages with almost no text, and odd small images that are a scanner's
  tag page.
- **File names:** a story name in a page's file name counts strongly for that story.
- **Repeated spreads:** a two-page spread also scanned as its two halves, just before or after it. The halves go
  with the spread's story, don't count towards its length, and are hidden from reading.

An issue reads from the first page marked as the cover, even when the archive has it last. Some comics open a story on the front cover (its first panels, with the story's logo): when the model reads the cover as a story start, naming the story after it or none, and that story's next page is not read as its start, the cover joins that story and stays the cover. Moving a front cover into a story on the site does the same.

For an anthology (`'stories' => 'many'`), `src/Scan/Segmenter.php` then tries every way of cutting the issue into
runs of pages and keeps the one that best fits the evidence and, when there is one, the contents list: its stories,
their order and their page counts. Pages that fit no story are left out as adverts or editorial.

For a single-story run (`'stories' => 'one'`) every page after the cover that doesn't read as an advert is the
issue's episode of the one story.

Anything doubtful becomes a **flag**, and an issue with flags goes to the review queue:

| Flag | Meaning |
|---|---|
| `unknown story at pages 4-9` | Pages that look like a story the contents list doesn't name |
| `missing CODE (title)` | A story in the contents list that wasn't found |
| `CODE has 3p, expected ~6` | A story much shorter or longer than the contents list says |
| `weak boundaries at pages 4-9` | Nothing on the pages confirmed where the story starts or ends |
| `page 7 dropped without evidence` | A page left out of every story that looks like a strip page |
| `page 7 looks like non-story but kept` | A page kept in a story that reads like an advert |
| `page 7 taken back into CODE` | A left-out page added to a story that was short |
| `page 7 unreadable (...)` | A page that couldn't be decoded |
| `no contents list` | The imprint has a contents source, but it knew nothing about this issue |
| `page 7 read as ad, kept in a story` | The model read the page differently from the cut (also `read as story, left out`, `read as the start of CODE`, `read as more of the story before it`) |
| `page 7 set from the model's read as an advert` | The cut followed the model's answer here (also `as a story page`, `as the start of CODE`): minor, check it at a glance |
| `second look: page 7 looks like the advert on page 30 of issue 214` | A page a person kept in a story looks just like an advert marked in a nearby issue: the issue goes back to the queue, even if verified, until it is verified again |
| `second look: page 0, the cover, looks like the first page of JUDGEDREDD` | A verified issue's cover, kept out of every story, was read since as the first page of the story after it: move it into that story (it stays the cover), or verify again |

## The second pass

With `ollama` set in `config.php`, the scanner first shows the model where every story run begins and ends: each
run's first and last page and the page either side, flagged or not (most cuts people correct had no flag near them).
The issue is cut again with those answers. An issue still flagged then has every page read, once (answers are cached
per model and prompt, so a page is asked again only when the prompt changes), and is cut again. The cut obeys three
kinds of answer, which proved right 90-97% of the time where they disagreed with it: a page read as a story page, a
story page read as an advert, and a page read as the start of another expected story. Each page they move is flagged
minor (`page 7 set from the model's read as an advert`), so one tap on Looks right clears it. Other answers (cover,
pin-up, editorial) are only weighed, and a page the cut still disagrees with is flagged (`read as ...`).

Then it shows the model the page behind each flag it can act on:

- an **unknown story**: if the model reads one of the expected stories there, the pages are given to it; if there is
  no contents list, the story is named from the page (marked as a guess); otherwise the name goes to
  `suggestions/` for an editor;
- a **left-out page**: if the model sees a strip page, it joins the story beside it;
- a page **kept but looking like an advert**, or **taken back**: the model decides;
- **weak boundaries**: settled if the model sees a story starting there.

Page counts, missing stories and unreadable pages are left for a person. If Ollama can't be reached, the flags stay
and the issue is scanned again on the next run.

Then, if flags are left, the issue is cut into stories a second time with the model's answers as evidence. These
answers outweigh what OCR found:

- a page the model read as the start of an expected story starts that story;
- a page it read as more of a story starts nothing;
- an advert, editorial or text page stays out of every story.

The second cut can move boundaries the flags never pointed at, for example when stories are printed in a different
order from the contents list, or one starts two pages early. It replaces the first cut only when it leaves fewer
flags. Any page it needs that the model hasn't seen yet is asked about too.

### Learning from what people check

Pages set by hand on the site (edited, or verified) teach the scanner about other issues: how long a story's last
episode was, what a scan group's credit page looks like, and what the adverts look like. A house ad runs for weeks,
so a page that looks just like an advert someone marked up to 8 issues away is taken as an advert too. When a newly
marked advert matches a page a person kept in a story, that issue gets a `second look` flag and comes back to the
queue, verified or not; verify it again (or change the page) to settle it. An issue whose nearby adverts changed is
scanned again on the next run.

### Choosing a model

Any Ollama model that accepts images works. Smaller models (7–12B) are quick and good at telling adverts from strip
pages; larger ones (25B and up) read titles much more reliably, which matters most for anthologies without a
contents list. Answers are cached per page, prompt and model, so trying another model only costs the pages it is
asked about.

Set `'fallback'` beside `'model'` to ask a second, larger model about whatever the first leaves unsettled, for
example an Ollama cloud model (run `ollama signin` on the machine Ollama runs on). It sees only the flags the local
model couldn't settle, so a paid model is used for the hardest pages and nothing else. Page images are then sent
to the cloud service.

### Changing the prompt

The question is `prompts/page.txt`; `{{stories}}` is replaced with the issue's expected stories. To change it, copy
the file, edit the copy, and set `'prompt'` in `config.php` to its path. A changed prompt re-scans every issue on the
next run (from cached OCR, so quickly) and asks the model again.

The answer must be a JSON object with `kind`, `starts_story`, `series`, `title` and `part`. If you improve the
prompt for some kind of comic, please send it back (see the README).
