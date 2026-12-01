<?php

declare(strict_types=1);

// Account tasks on the server, for when nobody can sign in yet. Run as the web server's user.
//   php bin/user.php add alice --admin    create an account (a superuser with --admin), then set its password
//   php bin/user.php password alice       set a password (asked for twice, not shown)
//   php bin/user.php list                 list accounts

namespace ComicReader;

require dirname(__DIR__) . '/src/bootstrap.php';

$config = boot();
$accounts = new Accounts(Db::open($config));
[, $command, $username] = $argv + [1 => '', 2 => ''];

match ($command) {
    'list' => array_map(fn(array $a) => printf("%-20s %s%s\n", $a['username'], $a['is_admin'] ? 'superuser' : 'user',
        $a['pass_hash'] === null ? ', no password' : ''), $accounts->all()),
    'add' => addAccount($accounts, $username, in_array('--admin', $argv, true)),
    'password' => setPassword($accounts, $username),
    default => fwrite(STDERR, "usage: php bin/user.php add <username> [--admin] | password <username> | list\n") && exit(2),
};

function addAccount(Accounts $accounts, string $username, bool $admin): void
{
    if ($accounts->byName($username) !== null) {
        exit("There is already an account called '$username'.\n");
    }
    try {
        $accounts->ensure($username, $admin);
    } catch (\InvalidArgumentException $e) {
        exit($e->getMessage() . "\n");
    }
    echo "Account $username created" . ($admin ? ' (superuser)' : '') . ".\n";
    setPassword($accounts, $username);
}

function setPassword(Accounts $accounts, string $username): void
{
    $account = $accounts->byName($username) ?? exit("No account called '$username'.\n");
    echo 'Rules: ' . implode('; ', Password::RULES) . "\n";
    $first = ask('New password: ');
    if ($first !== ask('Type it again: ')) {
        exit("They don't match. Nothing changed.\n");
    }
    try {
        $accounts->setPassword((int) $account['id'], $first, false);
    } catch (\InvalidArgumentException $e) {
        exit($e->getMessage() . " Nothing changed.\n");
    }
    echo "Password set for {$account['username']}. Any existing sessions are signed out.\n";
}

/** Read a line without echoing it to the terminal. */
function ask(string $prompt): string
{
    echo $prompt;
    shell_exec('stty -echo 2>/dev/null');
    $line = rtrim((string) fgets(STDIN), "\r\n");
    shell_exec('stty echo 2>/dev/null');
    echo "\n";
    return $line;
}
