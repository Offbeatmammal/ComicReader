<?php

declare(strict_types=1);

namespace ComicReader;

use PDO;

/** Routes and request handlers. Handlers return HTML, or null when they have already sent the response. */
final readonly class App
{
    private const int ISSUES_PER_PAGE = 100;

    private Library $lib;
    private Accounts $accounts;
    private Auth $auth;

    public function __construct(private Config $config, private PDO $pdo)
    {
        $this->lib = new Library($pdo);
        $this->accounts = new Accounts($pdo);
        $this->auth = new Auth($this->accounts, $config);
    }

    public function handle(string $method, string $path): void
    {
        // [methods, pattern, handler, who may use it: public | user | editor | admin]
        $routes = [
            ['GET|POST', '#^/login$#', $this->login(...), 'public'],
            ['POST', '#^/logout$#', $this->logout(...), 'public'],
            ['GET|POST', '#^/account$#', $this->account(...), 'user'],
            ['GET|POST', '#^/admin/users$#', $this->users(...), 'admin'],
            ['GET|POST', '#^/admin/users/(\d+)$#', $this->user(...), 'admin'],
            ['GET', '#^/$#', $this->home(...), 'user'],
            ['GET', '#^/i/([a-z0-9_-]+)$#', $this->imprint(...), 'user'],
            ['GET', '#^/i/([a-z0-9_-]+)/issues$#', $this->issues(...), 'user'],
            ['POST', '#^/i/([a-z0-9_-]+)/view$#', $this->saveSearch(...), 'user'],
            ['POST', '#^/series/(\d+)/view$#', $this->saveStorySearch(...), 'user'],
            ['GET', '#^/series/(\d+)$#', $this->series(...), 'user'],
            ['GET', '#^/arc/(\d+)$#', $this->arc(...), 'user'],
            ['GET', '#^/read/arc/(\d+)/(\d*)$#', $this->reader(...), 'user'],
            ['GET', '#^/read/issue/(\d+)/(\d*)$#', $this->readIssue(...), 'user'],
            ['GET', '#^/read/series/(\d+)/(\d*)$#', $this->readSeries(...), 'user'],
            ['POST', '#^/bookmark$#', $this->bookmark(...), 'user'],
            ['POST', '#^/bookmark/remove$#', $this->removeBookmark(...), 'user'],
            ['POST', '#^/read/mark$#', $this->markRead(...), 'user'],
            ['GET', '#^/issue/(\d+)$#', $this->issue(...), 'user'],
            ['GET', '#^/img/page/(\d+)$#', $this->pageImage(...), 'user'],
            ['GET', '#^/img/thumb/(\d+)$#', $this->thumbImage(...), 'user'],
            ['GET', '#^/status$#', $this->status(...), 'admin'],
            ['POST', '#^/status/scan$#', $this->scanNow(...), 'admin'],
            ['POST', '#^/edit$#', $this->edit(...), 'editor'],
            ['POST', '#^/edit/undo$#', $this->undo(...), 'editor'],
            ['POST', '#^/edit/story$#', $this->renameStory(...), 'editor'],
            ['GET', '#^/edit/stories$#', $this->stories(...), 'editor'],
            ['GET', '#^/review$#', $this->review(...), 'editor'],
            ['GET', '#^/review/unassigned$#', $this->reviewUnassigned(...), 'editor'],
            ['GET', '#^/review/missing$#', $this->reviewMissing(...), 'editor'],
            ['POST', '#^/review/verify$#', $this->verify(...), 'editor'],
            ['POST', '#^/review/reset$#', $this->reset(...), 'editor'],
        ];
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' blob: data:; object-src 'none'; "
            . "base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
        try {
            $this->auth->start();
            foreach ($routes as [$methods, $pattern, $handler, $access]) {
                if (!preg_match($pattern, $path, $m)) {
                    continue;
                }
                $allowed = explode('|', $methods);
                if ($method === 'HEAD' && in_array('GET', $allowed, true)) {
                    $method = 'GET';
                }
                if (!in_array($method, $allowed, true)) {
                    http_response_code(405);
                    header('Allow: ' . implode(', ', $allowed));
                    return;
                }
                $user = $this->auth->user();
                if ($access !== 'public' && $user === null) {
                    if (str_starts_with($path, '/img/') || !$this->auth->usesPasswords()) {
                        http_response_code(403); // with proxy sign-in, the proxy should not have let them through
                        echo View::render('error', 'Not signed in', [], ['message' => 'You’re not signed in.']);
                        return;
                    }
                    self::redirect('/login?' . http_build_query(['next' => $_SERVER['REQUEST_URI'] ?? '/']));
                    return;
                }
                if ($user !== null && $user['must_change'] && $access !== 'public' && $path !== '/account') {
                    self::redirect('/account');
                    return;
                }
                if (($access === 'admin' && !$user['is_admin']) || ($access === 'editor' && !Accounts::canEdit($user))) {
                    throw new NotFound($path);
                }
                if ($method === 'POST' && !$this->auth->checkCsrf()) {
                    http_response_code(400);
                    echo View::render('error', 'Form expired', [], ['message' => 'That form had expired. Go back, reload and try again.']);
                    return;
                }
                if (str_starts_with($path, '/img/')) {
                    // PHP locks the session file for the whole request; a reader fetches several pages at once
                    // (and the offline saver three more), so holding it would make them wait in line.
                    session_write_close();
                }
                $canEdit = $user !== null && Accounts::canEdit($user);
                View::share(['user' => $user, 'csrf' => $this->auth->csrf(), 'canEdit' => $canEdit, 'passwords' => $this->auth->usesPasswords(),
                    'reviewHref' => $canEdit ? self::reviewList() : '/review',
                    'reviewCount' => $canEdit && !str_starts_with($path, '/img/') ? $this->lib->reviewCount($this->accounts->imprintIds($user)) : 0,
                    // a one-off message (and undo) for the page this redirect lands on; images and posts leave it
                    'flash' => $method === 'GET' && !str_starts_with($path, '/img/') && !str_starts_with($path, '/edit/') ? self::flash() : null]);
                $html = $handler(...array_slice($m, 1));
                if ($html !== null) {
                    header('Content-Type: text/html; charset=utf-8');
                    header('Cache-Control: private, no-store');
                    echo $html;
                }
                return;
            }
            throw new NotFound($path);
        } catch (NotFound $e) {
            http_response_code(404);
            echo View::render('error', 'Not found', [['Not found', null]], ['message' => 'That page does not exist.']);
        } catch (\Throwable $e) {
            error_log((string) $e);
            http_response_code(500);
            echo View::render('error', 'Error', [['Error', null]], ['message' => 'Something went wrong. The error has been logged.']);
        }
    }

    private function home(): string
    {
        $ids = $this->accounts->imprintIds($this->auth->user());
        $admin = (bool) $this->auth->user()['is_admin'];
        $imprints = array_values(array_filter($this->lib->imprints(), fn(array $m) => ($ids === null || in_array((int) $m['id'], $ids, true))
            && ($admin || $m['issues'] > 0))); // a title with nothing in it yet is only shown to admins
        $marks = new Bookmarks($this->pdo);
        $user = (int) $this->auth->user()['id'];
        $done = ['arc' => $marks->finished($user, 'arc'), 'issue' => $marks->finished($user, 'issue')];
        $reading = [];
        foreach ($marks->all($user) as $r) { // finished reads leave the list (bookmarks stay); finishing an issue offers the next
            [$kind, $rid] = Bookmarks::parse($r['base']) ?? ['', 0];
            if (!$r['pinned'] && ($r['page'] >= $r['total'] || isset($done[$kind][$rid]))) {
                continue;
            }
            $r['upNext'] = $r['furthest'] !== null && (int) $r['furthest'] === 0;
            $r['next'] = $r['page'] >= $r['total'] && $kind === 'arc' ? $this->lib->nextArc($rid) : null;
            $r['thumb'] = $kind ? $this->lib->pageAt($kind, $rid, (int) $r['page']) : null;
            $reading[] = $r;
        }
        return View::render('home', 'Library', [], ['imprints' => $imprints, 'reading' => $reading]);
    }

    private function imprint(string $code): ?string
    {
        $imprint = $this->lib->imprint($code) ?? throw new NotFound($code);
        $this->visible($imprint['id']);
        $user = (int) $this->auth->user()['id'];
        $last = $this->accounts->lastView($user, (int) $imprint['id']);
        // "/i/code" opens the view last used here (any device); the switch's Series link says ?view=series
        if (($_GET['view'] ?? '') !== 'series' && ($last ? $last['view'] === 'issues' : $imprint['single_story'])) {
            self::redirect("/i/$code/issues");
            return null;
        }
        // no sort or search asked for: the ones last used here
        $restore = $last !== null && !isset($_GET['sort']) && !isset($_GET['q']);
        $q = mb_substr(trim((string) ($restore ? $last['series_q'] : ($_GET['q'] ?? ''))), 0, 200);
        $sort = (string) ($restore ? $last['series_sort'] : ($_GET['sort'] ?? ''));
        $sort = in_array($sort, ['first', 'episodes'], true) ? $sort : 'name';
        $this->accounts->saveSeriesView($user, (int) $imprint['id'], $sort, $q);
        return View::render('imprint', $imprint['name'], [[$imprint['name'], null]], [
            'imprint' => $imprint, 'q' => $q, 'sort' => $sort,
            'series' => $this->lib->seriesList((int) $imprint['id'], $sort),
            'arcIndex' => $this->lib->arcIndex((int) $imprint['id'], $imprint['number_label']),
        ]);
    }

    /** The Series view's live search as it is typed (filter.js), so it is there next time on any device. */
    private function saveSearch(string $code): null
    {
        $imprint = $this->lib->imprint($code) ?? throw new NotFound($code);
        $this->visible($imprint['id']);
        $user = (int) $this->auth->user()['id'];
        $this->accounts->saveSeriesView($user, (int) $imprint['id'],
            $this->accounts->lastView($user, (int) $imprint['id'])['series_sort'] ?? 'name',
            mb_substr(trim((string) ($_POST['q'] ?? '')), 0, 200));
        http_response_code(204);
        return null;
    }

    /** A series page's live story search as it is typed (filter.js). */
    private function saveStorySearch(string $id): null
    {
        $s = $this->lib->series((int) $id) ?? throw new NotFound($id);
        $this->visible($s['imprint_id']);
        $this->accounts->saveSeriesSearch((int) $this->auth->user()['id'], (int) $s['id'],
            mb_substr(trim((string) ($_POST['q'] ?? '')), 0, 200));
        http_response_code(204);
        return null;
    }

    /** Issues as a cover grid, newest first by default, 100 per page. */
    private function issues(string $code): ?string
    {
        $imprint = $this->lib->imprint($code) ?? throw new NotFound($code);
        $this->visible($imprint['id']);
        $user = (int) $this->auth->user()['id'];
        // A plain "/i/code/issues" goes back to the sort and page last used (on any device); links say both.
        if (!isset($_GET['sort']) && !isset($_GET['page']) && !isset($_GET['n'])
            && ($last = $this->accounts->lastView($user, (int) $imprint['id'])) !== null) {
            self::redirect("/i/$code/issues?sort=" . ($last['oldest'] ? 'oldest' : 'newest') . "&page={$last['page']}");
            return null;
        }
        $oldest = ($_GET['sort'] ?? '') === 'oldest';
        $plural = self::plural($imprint['number_label']);
        $label = $imprint['number_label'];
        $wanted = Numbering::candidates($label, (string) ($_GET['n'] ?? ''));
        if ($wanted) { // "Go to number": the page that holds it (or the nearest), scrolled to it
            $want = $this->lib->firstHeld((int) $imprint['id'], $wanted) ?? $wanted[0];
            [$before, $nearest] = $this->lib->issuePosition((int) $imprint['id'], $want, $oldest);
            if ($nearest !== $want) {
                self::flash('No ' . issueName($label, $want) . ' here'
                    . ($nearest === null ? '.' : '; showing the nearest, ' . Numbering::format($label, $nearest) . '.'));
                [$before] = $nearest === null ? [0] : $this->lib->issuePosition((int) $imprint['id'], $nearest, $oldest);
            }
            self::redirect("/i/$code/issues?" . http_build_query(['sort' => $oldest ? 'oldest' : 'newest',
                'page' => intdiv($before, self::ISSUES_PER_PAGE) + 1]) . '#n' . ($nearest ?? ''));
            return null;
        }
        $hideRead = $this->hideRead() ? $user : null;
        $total = $this->lib->issueCount((int) $imprint['id'], $hideRead);
        $pages = max(1, (int) ceil($total / self::ISSUES_PER_PAGE));
        $page = min($pages, max(1, (int) ($_GET['page'] ?? 1)));
        $this->accounts->saveView($user, (int) $imprint['id'], 'issues', $oldest, $page);
        return View::render('issues', "{$imprint['name']} $plural", [[$imprint['name'], "/i/$code"], [$plural, null]], [
            'imprint' => $imprint, 'plural' => $plural, 'oldest' => $oldest, 'page' => $page, 'pages' => $pages,
            'total' => $total, 'hideRead' => $hideRead !== null, 'read' => (new Bookmarks($this->pdo))->finished($user, 'issue'),
            'issues' => $this->lib->issues((int) $imprint['id'], $oldest, self::ISSUES_PER_PAGE, ($page - 1) * self::ISSUES_PER_PAGE, $hideRead),
        ]);
    }

    private function series(string $id): string
    {
        $s = $this->lib->series((int) $id) ?? throw new NotFound($id);
        $this->visible($s['imprint_id']);
        $marks = new Bookmarks($this->pdo);
        $user = (int) $this->auth->user()['id'];
        // the story search: as asked (and remembered), else the one last used here on any device
        if (isset($_GET['q'])) {
            $q = mb_substr(trim((string) $_GET['q']), 0, 200);
            $this->accounts->saveSeriesSearch($user, (int) $s['id'], $q);
        } else {
            $q = $this->accounts->seriesSearch($user, (int) $s['id']) ?? '';
        }
        $read = $marks->finished($user, 'arc');
        $allArcs = $this->lib->arcs($s);
        $hideRead = $this->hideRead();
        $arcs = $hideRead ? array_values(array_filter($allArcs, fn(array $a) => !isset($read[(int) $a['id']]))) : $allArcs;
        // each story's own place, and the most recent unfinished one, which "Continue" offers first
        $places = $marks->among($user, array_map(fn(array $a) => "/read/arc/{$a['id']}/", $arcs));
        $latest = null;
        foreach ($arcs as &$a) {
            $a['mark'] = $places["/read/arc/{$a['id']}/"] ?? null;
            if ($a['mark'] && $a['mark']['page'] < $a['mark']['total'] && ($latest === null || $a['mark']['updated_at'] > $latest['mark']['updated_at'])) {
                $latest = $a;
            }
        }
        unset($a);
        $mark = $marks->get($user, "/read/series/{$s['id']}/");
        if ($latest && $mark && $mark['updated_at'] > $latest['mark']['updated_at']) {
            $latest = null; // the whole-series read is the newer place
        }
        return View::render('series', $s['name'], [[$s['imprint_name'], "/i/{$s['imprint_code']}"], [$s['name'], null]],
            ['series' => $s, 'arcs' => $arcs, 'q' => $q, 'mark' => $mark, 'latest' => $latest, 'read' => $read,
                'hideRead' => $hideRead, 'readCount' => count(array_filter($allArcs, fn(array $a) => isset($read[(int) $a['id']])))]);
    }

    private function arc(string $id): string
    {
        $arc = $this->lib->arc((int) $id) ?? throw new NotFound($id);
        $this->visible($arc['imprint_id']);
        $episodes = [];
        foreach ($this->lib->arcPages((int) $id) as $n => $p) {
            $episodes[$p['episode_id']] ??= ['number' => $p['number'], 'ep_no' => $p['ep_no'],
                'issue_id' => $p['issue_id'], 'status' => $p['status'], 'pages' => []];
            $episodes[$p['episode_id']]['pages'][] = $p + ['n' => $n + 1];
        }
        return View::render('arc', Library::title($arc['title'], $arc['series_name']), self::arcCrumbs($arc), ['arc' => $arc, 'episodes' => $episodes,
            'next' => $this->lib->nextArc((int) $id),
            // any page of this title: the rename form's name completion asks /edit/stories by page
            'firstPage' => $episodes ? reset($episodes)['pages'][0]['id'] : (Db::one($this->pdo, 'SELECT p.id FROM page p
                JOIN issue i ON i.id = p.issue_id WHERE i.imprint_id = ? LIMIT 1', [$arc['imprint_id']])['id'] ?? null),
            'mark' => (new Bookmarks($this->pdo))->get((int) $this->auth->user()['id'], "/read/arc/{$arc['id']}/"),
            'read' => isset((new Bookmarks($this->pdo))->finished((int) $this->auth->user()['id'], 'arc')[(int) $id])]);
    }

    /** Read a story arc across issues. */
    private function reader(string $id, string $n): ?string
    {
        $arc = $this->lib->arc((int) $id) ?? throw new NotFound($id);
        $this->visible($arc['imprint_id']);
        $pages = [];
        foreach ($this->lib->arcPages((int) $id) as $p) {
            $pages[] = $p + ['label' => issueName($arc['number_label'], $p['number']) . ($p['ep_no'] !== null ? " · Ep {$p['ep_no']}" : '')];
        }
        $crumbs = self::arcCrumbs($arc);
        $crumbs[array_key_last($crumbs)][1] = "/arc/{$arc['id']}";
        $next = $this->lib->nextArc((int) $id);
        return $this->renderReader("/read/arc/{$arc['id']}/", Library::title($arc['title'], $arc['series_name']), $pages, $n, $crumbs, [
            'next' => $next ? ["Next story: {$next['title']}", "/read/arc/{$next['id']}/1"] : null,
            'back' => ["Back to {$arc['series_name']}", "/series/{$arc['series_id']}"],
        ], $arc['number_label']);
    }

    /** Read a whole series, story after story; the story list jumps between stories. */
    private function readSeries(string $id, string $n): ?string
    {
        $series = $this->lib->series((int) $id) ?? throw new NotFound($id);
        $this->visible($series['imprint_id']);
        $pages = [];
        $arc = null;
        foreach ($this->lib->seriesPages((int) $id) as $p) {
            $story = Library::title($p['arc_title']);
            $pages[] = $p + [
                'label' => "$story · " . issueName($series['number_label'], $p['number']) . ($p['ep_no'] !== null ? " · Ep {$p['ep_no']}" : ''),
                'jump' => $p['arc_id'] !== $arc, 'jumpLabel' => $story,
            ];
            $arc = $p['arc_id'];
        }
        return $this->renderReader("/read/series/{$series['id']}/", $series['name'], $pages, $n, [
            [$series['imprint_name'], "/i/{$series['imprint_code']}"],
            [$series['name'], "/series/{$series['id']}"],
        ], ['back' => ["Back to {$series['name']}", "/series/{$series['id']}"]], $series['number_label']);
    }

    /** Read one issue cover to cover, every page in scan order. The story list jumps between its stories. */
    private function readIssue(string $id, string $n): ?string
    {
        $issue = $this->lib->issue((int) $id) ?? throw new NotFound($id);
        $this->visible($issue['imprint_id']);
        $label = issueName($issue['number_label'], $issue['number']);
        $pages = [];
        foreach ($this->lib->issuePages((int) $id) as $p) {
            if ($p['missing']) {
                continue;
            }
            $story = $p['series_name'] !== null;
            $pages[] = $p + [
                'label' => "$label · " . ($story ? $p['series_name'] : ucfirst($p['kind'])),
                'jump' => $story || $p['kind'] === 'cover',
            ];
        }
        // "Story pages only" (?stories=1|0 sets it, remembered for the account): covers and story pages, no adverts,
        // editorial or promos. A place opened on a page it leaves out goes on to the next one it keeps.
        // Limit: a saved place counts pages in the list it was saved in; switching moves an old place a little.
        $user = $this->auth->user();
        if (isset($_GET['stories'])) {
            $this->accounts->setStoriesOnly((int) $user['id'], $user['stories_only'] = $_GET['stories'] === '1');
        }
        $storiesOnly = (bool) ($user['stories_only'] ?? false);
        if ($storiesOnly) {
            $keep = fn(array $p) => in_array($p['kind'], ['cover', 'story'], true);
            $at = array_search((int) ($_GET['at'] ?? 0), array_map(fn(array $p) => (int) $p['id'], $pages), true);
            if ($at !== false && ($next = array_find(array_slice($pages, $at), $keep)) !== null) {
                $_GET['at'] = $next['id'];
            }
            $pages = array_values(array_filter($pages, $keep)) ?: $pages;
        }
        $next = ($id2 = $this->lib->neighbour($issue, 1)) ? $this->lib->issue($id2) : null;
        $plural = self::plural($issue['number_label']);
        // opened while checking this issue's pages: the trail leads back to the check, not the reading list
        $checking = ($_SESSION['review_issue']['id'] ?? 0) === (int) $id && Accounts::canEdit($this->auth->user())
            ? self::back($_SESSION['review_issue']['url']) : null;
        return $this->renderReader("/read/issue/{$issue['id']}/", "{$issue['imprint_name']} $label", $pages, $n, $checking ? [
            ['Review', self::reviewList()],
            ["Check $label", $checking],
        ] : [
            [$issue['imprint_name'], "/i/{$issue['imprint_code']}"],
            [$plural, "/i/{$issue['imprint_code']}/issues"],
            [$label, "/issue/{$issue['id']}"],
        ], [
            'next' => $next ? ['Next: ' . issueName($next['number_label'], $next['number']), "/read/issue/{$next['id']}/1"] : null,
            'back' => $checking ? ["Back to checking $label", $checking] : ["Back to $plural", "/i/{$issue['imprint_code']}/issues"],
            'stories' => $storiesOnly,
        ]);
    }

    /**
     * @param list<array{id: int, w: ?int, h: ?int, spread: int, label: string, jump?: bool}> $pages in reading order
     */
    /**
     * @param array{next?: ?array{0: string, 1: string}, back?: array{0: string, 1: string}} $end links after the last page
     * @param ?string $numberLabel for reads across issues: offers the whole issue holding the page on screen
     */
    private function renderReader(string $base, string $title, array $pages, string $n, array $crumbs, array $end = [],
        ?string $numberLabel = null): ?string
    {
        if ($n === '') { // the story list submits ?go=N; ?at=<page id> opens the read at that page
            $at = array_search((int) ($_GET['at'] ?? 0), array_map(fn(array $p) => (int) $p['id'], $pages), true);
            header('Location: ' . $base . ($at !== false ? $at + 1 : max(1, (int) ($_GET['go'] ?? 1))), true, 303);
            return null;
        }
        if (isset($_GET['restart'])) { // "Read again" / "from the start": the furthest page starts over
            (new Bookmarks($this->pdo))->restart((int) $this->auth->user()['id'], $base);
            header('Location: ' . $base . max(1, (int) $n), true, 303);
            return null;
        }
        $i = (int) $n - 1;
        if (!isset($pages[$i]) && $pages && $i >= count($pages)) { // e.g. the last page was just hidden
            header('Location: ' . $base . count($pages), true, 303);
            return null;
        }
        $pages[$i] ?? throw new NotFound("page $n");
        $fit = ($_GET['fit'] ?? '') === 'w' ? 'w' : 'page'; // page = whole page (spreads: full height), w = width
        $jump = [];
        $client = []; // compact page list for reader.js, which turns pages without reloading
        $issues = []; // issue id => "Issue 37", for "Read the whole Issue 37"
        $alts = $this->altPages(array_column($pages, 'id'));
        $last = null;
        foreach ($pages as $k => $p) {
            if ($p['label'] !== $last && ($p['jump'] ?? true)) {
                $jump[] = ['n' => $k + 1, 'label' => $p['jumpLabel'] ?? $p['label']];
            }
            $last = $p['label'];
            $client[] = ['id' => $p['id'], 'w' => $p['w'], 'h' => $p['h'], 'spread' => (bool) $p['spread'], 'label' => $p['label'],
                'issue' => (int) $p['issue_id']] + (isset($alts[(int) $p['id']]) ? ['alt' => $alts[(int) $p['id']]] : []);
            if ($numberLabel !== null) {
                $issues[(int) $p['issue_id']] ??= issueName($numberLabel, $p['number']);
            }
        }
        $crumbs[] = ["Page $n", null];
        $marks = new Bookmarks($this->pdo);
        $mark = $marks->get((int) $this->auth->user()['id'], $base);
        [$kind, $itemId] = Bookmarks::parse($base) ?? ['', 0];
        $markable = in_array($kind, ['arc', 'issue'], true) // a whole-series read has nothing single to mark
            ? ['kind' => $kind, 'id' => $itemId, 'read' => isset($marks->finished((int) $this->auth->user()['id'], $kind)[$itemId])] : null;
        return View::render('reader', "$title: page $n", $crumbs, [
            'bodyClass' => 'reader', 'base' => $base, 'title' => $title, 'page' => $client[$i],
            'pinned' => (bool) ($mark['pinned'] ?? false), 'markable' => $markable, 'furthest' => min((int) ($mark['page'] ?? 0), count($client)),
            'n' => $i + 1, 'total' => count($client), 'fit' => $fit, 'jump' => $jump, 'client' => $client, 'issues' => $issues,
            'end' => ['next' => $end['next'] ?? null, 'back' => $end['back'] ?? null], 'storiesOnly' => $end['stories'] ?? null,
        ]);
    }

    /**
     * Sharper copies of these pages from another edition (page_alt) that this reader may see.
     * @param list<int|string> $pageIds
     * @return array<int, array{id: int, w: ?int, h: ?int, from: string}>
     */
    private function altPages(array $pageIds): array
    {
        $visible = $this->accounts->imprintIds($this->auth->user());
        $out = [];
        foreach (Db::all($this->pdo, 'SELECT pa.page_id, a.id, a.w, a.h, i.imprint_id, i.number, m.name, m.number_label
                FROM page_alt pa JOIN page a ON a.id = pa.alt_id JOIN issue i ON i.id = a.issue_id JOIN imprint m ON m.id = i.imprint_id
                WHERE pa.page_id IN (SELECT value FROM json_each(?)) AND a.hidden = 0 AND a.missing = 0 AND i.missing = 0',
                [json_encode(array_map('intval', $pageIds))]) as $r) {
            if ($visible === null || in_array((int) $r['imprint_id'], $visible, true)) {
                $out[(int) $r['page_id']] = ['id' => (int) $r['id'], 'w' => $r['w'] === null ? null : (int) $r['w'],
                    'h' => $r['h'] === null ? null : (int) $r['h'], 'from' => $r['name'] . ' ' . issueName($r['number_label'], $r['number'])];
            }
        }
        return $out;
    }

    // ---- accounts ------------------------------------------------------------------------------------------

    private function login(): ?string
    {
        $next = self::back($_GET['next'] ?? '/');
        if ($this->auth->user() !== null || !$this->auth->usesPasswords()) {
            self::redirect($next);
            return null;
        }
        $error = null;
        $username = trim((string) ($_POST['username'] ?? ''));
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $limit = new RateLimit($this->config->data . '/limits');
            $error = $this->auth->login($username, (string) ($_POST['password'] ?? ''), isset($_POST['remember']), $limit);
            if ($error === null) {
                self::redirect($next);
                return null;
            }
            http_response_code(401);
        }
        return View::render('login', 'Sign in', [], ['bodyClass' => 'gate', 'error' => $error, 'username' => $username,
            'next' => $next]);
    }

    private function logout(): null
    {
        if ($this->auth->checkCsrf()) {
            $this->auth->logout();
            self::flash('You’re signed out.');
        }
        self::redirect('/login');
        return null;
    }

    /** Change your own password (and where a new account or an admin reset sends you first). */
    private function account(): ?string
    {
        $user = $this->auth->user();
        $error = null;
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reader_view'])) {
            if ($user['reader_view'] || Accounts::canEdit($user)) {
                $on = $_POST['reader_view'] === '1';
                $this->accounts->setReaderView((int) $user['id'], $on);
                self::flash($on ? 'You’re now seeing the site as a reader.' : 'Editing is back on.');
            }
            self::redirect('/account');
            return null;
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && $this->auth->usesPasswords()) {
            $new = (string) ($_POST['password'] ?? '');
            if (!password_verify((string) ($_POST['current'] ?? ''), (string) $user['pass_hash'])) {
                $error = 'Your current password isn’t right.';
            } elseif ($new !== ($_POST['password2'] ?? null)) {
                $error = 'The two new passwords don’t match.';
            } else {
                try {
                    $this->accounts->setPassword((int) $user['id'], $new, false);
                    $this->auth->refresh(); // keep this session; every other one is signed out
                    self::flash('Password changed. Any other devices have been signed out.');
                    self::redirect('/account');
                    return null;
                } catch (\InvalidArgumentException $e) {
                    $error = $e->getMessage();
                }
            }
        }
        return View::render('account', 'Your account', [['Your account', null]],
            ['account' => $user, 'error' => $error]);
    }

    private function users(): ?string
    {
        $error = null;
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            try {
                if (($_POST['password'] ?? '') !== ($_POST['password2'] ?? null)) {
                    throw new \InvalidArgumentException('The two passwords don’t match.');
                }
                $username = trim((string) ($_POST['username'] ?? ''));
                $id = $this->accounts->create($username, (string) $_POST['password'], isset($_POST['all_imprints']),
                    (array) ($_POST['imprints'] ?? []));
                self::flash("Account “{$username}” created. They’ll be asked to choose their own password when they sign in.");
                self::redirect("/admin/users/$id");
                return null;
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }
        return View::render('users', 'Accounts', [['Accounts', null]], ['accounts' => $this->accounts->all(),
            'imprints' => $this->lib->imprints(), 'error' => $error, 'form' => $_POST]);
    }

    private function user(string $id): ?string
    {
        $account = $this->accounts->find((int) $id) ?? throw new NotFound($id);
        $error = null;
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            try {
                match ($_POST['action'] ?? '') {
                    'password' => ($_POST['password'] ?? '') === ($_POST['password2'] ?? null)
                        ? $this->accounts->setPassword((int) $account['id'], (string) $_POST['password'], true)
                        : throw new \InvalidArgumentException('The two passwords don’t match.'),
                    'access' => $account['is_admin']
                        ? throw new \InvalidArgumentException('The superuser always sees everything.')
                        : $this->accounts->setAccess((int) $account['id'], isset($_POST['all_imprints']), (array) ($_POST['imprints'] ?? []),
                            isset($_POST['can_edit'])),
                    'delete' => $account['is_admin']
                        ? throw new \InvalidArgumentException('The superuser can’t be deleted.')
                        : $this->accounts->delete((int) $account['id']),
                    default => throw new \InvalidArgumentException('Unknown action.'),
                };
                $done = match ($_POST['action']) {
                    'password' => 'Password set and other sessions signed out. They’ll choose their own at next sign-in.',
                    'access' => 'Access saved.',
                    'delete' => "Account “{$account['username']}” deleted.",
                };
                self::flash($done);
                self::redirect($_POST['action'] === 'delete' ? '/admin/users' : "/admin/users/{$account['id']}");
                return null;
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }
        $own = $this->accounts->imprintIds($account) ?? [];
        return View::render('user', $account['username'], [['Accounts', '/admin/users'], [$account['username'], null]], [
            'account' => $account, 'imprints' => $this->lib->imprints(), 'own' => $own,
            'error' => $error,
        ]);
    }

    // ---- editing ---------------------------------------------------------------------------------------------

    // ---- bookmarks -------------------------------------------------------------------------------------------

    /**
     * Save the reader's place (reader.js posts it as pages turn), and pin or unpin it as a bookmark (?pin=1|0).
     * Answers 204 to the reader's background posts; a plain form post (no JavaScript) goes back to the page.
     */
    private function bookmark(): null
    {
        $base = (string) ($_POST['base'] ?? '');
        [$kind, $id] = Bookmarks::parse($base) ?? throw new NotFound('read');
        $imprintId = match ($kind) {
            'arc' => $this->lib->arc($id)['imprint_id'] ?? null,
            'series' => $this->lib->series($id)['imprint_id'] ?? null,
            'issue' => $this->lib->issue($id)['imprint_id'] ?? null,
        } ?? throw new NotFound('read');
        $this->visible($imprintId);
        $pin = isset($_POST['pin']) ? $_POST['pin'] === '1' : null;
        (new Bookmarks($this->pdo))->save((int) $this->auth->user()['id'], $base, mb_substr(trim((string) ($_POST['title'] ?? '')), 0, 200) ?: $base,
            (int) ($_POST['page'] ?? 1), (int) ($_POST['total'] ?? 1), $pin, mb_substr(trim((string) ($_POST['label'] ?? '')), 0, 200) ?: null);
        if ((int) ($_POST['page'] ?? 1) >= (int) ($_POST['total'] ?? 1)) {
            $this->finishRead($kind, $id);
        }
        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch') {
            http_response_code(204);
        } else {
            self::redirect(self::back($base . max(1, (int) ($_POST['page'] ?? 1))));
        }
        return null;
    }

    /** "Hide read": ?unread=1|0 sets it, and it is remembered for the account; else the choice last made. */
    private function hideRead(): bool
    {
        $user = $this->auth->user();
        if (!isset($_GET['unread'])) {
            return (bool) ($user['hide_read'] ?? false);
        }
        $this->accounts->setHideRead((int) $user['id'], $on = $_GET['unread'] === '1');
        return $on;
    }

    /** Mark a story or issue read (as if finished) or unread (?done=0: no longer dimmed, and its place forgotten). */
    private function markRead(): null
    {
        $kind = (string) ($_POST['kind'] ?? '');
        $id = (int) ($_POST['id'] ?? 0);
        $imprintId = match ($kind) {
            'arc' => $this->lib->arc($id)['imprint_id'] ?? null,
            'issue' => $this->lib->issue($id)['imprint_id'] ?? null,
            default => null,
        } ?? throw new NotFound('read');
        $this->visible($imprintId);
        if (($_POST['done'] ?? '1') === '1') {
            $this->finishRead($kind, $id);
        } else {
            (new Bookmarks($this->pdo))->unfinish((int) $this->auth->user()['id'], $kind, $id, true);
        }
        self::redirect(self::back($_POST['return'] ?? "/$kind/$id"));
        return null;
    }

    /** A story or issue is read; an issue puts the next one on "Continue reading" as "Up next", unless it's read too. */
    private function finishRead(string $kind, int $id): void
    {
        $marks = new Bookmarks($this->pdo);
        $user = (int) $this->auth->user()['id'];
        $marks->finish($user, $kind, $id);
        if ($kind !== 'issue' || !($issue = $this->lib->issue($id)) || !($next = $this->lib->neighbour($issue, 1))
            || isset($marks->finished($user, 'issue')[$next]) || !($n = $this->lib->issue($next))) {
            return;
        }
        $marks->offer($user, "/read/issue/$next/", "{$n['imprint_name']} " . issueName($n['number_label'], $n['number']),
            count(array_filter($this->lib->issuePages($next), fn(array $p) => !$p['missing'])));
    }

    private function removeBookmark(): null
    {
        (new Bookmarks($this->pdo))->remove((int) $this->auth->user()['id'], (string) ($_POST['base'] ?? ''));
        self::redirect(self::back($_POST['return'] ?? '/'));
        return null;
    }

    /** Hide, show, re-kind or move pages (form posts from the reader and the Pages view), then go back. */
    private function edit(): null
    {
        // A one-tap button in the Pages view's bar ("do": "kind:ad", "story:12") beats the bar's lists, which post too
        $do = (string) ($_POST['do'] ?? '');
        $story = str_starts_with($do, 'story:');
        $action = $story ? 'assign' : ($do !== '' ? $do : (string) ($_POST['action'] ?? ''));
        $kind = (string) ($_POST['kind'] ?? '');
        if (str_starts_with($action, 'kind:')) { // the Pages view's one "Change ticked pages" list
            [$action, $kind] = ['kind', substr($action, 5)];
        }
        $ids = array_map('intval', (array) ($_POST['page_ids'] ?? []));
        try {
            foreach ($this->lib->pageImprints($ids) as $imprintId) {
                $this->visible($imprintId);
            }
            $arc = null;
            $new = ['series' => trim((string) ($_POST['new_series'] ?? '')), 'title' => trim((string) ($_POST['new_title'] ?? ''))];
            if ($action === 'assign' && ($story || $new['series'] === '')) {
                $arc = $this->lib->arc($story ? (int) substr($do, 6) : (int) ($_POST['arc_id'] ?? 0)) ?? throw new \InvalidArgumentException('Choose a story to move the pages to.');
                $this->visible($arc['imprint_id']);
            }
            $editor = new Editor($this->pdo);
            $log = $editor->apply($action, $ids, ['kind' => $kind, 'arc_id' => (int) ($arc['id'] ?? 0), 'after' => (int) ($_POST['after'] ?? -1)]
                + ($arc ? [] : $new), (int) $this->auth->user()['id']);
            if ($action === 'assign' && !$arc) { // a story named in the form: report the one the pages went to
                $arc = $this->lib->arc($editor->arcOf($editor->pagesOf($log)[0]));
            }
            $what = count($ids) === 1 ? 'Page' : count($ids) . ' pages';
            self::flash(match ($action) {
                'hide' => "$what hidden: never shown when reading.",
                'show' => "$what shown again.",
                'pair' => 'Joined as one spread: the right half is hidden from reading.',
                'place' => "$what moved: they now read after page " . (int) ($_POST['after'] ?? 0) . '.',
                'unpair' => 'Spread split into its two pages again.',
                'kind' => "$what taken out of the story.",
                'assign' => "$what moved to " . Library::storyName($arc['series_name'], $arc['title']) . '.',
                default => 'Done.',
            }, $log);
        } catch (\InvalidArgumentException | NotFound $e) {
            self::flash($e instanceof NotFound ? 'Those pages can’t be edited.' : $e->getMessage());
        }
        self::redirect(self::back($_POST['return'] ?? '/'));
        return null;
    }

    /** Rename a story, or merge it into the one with the new name (Editor::renameStory). */
    private function renameStory(): null
    {
        $arc = $this->lib->arc((int) ($_POST['arc_id'] ?? 0)) ?? throw new NotFound('story');
        $this->visible($arc['imprint_id']);
        $series = trim((string) ($_POST['new_series'] ?? '')) ?: $arc['series_name'];
        $title = trim((string) ($_POST['new_title'] ?? ''));
        $into = Db::one($this->pdo, 'SELECT a.id FROM arc a JOIN series s ON s.id = a.series_id
            WHERE s.imprint_id = ? AND s.name = ? COLLATE NOCASE AND a.title = ? COLLATE NOCASE AND a.id <> ?',
            [$arc['imprint_id'], $series, $title ?: Importer::UNTITLED, $arc['id']]);
        try {
            [$target, $log] = (new Editor($this->pdo))->renameStory((int) $arc['id'], $series, $title, (int) $this->auth->user()['id']);
            $now = $this->lib->arc($target);
            self::flash(($into ? 'Merged into ' : 'Renamed to ') . Library::storyName($now['series_name'], $now['title']) . '.', $log);
            self::redirect("/arc/$target");
        } catch (\InvalidArgumentException $e) {
            self::flash($e->getMessage());
            self::redirect("/arc/{$arc['id']}");
        }
        return null;
    }

    private function undo(): null
    {
        $editor = new Editor($this->pdo);
        $log = (int) ($_POST['log'] ?? 0);
        try {
            foreach ($this->lib->pageImprints($editor->pagesOf($log)) as $imprintId) {
                $this->visible($imprintId); // an editor may only undo edits to titles they can see
            }
            $done = $editor->undo($log);
            self::flash($done ? 'Undone.' : 'That edit was already undone.');
            if ($done && ($story = $editor->storyOf($log))) { // a rename or merge: back to the story as it was
                self::redirect("/arc/$story");
                return null;
            }
        } catch (\InvalidArgumentException | NotFound $e) {
            self::flash($e instanceof NotFound ? 'That edit can’t be undone from your account.' : $e->getMessage());
        }
        self::redirect(self::back($_POST['return'] ?? '/'));
        return null;
    }

    /**
     * JSON for the story picker: the stories of a page's issue (with pages there, or in its contents list),
     * or with ?q= a search of the issue's title by story or series name.
     */
    private function stories(): null
    {
        $page = $this->lib->page((int) ($_GET['page'] ?? 0)) ?? throw new NotFound('page');
        $this->visible($page['imprint_id']);
        $q = trim((string) ($_GET['q'] ?? ''));
        if (isset($_GET['names'])) { // "New story" completion: series names, or a series' story titles
            header('Content-Type: application/json');
            header('Cache-Control: private, no-store');
            $series = trim((string) ($_GET['series'] ?? ''));
            echo json_encode($this->lib->storyNames((int) $page['imprint_id'], $q, $series === '' ? null : $series), JSON_THROW_ON_ERROR);
            return null;
        }
        $rows = $q === '' ? $this->lib->issueStories($this->lib->issue((int) $page['issue_id']))
            : $this->lib->searchArcs((int) $page['imprint_id'], $q);
        header('Content-Type: application/json');
        header('Cache-Control: private, no-store');
        echo json_encode(array_map(fn(array $r) => ['id' => (int) $r['id'],
            'label' => Library::storyName($r['series'], $r['title']) . (isset($r['from'])
                ? ' · in ' . issueName($page['number_label'], $r['from'])
                : ($r['number_from'] !== null ? ' (' . span($r['number_from'], $r['number_to'], $page['number_label']) . ')' : ''))],
            $rows),
            JSON_THROW_ON_ERROR);
        return null;
    }

    // ---- review queue ----------------------------------------------------------------------------------------

    private const int REVIEW_PER_PAGE = 50;

    /** Flagged issues, grouped and worst first; clear groups in bulk or open one to review it. */
    private function review(): string
    {
        [$group, $sort, $only] = self::reviewParams();
        $ids = $this->queueImprints($only);
        $review = new Review($this->pdo);
        $queue = $review->queue($ids, $group, $sort);
        $byImprint = array_count_values(array_column($review->queue($this->accounts->imprintIds($this->auth->user())), 'imprint_id'));
        $pages = max(1, (int) ceil(count($queue) / self::REVIEW_PER_PAGE));
        $page = min($pages, max(1, (int) ($_GET['page'] ?? 1)));
        $rows = array_slice($queue, ($page - 1) * self::REVIEW_PER_PAGE, self::REVIEW_PER_PAGE);
        $_SESSION['review_list'] = $_SERVER['REQUEST_URI'] ?? '/review'; // Review links lead back here: same page and sort
        $issueIds = array_column($rows, 'id');
        return View::render('review', 'Review', [['Review', null]], [
            'tab' => 'flagged', 'group' => $group, 'sort' => $sort, 'only' => $only, 'page' => $page, 'pages' => $pages,
            'imprints' => array_filter(array_map(fn(array $m) => ['code' => $m['code'], 'name' => $m['name'],
                'count' => $byImprint[(int) $m['id']] ?? 0], $this->lib->imprints()), fn(array $m) => $m['count'] || $m['code'] === $only),
            'total' => count($queue), 'counts' => $review->groupCounts($ids), 'rows' => $rows,
            'bars' => $review->bars($issueIds), 'covers' => $this->lib->covers($issueIds),
            'labels' => $this->lib->numberLabels(), 'names' => $this->lib->seriesNames(),
            'suggested' => $this->suggested($rows),
        ]);
    }

    /** @return array<int, true> ids of the queue rows that have story-name suggestions waiting (Review::suggestions) */
    private function suggested(array $rows): array
    {
        $codes = array_column($this->lib->imprints(), 'code', 'id');
        $out = [];
        foreach ($rows as $r) {
            $imprint = $this->config->imprint($codes[$r['imprint_id']] ?? '');
            if ($imprint && is_file(Review::suggestionFile($imprint, $r['number']))) {
                $out[$r['id']] = true;
            }
        }
        return $out;
    }

    /** Story pages that belong to no story, by issue. */
    private function reviewUnassigned(): string
    {
        return View::render('review', 'Review: unassigned pages', [['Review', '/review'], ['Unassigned pages', null]], [
            'tab' => 'unassigned', 'unassigned' => $this->lib->unassigned($this->accounts->imprintIds($this->auth->user())),
            'labels' => $this->lib->numberLabels(),
        ]);
    }

    /** Arcs whose expected episodes are in the library but not assigned to them. */
    private function reviewMissing(): string
    {
        return View::render('review', 'Review: missing episodes', [['Review', '/review'], ['Missing episodes', null]], [
            'tab' => 'missing', 'missing' => $this->lib->missingEpisodes($this->accounts->imprintIds($this->auth->user())),
            'labels' => $this->lib->numberLabels(),
        ]);
    }

    /** Verify one issue (and go to the next in the queue), or every issue in a queue group. */
    private function verify(): null
    {
        [$group, $sort, $only] = self::reviewParams($_POST);
        $ids = $this->queueImprints($only);
        $review = new Review($this->pdo);
        $issueIds = isset($_POST['all'])
            ? array_column($review->queue($ids, $group, $sort), 'id')
            : array_map('intval', (array) ($_POST['issue_ids'] ?? []));
        $to = self::back($_POST['return'] ?? '/review');
        try {
            foreach (array_unique(array_column(array_filter(array_map($this->lib->issue(...), $issueIds)), 'imprint_id')) as $imprintId) {
                $this->visible($imprintId);
            }
            if (isset($_POST['next']) && count($issueIds) === 1) {
                $next = $review->next($ids, $group, $sort, $issueIds[0]);
                $to = $next === null ? self::reviewList($group, $sort, $only)
                    : "/issue/$next?" . http_build_query(['review' => 1, 'f' => $group, 'sort' => $sort, 'i' => $only ?: null]);
            }
            $log = (new Editor($this->pdo))->verify($issueIds, (int) $this->auth->user()['id']);
            self::flash(count($issueIds) === 1 ? 'Marked verified.' : count($issueIds) . ' issues marked verified.', $log);
        } catch (\InvalidArgumentException | NotFound $e) {
            self::flash($e instanceof NotFound ? 'Those issues can’t be verified.' : $e->getMessage());
        }
        self::redirect($to);
        return null;
    }

    /** Throw away an issue's hand edits and re-read it from the scanner's index. */
    private function reset(): null
    {
        $issue = $this->lib->issue((int) ($_POST['issue_id'] ?? 0)) ?? throw new NotFound('issue');
        $this->visible($issue['imprint_id']);
        $imprint = $this->config->imprint($issue['imprint_code']) ?? throw new NotFound('imprint');
        (new Editor($this->pdo))->resetToAutomatic((int) $issue['id'], (int) $this->auth->user()['id']);
        $ok = (new Importer($this->pdo))->reimport($imprint, (int) $issue['imprint_id'], (int) $issue['number']);
        self::flash($ok ? 'Reset to the scanner’s version.' : 'Reset, but the scanner’s index file for it is missing.');
        self::redirect(self::back($_POST['return'] ?? "/issue/{$issue['id']}"));
        return null;
    }

    /**
     * Review mode of the Pages view (editors): the contents list against what is assigned, and verify. From the queue
     * (?review=1) it also leads to the next issue; from Check pages it shows while the issue is still in the queue.
     */
    private function reviewMode(array $issue, array $pages): ?array
    {
        $queued = isset($_GET['review']);
        if (!($queued || isset($_GET['check']) && $issue['status'] === 'review')
            || !Accounts::canEdit($this->auth->user())) {
            return null;
        }
        [$group, $sort, $only] = self::reviewParams();
        return ['queued' => $queued, 'group' => $group, 'sort' => $sort, 'only' => $only, 'list' => self::reviewList($group, $sort, $only), 'compare' => Review::compare($issue, $pages),
            'next' => (new Review($this->pdo))->next($this->queueImprints($only), $group, $sort, (int) $issue['id']),
            'story' => ($arc = $this->lib->arc((int) ($_GET['story'] ?? 0))) && (int) $arc['imprint_id'] === (int) $issue['imprint_id']
                ? ['id' => (int) $arc['id'], 'label' => Library::storyName($arc['series_name'], $arc['title'])] : null];
    }

    /** The queue list this editor last looked at (its page, group and sort), else the queue for this group and sort. */
    private static function reviewList(string $group = 'all', string $sort = 'worst', string $only = ''): string
    {
        return self::back($_SESSION['review_list'] ?? '/review?' . http_build_query(['f' => $group, 'sort' => $sort, 'i' => $only ?: null]));
    }

    /** @return array{0: string, 1: string, 2: string} valid queue group, sort and imprint code ('' = all) from a request */
    private static function reviewParams(?array $in = null): array
    {
        $in ??= $_GET;
        return [array_key_exists($in['f'] ?? '', Review::GROUPS) ? $in['f'] : 'all',
            array_key_exists($in['sort'] ?? '', Review::SORTS) ? $in['sort'] : 'worst',
            is_string($in['i'] ?? null) && preg_match('/^[\w-]{1,40}$/', $in['i']) ? $in['i'] : ''];
    }

    /** @return list<int>|null the queue's imprints: those this account may see, narrowed to one by code ('' = all) */
    private function queueImprints(string $only): ?array
    {
        $ids = $this->accounts->imprintIds($this->auth->user());
        if ($only === '') {
            return $ids;
        }
        $id = array_search($only, array_column($this->lib->imprints(), 'code', 'id'), true);
        return $id === false || ($ids !== null && !in_array((int) $id, $ids, true)) ? [] : [(int) $id];
    }

    /** 404 unless the signed-in account may see this imprint (404, not 403: no hint that it exists). */
    private function visible(int|string $imprintId): void
    {
        $ids = $this->accounts->imprintIds($this->auth->user());
        if ($ids !== null && !in_array((int) $imprintId, $ids, true)) {
            throw new NotFound("imprint $imprintId");
        }
    }

    /**
     * Set a one-off message (with an edit to offer undo for) for the next page, or take it: null when there is none.
     * @return array{message: string, undo: ?int}|null
     */
    private static function flash(?string $message = null, ?int $undo = null): ?array
    {
        if ($message !== null) {
            $_SESSION['flash'] = ['message' => $message, 'undo' => $undo];
            return null;
        }
        $m = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        return is_array($m) ? $m : null;
    }

    /**
     * A same-site path to go back to after a form, or / (never another site). Browsers read "/\\x" like "//x", a
     * link to another host, so a backslash or control character anywhere is refused too.
     */
    public static function back(mixed $to): string
    {
        $to = (string) $to;
        return str_starts_with($to, '/') && !str_starts_with($to, '//') && !preg_match('/[\\\\\x00-\x1f]/', $to) ? $to : '/';
    }

    private static function redirect(string $to): void
    {
        header('Location: ' . $to, true, 303);
    }

    /** "Issue" -> "Issues", "Volume" -> "Volumes". */
    private static function plural(string $label): string
    {
        return $label . 's';
    }

    private function issue(string $id): string
    {
        $issue = $this->lib->issue((int) $id) ?? throw new NotFound($id);
        $this->visible($issue['imprint_id']);
        $label = issueName($issue['number_label'], $issue['number']);
        // Everyone gets the contents; editors can switch to the page sheet ("Check pages") to fix the scan
        $check = Accounts::canEdit($this->auth->user()) && (isset($_GET['check']) || isset($_GET['review']));
        $contents = [];
        $last = null;
        foreach ($this->lib->issuePages((int) $id) as $p) {
            if ($p['episode_id'] !== null && $p['episode_id'] !== $last && !$p['missing']) {
                $contents[] = ['arc_id' => (int) $p['arc_id'], 'page' => (int) $p['id'], 'ep_no' => $p['ep_no'], 'episode_id' => $p['episode_id'],
                    'name' => Library::storyName($p['series_name'], $p['arc_title'])];
            }
            $last = $p['episode_id'];
        }
        if ($check) { // the issue reader leads back here while this is the issue being checked
            $_SESSION['review_issue'] = ['id' => (int) $id, 'url' => $_SERVER['REQUEST_URI'] ?? "/issue/$id?check=1"];
        } elseif (($_SESSION['review_issue']['id'] ?? 0) === (int) $id) {
            unset($_SESSION['review_issue']); // back to reading it
        }
        // Checking stays in the review trail: Review > issue > Check pages, not the reading trail
        return View::render('issue', "{$issue['imprint_name']} $label", $check ? [
            ['Review', self::reviewList(...self::reviewParams())],
            ["{$issue['imprint_name']} $label", "/issue/{$issue['id']}"],
            ['Check pages', null],
        ] : [
            [$issue['imprint_name'], "/i/{$issue['imprint_code']}"],
            [self::plural($issue['number_label']), "/i/{$issue['imprint_code']}/issues"],
            [$label, null],
        ], [
            'issue' => $issue, 'check' => $check, 'contents' => $contents, 'names' => $check ? $this->lib->seriesNames() : [],
            // editors see hidden pages on the sheet, marked: the preview of what readers never see
            'pages' => $pages = $this->lib->issuePages((int) $id, $check),
            'review' => $this->reviewMode($issue, $pages),
            'suggestions' => $check && ($imprint = $this->config->imprint($issue['imprint_code']))
                ? Review::suggestions($imprint, (int) $issue['number'], $pages) : [],
            'stories' => array_map(fn(array $r) => ['id' => (int) $r['id'], 'label' => Library::storyName($r['series'], $r['title'])
                . (isset($r['from']) ? ' · in ' . issueName($issue['number_label'], $r['from']) : '')],
                $this->lib->issueStories($issue)),
            'prev' => $this->lib->neighbour($issue, -1),
            'next' => $this->lib->neighbour($issue, 1),
            'read' => isset((new Bookmarks($this->pdo))->finished((int) $this->auth->user()['id'], 'issue')[(int) $id]),
        ]);
    }

    private function pageImage(string $id): null
    {
        $page = $this->lib->page((int) $id) ?? throw new NotFound($id);
        $this->visible($page['imprint_id']);
        $w = filter_var($_GET['w'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4000]]);
        (new Images($this->config))->servePage($page, $w === false || $w === null ? null : Images::bucket($w));
        return null;
    }

    private function thumbImage(string $id): null
    {
        $page = $this->lib->page((int) $id) ?? throw new NotFound($id);
        $this->visible($page['imprint_id']);
        (new Images($this->config))->serveThumb($page);
        return null;
    }

    private function status(): string
    {
        $missingIndex = [];
        foreach ($this->config->imprints as $imprint) {
            $missingIndex[$imprint->name] = $this->unindexedFiles($imprint);
        }
        [$nightly, $scans] = $this->scanState();
        $codeOf = array_column(Db::all($this->pdo, 'SELECT id, code FROM imprint'), 'code', 'id');
        return View::render('status', 'Status', [['Status', null]], [
            'running' => self::running($nightly, $scans),
            'status' => $this->lib->status(),
            'unindexed' => $missingIndex,
            'scans' => $scans,
            // the live queue, as the Review page counts it: the scan's own count goes stale as issues are checked
            'queued' => array_count_values(array_map(fn(array $r) => $codeOf[$r['imprint_id']], (new Review($this->pdo))->queue(null))),
            'codes' => array_column(array_map(fn($m) => ['n' => $m->name, 'c' => $m->code], $this->config->imprints), 'c', 'n'),
            'nightly' => $nightly,
            'scan_requested' => is_file($this->scanRequest()) ? filemtime($this->scanRequest()) : null,
            'cache_bytes' => self::dirSize($this->config->data . '/cache'),
            'cache_cap' => $this->config->pageCacheBytes,
        ]);
    }

    /**
     * Run the nightly job now: the request file starts it through deploy/comicreader-nightly.path. The job deletes the
     * file as it starts; a request made while it runs starts it again once it finishes.
     */
    private function scanNow(): null
    {
        if (self::running(...$this->scanState())) {
            self::flash('A scan is already running.');
        } else {
            if (!is_file($this->scanRequest())) {
                file_put_contents($this->scanRequest(), $this->auth->user()['username'] . "\n");
            }
            self::flash('Scan requested. If the nightly job is set up to watch for it, it starts within a few seconds.');
        }
        self::redirect('/status');
        return null;
    }

    /** @return array{0: ?array, 1: array<string, array>} the nightly job's step, and each imprint's scan progress */
    private function scanState(): array
    {
        $scans = [];
        foreach ($this->config->imprints as $imprint) {
            $scans[$imprint->name] = self::readJson($imprint->index . '/progress.json');
        }
        return [self::readJson($this->config->data . '/nightly.json'), array_filter($scans)];
    }

    /**
     * Is the nightly job running? Its file says so until it finishes; a job that died leaves it saying so for good,
     * so it also has to have shown signs of life (a step, or an issue scanned) in the last 45 minutes.
     */
    private static function running(?array $nightly, array $scans): bool
    {
        if ($nightly === null || $nightly['finished']) {
            return false;
        }
        $last = max([(int) $nightly['updated'], ...array_map(fn(array $p) => (int) ($p['updated'] ?? 0), $scans)]);
        return time() - $last < 2700;
    }

    private function scanRequest(): string
    {
        return $this->config->data . '/scan-now';
    }

    /** Issues in the library folder (as the scanner finds them) with no row in the issue table yet. */
    private function unindexedFiles(Imprint $imprint): ?array
    {
        if (!is_dir($imprint->library)) {
            return null;
        }
        $known = array_fill_keys(array_column(Db::all($this->pdo, 'SELECT i.file FROM issue i
            JOIN imprint m ON m.id = i.imprint_id WHERE m.code = ?', [$imprint->code]), 'file'), true);
        return array_values(array_filter(Scan\Scanner::files($imprint), fn(string $file) => !isset($known[$file])));
    }

    /** A small JSON status file written by the scanner or the scheduled job, or null if missing or unreadable. */
    private static function readJson(string $path): ?array
    {
        $data = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;
        return is_array($data) ? $data : null;
    }

    private static function dirSize(string $dir): int
    {
        if (!is_dir($dir)) {
            return 0;
        }
        $size = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $size += $f->getSize();
        }
        return $size;
    }

    private static function arcCrumbs(array $arc): array
    {
        return [
            [$arc['imprint_name'], "/i/{$arc['imprint_code']}"],
            [$arc['series_name'], "/series/{$arc['series_id']}"],
            [Library::title($arc['title']), null],
        ];
    }
}
