# Installing on a server

These steps are for Debian or Ubuntu; other systems need the same pieces.

## 1. Packages

```sh
sudo apt install php8.5-cli php8.5-fpm php8.5-gd php8.5-sqlite3 php8.5-mbstring php8.5-zip \
    tesseract-ocr libarchive-tools poppler-utils
```

Add `tesseract-ocr-fra` and the like for other languages, and set `ocr_language` to match.

## 2. The app

```sh
sudo git clone https://github.com/<you>/ComicReader /var/www/comicreader
sudo install -d -o www-data -g www-data -m 750 /var/lib/comicreader
sudo cp /var/www/comicreader/config.example.php /var/www/comicreader/config.php
sudoedit /var/www/comicreader/config.php
```

The web server's user needs to read the library folders and write to `data`. It never writes to the library.

## 3. The web server

`deploy/apache.conf` and `deploy/nginx.conf` are starting points. Only `public/` is served.

Comic Reader has no protection against the open internet beyond its own sign-in and rate limits. Keep it on a home
network or VPN, or put it behind a proxy that signs people in (`'sign_in' => 'proxy'`). Over HTTPS the reader can
also be installed as an app and keep stories for reading offline.

If a proxy sits in front, list its address in `trusted_proxies`, so sign-in limits apply to the visitor's address
and not the proxy's.

## 4. The first account and the first scan

```sh
cd /var/www/comicreader
sudo -u www-data php bin/user.php add yourname --admin
sudo -u www-data php bin/scan.php -v
```

The first scan reads every page, which takes a few seconds a page (much longer with a model on a slow machine).
After that only new and changed issues are scanned.

## 5. The nightly job

```sh
sudo cp deploy/comicreader-nightly.service deploy/comicreader-nightly.timer deploy/comicreader-nightly.path /etc/systemd/system/
sudo systemctl enable --now comicreader-nightly.timer comicreader-nightly.path
```

The path unit lets **Scan now** on the Status page start the job straight away, for an issue you've just added. It
watches for `{data}/scan-now`: if your `data` folder isn't `/var/lib/comicreader`, change the path in
`comicreader-nightly.path` to match.

`bin/nightly.php` scans and imports, trims the page cache, clears old sessions and keeps a database backup for each
day of the week in `{data}/backups`. Its progress shows on the Status page; its output goes to the journal
(`journalctl -u comicreader-nightly`).

## Updating

```sh
cd /var/www/comicreader && sudo git pull && sudo -u www-data php tests/run.php
```

Database changes are applied on the next request. A change to the scanner re-classifies every issue on the next
scan, from cached OCR.
