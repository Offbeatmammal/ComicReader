# Scanning

`bin/scan.php` scans the library folder of each imprint and imports the result into the site. Run it as the web
server's user. It scans only issues that are new or changed since the last run, so it costs little to run every
night.

```sh
php bin/scan.php                    # every imprint
php bin/scan.php planet --only=12   # one issue
php bin/scan.php planet --force     # everything again (OCR is cached, so this is quicker than the first scan)
php bin/scan.php --no-model         # OCR only
```

While a scan runs, the site's **Status** page shows its progress: the current issue and the time of its last action.
Thus a long issue does not look like a stopped scan.

## Issue numbers

The issue number of a file is the last number in its name. The scanner ignores numbers in brackets. For example,
`Planet Comics 012 (1941) (digital).cbz` is issue 12.

For a title that has volumes, set `'numbering' => 'volume'` and put the volume in file names (`Title v2 05.cbz`). The
app stores this issue as 2005 and shows it as "2.05".

If file names do not have a usable number, list the files in `issues.txt` in the imprint's index folder. This folder
is `{data}/index/{code}/` unless you set `index`. Write one file on each line:

```
Special Edition.cbz = 0
Annual 1985.cbr = 1001
```

## What the scanner writes

The scanner writes these files in the imprint's index folder:

| Path | What it is |
|---|---|
| `issues/0012.json` | The result for issue 12: each page, its kind and its story. The importer reads these files |
| `thumbs/0012/` | Thumbnails |
| `ocr/0012.json` | The words read from each page. The scanner keeps them until the file changes |
| `answers/0012.json` | The model's answers. The scanner keeps them until the prompt or model changes |
| `suggestions/0012.txt` | Story names that the model read but could not place. An editor can accept them |
| `progress.json` | Progress of the current or last scan |

The scanner never writes to the library.

## The first pass

Tesseract reads every page, and the scanner measures it (`src/Scan/Features.php`):

- **Story starts:** credit boxes ("script", "art by", creator names from the contents list) and title words.
- **Story ends:** "the end", "next issue" or "continued" at the bottom of the page.
- **Not a story:** advert and editorial words ("coupon", "send no money", "subscribe", prices). Also pages of prose
  (comic lettering is mostly capitals, prose is not), pages with almost no text, and small unusual images that are a
  scanner's tag page.
- **File names:** a story name in the file name of a page is strong evidence for that story.
- **Repeated spreads:** a two-page spread that is also scanned as its two halves, just before or after it. The halves
  go with the story of the spread. They do not count towards its length, and readers do not see them.

An issue starts from the first page marked as the cover, also when the archive has that page last.

Some comics start a story on the front cover, with its first panels and the story's logo. The cover joins the next
story when both of these are true:

- The model reads the cover as a story start that names the next story, or names no story.
- The model does not read the next page of that story as its start.

The cover then stays the cover too. When you move a front cover into a story on the site, the same thing happens.

For an anthology (`'stories' => 'many'`), `src/Scan/Segmenter.php` then tries all the ways to cut the issue into runs
of pages. It keeps the cut that best fits the evidence and the contents list, if there is one: its stories, their
order and their page counts. Pages that fit no story stay out as adverts or editorial.

For a single-story run (`'stories' => 'one'`), every page after the cover that does not read as an advert is the
issue's episode of that story.

When something is doubtful, the scanner adds a **flag**. An issue with flags goes to the review queue:

| Flag | Meaning |
|---|---|
| `unknown story at pages 4-9` | Pages that look like a story, but the contents list does not name it |
| `missing CODE (title)` | The scanner did not find a story that is in the contents list |
| `CODE has 3p, expected ~6` | A story is much shorter or longer than the contents list says |
| `weak boundaries at pages 4-9` | Nothing on the pages confirmed where the story starts or stops |
| `page 7 dropped without evidence` | A page that looks like a story page is out of all stories |
| `page 7 looks like non-story but kept` | A page that reads like an advert stays in a story |
| `page 7 taken back into CODE` | The scanner added a left-out page to a story that was too short |
| `page 7 unreadable (...)` | The scanner could not decode a page |
| `no contents list` | The imprint has a contents source, but the source knew nothing about this issue |
| `page 7 read as ad, kept in a story` | The model's answer for the page differs from the cut (also `read as story, left out`, `read as the start of CODE`, `read as more of the story before it`) |
| `page 7 set from the model's read as an advert` | The cut followed the model's answer here (also `as a story page`, `as the start of CODE`, `as a back cover`: a cover in the last two pages). This flag is minor: check it quickly |
| `second look: page 7 looks like the advert on page 30 of issue 214` | A page that a person kept in a story looks the same as an advert marked in a nearby issue. The issue goes back to the queue, also when verified, until someone verifies it again |
| `second look: page 1, the cover, looks like the first page of CODE` | The model has since read the cover of a verified issue as the first page of the next story. Before, the cover was out of all stories. Move the cover into that story (it stays the cover), or verify the issue again |

