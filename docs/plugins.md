# Contents lists and plug-ins

A contents list tells the scanner what an issue must contain: which stories, in which order, and the length of each.
A contents source is the plug-in or file that gives the contents lists. Contents lists are optional. But for
anthologies, they change a scan that is mostly correct into a scan that is almost always correct. Set one contents
source for each imprint in `config.php`:

```php
'contents' => new ComicReader\Contents\JsonFile(__DIR__ . '/contents/planet.json'),
```

## The Grand Comics Database

[The GCD](https://www.comics.org) indexes many comics sequence by sequence, with page counts and credits. If your
title is in the GCD, it is the easiest contents source to use:

1. Find the series on comics.org.
2. Take the number from its address (`https://www.comics.org/series/162/` is 162).
3. Set the number on the imprint:

```php
'planet' => ['name' => 'Planet Comics', 'library' => '/srv/comics/Planet Comics', 'gcd_series' => 162],
```

Register an account at comics.org. Then add it to `config.php` as `'gcd' => ['user' => ..., 'password' => ...]`.
Without an account, the GCD allows only 30 requests an hour, which is about 30 new issues. With an account, it allows
2,000 a day. The app gets each issue once and keeps it in `{data}/gcd`. If the limit runs out during a scan, the
scanner scans the remaining issues on the next run.

The scanner uses only "comic story" sequences. It ignores covers, adverts and text stories. It matches issue numbers
to the GCD's issue numbers as printed. If the GCD numbers a series differently, use an `issues.txt` (see
[scanning.md](scanning.md)) or a contents file.

The GCD's data has the licence [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/). The issue page credits
the GCD below the expected contents. Keep that credit if you change the templates.

## The issue's own contents page

Many anthologies print their own contents page near the front: "IN THIS ISSUE", then one heading for each story.
When no contents source knows an issue, or no source is set, the scanner reads that page. It then uses the page as
the contents list of the issue. When a contents source knows the issue, the scanner still reads the page. It adds the
stories that the source does not list to the stored contents, so the story list on the site offers them. It does not
use them to cut the issue. It reads two layouts:

- One heading for each story, `SERIES // TITLE`, in capitals. If the site already has the series, the scanner uses
  the site's spelling. It keeps an unknown series as printed.
- A series name in capitals above each blurb, with no titles. Here the scanner takes only series that the site
  already has. Thus words like "COVER ART" do not become stories.

The scanner looks for a heading in capitals in the first six pages: `IN THIS ISSUE` or `CONTENTS`, also with
spaced-out letters. If the contents page of your title uses different headings, give them for each imprint:

```php
'list_headings' => ['THIS WEEK', 'ALSO INSIDE'],
```

Contents pages often print a shorter or older name than your contents source uses ("PATROL" for Star Patrol
Adventures). Issues that have both a contents page and a contents source teach the scanner these names:

- A name on the page that matches nothing is paired with the one expected series that nothing else matched. This
  happens only if the two names share a word or are spelt similarly.
- When two issues agree on a pairing, the scanner uses it for the issues that have only the page.

The scanner keeps the pairings for each issue in `{index}/list_aliases.json`. A new scan of an issue replaces the
pairings of that issue.

Some titles print a one-panel strip on a different page, often the contents page. Without help, the scanner gives the
strip its own page and takes that page from a different story. Name such series for each imprint:

```php
'panel_stories' => ['Robot Life'],
```

The scanner puts such a story on the page that prints its name. If there is no such page, it uses the contents page
of the issue, in the first six pages. It takes only a page that no other story has. If it finds neither page, it
leaves the story out and does not flag it as missing. Pages that the first cut gave to the story, for example a
next-issue preview or a house advert, become non-story pages without a flag.

The scanner flags an issue named this way: "story names read from the issue's own contents page: check them". The
review queue counts this flag as minor, so one tap on Looks right confirms it. The flag clears when a person has set
every story page by hand.

## Combining sources

`Combined` trusts its first source and fills gaps from the others. It adds page counts that the first source does not
give. It also adds stories that the first source does not list. These stories are optional: the scanner places them
when it finds them, but never reports them as missing.

Sources often give one story different names ("Patrol" and "Star Patrol", "Book II" and "Book 2"). Thus `Combined`
drops a story from a later source when its name is close to a name in the first source, or shares a distinctive word
with it. Otherwise the two entries would compete for the same pages.

```php
'contents' => new ComicReader\Contents\Combined(
    new ComicReader\Contents\JsonFile(__DIR__ . '/contents/planet.json'),
    new ComicReader\Contents\Gcd(162, '/var/lib/comicreader/gcd'),
),
```

## JSON

An object with issue numbers as keys. Each issue is a list of stories in printed order:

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

One row for each story in each issue, with a header row. Separate the items of a list with `;`.

```
issue,series,title,part,pages,creators
1,Star Patrol,The Lost Moon,1,8,Ann Example;Bob Example
1,Jungle Girl,River of Fire,1,6,
```

Use `new ComicReader\Contents\CsvFile(...)`.

## Fields

| Field | |
|---|---|
| `series` | Required. The strip or feature. The site lists the stories of one series together |
| `title` | The story's title. Leave it empty for a series whose episodes have no titles of their own |
| `part` | Its episode number in this issue |
| `pages` | The number of pages it fills in this issue. The scanner relies on this value, so give it when you know it |
| `creators` | Names in its credits. They help the scanner find its first page |
| `code` | A short fixed key for the series, if its name changes between issues |
| `first`, `last`, `episodes`, `skip` | The whole run of the story: first and last issue, episode count, and the issues between them that it skips. The site uses them to show which episodes are missing from the library. The scanner uses them to calculate `part` when you do not give it |

## Writing a plug-in

A contents source is any class that implements `ComicReader\Contents\Source`:

```php
interface Source
{
    /** @return list<Story>|null null when this source knows nothing about the issue */
    public function stories(int $number): ?array;
}
```

Put it in `plugins/`, in the namespace `ComicReader\Plugins`. The app then loads it automatically. For example, this
plug-in reads contents from a different SQLite database:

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

For an issue that you know nothing about, return `null`, not an empty list. An empty list means that the issue has
no stories.

`plugins/Barney.php` is a larger example. It reads issue pages that you saved from a fan-run database. That database
lists each story with its whole run, for example "6 episodes (issues 200 to 221) 93 pages". The plug-in calculates
the episode number and page count for the issue that the scanner is scanning. It also repairs names that were saved
with the wrong text encoding. This is a common problem with older web pages.
