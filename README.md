# Comic Reader

Comic Reader is a self-hosted web app. It lets you read a library of scanned comics **by story**, not by issue.

Anthology comics print several serials side by side, with a few pages of each serial in every issue. Comic Reader
finds which pages of each issue belong to which story. You can then read one serial from start to finish across many
issues. You can also read any issue from cover to cover. Runs where every issue is one episode of a single story work
too.

- Browse by title, series and story, or as a cover grid of issues.
- Read on a touch-friendly reader: swipe or tap to turn pages, and pinch to zoom. Install it as an app to read offline.
- The app saves your place as you read, on every device. It dims finished stories and offers the next one.
- Choose how people sign in: accounts with their own access to each title, a reverse proxy, or no sign-in.
- Editors correct what the scanner got wrong: they hide pages, move pages between stories and verify issues. You can
  undo every edit, and a new scan never overwrites one.

## How the scanner sorts pages into stories

The scanner (`bin/scan.php`) does this in two passes.

1. **OCR.** [Tesseract](https://github.com/tesseract-ocr/tesseract) reads every page. Credit boxes, story titles,
   "the end" and "next issue" show where stories start and stop. Words and lettering tell adverts, letters pages and
   prose apart from story pages. A contents list gives the stories in an issue, their order and the page count of
   each. If you have one, the scanner uses it to choose between possible splits.
2. **A vision model.** Where the first pass is not sure, the scanner sends the page to a model in
   [Ollama](https://ollama.com). It asks what the page is: a story page or not, whether a story starts there, and the
   title printed on it. You choose the model. You can also change the question (`prompts/page.txt`).

Pages that are still uncertain go to the review queue, where an editor checks them. See
[docs/scanning.md](docs/scanning.md).

Contents lists come from plug-ins. The [Grand Comics Database](https://www.comics.org), JSON files and CSV files work
without changes. [docs/plugins.md](docs/plugins.md) shows how to write your own plug-in, with a full example for one
fan database.

## Requirements

- PHP 8.5 with `gd`, `zip`, `pdo_sqlite` and `mbstring`, behind Apache, nginx or Caddy. No Composer, no build step.
- `tesseract` for OCR, `bsdtar` (libarchive-tools) for CBR and CB7 files, `pdftoppm` (poppler-utils) for PDFs.
- Optional: Ollama with a vision model, for the second pass. Ollama can run on a different machine.
- Optional, recommended: Python 3 with OpenCV (`python3-opencv`). The scanner then names stories from their series
  logos, as people check earlier issues (see [docs/scanning.md](docs/scanning.md)).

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
| `prompts/` | The question that the scanner asks the model about each page |
| `migrations/` | Database schema, applied in order on first use |
| `bin/` | Command-line scripts: scan, import, accounts, the nightly job, housekeeping |
| `tests/run.php` | The self-check. Run `php tests/run.php` before you send changes |

## Contributing

We most welcome changes that make the scanner more accurate on different comics. The best places to start are the
prompt (`prompts/page.txt`) and the word lists in `src/Scan/Features.php`. Tell us which comics you tried a change on.
Also tell us what it did to the review queue: how many flags went, and whether it now sorts any pages wrongly.

Use the same style as the code around your change: `declare(strict_types=1)`, types on everything, prepared
statements, all output escaped with `h()`, and plain HTML that works before JavaScript adds to it. Then run
`php tests/run.php`.

## Licence

Released into the public domain under the [Unlicense](LICENSE).
