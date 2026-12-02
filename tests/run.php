<?php

declare(strict_types=1);

// Self-check. Builds a small library of generated CBZ files in a temp folder, scans it with stand-ins for OCR and
// the model, imports it, then checks the site over HTTP with PHP's built-in server in each sign-in mode.
// Needs PHP with gd, zip and pdo_sqlite; tesseract and Ollama are not used.
//   php tests/run.php

namespace ComicReader;

use ComicReader\Contents\{CsvFile, JsonFile, Story};
use ComicReader\Scan\{Answer, Archive, PageJudge, Reviewer, Scanner, TextReader, Word};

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

// a fallback model is asked only about what the first one left: here the first sees no story starts at all
$blind = new FakeJudge(['p01.jpg' => ['kind' => 'story'], 'p05.jpg' => ['kind' => 'story']], 'small');
$cloud = new FakeJudge(['p01.jpg' => ['kind' => 'story', 'starts_story' => true, 'series' => 'Star Patrol', 'title' => 'The Lost Moon'],
    'p05.jpg' => ['kind' => 'story', 'starts_story' => true, 'series' => 'Jungle Girl', 'title' => 'River of Fire']], 'cloud');
$fb = new Imprint('fb', 'Test Comics', 'Issue', "$tmp/library/anthology", "$tmp/index/fb", contents: new JsonFile("$tmp/contents.json"));
(new Scanner($fb, new Archive(), new FakeReader($text), $blind, 'Prompt. {{stories}}', fallback: $cloud))->run(only: [2]);
$fbTwo = json_decode((string) file_get_contents("$tmp/index/fb/issues/0002.json"), true);
$check($blind->asked > 0 && $cloud->asked > 0 && $cloud->asked <= $blind->asked
    && in_array('unknown story at pages 1-7: settled by cloud', $fbTwo['notes'], true) && $fbTwo['pages'][1]['series'] === 'Star Patrol',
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
    . '<h2><a href="?choice=SL">SlÃ¡ine</a></h2><p><b>Time Killer</b> 1 episode (Prog 5) 6 pages</p>');
$b = $barney->stories(5);
$check($b[0]->part === 3 && $b[0]->pages === 6 && $b[0]->creators === ['Example'] && $b[1]->series === 'Sláine',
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
$both = (new Contents\Combined($listed([new Story('Invasion', 'Disaster 1990'), new Story('M.A.C.H.0', 'M.A.C.H. 0 Book 2'),
    new Story('Judge Dredd', 'The Judge Child')]), $listed([new Story('Disaster 1990!', pages: 5),
    new Story('M.A.C.H. Zero', 'M.A.C.H. Zero Book II', pages: 5), new Story('Judge Dredd', 'Another Tale', pages: 6),
    new Story('Captain Klep', pages: 1)])))->stories(1);
$check(array_map(fn(Story $s) => [$s->series, $s->pages, $s->optional], $both) === [['Invasion', 5, false], ['M.A.C.H.0', 5, false],
    ['Judge Dredd', null, false], ['Captain Klep', 1, true]],
    'Combined: names match across sources (a title as a series, numbers as words); a listed series gets no second entry');
$both = (new Contents\Combined($listed([new Story('Bill Savage', 'Invasion')]),
    $listed([new Story('Savage', 'Episode 3', pages: 6), new Story('Ro-Busters', pages: 5)])))->stories(1);
$check(array_map(fn(Story $s) => $s->series, $both) === ['Bill Savage', 'Ro-Busters'],
    'Combined: a story the first source names differently ("Savage" for "Bill Savage") gets no second entry');
$both = (new Contents\Combined($listed([new Story('Judge Dredd', 'Apetown')]), $listed([new Story('Judge Dredd', 'Apetown', pages: 15),
    new Story('Judge Dredd', 'Necropolis', pages: 7), new Story('Judge Dredd', 'Necropolis', pages: 6)])))->stories(1);
$check(array_map(fn(Story $s) => [$s->title, $s->pages, $s->optional], $both) === [['Apetown', 15, false], ['Necropolis', 13, true]],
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
[$s, , $html] = $http('GET', '/i/anthology?view=series', [], $reader);
$check($s === 200 && str_contains($html, 'Star Patrol') && !str_contains($html, 'href="/review"'), 'a reader sees the series, not the review queue');
[$s, , $img] = $http('GET', "/img/thumb/$pageId", [], $reader);
$check($s === 200 && str_starts_with($img, "\xFF\xD8"), 'a reader gets thumbnails');
$csrf = $csrfOf($http('GET', '/account', [], $reader)[2]);
$http('POST', '/bookmark', ['csrf' => $csrf, 'base' => "/read/arc/$arcId/", 'title' => 'The Lost Moon', 'page' => 2, 'total' => 3,
    'label' => 'Issue 1 · Ep 1'], $reader);
$check(str_contains($http('GET', '/', [], $reader)[2], 'Issue 1 · Ep 1'), 'Continue reading shows where you are');
[$boss] = $signIn('boss');
[$s, , $html] = $http('GET', '/status', [], $boss);
$check($s === 200 && str_contains($html, 'Test Comics'), 'the superuser sees the Status page');
$check($http('GET', '/status', [], $reader)[0] === 404, 'readers do not');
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
Numbering::register('Vol', 'volume');
$check(Numbering::format('Vol', 3012) === '3.12' && Numbering::format('Vol', 5201) === '201'
    && Numbering::candidates('Vol', '3.12') === [3012], 'volume numbering: 3012 is 3.12, 5201 is 201');
$check(App::back('/\\evil.example') === '/' && App::back("/ok\n") === '/' && App::back('/read/arc/1/2?fit=w') === '/read/arc/1/2?fit=w',
    'return addresses stay on this site');
$check(Review::describe('weak boundaries at pages 7-11') === 'unclear story boundaries at pages 8–12'
    && Review::describe('STARP has 1p, expected ~5', ['STARP' => 'Star Patrol']) === 'Star Patrol has 1 page, expected about 5',
    'scanner flags read as plain words, pages counted from 1');
$check(Images::bucket(1) === 800 && Images::bucket(1601) === 2000 && Images::bucket(9999) === 4000, 'image widths round up to the reader sizes');

exec('rm -rf ' . escapeshellarg($tmp));
echo $fail ? "$fail FAILED\n" : "all passed\n";
exit($fail ? 1 : 0);
