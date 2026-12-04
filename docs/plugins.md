# Contents lists and plug-ins

A contents list tells the scanner what an issue should hold: which stories, in which order, and how long each is.
It is optional, but for anthologies it makes the difference between a scan that is mostly right and one that is
nearly always right. Set one per imprint in `config.php`:

```php
'contents' => new ComicReader\Contents\JsonFile(__DIR__ . '/contents/planet.json'),
```

## The Grand Comics Database

[The GCD](https://www.comics.org) indexes a great many comics sequence by sequence, with page counts and credits.
If your title is there, it is the easiest contents list to use: find the series on comics.org, take the number from
its address (`https://www.comics.org/series/162/` is 162), and set it on the imprint:

```php
'planet' => ['name' => 'Planet Comics', 'library' => '/srv/comics/Planet Comics', 'gcd_series' => 162],
```

Register an account at comics.org and add it to `config.php`, as `'gcd' => ['user' => ..., 'password' => ...]`.
Without one the GCD allows only 30 requests an hour, which is about 30 new issues; with one, 2,000 a day. Each issue
is fetched once and kept under `{data}/gcd`. If the limit runs out mid-scan, the issues left are scanned on the
next run.

Only "comic story" sequences are used; covers, adverts and text stories are left out. Issue numbers are matched to
the GCD's issue numbers as printed, so a series the GCD numbers differently needs an `issues.txt` (see
[scanning.md](scanning.md)) or a contents file instead.

The GCD's data is licensed [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/). The issue page credits it
under the expected contents. Keep that credit if you change the templates.

## The issue's own contents page

Many anthologies print their own contents near the front: "IN THIS ISSUE", then one heading per story. When no
contents source knows an issue (or none is set), the scanner reads that page and uses it as the issue's contents
list. It reads two layouts:

- one heading per story, `SERIES // TITLE`, in capitals. A series the site already has is spelt the site's way; an
  unknown one is kept as printed.
- a series name in capitals over each blurb, with no titles. Here only series the site already has are taken, so
  words like "COVER ART" are not mistaken for stories.

It looks at the first six pages for a heading in capitals: `IN THIS ISSUE` or `CONTENTS`, spaced-out lettering
included. If your title's contents page says something else, give its headings per imprint:

```php
'list_headings' => ['THIS WEEK', 'ALSO INSIDE'],
```

Contents pages often print a shorter or older name than your contents source uses ("PATROL" for Star Patrol
Adventures). Issues that have both a contents page and a contents source teach the scanner these names. A name on
the page that matched nothing is paired with the one expected series nothing else matched, if the two share a word
or read alike. Once two issues agree on a pairing, it is used for the issues that only have the page. The pairings
are kept per issue in `{index}/list_aliases.json`, and a rescan of an issue replaces that issue's pairings.

Some titles print a one-panel strip on another page, often the contents page. Left alone, the scanner gives it a page
of its own and takes that page from another story. Name such series per imprint:

```php
'panel_stories' => ['Robot Life'],
```

Such a story goes on the page that prints its name, or else on the issue's contents page among the first six pages.
It only takes a page that no other story has. If neither page is found it is left out, and it is not flagged as
missing. Any pages the first cut gave it, such as a next-issue preview or a house ad, become non-story pages and are
not flagged.

An issue named this way is flagged "story names read from the issue's own contents page: check them". The review
queue counts it as minor, so one tap on Looks right confirms it. The flag clears once every story page has been set
by hand.

## Combining sources

`Combined` trusts its first source and fills gaps from the others: page counts the first leaves out, and stories it
doesn't list at all (added as optional, so they are placed when found but never reported missing).
Sources often name one story differently ("Savage" and "Bill Savage", "Book II" and "Book 2"), so a story a later
source adds is dropped when its name is close to, or shares a distinctive word with, one the first source lists:
otherwise the two entries would compete for the same pages.

```php
'contents' => new ComicReader\Contents\Combined(
    new ComicReader\Contents\JsonFile(__DIR__ . '/contents/planet.json'),
    new ComicReader\Contents\Gcd(162, '/var/lib/comicreader/gcd'),
),
```

## JSON

An object keyed by issue number. Each issue is a list of stories in printed order:

```json
{
  "1": [
    {"series": "Star Patrol", "title": "The Lost Moon", "part": 1, "pages": 8, "creators": ["Ann Example"]},
    {"series": "Jungle Girl", "title": "River of Fire", "part": 1, "pages": 6}
  ],
  "2": [
    {"series": "Star Patrol", "title": "The Lost Moon", "part": 2, "pages": 7}
  ]
}
```

## CSV

One row per story per issue, with a header row. Lists are separated with `;`.

```
issue,series,title,part,pages,creators
1,Star Patrol,The Lost Moon,1,8,Ann Example;Bob Example
1,Jungle Girl,River of Fire,1,6,
```

Use `new ComicReader\Contents\CsvFile(...)`.

## Fields

| Field | |
|---|---|
| `series` | Required. The strip or feature: stories of one series are listed together on the site |
| `title` | The story's title. Leave it empty for a series whose episodes have no titles of their own |
| `part` | Its episode number in this issue |
| `pages` | Pages it fills in this issue. The scanner leans on this, so give it when you know it |
| `creators` | Names that appear in its credits, which help the scanner find its first page |
| `code` | A short fixed key for the series, if names vary between issues |
| `first`, `last`, `episodes`, `skip` | The story's whole run: first and last issue, episode count, issues between them it skips. Used to show which episodes are missing from the library, and to work out `part` when it isn't given |

## Writing a plug-in

A contents source is any class that implements `ComicReader\Contents\Source`:

```php
interface Source
{
    /** @return list<Story>|null null when this source knows nothing about the issue */
    public function stories(int $number): ?array;
}
```

Put it in `plugins/` in the namespace `ComicReader\Plugins` and it loads by itself. For example, contents kept in
another SQLite database:

```php
<?php

declare(strict_types=1);

namespace ComicReader\Plugins;

use ComicReader\Contents\Source;
use ComicReader\Contents\Story;

final class Catalogue implements Source
{
    private \PDO $db;

    public function __construct(string $path)
    {
        $this->db = new \PDO("sqlite:$path", options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    public function stories(int $number): ?array
    {
        $rows = $this->db->prepare('SELECT series, title, part, pages FROM contents WHERE issue = ? ORDER BY position');
        $rows->execute([$number]);
        $stories = array_map(Story::fromArray(...), $rows->fetchAll(\PDO::FETCH_ASSOC));
        return $stories ?: null;
    }
}
```

```php
'contents' => new ComicReader\Plugins\Catalogue('/srv/catalogue.sqlite'),
```

Return `null` for an issue you know nothing about, rather than an empty list: an empty list says the issue holds no
stories at all.

`plugins/Barney.php` is a fuller example. It reads prog pages saved from Barney, the fan-run 2000 AD database, where
each story is listed with its whole run ("6 episodes (Progs 200 to 221) 93 pages"), and works out the episode
number and page count for the prog being scanned. It also repairs names that were saved with the wrong text
encoding, a common problem with older web pages.
