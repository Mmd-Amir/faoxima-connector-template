<?php
declare(strict_types=1);

namespace Faoxima\Setup;

use Faoxima\ApiError;
use Faoxima\Auth;
use Faoxima\UpstreamClient;
use Faoxima\Config;
use Faoxima\Context;
use Faoxima\Crypto;
use Faoxima\Db;
use Faoxima\Handlers\Health;
use Faoxima\Schema;
use Faoxima\ServiceMapper;
use Faoxima\UpstreamException;

/**
 * Web installer (mode "setup", /faoxima-setup/) and admin panel (mode "admin",
 * /faoxima-admin/) for hosts without Terminal access.
 *
 * Setup is opened with the code in faoxima-app/setup-code.txt (readable only
 * through the host's File Manager). At the end it creates the admin account
 * (random username + password, shown once, stored as a password hash).
 * Both: HTTPS only, CSRF tokens, strict session cookie, throttled logins.
 */
final class Installer
{
    public const MODE_SETUP = 'setup';
    public const MODE_ADMIN = 'admin';

    private const SESSION_TTL = 1800;
    private const SESSION_MAX = 43200;
    private const ADMIN_PAGES = [
        'home' => 'داشبورد',
        'services' => 'سرویس‌ها',
        'keys' => 'کلیدهای کانکتور',
        'panel' => 'اتصال به پنل',
        'plans' => 'پلن‌ها و تنظیمات',
        'account' => 'حساب مدیر',
        'logs' => 'گزارش‌ها',
    ];
    private const SETUP_ACTIONS = ['logout', 'fix_index', 'save_db', 'save_panel', 'save_plans', 'create_key', 'revoke_key', 'self_test', 'mark_done', 'lock', 'reset_admin'];
    private const ADMIN_ACTIONS = ['logout', 'save_panel', 'save_plans', 'import_sample_plan', 'create_key', 'revoke_key', 'change_account'];
    private const STEPS = [
        'req' => 'پیش‌نیازها',
        'db' => 'دیتابیس',
        'panel' => 'اتصال به پنل',
        'plans' => 'تنظیمات و پلن‌ها',
        'keys' => 'کلید کانکتور',
        'finish' => 'بررسی نهایی',
    ];
    private const NAME_RE = '/^[A-Za-z0-9._:\-]{1,64}$/';
    private const PLAN_RE = '/^[A-Za-z0-9][A-Za-z0-9._:\-]{0,100}$/';

    private ?array $cfg = null;
    private ?bool $isNew = null;

    public function __construct(private string $appDir, private string $setupDir, private string $mode = self::MODE_SETUP)
    {
    }

    private function isAdmin(): bool
    {
        return $this->mode === self::MODE_ADMIN;
    }

    // =================================================================== flow

