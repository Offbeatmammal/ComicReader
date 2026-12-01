# Comic Reader

A self-hosted web app for reading a library of scanned comics **by story** rather than by issue.

Anthology comics print several serials side by side, a few pages of each per issue. Comic Reader works out which
pages of each issue belong to which story, so you can read one serial from start to finish across dozens of issues,
or read any issue cover to cover. It works just as well for runs where every issue is one episode of a single story.

- Browse by title, series and story, or as a cover grid of issues.
- A touch-friendly reader: swipe or tap to turn pages, pinch to zoom, read offline once installed as an app.
- Your place is saved as you read, on every device. Finished stories are dimmed and the next one is offered.
- Accounts with their own access to each title, or sign-in left to a reverse proxy, or none at all.
- Editors fix what the scanner got wrong: hide pages, move pages between stories, verify issues. Every edit can be
  undone, and a re-scan never overwrites one.

## How pages are sorted into stories

The scanner (`bin/scan.php`) does this in two passes.

1. **OCR.** Every page is read with [Tesseract](https://github.com/tesseract-ocr/tesseract). Credit boxes, story
   titles, "the end" and "next issue" mark where stories start and finish; adverts, letters pages and prose are told
   apart from strip pages by their words and lettering. If you have a contents list for an issue (which stories, in
   what order, how many pages each), the scanner uses it to choose between possible splits.
2. **A vision model.** Wherever the first pass is unsure, the scanner shows the page to a model running in
   [Ollama](https://ollama.com) and asks what it is: a story page or not, whether a story starts there, and the
   title printed on it. You choose the model and can rewrite the question (`prompts/page.txt`).

Whatever is still uncertain goes to the review queue for an editor to check. See [docs/scanning.md](docs/scanning.md).

Contents lists come from plug-ins. The [Grand Comics Database](https://www.comics.org), JSON and CSV files are
supported as they are; [docs/plugins.md](docs/plugins.md) shows how to write your own, with a worked example for one
fan database.

## Requirements

- PHP 8.5 with `gd`, `zip`, `pdo_sqlite` and `mbstring`, behind Apache, nginx or Caddy (no Composer, no build step)
- `tesseract` for OCR, `bsdtar` (libarchive-tools) for CBR and CB7 files, `pdftoppm` (poppler-utils) for PDFs
- Optional: Ollama with a vision model, for the second pass. It can run on another machine.

## Getting started

```sh
cp config.example.php config.php        # then set your library folders
php bin/user.php add yourname --admin   # the first account (skip with 'sign_in' => 'none')
php bin/scan.php -v                     # scan and import; the first run takes a while
php -S 127.0.0.1:8080 -t public public/index.php
```

Then open http://127.0.0.1:8080/. For a real server, scheduled scans and backups, see [docs/install.md](docs/install.md).

## Layout

| Path | What it is |
|---|---|
| `public/` | The web root: `index.php` front controller, CSS, JavaScript, icons. Nothing else is reachable |
| `src/` | The app, namespace `ComicReader\`, one class per file. `src/Scan/` is the scanner, `src/Contents/` the contents sources |
| `templates/` | Plain PHP templates |
| `plugins/` | Contents sources outside the core, namespace `ComicReader\Plugins\` |
| `prompts/` | The question the model is asked about each page |
| `migrations/` | Database schema, applied in order on first use |
| `bin/` | Command-line scripts: scan, import, accounts, the nightly job, housekeeping |
| `tests/run.php` | The self-check. Run `php tests/run.php` before sending changes |

## Contributing

Changes that make the scanner more accurate across different comics are the most welcome, especially to the prompt
(`prompts/page.txt`) and the word lists in `src/Scan/Features.php`. Please say which comics you tried a change on and
what it did to the review queue: how many flags went, and whether any pages were sorted wrongly that weren't before.

Keep to the style of the code around you: `declare(strict_types=1)`, typed everything, prepared statements, every
output escaped with `h()`, plain HTML that works before JavaScript adds to it. Run `php tests/run.php`.

## Licence

Released into the public domain under the [Unlicense](LICENSE).
