<?php
// lg-smsbridge — administration page: phones, clients, limits, queue, history and a test send.

declare(strict_types=1);

namespace SmsBridge;

const STATUS_LABELS = ['queued' => 'queued', 'leased' => 'on phone', 'sent' => 'sent', 'delivered' => 'delivered',
    'undelivered' => 'not delivered', 'failed' => 'failed', 'expired' => 'expired'];

const LIMIT_LABELS = ['limit_hour' => ['1 hour', '/h'], 'limit_day' => ['1 day', '/day'],
    'limit_week' => ['7 days', '/7 days'], 'limit_month' => ['30 days', '/30 days']];

function h(mixed $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function fmt_time(mixed $t): string
{
    return $t === null ? '—' : date('M j, g:i A', (int) $t);
}

function when(mixed $t): string
{
    if ($t === null) {
        return '—';
    }
    $ago = time() - (int) $t;
    if ($ago < 60) {
        return "{$ago} s ago";
    }
    if ($ago < 3600) {
        return intdiv($ago, 60) . ' min ago';
    }
    return fmt_time($t);
}

function admin(string $base, string $sub = ''): void
{
    session_name('smsbridge');
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict',
        'secure' => ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off', 'path' => $base . '/admin']);
    session_start();
    header('X-Frame-Options: DENY');
    header('Cache-Control: no-store');
    $self = $base . '/admin';

    ensure_schema();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
    // A password change elsewhere signs this session out.
    if (!empty($_SESSION['admin']) && ($_SESSION['epoch'] ?? -1) !== admin_epoch()) {
        $_SESSION['admin'] = false;
    }

    if (empty($_SESSION['admin'])) {
        if (admin_hash() === '') {
            setup($self);
            return;
        }
        $error = '';
        $locked = lockout_remaining('admin');
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['password'])) {
            // A form from a page of the signed-in admin, sent after the session ended: not a sign-in attempt.
            header("Location: $self");
            return;
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && $locked === 0) {
            if (password_verify((string) ($_POST['password'] ?? ''), admin_hash())) {
                clear_failures('admin');
                sign_in($self);
                return;
            }
            record_failure('admin');
            sleep(1);
            $error = 'Wrong password.';
            $locked = lockout_remaining('admin');
        }
        if ($locked > 0) {
            http_response_code(429);
            header("Retry-After: $locked");
            $error = 'Too many failed attempts from this address. Try again in ' . (int) ceil($locked / 60) . ' min.';
        }
        page('Sign in · LG-smsBridge', '<form method="post" class="card narrow"><h2>LG-smsBridge</h2>'
            . ($error ? '<p class="err">' . h($error) . '</p>' : '')
            . '<label>Password<input type="password" name="password" autofocus required></label>'
            . '<button>Sign in</button></form>');
        return;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // Pages that save by themselves send their changes in the background and get JSON back.
        $auto = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
        if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
            // A form from an older page (sent twice, or after signing in again): nothing is done.
            if ($auto) {
                json_response(409, ['ok' => false, 'message' => 'This page has expired: reload it to keep editing.']);
                return;
            }
            $_SESSION['flash'] = ['err', 'That page had expired, so nothing was changed. Please try again.'];
            header("Location: $self");
            return;
        }
        if ($auto) {
            $result = admin_action($self, (string) ($_POST['action'] ?? ''));
            json_response(200, ['ok' => ($result[0] ?? 'ok') === 'ok', 'message' => strip_tags((string) ($result[1] ?? 'Saved.')),
                'address' => $result[2] ?? null, 'heading' => $result[3] ?? null]);
            return;
        }
        // Post/redirect/get: the result is shown once, after the redirect.
        $back = (string) ($_POST['back'] ?? '');
        $result = admin_action($self, (string) ($_POST['action'] ?? ''));
        if ($result !== null) {
            $_SESSION['flash'] = [$result[0], $result[1]];
            $back = $result[2] ?? $back;
        }
        header('Location: ' . (str_starts_with($back, $self) ? $back : $self));
        return;
    }
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    housekeeping();

    // Clean addresses: /admin, /admin/history, /admin/clients/{username}, /admin/phones/{slug}.
    $parts = explode('/', trim($sub, '/'));
    $key = rawurldecode($parts[1] ?? '');
    if ($sub === '' || $sub === '/') {
        page('LG-smsBridge', dashboard($self, $flash));
    } elseif ($parts[0] === 'password' && count($parts) === 1) {
        page('Admin password · LG-smsBridge', password_page($self, $flash));
    } elseif ($parts[0] === 'history' && count($parts) === 1) {
        page('History · LG-smsBridge', history($self, $flash));
    } elseif ($parts[0] === 'clients' && count($parts) === 2 && ($c = row('SELECT * FROM clients WHERE username = ?', [$key]))) {
        page($c['name'] . ' · LG-smsBridge', client_page($self, $c, $flash));
    } elseif ($parts[0] === 'phones' && count($parts) === 2 && ($d = row('SELECT * FROM devices WHERE slug = ?', [$key]))) {
        page(device_label($d) . ' · LG-smsBridge', device_page($self, $d, $flash));
    } else {
        http_response_code(404);
        page('Not found · LG-smsBridge', '<header><h1>LG-smsBridge</h1><a href="' . h($self) . '">← Dashboard</a></header>'
            . '<section class="card"><h2>Not found</h2><p class="muted">This page does not exist, or the client or phone '
            . 'was renamed or removed.</p></section>');
    }
}

function client_url(string $self, array $c): string
{
    return $self . '/clients/' . rawurlencode($c['username']);
}

function device_url(string $self, array $d): string
{
    return $self . '/phones/' . rawurlencode($d['slug']);
}

function sign_in(string $self): void
{
    session_regenerate_id(true);
    $_SESSION['admin'] = true;
    $_SESSION['epoch'] = admin_epoch();
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
    header("Location: $self");
}

/** A generated password waiting for "I have copied the password" (valid 15 minutes). */
function pending_password(): ?string
{
    $p = $_SESSION['pending_pw'] ?? null;
    return is_array($p) && time() - (int) $p[1] < 900 ? (string) $p[0] : null;
}

/** Shows a generated password once, with Copy, and the buttons that confirm or cancel it. */
function password_reveal(string $self, string $password, string $confirm, string $cancel, string $what): string
{
    return '<p>' . $what . '</p><div class="secret"><code id="newpw">' . h($password) . '</code>'
        . '<button type="button" class="plain" onclick="copyText(document.getElementById(\'newpw\').textContent,this)">Copy</button></div>'
        . '<p class="muted">It is shown only now and is not stored in readable form. Keep it in your password manager. '
        . 'It becomes the admin password only when you confirm below.</p><div class="actions">'
        . '<form method="post" action="' . h($self) . '" class="inline">' . csrf_field()
        . '<input type="hidden" name="action" value="' . h($confirm) . '"><button class="go">I have copied the password</button></form>'
        . '<form method="post" action="' . h($self) . '" class="inline">' . csrf_field()
        . '<input type="hidden" name="action" value="' . h($cancel) . '"><button class="plain">Cancel</button></form></div>';
}

