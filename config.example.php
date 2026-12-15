<?php

declare(strict_types=1);

// Copy to config.php and edit. See README.md and docs/ for what each setting does.

use ComicReader\Contents\CsvFile;
use ComicReader\Contents\JsonFile;

return [
    // The app's own files: database, page cache, logs, backups, and the scanner's work. Outside the web root, and
    // writable by the web server's user.
    'data' => '/var/lib/comicreader',

    // One entry per comic title. The key is its code in URLs (/i/planet): lowercase letters, digits, - or _.
    'imprints' => [
        // An anthology: several stories in each issue. A contents list (JSON or CSV, see docs/plugins.md) makes the
        // scan much more accurate; without one the stories are found and named from the pages alone.
        'planet' => [
            'name'     => 'Planet Comics',
            'library'  => '/srv/comics/Planet Comics',   // read only; any folder depth; CBZ, CBR, CB7 or PDF
            'stories'  => 'many',
            'contents' => new JsonFile(__DIR__ . '/contents/planet.json'),
        ],
        // A run where each issue is the next episode of one story. Series and story come from the file names:
        // "Star Patrol - The Lost Moon 03.cbz" is the story The Lost Moon in the series Star Patrol.
        'starpatrol' => [
            'name'    => 'Star Patrol',
            'library' => '/srv/comics/Star Patrol',
            'stories' => 'one',
        ],
        // Other settings for an imprint:
        //   'number_label' => 'Prog',      what an issue is called on the site (default "Issue")
        //   'numbering'    => 'volume',    "v2 05" in file names is volume 2 issue 5, shown "2.05"
        //   'index'        => '/path',     where the scanner keeps its work (default {data}/index/{code})
        //   'reprints'     => true,        a collected edition of stories from the other titles: the reader shows
        //                                   its pages in place of theirs where they match and are bigger (readers can
        //                                   choose the original scans under More)
        //   'scan'         => false,       left out of a plain "bin/scan.php" run
        //   'contents'     => new CsvFile(__DIR__ . '/contents/title.csv'),
        //   'gcd_series'   => 162,         contents from the Grand Comics Database series with this id (see 'gcd')
        //   'list_headings' => ['THIS WEEK'], headings of the issues' own contents page, besides IN THIS ISSUE and
        //                                    CONTENTS (read when no contents source knows an issue; docs/plugins.md)
        //   'panel_stories' => ['Robot Life'], series printed as a panel on another page (often the contents page),
        //                                    so never given a page of their own (docs/plugins.md)
    ],

    // Your Grand Comics Database account (register at www.comics.org), for imprints with 'gcd_series'. Without one
    // the GCD allows 30 requests an hour; with one, 25 a minute and 2,000 a day. Answers are cached for good.
    // 'gcd' => ['user' => 'you@example.com', 'password' => '...'],

    // Who may read. 'accounts': usernames and passwords kept here. 'proxy': a reverse proxy in front signs people in
    // and passes the username in 'user_header'. 'none': no sign-in at all, for one reader on a home network.
    'sign_in' => 'accounts',
    // 'user_header' => 'Remote-User',
    // Proxies whose X-Forwarded-For (or 'client_ip_header') and X-Forwarded-Proto headers are believed.
    'trusted_proxies' => ['127.0.0.1', '::1'],

    // The second pass: a vision model served by Ollama looks at the pages the first pass was unsure of. Leave it
    // out to scan with OCR alone. Larger models are slower and better at reading titles. Ollama can run on this
    // machine, on another one ('url' => 'http://gpu-box:11434'), or not at all: Ollama's cloud API
    // ('url' => 'https://ollama.com' with an 'api_key' from ollama.com). See docs/install.md, "Where the model runs".
    'ollama' => [
        'url'     => 'http://127.0.0.1:11434',
        'model'   => 'qwen2.5vl:7b',
        // Optional: a second model asked only about what 'model' couldn't settle. Cloud models are paid by use, so
        // this keeps them to the hardest pages. A name on the same Ollama, or a model somewhere else:
        // 'fallback' => 'gemma4:cloud',
        // 'fallback' => ['model' => 'gemma4', 'url' => 'https://ollama.com', 'api_key' => '...'],
        'timeout' => 300,
    ],
    // The question asked about each page. Copy prompts/page.txt, edit it, and point this at your copy.
    // 'prompt' => __DIR__ . '/prompts/page.txt',

    // OCR language(s) for tesseract, e.g. 'eng+fra'. The language packs must be installed.
    'ocr_language' => 'eng',

    // Page image cache cap in bytes (bin/vacuum.php trims the least recently used files).
    'page_cache_bytes' => 5 * 1024 ** 3,

    'timezone' => 'UTC',

    // External programs, if they are not on the PATH.
    // 'bsdtar' => '/usr/bin/bsdtar', 'tesseract' => '/usr/bin/tesseract', 'pdftoppm' => '/usr/bin/pdftoppm',
    // Python 3 with OpenCV, for naming stories from their series logos (optional). '' turns this off.
    // 'python' => '/usr/bin/python3',
];
