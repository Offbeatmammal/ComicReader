<?php

declare(strict_types=1);

// Self-check. Builds a small library of generated CBZ files in a temp folder, scans it with stand-ins for OCR and
// the model, imports it, then checks the site over HTTP with PHP's built-in server in each sign-in mode.
// Needs PHP with gd, zip and pdo_sqlite; tesseract and Ollama are not used.
//   php tests/run.php

namespace ComicReader;

use ComicReader\Contents\{CsvFile, JsonFile, Story};
use ComicReader\Scan\{Answer, Archive, IssueList, Learned, Logos, Page, PageJudge, Reviewer, Scanner, TextReader, Word};

require dirname(__DIR__) . '/src/bootstrap.php';

$fail = 0;
$check = function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    $fail += (int) !$ok;
};

/** OCR stand-in: the text for each page, keyed by file name, laid out top to bottom. */
final class FakeReader implements TextReader
{
    public function __construct(private array $text) {}

    public function read(string $imagePath, bool $spread): array
    {
        $words = preg_split('/\s+/', trim($this->text[basename($imagePath)] ?? ''), flags: PREG_SPLIT_NO_EMPTY);
        return array_map(fn(int $k, string $w) => new Word($w, round(0.04 + 0.9 * $k / max(count($words), 1), 3), 0.1, 90),
            array_keys($words), $words);
    }
}

/** Model stand-in: a fixed answer per page file name, else "a story page". */
final class FakeJudge implements PageJudge
{
    public int $asked = 0;

    public function __construct(private array $answers, private string $name = 'fake') {}

    public function model(): string
    {
        return $this->name;
    }

    public function look(string $imagePath, string $prompt): Answer
    {
        $this->asked++;
        return Answer::fromArray($this->answers[basename($imagePath)] ?? ['kind' => 'story']);
    }
}

// ---- a library of generated issues ---------------------------------------------------------------------------
$tmp = sys_get_temp_dir() . '/comicreader-test-' . getmypid();
mkdir("$tmp/library/anthology", 0777, true);
mkdir("$tmp/library/serial", 0777, true);
$cbz = function (string $path, array $pages): void {
    $zip = new \ZipArchive();
    $zip->open($path, \ZipArchive::CREATE);
    foreach ($pages as $name) {
        $image = imagecreatetruecolor(700, 1000);
        imagefill($image, 0, 0, imagecolorallocate($image, 240, 240, 230));
        ob_start();
        imagejpeg($image);
        $zip->addFromString($name, (string) ob_get_clean());
    }
    $zip->close();
};
$story = 'POW THE SHIP IS FALLING HOLD ON TIGHT WE ARE GOING DOWN';
$advert = 'Send no money now just mail the coupon today and we will send you the amazing kit by return post. '
    . 'Only a few left in stock so order today and pay the postman on delivery plus a small charge for postage and packing';
$text = [
    'p00.jpg' => 'TEST COMICS 10¢',
    'p01.jpg' => "STAR PATROL THE LOST MOON SCRIPT BY ANN EXAMPLE ART BY BOB EXAMPLE $story",
    'p02.jpg' => $story,
    'p03.jpg' => "$story CONTINUED NEXT ISSUE",
    'p04.jpg' => $advert,
    'p05.jpg' => "JUNGLE GIRL RIVER OF FIRE STORY BY CAL EXAMPLE ART: DEE EXAMPLE $story",
    'p06.jpg' => $story,
    'p07.jpg' => "$story THE END",
    'p08.jpg' => $advert,
];
$cbz("$tmp/library/anthology/Test Comics 001 (1941).cbz", array_keys($text));
$cbz("$tmp/library/anthology/Test Comics 002.cbz", array_keys($text));
$cbz("$tmp/library/serial/Star Patrol - The Lost Moon 01.cbz", ['a.jpg', 'b.jpg', 'c.jpg']);
file_put_contents("$tmp/contents.json", json_encode(['1' => [
    ['series' => 'Star Patrol', 'title' => 'The Lost Moon', 'part' => 1, 'pages' => 3, 'creators' => ['Ann Example', 'Bob Example']],
    ['series' => 'Jungle Girl', 'title' => 'River of Fire', 'part' => 1, 'pages' => 3],
]]));
$cfgFile = "$tmp/config.php";
$writeConfig = fn(string $signIn) => file_put_contents($cfgFile, "<?php\nreturn " . var_export([
    'data' => $tmp, 'sign_in' => $signIn,
    'imprints' => [
        'anthology' => ['name' => 'Test Comics', 'library' => "$tmp/library/anthology"],
        'serial' => ['name' => 'Star Patrol', 'library' => "$tmp/library/serial", 'stories' => 'one'],
    ],
], true) . ";\n");
$writeConfig('accounts');
$config = Config::load($cfgFile);
$anthology = new Imprint('anthology', 'Test Comics', 'Issue', "$tmp/library/anthology", "$tmp/index/anthology",
    contents: new JsonFile("$tmp/contents.json"));
$serial = $config->imprint('serial');

// ---- scanning ---------------------------------------------------------------------------------------------------
$check(Scanner::files($anthology) === [1 => 'Test Comics 001 (1941).cbz', 2 => 'Test Comics 002.cbz'],
    'issue numbers come from file names, ignoring years in brackets');
$check(Scanner::numberOf('Title 12b - Annual 2002.cbz') === Numbering::EXTRA + 12 && Scanner::numberOf('Title 12.cbz') === 12
    && Numbering::format('Issue', Numbering::EXTRA + 12) === '12b' && Numbering::candidates('Issue', '12b') === [Numbering::EXTRA + 12]
    && Numbering::seq(12) < Numbering::seq(Numbering::EXTRA + 12) && Numbering::seq(Numbering::EXTRA + 12) < Numbering::seq(13),
    'an annual numbered "12b" is its own issue, read between 12 and 13');
$check(Scanner::numberOf('Vol 3 #012.cbz', 'volume') === 3012 && Scanner::numberOf('Title v2 05.cbr', 'volume') === 2005,
    'volume numbering reads "v2 05" as 2005');
$named = Scanner::storyFromName('Star Patrol - The Lost Moon 01.cbz');
$check($named->series === 'Star Patrol' && $named->title === 'The Lost Moon', 'a single-story run is named from its files');
$check(Scanner::storyFromName('iron-fist_2008 03.cbz')->series === 'Iron Fist', 'lower-case file names are tidied');

$judge = new FakeJudge(['p01.jpg' => ['kind' => 'story', 'starts_story' => true, 'series' => 'Star Patrol', 'title' => 'The Lost Moon'],
    'p05.jpg' => ['kind' => 'story', 'starts_story' => true, 'series' => 'Jungle Girl', 'title' => 'River of Fire'],
    'p04.jpg' => ['kind' => 'ad'], 'p08.jpg' => ['kind' => 'ad']]);
$scanner = new Scanner($anthology, new Archive(), new FakeReader($text), $judge, 'Prompt. {{stories}}');
$result = $scanner->run();
$check($result['scanned'] === 2 && !$result['errors'], 'two issues scanned without errors');
$one = json_decode((string) file_get_contents("$tmp/index/anthology/issues/0001.json"), true);
$kinds = implode(' ', array_map(fn(array $p) => $p['series_code'] ?? $p['kind'], $one['pages']));
$check($kinds === 'cover STARPATROL STARPATROL STARPATROL nonstory JUNGLEGIRL JUNGLEGIRL JUNGLEGIRL nonstory',
    "issue 1 splits into its two stories, advert pages left out ($kinds)");
$check($one['status'] === 'auto' && $one['flags'] === [], 'issue 1 needs no review: ' . json_encode($one['flags']));
$check(is_file("$tmp/index/anthology/thumbs/0001/000.jpg"), 'thumbnails are written');
$two = json_decode((string) file_get_contents("$tmp/index/anthology/issues/0002.json"), true);
$names = array_values(array_unique(array_filter(array_column($two['pages'], 'series'))));
$check($names === ['Star Patrol', 'Jungle Girl'] && $two['pages'][1]['source'] === 'guess',
    'with no contents list, the model names the stories (as guesses): ' . json_encode($names));