/** First visit after installation: the server generates the only admin password. */
function setup(string $self): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
            header("Location: $self");
            return;
        }
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'setup_generate') {
            $_SESSION['pending_pw'] = [generate_admin_password(), time()];
        } elseif ($action === 'setup_cancel') {
            unset($_SESSION['pending_pw']);
        } elseif ($action === 'setup_confirm' && ($pw = pending_password()) !== null && admin_hash() === '') {
            store_admin_password($pw);
            unset($_SESSION['pending_pw']);
            sign_in($self);
            return;
        }
        header("Location: $self");
        return;
    }
    $pw = pending_password();
    $body = '<section class="card narrow wide"><h2>Welcome to LG-smsBridge</h2>' . ($pw === null
        ? '<p>This server has no admin password yet. The server generates it: there is one password and no username.</p>'
          . '<form method="post" action="' . h($self) . '">' . csrf_field()
          . '<input type="hidden" name="action" value="setup_generate"><button class="go">Generate the admin password</button></form>'
        : password_reveal($self, $pw, 'setup_confirm', 'setup_cancel', 'Your admin password:'))
        . '</section>';
    page('Set up · LG-smsBridge', $body);
}

function password_page(string $self, ?array $flash): string
{
    $pw = pending_password();
    return '<header><h1>LG-smsBridge</h1><a href="' . h($self) . '">← Dashboard</a></header>' . flash_html($flash)
        . '<section class="card"><h2>Admin password</h2>' . ($pw === null
            ? '<p>There is one admin password, generated by the server. You can replace it with a new one: the server '
              . 'generates it and shows it once; the current password stays in use until you confirm that you have '
              . 'copied the new one. Then every other signed-in browser is signed out.</p>'
              . '<form method="post" action="' . h($self) . '" data-confirm="Generate a new admin password? The current one '
              . 'stays in use until you confirm that you have copied the new one." data-confirm-ok="Generate">' . csrf_field()
              . '<input type="hidden" name="action" value="pw_generate"><input type="hidden" name="back" value="'
              . h("$self/password") . '"><button>Generate a new password</button></form>'
            : password_reveal($self, $pw, 'pw_confirm', 'pw_cancel', 'Your new admin password:'))
        . '</section>';
}

/** Reads and checks the limit fields of a form. Returns [values, error]. */
function posted_limits(bool $withTtl): array
{
    $v = [];
    foreach (array_keys(LIMIT_WINDOWS) as $f) {
        $v[$f] = (int) ($_POST[$f] ?? 0);
    }
    $v['min_interval'] = (int) ($_POST['min_interval'] ?? 0);
    foreach ($v as $n) {
        if ($n < 0 || $n > 10000000) {
            return [[], 'Limits must be whole numbers from 0 upwards (0 = no limit).'];
        }
    }
    $v['window_start'] = trim((string) ($_POST['window_start'] ?? ''));
    $v['window_end'] = trim((string) ($_POST['window_end'] ?? ''));
    $time = '/^([01]\d|2[0-3]):[0-5]\d$/';
    if (($v['window_start'] === '') !== ($v['window_end'] === '')
        || ($v['window_start'] !== '' && (!preg_match($time, $v['window_start']) || !preg_match($time, $v['window_end'])))) {
        return [[], 'The sending window needs both times (HH:MM), or neither.'];
    }
    if ($withTtl) {
        $ttl = (int) ($_POST['ttl_minutes'] ?? 0);
        if ($ttl < 0 || $ttl > 525600) {
            return [[], 'The message lifetime must be from 0 to 525600 minutes.'];
        }
        $v['ttl_seconds'] = $ttl * 60;
    }
    return [$v, null];
}

function save_row(string $table, int $id, array $values): void
{
    $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($values)));
    q("UPDATE $table SET $set WHERE id = ?", [...array_values($values), $id]);
}

