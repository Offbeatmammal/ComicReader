<?php
/** @var string $title @var list<array{0: string, 1: ?string}> $crumbs @var string $content @var string $bodyClass */
use function ComicReader\h;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="color-scheme" content="light dark">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="Comics">
<meta name="theme-color" content="#1e1b4b">
<link rel="icon" href="/app-icons/favicon.svg" type="image/svg+xml">
<link rel="icon" href="/app-icons/favicon-32.png" sizes="32x32" type="image/png">
<link rel="apple-touch-icon" href="/app-icons/apple-touch-icon.png">
<link rel="manifest" href="/manifest.webmanifest">
<title><?= h($title) ?> · Comic Reader</title>
<link rel="stylesheet" href="/style.css?v=<?= filemtime(dirname(__DIR__) . '/public/style.css') ?>">
</head>
<body<?= $bodyClass !== '' ? ' class="' . h($bodyClass) . '"' : '' ?>>
<a class="skip" href="#main">Skip to content</a>
<div class="topbar">
  <header>
    <a class="brand" href="/">Comic Reader</a>
    <?php if ($user): ?>
      <nav class="account-nav" aria-label="Account">
        <?php if ($canEdit): ?><a href="<?= h($reviewHref ?? '/review') ?>">Review<?= $reviewCount ? ' (' . $reviewCount . ')' : '' ?></a><?php endif ?>
        <?php if ($user['is_admin']): ?><a class="admin-link" href="/admin/users">Accounts</a> <a class="admin-link" href="/status">Status</a><?php endif ?>
        <a href="/account"><?= h($user['username']) ?><?= $user['reader_view'] ?? false ? ' (reader view)' : '' ?></a>
        <?php if ($passwords): ?><form method="post" action="/logout" class="sign-out"><?= ComicReader\View::csrfField() ?><button class="link">Sign out</button></form><?php endif ?>
      </nav>
    <?php endif ?>
  </header>
  <?php if ($user && $crumbs): // Home is the top: no one-item trail repeating its heading ?>
    <nav aria-label="Breadcrumb">
      <ol>
        <li><?= $crumbs ? '<a href="/">Library</a>' : '<span aria-current="page">Library</span>' ?></li>
        <?php foreach ($crumbs as [$label, $href]): ?>
          <li><?= $href !== null ? '<a href="' . h($href) . '">' . h($label) . '</a>' : '<span aria-current="page">' . h($label) . '</span>' ?></li>
        <?php endforeach ?>
      </ol>
    </nav>
  <?php endif ?>
</div>
<main id="main">
<?php if ($flash && $bodyClass !== 'reader') require __DIR__ . '/_flash.php' // the reader shows it in its controls ?>
<?= $content ?>
</main>
<footer>Comic Reader · private library</footer>
<?php if ($user): ?><script src="/app.js?v=<?= filemtime(dirname(__DIR__) . '/public/app.js') ?>" defer></script><?php endif ?>
<?php if ($user && $bodyClass !== 'reader'): // thumbnails: hover to see a page large, pinch or − + to resize ?><script src="/magnify.js?v=<?= filemtime(dirname(__DIR__) . '/public/magnify.js') ?>" defer></script><?php endif ?>
<?php if ($canEdit): ?><script src="/arm.js?v=<?= filemtime(dirname(__DIR__) . '/public/arm.js') ?>" defer></script><?php endif ?>
</body>
</html>