    public function run(): void
    {
        View::headers($this->isAdmin());
        if (!$this->isAdmin() && is_file($this->appDir . '/setup.disabled')) {
            echo View::page('نصب‌کننده قفل است', View::lockedPage());
            return;
        }
        if (!$this->isHttps()) {
            echo View::page('HTTPS لازم است', View::httpsPage());
            return;
        }
        if ($this->isAdmin() && !$this->adminReady()) {
            echo View::page('پنل مدیریت هنوز فعال نیست', View::adminNotReady(), '', null, true);
            return;
        }
        $this->startSession();
        if ($this->isAdmin()) {
            $this->runAdmin();
            return;
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $action = (string)($_POST['action'] ?? '');
            $page = $this->pageName((string)($_POST['page'] ?? ''));
            if (!hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
                $this->flash('err', 'نشست منقضی شده بود؛ دوباره تلاش کنید.');
                $this->redirect($page);
            }
            if ($action === 'login') {
                $this->login();
                $this->redirect(null);
            }
            if (!$this->authed()) {
                $this->redirect(null);
            }
            try {
                $next = $this->handle($action) ?? $page;
            } catch (\Throwable $e) {
                error_log('faoxima setup: ' . get_class($e) . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
                $this->flash('err', 'خطای غیرمنتظره (' . (new \ReflectionClass($e))->getShortName() . '). جزئیات در faoxima-app/logs/php-error.log');
                $next = $page;
            }
            if ($action === 'logout') {
                $this->redirect(null);
            }
            $this->redirect($next);
        }

        if (!$this->authed()) {
            $this->ensureCode();
            echo View::page('ورود', View::login($this->appDir . '/setup-code.txt', $this->takeFlash(), $_SESSION['csrf']));
            return;
        }

        $done = $this->progress();
        $page = $this->pageName((string)($_GET['p'] ?? ''));
        if ($page === '' || !$this->accessible($page, $done)) {
            $page = $this->defaultPage($done);
        }
        $nav = View::steps(self::STEPS, $done, $page, fn (string $p): bool => $this->accessible($p, $done));
        $body = View::flash($this->takeFlash()) . $this->render($page, $done);
        echo View::page(self::STEPS[$page], $body, $nav, $_SESSION['csrf']);
    }

    /** Admin panel: same request cycle, username/password login, management pages. */
    private function runAdmin(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $action = (string)($_POST['action'] ?? '');
            $page = isset(self::ADMIN_PAGES[(string)($_POST['page'] ?? '')]) ? (string)$_POST['page'] : 'home';
            if (!hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
                $this->flash('err', 'نشست منقضی شده بود؛ دوباره تلاش کنید.');
                $this->redirect($page);
            }
            if ($action === 'login') {
                $this->adminLogin();
                $this->redirect(null);
            }
            if (!$this->authed()) {
                $this->redirect(null);
            }
            try {
                $next = $this->handle($action) ?? $page;
            } catch (\Throwable $e) {
                error_log('faoxima admin: ' . get_class($e) . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
                $this->flash('err', 'خطای غیرمنتظره (' . (new \ReflectionClass($e))->getShortName() . ').');
                $next = $page;
            }
            $this->redirect($action === 'logout' ? null : $next);
        }

        if (!$this->authed()) {
            echo View::page('ورود به پنل مدیریت', View::adminLogin($this->takeFlash(), (string)$_SESSION['csrf']), '', null, true);
            return;
        }
        $page = (string)($_GET['p'] ?? 'home');
        if (!isset(self::ADMIN_PAGES[$page])) {
            $page = 'home';
        }
        $nav = View::menu(self::ADMIN_PAGES, $page, (string)($this->cfg()['admin']['username'] ?? ''));
        $body = View::flash($this->takeFlash()) . $this->renderAdmin($page);
        echo View::page(self::ADMIN_PAGES[$page], $body, $nav, (string)$_SESSION['csrf'], true);
    }

    private function handle(string $action): ?string
    {
        $allowed = $this->isAdmin() ? self::ADMIN_ACTIONS : self::SETUP_ACTIONS;
        if (!in_array($action, $allowed, true)) {
            return null;
        }
        return match ($action) {
            'change_account' => $this->changeAccount(),
            'reset_admin' => $this->resetAdmin(),
            'logout' => $this->logout(),
            'fix_index' => $this->fixIndex(),
            'save_db' => $this->saveDb(),
            'save_panel' => $this->savePanel(),
            'save_plans' => $this->withPlanLock(fn (): string => $this->savePlans()),
            'import_sample_plan' => $this->withPlanLock(fn (): string => $this->importSamplePlan()),
            'create_key' => $this->createKey(),
            'revoke_key' => $this->revokeKey(),
            'self_test' => $this->selfTest(),
            'mark_done' => $this->markDone(),
            'lock' => $this->lock(),
            default => null,
        };
    }

    private function render(string $page, array $done): string
    {
        $c = $this->cfg();
        $csrf = (string)$_SESSION['csrf'];
        return match ($page) {
            'req' => View::requirements($this->requirements(), $this->appDir, $done['req'], $csrf),
            'db' => View::database($c['db'] ?? [], (bool)$this->flag('db_ok'), $this->old(), $csrf),
            'panel' => View::panel($c['upstream'] ?? [], $this->cfg()['setup'] ?? [], $this->old(), $csrf),
            'plans' => View::plans($c, $this->activeKeyCount() > 0, $csrf),
            'keys' => View::keys($this->keyRows(), $this->takeNewKey(), (string)$this->flag('installation_id'), $csrf, true),
            'finish' => View::finish(
                $this->baseUrl(),
                'https://' . $this->host() . rtrim(dirname($this->basePath()), '/'),
                $_SESSION['selftest'] ?? null,
                (bool)$this->flag('installed_at'),
                $this->appDir,
                $csrf,
                $this->adminInfo()
            ),
        };
    }

    private function renderAdmin(string $page): string
    {
        $c = $this->cfg();
        $csrf = (string)$_SESSION['csrf'];
        return match ($page) {
            'home' => View::home($this->healthBody(), $this->stateCounts(), $this->activeKeyCount(), $this->baseUrl()),
            'services' => isset($_GET['id']) ? $this->serviceDetail((string)$_GET['id']) : $this->servicesPage(),
            'keys' => View::keys($this->keyRows(), $this->takeNewKey(), (string)$this->flag('installation_id'), $csrf, false),
            'panel' => View::panel($c['upstream'] ?? [], $c['setup'] ?? [], $this->old(), $csrf),
            'plans' => View::plans($c, $this->activeKeyCount() > 0, $csrf) . View::samplePlans($c, $csrf),
            'account' => View::account((string)($c['admin']['username'] ?? ''), $csrf),
            'logs' => View::logs($this->logLines(200)),
        };
    }

    // ================================================================ session

    private function startSession(): void
    {
        $path = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/') . '/';
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name($this->isAdmin() ? 'FXADMIN' : 'FXSETUP');
        session_set_cookie_params(['lifetime' => 0, 'path' => $path, 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
        session_start();
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
        }
        if (!empty($_SESSION['auth_at'])) {
            $idle = time() - (int)($_SESSION['seen'] ?? 0) > self::SESSION_TTL;
            $tooOld = time() - (int)$_SESSION['auth_at'] > self::SESSION_MAX;
            // A password or username change logs out every other admin session.
            $stale = $this->isAdmin() && (int)($_SESSION['ver'] ?? -1) !== (int)($this->cfg()['admin']['session_version'] ?? 0);
            if ($idle || $tooOld || $stale) {
                $_SESSION = ['csrf' => bin2hex(random_bytes(16))];
                $this->flash('info', $stale ? 'اطلاعات ورود عوض شده؛ دوباره وارد شوید.' : 'به‌دلیل بی‌فعالیتی خارج شدید.');
            }
        }
        $_SESSION['seen'] = time();
    }

    private function authed(): bool
    {
        return !empty($_SESSION['auth_at']);
    }

    private function redirect(?string $page): never
    {
        header('Location: ./' . ($page ? '?p=' . rawurlencode($page) : ''), true, 303);
        exit;
    }

    private function flash(string $type, string $text): void
    {
        $_SESSION['flash'][] = [$type, $text];
    }

    private function takeFlash(): array
    {
        $f = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        return $f;
    }

    /** Non-secret form values kept after a failed submit. */
    private function old(): array
    {
        $o = $_SESSION['old'] ?? [];
        unset($_SESSION['old']);
        return $o;
    }

    private function remember(array $values): void
    {
        $_SESSION['old'] = $values;
    }

    // ============================================================ access code

    private function ensureCode(): void
    {
        $file = $this->appDir . '/setup-code.txt';
        if (is_file($file) && trim((string)file_get_contents($file)) !== '') {
            return;
        }
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 25; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            if ($i % 5 === 4 && $i < 24) {
                $code .= '-';
            }
        }
        file_put_contents($file, $code . "\n", LOCK_EX);
        @chmod($file, 0600);
    }

    /**
     * Failed-login counter per client IP (10 per 15 minutes), kept in the private logs folder.
     * $result: null = only check, true = success (reset), false = failure (count).
     */
    private function throttle(?bool $result): bool
    {
        $file = $this->appDir . '/logs/' . ($this->isAdmin() ? 'admin' : 'setup') . '-throttle.json';
        $ip = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''));
        $data = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
        $entry = $data[$ip] ?? ['n' => 0, 't' => time()];
        if (time() - (int)$entry['t'] > 900) {
            $entry = ['n' => 0, 't' => time()];
        }
        if ($result === null) {
            return $entry['n'] < 10;
        }
        if ($result) {
            unset($data[$ip]);
        } else {
            $entry['n']++;
            $data[$ip] = $entry;
        }
        foreach ($data as $k => $e) {
            if (time() - (int)($e['t'] ?? 0) > 900) {
                unset($data[$k]);
            }
        }
        @file_put_contents($file, json_encode($data), LOCK_EX);
        return true;
    }

    private function grant(): void
    {
        session_regenerate_id(true);
        $_SESSION['auth_at'] = time();
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
        $_SESSION['ver'] = (int)($this->cfg()['admin']['session_version'] ?? 0);
    }

    private function login(): void
    {
        if (!$this->throttle(null)) {
            $this->flash('err', 'تلاش‌های ناموفق زیاد بود. ۱۵ دقیقه بعد دوباره امتحان کنید.');
            return;
        }
        $normalize = static fn (string $s): string => strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $s));
        $real = $normalize((string)@file_get_contents($this->appDir . '/setup-code.txt'));
        $given = $normalize((string)($_POST['code'] ?? ''));

        if ($real !== '' && strlen($given) === strlen($real) && hash_equals($real, $given)) {
            $this->grant();
            $this->throttle(true);
        } else {
            usleep(800000);
            $this->throttle(false);
            $this->flash('err', 'کد نصب درست نیست.');
        }
    }

    private function adminLogin(): void
    {
        if (!$this->throttle(null)) {
            $this->flash('err', 'تلاش‌های ناموفق زیاد بود. ۱۵ دقیقه بعد دوباره امتحان کنید.');
            return;
        }
        $admin = (array)($this->cfg()['admin'] ?? []);
        $user = trim((string)($_POST['username'] ?? ''));
        $pass = (string)($_POST['password'] ?? '');
        $hash = (string)($admin['password_hash'] ?? '');
        // Verify the password even for a wrong username so timing reveals nothing.
        $passOk = password_verify($pass, $hash !== '' ? $hash : '$2y$10$invalidinvalidinvalidinvalidinvalidinvalidinvalidinva');
        $userOk = hash_equals((string)($admin['username'] ?? "\0"), $user);

        if ($passOk && $userOk) {
            if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
                $c = $this->cfg();
                $c['admin']['password_hash'] = password_hash($pass, PASSWORD_DEFAULT);
                $this->saveCfg($c);
            }
            $this->grant();
            $this->throttle(true);
        } else {
            usleep(800000);
            $this->throttle(false);
            $this->flash('err', 'نام کاربری یا رمز عبور درست نیست.');
        }
    }

    // ========================================================== admin account

    private function adminReady(): bool
    {
        $c = ConfigWriter::load($this->appDir);
        return $c !== null && !empty($c['admin']['password_hash']) && !empty($c['admin']['username']);
    }

    private static function randomString(int $length, string $alphabet): string
    {
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $out;
    }

    /** Creates the admin account once, at the end of setup. Shown once. */
    private function ensureAdmin(): void
    {
        $c = $this->cfg();
        if (!empty($c['admin']['password_hash'])) {
            return;
        }
        $user = 'admin_' . self::randomString(5, 'abcdefghjkmnpqrstuvwxyz23456789');
        $pass = self::randomString(18, 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789');
        $c['admin'] = ['username' => $user, 'password_hash' => password_hash($pass, PASSWORD_DEFAULT), 'session_version' => 1];
        $this->saveCfg($c);
        $_SESSION['new_admin'] = ['username' => $user, 'password' => $pass];
    }

    /** New random password for the admin (username kept); ends all admin sessions. */
    private function resetAdmin(): string
    {
        $c = $this->cfg();
        if (empty($c['setup']['installed_at'])) {
            return 'finish';
        }
        $created = empty($c['admin']['password_hash']);
        $user = (string)($c['admin']['username'] ?? ('admin_' . self::randomString(5, 'abcdefghjkmnpqrstuvwxyz23456789')));
        $pass = self::randomString(18, 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789');
        $c['admin'] = [
            'username' => $user,
            'password_hash' => password_hash($pass, PASSWORD_DEFAULT),
            'session_version' => (int)($c['admin']['session_version'] ?? 0) + 1,
        ];
        $this->saveCfg($c);
        $_SESSION['new_admin'] = ['username' => $user, 'password' => $pass];
        $this->flash('ok', $created ? 'حساب پنل مدیریت ساخته شد.' : 'رمز جدید پنل مدیریت ساخته شد و همهٔ ورودهای قبلی باطل شدند.');
        return 'finish';
    }

    /** @return array{url:string, exists:bool, username:?string, new:?array} */
    private function adminInfo(): array
    {
        $new = $_SESSION['new_admin'] ?? null;
        unset($_SESSION['new_admin']);
        return [
            'url' => 'https://' . $this->host() . '/faoxima-admin/',
            'exists' => is_file($this->docRoot() . '/faoxima-admin/index.php'),
            'username' => isset($this->cfg()['admin']['username']) ? (string)$this->cfg()['admin']['username'] : null,
            'new' => is_array($new) ? $new : null,
        ];
    }

    private function changeAccount(): string
    {
        $c = $this->cfg();
        $current = (string)($_POST['current'] ?? '');
        if (!password_verify($current, (string)($c['admin']['password_hash'] ?? ''))) {
            usleep(500000);
            $this->flash('err', 'رمز فعلی درست نیست.');
            return 'account';
        }
        $user = trim((string)($_POST['username'] ?? ''));
        $new = (string)($_POST['new'] ?? '');
        $confirm = (string)($_POST['confirm'] ?? '');
        if (!preg_match('/^[A-Za-z0-9._\-]{3,32}$/', $user)) {
            $this->flash('err', 'نام کاربری باید ۳ تا ۳۲ حرف انگلیسی، عدد یا . _ - باشد.');
            return 'account';
        }
        if ($new !== '' && (strlen($new) < 10 || $new !== $confirm)) {
            $this->flash('err', 'رمز جدید باید حداقل ۱۰ نویسه باشد و با تکرارش یکی باشد.');
            return 'account';
        }
        $c['admin']['username'] = $user;
        if ($new !== '') {
            $c['admin']['password_hash'] = password_hash($new, PASSWORD_DEFAULT);
        }
        $c['admin']['session_version'] = (int)($c['admin']['session_version'] ?? 0) + 1;
        $this->saveCfg($c);
        $_SESSION['ver'] = $c['admin']['session_version'];
        session_regenerate_id(true);
        $this->flash('ok', 'حساب مدیر به‌روز شد. ورودهای دیگر باطل شدند.');
        return 'account';
    }

    // ============================================================ admin pages

    private function context(): Context
    {
        return new Context(Config::fromArray($this->cfg()), $this->db(), (string)($this->flag('installation_id') ?? 'faoxima-main'));
    }

    /** Same document the connector's /health returns, built in-process. */
    private function healthBody(): array
    {
        try {
            return (array)(new Health($this->context()))->handle()->body;
        } catch (\Throwable) {
            return ['status' => 'degraded', 'upstream' => ['reachable' => false, 'message' => 'بررسی ممکن نشد']];
        }
    }

    /** @return array<string,int> */
    private function stateCounts(): array
    {
        $out = ['active' => 0, 'creating' => 0, 'failed' => 0, 'deleted' => 0];
        try {
            foreach ($this->db()->all(
                'SELECT state, COUNT(*) AS n FROM fx_services WHERE installation_id = ? GROUP BY state',
                [(string)($this->flag('installation_id') ?? 'faoxima-main')]
            ) as $row) {
                $out[(string)$row['state']] = (int)$row['n'];
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    private function servicesPage(): string
    {
        $q = trim((string)($_GET['q'] ?? ''));
        $state = (string)($_GET['state'] ?? '');
        $pageNo = max(1, (int)($_GET['n'] ?? 1));
        $where = 'installation_id = ?';
        $params = [(string)($this->flag('installation_id') ?? 'faoxima-main')];
        if ($q !== '') {
            $like = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%';
            $where .= ' AND (label LIKE ? OR id LIKE ? OR upstream_username LIKE ?)';
            array_push($params, $like, $like, $like);
        }
        if (in_array($state, ['active', 'creating', 'failed', 'deleted'], true)) {
            $where .= ' AND state = ?';
            $params[] = $state;
        } else {
            $state = '';
        }
        $db = $this->db();
        $total = (int)($db->one("SELECT COUNT(*) AS n FROM fx_services WHERE $where", $params)['n'] ?? 0);
        $rows = $db->all(
            "SELECT id, label, upstream_username, plan_id, state, adopted, created_at, updated_at FROM fx_services
             WHERE $where ORDER BY created_at DESC LIMIT 50 OFFSET " . (($pageNo - 1) * 50),
            $params
        );
        return View::services($rows, $total, $pageNo, $q, $state);
    }

    private function serviceDetail(string $id): string
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\-]{0,63}$/', $id)) {
            return View::flash([['err', 'شناسهٔ سرویس معتبر نیست.']]);
        }
        $ctx = $this->context();
        $row = $ctx->repo()->find($ctx->inst, $id);
        if ($row === null) {
            return View::flash([['err', 'این سرویس پیدا نشد.']]) . '<a class="btn ghost" href="?p=services">بازگشت</a>';
        }
        $live = null;
        $error = null;
        if (in_array($row['state'], ['active', 'creating'], true) && $row['upstream_username'] !== '') {
            try {
                $res = $ctx->upstream()->getUser((string)$row['upstream_username']);
                if ($res->ok()) {
                    $live = ServiceMapper::map($ctx, $row, $res->json() ?? []);
                } else {
                    $error = $res->status === 404 ? 'این کاربر در پنل وجود ندارد.' : 'پنل پاسخ HTTP ' . $res->status . ' داد.';
                }
            } catch (\Throwable $e) {
                $error = 'پنل در دسترس نیست.';
            }
        }
        return View::serviceDetail($row, $live, $error);
    }

    /** @return list<string> newest first */
    private function logLines(int $max): array
    {
        $file = (string)($this->cfg()['log_file'] ?? $this->appDir . '/logs/connector.log');
        if (!is_file($file)) {
            return [];
        }
        $size = (int)filesize($file);
        $fh = fopen($file, 'rb');
        if ($fh === false) {
            return [];
        }
        fseek($fh, max(0, $size - 131072));
        $chunk = (string)stream_get_contents($fh);
        fclose($fh);
        $lines = array_values(array_filter(explode("\n", $chunk), static fn (string $l): bool => trim($l) !== ''));
        if ($size > 131072) {
            array_shift($lines); // first line may be cut
        }
        return array_reverse(array_slice($lines, -$max));
    }

    private function logout(): ?string
    {
        $_SESSION = ['csrf' => bin2hex(random_bytes(16))];
        session_regenerate_id(true);
        return null;
    }

    private function lock(): string
    {
        if (empty($this->cfg()['setup']['installed_at']) || !$this->adminReady()
            || !is_file(dirname($this->setupDir) . '/faoxima-admin/index.php')) {
            $this->flash('err', 'ابتدا نصب را کامل کنید و مطمئن شوید پنل مدیریت و حساب مدیر آماده‌اند.');
            return 'finish';
        }
        if (file_put_contents($this->appDir . '/setup.disabled', 'locked ' . gmdate('c') . "\n", LOCK_EX) === false) {
            $this->flash('err', 'قفل نصب‌کننده ذخیره نشد. دسترسی نوشتن پوشهٔ خصوصی را بررسی کنید.');
            return 'finish';
        }
        @unlink($this->appDir . '/setup-code.txt');
        $_SESSION = [];
        header('Location: ../faoxima-admin/', true, 303);
        exit;
    }

    // ================================================================= config

    private function cfg(): array
    {
        if ($this->cfg === null) {
            $loaded = ConfigWriter::load($this->appDir);
            $this->isNew = $loaded === null;
            $this->cfg = $loaded ?? ConfigWriter::defaults($this->appDir);
        }
        return $this->cfg;
    }

    private function saveCfg(array $c): void
    {
        ConfigWriter::save($this->appDir, $c);
        $this->cfg = $c;
        $this->isNew = false;
    }

    private function flag(string $key): mixed
    {
        return $this->cfg()['setup'][$key] ?? null;
    }

    private function db(): Db
    {
        return new Db((array)($this->cfg()['db'] ?? []));
    }

    // ================================================================= steps

    /** @return array<string,bool> */
    private function progress(): array
    {
        $keys = (bool)$this->flag('plans_ok') && $this->activeKeyCount() > 0;
        return [
            'req' => $this->requirementsOk(),
            'db' => (bool)$this->flag('db_ok'),
            'panel' => (bool)$this->flag('panel_ok'),
            'plans' => (bool)$this->flag('plans_ok'),
            'keys' => $keys,
            'finish' => (bool)$this->flag('installed_at'),
        ];
    }

    private function accessible(string $page, array $done): bool
    {
        foreach (array_keys(self::STEPS) as $step) {
            if ($step === $page) {
                return true;
            }
            if (!$done[$step]) {
                return false;
            }
        }
        return false;
    }

    private function defaultPage(array $done): string
    {
        foreach (array_keys(self::STEPS) as $step) {
            if (!$done[$step]) {
                return $step;
            }
        }
        return 'finish';
    }

    private function pageName(string $p): string
    {
        return isset(self::STEPS[$p]) ? $p : '';
    }

    // ========================================================== requirements

    private function docRoot(): string
    {
        $root = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
        return $root === false ? '' : str_replace('\\', '/', $root);
    }

    private function basePath(): string
    {
        return (string)($this->cfg()['base_path'] ?? '/faoxima/v1');
    }

    /** Folder of the API's index.php: <docroot>/faoxima/v1 (older uploads: <docroot>/faoxima). */
    private function publicDir(): string
    {
        $v1 = $this->docRoot() . rtrim($this->basePath(), '/');
        if (is_file($v1 . '/index.php')) {
            return $v1;
        }
        $old = $this->docRoot() . rtrim(dirname($this->basePath()), '/');
        return is_file($old . '/index.php') ? $old : $v1;
    }

    private function indexTarget(): ?string
    {
        $file = $this->publicDir() . '/index.php';
        $code = is_file($file) ? (string)file_get_contents($file) : '';
        if (!str_contains($code, 'Faoxima\\App')) {
            return null;
        }
        if (preg_match('/^\$appDir = dirname\(__DIR__, ([1-9])\) \. \'\/faoxima-app\';$/m', $code, $m)) {
            $path = dirname($this->publicDir(), (int)$m[1]) . '/faoxima-app';
        } elseif (preg_match('/^\$appDir = \'((?:[^\'\\\\]|\\\\.)*)\';$/m', $code, $m)) {
            $path = str_replace(['\\\'', '\\\\'], ['\'', '\\'], $m[1]);
        } else {
            return null;
        }
        $real = realpath($path);
        return $real === false ? null : str_replace('\\', '/', $real);
    }

    private function fixIndex(): string
    {
        $file = $this->publicDir() . '/index.php';
        $code = is_file($file) ? (string)file_get_contents($file) : '';
        if (!str_contains($code, 'Faoxima\\App')) {
            $this->flash('err', 'فایل index.php کانکتور پیدا نشد.');
            return 'req';
        }
        $line = '$appDir = ' . var_export($this->appDir, true) . ';';
        $new = preg_replace('/^\$appDir = .*;$/m', str_replace(['\\', '$'], ['\\\\', '\\$'], $line), $code, 1);
        if (!is_string($new) || file_put_contents($file, $new, LOCK_EX) === false) {
            $this->flash('err', 'index.php قابل نوشتن نیست؛ مسیر را دستی در آن قرار دهید.');
            return 'req';
        }
        $this->flash('ok', 'مسیر پوشهٔ خصوصی در index.php اصلاح شد.');
        return 'req';
    }

    /** @return list<array{label:string, ok:bool, detail:string, fix?:string}> */
    private function requirements(): array
    {
        $r = [];
        $r[] = ['label' => 'نسخهٔ PHP (حداقل 8.1، پیشنهادی 8.2)', 'ok' => PHP_VERSION_ID >= 80100, 'detail' => PHP_VERSION];
        foreach (['pdo_mysql', 'curl', 'openssl', 'mbstring', 'json'] as $ext) {
            $r[] = ['label' => 'افزونهٔ ' . $ext, 'ok' => extension_loaded($ext), 'detail' => extension_loaded($ext) ? 'فعال' : 'از Select PHP Version فعالش کنید'];
        }
        $curlHttps = function_exists('curl_version') && in_array('https', (array)(curl_version()['protocols'] ?? []), true);
        $r[] = ['label' => 'cURL با پشتیبانی HTTPS', 'ok' => $curlHttps, 'detail' => $curlHttps ? 'فعال' : 'cURL بدون HTTPS'];
        $r[] = ['label' => 'اتصال HTTPS به همین صفحه', 'ok' => true, 'detail' => 'فعال'];

        $root = $this->docRoot();
        $inside = $root !== '' && str_starts_with($this->appDir . '/', rtrim($root, '/') . '/');
        $r[] = ['label' => 'پوشهٔ خصوصی بیرون از ریشهٔ وب', 'ok' => !$inside, 'detail' => $this->appDir . ($inside ? ' — باید بیرون از ' . $root . ' باشد' : '')];

        $logs = $this->appDir . '/logs';
        if (!is_dir($logs)) {
            @mkdir($logs, 0750, true);
        }
        $r[] = ['label' => 'اجازهٔ نوشتن در پوشهٔ خصوصی', 'ok' => is_writable($this->appDir) && is_writable($logs), 'detail' => 'config.php و logs/'];

        $pub = $this->publicDir();
        $hasPublic = is_file($pub . '/index.php') && is_file($pub . '/.htaccess');
        $r[] = ['label' => 'فایل‌های عمومی کانکتور (index.php و .htaccess)', 'ok' => $hasPublic, 'detail' => $pub . '/'];

        $target = $hasPublic ? $this->indexTarget() : null;
        $points = $target !== null && $target === $this->appDir;
        $item = ['label' => 'index.php به همین پوشهٔ خصوصی اشاره می‌کند', 'ok' => $points, 'detail' => $points ? 'درست' : 'مسیر اشتباه است'];
        if (!$points && $hasPublic) {
            $item['fix'] = 'fix_index';
        }
        $r[] = $item;
        return $r;
    }

    private function requirementsOk(): bool
    {
        foreach ($this->requirements() as $item) {
            if (!$item['ok']) {
                return false;
            }
        }
        return true;
    }

    // ============================================================== database

    private function saveDb(): string
    {
        $host = trim((string)($_POST['db_host'] ?? 'localhost'));
        $port = trim((string)($_POST['db_port'] ?? ''));
        $name = trim((string)($_POST['db_name'] ?? ''));
        $user = trim((string)($_POST['db_user'] ?? ''));
        $pass = (string)($_POST['db_pass'] ?? '');
        $this->remember(['db_host' => $host, 'db_port' => $port, 'db_name' => $name, 'db_user' => $user]);

        if (!preg_match('/^[A-Za-z0-9.\-]{1,100}$/', $host) || ($port !== '' && !ctype_digit($port))
            || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $name) || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $user)) {
            $this->flash('err', 'نام هاست، نام دیتابیس یا نام کاربری معتبر نیست (فقط حروف انگلیسی، عدد و _).');
            return 'db';
        }
        $c = $this->cfg();
        if ($pass === '' && ($c['db']['user'] ?? null) === $user && !str_starts_with((string)($c['db']['password'] ?? 'CHANGE_ME'), 'CHANGE_ME')) {
            $pass = (string)$c['db']['password'];
        }
        $dbCfg = [
            'dsn' => 'mysql:host=' . $host . ($port !== '' ? ';port=' . $port : '') . ';dbname=' . $name . ';charset=utf8mb4',
            'user' => $user,
            'password' => $pass,
        ];
        try {
            $db = new Db($dbCfg);
            $db->pdo();
            $count = Schema::apply($db);
        } catch (\PDOException $e) {
            $code = (int)($e->errorInfo[1] ?? 0) ?: (int)$e->getCode();
            $why = match ($code) {
                1045 => 'نام کاربری یا رمز دیتابیس اشتباه است.',
                1044, 1049 => 'دیتابیس وجود ندارد یا کاربر به آن دسترسی ندارد (در MySQL Databases کاربر را با All Privileges به دیتابیس اضافه کنید).',
                2002, 2005 => 'به سرور MySQL وصل نشد؛ معمولاً هاست localhost است.',
                1142 => 'کاربر اجازهٔ ساخت جدول ندارد (All Privileges بدهید).',
                default => 'اتصال یا ساخت جدول ناموفق بود (کد ' . $code . ').',
            };
            $this->flash('err', $why);
            return 'db';
        }

        $c['db'] = $dbCfg;
        if (strlen((string)($c['app_secret'] ?? '')) < 32 || str_starts_with((string)$c['app_secret'], 'CHANGE_ME')) {
            $c['app_secret'] = bin2hex(random_bytes(32));
        }
        $c['log_file'] = $this->appDir . '/logs/connector.log';
        $c['setup']['db_ok'] = true;
        $this->saveCfg($c);
        unset($_SESSION['old']);
        $this->flash('ok', 'اتصال برقرار شد و ' . $count . ' جدول آماده است. تنظیمات در config.php (پوشهٔ خصوصی) ذخیره شد.');
        return 'panel';
    }

    // ================================================================= panel

    private function savePanel(): string
    {
        $base = rtrim(trim((string)($_POST['panel_url'] ?? '')), '/');
        $public = rtrim(trim((string)($_POST['public_url'] ?? '')), '/');
        $user = trim((string)($_POST['panel_user'] ?? ''));
        $pass = (string)($_POST['panel_pass'] ?? '');
        $this->remember(['panel_url' => $base, 'public_url' => $public, 'panel_user' => $user]);

        if (!self::httpsUrl($base) || ($public !== '' && !self::httpsUrl($public))) {
            $this->flash('err', 'آدرس پنل باید با https:// شروع شود و ? یا # نداشته باشد، مثل https://panel.example.com');
            return 'panel';
        }
        if ($user === '' || strlen($user) > 64 || preg_match('/\s/', $user)) {
            $this->flash('err', 'نام کاربری نماینده را وارد کنید.');
            return 'panel';
        }
        $c = $this->cfg();
        $existing = (string)($c['upstream']['password'] ?? '');
        if ($pass === '' && $existing !== '' && !str_contains($existing, 'CHANGE_ME') && ($c['upstream']['username'] ?? null) === $user) {
            $pass = $existing;
        }
        if ($pass === '') {
            $this->flash('err', 'رمز برنامه (app password) را وارد کنید.');
            return 'panel';
        }

        $upstream = array_merge((array)($c['upstream'] ?? []), [
            'base_url' => $base,
            'public_url' => $public !== '' ? $public : null,
            'username' => $user,
            'password' => $pass,
        ]);
        try {
            $client = new UpstreamClient($upstream, $this->db(), new Crypto((string)$c['app_secret']));
            $client->login();
            $admin = $client->admin(false);
            if (!$admin->ok()) {
                $this->flash('err', 'ورود موفق بود اما GET /api/admin پاسخ HTTP ' . $admin->status . ' داد.');
                return 'panel';
            }
            $info = $admin->json() ?? [];
            $core = is_string($info['core'] ?? null) ? $info['core'] : 'نامشخص';
            if ($core !== 'wireguard') {
                $this->flash('err', 'هستهٔ این پنل «' . $core . '» است. این کانکتور فقط برای پنل نمایندگی وایرگارد ساخته شده.');
                return 'panel';
            }
            $locations = [];
            $res = $client->call('GET', '/api/wg/available');
            if ($res->ok()) {
                $list = $res->json() ?? [];
                $list = isset($list['hosts']) && is_array($list['hosts']) ? $list['hosts'] : $list;
                foreach ($list as $h) {
                    if (is_array($h) && isset($h['id']) && is_numeric($h['id'])) {
                        $locations[] = ['id' => (int)$h['id'], 'name' => mb_substr((string)($h['remark'] ?? $h['name'] ?? ('#' . $h['id'])), 0, 60)];
                    }
                }
            }
        } catch (ApiError $e) {
            $this->flash('err', self::panelError($e->getMessage()));
            return 'panel';
        } catch (UpstreamException $e) {
            $this->flash('err', 'از این هاست به پنل وصل نشد (' . $e->getMessage() . '). آدرس، فایروال خروجی هاست یا گواهی TLS پنل را بررسی کنید.');
            return 'panel';
        } catch (\RuntimeException $e) {
            $this->flash('err', 'آدرس پنل معتبر نیست.');
            return 'panel';
        }

        $c['upstream'] = $upstream;
        $c['setup']['panel_ok'] = true;
        $c['setup']['panel_user'] = mb_substr((string)($info['username'] ?? $user), 0, 64);
        $c['setup']['lock_inbounds'] = !empty($info['lock_inbounds']);
        $c['setup']['locations'] = $locations;
        $this->saveCfg($c);
        unset($_SESSION['old']);
        $this->flash('ok', 'ورود به پنل موفق بود: نماینده «' . $c['setup']['panel_user'] . '»، هستهٔ wireguard، ' . count($locations) . ' لوکیشن.');
        return $this->isAdmin() ? 'panel' : 'plans';
    }

    private static function panelError(string $message): string
    {
        return match (true) {
            str_contains($message, 'app password') => 'ورود دو مرحله‌ای پنل روشن است؛ به‌جای رمز اصلی «رمز برنامه» بسازید و وارد کنید.',
            str_contains($message, 'wrong username') => 'نام کاربری یا رمز پنل اشتباه است.',
            str_contains($message, 'Too many') => 'پنل به‌خاطر تلاش‌های زیاد موقتاً ورود را بسته؛ چند دقیقه بعد امتحان کنید.',
            default => 'ورود به پنل ناموفق بود (' . mb_substr($message, 0, 80) . ').',
        };
    }

    private static function httpsUrl(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && !empty($parts['host'])
            && !isset($parts['query']) && !isset($parts['fragment']) && !isset($parts['user'])
            && !preg_match('/\s/', $url) && strlen($url) <= 200;
    }

    // ================================================================= plans

    private function withPlanLock(callable $action): string
    {
        $db = $this->db();
        $name = 'fx-plans:' . sha1($this->appDir);
        if (!$db->lock($name, 8)) {
            $this->flash('err', 'تنظیمات پلن‌ها در حال ذخیره است. دوباره تلاش کنید.');
            return 'plans';
        }
        try {
            $this->cfg = null;
            return $action();
        } finally {
            $db->unlock($name);
        }
    }

    private function importSamplePlan(): string
    {
        $c = $this->cfg();
        if (empty($c['setup']['panel_ok'])) {
            $this->flash('err', 'ابتدا اتصال به پنل وایرگارد را تنظیم کنید.');
            return 'plans';
        }

        $username = trim((string)($_POST['sample_username'] ?? ''));
        $planId = trim((string)($_POST['sample_plan_id'] ?? ''));
        $name = trim((string)($_POST['sample_plan_name'] ?? ''));
        if (!preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}\z/', $username)) {
            $this->flash('err', 'نام کاربری نمونه در پنل معتبر نیست.');
            return 'plans';
        }
        if (!preg_match(self::PLAN_RE, $planId) || $name === '' || mb_strlen($name) > 80) {
            $this->flash('err', 'شناسهٔ پلن معتبر و نامی تا ۸۰ کاراکتر وارد کنید.');
            return 'plans';
        }

        $plans = (array)($c['plans'] ?? []);
        if ($plans === [] || isset($plans[$planId]) || count($plans) >= 100) {
            $this->flash('err', 'ابتدا پلن پیش‌فرض را تنظیم کنید و از شناسهٔ جدید استفاده کنید. سقف تعداد پلن‌ها ۱۰۰ است.');
            return 'plans';
        }

        try {
            $client = new UpstreamClient((array)$c['upstream'], $this->db(), new Crypto((string)$c['app_secret']));
            $response = $client->call('GET', '/api/wg/users/' . rawurlencode($username) . '/hosts');
        } catch (ApiError | UpstreamException) {
            $this->flash('err', 'ارتباط با پنل برای خواندن لوکیشن‌های کاربر نمونه برقرار نشد.');
            return 'plans';
        }
        if (!$response->ok()) {
            $this->flash('err', 'خواندن لوکیشن‌های کاربر نمونه ناموفق بود. نام کاربری و دسترسی نماینده را بررسی کنید.');
            return 'plans';
        }

        $data = $response->json() ?? [];
        if (!is_array($data['available'] ?? null) || !is_array($data['selected'] ?? null)) {
            $this->flash('err', 'پاسخ پنل فهرست معتبر لوکیشن‌های کاربر نمونه را نداشت.');
            return 'plans';
        }
        $available = [];
        foreach ($data['available'] as $host) {
            if (is_array($host) && ($id = ServiceMapper::positive($host['id'] ?? null)) !== null) {
                $available[$id] = true;
            }
        }
        $selected = [];
        foreach ($data['selected'] as $host) {
            $id = ServiceMapper::positive($host);
            if ($id === null || !isset($available[$id])) {
                $this->flash('err', 'یکی از لوکیشن‌های انتخابی کاربر نمونه در تعرفهٔ فعلی قابل استفاده نیست.');
                return 'plans';
            }
            $selected[$id] = $id;
        }
        $maxFiles = max(1, min(31, (int)($c['configs']['max_files'] ?? 31)));
        if ($selected === [] || count($selected) > $maxFiles) {
            $this->flash('err', 'کاربر نمونه باید حداقل یک لوکیشن داشته باشد و از سقف فایل کانکتور بیشتر نباشد.');
            return 'plans';
        }

        $plan = $plans[array_key_first($plans)];
        $plan['name'] = $name;
        $plan['wg_hosts'] = array_values($selected);
        $plan['source'] = 'sample';
        $plans[$planId] = $plan;
        $c['plans'] = $plans;
        $this->saveCfg($c);
        $this->flash('ok', 'پلن <code>' . View::e($planId) . '</code> با ' . count($selected) . ' لوکیشن ساخته شد.');
        return 'plans';
    }

    private function savePlans(): string
    {
        $c = $this->cfg();
        $hasKeys = $this->activeKeyCount() > 0;

        $inst = $hasKeys ? (string)($c['setup']['installation_id'] ?? 'faoxima-main') : trim((string)($_POST['installation_id'] ?? ''));
        $basePath = '/' . trim(trim((string)($_POST['base_path'] ?? '/faoxima/v1')), '/');
        $planId = trim((string)($_POST['plan_id'] ?? 'wireguard'));
        $planName = trim((string)($_POST['plan_name'] ?? 'WireGuard'));
        $device = trim((string)($_POST['device_limit'] ?? ''));

        if (!preg_match(self::NAME_RE, $inst)) {
            $this->flash('err', 'شناسهٔ نصب فقط می‌تواند حروف انگلیسی، عدد و . _ : - باشد.');
            return 'plans';
        }
        if (!preg_match('#^(/[A-Za-z0-9._\-]+)+/v1$#', $basePath)) {
            $this->flash('err', 'مسیر API باید به /v1 ختم شود، مثل /faoxima/v1');
            return 'plans';
        }
        if (!preg_match(self::PLAN_RE, $planId) || $planName === '') {
            $this->flash('err', 'شناسهٔ پلن پیش‌فرض معتبر نیست.');
            return 'plans';
        }
        if ($device !== '' && (!ctype_digit($device) || (int)$device < 1 || (int)$device > 1000)) {
            $this->flash('err', 'سقف دستگاه باید عددی بین ۱ تا ۱۰۰۰ یا خالی باشد.');
            return 'plans';
        }
        $deviceLimit = $device === '' ? null : (int)$device;
        $onHold = !empty($_POST['on_hold']);

        $imported = array_filter((array)($c['plans'] ?? []), static fn ($plan): bool => is_array($plan) && ($plan['source'] ?? null) === 'sample');
        if (isset($imported[$planId])) {
            $this->flash('err', 'این شناسه متعلق به پلنی است که از کاربر نمونه ساخته شده. شناسهٔ دیگری برای پلن پیش‌فرض وارد کنید.');
            return 'plans';
        }
        $plans = [$planId => ['name' => mb_substr($planName, 0, 80), 'wg_hosts' => null, 'device_limit' => $deviceLimit, 'on_hold' => $onHold]];
        $chosen = array_map('intval', (array)($_POST['loc'] ?? []));
        foreach ((array)($c['setup']['locations'] ?? []) as $loc) {
            $locationPlanId = $planId . '-' . (int)$loc['id'];
            if (in_array((int)$loc['id'], $chosen, true)) {
                if (isset($imported[$locationPlanId])) {
                    $this->flash('err', 'شناسهٔ یکی از پلن‌های تک‌لوکیشن با پلن کاربر نمونه تداخل دارد.');
                    return 'plans';
                }
                $plans[$locationPlanId] = [
                    'name' => mb_substr($planName . ' ' . $loc['name'], 0, 80),
                    'wg_hosts' => [(int)$loc['id']],
                    'device_limit' => $deviceLimit,
                    'on_hold' => $onHold,
                ];
            }
        }

        $caps = [];
        foreach (Context::OPTIONAL as $cap) {
            $caps[$cap] = !empty($_POST['cap_' . $cap]);
        }
        $caps['plans'] = true;

        $plans += $imported;
        if (count($plans) > 100) {
            $this->flash('err', 'تعداد پلن‌ها از سقف ۱۰۰ بیشتر است.');
            return 'plans';
        }

        $c['base_path'] = $basePath;
        $c['plans'] = $plans;
        $c['capabilities'] = $caps;
        $c['configs']['include_subscription'] = !empty($_POST['include_subscription']);
        $c['configs']['include_sample_subscription'] = !empty($_POST['include_sample_subscription']);
        $c['setup']['installation_id'] = $inst;
        $c['setup']['plans_ok'] = true;
        $this->saveCfg($c);
        $this->flash('ok', count($plans) . ' پلن ذخیره شد.');
        return $this->isAdmin() ? 'plans' : 'keys';
    }

    // ================================================================== keys

    private function activeKeyCount(): int
    {
        if (!$this->flag('db_ok')) {
            return 0;
        }
        try {
            $row = $this->db()->one("SELECT COUNT(*) AS n FROM fx_keys WHERE revoked_at IS NULL AND label <> '__selftest'");
            return (int)($row['n'] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    private function keyRows(): array
    {
        try {
            return $this->db()->all("SELECT * FROM fx_keys WHERE label <> '__selftest' ORDER BY revoked_at IS NOT NULL, id DESC");
        } catch (\Throwable) {
            return [];
        }
    }

    private function createKey(): string
    {
        $label = trim((string)($_POST['label'] ?? 'faoxima'));
        if (!preg_match(self::NAME_RE, $label) || $label === '__selftest') {
            $this->flash('err', 'برچسب کلید فقط حروف انگلیسی، عدد و . _ : -');
            return 'keys';
        }
        $inst = (string)($this->flag('installation_id') ?? 'faoxima-main');
        $k = Auth::generate();
        $this->db()->run(
            'INSERT INTO fx_keys (installation_id, prefix, key_hash, label, created_at) VALUES (?, ?, ?, ?, ?)',
            [$inst, $k['prefix'], $k['hash'], $label, time()]
        );
        $_SESSION['new_key'] = $k['key'];
        return 'keys';
    }

    private function takeNewKey(): ?string
    {
        $key = $_SESSION['new_key'] ?? null;
        unset($_SESSION['new_key']);
        return is_string($key) ? $key : null;
    }

    private function revokeKey(): string
    {
        $prefix = (string)($_POST['prefix'] ?? '');
        if (preg_match('/^[0-9a-f]{12}$/', $prefix)) {
            $n = $this->db()->run('UPDATE fx_keys SET revoked_at = ? WHERE prefix = ? AND revoked_at IS NULL', [time(), $prefix])->rowCount();
            $this->flash($n ? 'ok' : 'info', $n ? 'کلید ' . $prefix . ' باطل شد.' : 'این کلید قبلاً باطل شده بود.');
        }
        return 'keys';
    }

    // ============================================================ self-test

    private function host(): string
    {
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        return preg_match('/^[a-z0-9.\-]+(:\d+)?$/', $host) ? $host : 'localhost';
    }

    private function baseUrl(): string
    {
        return 'https://' . $this->host() . $this->basePath();
    }

    /** Calls the live connector through the public URL, like Faoxima does. */
    private function selfTest(): string
    {
        $base = $this->baseUrl();
        $dir = 'https://' . $this->host() . rtrim(dirname($this->basePath()), '/');
        $results = [];
        $db = $this->db();
        $k = Auth::generate();
        $db->run(
            "INSERT INTO fx_keys (installation_id, prefix, key_hash, label, created_at) VALUES (?, ?, ?, '__selftest', ?)",
            [(string)($this->flag('installation_id') ?? 'faoxima-main'), $k['prefix'], $k['hash'], time()]
        );
        try {
            $r = self::probe($base . '/health', $k['key']);
            $json = json_decode($r['body'], true);
            if ($r['error'] !== null) {
                // Many shared hosts cannot call their own domain; check from outside instead.
                $_SESSION['selftest'] = ['at' => time(), 'manual' => true, 'results' => [[
                    'warn', 'این هاست نتوانست به آدرس خودش وصل شود',
                    $r['error'] . ' — بعضی هاست‌ها اتصال به خودشان را نمی‌بندند یا گواهی TLS هنوز صادر نشده. بررسی را با دستورهای پایین از کامپیوتر خودتان انجام دهید.',
                ]]];
                $this->flash('info', 'بررسی خودکار از داخل هاست ممکن نشد؛ از بیرون بررسی کنید.');
                return 'finish';
            }
            if ($r['status'] === 200 && ($json['version'] ?? null) === '1') {
                $status = (string)($json['status'] ?? '');
                $results[] = [$status === 'ok' ? 'ok' : 'warn', 'GET /v1/health با کلید → 200',
                    $status === 'ok' ? 'وضعیت ok، پنل در دسترس' : 'وضعیت degraded: ' . (string)($json['upstream']['message'] ?? '')];
            } else {
                $results[] = ['bad', 'GET /v1/health با کلید', 'HTTP ' . $r['status'] . ($r['location'] ? ' (redirect به ' . $r['location'] . ')' : '')
                    . ($r['status'] === 401 ? ' — هدر Authorization به PHP نمی‌رسد؛ .htaccess را بررسی کنید.' : '')];
            }
            $r = self::probe($base . '/health', null);
            $results[] = [$r['status'] === 401 ? 'ok' : 'bad', 'بدون کلید → 401', 'HTTP ' . $r['status']];
            $r = self::probe($base . '/health', 'fxk_000000000000_' . str_repeat('x', 40));
            $results[] = [$r['status'] === 401 ? 'ok' : 'bad', 'کلید نامعتبر → 401', 'HTTP ' . $r['status']];
            $r = self::probe($dir . '/', null);
            $listing = stripos($r['body'], 'Index of') !== false;
            $results[] = [!$listing && in_array($r['status'], [403, 404], true) ? 'ok' : 'bad', 'فهرست پوشه نمایش داده نمی‌شود', 'HTTP ' . $r['status']];
            $r = self::probe($base . '/.htaccess', null);
            $results[] = [in_array($r['status'], [403, 404], true) ? 'ok' : 'bad', 'فایل‌های خصوصی در دسترس نیستند', 'v1/.htaccess → HTTP ' . $r['status']];
        } finally {
            $db->run('DELETE FROM fx_keys WHERE prefix = ?', [$k['prefix']]);
        }

        $_SESSION['selftest'] = ['at' => time(), 'results' => $results];
        $failed = array_filter($results, static fn (array $x): bool => $x[0] === 'bad');
        if ($failed === []) {
            $c = $this->cfg();
            $c['setup']['installed_at'] ??= gmdate('Y-m-d H:i');
            $this->saveCfg($c);
            $this->ensureAdmin();
            $this->flash('ok', 'بررسی‌ها با موفقیت انجام شد. کانکتور آمادهٔ اتصال به فاکسیماست.');
        } else {
            $this->flash('err', count($failed) . ' مورد ناموفق بود؛ جزئیات پایین صفحه است.');
        }
        return 'finish';
    }

    /** The administrator confirmed the checks from outside the host. */
    private function markDone(): string
    {
        $c = $this->cfg();
        $c['setup']['installed_at'] ??= gmdate('Y-m-d H:i');
        $this->saveCfg($c);
        $this->ensureAdmin();
        $this->flash('ok', 'نصب کامل علامت خورد.');
        return 'finish';
    }

    /** @return array{status:int, body:string, error:?string, location:?string} */
    private static function probe(string $url, ?string $key): array
    {
        $headers = ['Accept: application/json'];
        if ($key !== null) {
            $headers[] = 'Authorization: Bearer ' . $key;
        }
        $location = null;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($h, string $line) use (&$location): int {
                if (stripos($line, 'location:') === 0) {
                    $location = trim(substr($line, 9));
                }
                return strlen($line);
            },
        ]);
        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return [
            'status' => $status,
            'body' => is_string($body) ? substr($body, 0, 65536) : '',
            'error' => $errno !== 0 ? ($errno === 60 ? 'گواهی TLS معتبر نیست' : 'خطای cURL ' . $errno) : null,
            'location' => $location,
        ];
    }

    private function isHttps(): bool
    {
        $https = strtolower((string)($_SERVER['HTTPS'] ?? ''));
        return ($https !== '' && $https !== 'off')
            || strtolower((string)($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https'
            || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }
}