/** Runs a form action. Returns [kind, html, redirect?] to show once, or null. */
function admin_action(string $self, string $action): ?array
{
    $id = (int) ($_POST['id'] ?? 0);
    switch ($action) {
        case 'logout':
            $_SESSION = [];
            session_destroy();
            return null;
        case 'pair':
            return ['ok', 'Pairing code (valid for 15 minutes, single use): <code class="big">'
                . h(new_pairing_code()) . '</code>', $self];
        case 'device_toggle':
            q('UPDATE devices SET active = 1 - active WHERE id = ?', [$id]);
            return null;
        case 'device_delete':
            q("UPDATE messages SET status = 'queued', device_id = NULL, lease_until = NULL
               WHERE device_id = ? AND status = 'leased'", [$id]);
            q('DELETE FROM devices WHERE id = ?', [$id]);
            q('DELETE FROM client_devices WHERE device_id = ?', [$id]);
            return ['ok', 'Phone removed.', $self];
        case 'device_save':
            [$v, $error] = posted_limits(false);
            if ($error !== null) {
                return ['err', h($error)];
            }
            $v['alias'] = mb_substr(trim((string) ($_POST['alias'] ?? '')), 0, 100);
            $v['clients_restricted'] = ($_POST['restricted'] ?? '') === '1' ? 1 : 0;
            $v['priority'] = ($_POST['priority'] ?? '') === '2' ? 2 : 1;
            $v['backup_delay'] = (int) ($_POST['backup_delay'] ?? 60);
            $v['weight'] = (int) ($_POST['weight'] ?? 1);
            if ($v['backup_delay'] < 0 || $v['backup_delay'] > 86400 || $v['weight'] < 1 || $v['weight'] > 100) {
                return ['err', 'The backup delay must be 0–86400 seconds and the weight 1–100.'];
            }
            save_row('devices', $id, $v);
            save_links('device_id', $id, $_POST['links'] ?? []);
            // The address follows the name shown for the phone.
            $slug = update_device_slug(row('SELECT * FROM devices WHERE id = ?', [$id]));
            return ['ok', 'Phone saved.', $self . '/phones/' . rawurlencode($slug),
                'Phone: ' . device_label(row('SELECT * FROM devices WHERE id = ?', [$id]))];
        case 'client_add':
            $user = strtolower(trim((string) ($_POST['username'] ?? '')));
            if (!preg_match('/^[a-z0-9._-]{3,64}$/', $user)) {
                return ['err', 'Invalid username (3–64 characters: letters, digits, . _ -).'];
            }
            if (val('SELECT COUNT(*) FROM clients WHERE username = ?', [$user])) {
                return ['err', 'That username already exists.'];
            }
            $pass = bin2hex(random_bytes(16));
            q('INSERT INTO clients (name, username, password_hash, ttl_seconds, created_at) VALUES (?, ?, ?, ?, ?)',
                [trim((string) ($_POST['name'] ?? '')) ?: $user, $user, password_hash($pass, PASSWORD_DEFAULT),
                    (int) config()['message_ttl_seconds'], time()]);
            return ['ok', 'Client created. Username <code>' . h($user) . '</code>, password <code>'
                . h($pass) . '</code> — copy it now, it is not shown again.'];
        case 'client_save':
            [$v, $error] = posted_limits(true);
            if ($error !== null) {
                return ['err', h($error)];
            }
            $name = trim((string) ($_POST['name'] ?? ''));
            if ($name === '') {
                return ['err', 'The client needs a name.'];
            }
            $v['name'] = mb_substr($name, 0, 100);
            $v['phones_restricted'] = ($_POST['restricted'] ?? '') === '1' ? 1 : 0;
            save_row('clients', $id, $v);
            save_links('client_id', $id, $_POST['links'] ?? []);
            return ['ok', 'Client saved.', null, 'Client: ' . $v['name']];
        case 'client_reset':
            $pass = bin2hex(random_bytes(16));
            q('UPDATE clients SET password_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $id]);
            return ['ok', 'New password: <code>' . h($pass) . '</code> — copy it now, it is not shown again.'];
        case 'client_delete':
            $c = row('SELECT * FROM clients WHERE id = ?', [$id]);
            if ($c === null) {
                return ['err', 'Client not found.', $self];
            }
            foreach (q("SELECT * FROM messages WHERE client_id = ? AND status IN ('queued', 'leased')", [$id])->fetchAll() as $m) {
                set_status($m, 'failed', 'client deleted');
            }
            q('DELETE FROM clients WHERE id = ?', [$id]);
            q('DELETE FROM client_devices WHERE client_id = ?', [$id]);
            return ['ok', 'Client “' . h($c['name']) . '” deleted. Its sent messages stay in the history.', $self];
        case 'distribution':
            set_setting('distribution', ($_POST['mode'] ?? '') === 'balanced' ? 'balanced' : 'first');
            return ['ok', 'Distribution between phones: ' . (distribution_mode() === 'balanced' ? 'balanced' : 'first come') . '.', $self];
        case 'client_toggle':
            q('UPDATE clients SET active = 1 - active WHERE id = ?', [$id]);
            return null;
        case 'test':
            [$numbers, $error] = validate_send([(string) ($_POST['to'] ?? '')], (string) ($_POST['text'] ?? ''));
            if ($error !== null) {
                return ['err', h($error)];
            }
            $client = row('SELECT id FROM clients ORDER BY id LIMIT 1');
            if ($client === null) {
                return ['err', 'Create a client first.'];
            }
            enqueue((int) $client['id'], $numbers[0], (string) $_POST['text'], 'admin', '', '', 0);
            return ['ok', 'Test message queued.'];
        case 'pw_generate':
            $_SESSION['pending_pw'] = [generate_admin_password(), time()];
            return ['ok', 'A new password was generated. It is not in use yet.', $self . '/password'];
        case 'pw_confirm':
            $pending = pending_password();
            if ($pending === null) {
                return ['err', 'The new password expired before it was confirmed. Generate another one.', $self . '/password'];
            }
            $_SESSION['epoch'] = store_admin_password($pending);
            unset($_SESSION['pending_pw']);
            return ['ok', 'The new password is now in use. Other signed-in browsers were signed out.', $self];
        case 'pw_cancel':
            unset($_SESSION['pending_pw']);
            return ['ok', 'Cancelled. The current password is still in use.', $self . '/password'];
        case 'unlock':
            $scope = (string) ($_POST['scope'] ?? '');
            if (isset(LOCKOUT_SCOPES[$scope])) {
                clear_failures($scope, (string) ($_POST['ip'] ?? ''));
            }
            return ['ok', 'Address unlocked.'];
        case 'cancel':
            $m = row("SELECT * FROM messages WHERE id = ? AND status IN ('queued', 'leased')", [$id]);
            if ($m !== null) {
                set_status($m, 'failed', 'cancelled by the administrator');
            }
            return null;
    }
    return ['err', 'Unknown action.'];
}

/** Replaces the links of a client ($col = client_id) or a phone ($col = device_id) with the posted ids. */
function save_links(string $col, int $id, mixed $ids): void
{
    $other = $col === 'client_id' ? 'device_id' : 'client_id';
    $table = $col === 'client_id' ? 'devices' : 'clients';
    q("DELETE FROM client_devices WHERE $col = ?", [$id]);
    foreach (array_unique(array_map('intval', is_array($ids) ? $ids : [])) as $o) {
        if ($o > 0 && val("SELECT COUNT(*) FROM $table WHERE id = ?", [$o])) {
            q("INSERT INTO client_devices ($col, $other) VALUES (?, ?)", [$id, $o]);
        }
    }
}

/**
 * "All / only these" choice with one box per item on the other side. The boxes are the shared links,
 * so ticking a client on a phone's page also ticks that phone on the client's page.
 */
function link_fields(string $title, string $all, string $only, bool $restricted, array $items, array $linked, string $note): string
{
    $html = '<h2>' . h($title) . '</h2><div class="choice"><label class="opt-line"><input type="radio" name="restricted" value="0"'
        . ($restricted ? '' : ' checked') . '> ' . h($all) . '</label><label class="opt-line"><input type="radio" name="restricted" value="1"'
        . ($restricted ? ' checked' : '') . '> ' . h($only) . '</label></div><div class="checks">';
    if (!$items) {
        $html .= '<span class="muted">None yet.</span>';
    }
    foreach ($items as $id => $label) {
        $html .= '<label class="opt-line"><input type="checkbox" name="links[]" value="' . (int) $id . '"'
            . (in_array((int) $id, $linked, true) ? ' checked' : '') . '> ' . h($label) . '</label>';
    }
    return $html . '</div><p class="muted">' . $note . '</p>';
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
}

function form(string $self, string $action, string $label, array $hidden = [], string $class = ''): string
{
    $f = '<form method="post" action="' . h($self) . '" class="inline">' . csrf_field()
        . '<input type="hidden" name="action" value="' . h($action) . '">'
        . '<input type="hidden" name="back" value="' . h($_SERVER['REQUEST_URI'] ?? $self) . '">';
    foreach ($hidden as $k => $v) {
        $f .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    }
    return $f . '<button class="' . h($class) . '">' . h($label) . '</button></form>';
}

function flash_html(?array $flash): string
{
    return $flash ? '<p class="' . ($flash[0] === 'ok' ? 'ok' : 'err') . '">' . $flash[1] . '</p>' : '';
}

/** Short description of a client's or phone's limits. */
function limits_summary(array $r, bool $withTtl): string
{
    $parts = [];
    foreach (LIMIT_LABELS as $f => [, $unit]) {
        if ((int) $r[$f] > 0) {
            $parts[] = (int) $r[$f] . $unit;
        }
    }
    if ((int) $r['min_interval'] > 0) {
        $parts[] = (int) $r['min_interval'] . ' s gap';
    }
    if ($r['window_start'] !== '' && $r['window_end'] !== '') {
        $parts[] = h($r['window_start']) . '–' . h($r['window_end']);
    }
    if ($withTtl) {
        $parts[] = (int) $r['ttl_seconds'] > 0 ? 'expires ' . duration((int) $r['ttl_seconds']) : 'never expires';
    }
    return $parts ? implode(' · ', $parts) : 'no limits';
}

function duration(int $s): string
{
    return match (true) {
        $s % 86400 === 0 => ($s / 86400) . ' d',
        $s % 3600 === 0 => ($s / 3600) . ' h',
        default => round($s / 60) . ' min',
    };
}

/** Form fields for the limits, with the current usage beside each window. */
function limit_fields(array $r, string $col, bool $withTtl): string
{
    $used = usage($col, (int) $r['id']);
    $html = '<h2>Usage limits <small>0 = no limit</small></h2><div class="fields">';
    foreach (LIMIT_LABELS as $f => [$label]) {
        $html .= '<label>SMS in ' . $label . '<input type="number" min="0" name="' . $f . '" value="'
            . (int) $r[$f] . '"><small>used now: ' . $used[$f] . '</small></label>';
    }
    $html .= '<label>Minimum gap (seconds)<input type="number" min="0" name="min_interval" value="'
        . (int) $r['min_interval'] . '"></label>'
        . '<label>Send from<input type="time" name="window_start" value="' . h($r['window_start']) . '"></label>'
        . '<label>Send until<input type="time" name="window_end" value="' . h($r['window_end']) . '">'
        . '<small>server time (' . h(config()['timezone']) . '); empty = any time</small></label>';
    if ($withTtl) {
        $html .= '<label>Message lifetime (minutes)<input type="number" min="0" name="ttl_minutes" value="'
            . intdiv((int) $r['ttl_seconds'], 60) . '"><small>queued longer than this → expired; 0 = never</small></label>';
    }
    return $html . '</div><p class="muted">Limits count SMS parts: a message split in 3 parts counts as 3. '
        . 'When a limit is reached, messages stay queued until it allows them again.</p>';
}

function dashboard(string $self, ?array $flash): string
{
    $html = '<header><h1>LG-smsBridge</h1><span class="hlinks"><a href="' . h(substr($self, 0, -strlen('/admin')) . '/docs')
        . '" target="_blank" rel="noopener">Integration guide</a><a href="' . h("$self/password") . '">Admin password</a>'
        . form($self, 'logout', 'Sign out', [], 'link') . '</span></header>'
        . flash_html($flash);

    $counts = [];
    foreach (q('SELECT status, COUNT(*) AS n FROM messages GROUP BY status')->fetchAll() as $r) {
        $counts[$r['status']] = (int) $r['n'];
    }
    $html .= '<section class="stats">';
    foreach (['queued' => 'Queued', 'leased' => 'On phone', 'sent' => 'Sent', 'delivered' => 'Delivered',
                 'failed' => 'Failed', 'expired' => 'Expired'] as $k => $label) {
        $html .= '<div><b>' . ($counts[$k] ?? 0) . '</b><span>' . $label . '</span></div>';
    }
    $html .= '</section>';

    // Test
    $html .= '<section class="card"><h2>Send a test</h2><form method="post" class="row">' . csrf_field()
        . '<input type="hidden" name="action" value="test"><input class="phone" name="to" type="tel" placeholder="+1…" required>'
        . '<input class="grow" id="testtext" name="text" placeholder="Text" value="LG-smsBridge test" required '
        . 'maxlength="' . (int) config()['max_text_length'] . '"><button class="go">Queue</button></form>'
        . '<div class="smsinfo" tabindex="0" aria-describedby="smstip"><span id="smscount"></span>'
        . '<div class="tip" id="smstip" role="tooltip"></div></div></section>' . sms_counter_js();

    // Clients
    $html .= '<section class="card"><h2>Clients</h2><div class="tw"><table><tr><th class="edit"></th><th>Name</th><th>Username</th>'
        . '<th>Limits</th><th class="opt">Phones</th><th>Queued</th></tr>';
    $stranded = stranded_clients();
    foreach (q('SELECT * FROM clients ORDER BY LOWER(name), id')->fetchAll() as $c) {
        $phones = $c['phones_restricted'] ? count(linked_ids('client_id', (int) $c['id'])) . ' only' : 'any';
        $queued = val("SELECT COUNT(*) FROM messages WHERE client_id = ? AND status = 'queued'", [$c['id']]);
        $html .= '<tr><td class="edit"><a class="btn" href="' . h(client_url($self, $c)) . '">Edit</a></td><td>'
            . h($c['name']) . (!$c['active'] ? '<small class="sub">suspended</small>' : '')
            . (isset($stranded[(int) $c['id']]) && $c['active'] ? '<small class="sub warn">no phone can send</small>' : '')
            . '</td><td><code>' . h($c['username']) . '</code></td><td class="lim">' . limits_summary($c, true)
            . '</td><td class="opt lim">' . $phones . '</td><td>' . (int) $queued . '</td></tr>';
    }
    $html .= '</table></div><form method="post" class="row">' . csrf_field() . '<input type="hidden" name="action" value="client_add">'
        . '<input name="name" placeholder="Name (e.g. My app)"><input name="username" placeholder="username" required>'
        . '<button>Create client</button></form></section>';

    // Phones
    $html .= '<section class="card"><h2>Phones</h2><div class="tw"><table><tr><th class="edit"></th><th>Name</th><th>Last contact</th>'
        . '<th class="opt">Status</th><th class="opt">App</th><th>Limits</th><th class="opt">Serves</th><th>24 h</th></tr>';
    $poll = config()['poll_seconds'];
    foreach (q("SELECT * FROM devices ORDER BY LOWER(CASE WHEN alias <> '' THEN alias ELSE name END), id")->fetchAll() as $d) {
        $seen = $d['last_seen_at'];
        $online = $seen !== null && time() - (int) $seen < max(60, $poll * 6);
        $html .= '<tr><td class="edit"><a class="btn" href="' . h(device_url($self, $d)) . '">Edit</a></td><td>'
            . h(device_label($d)) . ($d['alias'] !== '' ? '<small class="sub">' . h($d['name']) . '</small>' : '')
            . (!$d['active'] ? '<small class="sub">suspended</small>' : '')
            . '</td><td class="nowrap"><span class="dot ' . ($online ? 'on' : 'off') . '"></span>' . when($seen)
            . '</td><td class="opt">' . h($d['info']) . '</td><td class="opt">' . h($d['app_version']) . '</td><td class="lim">'
            . limits_summary($d, false) . '</td><td class="opt lim">'
            . ($d['clients_restricted'] ? count(linked_ids('device_id', (int) $d['id'])) . ' clients only' : 'all clients')
            . ((int) $d['priority'] === 2 ? ' · backup after ' . duration((int) $d['backup_delay']) : '')
            . ((int) $d['weight'] !== 1 ? ' · weight ' . (int) $d['weight'] : '')
            . '</td><td>' . usage('device_id', (int) $d['id'])['limit_day'] . '</td></tr>';
    }
    $mode = distribution_mode();
    $html .= '</table></div><div class="row between">' . form($self, 'pair', 'Pair a phone')
        . '<form method="post" action="' . h($self) . '" class="inline dist">' . csrf_field()
        . '<input type="hidden" name="action" value="distribution"><label class="inline-label">Distribution '
        . '<select name="mode"><option value="first"' . ($mode === 'first' ? ' selected' : '') . '>First come</option>'
        . '<option value="balanced"' . ($mode === 'balanced' ? ' selected' : '') . '>Balanced</option></select></label>'
        . '<button class="plain">Save</button></form></div>'
        . '<p class="muted">First come: the phone that asks first sends. Balanced: the next message goes to the online phone '
        . 'that has sent the fewest SMS in 24 hours for its weight. Backup phones and each phone\'s clients and limits apply in both.</p></section>';

    // Lockouts (only while there are any)
    if ($locks = active_lockouts()) {
        $html .= '<section class="card"><h2>Locked addresses</h2><p class="muted">Refused after '
            . (int) config()['lockout_failures'] . ' failed sign-ins in ' . duration((int) config()['lockout_window'])
            . '; each lock lasts ' . duration((int) config()['lockout_seconds']) . ' after the last failure.</p>'
            . '<div class="tw"><table><tr><th>Access</th><th>Address</th><th>Failures</th><th>Unlocks in</th><th></th></tr>';
        foreach ($locks as [$scope, $ip, $n, $left]) {
            $html .= '<tr><td>' . h(LOCKOUT_SCOPES[$scope] ?? $scope) . '</td><td><code>' . h($ip) . '</code></td><td>' . $n
                . '</td><td>' . (int) ceil($left / 60) . ' min</td><td class="actions">'
                . form($self, 'unlock', 'Unlock', ['scope' => $scope, 'ip' => $ip]) . '</td></tr>';
        }
        $html .= '</table></div></section>';
    }

    // Messages
    $rows = q('SELECT m.*, c.username, d.name AS device, d.alias AS device_alias FROM messages m
               LEFT JOIN clients c ON c.id = m.client_id LEFT JOIN devices d ON d.id = m.device_id
               ORDER BY m.id DESC LIMIT 20')->fetchAll();
    return $html . '<section class="card"><div class="head"><h2>Latest messages</h2><a href="' . h("$self/history") . '">View history →</a></div>' . messages_table($self, $rows, false) . '</section>';
}

/** Live SMS counter for the test text: same splitting as sms_split() on the server. */
function sms_counter_js(): string
{
    $flags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP;
    return '<script>(function(){var BASIC=' . json_encode(GSM_BASIC, $flags) . ',EXT=' . json_encode(GSM_EXT, $flags) . ';'
        . 'function split(t){var ch=Array.from(t),bad=[];ch.forEach(function(c){if(BASIC.indexOf(c)<0&&EXT.indexOf(c)<0&&bad.indexOf(c)<0)bad.push(c)});'
        . 'var gsm=!bad.length,cost=gsm?function(c){return EXT.indexOf(c)>=0?2:1}:function(c){return c.codePointAt(0)>0xFFFF?2:1},'
        . 'single=gsm?160:70,per=gsm?153:67,units=0,segs=[];ch.forEach(function(c){units+=cost(c)});'
        . 'if(units<=single){if(t)segs=[t]}else{var cur="",u=0;ch.forEach(function(c){var k=cost(c);if(u+k>per){segs.push(cur);cur="";u=0}cur+=c;u+=k});segs.push(cur)}'
        . 'return{gsm:gsm,bad:bad,units:units,segs:segs,single:single,per:per,cost:cost}}'
        . 'var input=document.getElementById("testtext"),count=document.getElementById("smscount"),tip=document.getElementById("smstip");'
        . 'function el(tag,cls,text){var e=document.createElement(tag);if(cls)e.className=cls;if(text!=null)e.textContent=text;return e}'
        . 'function update(){var r=split(input.value),n=Math.max(1,r.segs.length),cap=r.segs.length>1?n*r.per:r.single;'
        . 'count.textContent=Array.from(input.value).length+" characters · "+(r.gsm?"GSM":"Unicode")+" · "+n+" SMS · "+Math.max(0,cap-r.units)+" left"+(r.segs.length>1?" before another SMS":"");'
        . 'tip.textContent="";tip.appendChild(el("b",null,n===1?"Sent as 1 SMS":"Split into "+n+" SMS"));'
        . 'tip.appendChild(el("div","tipnote",r.gsm?"GSM alphabet: 160 characters in one SMS, 153 per part when split.":'
        . '"Unicode because of: "+r.bad.slice(0,8).join(" ")+(r.bad.length>8?" …":"")+" — 70 characters in one SMS, 67 per part."));'
        . 'r.segs.forEach(function(sg,i){var u=0;Array.from(sg).forEach(function(c){u+=r.cost(c)});var d=el("div","seg");'
        . 'd.appendChild(el("span","seghead","SMS "+(i+1)+" · "+u+"/"+(r.segs.length>1?r.per:r.single)));d.appendChild(el("pre",null,sg));tip.appendChild(d)})}'
        . 'input.addEventListener("input",update);update()})();</script>';
}

/**
 * An edit page: one form whose fields are spread over several cards, one card per topic.
 * There is no Save button: every change is saved at once in the background (see the autosave script).
 */
function edit_cards(string $self, string $action, int $id, string $back, array $cards): string
{
    $html = '<form method="post" action="' . h($self) . '" data-autosave>' . csrf_field()
        . '<input type="hidden" name="action" value="' . h($action) . '"><input type="hidden" name="id" value="' . $id . '">'
        . '<input type="hidden" name="back" value="' . h($back) . '">';
    foreach ($cards as $card) {
        $html .= '<section class="card">' . $card . '</section>';
    }
    return $html . '</form><div id="savestate" class="savestate" role="status" aria-live="polite">Changes are saved automatically</div>';
}

function client_page(string $self, array $c, ?array $flash): string
{
    $phones = array_column(array_map(fn($d) => ['id' => $d['id'], 'l' => device_label($d)],
        q("SELECT * FROM devices ORDER BY LOWER(CASE WHEN alias <> '' THEN alias ELSE name END), id")->fetchAll()), 'l', 'id');
    return '<header><h1>LG-smsBridge</h1><a href="' . h($self) . '">← Dashboard</a></header>' . flash_html($flash)
        . edit_cards($self, 'client_save', (int) $c['id'], client_url($self, $c), [
            '<h2>Client: ' . h($c['name']) . '</h2>'
            . '<div class="fields"><label>Name<input name="name" value="' . h($c['name']) . '" required></label>'
            . '<label>Username<input value="' . h($c['username']) . '" disabled></label>'
            . '<label>Status<input value="' . ($c['active'] ? 'active' : 'suspended') . '" disabled></label></div>',
            limit_fields($c, 'client_id', true),
            link_fields('Phones', 'Any phone', 'Only these phones', (bool) $c['phones_restricted'], $phones,
                linked_ids('client_id', (int) $c['id']),
                'A phone must also accept this client: a phone set to “Only these clients” needs this client ticked on its page '
                . '(ticking it here does that too).'
                . (isset(stranded_clients()[(int) $c['id']]) ? ' <b class="warn">No active phone can send this client\'s messages now: '
                    . 'they wait in the queue until they expire.</b>' : '')),
        ])
        . '<section class="card"><h2>Access</h2><p class="muted">The client signs in with its username and password '
        . '(Kannel <code>username</code>/<code>password</code>, or HTTP Basic on the JSON API).</p><div class="actions split">'
        . form($self, 'client_reset', 'New password', ['id' => $c['id']])
        . form($self, 'client_toggle', $c['active'] ? 'Suspend' : 'Resume', ['id' => $c['id']], $c['active'] ? 'danger' : '') . '</div></section>'
        . '<section class="card"><h2>Delete client</h2><p class="muted">The client can no longer send. Its queued messages are '
        . 'cancelled; sent ones stay in the history until they are ' . (int) config()['retention_days'] . ' days old. '
        . 'This cannot be undone — to stop it for a while, use Suspend.</p>'
        . '<form method="post" action="' . h($self) . '" class="to-right" data-confirm="' . h('Delete the client “' . $c['name']
            . '” for good? This cannot be undone.') . '" data-confirm-ok="Delete client" data-confirm-class="danger">' . csrf_field()
        . '<input type="hidden" name="action" value="client_delete">'
        . '<input type="hidden" name="id" value="' . (int) $c['id'] . '"><button class="danger">Delete client</button></form></section>';
}

function device_page(string $self, array $d, ?array $flash): string
{
    return '<header><h1>LG-smsBridge</h1><a href="' . h($self) . '">← Dashboard</a></header>' . flash_html($flash)
        . edit_cards($self, 'device_save', (int) $d['id'], device_url($self, $d), [
            '<h2>Phone: ' . h(device_label($d)) . '</h2>'
            . '<div class="fields"><label>Alias<input name="alias" value="' . h($d['alias']) . '" placeholder="' . h($d['name'])
            . '"><small>shown instead of the phone\'s own name; empty = use the phone\'s name</small></label>'
            . '<label>Name set on the phone<input value="' . h($d['name']) . '" disabled></label>'
            . '<label>Device key<input value="' . h($d['device_key'] ?: '—') . '" disabled><small>identifies the phone when it pairs again</small></label>'
            . '<label>App · last contact<input value="' . h($d['app_version'] . ' · ' . when($d['last_seen_at'])) . '" disabled></label></div>',
            limit_fields($d, 'device_id', false),
            link_fields('Clients', 'All clients', 'Only these clients', (bool) $d['clients_restricted'],
                array_column(q('SELECT id, name FROM clients ORDER BY LOWER(name), id')->fetchAll(), 'name', 'id'),
                linked_ids('device_id', (int) $d['id']),
                'A client may also be limited to some phones on its own page; then it must have this phone ticked '
                . '(ticking it here does that too).'),
            '<h2>Sharing with other phones</h2><div class="fields">'
            . '<label>Role<select name="priority"><option value="1"' . ((int) $d['priority'] === 1 ? ' selected' : '') . '>Main</option>'
            . '<option value="2"' . ((int) $d['priority'] === 2 ? ' selected' : '') . '>Backup</option></select>'
            . '<small>a backup phone only sends messages that waited the backup delay (e.g. when the main phones are off or at their limits)</small></label>'
            . '<label>Backup delay (seconds)<input type="number" min="0" name="backup_delay" value="' . (int) $d['backup_delay'] . '"></label>'
            . '<label>Weight<input type="number" min="1" max="100" name="weight" value="' . (int) $d['weight'] . '">'
            . '<small>in balanced distribution, weight 2 sends twice as many SMS as weight 1</small></label></div>'
            . '<p class="muted">Distribution between phones is now <b>' . (distribution_mode() === 'balanced' ? 'balanced' : 'first come')
            . '</b> (changed on the dashboard, under Phones).</p>',
        ])
        . '<section class="card"><h2>Suspend or remove</h2><div class="actions split">'
        . form($self, 'device_toggle', $d['active'] ? 'Suspend' : 'Resume', ['id' => $d['id']], $d['active'] ? 'danger' : '')
        . form($self, 'device_delete', 'Remove', ['id' => $d['id']], 'danger')
        . '</div><p class="muted">A removed phone needs a new pairing code. If it pairs again, it gets its alias and limits back.</p></section>';
}

function messages_table(string $self, array $rows, bool $full): string
{
    $showText = $full && config()['keep_text'];
    $html = '<div class="tw"><table><tr><th>Created</th><th>To</th><th>Client</th>'
        . ($full ? '<th class="opt">Phone</th>' : '') . '<th class="opt">Parts</th><th>Status</th><th class="opt">Tries</th>'
        . ($full ? '<th>Sent</th>' : '') . ($showText ? '<th>Text</th>' : '')
        . '<th>Error</th><th></th></tr>';
    if (!$rows) {
        $html .= '<tr><td colspan="12" class="empty">No messages.</td></tr>';
    }
    foreach ($rows as $m) {
        $phone = ($m['device_alias'] ?? '') !== '' ? $m['device_alias'] : ($m['device'] ?? null);
        $html .= '<tr><td class="nowrap" title="' . date('Y-m-d H:i:s', (int) $m['created_at']) . '">'
            . ($full ? fmt_time($m['created_at']) : when($m['created_at'])) . '</td><td class="nowrap">'
            . h($m['to_number']) . '</td><td>' . ($m['username'] !== null ? h($m['username']) : '<i class="muted">deleted client</i>') . '</td>'
            . ($full ? '<td class="opt">' . h($phone ?? '—') . '</td>' : '')
            . '<td class="opt">' . (int) $m['parts'] . '</td><td><span class="st ' . h($m['status']) . '">'
            . h(STATUS_LABELS[$m['status']] ?? $m['status']) . '</span></td><td class="opt">' . (int) $m['attempts'] . '</td>'
            . ($full ? '<td class="nowrap">' . fmt_time($m['sent_at'])
                . ($m['delivered_at'] !== null ? '<small class="sub">delivered ' . date('g:i A', (int) $m['delivered_at']) . '</small>' : '')
                . '</td>' : '')
            . ($showText ? '<td>' . h($m['text'] ?? '') . '</td>' : '')
            . '<td class="errtxt">' . str_replace('_', '_<wbr>', h($m['error'])) . '</td><td>'
            . (in_array($m['status'], ['queued', 'leased'], true) ? form($self, 'cancel', 'Cancel', ['id' => $m['id']], 'link') : '')
            . '</td></tr>';
    }
    return $html . '</table></div>';
}

/** Full message history with filters and pages. */
function history(string $self, ?array $flash): string
{
    $f = [
        'status' => (string) ($_GET['status'] ?? ''),
        'to' => trim((string) ($_GET['to'] ?? '')),
        'client' => strtolower(trim((string) ($_GET['client'] ?? ''))),
        'from' => (string) ($_GET['from'] ?? ''),
        'until' => (string) ($_GET['until'] ?? ''),
    ];
    $where = [];
    $params = [];
    if (isset(STATUS_LABELS[$f['status']])) {
        $where[] = 'm.status = ?';
        $params[] = $f['status'];
    }
    if ($f['to'] !== '') {
        $where[] = 'm.to_number LIKE ?';
        $params[] = '%' . preg_replace('/[^0-9+]/', '', $f['to']) . '%';
    }
    if ($f['client'] !== '') {
        $where[] = 'm.client_id = (SELECT id FROM clients WHERE username = ?)';
        $params[] = $f['client'];
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['from'])) {
        $where[] = 'm.created_at >= ?';
        $params[] = strtotime($f['from'] . ' 00:00:00');
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['until'])) {
        $where[] = 'm.created_at < ?';
        $params[] = strtotime($f['until'] . ' 00:00:00 +1 day');
    }
    $sqlWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $total = (int) val('SELECT COUNT(*) FROM messages m' . $sqlWhere, $params);
    $per = 50;
    $pages = max(1, (int) ceil($total / $per));
    $page = min(max(1, (int) ($_GET['page'] ?? 1)), $pages);
    $rows = q('SELECT m.*, c.username, d.name AS device, d.alias AS device_alias FROM messages m
               LEFT JOIN clients c ON c.id = m.client_id LEFT JOIN devices d ON d.id = m.device_id' . $sqlWhere
        . ' ORDER BY m.id DESC LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per), $params)->fetchAll();

    $opt = fn(string $v, string $label, string $cur) => '<option value="' . h($v) . '"' . ($v === $cur ? ' selected' : '')
        . '>' . h($label) . '</option>';
    $status = $opt('', 'All statuses', $f['status']);
    foreach (STATUS_LABELS as $k => $label) {
        $status .= $opt($k, $label, $f['status']);
    }
    $clients = $opt('', 'All clients', $f['client']);
    foreach (q('SELECT username, name FROM clients ORDER BY LOWER(name), id')->fetchAll() as $c) {
        $clients .= $opt($c['username'], $c['name'], $f['client']);
    }
    $query = array_filter($f, fn($v) => $v !== '');
    $here = "$self/history";

    $html = '<header><h1>LG-smsBridge</h1><a href="' . h($self) . '">← Dashboard</a></header>' . flash_html($flash)
        . '<section class="card"><div class="head"><h2>History</h2><a class="btn" href="'
        . h($here . '?' . http_build_query($query + ['page' => $page]))
        . '" title="Reload the table with the same filters">↻ Refresh</a></div>'
        . '<form method="get" action="' . h($here) . '" class="filters">'
        . '<label>Status<select name="status">' . $status . '</select></label>'
        . '<label>Number<input name="to" value="' . h($f['to']) . '" placeholder="+1…"></label>'
        . '<label>Client<select name="client">' . $clients . '</select></label>'
        . '<label>From<input type="date" name="from" value="' . h($f['from']) . '"></label>'
        . '<label>Until<input type="date" name="until" value="' . h($f['until']) . '"></label>'
        . '<div class="fbtn"><button>Filter</button><a href="' . h("$self/history") . '">Clear</a></div></form>'
        . '<p class="muted">' . $total . ' message' . ($total === 1 ? '' : 's')
        . ($total > $per ? " · page $page of $pages" : '')
        . (config()['keep_text'] ? '' : ' · message text is not stored') . ' · kept for '
        . (int) config()['retention_days'] . ' days</p>'
        . messages_table($self, $rows, true);

    if ($pages > 1) {
        $link = fn(int $p, string $label) => '<a href="' . h($here . '?' . http_build_query($query + ['page' => $p])) . '">' . $label . '</a>';
        $html .= '<nav class="pager">' . ($page > 1 ? $link($page - 1, '← Newer') : '<span></span>')
            . ($page < $pages ? $link($page + 1, 'Older →') : '<span></span>') . '</nav>';
    }
    return $html . '</section>';
}

function page(string $title, string $body): void
{
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en-US"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . h($title) . '</title><style>'
        . ':root{--fg:#1d2430;--mut:#667085;--bd:#e4e7ec;--bg:#f6f7f9;--ac:#2554c7;--ok:#127a3e;--err:#b42318}'
        . '*{box-sizing:border-box}body{margin:0;font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif;color:var(--fg);background:var(--bg)}'
        . 'main{max-width:1000px;margin:0 auto;padding:24px 16px}header{display:flex;justify-content:space-between;align-items:center}'
        . 'a{color:var(--ac);text-decoration:none}h1{font-size:20px;margin:0}h2{font-size:16px;margin:0 0 12px}'
        . 'h3{font-size:14px;margin:16px 0 8px}h2 small,h3 small{color:var(--mut);font-weight:400;font-size:12px;margin-left:6px}' . '.savestate{position:fixed;right:16px;bottom:16px;z-index:9;padding:8px 14px;border-radius:20px;font-size:13px;'
        . 'background:#fff;color:var(--mut);border:1px solid var(--bd);box-shadow:0 4px 14px rgba(16,24,40,.12)}'
        . '.savestate{transition:opacity .4s}.savestate.gone{opacity:0;pointer-events:none}.savestate.busy{color:var(--ac)}.savestate.ok{color:var(--ok);border-color:#b7e2c4}.savestate.err{color:var(--err);border-color:#f4c7c2}'
        . '.card .muted:last-of-type{margin-bottom:0}'
        . '.card{background:#fff;border:1px solid var(--bd);border-radius:10px;padding:16px;margin:16px 0}.narrow{max-width:360px;margin:15vh auto}'
        . 'table{width:100%;border-collapse:collapse;font-size:14px}th,td{text-align:left;padding:6px 8px;border-bottom:1px solid var(--bd);vertical-align:middle}'
        . 'th{white-space:nowrap;color:var(--mut);font-weight:500}.tw{overflow-x:auto;margin-bottom:12px}td.nowrap{white-space:nowrap}'
        . 'td.errtxt{font-size:12px;color:var(--mut);min-width:14ch;overflow-wrap:anywhere}td.lim{font-size:13px;color:var(--mut)}'
        . 'td.empty{color:var(--mut);text-align:center;padding:16px}small.sub{display:block;font-size:12px;color:var(--mut)}'
        . 'input,select{box-sizing:border-box;height:36px;font:inherit;padding:7px 10px;border:1px solid var(--bd);border-radius:6px;min-width:0;background:#fff;color:var(--fg)}'
        . 'input:disabled{background:var(--bg);color:var(--mut)}label{display:grid;gap:4px;margin-bottom:12px;font-size:14px;align-content:start}'
        . 'label small{color:var(--mut);font-size:12px}'
        . 'button,a.btn{display:inline-block;box-sizing:border-box;height:36px;font:inherit;font-size:14px;line-height:20px;padding:7px 14px;border:1px solid transparent;border-radius:6px;background:var(--ac);color:#fff;cursor:pointer;vertical-align:middle;white-space:nowrap}'
        . 'button.danger{background:var(--err)}button.go{background:var(--ok)}button.link{background:none;color:var(--ac);padding:0;border:0;height:auto}form.inline{display:inline}'
        . 'a.btn{background:#fff;color:var(--ac);border-color:var(--ac)}a.btn:hover{background:#e8eefc}'
        . '.actions{white-space:normal}.actions>*{display:inline-block;margin:2px 6px 2px 0}'
        . '.row{display:flex;gap:8px;flex-wrap:wrap}.row input{flex:1 1 10em}.row input.phone{flex:0 1 11em}.row input.grow{flex:1 1 14em}'
        . '.fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:4px 14px}'
        . '.ok,.err{padding:10px 14px;border-radius:8px}.ok{background:#e7f6ec;color:var(--ok)}.err{background:#fdecea;color:var(--err)}'
        . 'code.big{font-size:22px;letter-spacing:2px}'
        . '.stats{display:grid;grid-template-columns:repeat(6,1fr);gap:8px;margin-top:16px}.stats div{background:#fff;border:1px solid var(--bd);border-radius:10px;padding:10px;text-align:center}'
        . '.stats b{display:block;font-size:22px}.stats span{color:var(--mut);font-size:13px}'
        . '.dot{display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:6px}.dot.on{background:var(--ok)}.dot.off{background:#c4c9d2}'
        . '.st{padding:2px 8px;border-radius:10px;font-size:12px;background:#eef0f3;white-space:nowrap}.st.delivered,.st.sent{background:#e7f6ec;color:var(--ok)}'
        . '.st.failed,.st.expired,.st.undelivered{background:#fdecea;color:var(--err)}.st.leased{background:#e8eefc;color:var(--ac)}'
        . '.head{display:flex;justify-content:space-between;align-items:baseline}.head h2{margin-bottom:12px}'
        . '.filters{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:8px 12px;align-items:end;margin-bottom:8px}'
        . '.filters label{margin:0;font-size:13px;color:var(--mut)}.filters input,.filters select{width:100%;height:36px}'
        . '.fbtn{display:flex;gap:12px;align-items:center;height:36px}.muted{color:var(--mut);font-size:13px;margin:4px 0 8px}'
        . '.pager{display:flex;justify-content:space-between}'
        . 'dialog{border:1px solid var(--bd);border-radius:12px;padding:0;max-width:min(440px,90vw);'
        . 'box-shadow:0 12px 40px rgba(16,24,40,.25);color:var(--fg)}dialog::backdrop{background:rgba(16,24,40,.45)}'
        . 'dialog form{padding:20px 22px}dialog p{margin:0 0 18px}.dlg-actions{display:flex;justify-content:flex-end;gap:8px}'
        . '.choice{display:flex;gap:20px;flex-wrap:wrap;margin-bottom:6px}.checks{display:flex;gap:6px 18px;flex-wrap:wrap;'
        . 'padding:8px 0}label.opt-line{display:inline-flex;gap:6px;align-items:center;margin:0}label.opt-line input{height:auto}'
        . '.warn{color:var(--err)}small.sub.warn{color:var(--err)}.row.between{justify-content:space-between;align-items:center;margin-bottom:8px}'
        . '.inline-label{display:inline-flex;gap:8px;align-items:center;margin:0 8px 0 0}form.dist{display:inline-flex;align-items:center}'
        . '.actions.split{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px}.actions.split>*{margin:0}'
        . 'form.to-right{display:flex;justify-content:flex-end}th.edit,td.edit{width:1%;white-space:nowrap}'
        . '.hlinks{display:flex;gap:16px;align-items:center;flex-wrap:wrap}.narrow.wide{max-width:560px}'
        . '.secret{display:flex;gap:10px;align-items:center;flex-wrap:wrap;background:var(--bg);border:1px solid var(--bd);'
        . 'border-radius:8px;padding:12px 14px;margin:8px 0}.secret code{font-size:20px;letter-spacing:1px;word-break:break-all}'
        . 'button.plain{background:#fff;color:var(--fg);border-color:var(--bd)}button:disabled{opacity:.6;cursor:default}'
        // Buttons inside table rows are smaller, all of the same height.
        . 'td button,td a.btn{height:28px;padding:3px 10px;font-size:13px;line-height:20px}'
        . '.smsinfo{position:relative;display:inline-block;margin-top:8px;font-size:13px;color:var(--mut);cursor:help;'
        . 'border-bottom:1px dotted var(--mut)}.smsinfo .tip{display:none;position:absolute;left:0;top:100%;margin-top:6px;z-index:5;'
        . 'width:min(560px,85vw);background:#fff;color:var(--fg);border:1px solid var(--bd);border-radius:8px;padding:10px 12px;'
        . 'box-shadow:0 6px 20px rgba(16,24,40,.12);cursor:auto}.smsinfo:hover .tip,.smsinfo:focus .tip,.smsinfo:focus-within .tip{display:block}'
        . '.tipnote{color:var(--mut);margin:2px 0 8px}.seg{margin-top:6px}.seghead{font-size:12px;color:var(--mut)}'
        . '.seg pre{margin:2px 0 0;padding:6px 8px;background:var(--bg);border-radius:6px;white-space:pre-wrap;word-break:break-word;font-size:13px}'
        . '.code{border:1px solid var(--bd);border-radius:8px;margin:8px 0 14px;overflow:hidden}'
        . '.code-head{display:flex;justify-content:space-between;align-items:center;background:var(--bg);padding:4px 10px;font-size:12px;color:var(--mut)}'
        . 'pre{margin:0;padding:12px;overflow-x:auto;font-size:13px;line-height:1.45}pre.flow{background:var(--bg);border-radius:8px}'
        . 'button.copy{height:auto;padding:2px 10px;font-size:12px;line-height:16px;background:#fff;color:var(--ac);border-color:var(--bd)}button.copy.is-copied{color:var(--ok)}'
        . '.toc ol{margin:6px 0 0;padding-left:20px;columns:2}h4{font-size:13px;margin:12px 0 4px}section p,section li{max-width:75ch}'
        . '@media(max-width:700px){.toc ol{columns:1}.opt{display:none}.stats{grid-template-columns:repeat(3,1fr)}th,td{padding:6px 4px}.card{padding:14px 12px}}'
        . '</style></head><body><main>' . $body . '</main>'
        . '<dialog id="confirmdlg" aria-labelledby="confirmdlg-t"><form method="dialog"><h2 id="confirmdlg-t">LG-smsBridge</h2><p></p>'
        . '<div class="dlg-actions"><button value="cancel" class="plain">Cancel</button><button value="ok" class="dlg-ok">OK</button></div>'
        . '</form></dialog><script>'
        // Clipboard: navigator.clipboard only exists on HTTPS/localhost; fall back to execCommand.
        . 'function copied(el){var t=el.textContent;el.textContent="Copied";el.classList.add("is-copied");'
        . 'setTimeout(function(){el.textContent=t;el.classList.remove("is-copied")},1500)}'
        . 'function legacyCopy(text,el){var ta=document.createElement("textarea");ta.value=text;'
        . 'ta.style.cssText="position:fixed;top:0;left:0;opacity:0;";document.body.appendChild(ta);ta.focus();ta.select();'
        . 'try{document.execCommand("copy");copied(el)}catch(e){}document.body.removeChild(ta)}'
        . 'function copyText(text,el){if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(text)'
        . '.then(function(){copied(el)},function(){legacyCopy(text,el)})}else{legacyCopy(text,el)}}'
        . 'function copyCode(btn){copyText(btn.closest(".code").querySelector("code").textContent,btn)}'
        // Forms with data-confirm ask first, in the page's own dialog (the browser's confirm() shows the site address).
        // A form is sent once: its buttons are disabled after the first click.
        . 'function askFirst(f){var d=document.getElementById("confirmdlg"),ok=d.querySelector(".dlg-ok");'
        . 'd.querySelector("p").textContent=f.dataset.confirm;ok.textContent=f.dataset.confirmOk||"OK";'
        . 'ok.className="dlg-ok "+(f.dataset.confirmClass||"");d.returnValue="";'
        . 'd.onclose=function(){if(d.returnValue==="ok"){f.dataset.confirmed="1";f.requestSubmit?f.requestSubmit():f.submit()}};'
        . 'd.showModal();ok.focus()}'
        // Esc already closes the dialog without confirming; a click outside it (on the backdrop) cancels too.
        . 'document.getElementById("confirmdlg").addEventListener("click",function(e){var r=this.getBoundingClientRect();'
        . 'if(e.target===this&&(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom))this.close("cancel")});'
        // Autosave: choices save at once, typed fields shortly after typing stops; saves go one after another.
        . 'document.querySelectorAll("form[data-autosave]").forEach(function(f){var st=document.getElementById("savestate"),'
        . 'timer=null,fade=null,chain=Promise.resolve();'
        // "Saved" and the first hint fade out after a few seconds; errors stay until the next change.
        . 'function show(t,c,ms){clearTimeout(fade);st.textContent=t;st.className="savestate "+c;'
        . 'if(ms)fade=setTimeout(function(){st.classList.add("gone")},ms)}show(st.textContent,"",4000);'
        . 'function save(){clearTimeout(timer);chain=chain.then(function(){show("Saving…","busy");'
        . 'return fetch(f.action,{method:"POST",body:new FormData(f),headers:{"X-Requested-With":"fetch"},credentials:"same-origin"})'
        . '.then(function(r){return r.json()}).then(function(j){if(!j.ok){show(j.message||"Not saved","err");return}show("Saved","ok",2500);'
        . 'if(j.address&&j.address!==location.pathname){history.replaceState(null,"",j.address);f.querySelector("[name=back]").value=j.address}'
        . 'if(j.heading){var h2=f.querySelector("h2");if(h2)h2.textContent=j.heading;document.title=j.heading.replace(/^[^:]+: /,"")+" · LG-smsBridge"}})'
        . '.catch(function(){show("Not saved — reload the page and try again","err")})})}'
        . 'f.addEventListener("change",save);f.addEventListener("input",function(e){var t=e.target.type;'
        . 'if(t==="text"||t==="number"||t==="search"){clearTimeout(timer);timer=setTimeout(save,900)}});'
        . 'f.addEventListener("submit",function(e){e.preventDefault();save()})});'
        . 'document.addEventListener("submit",function(e){var f=e.target;'
        . 'if(f.dataset.confirm&&!f.dataset.confirmed){e.preventDefault();askFirst(f);return}if(e.defaultPrevented)return;'
        . 'setTimeout(function(){f.querySelectorAll("button").forEach(function(b){b.disabled=true})},0)});'
        . '</script></body></html>';
}