## The second pass

With `ollama` set in `config.php`, the scanner first sends the model the edges of each story run. These are the first
and last page of each run and the page on each side, with or without a flag. Most cuts that people correct had no
flag near them. The scanner then cuts the issue again with those answers. If the issue still has flags, the model
reads every page once, and the scanner cuts the issue again. Answers are cached per model and prompt, so the scanner
asks about a page again only when the prompt changes.

The cut obeys three kinds of answer:

- a page read as a story page;
- a story page read as an advert;
- a page read as the start of a different expected story.

In tests, these answers were correct more than 90% of the time where they disagreed with the cut.

A page in the last two pages that the model reads as a cover is the back cover. It goes out of all stories.

The scanner flags each page that these answers move as minor (`page 7 set from the model's read as an advert`). One
tap on Looks right clears the flag. The scanner only weighs other answers (cover, pin-up, editorial). If the cut still
disagrees with the answer for a page, the scanner flags that page (`read as ...`).

Then the scanner sends the model the page behind each flag that it can act on:

- An **unknown story**: if the model reads one of the expected stories there, that story gets the pages. If there is
  no contents list, the scanner names the story from the page and marks the name as a guess. Otherwise the name goes
  to `suggestions/` for an editor.
- A **left-out page**: if the model sees a story page, the page joins the story next to it.
- A page **kept but looking like an advert**, or **taken back**: the model decides.
- **Weak boundaries**: the flag clears if the model sees a story start there.

A person must check page counts, missing stories and unreadable pages. If the scanner cannot reach Ollama, the flags
stay and the scanner scans the issue again on the next run.

Then, if flags are left, the scanner cuts the issue a second time with the model's answers as evidence. These answers
have more weight than the OCR:

- a page that the model read as the start of an expected story starts that story;
- a page that the model read as more of a story starts nothing;
- an advert, editorial or text page stays out of all stories.

The second cut can move boundaries that no flag pointed at. For example, the stories can be printed in a different
order from the contents list, or one story can start two pages early. The second cut replaces the first when it
leaves the same number of flags or fewer. If the second cut needs a page that the model has not seen yet, the scanner asks about that page
too.

### Learning from what people check

Pages set by hand on the site (edited or verified) teach the scanner about other issues. It learns how long the last
episode of a story was, what a scan group's credit page looks like, and what the adverts look like. A house advert
often runs for weeks. Thus a page that looks the same as an advert that someone marked up to 8 issues away is an
advert too.

Sometimes a newly marked advert matches a page that a person kept in a story. That issue then gets a `second look`
flag and goes back to the queue, verified or not. To settle it, verify the issue again or change the page. When the
nearby adverts of an issue change, the scanner scans that issue again on the next run.

### Series logos (optional, recommended)

A series prints its logo on the first page of each episode. The logo can move, and its size can change. With OpenCV
installed, the scanner compares the first page of each story with the first pages of the stories that people checked
in the 8 issues before (`src/Scan/Logos.php`, `bin/logos.py`):

- A story that the scanner cannot name takes the series whose logo its first page shows. The flag changes to "story
  names read from the logo", a minor flag. One tap on Looks right confirms it.
- When every story's first page shows the logo of a checked story with the same series and title, the names read
  from the issue's own contents page need no check. The scanner removes that flag.

Each story that you check thus helps to name the stories in the next 8 issues. When those checked stories change, the
scanner scans the issue again on the next run. On one weekly anthology, the logos named half of all story starts,
and 99% of the names were right.

The step needs Python 3 with OpenCV: `sudo apt install python3-opencv`. Without OpenCV, the scanner skips it. Set
`'python' => '/usr/bin/python3'` in `config.php` if `python3` is not on the PATH, or `'python' => ''` to turn the step
off.

### Choosing a model

Any Ollama model that accepts images works. Smaller models (7–12B) are fast and good at telling adverts from story
pages. Larger models (25B and up) read titles much more reliably. This is most important for anthologies without a
contents list. Answers are cached per page, prompt and model. Thus when you try a different model, you pay only for
the pages that the scanner asks it about.

Set `'fallback'` next to `'model'` to ask a second, larger model about what the first model leaves unsettled. For
example, use an Ollama cloud model (run `ollama signin` on the machine that runs Ollama). The fallback model sees only
the flags that the local model could not settle. Thus you use a paid model only for the most difficult pages. The
scanner then sends those page images to the cloud service.

### Changing the prompt

The question is `prompts/page.txt`. The scanner replaces `{{stories}}` with the expected stories of the issue. To
change the question:

1. Copy the file.
2. Edit the copy.
3. Set `'prompt'` in `config.php` to the path of the copy.

After a prompt change, the next run scans every issue again and asks the model again. It uses cached OCR, so this is
quick.

The answer must be a JSON object with `kind`, `starts_story`, `series`, `title` and `part`. If you improve the prompt
for a type of comic, send it back to us (see the README).
