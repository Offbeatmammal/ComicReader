<?php

declare(strict_types=1);

namespace ComicReader;

/**
 * Sessions, sign-in and CSRF. Sessions live in {data}/sessions.
 *
 * Who the visitor is depends on 'sign_in' in config.php:
 *  - accounts: usernames and passwords kept here. Without "stay signed in" the cookie ends with the browser; with
 *    it, a selector:validator token in a long-lived cookie starts a new session when needed.
 *  - proxy:    a reverse proxy that has already signed the visitor in names them in a header ('user_header').
 *              Only requests from 'trusted_proxies' are believed. Unknown names get an account with no access
 *              until an admin gives them some.
 *  - none:     no sign-in. Everyone is the first superuser: for a single reader on a home network.
 * Behind a proxy, the client address and scheme headers are believed only from 'trusted_proxies'.
 */
final class Auth
{
    public const array MODES = ['accounts', 'proxy', 'none'];

    private const string REMEMBER = 'cr_remember';
    private const int REMEMBER_TTL = 400 * 86400; // the longest cookie lifetime browsers keep
    public const int IDLE = 12 * 3600;            // a session not used for this long is deleted (bin/vacuum.php)
    /** A real hash of a random string nobody knows, checked when the username does not exist (same cost, same time). */
    private const string DUMMY_HASH = '$2y$12$U.mQi3L7Lm8QotinqtybAeWJNjU0VmHz2UJsoJJ.fKpr0j0J5ZwH.';

    private ?array $account = null;
    private bool $loaded = false;

    public function __construct(private readonly Accounts $accounts, private readonly Config $config) {}

    public function start(): void
    {
        $dir = $this->config->data . '/sessions';
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        session_save_path($dir);
        ini_set('session.gc_maxlifetime', (string) self::IDLE);
        ini_set('session.use_strict_mode', '1');
        session_name('cr_session');
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $this->https(),
            'httponly' => true, 'samesite' => 'Lax']);
        session_start();
    }

    /** Are passwords managed here? Otherwise there is nothing to sign in or out of. */
    public function usesPasswords(): bool
    {
        return $this->config->signIn === 'accounts';
    }

    /** The signed-in account, or null. */
    public function user(): ?array
    {
        if ($this->loaded) {
            return $this->account;
        }
        $this->loaded = true;
        $account = match ($this->config->signIn) {
            'accounts' => $this->sessionAccount(),
            'proxy' => $this->proxyAccount(),
            'none' => $this->accounts->owner(),
        };
        if ($account === null) {
            return $this->account = null;
        }
        $account['reader_view'] = $account['reader_view'] && ($account['is_admin'] || $account['can_edit']);
        if ($account['reader_view']) {
            // "See the site as a reader" (Your account): drop editing and admin until it is turned off there
            $account = ['is_admin' => 0, 'can_edit' => 0,
                'all_imprints' => $account['is_admin'] ? 1 : $account['all_imprints']] + $account;
        }
        return $this->account = $account;
    }

    /** The proxy's signed-in user, when the request really came through the proxy. */
    private function proxyAccount(): ?array
    {
        $name = trim((string) ($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $this->config->userHeader))] ?? ''));
        if ($name === '' || !$this->fromProxy()) {
            return null;
        }
        try {
            return $this->accounts->ensure($name);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** The session's account. Signs out sessions from before the account's last password change. */
    private function sessionAccount(): ?array
    {
        $id = $_SESSION['account'] ?? null;
        if ($id === null && isset($_COOKIE[self::REMEMBER])) {
            $id = $this->accounts->useToken((string) $_COOKIE[self::REMEMBER], self::REMEMBER_TTL);
            if ($id === null) {
                $this->forgetCookie();
            } else {
                session_regenerate_id(true);
                $_SESSION['account'] = $id;
                $_SESSION['since'] = time();
                $this->rememberCookie((string) $_COOKIE[self::REMEMBER]); // same token, cookie expiry pushed back
            }
        }
        $account = $id === null ? null : $this->accounts->find((int) $id);
        if ($account === null || $account['pass_hash'] === null || ($_SESSION['since'] ?? 0) < $account['password_changed_at']) {
            unset($_SESSION['account'], $_SESSION['since']);
            return null;
        }
        return $account;
    }

    /** @return string|null error message for the form, null when signed in */
    public function login(string $username, string $password, bool $remember, RateLimit $limit): ?string
    {
        $ip = $this->clientIp();
        if (!$limit->signinOpen($username, $ip)) {
            return 'Too many tries. Wait a few minutes and try again.';
        }
        $account = $this->accounts->byName($username);
        // Always run password_verify, so a missing username takes as long as a wrong password.
        $hash = $account['pass_hash'] ?? self::DUMMY_HASH;
        if (!password_verify($password, $hash) || $account === null || $account['pass_hash'] === null) {
            $limit->signinFailed($username, $ip);
            return 'That username and password don’t match an account.';
        }
        session_regenerate_id(true);
        $_SESSION['account'] = (int) $account['id'];
        $_SESSION['since'] = time();
        if ($remember) {
            $this->rememberCookie($this->accounts->issueToken((int) $account['id'], self::REMEMBER_TTL));
        }
        $this->loaded = false;
        return null;
    }

    public function logout(): void
    {
        if (isset($_COOKIE[self::REMEMBER])) {
            $this->accounts->dropToken((string) $_COOKIE[self::REMEMBER]);
            $this->forgetCookie();
        }
        $_SESSION = [];
        session_regenerate_id(true);
        $this->account = null;
    }

    /** After the user changes their own password: keep this session signed in (others are signed out). */
    public function refresh(): void
    {
        $_SESSION['since'] = time();
        $this->loaded = false;
    }

    public function csrf(): string
    {
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
    }

    public function checkCsrf(): bool
    {
        return is_string($_POST['csrf'] ?? null) && hash_equals($this->csrf(), $_POST['csrf']);
    }

    /** The visitor's address: the proxy's client-address header when the request comes from a trusted proxy. */
    public function clientIp(): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $header = 'HTTP_' . strtoupper(str_replace('-', '_', $this->config->clientIpHeader));
        // X-Forwarded-For lists every hop; the last one was added by our own proxy
        $parts = explode(',', (string) ($_SERVER[$header] ?? ''));
        $forwarded = trim(end($parts));
        return $this->fromProxy() && filter_var($forwarded, FILTER_VALIDATE_IP) ? $forwarded : $remote;
    }

    public function https(): bool
    {
        return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'
            || ($this->fromProxy() && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    }

    private function fromProxy(): bool
    {
        return in_array($_SERVER['REMOTE_ADDR'] ?? '', $this->config->trustedProxies, true);
    }

    private function rememberCookie(string $value): void
    {
        setcookie(self::REMEMBER, $value, ['expires' => time() + self::REMEMBER_TTL, 'path' => '/',
            'secure' => $this->https(), 'httponly' => true, 'samesite' => 'Lax']);
    }

    private function forgetCookie(): void
    {
        setcookie(self::REMEMBER, '', ['expires' => 1, 'path' => '/', 'secure' => $this->https(),
            'httponly' => true, 'samesite' => 'Lax']);
    }
}
