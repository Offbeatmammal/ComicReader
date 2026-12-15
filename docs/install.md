# Installing on a server

These steps are for Debian or Ubuntu. Other systems need the same parts.

## 1. Packages

```sh
sudo apt install php8.5-cli php8.5-fpm php8.5-gd php8.5-sqlite3 php8.5-mbstring php8.5-zip \
    tesseract-ocr libarchive-tools poppler-utils
```

Optional, recommended: `sudo apt install python3-opencv`. The scanner then names stories from their series logos.

For other languages, add the Tesseract package for each language, for example `tesseract-ocr-fra`. Then set
`ocr_language` to match.

## 2. The app

```sh
sudo git clone https://github.com/<you>/ComicReader /var/www/comicreader
sudo install -d -o www-data -g www-data -m 750 /var/lib/comicreader
sudo cp /var/www/comicreader/config.example.php /var/www/comicreader/config.php
sudoedit /var/www/comicreader/config.php
```

The web server's user must be able to read the library folders and write to `data`. The app never writes to the
library.

## 3. The web server

Use `deploy/apache.conf` or `deploy/nginx.conf` as a starting point. The web server serves only `public/`.

Comic Reader has no protection from the open internet other than its own sign-in and rate limits. Keep it on a home
network or a VPN. Or put it behind a proxy that signs people in (`'sign_in' => 'proxy'`). Over HTTPS, you can also
install the reader as an app and keep stories for offline reading.

If a proxy is in front of the app, put the proxy's address in `trusted_proxies`. Sign-in limits then apply to the
visitor's address, not to the proxy's address.

## 4. The first account and the first scan

```sh
cd /var/www/comicreader
sudo -u www-data php bin/user.php add yourname --admin
sudo -u www-data php bin/scan.php -v
```

The first scan reads every page. This takes a few seconds for each page, and much longer with a model on a slow
machine. After that, the scanner scans only new and changed issues.

## 5. The nightly job

```sh
sudo cp deploy/comicreader-nightly.service deploy/comicreader-nightly.timer deploy/comicreader-nightly.path /etc/systemd/system/
sudo systemctl enable --now comicreader-nightly.timer comicreader-nightly.path
```

With the path unit, **Scan now** on the Status page starts the job immediately, for example after you add an issue.
The path unit watches for `{data}/scan-now`. If your `data` folder is not `/var/lib/comicreader`, change the path in
`comicreader-nightly.path` to match.

`bin/nightly.php` scans and imports. It also trims the page cache, deletes old sessions and keeps a database backup
for each day of the week in `{data}/backups`. The Status page shows its progress. Its output goes to the journal
(`journalctl -u comicreader-nightly`).

## Where the model runs

The second pass (see [scanning](scanning.md)) needs a vision model that Ollama serves. Choose the layout that fits
your machines:

| Layout | `ollama` in config.php |
|---|---|
| **All on one machine** with enough power (a desktop, a mini PC with 16 GB or more) | `'url' => 'http://127.0.0.1:11434'` and a local `'model'` |
| **A small server and a larger machine** for the model (a Raspberry Pi next to a desktop with a GPU) | `'url' => 'http://desktop:11434'`. On the desktop, run Ollama with `OLLAMA_HOST=0.0.0.0` and let only the server reach port 11434 |
| **Cloud only**: a small server, no Ollama at all | `'url' => 'https://ollama.com'`, `'api_key' => '...'` (from your ollama.com account), and a cloud `'model'` such as `gemma4` |
| **Local first, cloud last** | a local `'model'`, plus `'fallback' => ['model' => 'gemma4', 'url' => 'https://ollama.com', 'api_key' => '...']` |

When the model machine is asleep or not reachable, the flags stay. The scanner scans the issue again on the next run.
Thus a desktop that is on only some evenings is still useful.

You pay for cloud models by use, and the scanner sends page images to them. With a local model first, the cloud sees
only the pages that the local model could not settle. Keep the API key out of version control: config.php is yours,
not the repository's.

## Updating

```sh
cd /var/www/comicreader && sudo git pull && sudo -u www-data php tests/run.php
```

The app applies database changes on the next request. After a change to the scanner, the next scan classifies every
issue again, from cached OCR.