$asked = $judge->asked;
$check($scanner->run()['unchanged'] === 2 && $judge->asked === $asked, 'unchanged issues are skipped and nothing is asked again');
$scanner->run(force: true);
$check($judge->asked === $asked, 'a forced re-scan reuses the cached answers');

// a spread scanned again as its two halves: the halves are marked, so they don't count and the site hides them
mkdir("$tmp/library/halves", 0777, true);
$jpeg = function (int $w, int $h, callable $draw): string {
    $image = imagecreatetruecolor($w, $h);
    imagefill($image, 0, 0, imagecolorallocate($image, 240, 240, 230));
    $draw($image);
    ob_start();
    imagejpeg($image);
    return (string) ob_get_clean();
};
$leftArt = fn($im, int $dx = 0) => imagefilledrectangle($im, $dx + 50, 100, $dx + 400, 600, imagecolorallocate($im, 20, 20, 20));
$rightArt = fn($im, int $dx = 0) => imagefilledellipse($im, $dx + 350, 700, 500, 400, imagecolorallocate($im, 200, 30, 30));
$zip = new \ZipArchive();
$zip->open("$tmp/library/halves/Test Comics 003.cbz", \ZipArchive::CREATE);
$zip->addFromString('p0.jpg', $jpeg(700, 1000, fn($im) => null));
$zip->addFromString('p1.jpg', $jpeg(1400, 1000, function ($im) use ($leftArt, $rightArt) { $leftArt($im); $rightArt($im, 700); }));
$zip->addFromString('p2.jpg', $jpeg(700, 1000, $leftArt));
$zip->addFromString('p3.jpg', $jpeg(700, 1000, $rightArt));
$zip->addFromString('p4.jpg', $jpeg(700, 1000, $leftArt)); // like the left half, but no spread before it
$zip->close();
// a spread with its halves around it (the spread between them), and one scanned only as halves with its middle between
$crop = function (\GdImage $src, int $x, int $w, int $y = 0, ?int $h = null): string {
    $h ??= imagesy($src) - $y;
    $out = imagecreatetruecolor($w, $h);
    imagecopy($out, $src, 0, 0, $x, $y, $w, $h);
    ob_start();
    imagejpeg($out);
    return (string) ob_get_clean();
};
mt_srand(7);
$art = imagecreatetruecolor(1400, 1000);
for ($y = 0; $y < 1000; $y += 25) { // bands of ink running across the seam, with stripes for detail
    imagefilledrectangle($art, 0, $y, 1399, $y + 24, imagecolorallocate($art, $g = mt_rand(0, 255), $g, (int) ($g / 2)));
    imageline($art, mt_rand(0, 1399), $y, mt_rand(0, 1399), $y + 24, imagecolorallocate($art, 255 - $g, 255 - $g, 255 - $g));
}
$whole = $crop($art, 0, 1400);
$zip = new \ZipArchive();
$zip->open("$tmp/library/halves/Test Comics 004.cbz", \ZipArchive::CREATE);
$zip->addFromString('p0.jpg', $jpeg(700, 1000, fn($im) => null));
$zip->addFromString('p1.jpg', $crop($art, 0, 700));
$zip->addFromString('p2.jpg', $crop($art, 500, 400, 250, 500)); // a smaller scan of the middle
$zip->addFromString('p3.jpg', $crop($art, 700, 700));
$zip->addFromString('p4.jpg', $jpeg(700, 1000, fn($im) => null));
$zip->addFromString('p5.jpg', $crop($art, 0, 700));
$zip->addFromString('p6.jpg', $whole);
$zip->addFromString('p7.jpg', $crop($art, 700, 700));
$zip->close();
$halves = new Imprint('halves', 'Test Comics', 'Issue', "$tmp/library/halves", "$tmp/index/halves");
(new Scanner($halves, new Archive(), new FakeReader([]), null, 'Prompt.'))->run();
$h = json_decode((string) file_get_contents("$tmp/index/halves/issues/0003.json"), true);
$check(array_map(fn(array $p) => $p['half_of'] ?? null, $h['pages']) === [null, null, 1, 1, null]
    && $h['pages'][2]['kind'] === $h['pages'][1]['kind'], 'a spread repeated as two pages: the halves ride with the spread');
$h4 = json_decode((string) file_get_contents("$tmp/index/halves/issues/0004.json"), true);
$check(array_map(fn(array $p) => $p['half_of'] ?? null, $h4['pages']) === [null, null, 1, 1, null, 6, null, 6]
    && ($h4['pages'][1]['pair'] ?? null) === 3 && $h4['pages'][1]['spread'] === true,
    'a spread scanned only as halves (its middle between) is joined; a spread between its own halves hides them: '
    . json_encode(array_map(fn(array $p) => [$p['half_of'] ?? null, $p['pair'] ?? null], $h4['pages'])));

// a fallback model is asked only about what the first one left: here the first sees no story starts at all
$blind = new FakeJudge(['p01.jpg' => ['kind' => 'story'], 'p05.jpg' => ['kind' => 'story']], 'small');
$cloud = new FakeJudge(['p01.jpg' => ['kind' => 'story', 'starts_story' => true, 'series' => 'Star Patrol', 'title' => 'The Lost Moon'],
    'p05.jpg' => ['kind' => 'story', 'starts_story' => true, 'series' => 'Jungle Girl', 'title' => 'River of Fire']], 'cloud');
$fb = new Imprint('fb', 'Test Comics', 'Issue', "$tmp/library/anthology", "$tmp/index/fb", contents: new JsonFile("$tmp/contents.json"));
(new Scanner($fb, new Archive(), new FakeReader($text), $blind, 'Prompt. {{stories}}', fallback: $cloud))->run(only: [2]);
$fbTwo = json_decode((string) file_get_contents("$tmp/index/fb/issues/0002.json"), true);
$check($blind->asked > 0 && $cloud->asked > 0 && $cloud->asked <= $blind->asked
    // the run's end moves with what the first model read at the run's edges (Reviewer::edges())
    && preg_grep('/^unknown story at pages 1-\d+: settled by cloud$/', $fbTwo['notes']) && $fbTwo['pages'][1]['series'] === 'Star Patrol',
    'the fallback model settles what the first could not, and is asked no more than it');

$check((new Scanner($serial, new Archive(), new FakeReader([])))->run()['scanned'] === 1, 'a single-story run scans');
$serialIssue = json_decode((string) file_get_contents("$tmp/index/serial/issues/0001.json"), true);
$check(array_column($serialIssue['pages'], 'kind') === ['cover', 'story', 'story'] && $serialIssue['pages'][1]['arc'] === 'The Lost Moon',
    'each issue of a single-story run is one episode of its story');

// the model can't be reached: flags stay, and the issue is scanned again next time
$down = new class implements PageJudge {
    public function model(): string { return 'down'; }
    public function look(string $imagePath, string $prompt): Answer { throw new \RuntimeException('connection refused'); }
};
$result = ['groups' => [], 'flags' => ['weak boundaries at pages 1-3'], 'notes' => []];
$reviewer = new Reviewer($down, '{{stories}}', "$tmp/down.json");
$reviewer->review([new Scan\Page(1, 'p01.jpg', 700, 1000, false)], [], $result, $tmp);
$check($reviewer->stopped && $result['flags'] === ['weak boundaries at pages 1-3'], 'an unreachable model leaves the flags in place');
// two stories printed in the other order from the contents list: the model's reading of the titles swaps them
$swap = [new Scan\Page(1, 'p01.jpg', 700, 1000, false), new Scan\Page(2, 'p02.jpg', 700, 1000, false),
    new Scan\Page(3, 'p05.jpg', 700, 1000, false), new Scan\Page(4, 'p06.jpg', 700, 1000, false), new Scan\Page(5, 'p07.jpg', 700, 1000, false)];
foreach ($swap as $k => $p) {
    [$p->kind, $p->group, $p->story] = ['story', $k < 2 ? 0 : 1, $k < 2 ? 1 : 0];
}
$expected = [new Story('Star Patrol', 'The Lost Moon', pages: 2), new Story('Jungle Girl', 'River of Fire', pages: 4)];
$result = ['groups' => [['pages' => [1, 2], 'story' => 1, 'episode' => null], ['pages' => [3, 4, 5], 'story' => 0, 'episode' => null]],
    'flags' => ['weak boundaries at pages 1-2', 'JUNGLEGIRL has 2p, expected ~4'], 'notes' => []];
