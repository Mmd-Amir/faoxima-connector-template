<?php
declare(strict_types=1);

namespace Faoxima\Setup;

/** HTML for the setup wizard: dark (#1B1B1D) + purple, RTL Persian, no external assets. */
final class View
{
    private static string $nonce = '';

    public static function headers(bool $admin = false): void
    {
        self::$nonce = base64_encode(random_bytes(16));
        header_remove('X-Powered-By');
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; style-src 'self'; font-src 'self'; script-src 'nonce-"
            . self::$nonce . "'; img-src data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    }

    public static function e(mixed $s): string
    {
        return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function icon(string $name): string
    {
        $drawing = match ($name) {
            'brand' => '<path d="M12 2.8 20 7.4v9.2l-8 4.6-8-4.6V7.4l8-4.6Z"/><path d="M7.5 9.5h5.2m-5.2 5h9m-9 0v-5m5.2 0 2.8-2.8m-2.8 2.8 2.8 2.8"/><circle cx="16.5" cy="14.5" r="1"/>',
            'shield' => '<path d="m12 3 7 3v6c0 4-3 7-7 9-4-2-7-5-7-9V6l7-3Z"/><path d="m9 12 2 2 4-4"/>',
            'home' => '<path d="M4 11 12 4l8 7v9h-5v-6H9v6H4z"/>',
            'services' => '<rect x="4" y="5" width="16" height="6" rx="2"/><rect x="4" y="13" width="16" height="6" rx="2"/><path d="M8 8h1m-1 8h1"/>',
            'keys' => '<circle cx="8" cy="8" r="4"/><path d="m11 11 8 8m-3-3 2-2m-5-1 2-2"/>',
            'panel' => '<path d="M9 8V5m6 3V5M7 8h10v3a5 5 0 0 1-10 0V8Zm5 8v4h5"/>',
            'plans' => '<path d="m12 3 9 5-9 5-9-5 9-5Zm-9 9 9 5 9-5M3 16l9 5 9-5"/>',
            'account' => '<circle cx="12" cy="8" r="3"/><path d="M5 20v-1a7 5 0 0 1 14 0v1"/>',
            'logs' => '<rect x="5" y="4" width="14" height="16" rx="2"/><path d="M9 9h6m-6 3h6m-6 3h4"/>',
            'requirements' => '<path d="M4 7h3m-3 5h3m-3 5h3m4-10h9m-9 5h9m-9 5h9"/>',
            'database', 'db' => '<ellipse cx="12" cy="6" rx="7" ry="3"/><path d="M5 6v12c0 4 14 4 14 0V6M5 12c0 4 14 4 14 0"/>',
            'finish', 'check' => '<path d="m5 12 4 4L19 6"/>',
            default => '<circle cx="12" cy="12" r="7"/><path d="M12 9v6m-3-3h6"/>',
        };
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $drawing . '</svg>';
    }

    // ================================================================ layout

    public static function page(string $title, string $body, string $nav = '', ?string $csrf = null, bool $admin = false): string
    {
        $logout = $csrf !== null
            ? '<form method="post" class="inline">' . self::hidden('logout', '', $csrf) . '<button class="btn ghost sm">خروج</button></form>'
            : '';
        $product = $admin ? 'مدیریت کانکتور' : 'نصب کانکتور';
        $heading = '<div class="page-title"><span class="page-icon">' . self::icon($admin ? 'shield' : 'requirements') . '</span>'
            . '<h1>' . self::e($title) . '</h1></div>';
        $main = $nav !== ''
            ? '<div class="layout"><aside class="nav-shell"><h2>' . ($admin ? 'بخش‌های مدیریت' : 'مراحل نصب') . '</h2>'
                . '<nav class="steps" aria-label="پیمایش">' . $nav . '</nav></aside>'
                . '<main class="card workspace">' . $heading . $body . '</main></div>'
            : '<main class="auth-shell"><div class="auth-brand" aria-hidden="true">'
                . '<div class="gate-mark">' . self::icon('brand') . '</div><span>Faoxima</span></div>'
                . '<section class="card narrow">' . $heading . $body . '</section></main>';
        $foot = $admin
            ? 'پنل مدیریت کانکتور · فقط برای مدیر. اطلاعات ورود را با کسی به اشتراک نگذارید.'
            : 'این صفحه فقط برای مدیر است. بعد از پایان نصب، آن را قفل یا پوشهٔ <code>faoxima-setup</code> را حذف کنید.';
        return '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
            . '<title>' . self::e($title) . ' · ' . $product . '</title>'
            . '<link rel="stylesheet" href="../faoxima-ui/interface.css?v=2"></head><body>'
            . '<header class="top"><div class="brand"><span class="logo">' . self::icon('brand') . '</span><div><strong>کانکتور فاکسیما</strong>'
            . '<small>' . $product . '</small></div></div>' . $logout . '</header>'
            . $main
            . '<footer class="foot">' . $foot . '</footer>'
            . '<script nonce="' . self::$nonce . '">' . self::js() . '</script></body></html>';
    }

    private static function js(): string
    {
        return <<<'JS'
document.querySelectorAll('[data-copy]').forEach(function(b){b.addEventListener('click',function(){var t=document.getElementById(b.getAttribute('data-copy')).textContent;navigator.clipboard.writeText(t).then(function(){var o=b.textContent;b.textContent='کپی شد';setTimeout(function(){b.textContent=o},1500)})})});
document.querySelectorAll('form[data-confirm]').forEach(function(f){f.addEventListener('submit',function(e){if(!confirm(f.getAttribute('data-confirm'))){e.preventDefault()}})});
document.querySelectorAll('form').forEach(function(f){f.addEventListener('submit',function(){var b=f.querySelector('button.btn:not(.ghost)');if(b&&!f.hasAttribute('data-confirm')){b.disabled=true;b.textContent='در حال انجام…'}})});
JS;
    }

    // ============================================================ components

    private static function hidden(string $action, string $page, string $csrf): string
    {
        return '<input type="hidden" name="action" value="' . self::e($action) . '">'
            . '<input type="hidden" name="page" value="' . self::e($page) . '">'
            . '<input type="hidden" name="csrf" value="' . self::e($csrf) . '">';
    }

    private static function field(string $label, string $name, string $value, string $type = 'text', string $hint = '', bool $ltr = true, string $extra = ''): string
    {
        return '<div class="field' . (str_contains($extra, 'full') ? ' full' : '') . '"><label for="' . $name . '">' . self::e($label) . '</label>'
            . '<input id="' . $name . '" name="' . $name . '" type="' . $type . '" value="' . self::e($value) . '"'
            . ($ltr ? ' class="ltr" dir="ltr"' : '') . ' autocomplete="off" spellcheck="false" ' . str_replace('full', '', $extra) . '>'
            . ($hint !== '' ? '<span class="hint">' . $hint . '</span>' : '') . '</div>';
    }

    private static function check(string $name, string $label, bool $on, string $value = '1', string $hint = ''): string
    {
        return '<label class="check"><input type="checkbox" name="' . self::e($name) . '" value="' . self::e($value) . '"' . ($on ? ' checked' : '') . '>'
            . '<span>' . $label . ($hint !== '' ? '<span class="hint"> — ' . $hint . '</span>' : '') . '</span></label>';
    }

    private static function copyBox(string $id, string $text): string
    {
        return '<div class="copy"><code id="' . $id . '">' . self::e($text) . '</code><button type="button" class="btn ghost sm" data-copy="' . $id . '">کپی</button></div>';
    }

    public static function flash(array $messages): string
    {
        $out = '';
        foreach ($messages as [$type, $text]) {
            $out .= '<div class="alert ' . self::e($type) . '">' . self::e($text) . '</div>';
        }
        return $out;
    }

    public static function steps(array $steps, array $done, string $current, callable $accessible): string
    {
        $out = '';
        foreach ($steps as $key => $label) {
            $cls = 'step' . ($done[$key] ? ' done' : '') . ($key === $current ? ' current' : '');
            $num = $done[$key] ? self::icon('check') : self::icon($key);
            $inner = '<span class="n">' . $num . '</span><span class="label">' . self::e($label) . '</span>';
            $out .= $accessible($key)
                ? '<a class="' . $cls . '" href="?p=' . $key . '"' . ($key === $current ? ' aria-current="page"' : '') . '>' . $inner . '</a>'
                : '<span class="' . $cls . ' locked">' . $inner . '</span>';
        }
        return $out;
    }

    // ================================================================= pages

    public static function login(string $codeFile, array $flash, string $csrf): string
    {
        return self::flash($flash)
            . '<p>برای امنیت، این نصب‌کننده با یک «کد نصب» باز می‌شود که فقط خودتان از طریق File Manager هاست می‌توانید ببینید.</p>'
            . '<ol class="steps-list"><li>در cPanel وارد <b>File Manager</b> شوید.</li>'
            . '<li>فایل زیر را باز کنید (Edit یا View) و کد داخلش را کپی کنید:</li></ol>'
            . self::copyBox('codepath', $codeFile)
            . '<form method="post">' . self::hidden('login', '', $csrf)
            . self::field('کد نصب', 'code', '', 'text', '۲۵ حرف و عدد، با یا بدون خط تیره', true, 'required autofocus')
            . '<div class="actions"><button class="btn">ورود</button></div></form>';
    }

    public static function lockedPage(): string
    {
        return '<p>نصب‌کننده بعد از پایان کار قفل شده و دیگر باز نمی‌شود.</p>'
            . '<p class="muted">اگر لازم است دوباره از آن استفاده کنید (مثلاً برای ساخت کلید جدید)، در File Manager فایل '
            . '<code>faoxima-app/setup.disabled</code> را حذف کنید. پیشنهاد امن‌تر: وقتی کارتان تمام شد کل پوشهٔ '
            . '<code>faoxima-setup</code> را حذف کنید و هر وقت لازم شد دوباره آپلودش کنید.</p>';
    }

    public static function httpsPage(): string
    {
        return '<p>این صفحه فقط با <b>https://</b> باز می‌شود، چون رمز دیتابیس و پنل در آن وارد می‌شود.</p>'
            . '<p class="muted">در cPanel بخش <b>SSL/TLS Status</b> گواهی AutoSSL را برای این دامنه فعال کنید و همین آدرس را با https باز کنید. '
            . 'فاکسیما هم فقط به آدرس https با گواهی معتبر وصل می‌شود.</p>';
    }

    public static function requirements(array $items, string $appDir, bool $allOk, string $csrf): string
    {
        $out = '<p class="muted">قبل از نصب، هاست بررسی می‌شود. موارد قرمز را برطرف کنید و صفحه را تازه کنید.</p><ul class="list">';
        foreach ($items as $i => $item) {
            $out .= '<li><span class="dot ' . ($item['ok'] ? 'ok">✓' : 'bad">✕') . '</span><span class="t">' . self::e($item['label'])
                . '<span class="d">' . self::e($item['detail']) . '</span></span>';
            if (!$item['ok'] && isset($item['fix'])) {
                $out .= '<form method="post">' . self::hidden($item['fix'], 'req', $csrf) . '<button class="btn sm">اصلاح خودکار</button></form>';
            }
            $out .= '</li>';
        }
        $out .= '</ul>';
        return $out . '<div class="actions">' . ($allOk
            ? '<a class="btn" href="?p=db">ادامه: دیتابیس ←</a>'
            : '<a class="btn ghost" href="?p=req">بررسی دوباره</a>') . '</div>';
    }

    public static function database(array $db, bool $ok, array $old, string $csrf): string
    {
        $dsn = (string)($db['dsn'] ?? '');
        preg_match('/host=([^;]+)/', $dsn, $h);
        preg_match('/port=(\d+)/', $dsn, $p);
        preg_match('/dbname=([^;]+)/', $dsn, $n);
        $user = (string)($db['user'] ?? '');
        $hasPass = $ok && !str_starts_with((string)($db['password'] ?? 'CHANGE_ME'), 'CHANGE_ME');
        $v = static fn (string $k, string $d): string => (string)($old[$k] ?? $d);
        $name = str_contains($n[1] ?? '', 'CPANELUSER') ? '' : ($n[1] ?? '');
        $user = str_contains($user, 'CPANELUSER') ? '' : $user;

        return '<p class="muted">در cPanel → <b>MySQL Databases</b> یک دیتابیس و یک کاربر بسازید، سپس کاربر را با <b>All Privileges</b> به دیتابیس اضافه کنید. '
            . 'جدول‌ها خودکار ساخته می‌شوند.</p>'
            . '<form method="post">' . self::hidden('save_db', 'db', $csrf) . '<div class="grid">'
            . self::field('هاست دیتابیس', 'db_host', $v('db_host', $h[1] ?? 'localhost'), 'text', 'معمولاً localhost')
            . self::field('پورت (اختیاری)', 'db_port', $v('db_port', $p[1] ?? ''), 'text', 'خالی = پیش‌فرض')
            . self::field('نام دیتابیس', 'db_name', $v('db_name', $name), 'text', 'مثل connector_faoxima', true, 'required')
            . self::field('نام کاربر دیتابیس', 'db_user', $v('db_user', $user), 'text', '', true, 'required')
            . self::field('رمز کاربر دیتابیس', 'db_pass', '', 'password', $hasPass ? 'خالی بگذارید تا رمز فعلی بماند' : '', true, 'full')
            . '</div><div class="actions"><button class="btn">' . ($ok ? 'ذخیره و بررسی دوباره' : 'اتصال و ساخت جدول‌ها') . '</button></div></form>';
    }

    public static function panel(array $up, array $setup, array $old, string $csrf): string
    {
        $base = (string)($up['base_url'] ?? '');
        $base = str_contains($base, 'EXAMPLE') ? '' : $base;
        $user = (string)($up['username'] ?? '');
        $user = str_contains($user, 'RESELLER_') ? '' : $user;
        $hasPass = !empty($setup['panel_ok']);
        $v = static fn (string $k, string $d): string => (string)($old[$k] ?? $d);
        $status = !empty($setup['panel_ok'])
            ? '<div class="alert ok">متصل: نمایندهٔ «' . self::e($setup['panel_user'] ?? '') . '»، ' . count((array)($setup['locations'] ?? [])) . ' لوکیشن وایرگارد.</div>'
            : '';

        return $status
            . '<p class="muted">مشخصات دسترسی API پنل مقصد را وارد کنید. اگر ارائه‌دهنده رمز برنامه دارد، از همان استفاده کنید. '
            . 'نوع اعتبارنامه را طبق مستندات API پنل انتخاب کنید.</p>'
            . '<form method="post">' . self::hidden('save_panel', 'panel', $csrf) . '<div class="grid">'
            . self::field('آدرس پنل', 'panel_url', $v('panel_url', $base), 'text', 'مثل https://panel.example.com', true, 'full required')
            . self::field('نام کاربری نماینده', 'panel_user', $v('panel_user', $user), 'text', '', true, 'required')
            . self::field('رمز برنامه', 'panel_pass', '', 'password', $hasPass ? 'خالی بگذارید تا رمز فعلی بماند' : '')
            . self::field('آدرس عمومی لینک اشتراک (اختیاری)', 'public_url', $v('public_url', (string)($up['public_url'] ?? '')), 'text', 'فقط اگر لینک‌های اشتراک روی دامنهٔ دیگری هستند', true, 'full')
            . '</div><div class="actions"><button class="btn">ورود و بررسی پنل</button></div></form>';
    }

    public static function plans(array $c, bool $hasKeys, string $csrf): string
    {
        $setup = (array)($c['setup'] ?? []);
        $plans = (array)($c['plans'] ?? []);
        $firstId = (string)(array_key_first($plans) ?? 'wireguard');
        $first = (array)($plans[$firstId] ?? []);
        $chosen = [];
        foreach ($plans as $id => $p) {
            if ($id !== $firstId && is_array($p['wg_hosts'] ?? null) && count($p['wg_hosts']) === 1) {
                $chosen[] = (int)$p['wg_hosts'][0];
            }
        }
        $caps = (array)($c['capabilities'] ?? []);
        $capNames = [
            'set_enabled' => 'روشن/خاموش کردن سرویس', 'reset_usage' => 'ریست مصرف', 'rotate_configs' => 'تغییر لینک و کلید',
            'lookup' => 'جست‌وجوی سرویس (اتصال سرویس‌های قدیمی)', 'on_hold' => 'شروع بعد از اولین اتصال', 'device_limit' => 'سقف دستگاه',
        ];

        $locs = '';
        foreach ((array)($setup['locations'] ?? []) as $loc) {
            $locs .= self::check('loc[]', self::e($loc['name']) . ' <span class="muted mono">#' . (int)$loc['id'] . '</span>', in_array((int)$loc['id'], $chosen, true), (string)(int)$loc['id']);
        }
        $capChecks = '';
        foreach ($capNames as $cap => $label) {
            $capChecks .= self::check('cap_' . $cap, self::e($label) . ' <span class="muted mono">' . $cap . '</span>', (bool)($caps[$cap] ?? true));
        }

        return '<form method="post">' . self::hidden('save_plans', 'plans', $csrf)
            . '<h2>نصب</h2><div class="grid">'
            . self::field('شناسهٔ نصب فاکسیما', 'installation_id', (string)($setup['installation_id'] ?? 'faoxima-main'), 'text',
                $hasKeys ? 'بعد از ساخت کلید قابل تغییر نیست' : 'برای هر نصب فاکسیما یک نام ثابت', true, $hasKeys ? 'readonly' : 'required')
            . self::field('مسیر API', 'base_path', (string)($c['base_path'] ?? '/faoxima/v1'), 'text', 'همان مسیر پوشهٔ faoxima/v1 روی هاست')
            . '</div>'
            . '<h2>پلن پیش‌فرض</h2><p class="muted">حجم و زمان را فاکسیما می‌فرستد؛ پلن فقط لوکیشن‌ها را تعیین می‌کند. این پلن همهٔ لوکیشن‌های تعرفهٔ شما را می‌دهد.</p><div class="grid">'
            . self::field('شناسهٔ پلن', 'plan_id', $firstId, 'text', 'همین را در فاکسیما به‌عنوان پلن انتخاب می‌کنید', true, 'required')
            . self::field('نام پلن', 'plan_name', (string)($first['name'] ?? 'WireGuard'), 'text', '', false, 'required')
            . self::field('سقف دستگاه پیش‌فرض (اختیاری)', 'device_limit', isset($first['device_limit']) ? (string)$first['device_limit'] : '', 'text', 'خالی = پیش‌فرض پنل؛ اگر فاکسیما مقدار بفرستد همان اعمال می‌شود')
            . '</div>'
            . self::check('on_hold', 'اجازهٔ «شروع زمان بعد از اولین اتصال» (on_hold)', ($first['on_hold'] ?? true) !== false)
            . self::check('include_subscription', 'لینک صفحهٔ اشتراک هم کنار فایل‌ها فرستاده شود', (bool)($c['configs']['include_subscription'] ?? true))
            . self::check('include_sample_subscription', 'لینک اختصاصی برای پلن‌های کاربر نمونه هم ارسال شود', (bool)($c['configs']['include_sample_subscription'] ?? false), '1',
                'فقط اگر در مرورگر بررسی کرده‌اید که صفحهٔ اشتراک پنل، صرفاً لوکیشن‌های مجاز همان سرویس را نشان می‌دهد.')
            . ($locs !== '' ? '<h2>پلن جدا برای هر لوکیشن (اختیاری)</h2><p class="muted">برای هر لوکیشن تیک‌خورده یک پلن جدا ساخته می‌شود، مثلاً <code>' . self::e($firstId) . '-1</code> برای لوکیشن شمارهٔ ۱.</p><div class="checks">' . $locs . '</div>' : '')
            . '<h2>قابلیت‌ها</h2><p class="muted">ساخت، خواندن، تحویل کانفیگ، تمدید و حذف همیشه فعال‌اند. ip_limit در پنل مقصد برای نماینده وجود ندارد.</p><div class="checks">' . $capChecks . '</div>'
            . '<div class="actions"><button class="btn">ذخیرهٔ تنظیمات</button></div></form>';
    }

    public static function samplePlans(array $c, string $csrf): string
    {
        $rows = '';
        foreach ((array)($c['plans'] ?? []) as $id => $plan) {
            if (!is_array($plan) || ($plan['source'] ?? null) !== 'sample') {
                continue;
            }
            $rows .= '<tr><td>' . self::e($plan['name'] ?? '') . '</td><td><code dir="ltr">' . self::e($id)
                . '</code></td><td>' . count((array)($plan['wg_hosts'] ?? [])) . '</td></tr>';
        }
        return '<form method="post">' . self::hidden('import_sample_plan', 'plans', $csrf)
            . '<h2>ساخت پلن از کاربر نمونه</h2><p class="muted">لوکیشن‌های انتخاب‌شدهٔ یک کاربر وایرگارد در پنل خوانده می‌شوند و در یک پلن جدا ذخیره می‌شوند. هر مشتری فایل‌های مخصوص خودش را می‌گیرد.</p><div class="grid">'
            . self::field('نام کاربری نمونه در پنل', 'sample_username', '', 'text', '', true, 'required maxlength="191"')
            . self::field('شناسهٔ پلن جدید', 'sample_plan_id', '', 'text', 'همین شناسه را روی محصول فاکسیما بگذارید', true, 'required maxlength="101"')
            . self::field('نام نمایشی پلن', 'sample_plan_name', '', 'text', '', false, 'required maxlength="80"')
            . '</div><div class="actions"><button class="btn">خواندن لوکیشن‌ها و ساخت پلن</button></div></form>'
            . ($rows === '' ? '' : '<h2>پلن‌های ساخته‌شده از کاربر نمونه</h2><div class="table-scroll" tabindex="0" role="region" aria-label="جدول اطلاعات"><table><thead><tr><th>نام پلن</th><th>شناسهٔ فاکسیما</th><th>تعداد لوکیشن</th></tr></thead><tbody>' . $rows . '</tbody></table></div>');
    }

    public static function keys(array $rows, ?string $newKey, string $inst, string $csrf, bool $setup = true): string
    {
        $out = '';
        if ($newKey !== null) {
            $out .= '<div class="keybox"><b>کلید جدید ساخته شد.</b> فقط همین یک بار نمایش داده می‌شود؛ الان کپی کنید و در فاکسیما وارد کنید.'
                . self::copyBox('newkey', $newKey) . '<span class="hint">فقط هش این کلید ذخیره شده و قابل بازیابی نیست. اگر گمش کردید کلید جدید بسازید.</span></div>';
        }
        $out .= '<p class="muted">هر نصب فاکسیما کلید اختصاصی خودش را دارد. برای عوض کردن کلید بدون قطعی: کلید جدید بسازید، در فاکسیما «🔐 ویرایش کلید» را بزنید، بعد کلید قبلی را باطل کنید.</p>';
        if ($rows !== []) {
            $out .= '<div class="table-scroll" tabindex="0" role="region" aria-label="جدول اطلاعات"><table><thead><tr><th>پیشوند</th><th>برچسب</th><th>نصب</th><th>ساخته‌شده</th><th>آخرین استفاده</th><th>وضعیت</th><th></th></tr></thead><tbody>';
            foreach ($rows as $r) {
                $active = $r['revoked_at'] === null;
                $out .= '<tr><td class="mono">' . self::e($r['prefix']) . '</td><td>' . self::e($r['label']) . '</td><td class="mono">' . self::e($r['installation_id']) . '</td>'
                    . '<td class="mono">' . gmdate('Y-m-d H:i', (int)$r['created_at']) . '</td>'
                    . '<td class="mono">' . ($r['last_used_at'] ? gmdate('Y-m-d H:i', (int)$r['last_used_at']) : '—') . '</td>'
                    . '<td><span class="badge ' . ($active ? 'ok">فعال' : 'bad">باطل') . '</span></td><td>'
                    . ($active ? '<form method="post" class="inline" data-confirm="کلید ' . self::e($r['prefix']) . ' باطل شود؟ فاکسیمایی که از آن استفاده می‌کند قطع می‌شود.">'
                        . self::hidden('revoke_key', 'keys', $csrf) . '<input type="hidden" name="prefix" value="' . self::e($r['prefix']) . '">'
                        . '<button class="btn danger sm">ابطال</button></form>' : '')
                    . '</td></tr>';
            }
            $out .= '</tbody></table></div>';
        }
        $out .= '<h2>ساخت کلید جدید</h2><form method="post">' . self::hidden('create_key', 'keys', $csrf)
            . '<div class="grid">' . self::field('برچسب', 'label', 'faoxima', 'text', 'فقط برای شناسایی، مثل faoxima-main') . '</div>'
            . '<div class="actions"><button class="btn">ساخت کلید برای «' . self::e($inst ?: 'faoxima-main') . '»</button>'
            . ($setup && $rows !== [] ? '<a class="btn ghost" href="?p=finish">ادامه: بررسی نهایی ←</a>' : '') . '</div></form>';
        return $out;
    }

    public static function finish(string $apiUrl, string $entryUrl, ?array $test, bool $installed, string $appDir, string $csrf, array $admin = []): string
    {
        $out = self::adminBox($admin, $installed, $csrf) . '<h2>آدرس کانکتور برای فاکسیما</h2><p class="muted">وقتی ربات «آدرس پایه HTTPS کانکتور» را خواست، همین را بفرستید:</p>'
            . self::copyBox('entry', $apiUrl)
            . '<p class="hint">پوشهٔ <code>faoxima/v1</code> همراه بستهٔ نصب است. فایل <code>.htaccess</code> مسیرهای API را به کانکتور می‌رساند.</p>';

        $out .= '<h2>بررسی خودکار</h2><p class="muted">کانکتور از طریق همین آدرس عمومی، مثل فاکسیما، صدا زده می‌شود: health با کلید (یک کلید موقت که بلافاصله حذف می‌شود)، بدون کلید، کلید غلط، فهرست پوشه و فایل‌های خصوصی.</p>';
        if ($test !== null) {
            $out .= '<ul class="list">';
            foreach ($test['results'] as [$state, $label, $detail]) {
                $icon = $state === 'ok' ? '✓' : ($state === 'warn' ? '!' : '✕');
                $out .= '<li><span class="dot ' . self::e($state) . '">' . $icon . '</span><span class="t">' . self::e($label) . '<span class="d">' . self::e($detail) . '</span></span></li>';
            }
            $out .= '</ul><p class="hint">آخرین اجرا: ' . gmdate('H:i:s', (int)$test['at']) . ' UTC</p>';
        }
        $out .= '<form method="post">' . self::hidden('self_test', 'finish', $csrf) . '<div class="actions"><button class="btn">' . ($test ? 'اجرای دوباره' : 'اجرای بررسی') . '</button></div></form>';

        $out .= '<h2>بررسی از بیرون (اختیاری)</h2><p class="muted">روی کامپیوتر خودتان (PowerShell یا Terminal) اجرا کنید و به‌جای KEY کلید کانکتور را بگذارید. '
            . 'انتظار: اولی 200 بدون Location، دومی 401، سومی 404.</p>'
            . self::copyBox('c1', 'curl -si -H "Authorization: Bearer KEY" ' . $apiUrl . '/health')
            . self::copyBox('c2', 'curl -si ' . $apiUrl . '/health')
            . self::copyBox('c3', 'curl -si ' . $entryUrl . '/');
        if (!$installed) {
            $out .= '<form method="post">' . self::hidden('mark_done', 'finish', $csrf)
                . '<div class="actions"><button class="btn ghost">از بیرون بررسی کردم؛ نصب کامل است</button></div></form>';
        }

        $out .= '<h2>اتصال در فاکسیما</h2><ol class="steps-list">'
            . '<li>پنل مدیریت تلگرام ← <b>افزودن پنل</b> ← <b>🧩 کانکتور عمومی (Universal)</b></li>'
            . '<li>یک نام بفرستید، بعد آدرس بالا را بفرستید.</li>'
            . '<li>کلید کانکتور (fxk_…) را از مرحلهٔ قبل بفرستید.</li>'
            . '<li>«🧩 پلن پیش‌فرض کانکتور» را تنظیم کنید (یا برای هر محصول یک پلن).</li>'
            . '<li>«⁉️ اتصال به پنل» را بزنید؛ بعد «ارسال خودکار فایل» را روشن کنید.</li>'
            . '<li>یک خرید آزمایشی یا اکانت تست بسازید و فایل .conf را در برنامهٔ WireGuard باز کنید.</li></ol>';

        $out .= '<h2>کرون (اختیاری)</h2><p class="muted">نیازی به ترمینال نیست: در cPanel → <b>Cron Jobs</b> یک کار «Once Per Day» با این دستور بسازید. '
            . 'خود کانکتور هم گاهی این پاک‌سازی را انجام می‌دهد.</p>'
            . self::copyBox('cron', '/usr/local/bin/php ' . $appDir . '/bin/cleanup.php >/dev/null 2>&1');

        $out .= '<h2>پایان کار</h2><p class="muted">برای امنیت، نصب‌کننده را قفل کنید. پیشنهاد بهتر: پوشهٔ <code>faoxima-setup</code> را در File Manager حذف کنید ؛ مدیریت کلیدها از پنل جداگانه انجام می‌شود.</p>'
            . '<form method="post" data-confirm="نصب‌کننده قفل شود؟ برای باز کردن دوباره باید فایل setup.disabled را در File Manager حذف کنید.">'
            . self::hidden('lock', 'finish', $csrf) . '<div class="actions"><button class="btn danger">قفل نصب‌کننده و ورود به مدیریت</button>'
            . ($installed ? '<span class="badge ok">نصب کامل شد</span>' : '') . '</div></form>';
        return $out;
    }

    // ============================================================ admin panel

    private static function adminBox(array $admin, bool $installed, string $csrf): string
    {
        if (!$installed || $admin === []) {
            return '';
        }
        $url = (string)$admin['url'];
        $out = '';
        if (is_array($admin['new'] ?? null)) {
            $out .= '<div class="keybox"><b>پنل مدیریت ساخته شد.</b> این اطلاعات ورود فقط همین یک بار نمایش داده می‌شود؛ همین الان جایی امن ذخیره کنید.'
                . '<h2>آدرس پنل مدیریت</h2>' . self::copyBox('adm-url', $url)
                . '<h2>نام کاربری</h2>' . self::copyBox('adm-user', (string)$admin['new']['username'])
                . '<h2>رمز عبور</h2>' . self::copyBox('adm-pass', (string)$admin['new']['password'])
                . '<span class="hint">فقط هش رمز ذخیره شده. بعد از ورود می‌توانید نام کاربری و رمز را در «حساب مدیر» عوض کنید.</span></div>';
        } elseif (($admin['username'] ?? null) === null) {
            $out .= '<h2>پنل مدیریت</h2><p class="muted">هنوز حساب پنل مدیریت ساخته نشده.</p>'
                . '<form method="post">' . self::hidden('reset_admin', 'finish', $csrf)
                . '<div class="actions"><button class="btn">ساخت حساب پنل مدیریت</button></div></form>';
        } else {
            $out .= '<h2>پنل مدیریت</h2><p>آدرس: <code>' . self::e($url) . '</code> — نام کاربری: <code>' . self::e((string)($admin['username'] ?? '')) . '</code></p>'
                . '<form method="post" data-confirm="رمز جدید ساخته شود؟ رمز فعلی و همهٔ ورودهای پنل مدیریت باطل می‌شوند.">'
                . self::hidden('reset_admin', 'finish', $csrf)
                . '<div class="actions"><button class="btn ghost">رمز پنل مدیریت را فراموش کرده‌ام؛ رمز جدید بساز</button></div></form>';
        }
        if (empty($admin['exists'])) {
            $out .= '<div class="alert err">پوشهٔ <code>faoxima-admin</code> در ریشهٔ سایت پیدا نشد. آن را از فایل zip کنار پوشهٔ <code>faoxima</code> آپلود کنید.</div>';
        }
        return $out;
    }

    public static function adminNotReady(): string
    {
        return '<p>پنل مدیریت بعد از پایان نصب فعال می‌شود.</p>'
            . '<p class="muted">نصب‌کننده (<code>/faoxima-setup/</code>) را باز کنید و تا مرحلهٔ «بررسی نهایی» پیش بروید؛ در پایان نام کاربری و رمز پنل مدیریت به شما نمایش داده می‌شود.</p>';
    }

    public static function adminLogin(array $flash, string $csrf): string
    {
        return self::flash($flash)
            . '<form method="post">' . self::hidden('login', '', $csrf)
            . self::field('نام کاربری', 'username', '', 'text', '', true, 'required autofocus autocomplete="username"')
            . self::field('رمز عبور', 'password', '', 'password', '', true, 'required')
            . '<div class="actions"><button class="btn">ورود</button></div></form>'
            . '<p class="hint">رمز را فراموش کرده‌اید؟ پوشهٔ <code>faoxima-setup</code> را دوباره آپلود کنید (و اگر قفل است فایل <code>faoxima-app/setup.disabled</code> را حذف کنید)، '
            . 'وارد نصب‌کننده شوید و در «بررسی نهایی» رمز جدید بسازید.</p>';
    }

    public static function menu(array $pages, string $current, string $user): string
    {
        $out = '';
        foreach ($pages as $key => $label) {
            $cls = 'step' . ($key === $current ? ' current' : '');
            $out .= '<a class="' . $cls . '" href="?p=' . $key . '"' . ($key === $current ? ' aria-current="page"' : '') . '><span class="n">' . self::icon($key) . '</span><span class="label">' . self::e($label) . '</span></a>';
        }
        return $out . '<div class="menu-user">وارد شده: <span class="mono">' . self::e($user) . '</span></div>';
    }

    public static function bytes(?int $bytes): string
    {
        if ($bytes === null) {
            return '—';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $v = (float)$bytes;
        while ($v >= 1024 && $i < count($units) - 1) {
            $v /= 1024;
            $i++;
        }
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') . ' ' . $units[$i];
    }

    private static function stateBadge(string $state): string
    {
        $map = [
            'active' => ['ok', 'فعال'], 'creating' => ['warn', 'در حال ساخت'], 'failed' => ['bad', 'ناموفق'], 'deleted' => ['bad', 'حذف‌شده'],
            'disabled' => ['bad', 'غیرفعال'], 'limited' => ['warn', 'پایان حجم'], 'expired' => ['warn', 'پایان زمان'], 'on_hold' => ['warn', 'در انتظار اتصال'],
        ];
        [$cls, $label] = $map[$state] ?? ['warn', $state];
        return '<span class="badge ' . $cls . '">' . self::e($label) . '</span>';
    }

    public static function home(array $health, array $counts, int $activeKeys, string $apiUrl): string
    {
        $up = (array)($health['upstream'] ?? []);
        $ok = ($health['status'] ?? '') === 'ok';
        $out = '<div class="stats">'
            . '<div class="stat hl"><b>' . (int)($counts['active'] ?? 0) . '</b><span>سرویس فعال</span></div>'
            . '<div class="stat"><b>' . (int)($counts['creating'] ?? 0) . '</b><span>در حال ساخت</span></div>'
            . '<div class="stat"><b>' . (int)($counts['deleted'] ?? 0) . '</b><span>حذف‌شده</span></div>'
            . '<div class="stat"><b>' . $activeKeys . '</b><span>کلید فعال</span></div></div>';

        $out .= '<h2>وضعیت اتصال</h2><ul class="list">'
            . '<li><span class="dot ' . ($ok ? 'ok">✓' : 'warn">!') . '</span><span class="t">وضعیت کانکتور: ' . ($ok ? 'ok' : 'degraded')
            . '<span class="d">' . self::e((string)($up['message'] ?? ($ok ? 'همه‌چیز عادی است' : ''))) . '</span></span></li>'
            . '<li><span class="dot ' . (!empty($up['reachable']) ? 'ok">✓' : 'bad">✕') . '</span><span class="t">دسترسی به پنل مقصد'
            . '<span class="d">' . (!empty($up['reachable']) ? 'در دسترس' . (isset($up['latency_ms']) ? ' — ' . (int)$up['latency_ms'] . ' ms' : '') : 'در دسترس نیست') . '</span></span></li>'
            . '<li><span class="dot ok">i</span><span class="t">پنل<span class="d mono">' . self::e(($health['panel']['name'] ?? 'WireGuard Reference') . ' ' . ($health['panel']['version'] ?? '')) . '</span></span></li>'
            . '<li><span class="dot ok">i</span><span class="t">قابلیت‌های اعلام‌شده<span class="d mono">' . self::e(implode(' · ', (array)($health['capabilities'] ?? []))) . '</span></span></li>'
            . '</ul>';
        $out .= '<h2>آدرس کانکتور برای فاکسیما</h2>' . self::copyBox('api', $apiUrl);
        return $out;
    }

    public static function services(array $rows, int $total, int $pageNo, string $q, string $state): string
    {
        $states = ['' => 'همه', 'active' => 'فعال', 'creating' => 'در حال ساخت', 'failed' => 'ناموفق', 'deleted' => 'حذف‌شده'];
        $opts = '';
        foreach ($states as $k => $label) {
            $opts .= '<option value="' . $k . '"' . ($k === $state ? ' selected' : '') . '>' . $label . '</option>';
        }
        $out = '<form method="get" class="toolbar"><input type="hidden" name="p" value="services">'
            . '<div class="field"><label for="q">جست‌وجو (نام کاربری، شناسه)</label><input id="q" name="q" class="ltr" dir="ltr" value="' . self::e($q) . '"></div>'
            . '<div class="field"><label for="state">وضعیت در کانکتور</label><select id="state" name="state">' . $opts . '</select></div>'
            . '<button class="btn">نمایش</button></form>'
            . '<p class="muted">' . $total . ' سرویس. وضعیت لحظه‌ای (مصرف، انقضا) را با کلیک روی هر سرویس از پنل ببینید. تغییر سرویس‌ها از خود فاکسیما انجام می‌شود.</p>';
        if ($rows === []) {
            return $out . '<div class="alert info">سرویسی پیدا نشد.</div>';
        }
        $out .= '<div class="table-scroll" tabindex="0" role="region" aria-label="جدول اطلاعات"><table><thead><tr><th>نام کاربری</th><th>پلن</th><th>وضعیت</th><th>ساخته‌شده</th><th>شناسهٔ فاکسیما</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $link = '?p=services&id=' . rawurlencode((string)$r['id']);
            $out .= '<tr class="click"><td class="mono"><a href="' . self::e($link) . '">' . self::e($r['label'] !== '' ? $r['label'] : '—') . '</a></td>'
                . '<td class="mono">' . self::e($r['plan_id'] ?? '—') . '</td><td>' . self::stateBadge((string)$r['state']) . ((int)$r['adopted'] === 1 ? ' <span class="badge warn">قدیمی</span>' : '') . '</td>'
                . '<td class="mono">' . gmdate('Y-m-d H:i', (int)$r['created_at']) . '</td>'
                . '<td class="mono"><a href="' . self::e($link) . '">' . self::e(mb_substr((string)$r['id'], 0, 13)) . '…</a></td></tr>';
        }
        $out .= '</tbody></table></div>';
        $pages = (int)ceil($total / 50);
        if ($pages > 1) {
            $base = '?p=services&q=' . rawurlencode($q) . '&state=' . rawurlencode($state) . '&n=';
            $out .= '<div class="pager">'
                . ($pageNo > 1 ? '<a class="btn ghost sm" href="' . self::e($base . ($pageNo - 1)) . '">→ قبلی</a>' : '')
                . '<span class="muted">صفحهٔ ' . $pageNo . ' از ' . $pages . '</span>'
                . ($pageNo < $pages ? '<a class="btn ghost sm" href="' . self::e($base . ($pageNo + 1)) . '">بعدی ←</a>' : '')
                . '</div>';
        }
        return $out;
    }

    public static function serviceDetail(array $row, ?array $live, ?string $error): string
    {
        $out = '<p><a class="btn ghost sm" href="?p=services">→ بازگشت به فهرست</a></p><h2>در کانکتور</h2><div class="kv">'
            . '<div>شناسهٔ فاکسیما</div><div class="mono">' . self::e($row['id']) . '</div>'
            . '<div>نام کاربری (label)</div><div class="mono">' . self::e($row['label']) . '</div>'
            . '<div>نام کاربری در پنل</div><div class="mono">' . self::e($row['upstream_username'] ?: '—') . '</div>'
            . '<div>پلن</div><div class="mono">' . self::e($row['plan_id'] ?? '—') . '</div>'
            . '<div>وضعیت در کانکتور</div><div>' . self::stateBadge((string)$row['state']) . '</div>'
            . '<div>ساخته‌شده</div><div class="mono">' . gmdate('Y-m-d H:i', (int)$row['created_at']) . ' UTC</div>'
            . ($row['deleted_at'] ? '<div>حذف‌شده</div><div class="mono">' . gmdate('Y-m-d H:i', (int)$row['deleted_at']) . ' UTC</div>' : '')
            . '</div>';
        if ($error !== null) {
            $out .= '<h2>وضعیت لحظه‌ای در پنل</h2><div class="alert err">' . self::e($error) . '</div>';
        } elseif ($live !== null) {
            $quota = $live['quota_bytes'];
            $used = $live['used_bytes'];
            $out .= '<h2>وضعیت لحظه‌ای در پنل</h2><div class="kv">'
                . '<div>وضعیت</div><div>' . self::stateBadge((string)$live['status']) . '</div>'
                . '<div>مصرف</div><div class="mono">' . self::bytes($used) . ' / ' . ($quota === null ? 'نامحدود' : self::bytes($quota)) . '</div>'
                . '<div>انقضا</div><div class="mono">' . self::e($live['expires_at'] ?? 'بدون انقضا') . '</div>'
                . ($live['on_hold_duration_seconds'] ? '<div>مدت بعد از اولین اتصال</div><div class="mono">' . round($live['on_hold_duration_seconds'] / 86400, 1) . ' روز</div>' : '')
                . '<div>آخرین اتصال</div><div class="mono">' . self::e($live['online_at'] ?? '—') . '</div>'
                . '<div>لینک اشتراک</div><div class="mono">' . self::e($live['subscription_url'] ?? '—') . '</div>'
                . '</div><p class="hint">زمان‌ها UTC هستند. برای تمدید، غیرفعال‌سازی یا حذف از فاکسیما استفاده کنید تا صورت‌حساب‌ها هماهنگ بمانند.</p>';
        }
        return $out;
    }

    public static function account(string $user, string $csrf): string
    {
        return '<p class="muted">برای هر تغییری رمز فعلی لازم است. بعد از ذخیره، همهٔ ورودهای دیگر به پنل مدیریت باطل می‌شوند.</p>'
            . '<form method="post">' . self::hidden('change_account', 'account', $csrf) . '<div class="grid">'
            . self::field('نام کاربری', 'username', $user, 'text', '۳ تا ۳۲ حرف انگلیسی، عدد یا . _ -', true, 'required')
            . self::field('رمز فعلی', 'current', '', 'password', '', true, 'required')
            . self::field('رمز جدید (اختیاری)', 'new', '', 'password', 'حداقل ۱۰ نویسه؛ خالی = بدون تغییر')
            . self::field('تکرار رمز جدید', 'confirm', '', 'password')
            . '</div><div class="actions"><button class="btn">ذخیره</button></div></form>';
    }

    /** @param list<string> $lines newest first; already free of secrets by design */
    public static function logs(array $lines): string
    {
        if ($lines === []) {
            return '<div class="alert info">هنوز گزارشی ثبت نشده.</div>';
        }
        $out = '<p class="muted">آخرین ' . count($lines) . ' درخواست و خطا، جدیدترین بالا. کلید، توکن و محتوای کانفیگ هرگز در گزارش ثبت نمی‌شود.</p><div class="log">';
        foreach ($lines as $line) {
            $out .= (str_contains($line, ' ERROR ') ? '<span class="e">' . self::e($line) . '</span>' : self::e($line)) . "\n";
        }
        return $out . '</div>';
    }
}