(new Reviewer(new FakeJudge(['p01.jpg' => ['kind' => 'story', 'starts_story' => true, 'series' => 'Star Patrol']]),
    '{{stories}}', "$tmp/swap.json"))->review($swap, $expected, $result, $tmp);
$check(array_column($result['groups'], 'story') === [0, 1] && $swap[2]->story === 1 && $result['flags'] === [],
    'runs swap stories when the model reads the other title: ' . json_encode($result['flags']));
// the model's answers as evidence: a second cut follows the starts it read, wherever the contents list put them
$cutPages = array_map(fn(int $i) => new Scan\Page($i, sprintf('p%02d.jpg', $i), 700, 1000, false), range(0, 6));
Scan\Features::measure($cutPages, $expected);
$cut = fn(array $reads) => implode(' ', array_map(fn(array $g) => $g['story'] . ':' . implode(',', $g['pages']),
    (new Scan\Segmenter($cutPages, $expected, 1, $reads))->segment()['groups']));
$reads = [1 => new Answer('story', true, 'Jungle Girl'), 2 => new Answer('story'), 5 => new Answer('story', true, 'STAR PATROL'),
    6 => new Answer('story')];
$check($cut([]) === '0:1,2 1:3,4,5,6' && $cut($reads) === '1:1,2,3,4 0:5,6',
    'model reads re-cut an issue printed in another order: ' . $cut($reads));
// a page showing a checked story's logo starts that story there, or on the page before (a splash page)
$logoPages = array_map(fn(int $i) => new Scan\Page($i, sprintf('p%02d.jpg', $i), 700, 1000, false), range(0, 6));
Scan\Features::measure($logoPages, $expected);
$logoCut = fn(array $logos) => array_values(array_filter((new Scan\Segmenter($logoPages, $expected, 1, [], [], [], $logos))
    ->segment()['groups'], fn(array $g) => $g['story'] === 1))[0]['pages'][0] ?? null;
$check($logoCut([]) === 3 && in_array($logoCut([5 => 'JUNGLEGIRL']), [4, 5], true),
    'a logo moves its story\'s start to its page or the page before: ' . $logoCut([5 => 'JUNGLEGIRL']));
// trusted answers: a page read as an advert leaves its run, and the move is flagged minor
$adCut = (new Scan\Segmenter($cutPages, $expected, 1, [4 => new Answer('ad')]))->segment();
$check($cutPages[4]->kind !== 'story' && in_array("page 4 set from the model's read as an advert", $adCut['flags'], true)
    && Review::kindOf($adCut['flags'][0]) === 'model' && Review::inGroup('minor', ['model']),
    'a story page read as an advert leaves its story, flagged minor: ' . json_encode($adCut['flags']));
// a back cover (a cover read in the last two pages) leaves the last story, and a story never resumes after another
$backCut = (new Scan\Segmenter($cutPages, $expected, 1, [6 => new Answer('cover')]))->segment();
$check($cutPages[6]->kind !== 'story' && in_array("page 6 set from the model's read as a back cover", $backCut['flags'], true),
    'a page read as a cover in an issue\'s last two pages leaves the story: ' . json_encode($backCut['flags']));
$around = [new Story('Star Patrol', 'The Lost Moon', pages: 4), new Story('Jungle Girl', 'River of Fire', pages: 2)];
$aroundReads = [1 => new Answer('story', true, 'Star Patrol'), 2 => new Answer('story'), 3 => new Answer('story', true, 'Jungle Girl'),
    4 => new Answer('story'), 5 => new Answer('story'), 6 => new Answer('story')];
$aroundCut = (new Scan\Segmenter($cutPages, $around, 1, $aroundReads))->segment();
$parts = implode(' ', array_map(fn(array $g) => $g['story'] . ':' . implode(',', $g['pages']), $aroundCut['groups']));
$check($parts === '0:1,2 1:3,4,5,6',
    'a story does not resume after another: ' . $parts . ' ' . json_encode($aroundCut['flags']));
// a front cover that is also its story's first page: read as a story start, with the next page not read as one
$coverCut = (new Scan\Segmenter($cutPages, $expected, 1, [0 => new Answer('cover', true)]))->segment();
$joined = $cutPages[0]->kind === 'cover' && $cutPages[0]->group !== null && $cutPages[0]->group === $cutPages[1]->group;
(new Scan\Segmenter($cutPages, $expected, 1, [0 => new Answer('cover', true), 1 => new Answer('story', true)]))->segment();
$check($joined && preg_grep('/^the cover is the first page of /', $coverCut['notes']) && $cutPages[0]->group === null,
    'a cover read as a story start joins the story after it, unless that story\'s first page reads as its start');
// a panel story ('panel_stories') gives up whatever run the cut gave it (unflagged): it goes on the first free page it may go on
$panelExpected = [...$expected, new Story('Robot Life', 'Oil Change', pages: 1)];
$letters = new Scan\Page(7, 'p07.jpg', 700, 1000, false, array_map(fn(int $k) => new Word('letters', $k / 400, 0.5, 90), range(1, 300)));
$panelPagesIn = [...$cutPages, $letters]; // a letters page: prose, so the cut leaves it out of every story
Scan\Features::measure($panelPagesIn, $panelExpected);
$panelCut = (new Scan\Segmenter($panelPagesIn, $panelExpected, 1, [], [], [2 => [3, 0, 7]]))->segment();
$panelPages = array_merge(...array_map(fn(array $g) => $g['story'] === 2 ? $g['pages'] : [], $panelCut['groups']));
$check($panelPages === [7] && !array_filter($panelCut['flags'], fn(string $f) => str_contains($f, 'ROBOTLIFE') || str_contains($f, 'dropped')),
    'a panel story goes on a page no other story has, with no length or missing flag: ' . json_encode($panelCut['groups']));
$check(Reviewer::sameStory(new Answer('story', true, 'STAR PATR0L'), new Story('Star Patrol'))
    && !Reviewer::sameStory(new Answer('story', true, 'Jungle Girl'), new Story('Star Patrol')), 'model answers match stories despite misreads');

// ---- contents sources -----------------------------------------------------------------------------------------
file_put_contents("$tmp/contents.csv", "issue,series,title,part,pages,creators\n7,Star Patrol,The Lost Moon,2,6,Ann Example;Bob Example\n7,Jungle Girl,,,,\n");
$csv = (new CsvFile("$tmp/contents.csv"))->stories(7);
$check(count($csv) === 2 && $csv[0]->part === 2 && $csv[0]->creators === ['Ann Example', 'Bob Example'] && $csv[1]->title === '',
    'CSV contents: one row per story, lists split on ;');
$check((new CsvFile("$tmp/contents.csv"))->stories(8) === null, 'an issue the source does not know is null');
$check((new Story('The Spirit of 76!'))->seriesCode() === 'THESPIRITOF76', 'series codes are made from names');
$barney = new Plugins\Barney($tmp);
file_put_contents("$tmp/0005.html", '<h1>CONTENTS</h1><h2><a href="?choice=STARP">Star Patrol</a></h2>'
    . '<p><b>The Lost Moon</b> 4 episodes (Progs 3 to 6) 24 pages<br>Script: Ann Example<br>Art: Bob Example</p>'
    . '<h2><a href="?choice=BR">BrÃ¡n</a></h2><p><b>Time Thief</b> 1 episode (Prog 5) 6 pages</p>');
$b = $barney->stories(5);
$check($b[0]->part === 3 && $b[0]->pages === 6 && $b[0]->creators === ['Example'] && $b[1]->series === 'Brán',
    'Barney plug-in: episode and pages for this prog, credits, and doubly decoded names repaired');

mkdir("$tmp/gcd");
file_put_contents("$tmp/gcd/series-77.json", json_encode(['issue_descriptors' => ['1', '2'],
    'active_issues' => ['https://www.comics.org/api/issue/501/?format=json', 'https://www.comics.org/api/issue/502/?format=json']]));
file_put_contents("$tmp/gcd/issue-502.json", json_encode(['story_set' => [
    ['type' => 'cover', 'feature' => 'Star Patrol', 'title' => '', 'page_count' => '1.000'],
    ['type' => 'comic story', 'feature' => 'Star Patrol', 'title' => 'The Lost Moon', 'page_count' => '7.000',
        'script' => 'Ann Example (signed as AE); ?', 'pencils' => 'Bob Example [as B. Ex]', 'inks' => 'None'],
    ['type' => 'advertisement', 'feature' => '', 'title' => '', 'page_count' => '1.000'],
    ['type' => 'comic story', 'feature' => '', 'title' => 'River of Fire', 'page_count' => '5.500', 'script' => '?'],
]]));
$gcd = (new Contents\Gcd(77, "$tmp/gcd"))->stories(2);
$check(count($gcd) === 2 && $gcd[0]->pages === 7 && $gcd[0]->creators === ['Ann Example', 'Bob Example']
    && $gcd[1]->series === 'River of Fire' && $gcd[1]->pages === 6 && $gcd[0]->source === 'https://www.comics.org/issue/502/',
    'GCD contents: comic stories only, in print order, with page counts and credits');
$check(Contents\Gcd::storyTitle('Planet of the Damned [Chapter One]') === 'Planet of the Damned'
    && Contents\Gcd::storyTitle('Big Robots Part 4') === 'Big Robots' && Contents\Gcd::storyTitle('Max Quirxx (Part 1)') === 'Max Quirxx',
    'GCD titles lose their part numbers, so episodes stay one story');
$check(Contents\Gcd::numberOf('01') === 1 && Contents\Gcd::numberOf('13th May 1978 (1)') === 1
    && Contents\Gcd::numberOf('June 3rd 1978 [4]') === 4 && Contents\Gcd::numberOf('12 [Newsstand]') === 12 && Contents\Gcd::numberOf('Summer 1978') === null, 'GCD issue numbers as the GCD writes them');
$check((new Contents\Gcd(77, "$tmp/gcd"))->stories(3) === null, 'GCD: an issue the series does not have is null');

$both = (new Contents\Combined(new CsvFile("$tmp/contents.csv"), new Contents\Gcd(77, "$tmp/gcd")))->stories(7);
$check($both !== null && count($both) === 2, 'Combined: the first source alone when the second knows nothing');
file_put_contents("$tmp/contents.csv", "issue,series,title\n2,Star Patrol,The Lost Moon\n");
$both = (new Contents\Combined(new CsvFile("$tmp/contents.csv"), new Contents\Gcd(77, "$tmp/gcd")))->stories(2);
$check(count($both) === 2 && $both[0]->pages === 7 && !$both[0]->optional && $both[1]->series === 'River of Fire' && $both[1]->optional,
    'Combined: the second source fills page counts and adds what the first lacks, as optional');
$listed = fn(array $s) => new class($s) implements Contents\Source {
    public function __construct(private array $s) {}
    public function stories(int $number): ?array { return $this->s; }
};
$both = (new Contents\Combined($listed([new Story('Raiders', 'Doomsday 2090'), new Story('T.O.R.Q.0', 'T.O.R.Q. 0 Book 2'),
    new Story('Marshal Kane', 'The Lost Child')]), $listed([new Story('Doomsday 2090!', pages: 5),
    new Story('T.O.R.Q. Zero', 'T.O.R.Q. Zero Book II', pages: 5), new Story('Marshal Kane', 'Another Tale', pages: 6),
    new Story('Captain Zip', pages: 1)])))->stories(1);
$check(array_map(fn(Story $s) => [$s->series, $s->pages, $s->optional], $both) === [['Raiders', 5, false], ['T.O.R.Q.0', 5, false],
    ['Marshal Kane', null, false], ['Captain Zip', 1, true]],
    'Combined: names match across sources (a title as a series, numbers as words); a listed series gets no second entry');
$both = (new Contents\Combined($listed([new Story('Johnny Raven', 'Raiders')]),
    $listed([new Story('Raven', 'Episode 3', pages: 6), new Story('Tin-Men', pages: 5)])))->stories(1);
$check(array_map(fn(Story $s) => $s->series, $both) === ['Johnny Raven', 'Tin-Men'],
    'Combined: a story the first source names differently ("Raven" for "Johnny Raven") gets no second entry');
$both = (new Contents\Combined($listed([new Story('Marshal Kane', 'Ratville')]), $listed([new Story('Marshal Kane', 'Ratville', pages: 15),
    new Story('Marshal Kane', 'Deadtown', pages: 7), new Story('Marshal Kane', 'Deadtown', pages: 6)])))->stories(1);
$check(array_map(fn(Story $s) => [$s->title, $s->pages, $s->optional], $both) === [['Ratville', 15, false], ['Deadtown', 13, true]],
    'Combined: a second story of a listed series is added once the listed one is matched, its parts as one entry');

// ---- import ---------------------------------------------------------------------------------------------------
$pdo = Db::open($config);
$importer = new Importer($pdo);
$first = $importer->run($config);
$check($first['imported'] === 3 && !$first['errors'], "import: {$first['imported']} issues, " . json_encode($first['errors']));
$lib = new Library($pdo);
$arc = Db::one($pdo, "SELECT a.id, a.series_id FROM arc a JOIN series s ON s.id = a.series_id JOIN imprint m ON m.id = s.imprint_id
    WHERE m.code = 'anthology' AND s.code = 'STARPATROL' AND a.title = 'The Lost Moon'");
$arcId = (int) $arc['id'];
$check(array_column(array_filter($lib->arcPages($arcId), fn(array $p) => $p['number'] === 1), 'pos') === [1, 2, 3],
    'the story has pages 1-3 of issue 1 in order');
$p = Db::one($pdo, "SELECT p.id FROM page p JOIN issue i ON i.id = p.issue_id JOIN imprint m ON m.id = i.imprint_id
    WHERE m.code = 'anthology' AND i.number = 1 AND p.pos = 3");
$pdo->prepare("UPDATE page SET kind = 'ad', source = 'manual' WHERE id = ?")->execute([$p['id']]);
$pdo->prepare('DELETE FROM episode_page WHERE page_id = ?')->execute([$p['id']]);
$pdo->exec('UPDATE issue SET src_hash = NULL WHERE number = 1');
$second = $importer->run($config);
$after = Db::one($pdo, 'SELECT p.kind, ep.episode_id FROM page p LEFT JOIN episode_page ep ON ep.page_id = p.id WHERE p.id = ?', [$p['id']]);
$check($second['imported'] === 2 && $after['kind'] === 'ad' && $after['episode_id'] === null, 'a hand edit survives re-import');
$issueOne = (int) Db::one($pdo, "SELECT i.id FROM issue i JOIN imprint m ON m.id = i.imprint_id WHERE m.code = 'anthology' AND number = 1")['id'];
$compare = Review::compare($lib->issue($issueOne), $lib->issuePages($issueOne));
$check($compare[0]['expected'] === 3.0 && $compare[0]['actual'] === 2, 'Check pages compares pages with the contents list');
// a cover that is also its story's first page (index: kind cover with a series) joins that story's episode
$coverSrc = glob("$tmp/index/*/issues/0001.json")[0];
$j = json_decode((string) file_get_contents($coverSrc), true);
$next = $j['pages'][1];
$j['pages'][0] = array_merge($j['pages'][0], ['kind' => 'cover'], array_intersect_key($next, array_flip(['series_code', 'series', 'arc', 'episode', 'group'])));
file_put_contents("$tmp/cover.json", json_encode($j));
$imprintOne = (int) Db::one($pdo, 'SELECT imprint_id FROM issue WHERE id = ?', [$issueOne])['imprint_id'];
$importer->importIssue($imprintOne, "$tmp/cover.json");
$eps = Db::all($pdo, 'SELECT p.pos, p.kind, ep.episode_id FROM page p LEFT JOIN episode_page ep ON ep.page_id = p.id
    WHERE p.issue_id = ? AND p.pos IN (0, 1) ORDER BY p.pos', [$issueOne]);
$check($eps[0]['kind'] === 'cover' && $eps[0]['episode_id'] !== null && $eps[0]['episode_id'] === $eps[1]['episode_id'],
    'a cover with a story is imported as the cover and the first page of that story');
$pdo->exec("UPDATE issue SET src_hash = NULL WHERE id = $issueOne");
$importer->importIssue($imprintOne, $coverSrc);
// a spread the scanner found scanned only as halves (index "pair"): the left page shows both, the right one is hidden
$j = json_decode((string) file_get_contents($coverSrc), true);
$j['pages'][1] += ['pair' => 3];
$j['pages'][1]['spread'] = true;
$j['pages'][2]['half_of'] = $j['pages'][3]['half_of'] = 1;
file_put_contents("$tmp/pair.json", json_encode($j));
$pdo->exec("UPDATE issue SET src_hash = NULL WHERE id = $issueOne");
$importer->importIssue($imprintOne, "$tmp/pair.json");
$pdo->exec("UPDATE issue SET src_hash = NULL WHERE id = $issueOne");
$importer->importIssue($imprintOne, "$tmp/pair.json"); // again: the joined width must not grow
$pp = Db::all($pdo, 'SELECT pos, w, spread, pair_with, hidden, id FROM page WHERE issue_id = ? AND pos IN (1, 2, 3) ORDER BY pos', [$issueOne]);
$check((int) $pp[0]['pair_with'] === (int) $pp[2]['id'] && (int) $pp[0]['spread'] === 1 && (int) $pp[0]['w'] === 2 * (int) $pp[2]['w']
    && (int) $pp[1]['hidden'] === 1 && (int) $pp[2]['hidden'] === 1, 'a split spread the scanner found is joined on import, once');
// hand-set (verified) pages are joined too, unless a person split that spread
$pdo->exec("UPDATE page SET pair_with = NULL, spread = 0, w = {$pp[2]['w']}, source = 'manual' WHERE issue_id = $issueOne");
$pdo->exec("UPDATE issue SET src_hash = NULL WHERE id = $issueOne");
$importer->importIssue($imprintOne, "$tmp/pair.json");
$manualJoined = (int) Db::one($pdo, 'SELECT pair_with FROM page WHERE id = ?', [$pp[0]['id']])['pair_with'] === (int) $pp[2]['id'];
(new Editor($pdo))->apply('unpair', [(int) $pp[0]['id']], [], null);
$pdo->exec("UPDATE issue SET src_hash = NULL WHERE id = $issueOne");
$importer->importIssue($imprintOne, "$tmp/pair.json");
$check($manualJoined && Db::one($pdo, 'SELECT pair_with FROM page WHERE id = ?', [$pp[0]['id']])['pair_with'] === null,
    'a verified issue\'s split spread is joined on import too, but not one a person split');
$pdo->exec("UPDATE page SET source = 'auto' WHERE issue_id = $issueOne");
$pdo->exec("UPDATE page SET pair_with = NULL, hidden = 0, spread = 0, w = {$pp[2]['w']} WHERE issue_id = $issueOne");
$pdo->exec("UPDATE issue SET src_hash = NULL WHERE id = $issueOne");
$importer->importIssue($imprintOne, $coverSrc);
// a page scanned out of order (a story's first page filed last) reads where it is put; pos keeps the scan order
$order = fn(int $issue) => array_map(fn(array $p) => (int) $p['pos'], $lib->issuePages($issueOne));
$before = $order($issueOne);
$lastPage = Db::one($pdo, 'SELECT id, pos FROM page WHERE issue_id = ? AND hidden = 0 ORDER BY pos DESC LIMIT 1', [$issueOne]);
$placeLog = (new Editor($pdo))->apply('place', [(int) $lastPage['id']], ['after' => 2], null);
$moved = $order($issueOne);
$bad = false;
try { (new Editor($pdo))->apply('place', [(int) $lastPage['id']], ['after' => (int) $lastPage['pos'] + 1], null); } catch (\InvalidArgumentException) { $bad = true; }
(new Editor($pdo))->undo($placeLog);
$check(array_slice($moved, 0, 3) === [$before[0], $before[1], (int) $lastPage['pos']] && count($moved) === count($before)
    && $bad && $order($issueOne) === $before, 'a page moved after page 2 reads third, keeps its scan position, and undoes ('
    . json_encode(array_slice($moved, 0, 4)) . ')');
// Second look: a verified issue whose story page now looks like an advert marked nearby goes back to the queue,
// until it is verified again
(new Editor($pdo))->verify([$issueOne], null);
$one = Db::one($pdo, 'SELECT imprint_id FROM issue WHERE id = ?', [$issueOne]);
$src = glob("$tmp/index/*/issues/0001.json");
$j = json_decode((string) file_get_contents($src[0]), true);
$story = array_values(array_filter($j['pages'], fn(array $pg) => $pg['kind'] === 'story'))[0]['i'];
$j['pages'][$story]['seen_ad'] = [3, 30];
file_put_contents("$tmp/second.json", json_encode($j));
$importer->importIssue((int) $one['imprint_id'], "$tmp/second.json");
$again = Db::one($pdo, 'SELECT status, flags FROM issue WHERE id = ?', [$issueOne]);
$check($again['status'] === 'review' && json_decode($again['flags'], true) === ["second look: page $story looks like the advert on page 30 of issue 3"],
    'a verified issue whose story page looks like an advert marked nearby is checked again');
(new Editor($pdo))->verify([$issueOne], null);
$pdo->exec("UPDATE issue SET src_hash = NULL WHERE id = $issueOne");
$importer->importIssue((int) $one['imprint_id'], "$tmp/second.json");
$check(Db::one($pdo, 'SELECT status FROM issue WHERE id = ?', [$issueOne])['status'] === 'verified', 'verified again, it stays verified');

// Rename or merge a story: its pages go to the other, a re-import doesn't bring the old one back, undo does
$byImprint = [];
foreach (Db::all($pdo, 'SELECT a.id, a.title, a.series_id, s.name, s.imprint_id FROM arc a JOIN series s ON s.id = a.series_id
    WHERE EXISTS (SELECT 1 FROM episode e WHERE e.arc_id = a.id) ORDER BY a.id') as $a) {
    $byImprint[$a['imprint_id']][] = $a;
}
[$from, $into] = array_values(array_filter($byImprint, fn(array $l) => count($l) >= 2))[0];
$fromPages = array_column(Db::all($pdo, 'SELECT ep.page_id FROM episode e JOIN episode_page ep ON ep.episode_id = e.id WHERE e.arc_id = ?', [$from['id']]), 'page_id');
[$target, $mergeLog] = (new Editor($pdo))->renameStory((int) $from['id'], $into['name'], $into['title'], null);
$pdo->exec('UPDATE issue SET src_hash = NULL');
$importer->run($config);
$inTarget = fn() => (int) Db::one($pdo, 'SELECT COUNT(*) n FROM episode_page ep JOIN episode e ON e.id = ep.episode_id
    WHERE e.arc_id = ? AND ep.page_id IN (' . implode(',', $fromPages) . ')', [$into['id']])['n'];
$check($target === (int) $into['id'] && $inTarget() === count($fromPages)
    && Db::one($pdo, 'SELECT 1 FROM arc WHERE series_id = ? AND title = ?', [$from['series_id'], $from['title']]) === null,
    'merging a story moves its pages, and a re-import doesn’t bring it back');
(new Editor($pdo))->undo($mergeLog);
$check(Db::one($pdo, 'SELECT title FROM arc WHERE id = ?', [$from['id']])['title'] === $from['title'] && $inTarget() === 0
    && (int) Db::one($pdo, 'SELECT COUNT(*) n FROM arc_alias')['n'] === 0, 'undoing the merge brings the story and its pages back');
[$same, $retitle] = (new Editor($pdo))->renameStory((int) $into['id'], $into['name'], mb_strtoupper($into['title']), null);
$check($same === (int) $into['id'] && Db::one($pdo, 'SELECT title FROM arc WHERE id = ?', [$same])['title'] === mb_strtoupper($into['title']),
    'a new spelling of the same name renames the story in place');
(new Editor($pdo))->undo($retitle);

// a page marked as a scanner page is hidden from reading; undo shows it again
$sp = (int) Db::one($pdo, "SELECT id FROM page WHERE hidden = 0 AND kind = 'story' LIMIT 1")['id'];
$spLog = (new Editor($pdo))->apply('kind', [$sp], ['kind' => 'scanner'], null);
$hiddenNow = (int) Db::one($pdo, 'SELECT hidden FROM page WHERE id = ?', [$sp])['hidden'];
(new Editor($pdo))->undo($spLog);
$check($hiddenNow === 1 && (int) Db::one($pdo, 'SELECT hidden FROM page WHERE id = ?', [$sp])['hidden'] === 0,
    'a scanner page is hidden from reading, and undo shows it again');

// ---- accounts ---------------------------------------------------------------------------------------------------
$accounts = new Accounts($pdo);
$pw = 'Http!test1';
$anthologyId = (int) Db::one($pdo, "SELECT id FROM imprint WHERE code = 'anthology'")['id'];
$boss = $accounts->ensure('boss', true);
$accounts->setPassword((int) $boss['id'], $pw, false);
$mkUser = function (string $name, bool $titles, bool $edit) use ($accounts, $pdo, $pw, $anthologyId): void {
    $id = $accounts->create($name, $pw, false, $titles ? [$anthologyId] : []);
    $accounts->setAccess($id, false, $titles ? [$anthologyId] : [], $edit);
    $pdo->exec("UPDATE account SET must_change = 0 WHERE id = $id");
};
$mkUser('viewer', false, false);
$mkUser('reader', true, false);
try {
    $accounts->create('weak', 'short', false, []);
    $check(false, 'weak passwords are refused');
} catch (\InvalidArgumentException) {
    $check(true, 'weak passwords are refused');
}
$accounts->delete((int) $boss['id']);
$check($accounts->byName('boss') !== null, 'the superuser cannot be deleted');

// ---- the site over HTTP ------------------------------------------------------------------------------------------
$port = 18000 + getmypid() % 1000;
$serve = function () use ($port, $cfgFile) {
    $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', 'public', 'public/index.php'],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, dirname(__DIR__), ['CR_CONFIG' => $cfgFile] + getenv());
    usleep(400_000);
    return $server;
};
// Ollama's cloud API: the key goes in a header and the model loses its local "-cloud" tag
file_put_contents("$tmp/fake-ollama.php", '<?php $in = json_decode(file_get_contents("php://input"), true);
echo json_encode(["response" => "Here: " . json_encode(["kind" => "story", "series" => $in["model"],
    "title" => $_SERVER["HTTP_AUTHORIZATION"] ?? ""])]);');
imagejpeg(imagecreatetruecolor(20, 30), "$tmp/page.jpg");
$fake = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . ($port + 1), "$tmp/fake-ollama.php"],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
usleep(400_000);
$answer = (new Scan\Ollama('http://127.0.0.1:' . ($port + 1) . '/ollama.com', 'glm-5.3-flash:cloud', 10, apiKey: 'k3y'))
    ->look("$tmp/page.jpg", 'What is it?');
proc_terminate($fake);
$check($answer->series === 'glm-5.3-flash' && $answer->title === 'Bearer k3y' && $answer->kind === 'story',
    'the cloud API gets the key and the bare model name; JSON wrapped in words is still read');

/** @return array{0: int, 1: string, 2: string} status, Location header, body */
$http = function (string $method, string $path, array $form = [], array &$jar = [], array $extra = []) use ($port): array {
    $headers = ['Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($jar), $jar)), ...$extra];
    if ($method === 'POST') {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    $body = @file_get_contents("http://127.0.0.1:$port$path", false, stream_context_create(['http' => [
        'method' => $method, 'header' => $headers, 'content' => http_build_query($form),
        'follow_location' => 0, 'ignore_errors' => true]]));
    $status = 0;
    $location = '';
    foreach (http_get_last_response_headers() ?? [] as $h) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) {
            $status = (int) $m[1];
        } elseif (preg_match('/^Location: (.*)$/i', $h, $m)) {
            $location = trim($m[1]);
        } elseif (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $h, $m)) {
            $jar[$m[1]] = $m[2];
        }
    }
    return [$status, $location, (string) $body];
};
$csrfOf = fn(string $html) => preg_match('/name="csrf" value="([0-9a-f]+)"/', $html, $m) ? $m[1] : '';
$signIn = function (string $user, string $next = '/') use ($http, $csrfOf, $pw): array {
    $jar = [];
    [, , $html] = $http('GET', '/login', [], $jar);
    [$status, $location] = $http('POST', '/login?' . http_build_query(['next' => $next]),
        ['csrf' => $csrfOf($html), 'username' => $user, 'password' => $pw], $jar);
    return [$jar, $status, $location];
};

$server = $serve();
$pageId = (int) $lib->arcPages($arcId)[0]['id'];
$anon = [];
[$s, $loc] = $http('GET', '/i/anthology', [], $anon);
$check($s === 303 && str_starts_with($loc, '/login?next='), "signed out: pages send you to sign in ($s)");
$check($http('GET', "/img/thumb/$pageId", [], $anon)[0] === 403, 'signed out: images refused');
[, $s, $loc] = $signIn('reader', '/\\evil.example');
$check($s === 303 && $loc === '/', "sign-in never sends you to another site (went to $loc)");
[$viewer] = $signIn('viewer');
$check($http('GET', '/i/anthology', [], $viewer)[0] === 404 && $http('GET', "/img/thumb/$pageId", [], $viewer)[0] === 404
    && $http('GET', "/read/arc/$arcId/1", [], $viewer)[0] === 404, 'an account without the imprint gets 404 for it');
[$reader] = $signIn('ReAdEr');
// "Story pages only" in an issue read: covers and story pages, remembered; a place on an advert moves on to the next kept page
$readPages = function (string $url) use ($http, $reader): array {
    [, , $html] = $http('GET', $url, [], $reader);
    preg_match('#id="arc-data">(.*?)</script>#s', $html, $m);
    return [json_decode($m[1] ?? 'null', true)['pages'] ?? [], $html];
};
$other = Db::one($pdo, "SELECT id FROM page WHERE issue_id = ? AND kind NOT IN ('cover', 'story') AND hidden = 0 AND missing = 0 ORDER BY at LIMIT 1", [$issueOne]);
$allPages = $readPages("/read/issue/" . $issueOne . "/1")[0];
[$s, $loc] = $http('GET', "/read/issue/" . $issueOne . "/?at={$other['id']}&stories=1", [], $reader);
[$kept, $soHtml] = $readPages($loc);
$keptKinds = array_unique(array_column(Db::all($pdo, 'SELECT kind FROM page WHERE id IN (' . implode(',', array_column($kept, 'id') ?: [0]) . ')'), 'kind'));
$stillOn = count($readPages("/read/issue/" . $issueOne . "/1")[0]) === count($kept);
$http('GET', "/read/issue/" . $issueOne . "/?at={$kept[0]['id']}&stories=0", [], $reader);
$check($s === 303 && count($kept) < count($allPages) && !array_diff($keptKinds, ['cover', 'story']) && $stillOn
    && str_contains($soHtml, 'Show every page') && count($readPages("/read/issue/" . $issueOne . "/1")[0]) === count($allPages),
    'Story pages only leaves out other pages, is remembered, and switches back (' . count($kept) . ' of ' . count($allPages) . ')');
[$s, , $html] = $http('GET', '/i/anthology?view=series', [], $reader);
$check($s === 200 && str_contains($html, 'Star Patrol') && !str_contains($html, 'href="/review"'), 'a reader sees the series, not the review queue');
[$s, , $img] = $http('GET', "/img/thumb/$pageId", [], $reader);
$check($s === 200 && str_starts_with($img, "\xFF\xD8"), 'a reader gets thumbnails');
// A sharper copy of a page from another edition (page_alt) shows in its place; More offers the original scans
$copy = (int) Db::one($pdo, 'SELECT id FROM page WHERE id <> ? LIMIT 1', [$pageId])['id'];
$pdo->prepare('INSERT INTO page_alt (page_id, alt_id, score) VALUES (?, ?, 1)')->execute([$pageId, $copy]);
[, , $html] = $http('GET', "/read/arc/$arcId/1", [], $reader);
$check(str_contains($html, "<img id=\"page\" src=\"/img/page/$copy?") && str_contains($html, "\"alt\":{\"id\":$copy,")
    && str_contains($html, 'id="originals"'), 'a page with a sharper copy elsewhere shows that copy, with a switch back to the original');
$pdo->exec('DELETE FROM page_alt');
// two halves of a spread scanned apart read as one spread: the left page shows both, the right one is hidden
[$half1, $half2] = Db::all($pdo, 'SELECT id, w FROM page WHERE issue_id = (SELECT issue_id FROM page WHERE id = ?) ORDER BY pos LIMIT 2 OFFSET 1', [$pageId]);
$pairLog = (new Editor($pdo))->apply('pair', [(int) $half2['id'], (int) $half1['id']], [], null);
$joined = Db::one($pdo, 'SELECT w, spread, pair_with FROM page WHERE id = ?', [$half1['id']]);
[$s, , $img] = $http('GET', "/img/page/{$half1['id']}", [], $reader);
$size = getimagesizefromstring($img);
$check($s === 200 && $size !== false && $size[0] === 2 * $size[1] * 700 / 1000 && (int) $joined['spread'] === 1
    && (int) $joined['pair_with'] === (int) $half2['id'] && (int) $joined['w'] === 2 * (int) $half1['w']
    && (int) Db::one($pdo, 'SELECT hidden FROM page WHERE id = ?', [$half2['id']])['hidden'] === 1,
    'two pages joined as a spread read as one wide page, the right half hidden (' . json_encode($size ? [$size[0], $size[1]] : null) . ')');
$split = (new Editor($pdo))->apply('unpair', [(int) $half2['id']], [], null);
$apart = Db::all($pdo, 'SELECT w, spread, pair_with, hidden FROM page WHERE id IN (?, ?) ORDER BY pos', [$half1['id'], $half2['id']]);
(new Editor($pdo))->undo($split);
$back = Db::one($pdo, 'SELECT pair_with FROM page WHERE id = ?', [$half1['id']])['pair_with'];
(new Editor($pdo))->undo($pairLog);
$check((int) $apart[0]['w'] === (int) $half1['w'] && $apart[0]['pair_with'] === null && (int) $apart[1]['hidden'] === 0
    && (int) $back === (int) $half2['id'] && Db::one($pdo, 'SELECT pair_with FROM page WHERE id = ?', [$half1['id']])['pair_with'] === null,
    'splitting a joined spread (from either half) gives two pages again, and both edits undo');
$csrf = $csrfOf($http('GET', '/account', [], $reader)[2]);
$http('POST', '/bookmark', ['csrf' => $csrf, 'base' => "/read/arc/$arcId/", 'title' => 'The Lost Moon', 'page' => 2, 'total' => 3,
    'label' => 'Issue 1 · Ep 1'], $reader);
$check(str_contains($http('GET', '/', [], $reader)[2], 'Issue 1 · Ep 1'), 'Continue reading shows where you are');
[$boss] = $signIn('boss');
[$s, , $html] = $http('GET', '/status', [], $boss);
$check($s === 200 && str_contains($html, 'Test Comics'), 'the superuser sees the Status page');
$check($http('GET', '/status', [], $reader)[0] === 404, 'readers do not');
[$s, , $html] = $http('GET', '/review?i=anthology&sort=number', [], $boss);
[, , $none] = $http('GET', '/review?i=nosuch', [], $boss);
$check($s === 200 && str_contains($none, 'Nothing to review here.'), 'the review queue filters by imprint (an unknown one is empty)');
$http('POST', '/status/scan', ['csrf' => $csrf], $reader);
$check(!is_file("$tmp/scan-now"), 'readers cannot ask for a scan');
$http('POST', '/status/scan', ['csrf' => $csrfOf($html)], $boss);
$check(is_file("$tmp/scan-now") && str_contains($http('GET', '/status', [], $boss)[2], 'Scan requested'),
    'Scan now leaves a request for the nightly job, shown on the Status page');
unlink("$tmp/scan-now");
file_put_contents("$tmp/nightly.json", json_encode(['started' => time(), 'updated' => time(), 'step' => 'scanning', 'status' => 0, 'finished' => null]));
$http('POST', '/status/scan', ['csrf' => $csrfOf($html)], $boss);
$html = $http('GET', '/status', [], $boss)[2];
$check(!is_file("$tmp/scan-now") && str_contains($html, '<button type="button" disabled>Scan now</button>'),
    'while a scan runs, Scan now is disabled and refused');
$check(str_contains($html, 'Last activity') && str_contains($html, '(just now)'), 'while a scan runs, Status shows its last activity');
unlink("$tmp/nightly.json");
proc_terminate($server);

$writeConfig('none');
$server = $serve();
$none = [];
[$s, , $html] = $http('GET', '/', [], $none);
$check($s === 200 && !str_contains($html, 'Sign out') && str_contains($html, 'href="/status"'),
    'sign_in none: everyone is the superuser, with nothing to sign out of');
proc_terminate($server);

$writeConfig('proxy');
$server = $serve();
$jar = [];
$check($http('GET', '/', [], $jar)[0] === 403, 'sign_in proxy: no user header, no entry');
$jar = [];
[$s, , $html] = $http('GET', '/', [], $jar, ['Remote-User: reader']);
$check($s === 200 && str_contains($html, 'Test Comics') && !str_contains($html, 'Star Patrol</a>'),
    'sign_in proxy: the header names the account, which sees only its own imprints');
$jar = [];
$http('GET', '/', [], $jar, ['Remote-User: newcomer']);
$check($accounts->byName('newcomer') !== null && $accounts->imprintIds($accounts->byName('newcomer')) === [],
    'sign_in proxy: a new name gets an account with no access yet');
proc_terminate($server);

// ---- small things -----------------------------------------------------------------------------------------------
// An issue's own contents page: "SERIES // TITLE" headings, or series names alone; a heading hint finds other pages
$w = fn(string $t, float $y, float $x) => new Word($t, $y, $x, 95);
$page = fn(int $i, array $words) => new Page($i, "p$i.jpg", 1000, 1500, false, $words);
$cover = $page(0, [$w('PLANET', .1, .3)]);
$listPage = $page(1, [$w('I', .05, .3), $w('N', .05, .32), $w('THIS', .05, .35), $w('ISSUE', .05, .4),
    $w('STAR', .2, .1), $w('PATROL', .2, .18), $w('//', .2, .26), $w('THE', .2, .3), $w('LOST', .2, .35), $w('MOON', .2, .4),
    $w('Twelve', .2, .55), $w('words', .2, .6),
    $w('JUNGLE', .4, .1), $w('GIRL', .4, .17), $w('//', .4, .23), $w('RIVER', .4, .27), $w('OF', .4, .33), $w('FIRE', .4, .36)]);
$got = IssueList::read([$cover, $listPage], IssueList::HEADINGS, ['Star Patrol']);
$check(array_map(fn(Story $s) => "$s->series: $s->title", $got) === ['Star Patrol: The Lost Moon', 'Jungle Girl: River of Fire'],
    'an issue’s own contents page names its stories ("SERIES // TITLE", spaced-out heading)');
$lostHead = $page(1, [$w('yA', .05, .3), ...array_slice($listPage->words, 4), $w('Star', .25, .1), $w('Patrol', .25, .15),
    $w('created', .25, .2), $w('by', .25, .27), $w('Anon', .25, .3)]);
$check(count(IssueList::read([$cover, $lostHead], IssueList::HEADINGS, ['Star Patrol'])) === 2
    && IssueList::read([$cover, $page(1, array_slice($listPage->words, 4))], IssueList::HEADINGS, ['Star Patrol']) === [],
    'a contents page whose heading the scan lost is still found by its "//" headings and a "created by" line');
$namesOnly = $page(1, [$w('THIS', .03, .3), $w('WEEK', .03, .36), $w('STAR', .2, .55), $w('PATROL', .2, .62),
    $w('COVER', .3, .2), $w('ART', .3, .26), $w('JUNGLE', .5, .55), $w('GIRL', .5, .62), $w('NEXT', .7, .1)]);
$check(IssueList::read([$cover, $namesOnly], IssueList::HEADINGS, ['Star Patrol', 'Jungle Girl']) === []
    && array_map(fn(Story $s) => $s->series, IssueList::read([$cover, $namesOnly], [...IssueList::HEADINGS, 'This week'], ['Star Patrol', 'Jungle Girl']))
        === ['Star Patrol', 'Jungle Girl'],
    'a heading hint finds a contents page that says something else, and names only known series from a list of names');
// "Tick" on Check pages selects the pages a flag is about
$check(Review::flagPages('weak boundaries at pages 3-5', []) === [3, 4, 5] && Review::flagPages('page 7 dropped without evidence', []) === [7]
    && Review::flagPages('KANE has 8p, expected ~6', [['pos' => 1, 'series_code' => 'KANE', 'hidden' => 0], ['pos' => 2, 'series_code' => 'KANE', 'hidden' => 1],
        ['pos' => 4, 'series_code' => 'OTHER', 'hidden' => 0]]) === [1]
    && Review::flagPages('missing KANE', []) === [],
    'a flag names the pages its Tick link selects');
$check(minutes(1) === '1 minute' && minutes(12) === '12 minutes' && minutes(90) === '1.5 hours' && minutes(120) === '2 hours',
    'times read the same everywhere: 1 minute, 12 minutes, 1.5 hours');
$check(Review::kindOf(IssueList::FLAG) === 'listed' && Review::inGroup('minor', ['listed', 'weak'])
    && Review::describe(IssueList::FLAG) === 'story names read from the issue’s own contents page: check them',
    'a story list read from the page is a minor flag');
$letter = $page(1, [$w('the', .1, .1), $w('contents', .1, .15), $w('of', .1, .22), $w('STAR', .3, .1), $w('PATROL', .3, .18)]);
$check(IssueList::read([$cover, $letter], IssueList::HEADINGS, ['Star Patrol']) === [], '"contents" in a reader’s letter is no contents page');
// Learning what the page calls a series, from issues with both the page and a contents list
$listOf = fn(int $i) => [$cover, $page(1, [$w('IN', .05, .3), $w('THIS', .05, .33), $w('ISSUE', .05, .38),
    $w('PATROL', .2, .1), $w('//', .2, .2), $w('PART', .2, .25), $w((string) $i, .2, .3),
    $w('JUNGLE', .4, .1), $w('GIRL', .4, .17), $w('//', .4, .23), $w('RIVER', .4, .27)])];
$expect = [new Story('Star Patrol Adventures', 'The Lost Moon'), new Story('Jungle Girl', 'River of Fire'), new Story('Planet Pin-ups')];
$learned = [1 => IssueList::learn($listOf(1), IssueList::HEADINGS, $expect), 2 => IssueList::learn($listOf(2), IssueList::HEADINGS, $expect)];
$check($learned[1] === [['patrol', 'Star Patrol Adventures']] && IssueList::aliases([1 => $learned[1]]) === []
    && IssueList::aliases($learned) === ['patrol' => 'Star Patrol Adventures']
    && IssueList::read($listOf(3), IssueList::HEADINGS, [], IssueList::aliases($learned))[0]->series === 'Star Patrol Adventures',
    'a name the contents page prints differently is learned once two issues agree, and used where there is only the page');
$check(IssueList::titleCase(['WHEN', 'A', 'U.F.O.', 'LANDS']) === 'When a U.F.O. Lands', 'initials stay in capitals');

$check(Story::repair('â€¦For the Future') === '…For the Future' && Story::repair('Ã¢â‚¬Â¦For the Future') === '…For the Future'
    && Story::repair('BrÃƒÂ¡n') === 'Brán' && Story::repair('Café “quoted” €5') === 'Café “quoted” €5'
    && Story::fromArray(['series' => 'CafÃ©', 'title' => 'An Eyeâ€¦'])->title === 'An Eye…',
    'text read as Latin-1 or Windows-1252, once or twice over, is put back; good text is left alone');
Numbering::register('Vol', 'volume');
$check(Numbering::format('Vol', 3012) === '3.12' && Numbering::format('Vol', 5201) === '201'
    && Numbering::candidates('Vol', '3.12') === [3012], 'volume numbering: 3012 is 3.12, 5201 is 201');
$d = [[10, 40, 50, 60], [42, 12, 45, 50], [50, 47, 30, 31], [55, 50, 44, 20], [11, 60, 60, 60]];
$check(AltPages::pick($d) === [[0, 0], [1, 1], [3, 3]], 'reprint matching keeps only sure, mutual matches');
$check(AltPages::pick([[10, 60, 60], [60, 60, 12], [60, 11, 60]]) === [[0, 0], [1, 2]] && AltPages::pick([]) === [],
    'a match out of reading order is dropped');
$check(App::back('/\\evil.example') === '/' && App::back("/ok\n") === '/' && App::back('/read/arc/1/2?fit=w') === '/read/arc/1/2?fit=w',
    'return addresses stay on this site');
$check(Review::describe('weak boundaries at pages 7-11') === 'unclear story boundaries at pages 8–12'
    && Review::describe('STARP has 1p, expected ~5', ['STARP' => 'Star Patrol']) === 'Star Patrol has 1 page, expected about 5',
    'scanner flags read as plain words, pages counted from 1');

// What people fixed teaches the next issues: a story's last checked length, scanner pages, adverts
$learn = new Learned(['STARPATROL|' => [40 => 7, 41 => 9]], numbers: range(30, 60));
$sp = new Story('Star Patrol');
$check($learn->lengths([$sp, new Story('Star Patrol', pages: 5)], 42) === [0 => 9] && $learn->lengths([$sp], 46) === []
    && (new Learned(['STARPATROL|' => [41 => 9]], numbers: [40, 41, 50]))->lengths([$sp], 50) === [0 => 9],
    'a story with no page count is expected as long as its last checked episode, within 4 issues the library has');
$tagFile = sys_get_temp_dir() . '/cr-tag-' . getmypid() . '.jpg';
$img = imagecreatetruecolor(48, 64);
imagefilledrectangle($img, 0, 0, 23, 63, imagecolorallocate($img, 250, 250, 250));
imagejpeg($img, $tagFile, 90);
$tag = Learned::grey($tagFile);
$check((new Learned(tags: [$tag]))->isTag($tag) && !(new Learned())->isTag($tag)
    && !(new Learned(tags: [array_map(fn(int $v) => 255 - $v, $tag)]))->isTag($tag),
    'a page that looks just like a marked scanner page is one');
$ads = new Learned(ads: [50 => [[30, $tag]]], numbers: range(40, 70));
$check($ads->seenAd(55, $tag) === [50, 30] && $ads->seenAd(50, $tag) === null && $ads->seenAd(59, $tag) === null
    && $ads->signature(55) === '50:30' && $ads->signature(70) === ''
    && (new Learned(ads: [50 => [[30, $tag]]], numbers: [50, 100]))->seenAd(80, $tag) === [50, 30],
    'a page that looks just like an advert marked up to 8 issues away is one; its own issue and farther ones are not');
$st = fn(int $n, int $ep) => ['STARP', 'Star Patrol', 'The Lost Moon', $ep, "/t/$n.jpg"];
$logos = new Learned(numbers: range(40, 70), starts: [41 => [$st(41, 1)], 47 => [$st(47, 7)], 48 => [$st(48, 8)],
    49 => [$st(49, 9), ['JUNG', 'Jungle Girl', '', null, '/t/49b.jpg']], 50 => [$st(50, 10)]]);
$check(array_column($logos->logoRefs(50), 4) === ['/t/49.jpg', '/t/49b.jpg', '/t/48.jpg', '/t/47.jpg']
    && $logos->logoRefs(50)[0][3] === 10 && $logos->logoRefs(51)[0][3] === 11 && $logos->logoRefs(60) === []
    && $logos->signature(50) === '' && str_starts_with($logos->signature(50, true), '|logos:')
    && Logos::wanted(['unknown story at pages 3-8']) && !Logos::wanted(['weak boundaries at pages 3-8']),
    'logos compare the newest 3 checked starts of each series in the 8 issues before, episodes moved on');
$check(Review::kindOf('second look: page 3 looks like the advert on page 30 of issue 50') === 'second'
    && Review::kindOf('page 4 read as ad, kept in a story') === 'read', 'second-look and read flags recognised');
unlink($tagFile);
$check(Images::bucket(1) === 800 && Images::bucket(1601) === 2000 && Images::bucket(9999) === 4000, 'image widths round up to the reader sizes');

exec('rm -rf ' . escapeshellarg($tmp));
echo $fail ? "$fail FAILED\n" : "all passed\n";
exit($fail ? 1 : 0);
