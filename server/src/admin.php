<?php
// lmg-smsbridge — administration page: phones, clients, limits, queue, history and a test send.

declare(strict_types=1);

namespace SmsBridge;

const STATUS_LABELS = ['queued' => 'queued', 'leased' => 'on phone', 'uncertain' => 'uncertain', 'sent' => 'sent', 'delivered' => 'delivered',
    'undelivered' => 'not delivered', 'failed' => 'failed', 'expired' => 'expired'];

const LIMIT_LABELS = ['limit_hour' => ['1 hour', '/h'], 'limit_day' => ['1 day', '/day'],
    'limit_week' => ['7 days', '/7 days'], 'limit_month' => ['30 days', '/30 days']];

function h(mixed $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function fmt_time(mixed $t): string
{
    return $t === null ? '—' : date('M j, H:i', (int) $t);
}

function when(mixed $t): string
{
    if ($t === null) {
        return '—';
    }
    $ago = max(0, time() - (int) $t);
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
        'secure' => is_https(), 'path' => $base . '/admin']);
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

    // A client signed in on this page sees only its own page (indicators, sending, history).
    if (!empty($_SESSION['client'])) {
        $c = row('SELECT * FROM clients WHERE id = ? AND active = 1', [(int) $_SESSION['client']]);
        if ($c !== null && hash_equals((string) ($_SESSION['client_key'] ?? ''), client_key($c))) {
            portal($self, $c, $sub);
            return;
        }
        // Deleted, suspended or with a new password: signed out.
        $_SESSION = ['csrf' => $_SESSION['csrf']];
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
        $user = strtolower(trim((string) ($_POST['username'] ?? '')));
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && $locked === 0) {
            $pass = (string) ($_POST['password'] ?? '');
            // Username "admin": the administrator. Any other: that client, to its own page.
            if ($user === 'admin' && password_verify($pass, admin_hash())) {
                clear_failures('admin');
                sign_in($self);
                return;
            }
            $c = $user !== 'admin' ? row('SELECT * FROM clients WHERE username = ? AND active = 1', [$user]) : null;
            if ($c !== null && password_verify($pass, $c['password_hash'])) {
                clear_failures('admin');
                client_sign_in($self, $c);
                return;
            }
            record_failure('admin');
            sleep(1);
            $error = 'Wrong username or password.';
            $locked = lockout_remaining('admin');
        }
        if ($locked > 0) {
            http_response_code(429);
            header("Retry-After: $locked");
            $error = 'Too many failed attempts from this address. Try again in ' . (int) ceil($locked / 60) . ' min.';
        }
        page('Sign in · LMG-smsBridge', '<form method="post" class="card narrow"><h2 class="signin">' . brand_mark() . 'LMG-smsBridge</h2>'
            . ($error ? '<p class="err">' . h($error) . '</p>' : '')
            . '<label>Username<input name="username" autocomplete="username" autocapitalize="none" spellcheck="false" required'
            . ($user === '' ? ' autofocus' : '') . ' value="' . h($user) . '"></label>'
            . '<label>Password<input type="password" name="password" autocomplete="current-password" required'
            . ($user !== '' ? ' autofocus' : '') . '></label>'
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
                'address' => $result[2] ?? null, 'heading' => $result[3] ?? null, 'data' => $result[4] ?? null]);
            return;
        }
        // Post/redirect/get: the result is shown once, after the redirect.
        $back = (string) ($_POST['back'] ?? '');
        $result = admin_action($self, (string) ($_POST['action'] ?? ''));
        if ($result !== null) {
            // Kind '' = nothing to show, only where to go.
            if ($result[0] !== '') {
                $_SESSION['flash'] = [$result[0], $result[1]];
            }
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
        page('LMG-smsBridge', dashboard($self, $flash));
    } elseif ($parts[0] === 'password' && count($parts) === 1) {
        page('Admin password · LMG-smsBridge', password_page($self, $flash));
    } elseif ($parts[0] === 'live' && count($parts) === 1) {
        session_write_close();
        $client = ($_GET['client'] ?? '') !== '' ? row('SELECT * FROM clients WHERE username = ?', [(string) $_GET['client']]) : null;
        $device = ($_GET['phone'] ?? '') !== '' ? row('SELECT * FROM devices WHERE slug = ?', [(string) $_GET['phone']]) : null;
        if (!empty($_GET['conversation'])) {
            $cc = ($_GET['client'] ?? '') !== '' ? row('SELECT * FROM clients WHERE username = ?', [(string) $_GET['client']]) : null;
            json_response(200, ['chat' => conversation_chat((string) (normalize_number((string) ($_GET['number'] ?? '')) ?? ''), $cc)]);
            return;
        }
        if (!empty($_GET['inbox'])) {
            json_response(200, ['inbox' => inbound_list($self, "$self/inbox", true)[1]]);
            return;
        }
        json_response(200, $client ? ['stats' => stats_html($self, $client), 'messages' => client_latest($self, $client)] + client_sums($client)
            : ($device ? ['stats' => stats_html($self, null, $device), 'messages' => device_latest($self, $device)] + device_sums($device)
                : live_parts($self)));
    } elseif ($parts[0] === 'history' && count($parts) === 1) {
        page('History · LMG-smsBridge', history($self, $flash));
    } elseif ($parts[0] === 'inbox' && count($parts) === 1) {
        page('Inbox · LMG-smsBridge', inbox_page($self, $flash));
    } elseif ($parts[0] === 'conversation' && count($parts) === 1) {
        $cc = ($_GET['client'] ?? '') !== '' ? row('SELECT * FROM clients WHERE username = ?', [(string) $_GET['client']]) : null;
        page('Conversation · LMG-smsBridge', conversation_page($self, $flash, $cc, false));
    } elseif ($parts[0] === 'clients' && count($parts) === 2 && ($c = row('SELECT * FROM clients WHERE username = ?', [$key]))) {
        page($c['name'] . ' · LMG-smsBridge', client_page($self, $c, $flash));
    } elseif ($parts[0] === 'phones' && count($parts) === 2 && ($d = row('SELECT * FROM devices WHERE slug = ?', [$key]))) {
        page(device_label($d) . ' · LMG-smsBridge', device_page($self, $d, $flash));
    } else {
        http_response_code(404);
        page('Not found · LMG-smsBridge', '<header><h1>' . brand_mark() . 'LMG-smsBridge</h1><a href="' . h($self) . '">← Dashboard</a></header>'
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

/** Changes when the client's password is reset, which signs its open pages out. */
function client_key(array $c): string
{
    return hash('sha256', 'portal|' . $c['password_hash']);
}

function client_sign_in(string $self, array $c): void
{
    session_regenerate_id(true);
    $_SESSION['admin'] = false;
    $_SESSION['client'] = (int) $c['id'];
    $_SESSION['client_key'] = client_key($c);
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

/**
 * First visit after installation: the server generates the only admin password. First the visitor proves
 * access to the server's files with the installation code in var/setup.code, so a stranger who finds
 * /admin before the owner cannot take it.
 */
function setup(string $self): void
{
    $unlocked = !empty($_SESSION['setup_ok']);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
            header("Location: $self");
            return;
        }
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'setup_unlock' && !$unlocked && lockout_remaining('admin') === 0) {
            if (setup_code_matches((string) ($_POST['code'] ?? ''))) {
                clear_failures('admin');
                session_regenerate_id(true);
                $_SESSION['setup_ok'] = true;
            } else {
                record_failure('admin');
                sleep(1);
                $_SESSION['setup_error'] = 'Wrong installation code.';
            }
        } elseif (!$unlocked) {
            // Nothing else is possible before the code.
        } elseif ($action === 'setup_generate') {
            $_SESSION['pending_pw'] = [generate_admin_password(), time()];
        } elseif ($action === 'setup_cancel') {
            unset($_SESSION['pending_pw']);
        } elseif ($action === 'setup_confirm' && ($pw = pending_password()) !== null && admin_hash() === '') {
            store_admin_password($pw);
            forget_setup_code();
            unset($_SESSION['pending_pw'], $_SESSION['setup_ok']);
            sign_in($self);
            return;
        }
        header("Location: $self");
        return;
    }
    if (!$unlocked) {
        $error = (string) ($_SESSION['setup_error'] ?? '');
        unset($_SESSION['setup_error']);
        if (($locked = lockout_remaining('admin')) > 0) {
            http_response_code(429);
            header("Retry-After: $locked");
            $error = 'Too many failed attempts from this address. Try again in ' . (int) ceil($locked / 60) . ' min.';
        }
        $where = config()['setup_code_file'] !== ''
            ? 'the file set as <code>setup_code_file</code> in <code>config.php</code>'
            : 'the file <code>var/setup.code</code>, in the server\'s folder beside <code>config.php</code>';
        $body = '<section class="card narrow wide"><h2>Welcome to LMG-smsBridge</h2>'
            . '<p>This server has no admin password yet. To show that the server is yours, enter its installation code: '
            . 'the server wrote it to ' . $where . '. Open it with cPanel\'s File Manager or over FTP.</p>'
            . ($error !== '' ? '<p class="err">' . h($error) . '</p>' : '')
            . (setup_code() === ''
                ? '<p class="err">The server could not create that file. Create it yourself with a code of your choice '
                  . '(at least 12 letters and digits), then reload this page.</p>'
                : '<form method="post" action="' . h($self) . '">' . csrf_field()
                  . '<input type="hidden" name="action" value="setup_unlock">'
                  . '<label>Installation code<input name="code" autocomplete="off" autocapitalize="characters" spellcheck="false" '
                  . 'required autofocus placeholder="ABCD-EFGH-JKLM-NPQR"></label>'
                  . '<button class="go">Continue</button></form>')
            . '<p class="muted">The file is deleted once the admin password is set.</p></section>';
        page('Set up · LMG-smsBridge', $body);
        return;
    }
    $pw = pending_password();
    $body = '<section class="card narrow wide"><h2>Welcome to LMG-smsBridge</h2>' . ($pw === null
        ? '<p>This server has no admin password yet. The server generates it: there is one password and no username.</p>'
          . '<form method="post" action="' . h($self) . '">' . csrf_field()
          . '<input type="hidden" name="action" value="setup_generate"><button class="go">Generate the admin password</button></form>'
        : password_reveal($self, $pw, 'setup_confirm', 'setup_cancel', 'Your admin password:'))
        . '</section>';
    page('Set up · LMG-smsBridge', $body);
}

function password_page(string $self, ?array $flash): string
{
    $pw = pending_password();
    return '<header><h1>' . brand_mark() . 'LMG-smsBridge</h1><a href="' . h($self) . '">← Dashboard</a></header>' . flash_html($flash)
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
        if (isset($_POST['resend_uncertain'])) {
            $v['resend_uncertain'] = $_POST['resend_uncertain'] === '0' ? 0 : 1;
        }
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
            $code = new_pairing_code();
            return ['ok', 'Pairing code (valid for 15 minutes, single use): <code class="big">' . h($code) . '</code>',
                $self, null, ['code' => $code]];
        case 'device_toggle':
            q('UPDATE devices SET active = 1 - active WHERE id = ?', [$id]);
            // Back to the phone's page at its current address: the page may hold an old one (alias changed since).
            return ($d = row('SELECT * FROM devices WHERE id = ?', [$id])) ? ['', '', device_url($self, $d)] : null;
        case 'device_delete':
            foreach (q("SELECT * FROM messages WHERE pin_device_id = ? AND status IN ('queued', 'leased', 'uncertain')", [$id])->fetchAll() as $m) {
                set_status($m, 'failed', 'phone removed');
            }
            q("UPDATE messages SET status = 'queued', device_id = NULL, lease_until = NULL
               WHERE device_id = ? AND status IN ('leased', 'uncertain')", [$id]);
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
            $v['inbound'] = ($_POST['inbound'] ?? '1') === '1' ? 1 : 0;
            if ($v['backup_delay'] < 0 || $v['backup_delay'] > 86400 || $v['weight'] < 1 || $v['weight'] > 100) {
                return ['err', 'The backup delay must be 0–86400 seconds and the weight 1–100.'];
            }
            save_row('devices', $id, $v);
            // With "All clients" the boxes are off and not sent; the links stay, as clients limited to some phones use them.
            if ($v['clients_restricted']) {
                save_links('device_id', $id, $_POST['links'] ?? []);
            }
            // The address follows the name shown for the phone.
            $slug = update_device_slug(row('SELECT * FROM devices WHERE id = ?', [$id]));
            return ['ok', 'Phone saved.', $self . '/phones/' . rawurlencode($slug),
                'Phone: ' . device_label(row('SELECT * FROM devices WHERE id = ?', [$id]))];
        case 'client_add':
            $name = trim((string) ($_POST['name'] ?? ''));
            $user = strtolower(trim((string) ($_POST['username'] ?? '')));
            if ($user === '' || ($_POST['username_auto'] ?? '') === '1') {
                // Made from the name: lowercase, accents dropped, the rest "-"; a number is added when taken.
                if ($name === '') {
                    return ['err', 'Give the client a name (or a username).'];
                }
                $base = slugify($name, 'client');
                $base = strlen($base) < 3 ? "$base-client" : $base;
                $user = $base;
                for ($n = 2; $user === 'admin' || val('SELECT COUNT(*) FROM clients WHERE username = ?', [$user]); $n++) {
                    $user = substr($base, 0, 60) . "-$n";
                }
            }
            if (!preg_match('/^[a-z0-9._-]{3,64}$/', $user)) {
                return ['err', 'Invalid username (3–64 characters: letters, digits, . _ -).'];
            }
            if ($user === 'admin') {
                return ['err', 'The username “admin” is reserved for the administrator\'s sign-in.'];
            }
            if (val('SELECT COUNT(*) FROM clients WHERE username = ?', [$user])) {
                return ['err', 'That username already exists.'];
            }
            $pass = bin2hex(random_bytes(16));
            q('INSERT INTO clients (name, username, password_hash, ttl_seconds, text_days, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$name ?: $user, $user, password_hash($pass, PASSWORD_DEFAULT),
                    (int) config()['message_ttl_seconds'], (int) config()['text_days'], time()]);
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
            // Incoming messages: where they are delivered, and the automatic reply.
            foreach (['in_webhook_url' => 'Webhook URL', 'in_kannel_url' => 'Kannel-style URL'] as $f => $label) {
                $url = trim((string) ($_POST[$f] ?? ''));
                if ($url !== '') {
                    [$refused] = url_check(preg_replace('/%[A-Za-z%]/', 'x', $url));
                    if ($refused !== null) {
                        return ['err', h("$label: $refused.")];
                    }
                }
                $v[$f] = mb_substr($url, 0, 1000);
            }
            $v['in_pull'] = ($_POST['in_pull'] ?? '') === '1' ? 1 : 0;
            if (isset($_POST['text_days'])) {
                $v['text_days'] = posted_text_days($_POST['text_days']);
            }
            $v['auto_reply'] = mb_substr(trim((string) ($_POST['auto_reply'] ?? '')), 0, 500);
            save_row('clients', $id, $v);
            // With "Any phone" the boxes are off and not sent; the links stay, as phones limited to some clients use them.
            if ($v['phones_restricted']) {
                save_links('client_id', $id, $_POST['links'] ?? []);
            }
            return ['ok', 'Client saved.', null, 'Client: ' . $v['name']];
        case 'client_reset':
            $pass = bin2hex(random_bytes(16));
            q('UPDATE clients SET password_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $id]);
            return ['ok', 'New password: <code>' . h($pass) . '</code> — copy it now, it is not shown again.',
                ($c = row('SELECT * FROM clients WHERE id = ?', [$id])) ? client_url($self, $c) : null];
        case 'client_delete':
            $c = row('SELECT * FROM clients WHERE id = ?', [$id]);
            if ($c === null) {
                return ['err', 'Client not found.', $self];
            }
            foreach (q("SELECT * FROM messages WHERE client_id = ? AND status IN ('queued', 'leased', 'uncertain')", [$id])->fetchAll() as $m) {
                set_status($m, 'failed', 'client deleted');
            }
            q('DELETE FROM clients WHERE id = ?', [$id]);
            q('DELETE FROM client_devices WHERE client_id = ?', [$id]);
            q('DELETE FROM opt_outs WHERE client_id = ?', [$id]);
            return ['ok', 'Client “' . h($c['name']) . '” deleted. Its sent messages stay in the history.', $self];
        case 'distribution':
            set_setting('distribution', ($_POST['mode'] ?? '') === 'balanced' ? 'balanced' : 'first');
            return ['ok', 'Distribution between phones: ' . (distribution_mode() === 'balanced' ? 'balanced' : 'first come') . '.', $self];
        case 'client_toggle':
            q('UPDATE clients SET active = 1 - active WHERE id = ?', [$id]);
            return ($c = row('SELECT * FROM clients WHERE id = ?', [$id])) ? ['', '', client_url($self, $c)] : null;
        case 'test':
        case 'client_send':
        case 'phone_send':
            // From the admin page: the dashboard sends as admin through any phone, a client's page as that
            // client, a phone's page as admin through that phone only.
            // Back to the page it came from, at that client's or phone's current address.
            $clientId = 0;
            $pin = null;
            $here = null;
            // From a conversation: through the phone the person writes to (when it is active).
            if (in_array($action, ['client_send', 'test'], true) && ($_POST['pin'] ?? '') !== ''
                && val('SELECT id FROM devices WHERE id = ? AND active = 1', [(int) $_POST['pin']])) {
                $pin = (int) $_POST['pin'];
            }
            if ($action === 'client_send') {
                $c = row('SELECT * FROM clients WHERE id = ?', [$id]);
                if ($c === null) {
                    return ['err', 'Client not found.', $self];
                }
                $clientId = (int) $c['id'];
                $here = client_url($self, $c);
                $warn = !$c['active'] ? ' The client is suspended: it waits until the client is resumed.' : '';
            } elseif ($action === 'phone_send') {
                $d = row('SELECT * FROM devices WHERE id = ?', [$id]);
                if ($d === null) {
                    return ['err', 'Phone not found.', $self];
                }
                $here = device_url($self, $d);
                if (!$d['active']) {
                    return ['err', 'This phone is suspended: resume it first.', $here];
                }
                $pin = (int) $d['id'];
            }
            [$numbers, $error] = validate_send([(string) ($_POST['to'] ?? '')], (string) ($_POST['text'] ?? ''));
            if ($error !== null) {
                return ['err', h($error), $here];
            }
            if (opted_out($clientId, $numbers[0])) {
                return ['err', h(opt_out_error($numbers)), $here];
            }
            enqueue($clientId, $numbers[0], (string) $_POST['text'], 'admin', '', '', 0, 'admin', $pin);
            $back = (string) ($_POST['back'] ?? '');
            return ['ok', 'Message queued.' . ($warn ?? ''), str_starts_with($back, $self . '/conversation') ? $back : $here];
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
        case 'client_secret':
            $secret = bin2hex(random_bytes(24));
            q('UPDATE clients SET in_webhook_secret = ? WHERE id = ?', [$secret, $id]);
            return ['ok', 'Webhook secret: <code id="newsecret">' . h($secret) . '</code> <button type="button" class="copy" '
                . 'onclick="copyText(document.getElementById(\'newsecret\').textContent,this)">Copy</button> — give it to the application '
                . 'now, it is not shown again.', ($c = row('SELECT * FROM clients WHERE id = ?', [$id])) ? client_url($self, $c) : null];
        case 'optout_remove':
            q('DELETE FROM opt_outs WHERE client_id = ? AND number = ?', [$id, (string) ($_POST['number'] ?? '')]);
            return ['ok', 'Number removed from the opt-out list.', ($c = row('SELECT * FROM clients WHERE id = ?', [$id])) ? client_url($self, $c) : null];
        case 'inbound_assign':
            return assign_inbound($id, (int) ($_POST['client_id'] ?? 0)) ? ['ok', 'Message assigned.'] : ['err', 'Message or client not found.'];
        case 'inbound_retry':
            q("UPDATE inbound_messages SET delivery_status = 'pending', attempts = 0, next_attempt_at = ?, finished_at = NULL
               WHERE id = ? AND delivery_status IN ('failed', 'retrying')", [time(), $id]);
            run_inbound(5);
            return null;
        case 'inbound_delete':
            q("DELETE FROM inbound_messages WHERE id = ? AND (kind IN ('unassigned', 'sim') OR (kind = 'reply' AND client_id IS NULL))", [$id]);
            return null;
        case 'cancel':
            $m = row("SELECT * FROM messages WHERE id = ? AND status IN ('queued', 'leased', 'uncertain')", [$id]);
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
function link_fields(string $title, string $all, string $only, bool $restricted, array $items, array $linked, string $note,
                     string $empty = 'None yet.'): string
{
    // "All" on its own line; the boxes sit under "Only these" and only count (and can only be changed) when it is chosen.
    $html = '<h2>' . h($title) . '</h2><div class="choice links"><label class="opt-line"><input type="radio" name="restricted" value="0"'
        . ($restricted ? '' : ' checked') . '> ' . h($all) . '</label><label class="opt-line"><input type="radio" name="restricted" value="1"'
        . ($restricted ? ' checked' : '') . '> ' . h($only) . '</label><div class="checks">';
    if (!$items) {
        $html .= '<span class="muted">' . h($empty) . '</span>';
    }
    foreach ($items as $id => $label) {
        $html .= '<label class="opt-line"><input type="checkbox" name="links[]" value="' . (int) $id . '"'
            . (in_array((int) $id, $linked, true) ? ' checked' : '') . ($restricted ? '' : ' disabled') . '> ' . h($label) . '</label>';
    }
    return $html . '</div></div>' . ($note !== '' ? '<p class="muted">' . $note . '</p>' : '')
        . '<script>(function(){var box=document.currentScript.previousElementSibling.previousElementSibling;'
        . 'box.querySelectorAll("input[name=restricted]").forEach(function(r){r.addEventListener("change",function(){'
        . 'var on=box.querySelector("input[name=restricted][value=\"1\"]").checked;'
        . 'box.querySelectorAll(".checks input").forEach(function(c){c.disabled=!on})})})})();</script>';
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

/** The phone's mobile network as it last reported it: "Operator · LTE · signal 3/4" ("" = not reported). */
function network_label(array $d): string
{
    $parts = array_filter([(string) ($d['operator'] ?? ''), (string) ($d['net_type'] ?? ''),
        ($d['signal_level'] ?? null) !== null ? 'signal ' . (int) $d['signal_level'] . '/4' : '']);
    return implode(' · ', $parts);
}

/** Four signal bars, level 0–4, with the details as a tooltip. $wifi: the Wi-Fi fan instead of bars. */
function signal_icon(?int $level, string $title, bool $wifi = false): string
{
    $lv = max(0, min(4, (int) $level));
    if ($wifi) {
        // A filled fan of three wedges (outer to inner), like a phone's Wi-Fi symbol, beside the filled bars.
        $wedges = ['M0.44 3.54A11.4 11.4 0 0 1 16.56 3.54L14.58 5.52A8.6 8.6 0 0 0 2.42 5.52Z',
            'M3.27 6.37A7.4 7.4 0 0 1 13.73 6.37L11.75 8.35A4.6 4.6 0 0 0 5.25 8.35Z',
            'M8.5 11.6L6.1 9.2A3.4 3.4 0 0 1 10.9 9.2Z'];
        $svg = '';
        foreach ($wedges as $i => $d) {
            $svg .= '<path d="' . $d . '" class="' . ($i === 2 || $lv >= 3 - $i ? 'on' : '') . '"/>';
        }
        return '<span class="sig wifi" title="' . h($title) . '" role="img" aria-label="' . h($title) . '"><svg viewBox="0 0 17 12" width="17" height="12">'
            . $svg . '</svg></span>';
    }
    $svg = '';
    foreach ([[0, 8, 4], [4.5, 5.5, 6.5], [9, 3, 9], [13.5, 0, 12]] as $i => [$x, $y, $hgt]) {
        $svg .= '<rect x="' . $x . '" y="' . $y . '" width="3" height="' . $hgt . '" rx="1" class="' . ($i < $lv ? 'on' : '') . '"/>';
    }
    return '<span class="sig" title="' . h($title) . '" role="img" aria-label="' . h($title) . '"><svg viewBox="0 0 17 12" width="17" height="12">'
        . $svg . '</svg></span>';
}

/**
 * The phone's network line for the phones table: signal bars, operator and type, and for the ESP32 board its
 * Wi-Fi; the dBm values as tooltips ("" = nothing reported).
 */
function network_html(array $d): string
{
    $parts = array_filter([(string) ($d['operator'] ?? ''), (string) ($d['net_type'] ?? '')]);
    $html = '';
    if (($d['signal_level'] ?? null) !== null) {
        $dbm = ($d['rssi_dbm'] ?? null) !== null ? ', ' . (int) $d['rssi_dbm'] . ' dBm' : '';
        $html .= signal_icon((int) $d['signal_level'], 'Mobile signal ' . (int) $d['signal_level'] . '/4' . $dbm) . ' ';
    }
    $html .= h(implode(' · ', $parts));
    if (($d['wifi_dbm'] ?? null) !== null) {
        $w = (int) $d['wifi_dbm'];
        $lv = $w >= -55 ? 3 : ($w >= -67 ? 2 : ($w >= -80 ? 1 : 0));
        $html .= ' &nbsp;' . signal_icon($lv, "Wi-Fi signal {$w} dBm", true) . ' Wi-Fi'
            . (($d['wifi_ip'] ?? '') !== '' ? ' · ' . h($d['wifi_ip']) : '');
    }
    return trim($html);
}

/** "Dec 7, 20:38" on two lines (date, time); "2 s ago" as it is. Plain text: see date_cell() for HTML. */
function when_2lines(mixed $t): string
{
    $s = when($t);
    return h(preg_replace('/^([A-Z][a-z]{2} \d{1,2}), /', "$1\n", $s));
}

/** A date for a table cell: "Dec 7, 20:38" ($relative: "2 s ago" for the last hour). */
function date_cell(mixed $t, bool $relative = true): string
{
    return h($relative ? when($t) : fmt_time($t));
}

/** The line under a table row that spans all its columns ("Text: …", "Error: …"); "" when empty. */
function span_row(int $cols, array $lines): string
{
    $lines = array_filter($lines);
    return $lines ? '<tr class="spanrow"><td colspan="' . $cols . '">' . implode('', array_map(
        fn($l) => '<div><span class="spanlabel">' . h($l[0]) . ':</span> ' . $l[1] . '</div>', $lines)) . '</td></tr>' : '';
}

/** The app column: "android" and "1.1.2", "esp32" and "0.3.0" (the board sends "esp32-0.3.0"), on two lines. */
function app_label(string $v): string
{
    if ($v === '') {
        return '—';
    }
    return preg_match('/^esp32-(.+)$/', $v, $m) ? "esp32\n" . $m[1] : "android\n" . $v;
}

/** A red status chip on its own line under a name (e.g. "suspended"), like the "failed" status. */
function chip(string $text, string $title = '', string $kind = 'failed'): string
{
    return '<span class="chipline"><span class="st ' . $kind . '"' . ($title !== '' ? ' title="' . h($title) . '"' : '') . '>' . h($text) . '</span></span>';
}

/** A form with no visible fields, sent by a button elsewhere on the page (form="id"); optionally asks first. */
function hidden_form(string $self, string $id, string $action, int $rowId, string $confirm = '', string $ok = '',
                     string $okClass = '', string $check = ''): string
{
    return '<form method="post" action="' . h($self) . '" id="' . h($id) . '" hidden'
        . ($confirm !== '' ? ' data-confirm="' . h($confirm) . '" data-confirm-ok="' . h($ok) . '"'
            . ($okClass !== '' ? ' data-confirm-class="' . h($okClass) . '"' : '')
            . ($check !== '' ? ' data-confirm-check="' . h($check) . '"' : '') : '') . '>' . csrf_field()
        . '<input type="hidden" name="action" value="' . h($action) . '"><input type="hidden" name="id" value="' . $rowId . '">'
        . '<input type="hidden" name="back" value="' . h($_SERVER['REQUEST_URI'] ?? $self) . '"></form>';
}

function flash_html(?array $flash): string
{
    return $flash ? '<p class="' . ($flash[0] === 'ok' ? 'ok' : 'err') . '">' . $flash[1] . '</p>' : '';
}

/** Short description of a client's or phone's limits. */
function limits_summary(array $r, bool $withTtl, string $sep = ' · '): string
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
    return $parts ? implode($sep, $parts) : 'no limits';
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
        $resend = (int) ($r['resend_uncertain'] ?? 1);
        $html .= '<label>Phone silent after taking a message<select name="resend_uncertain">'
            . '<option value="1"' . ($resend ? ' selected' : '') . '>send it again</option>'
            . '<option value="0"' . ($resend ? '' : ' selected') . '>do not send it again</option></select>'
            . '<small>after ' . duration((int) config()['uncertain_seconds']) . ' without its report: sending again may '
            . 'deliver it twice; not sending may lose it</small></label>';
    }
    return $html . '</div><p class="muted">Limits count SMS parts: a message split in 3 parts counts as 3. '
        . 'When a limit is reached, messages stay queued until it allows them again.</p>';
}

function dashboard(string $self, ?array $flash): string
{
    $html = '<header><h1>' . brand_mark() . 'LMG-smsBridge</h1><span class="hlinks"><a href="' . h(substr($self, 0, -strlen('/admin')) . '/docs')
        . '" target="_blank" rel="noopener">Integration guide</a><a href="' . h("$self/inbox") . '">Inbox</a>'
        . '<a href="' . h("$self/password") . '">Admin password</a>'
        . form($self, 'logout', 'Sign out', [], 'link') . '</span></header>'
        . flash_html($flash);
    $live = live_parts($self);

    $html .= '<div data-live="alerts">' . $live['alerts'] . '</div>'
        . '<section class="stats" data-live="stats">' . $live['stats'] . '</section>';

    // Phones
    $mode = distribution_mode();
    $html .= '<section class="card"><details class="fold" data-fold="phones" open><summary><h2>Phones '
        . '<small data-live="phones_sum">' . $live['phones_sum'] . '</small></h2></summary>'
        . '<div class="tw" data-live="phones">' . $live['phones'] . '</div>'
        . '<div class="row pairrow"><button type="button" id="pairbtn">Pair a phone</button><span id="paircode" class="paircode" aria-live="polite"></span></div>'
        . '<div class="distline"><label class="inline-label">Distribution <select id="distsel" name="mode">'
        . '<option value="first"' . ($mode === 'first' ? ' selected' : '') . '>First come</option>'
        . '<option value="balanced"' . ($mode === 'balanced' ? ' selected' : '') . '>Balanced</option></select></label>'
        . '<span id="diststate" class="inlinestate" role="status"></span></div>'
        . '<p class="muted">First come: the phone that asks first sends. Balanced: the next message goes to the online phone '
        . 'that has sent the fewest SMS in 24 hours for its weight. Backup phones and each phone\'s clients and limits apply in both.</p>'
        . '</details></section>';

    // Clients
    $html .= '<section class="card"><details class="fold" data-fold="clients" open><summary><h2>Clients '
        . '<small data-live="clients_sum">' . $live['clients_sum'] . '</small></h2></summary>'
        . '<div class="tw" data-live="clients">' . $live['clients'] . '</div><form method="post" class="row" id="clientadd">' . csrf_field()
        . '<input type="hidden" name="action" value="client_add"><input type="hidden" name="username_auto" id="cauto" value="1">'
        . '<input name="name" id="cname" placeholder="Name (e.g. My app)" required>'
        . '<input name="username" id="cuser" placeholder="username (from the name)" pattern="[a-z0-9._\-]{3,64}" '
        . 'title="3–64 characters: lowercase letters, digits, . _ -">'
        . '<button>Create client</button></form></details></section>';

    // Test
    $html .= send_card($self, 'Send a test', 'test', 'test', [], 'smsbridge.test',
        'Sent as <b>admin</b> (no client), through any phone that is free.');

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

    return $html . latest_card("$self/history", $live['messages']) . inbox_card($self) . live_js("$self/live") . fold_js() . dashboard_js();
}

/** "Latest messages" card: live or static (the choice is kept in this browser), with a link to the history. */
function latest_card(string $historyUrl, string $table): string
{
    return '<section class="card"><div class="head"><h2>Latest messages</h2><span class="hlinks">'
        . '<small class="livestate" id="livestate" role="status"></small>'
        . '<button type="button" class="livetoggle" id="livetoggle" title="Live: the list updates by itself. Static: it stays as it is.">● Live</button>'
        . '<a href="' . h($historyUrl) . '">View history →</a></span></div><div data-live="messages">' . $table . '</div></section>';
}

/** Dashboard: username from the client's name, pairing code beside its button, distribution saved on change. */
function dashboard_js(): string
{
    return '<script>(function(){var csrf=document.querySelector("input[name=csrf]").value;'
        . 'function post(data){var fd=new FormData();fd.append("csrf",csrf);Object.keys(data).forEach(function(k){fd.append(k,data[k])});'
        . 'return fetch(location.pathname,{method:"POST",body:fd,headers:{"X-Requested-With":"fetch"},credentials:"same-origin"})'
        . '.then(function(r){return r.json()})}'
        // Username: lowercase, accents dropped, anything else → "-" (the server does the same and keeps it unique).
        . 'var name=document.getElementById("cname"),user=document.getElementById("cuser"),auto=document.getElementById("cauto");'
        . 'function slug(s){return s.normalize("NFD").replace(/[̀-ͯ]/g,"").toLowerCase().replace(/[^a-z0-9._-]+/g,"-")'
        . '.replace(/-{2,}/g,"-").replace(/^[-.]+|[-.]+$/g,"").slice(0,64)}'
        . 'name.addEventListener("input",function(){if(auto.value==="1")user.value=slug(name.value)});'
        . 'user.addEventListener("input",function(){auto.value=user.value===""||user.value===slug(name.value)?"1":""});'
        // Pair a phone: the code appears beside the button.
        . 'var pb=document.getElementById("pairbtn"),pc=document.getElementById("paircode");'
        . 'pb.addEventListener("click",function(){pb.disabled=true;post({action:"pair"}).then(function(j){pc.textContent="";'
        . 'if(!j.ok||!j.data){pc.textContent=j.message||"No code";return}var c=document.createElement("code");c.className="big";'
        . 'c.textContent=j.data.code;var t=document.createElement("span");t.className="muted";t.textContent="valid for 15 minutes, single use — type it in the app";'
        . 'var b=document.createElement("button");b.type="button";b.className="copy";b.textContent="Copy";'
        . 'b.addEventListener("click",function(){copyText(j.data.code,b)});pc.append(c,b,t);pb.textContent="New code"})'
        . '.catch(function(){pc.textContent="Could not create a code — reload the page"}).finally(function(){pb.disabled=false})});'
        // Distribution: saved when changed.
        . 'var ds=document.getElementById("distsel"),st=document.getElementById("diststate");'
        . 'ds.addEventListener("change",function(){st.textContent="Saving…";st.className="inlinestate busy";'
        . 'post({action:"distribution",mode:ds.value}).then(function(j){st.textContent=j.ok?"Saved":(j.message||"Not saved");'
        . 'st.className="inlinestate "+(j.ok?"ok":"err");setTimeout(function(){if(st.textContent==="Saved")st.textContent=""},2500)})'
        . '.catch(function(){st.textContent="Not saved — reload the page";st.className="inlinestate err"})})})();</script>';
}

/**
 * A card to send an SMS from the admin page: number with country and flag, text with the SMS counter.
 * The last number and text are kept in this browser (under $key).
 */
function send_card(string $self, string $title, string $p, string $action, array $hidden, string $key, string $note,
                   string $text = 'LMG-smsBridge test'): string
{
    $dcc = preg_replace('/\D/', '', (string) config()['default_country_code']);
    $fields = '';
    foreach ($hidden as $k => $v) {
        $fields .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    }
    return '<section class="card"><h2>' . h($title) . '</h2><form method="post" action="' . h($self) . '" class="row" id="' . $p . 'form">'
        . csrf_field() . '<input type="hidden" name="action" value="' . h($action) . '">' . $fields
        . '<input type="hidden" name="back" value="' . h($_SERVER['REQUEST_URI'] ?? $self) . '">'
        . '<span class="phonebox"><span class="flag" id="' . $p . 'flag" aria-hidden="true">🌐</span>'
        . '<input class="phone" id="' . $p . 'to" name="to" type="tel" autocomplete="off" placeholder="+' . h($dcc ?: '351') . '…" required '
        . 'aria-describedby="' . $p . 'country"></span>'
        . '<input class="grow" id="' . $p . 'text" name="text" placeholder="Text" value="' . h($text) . '" required '
        . 'maxlength="' . (int) config()['max_text_length'] . '"><button class="go">Queue</button></form>'
        . '<div class="testinfo"><span id="' . $p . 'country" class="tocountry" aria-live="polite"></span>'
        . '<div class="smsinfo" tabindex="0" aria-describedby="' . $p . 'tip"><span id="' . $p . 'count"></span>'
        . '<div class="tip" id="' . $p . 'tip" role="tooltip"></div></div></div>'
        . ($note !== '' ? '<p class="muted">' . $note . '</p>' : '') . '</section>'
        . sms_counter_js($p) . phone_field_js($p, $key);
}

/**
 * The counters by status, of all messages, of one client's or of one phone's. Each one opens the
 * history with that status (and client or phone).
 */
function stats_html(string $self, ?array $client = null, ?array $device = null, bool $portal = false): string
{
    $counts = [];
    [$where, $params, $filter] = $client ? [' WHERE client_id = ?', [$client['id']], ['client' => $client['username']]]
        : ($device ? [' WHERE (device_id = ? OR pin_device_id = ?)', [$device['id'], $device['id']], ['phone' => $device['slug']]] : ['', [], []]);
    foreach (q('SELECT status, COUNT(*) AS n FROM messages' . $where . ' GROUP BY status', $params)->fetchAll() as $r) {
        $counts[$r['status']] = (int) $r['n'];
    }
    // Uncertain ones are still with a phone, as far as anyone knows.
    $counts['leased'] = ($counts['leased'] ?? 0) + ($counts['uncertain'] ?? 0);
    $html = '';
    foreach (['queued' => 'Queued', 'leased' => 'On phone', 'sent' => 'Sent', 'delivered' => 'Delivered',
                 'failed' => 'Failed', 'expired' => 'Expired'] as $k => $label) {
        $url = $portal ? "$self?" . http_build_query(['status' => $k]) . '#history'
            : "$self/history?" . http_build_query(['status' => $k] + $filter);
        $html .= '<a href="' . h($url) . '"><b>' . ($counts[$k] ?? 0) . '</b><span>' . $label . '</span></a>';
    }
    return $html;
}

/**
 * The parts of the dashboard that change by themselves (counters, clients, phones, latest messages),
 * as HTML. The dashboard shows them, and /admin/live sends them again every few seconds.
 */
function live_parts(string $self): array
{
    $stats = stats_html($self);

    $clients = '<table><tr><th class="edit"></th><th>Name</th><th>Username</th>'
        . '<th>Limits</th><th class="opt">Phones</th><th>Queued</th></tr>';
    $stranded = stranded_clients();
    $nClients = 0;
    foreach (q('SELECT * FROM clients ORDER BY LOWER(name), id')->fetchAll() as $c) {
        $nClients++;
        $phones = $c['phones_restricted'] ? count(linked_ids('client_id', (int) $c['id'])) . ' only' : 'any';
        $queued = val("SELECT COUNT(*) FROM messages WHERE client_id = ? AND status = 'queued'", [$c['id']]);
        // Suspended, or no phone can send its messages: faded, with a red chip saying why.
        $noPhone = $c['active'] && isset($stranded[(int) $c['id']]);
        $clients .= '<tr' . (!$c['active'] || $noPhone ? ' class="inactive"' : '') . '><td class="edit"><a class="btn" href="' . h(client_url($self, $c)) . '">Edit</a></td><td>'
            . h($c['name']) . (!$c['active'] ? chip('suspended') : '')
            . ($noPhone ? chip('no phone', 'No active phone can send this client\'s messages') : '')
            . '</td><td><code>' . h($c['username']) . '</code></td><td class="lim">' . limits_summary($c, true)
            . '</td><td class="opt lim">' . $phones . '</td><td>' . (int) $queued . '</td></tr>';
    }
    $clients .= '</table>';

    $phones = '<table><tr><th class="edit"></th><th>Name</th><th>Last contact</th>'
        . '<th class="opt">Status</th><th class="opt">App</th><th>Limits</th><th class="opt">Serves</th><th>24 h</th></tr>';
    $poll = config()['poll_seconds'];
    $nPhones = $nOnline = 0;
    foreach (q("SELECT * FROM devices ORDER BY LOWER(CASE WHEN alias <> '' THEN alias ELSE name END), id")->fetchAll() as $d) {
        $seen = $d['last_seen_at'];
        $online = $seen !== null && time() - (int) $seen < max(60, $poll * 6);
        $nPhones++;
        $nOnline += $online && $d['active'] ? 1 : 0;
        $phones .= '<tr' . (!$d['active'] ? ' class="inactive"' : '') . '><td class="edit"><a class="btn" href="' . h(device_url($self, $d)) . '">Edit</a></td><td>'
            . h(device_label($d)) . ($d['alias'] !== '' ? '<small class="sub">' . h($d['name']) . '</small>' : '')
            . (!$d['active'] ? chip('suspended') : '')
            . ($d['active'] && (int) $d['paused'] ? chip('paused', 'Paused on the phone or board: it takes no messages until resumed there', 'paused') : '')
            . '</td><td class="seen"><span class="dot ' . ($online ? 'on' : 'off') . '"></span>' . nl2br(when_2lines($seen), false)
            . '</td><td class="opt">' . h($d['info']) . (network_html($d) !== '' ? '<small class="sub net">' . network_html($d) . '</small>' : '')
            . '</td><td class="opt">' . nl2br(h(app_label((string) $d['app_version'])), false) . '</td><td class="lim">'
            . limits_summary($d, false, '<br>') . '</td><td class="opt lim">'
            . ($d['clients_restricted'] ? count(linked_ids('device_id', (int) $d['id'])) . ' clients only' : 'all clients')
            . ((int) $d['priority'] === 2 ? ' · backup after ' . duration((int) $d['backup_delay']) : '')
            . ((int) $d['weight'] !== 1 ? ' · weight ' . (int) $d['weight'] : '')
            . '</td><td>' . usage('device_id', (int) $d['id'])['limit_day'] . '</td></tr>';
    }
    $phones .= '</table>';

    $rows = q('SELECT m.*, c.username, d.name AS device, d.alias AS device_alias FROM messages m
               LEFT JOIN clients c ON c.id = m.client_id LEFT JOIN devices d ON d.id = m.device_id
               ORDER BY m.id DESC LIMIT 20')->fetchAll();

    $problems = array_filter(health_checks());
    return [
        'alerts' => $problems ? '<section class="card alerts" role="alert"><h2>Needs attention</h2><ul><li>'
            . implode('</li><li>', array_map('SmsBridge\h', $problems)) . '</li></ul></section>' : '',
        'stats' => $stats,
        'clients_sum' => $nClients . ($nClients === 1 ? ' client' : ' clients'),
        'clients' => $clients,
        'phones_sum' => $nPhones . ($nPhones === 1 ? ' phone' : ' phones') . ($nPhones ? ' · ' . $nOnline . ' online' : ''),
        'phones' => $phones,
        'messages' => messages_table($self, $rows, false),
        'inbox_sum' => inbound_counts(),
        'inbox_latest' => inbound_table($self, q('SELECT i.*, c.username, d.name AS device, d.alias AS device_alias FROM inbound_messages i
            LEFT JOIN clients c ON c.id = i.client_id LEFT JOIN devices d ON d.id = i.device_id ORDER BY i.id DESC LIMIT 5')->fetchAll(), 'admin'),
    ];
}

/**
 * Keeps the dashboard current: every 3 seconds, while the tab is visible, it asks /admin/live
 * for the changing parts and replaces those that changed. A part the user is working in
 * (focus inside it) waits for the next round. Polling, not a held connection, because on shared
 * hosting each open connection would hold a PHP process.
 */
function live_js(string $url): string
{
    return '<script>(function(){var url=' . json_encode($url) . ',state=document.getElementById("livestate")||{},'
        . 'toggle=document.getElementById("livetoggle"),key="smsbridge.static",timer=null,busy=false,fails=0;'
        // Live / Static: in Static the latest messages stay as they are (the counters stay live).
        . 'function mode(stat){document.querySelectorAll("[data-live=messages]").forEach(function(el){el.dataset.static=stat?"1":""});'
        . 'if(toggle){toggle.textContent=stat?"❚❚ Static":"● Live";toggle.classList.toggle("static",stat);toggle.setAttribute("aria-pressed",stat?"false":"true")}}'
        . 'var stat=false;try{stat=localStorage.getItem(key)==="1"}catch(e){}mode(stat);'
        . 'if(toggle)toggle.addEventListener("click",function(){stat=!stat;try{localStorage.setItem(key,stat?"1":"0")}catch(e){}mode(stat);if(!stat)tick()});'
        . 'function tick(){clearTimeout(timer);if(document.hidden||busy)return;busy=true;'
        . 'fetch(url,{credentials:"same-origin",headers:{"X-Requested-With":"fetch"},cache:"no-store"})'
        . '.then(function(r){if(!r.ok||(r.headers.get("Content-Type")||"").indexOf("json")<0)throw r.status===200?"signed out":r.status;return r.json()})'
        . '.then(function(j){Object.keys(j).forEach(function(k){document.querySelectorAll("[data-live=\""+k+"\"]").forEach(function(el){'
        . 'if(el.dataset.static!=="1"&&el.innerHTML!==j[k]&&!el.contains(document.activeElement))el.innerHTML=j[k]})});'
        . 'fails=0;state.textContent="";state.className="livestate";timer=setTimeout(tick,3000)})'
        . '.catch(function(e){fails++;if(e==="signed out"){state.textContent="signed out — reload the page";state.className="livestate off";return}'
        . 'state.textContent="offline — retrying";state.className="livestate off";timer=setTimeout(tick,Math.min(60000,3000*Math.pow(2,fails)))})'
        . '.finally(function(){busy=false})}'
        . 'document.addEventListener("visibilitychange",function(){if(!document.hidden)tick()});timer=setTimeout(tick,3000)})();</script>';
}

/** Clients and Phones fold open or shut; the choice is kept in this browser. */
function fold_js(): string
{
    return '<script>(function(){var key="smsbridge.folded",shut={};try{shut=JSON.parse(localStorage.getItem(key)||"{}")}catch(e){}'
        . 'document.querySelectorAll("details[data-fold]").forEach(function(d){if(shut[d.dataset.fold])d.open=false;'
        . 'd.addEventListener("toggle",function(){if(d.open)delete shut[d.dataset.fold];else shut[d.dataset.fold]=1;'
        . 'try{localStorage.setItem(key,JSON.stringify(shut))}catch(e){}})})})();</script>';
}

/**
 * The test number: shows the destination country with its flag as it is typed, warns when the
 * length does not fit (the same table the server checks, NATIONAL_LENGTHS), and remembers the
 * last number and text sent from this browser.
 */
function phone_field_js(string $p, string $key): string
{
    // Country calling codes (ITU E.164) → ISO 3166 region; longer prefixes are tried first.
    $codes = '1:US,7:RU,76:KZ,77:KZ,20:EG,27:ZA,30:GR,31:NL,32:BE,33:FR,34:ES,36:HU,39:IT,40:RO,41:CH,43:AT,44:GB,45:DK,'
        . '46:SE,47:NO,48:PL,49:DE,51:PE,52:MX,53:CU,54:AR,55:BR,56:CL,57:CO,58:VE,60:MY,61:AU,62:ID,63:PH,64:NZ,65:SG,66:TH,'
        . '81:JP,82:KR,84:VN,86:CN,90:TR,91:IN,92:PK,93:AF,94:LK,95:MM,98:IR,211:SS,212:MA,213:DZ,216:TN,218:LY,220:GM,'
        . '221:SN,222:MR,223:ML,224:GN,225:CI,226:BF,227:NE,228:TG,229:BJ,230:MU,231:LR,232:SL,233:GH,234:NG,235:TD,236:CF,'
        . '237:CM,238:CV,239:ST,240:GQ,241:GA,242:CG,243:CD,244:AO,245:GW,246:IO,248:SC,249:SD,250:RW,251:ET,252:SO,253:DJ,'
        . '254:KE,255:TZ,256:UG,257:BI,258:MZ,260:ZM,261:MG,262:RE,263:ZW,264:NA,265:MW,266:LS,267:BW,268:SZ,269:KM,290:SH,'
        . '291:ER,297:AW,298:FO,299:GL,350:GI,351:PT,352:LU,353:IE,354:IS,355:AL,356:MT,357:CY,358:FI,359:BG,370:LT,371:LV,'
        . '372:EE,373:MD,374:AM,375:BY,376:AD,377:MC,378:SM,379:VA,380:UA,381:RS,382:ME,383:XK,385:HR,386:SI,387:BA,389:MK,'
        . '420:CZ,421:SK,423:LI,500:FK,501:BZ,502:GT,503:SV,504:HN,505:NI,506:CR,507:PA,508:PM,509:HT,590:GP,591:BO,592:GY,'
        . '593:EC,594:GF,595:PY,596:MQ,597:SR,598:UY,599:CW,670:TL,672:NF,673:BN,674:NR,675:PG,676:TO,677:SB,678:VU,679:FJ,'
        . '680:PW,681:WF,682:CK,683:NU,685:WS,686:KI,687:NC,688:TV,689:PF,690:TK,691:FM,692:MH,850:KP,852:HK,853:MO,855:KH,'
        . '856:LA,880:BD,886:TW,960:MV,961:LB,962:JO,963:SY,964:IQ,965:KW,966:SA,967:YE,968:OM,970:PS,971:AE,972:IL,973:BH,'
        . '974:QA,975:BT,976:MN,977:NP,992:TJ,993:TM,994:AZ,995:GE,996:KG,998:UZ';
    $lengths = [];
    foreach (NATIONAL_LENGTHS as $cc => [$min, $max, $country]) {
        $lengths[$cc] = [$min, $max, $country];
    }
    $flags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP;
    return '<script>(function(){var CODES={},LEN=' . json_encode($lengths, $flags) . ',DCC='
        . json_encode(preg_replace('/\D/', '', (string) config()['default_country_code'])) . ';'
        . json_encode($codes) . '.split(",").forEach(function(p){p=p.split(":");CODES[p[0]]=p[1]});'
        . 'var P=' . json_encode($p) . ',input=document.getElementById(P+"to"),text=document.getElementById(P+"text"),flag=document.getElementById(P+"flag"),'
        . 'info=document.getElementById(P+"country"),form=document.getElementById(P+"form"),key=' . json_encode($key) . ','
        . 'names=window.Intl&&Intl.DisplayNames?new Intl.DisplayNames(["en"],{type:"region"}):null;'
        // Flag emoji from the two letters of the region (regional indicator symbols).
        . 'function emoji(iso){return iso==="XK"?"🇽🇰":String.fromCodePoint.apply(null,iso.split("").map(function(c){return 127397+c.charCodeAt(0)}))}'
        . 'function country(iso){try{return names?names.of(iso):iso}catch(e){return iso}}'
        // The same normalization as the server (check_number).
        . 'function normal(v){var n=v.replace(/[\\s().\\/-]/g,"");if(n.indexOf("00")===0)return"+"+n.slice(2);if(n[0]==="+")return n;'
        . 'n=n.replace(/^0+/,"");return"+"+(DCC&&n.indexOf(DCC)!==0?DCC:"")+n}'
        . 'function show(f,msg,err){flag.textContent=f;info.textContent=msg;info.className="tocountry"+(err?" warn":"")}'
        . 'function update(){var v=input.value.trim(),raw=v.replace(/[\\s().\\/-]/g,""),n=normal(v),d=n.slice(1),cc=null;'
        . 'input.setCustomValidity("");if(!v||!/^\\d+$/.test(d)){show("🌐","");return}'
        . 'for(var l=3;l>=1;l--){if(CODES[d.slice(0,l)]){cc=d.slice(0,l);break}}'
        . 'if(!cc){if(d.length>=3){show("🌐","Unknown country code +"+d.slice(0,3)+"…",true);input.setCustomValidity("Unknown country code.")}else show("🌐","");return}'
        . 'var iso=CODES[cc],dial=cc.length===2&&cc[0]==="7"?"7":cc,name=dial==="1"?"USA/Canada":country(iso),'
        . 'lc=LEN[dial],digits=d.length-dial.length,msg=name+" · +"+dial,err="",short="";'
        . 'if(lc){var want=lc[0]===lc[1]?String(lc[0]):lc[0]+"–"+lc[1];'
        . 'if(digits>lc[1])err="too many digits: "+want+" after +"+dial+", this one has "+digits;'
        . 'else if(digits<lc[0]){msg+=" · "+digits+" of "+want+" digits";short=name+" numbers have "+want+" digits after +"+dial+"."}'
        . 'else msg+=" · ✓"}else if(d.length>15)err="too long";'
        . 'var intl=raw[0]==="+"||raw.indexOf("00")===0;if(!intl&&n!=="+"+raw)msg+=" · +"+DCC+" added";if(err)msg+=" · "+err;'
        . 'if(!intl&&!DCC&&(err||short))msg+=" — missing the country code? Start with + (e.g. +351…)";'
        . 'show(emoji(iso),msg,!!err);input.setCustomValidity(err?name+": "+err+".":short)}'
        . 'try{var saved=JSON.parse(localStorage.getItem(key)||"null");if(saved){if(saved.to)input.value=saved.to;if(saved.text){text.value=saved.text;'
        . 'text.dispatchEvent(new Event("input"))}}}catch(e){}'
        . 'form.addEventListener("submit",function(){try{localStorage.setItem(key,JSON.stringify({to:input.value,text:text.value}))}catch(e){}});'
        . 'input.addEventListener("input",update);update()})();</script>';
}

/** Live SMS counter for the test text: same splitting as sms_split() on the server. */
function sms_counter_js(string $p): string
{
    $flags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP;
    return '<script>(function(){var BASIC=' . json_encode(GSM_BASIC, $flags) . ',EXT=' . json_encode(GSM_EXT, $flags) . ';'
        . 'function split(t){var ch=Array.from(t),bad=[];ch.forEach(function(c){if(BASIC.indexOf(c)<0&&EXT.indexOf(c)<0&&bad.indexOf(c)<0)bad.push(c)});'
        . 'var gsm=!bad.length,cost=gsm?function(c){return EXT.indexOf(c)>=0?2:1}:function(c){return c.codePointAt(0)>0xFFFF?2:1},'
        . 'single=gsm?160:70,per=gsm?153:67,units=0,segs=[];ch.forEach(function(c){units+=cost(c)});'
        . 'if(units<=single){if(t)segs=[t]}else{var cur="",u=0;ch.forEach(function(c){var k=cost(c);if(u+k>per){segs.push(cur);cur="";u=0}cur+=c;u+=k});segs.push(cur)}'
        . 'return{gsm:gsm,bad:bad,units:units,segs:segs,single:single,per:per,cost:cost}}'
        . 'var P=' . json_encode($p) . ',input=document.getElementById(P+"text"),count=document.getElementById(P+"count"),tip=document.getElementById(P+"tip");'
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
 * A card given as [fold key, html] can be folded; html starts with its <h2>.
 */
function edit_cards(string $self, string $action, int $id, string $back, array $cards): string
{
    $html = '<form method="post" action="' . h($self) . '" data-autosave>' . csrf_field()
        . '<input type="hidden" name="action" value="' . h($action) . '"><input type="hidden" name="id" value="' . $id . '">'
        . '<input type="hidden" name="back" value="' . h($back) . '">';
    foreach ($cards as $card) {
        if (is_array($card) && preg_match('#^<h2>(.*?)</h2>(.*)$#s', $card[1], $m)) {
            $sum = isset($card[2]) ? ' <small class="foldsum" data-live="sum_' . h(strtr($card[0], '.', '_')) . '">' . $card[2] . '</small>' : '';
            $card = '<details class="fold" data-fold="' . h($card[0]) . '" open><summary><h2><span class="ttl">' . $m[1] . '</span>' . $sum
                . '</h2></summary>' . $m[2] . '</details>';
        }
        $html .= '<section class="card">' . $card . '</section>';
    }
    return $html . '</form><div id="savestate" class="savestate" role="status" aria-live="polite">Changes are saved automatically</div>';
}

/** One-line summaries of a client's folding cards, keyed as their data-live regions. */
function client_sums(array $c): array
{
    $phones = array_map(fn($d) => device_label($d), q('SELECT d.* FROM devices d JOIN client_devices l ON l.device_id = d.id
        WHERE l.client_id = ? ORDER BY LOWER(CASE WHEN d.alias <> \'\' THEN d.alias ELSE d.name END)', [$c['id']])->fetchAll());
    return [
        'sum_client_main' => ($c['active'] ? 'active' : '<span class="warn">suspended</span>') . ' · username <code>'
            . h($c['username']) . '</code>' . (isset(stranded_clients()[(int) $c['id']]) && $c['active']
                ? ' · <span class="warn">no phone can send</span>' : ''),
        'sum_client_phones' => $c['phones_restricted'] ? ($phones ? 'only ' . h(implode(', ', $phones)) : '<span class="warn">no phone ticked</span>')
            : 'any phone',
        'sum_client_limits' => limits_summary($c, true) . ' · ' . usage('client_id', (int) $c['id'])['limit_day'] . ' SMS in 24 h',
    ];
}

/** One-line summaries of a phone's folding cards, keyed as their data-live regions. */
function device_sums(array $d): array
{
    $clients = array_column(q('SELECT c.name FROM clients c JOIN client_devices l ON l.client_id = c.id
        WHERE l.device_id = ? ORDER BY LOWER(c.name)', [$d['id']])->fetchAll(), 'name');
    $seen = $d['last_seen_at'];
    $online = $seen !== null && time() - (int) $seen < max(60, (int) config()['poll_seconds'] * 6);
    return [
        'sum_phone_main' => ($d['active'] ? 'active' : '<span class="warn">suspended</span>')
            . ((int) $d['paused'] ? ' · <span class="warn">paused in the app</span>' : '') . ' · '
            . ($online ? 'online' : 'offline') . ', last contact ' . when($seen) . ' · app ' . h($d['app_version'] ?: '—')
            . (network_label($d) !== '' ? ' · ' . h(network_label($d)) : ''),
        'sum_phone_clients' => $d['clients_restricted'] ? ($clients ? 'only ' . h(implode(', ', $clients)) : '<span class="warn">no client ticked</span>')
            : 'all clients',
        'sum_phone_limits' => limits_summary($d, false) . ' · ' . usage('device_id', (int) $d['id'])['limit_day'] . ' SMS in 24 h',
        'sum_phone_sharing' => ((int) $d['priority'] === 2 ? 'backup after ' . duration((int) $d['backup_delay']) : 'main')
            . ' · weight ' . (int) $d['weight'],
    ];
}

/** The latest messages of one client or phone (the condition is on the messages table, alias m). */
function latest_rows(string $where, array $params): array
{
    return q('SELECT m.*, c.username, d.name AS device, d.alias AS device_alias FROM messages m
              LEFT JOIN clients c ON c.id = m.client_id LEFT JOIN devices d ON d.id = m.device_id
              WHERE ' . $where . ' ORDER BY m.id DESC LIMIT 20', $params)->fetchAll();
}

function client_latest(string $self, array $c): string
{
    return messages_table($self, latest_rows('m.client_id = ?', [$c['id']]), false);
}

function device_latest(string $self, array $d): string
{
    return messages_table($self, latest_rows('(m.device_id = ? OR m.pin_device_id = ?)', [$d['id'], $d['id']]), false);
}

function client_page(string $self, array $c, ?array $flash): string
{
    $phones = array_column(array_map(fn($d) => ['id' => $d['id'], 'l' => device_label($d)], accepting_phones((int) $c['id'])), 'l', 'id');
    $days = (int) config()['retention_days'];
    $sums = client_sums($c);
    return '<header><h1>' . brand_mark() . 'LMG-smsBridge</h1><a href="' . h($self) . '">← Dashboard</a></header>' . flash_html($flash)
        . '<section class="stats" data-live="stats" aria-label="Messages of this client">' . stats_html($self, $c) . '</section>'
        . edit_cards($self, 'client_save', (int) $c['id'], client_url($self, $c), [
            ['client.main', '<h2>Client: ' . h($c['name']) . '</h2>' . kannel_get_warning($c, false)
            . '<div class="fields three"><label>Name<input name="name" value="' . h($c['name']) . '" required></label>'
            // The buttons belong to their own forms below (form="…"): this card is inside the autosave form.
            . '<div class="field"><label for="c-user">Username</label><div class="withbtn"><input id="c-user" value="'
            . h($c['username']) . '" disabled><button form="client-reset">Reset password</button></div></div>'
            . '<div class="field"><label for="c-status">Status</label><div class="withbtn"><input id="c-status" value="'
            . ($c['active'] ? 'active' : 'suspended') . '" disabled><button form="client-toggle"'
            . ($c['active'] ? ' class="danger">Suspend' : ' class="go">Resume') . '</button></div></div>'
            . '<label>Keep message text (days)<input type="number" name="text_days" min="0" placeholder="for ever" value="'
            . ((int) $c['text_days'] < 0 ? '' : (int) $c['text_days']) . '"><small>sent and received, stored encrypted; empty = for ever, '
            . '0 = erased once final; the client can change it on its page</small></label></div>'
            . '<div class="cardfoot"><p class="muted oneline">The client signs in with its username and password (Kannel '
            . '<code>username</code>/<code>password</code>, or HTTP Basic on the JSON API). With them, it can also sign in on '
            . '<a href="' . h($self) . '">this page</a> to see its indicators and history and send SMS.</p>'
            . '<button form="client-delete" class="danger">Delete client</button></div>', $sums['sum_client_main']],
            ['client.phones', link_fields('Phones', 'Any phone', 'Only these phones', (bool) $c['phones_restricted'], $phones,
                linked_ids('client_id', (int) $c['id']),
                'Only the phones that accept this client are listed: those set to “All clients”, and those with this client '
                . 'ticked on their page.'
                . (isset(stranded_clients()[(int) $c['id']]) ? '<br><b class="warn">No active phone can send this client\'s messages now: '
                    . 'they wait in the queue until they expire.</b>' : ''), 'No phone accepts this client.'), $sums['sum_client_phones']],
            ['client.limits', limit_fields($c, 'client_id', true), $sums['sum_client_limits']],
            client_incoming_card($self, $c),
        ])
        . client_incoming_forms($self, $c)
        . hidden_form($self, 'client-reset', 'client_reset', (int) $c['id'], 'Reset the password of “' . $c['name'] . '”? '
            . 'The current password stops working at once: the application that uses it needs the new one.', 'Reset password')
        . hidden_form($self, 'client-toggle', 'client_toggle', (int) $c['id'], $c['active'] ? 'Suspend “' . $c['name'] . '”? '
            . 'It can no longer send until it is resumed; its queued messages wait.' : '', 'Suspend', 'danger')
        . hidden_form($self, 'client-delete', 'client_delete', (int) $c['id'], 'Delete the client “' . $c['name'] . '”? '
            . 'It can no longer send. Its queued messages are cancelled; sent ones stay in the history until they are '
            . $days . ' days old. This cannot be undone — to stop it for a while, use Suspend.', 'Delete client', 'danger',
            'I understand that this cannot be undone')
        . send_card($self, 'Send an SMS as this client', 'cs', 'client_send', ['id' => $c['id']], 'smsbridge.client',
            'Counts as a message of <b>' . h($c['name']) . '</b>: its limits, phones and lifetime apply. Shown as “via admin”.')
        . latest_card("$self/history?client=" . rawurlencode($c['username']), client_latest($self, $c))
        . live_js("$self/live?client=" . rawurlencode($c['username'])) . fold_js();
}

function device_page(string $self, array $d, ?array $flash): string
{
    $label = device_label($d);
    $sums = device_sums($d);
    return '<header><h1>' . brand_mark() . 'LMG-smsBridge</h1><a href="' . h($self) . '">← Dashboard</a></header>' . flash_html($flash)
        . '<section class="stats" data-live="stats" aria-label="Messages of this phone">' . stats_html($self, null, $d) . '</section>'
        . edit_cards($self, 'device_save', (int) $d['id'], device_url($self, $d), [
            ['phone.main', '<h2>Phone: ' . h($label) . '</h2>'
            . '<div class="fields three"><label>Alias<input name="alias" value="' . h($d['alias']) . '" placeholder="' . h($d['name'])
            . '"><small>shown instead of the phone\'s own name; empty = use the phone\'s name</small></label>'
            . '<label>Name set on the phone<input value="' . h($d['name']) . '" disabled></label>'
            . '<div class="field"><label for="d-status">Status</label><div class="withbtn"><input id="d-status" value="'
            . ($d['active'] ? 'active' : 'suspended') . ((int) $d['paused'] ? ' · paused in the app' : '') . '" disabled><button form="device-toggle"'
            . ($d['active'] ? ' class="danger">Suspend' : ' class="go">Resume') . '</button></div></div>'
            . '<label>Device key<input value="' . h($d['device_key'] ?: '—') . '" disabled><small>identifies the phone when it pairs again</small></label>'
            . '<label>App · last contact<input value="' . h($d['app_version'] . ' · ' . when($d['last_seen_at'])) . '" disabled></label>'
            . '<label>Mobile network<input value="' . h(network_label($d) ?: '—') . '" disabled><small>as the phone last reported it</small></label></div>'
            . '<div class="cardfoot"><p class="muted oneline">The phone signs in with the token it received when it was paired.</p>'
            . '<button form="device-delete" class="danger">Remove phone</button></div>', $sums['sum_phone_main']],
            ['phone.clients', link_fields('Clients', 'All clients', 'Only these clients', (bool) $d['clients_restricted'],
                array_column(q('SELECT id, name FROM clients ORDER BY LOWER(name), id')->fetchAll(), 'name', 'id'),
                linked_ids('device_id', (int) $d['id']), ''), $sums['sum_phone_clients']],
            ['phone.limits', limit_fields($d, 'device_id', false), $sums['sum_phone_limits']],
            ['phone.sharing', '<h2>Sharing with other phones</h2><div class="fields">'
            . '<label>Role<select name="priority"><option value="1"' . ((int) $d['priority'] === 1 ? ' selected' : '') . '>Main</option>'
            . '<option value="2"' . ((int) $d['priority'] === 2 ? ' selected' : '') . '>Backup</option></select>'
            . '<small>a backup phone only sends messages that waited the backup delay (e.g. when the main phones are off or at their limits)</small></label>'
            . '<label>Backup delay (seconds)<input type="number" min="0" name="backup_delay" value="' . (int) $d['backup_delay'] . '"></label>'
            . '<label>Weight<input type="number" min="1" max="100" name="weight" value="' . (int) $d['weight'] . '">'
            . '<small>in balanced distribution, weight 2 sends twice as many SMS as weight 1</small></label></div>'
            . '<p class="muted">Distribution between phones is now <b>' . (distribution_mode() === 'balanced' ? 'balanced' : 'first come')
            . '</b> (changed on the dashboard, under Phones).</p>', $sums['sum_phone_sharing']],
            device_incoming_card($self, $d),
        ])
        . hidden_form($self, 'device-toggle', 'device_toggle', (int) $d['id'], $d['active'] ? 'Suspend “' . $label . '”? '
            . 'It gets no messages until it is resumed; other phones carry on.' : '', 'Suspend', 'danger')
        . hidden_form($self, 'device-delete', 'device_delete', (int) $d['id'], 'Remove the phone “' . $label . '”? '
            . 'It stops sending at once; a message it holds goes back to the queue, and messages sent from this page that wait '
            . 'for it fail. A removed phone needs a new pairing code; if it pairs again, it gets its alias and limits back.',
            'Remove phone', 'danger', 'I understand that the phone must be paired again')
        . send_card($self, 'Send an SMS through this phone', 'ps', 'phone_send', ['id' => $d['id']], 'smsbridge.phone',
            'Sent as <b>admin</b> (no client) and only through this phone, within its limits — to test it.')
        . latest_card("$self/history?phone=" . rawurlencode($d['slug']), device_latest($self, $d))
        . live_js("$self/live?phone=" . rawurlencode($d['slug'])) . fold_js();
}

function messages_table(string $self, array $rows, bool $full, bool $portal = false): string
{
    // Text (full list) and error go on a line under the row, across all columns.
    $cols = 5 + ($portal ? 0 : 2) + ($full && !$portal ? 1 : 0) + ($full ? 1 : 0);
    $html = '<div class="tw"><table><tr><th>Created</th><th>To</th>' . ($portal ? '' : '<th>Client</th>')
        . ($full && !$portal ? '<th class="opt">Phone</th>' : '') . '<th class="opt">Parts</th><th>Status</th><th class="opt">Tries</th>'
        . ($full ? '<th>Sent</th>' : '') . ($portal ? '' : '<th></th>') . '</tr>';
    if (!$rows) {
        $html .= '<tr><td colspan="' . $cols . '" class="empty">No messages.</td></tr>';
    }
    foreach ($rows as $m) {
        $phone = ($m['device_alias'] ?? '') !== '' ? $m['device_alias'] : ($m['device'] ?? null);
        // As in the inbox: the text, or "erased" once its days are over.
        $text = $full ? '<span class="intext">' . inbound_text($m) . '</span>' : null;
        $span = span_row($cols, [$text !== null ? ['Text', $text] : null,
            (string) $m['error'] !== '' ? ['Error', '<span class="errtxt">' . error_cell((string) $m['error']) . '</span>'] : null]);
        $html .= '<tr' . ($span !== '' ? ' class="hasspan"' : '') . '><td class="nowrap" title="' . date('Y-m-d H:i:s', (int) $m['created_at']) . '">'
            . date_cell($m['created_at'], !$full) . '</td><td class="nowrap">'
            . h($m['to_number']) . '</td>' . ($portal ? '' : '<td>' . ((int) $m['client_id'] === 0 ? 'admin'
                : ($m['username'] !== null ? h($m['username']) : '<i class="muted">deleted client</i>')
                . match ($m['origin'] ?? '') {
                    'admin' => '<small class="sub">via admin</small>',
                    'portal' => '<small class="sub">via its page</small>',
                    'auto' => '<small class="sub">automatic reply</small>',
                    default => '',
                }) . '</td>')
            . ($full && !$portal ? '<td class="opt">' . h($phone ?? '—') . '</td>' : '')
            . '<td class="opt">' . (int) $m['parts'] . '</td><td><span class="st ' . h($m['status']) . '">'
            . h(STATUS_LABELS[$m['status']] ?? $m['status']) . '</span></td><td class="opt">' . (int) $m['attempts'] . '</td>'
            . ($full ? '<td class="nowrap">' . date_cell($m['sent_at'], false)
                . ($m['delivered_at'] !== null ? '<small class="sub">delivered ' . date('H:i', (int) $m['delivered_at']) . '</small>' : '')
                . '</td>' : '')
            . ($portal ? '' : '<td>'
            . (in_array($m['status'], ['queued', 'leased', 'uncertain'], true) ? form($self, 'cancel', 'Cancel', ['id' => $m['id']], 'link') : '')
            . '</td>') . '</tr>' . $span;
    }
    return $html . '</table></div>';
}

/** A phone's error: the plain-language hint, with Android's code underneath. */
function error_cell(string $error): string
{
    $code = str_replace('_', '_<wbr>', h($error));
    $hint = error_hint($error);
    return $hint === null ? $code : '<span class="hint">' . h($hint) . '</span><small class="sub">' . $code . '</small>';
}

/** Full message history with filters and pages. */
function history(string $self, ?array $flash): string
{
    $f = [
        'status' => (string) ($_GET['status'] ?? ''),
        'to' => trim((string) ($_GET['to'] ?? '')),
        'client' => strtolower(trim((string) ($_GET['client'] ?? ''))),
        'phone' => trim((string) ($_GET['phone'] ?? '')),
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
    if ($f['client'] === ':admin') {
        $where[] = 'm.client_id = 0';
    } elseif ($f['client'] !== '') {
        $where[] = 'm.client_id = (SELECT id FROM clients WHERE username = ?)';
        $params[] = $f['client'];
    }
    if ($f['phone'] !== '') {
        $where[] = '(SELECT id FROM devices WHERE slug = ?) IN (m.device_id, m.pin_device_id)';
        $params[] = $f['phone'];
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
    $clients = $opt('', 'All clients', $f['client']) . $opt(':admin', 'admin (sent from this page)', $f['client']);
    foreach (q('SELECT username, name FROM clients ORDER BY LOWER(name), id')->fetchAll() as $c) {
        $clients .= $opt($c['username'], $c['name'], $f['client']);
    }
    $phones = $opt('', 'All phones', $f['phone']);
    foreach (q("SELECT * FROM devices ORDER BY LOWER(CASE WHEN alias <> '' THEN alias ELSE name END), id")->fetchAll() as $d) {
        $phones .= $opt((string) $d['slug'], device_label($d), $f['phone']);
    }
    $query = array_filter($f, fn($v) => $v !== '');
    $here = "$self/history";

    $html = '<header><h1>' . brand_mark() . 'LMG-smsBridge</h1><a href="' . h($self) . '">← Dashboard</a></header>' . flash_html($flash)
        . '<section class="card"><div class="head"><h2>History</h2><a class="btn" href="'
        . h($here . '?' . http_build_query($query + ['page' => $page]))
        . '" title="Reload the table with the same filters">↻ Refresh</a></div>'
        . '<form method="get" action="' . h($here) . '" class="filters">'
        . '<label>Status<select name="status">' . $status . '</select></label>'
        . '<label>Number<input name="to" value="' . h($f['to']) . '" placeholder="+1…"></label>'
        . '<label>Client<select name="client">' . $clients . '</select></label>'
        . '<label>Phone<select name="phone">' . $phones . '</select></label>'
        . '<label>From<input type="date" name="from" value="' . h($f['from']) . '"></label>'
        . '<label>Until<input type="date" name="until" value="' . h($f['until']) . '"></label>'
        . '<div class="fbtn"><button>Filter</button><a href="' . h("$self/history") . '">Clear</a></div></form>'
        . '<p class="muted">' . $total . ' message' . ($total === 1 ? '' : 's')
        . ($total > $per ? " · page $page of $pages" : '')
        . ' · text kept as each client chose, encrypted · messages kept for '
        . (int) config()['retention_days'] . ' days, or as long as their text</p>'
        . messages_table($self, $rows, true);

    if ($pages > 1) {
        $link = fn(int $p, string $label) => '<a href="' . h($here . '?' . http_build_query($query + ['page' => $p])) . '">' . $label . '</a>';
        $html .= '<nav class="pager">' . ($page > 1 ? $link($page - 1, '← Newer') : '<span></span>')
            . ($page < $pages ? $link($page + 1, 'Older →') : '<span></span>') . '</nav>';
    }
    return $html . '</section>';
}

// The app icon (brand/svg/icon-rounded.svg): "sms" on a bridge at night.
// The word is outlined from Quicksand Bold (The Quicksand Project Authors, SIL Open Font License 1.1).
const BRAND_ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="18 18 72 72"><defs><clipPath id="lgsb-r"><rect x="18" y="18" width="72" height="72" rx="16"/></clipPath></defs><g clip-path="url(#lgsb-r)"><rect width="108" height="108" fill="#146C3A"/><rect width="108" height="60" fill="#0B0C10"/><path d="M26.41 52.34Q26.09 51.9 26.12 51.19Q26.16 50.49 26.96 49.98Q27.47 49.66 28.04 49.7Q28.62 49.75 29.16 50.3Q30.09 51.22 31.12 51.74Q32.14 52.25 33.68 52.25Q34.16 52.22 34.73 52.1Q35.31 51.99 35.74 51.59Q36.17 51.19 36.17 50.36Q36.17 49.66 35.69 49.24Q35.21 48.82 34.43 48.54Q33.64 48.25 32.68 47.99Q31.69 47.7 30.65 47.35Q29.61 47 28.75 46.44Q27.88 45.88 27.34 44.95Q26.8 44.02 26.8 42.62Q26.8 41.02 27.69 39.9Q28.59 38.78 30.01 38.17Q31.44 37.56 33 37.56Q34 37.56 35.08 37.8Q36.17 38.04 37.16 38.57Q38.16 39.1 38.83 39.96Q39.18 40.44 39.24 41.11Q39.31 41.78 38.64 42.33Q38.16 42.71 37.52 42.66Q36.88 42.62 36.46 42.23Q35.92 41.53 35 41.11Q34.09 40.7 32.91 40.7Q32.43 40.7 31.87 40.81Q31.31 40.92 30.89 41.29Q30.48 41.66 30.48 42.46Q30.48 43.19 30.96 43.62Q31.44 44.06 32.25 44.33Q33.07 44.6 34 44.86Q34.96 45.11 35.95 45.46Q36.94 45.82 37.77 46.39Q38.6 46.97 39.12 47.88Q39.63 48.79 39.63 50.2Q39.63 51.83 38.67 52.98Q37.71 54.14 36.27 54.73Q34.83 55.32 33.32 55.32Q31.44 55.32 29.55 54.66Q27.66 54.01 26.41 52.34Z M50.32 37.56Q52.88 37.56 54.1 38.79Q55.31 40.02 55.7 41.98L55.15 41.69L55.41 41.18Q55.79 40.44 56.59 39.59Q57.39 38.74 58.53 38.15Q59.66 37.56 61.07 37.56Q63.38 37.56 64.58 38.55Q65.78 39.54 66.22 41.19Q66.67 42.84 66.67 44.86V53.05Q66.67 53.88 66.13 54.44Q65.58 55 64.75 55Q63.92 55 63.38 54.44Q62.83 53.88 62.83 53.05V44.86Q62.83 43.8 62.58 42.95Q62.32 42.1 61.65 41.59Q60.98 41.08 59.73 41.08Q58.51 41.08 57.65 41.59Q56.78 42.1 56.35 42.95Q55.92 43.8 55.92 44.86V53.05Q55.92 53.88 55.38 54.44Q54.83 55 54 55Q53.17 55 52.62 54.44Q52.08 53.88 52.08 53.05V44.86Q52.08 43.8 51.82 42.95Q51.57 42.1 50.9 41.59Q50.22 41.08 48.98 41.08Q47.76 41.08 46.9 41.59Q46.03 42.1 45.6 42.95Q45.17 43.8 45.17 44.86V53.05Q45.17 53.88 44.62 54.44Q44.08 55 43.25 55Q42.42 55 41.87 54.44Q41.33 53.88 41.33 53.05V39.83Q41.33 39 41.87 38.44Q42.42 37.88 43.25 37.88Q44.08 37.88 44.62 38.44Q45.17 39 45.17 39.83V41.21L44.69 41.11Q44.98 40.57 45.49 39.94Q46 39.32 46.74 38.78Q47.47 38.23 48.37 37.9Q49.26 37.56 50.32 37.56Z M68.34 52.34Q68.02 51.9 68.05 51.19Q68.08 50.49 68.88 49.98Q69.4 49.66 69.97 49.7Q70.55 49.75 71.09 50.3Q72.02 51.22 73.04 51.74Q74.07 52.25 75.6 52.25Q76.08 52.22 76.66 52.1Q77.24 51.99 77.67 51.59Q78.1 51.19 78.1 50.36Q78.1 49.66 77.62 49.24Q77.14 48.82 76.36 48.54Q75.57 48.25 74.61 47.99Q73.62 47.7 72.58 47.35Q71.54 47 70.68 46.44Q69.81 45.88 69.27 44.95Q68.72 44.02 68.72 42.62Q68.72 41.02 69.62 39.9Q70.52 38.78 71.94 38.17Q73.36 37.56 74.93 37.56Q75.92 37.56 77.01 37.8Q78.1 38.04 79.09 38.57Q80.08 39.1 80.76 39.96Q81.11 40.44 81.17 41.11Q81.24 41.78 80.56 42.33Q80.08 42.71 79.44 42.66Q78.8 42.62 78.39 42.23Q77.84 41.53 76.93 41.11Q76.02 40.7 74.84 40.7Q74.36 40.7 73.8 40.81Q73.24 40.92 72.82 41.29Q72.4 41.66 72.4 42.46Q72.4 43.19 72.88 43.62Q73.36 44.06 74.18 44.33Q75 44.6 75.92 44.86Q76.88 45.11 77.88 45.46Q78.87 45.82 79.7 46.39Q80.53 46.97 81.04 47.88Q81.56 48.79 81.56 50.2Q81.56 51.83 80.6 52.98Q79.64 54.14 78.2 54.73Q76.76 55.32 75.25 55.32Q73.36 55.32 71.48 54.66Q69.59 54.01 68.34 52.34Z" fill="#9BE3B4"/><path d="M34,73Q54,61 74,73" stroke="#FFFFFF" stroke-width="3" stroke-linecap="round" fill="none"/></g></svg>';

function brand_mark(): string
{
    return '<span class="brandmark" aria-hidden="true">' . BRAND_ICON . '</span>';
}

function page(string $title, string $body): void
{
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en-US"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . h($title) . '</title>'
        . '<link rel="icon" type="image/svg+xml" href="data:image/svg+xml,' . rawurlencode(BRAND_ICON) . '"><style>'
        . ':root{--fg:#1d2430;--mut:#667085;--bd:#e4e7ec;--bg:#f6f7f9;--ac:#2554c7;--ln:#146c3a;--ok:#127a3e;--err:#b42318}'
        . '*{box-sizing:border-box}body{margin:0;font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif;color:var(--fg);background:var(--bg)}'
        . 'main{max-width:1000px;margin:0 auto;padding:24px 16px}header{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px 16px}h1{white-space:nowrap}'
        . 'a{color:var(--ln);text-decoration:none}h1{font-size:20px;margin:0}h1,h2.signin{display:flex;align-items:center;gap:10px}.brandmark{display:inline-flex;flex:none}.brandmark svg{width:32px;height:32px;display:block}h2.signin{font-size:18px;margin-bottom:16px}h2{font-size:16px;margin:0 0 12px}'
        . 'h3{font-size:14px;margin:16px 0 8px}h2 small,h3 small{color:var(--mut);font-weight:400;font-size:12px;margin-left:6px}' . '.savestate{position:fixed;right:16px;bottom:16px;z-index:9;padding:8px 14px;border-radius:20px;font-size:13px;'
        . 'background:#fff;color:var(--mut);border:1px solid var(--bd);box-shadow:0 4px 14px rgba(16,24,40,.12)}'
        . '.savestate{transition:opacity .4s}.savestate.gone{opacity:0;pointer-events:none}.savestate.busy{color:var(--ac)}.savestate.ok{color:var(--ok);border-color:#b7e2c4}.savestate.err{color:var(--err);border-color:#f4c7c2}'
        . '.card .muted:last-of-type{margin-bottom:0}'
        . '.card{background:#fff;border:1px solid var(--bd);border-radius:10px;padding:16px;margin:16px 0}.narrow{max-width:360px;margin:15vh auto}'
        . 'table{width:100%;border-collapse:collapse;font-size:14px}th,td{text-align:left;padding:6px 8px;border-bottom:1px solid var(--bd);vertical-align:middle}'
        . 'th{white-space:nowrap;color:var(--mut);font-weight:500}table.settings th{width:1%;vertical-align:top;padding-top:9px}table.settings td{padding-top:7px;padding-bottom:7px}table.settings code{overflow-wrap:anywhere}.tw{overflow-x:auto;margin-bottom:12px}td.nowrap{white-space:nowrap}'
        . 'td.errtxt{font-size:12px;color:var(--mut);min-width:14ch;overflow-wrap:anywhere}td.errtxt .hint{color:var(--fg);font-size:13px}td.lim{font-size:13px;color:var(--mut)}'
        . 'td.empty{color:var(--mut);text-align:center;padding:16px}small.sub{display:block;font-size:12px;color:var(--mut)}'
        . 'input,select{box-sizing:border-box;height:36px;font:inherit;padding:7px 10px;border:1px solid var(--bd);border-radius:6px;min-width:0;background:#fff;color:var(--fg)}'
        . 'input:disabled{background:var(--bg);color:var(--mut)}label{display:grid;gap:4px;margin-bottom:12px;font-size:14px;align-content:start}'
        . 'label small{color:var(--mut);font-size:12px}'
        . 'button,a.btn{display:inline-block;box-sizing:border-box;height:36px;font:inherit;font-size:14px;line-height:20px;padding:7px 14px;border:1px solid transparent;border-radius:6px;background:#0b0c10;color:#9be3b4;cursor:pointer;vertical-align:middle;white-space:nowrap}'
        . 'button:where(:not(.link,.plain,.copy,.livetoggle)){border-bottom:7px solid #146c3a;padding-top:6px;padding-bottom:2px}button.danger{background:var(--err);color:#fff;border-bottom-color:#0b0c10}button.go{background:var(--ok);color:#fff;border-bottom-color:#0b0c10}button.link{background:none;color:var(--ln);padding:0;border:0;height:auto}form.inline{display:inline}'
        . 'a.btn{background:#fff;color:var(--ln);border-color:var(--ln)}a.btn:hover{background:#e7f3ec}'
        . '.actions{white-space:normal}.actions>*{display:inline-block;margin:2px 6px 2px 0}'
        . '.row{display:flex;gap:8px;flex-wrap:wrap}.row input{flex:1 1 10em}.row input.phone{flex:1 1 auto;width:100%;padding-left:38px}.phonebox{position:relative;display:flex;flex:0 1 13em}.phonebox .flag{position:absolute;left:10px;top:50%;transform:translateY(-50%);font-size:18px;line-height:1;pointer-events:none}.testinfo{display:flex;gap:16px;align-items:baseline;flex-wrap:wrap}.tocountry{font-size:13px;color:var(--mut);margin-top:8px}.tocountry.warn{color:var(--err)}details.fold>summary{list-style:none;cursor:pointer;display:flex;align-items:center;gap:8px;user-select:none}details.fold>summary::-webkit-details-marker{display:none}details.fold>summary::before{content:"";width:7px;height:7px;border-right:2px solid var(--mut);border-bottom:2px solid var(--mut);transform:rotate(45deg);margin:0 4px 4px 2px;transition:transform .15s}details.fold:not([open])>summary::before{transform:rotate(-45deg);margin-bottom:0}details.fold:not([open])>summary h2{margin-bottom:0}details.fold>summary:focus-visible{outline:2px solid var(--ln);outline-offset:4px;border-radius:4px}.livestate{font-size:12px}.livestate.on{color:var(--ok)}.livestate.off{color:var(--err)}.row input.grow{flex:1 1 14em}'
        . '.fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:4px 14px}'
        . '.ok,.err{padding:10px 14px;border-radius:8px}.ok{background:#e7f6ec;color:var(--ok)}.err{background:#fdecea;color:var(--err)}'
        . 'code.big{font-size:22px;letter-spacing:2px}'
        . '.fields.three{grid-template-columns:repeat(3,minmax(0,1fr))}@media(max-width:700px){.fields.three{grid-template-columns:1fr}}'
        . '.cardfoot{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}.cardfoot p{margin:0;flex:1 1 0;min-width:0}'
        . '.pairrow{align-items:center;margin-bottom:10px}.paircode{display:inline-flex;gap:10px;align-items:center;flex-wrap:wrap}.paircode .muted{margin:0}'
        . '.distline{display:flex;gap:10px;align-items:center;margin:4px 0}.inlinestate{font-size:13px;color:var(--mut)}'
        . '.inlinestate.ok{color:var(--ok)}.inlinestate.err{color:var(--err)}.inlinestate.busy{color:var(--ac)}'
        . 'button.livetoggle{height:auto;padding:2px 10px;font-size:12px;line-height:18px;border-radius:12px;background:#e7f6ec;color:var(--ok);border-color:#b7e2c4}'
        . 'button.livetoggle.static{background:#eef0f3;color:var(--mut);border-color:var(--bd)}.dlg-check{margin:-6px 0 16px}.dlg-check[hidden]{display:none}'
        // Folded cards show a summary on the title line instead of the hint shown when open.
        . 'tr.inactive td:not(.edit),tr.inactive td small.sub,tr.inactive code{color:#bcc2cb}tr.inactive .dot{opacity:.3}'
        . '.chipline{display:block;margin-top:3px}'
        . 'small.foldsum{font-weight:400}details.fold[open] small.foldsum{display:none}details.fold:not([open]) h2 small:not(.foldsum){display:none}'
        . '.field{display:grid;gap:4px;margin-bottom:12px;font-size:14px;align-content:start}.field label{display:block;margin:0}'
        . '.withbtn{display:flex;gap:8px}.withbtn input{flex:1 1 auto;width:0}.withbtn button{flex:none}'
        . 'section p.oneline{max-width:none;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}'
        . '@media(max-width:700px){section p.oneline{white-space:normal}}'
        . '.stats{display:grid;grid-template-columns:repeat(6,1fr);gap:8px;margin-top:16px}.stats.five{grid-template-columns:repeat(5,1fr)}.stats>*{display:block;background:#fff;border:1px solid var(--bd);border-radius:10px;padding:10px;text-align:center;color:var(--fg)}.stats a:hover{border-color:var(--ln)}'
        . '.stats b{display:block;font-size:22px}.stats span{color:var(--mut);font-size:13px}'
        . '.dot{display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:6px}.sig{display:inline-block;vertical-align:-1px;cursor:help;line-height:0}.sig rect,.sig path{fill:currentColor;opacity:.25}.sig .on{opacity:1}td.seen{white-space:nowrap}.dot.on{background:var(--ok)}.dot.off{background:#c4c9d2}'
        . '.st{padding:2px 8px;border-radius:10px;font-size:12px;background:#eef0f3;white-space:nowrap}.st.delivered,.st.sent{background:#e7f6ec;color:var(--ok)}'
        . '.st.paused{background:#fff1dc;color:#8a4b00}.st.failed,.st.expired,.st.undelivered{background:#fdecea;color:var(--err)}.st.leased{background:#e8eefc;color:var(--ac)}.st.uncertain{background:#fff1dc;color:#8a4b00}.alerts{border-left:4px solid var(--err)}.alerts h2{color:var(--err)}'
        . '.head{display:flex;justify-content:space-between;align-items:baseline}.head h2{margin-bottom:12px}'
        . 'td.intext{min-width:16ch;overflow-wrap:anywhere}mark{background:#fff1a8;padding:0 2px;border-radius:3px}'
        . 'label.check{display:flex;flex-direction:row;align-items:center;gap:8px;margin-bottom:4px}label.check input{height:auto}'
        . 'form.assign{display:inline-flex;gap:6px;align-items:center}.rowacts{display:flex;justify-content:flex-end;align-items:center;gap:6px;flex-wrap:wrap}.rowacts>*{margin:0}.rowacts form{display:flex;align-items:center}form.assign select{height:28px;padding:2px 6px;font-size:13px}tr.hasspan>td{border-bottom:0;padding-bottom:2px}tr.spanrow>td{padding-top:0;font-size:13px}tr.spanrow .spanlabel{color:var(--mut)}tr.spanrow .errtxt{color:var(--err)}tr.spanrow .errtxt .hint{color:var(--fg)}'
        . 'ul.optouts{margin:0 0 8px;padding-left:18px}ul.optouts li{margin:2px 0}'
        . '.chat{display:flex;flex-direction:column;gap:8px;margin-bottom:8px}.bubble{max-width:75%;padding:8px 12px;border-radius:12px;border:1px solid var(--bd)}'
        . '.bubble small{display:block;color:var(--mut);font-size:11px;margin-top:4px}.bubble.out{align-self:flex-end;background:#e7f3ec;border-color:#c9e6d3}'
        . '.bubble.in{align-self:flex-start;background:#fff}'
        . 'form.reply{display:flex;gap:8px;align-items:flex-end;margin-top:12px}form.reply textarea{flex:1;font:inherit;padding:8px 10px;'
        . 'border:1px solid var(--bd);border-radius:6px;resize:vertical;min-height:44px}'
        . 'form.textdays{display:inline-flex;gap:6px;align-items:center;flex-wrap:wrap}form.textdays input{width:5.5em;height:32px}form.textdays button{height:32px;padding:4px 12px}'
        . '.filters{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:8px 12px;align-items:end;margin-bottom:8px}'
        . '.filters label{margin:0;font-size:13px;color:var(--mut)}.filters input,.filters select{width:100%;height:36px}'
        . '.fbtn{display:flex;gap:12px;align-items:center;height:36px}.muted{color:var(--mut);font-size:13px;margin:4px 0 8px}'
        . '.pager{display:flex;justify-content:space-between}'
        . 'dialog{border:1px solid var(--bd);border-radius:12px;padding:0;max-width:min(440px,90vw);'
        . 'box-shadow:0 12px 40px rgba(16,24,40,.25);color:var(--fg)}dialog::backdrop{background:rgba(16,24,40,.45)}'
        . 'dialog form{padding:20px 22px}dialog p{margin:0 0 18px}.dlg-actions{display:flex;justify-content:flex-end;gap:8px}'
        . '.choice{display:flex;gap:20px;flex-wrap:wrap;margin-bottom:6px}.choice.links{display:grid;gap:6px;justify-items:start}.choice.links .checks{padding:2px 0 4px 26px}.checks label:has(input:disabled){color:var(--mut)}.checks{display:flex;gap:6px 18px;flex-wrap:wrap;'
        . 'padding:8px 0}label.opt-line{display:inline-flex;gap:6px;align-items:center;margin:0}label.opt-line input{height:auto}'
        . '.warn{color:var(--err)}small.sub.warn{color:var(--err)}.row.between{justify-content:space-between;align-items:center;margin-bottom:8px}'
        . '.inline-label{display:inline-flex;gap:8px;align-items:center;margin:0 8px 0 0}form.dist{display:inline-flex;align-items:center}'
        . '.actions.split{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px}.actions.split>*{margin:0}'
        . 'form.to-right{display:flex;justify-content:flex-end}th.edit,td.edit{width:1%;white-space:nowrap}'
        . '.hlinks{display:flex;gap:16px;align-items:center;flex-wrap:wrap}.hlinks>form{display:flex}.hlinks button.link{font-size:inherit;line-height:inherit}.hlinks>.muted{margin:0;font-size:inherit}details.fold>summary>.hlinks{margin-left:auto;align-self:flex-start;padding-top:2px}.narrow.wide{max-width:560px}'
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
        . 'button.copy{height:auto;padding:2px 10px;font-size:12px;line-height:16px;background:#fff;color:var(--ln);border-color:var(--bd)}button.copy.is-copied{color:var(--ok)}'
        . '.toc ol{margin:6px 0 0;padding-left:20px;columns:2}h4{font-size:13px;margin:12px 0 4px}section p,section li{max-width:75ch}'
        . '@media(max-width:700px){.toc ol{columns:1}.opt{display:none}.stats,.stats.five{grid-template-columns:repeat(3,1fr)}th,td{padding:6px 4px}.card{padding:14px 12px}}'
        . '</style></head><body><main>' . $body . '</main>'
        . '<dialog id="confirmdlg" aria-labelledby="confirmdlg-t"><form method="dialog"><h2 id="confirmdlg-t">LMG-smsBridge</h2><p></p>'
        . '<label class="opt-line dlg-check" hidden><input type="checkbox"> <span></span></label>'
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
        // A form with data-confirm-check needs its box ticked before OK can be pressed.
        . 'var ck=d.querySelector(".dlg-check"),box=ck.querySelector("input");ck.hidden=!f.dataset.confirmCheck;box.checked=false;'
        . 'ck.querySelector("span").textContent=f.dataset.confirmCheck||"";ok.disabled=!!f.dataset.confirmCheck;'
        . 'box.onchange=function(){ok.disabled=!box.checked};'
        . 'd.onclose=function(){if(d.returnValue==="ok"){f.dataset.confirmed="1";f.requestSubmit?f.requestSubmit():f.submit()}};'
        . 'd.showModal();(f.dataset.confirmCheck?box:ok).focus()}'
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
        . 'if(j.address&&j.address!==location.pathname){var old=location.pathname;history.replaceState(null,"",j.address);'
        // Every form on the page goes back to the new address, not only this one.
        . 'document.querySelectorAll("input[name=back]").forEach(function(b){if(b.value===old||b.value.indexOf(old+"?")===0)b.value=j.address+b.value.slice(old.length)})}'
        . 'if(j.heading){var h2=f.querySelector("h2");if(h2)(h2.querySelector(".ttl")||h2).textContent=j.heading;document.title=j.heading.replace(/^[^:]+: /,"")+" · LMG-smsBridge"}})'
        . '.catch(function(){show("Not saved — reload the page and try again","err")})})}'
        . 'f.addEventListener("change",save);f.addEventListener("input",function(e){var t=e.target.type;'
        . 'if(t==="text"||t==="number"||t==="search"){clearTimeout(timer);timer=setTimeout(save,900)}});'
        . 'f.addEventListener("submit",function(e){e.preventDefault();save()})});'
        . 'document.addEventListener("submit",function(e){var f=e.target;'
        . 'if(f.dataset.confirm&&!f.dataset.confirmed){e.preventDefault();askFirst(f);return}if(e.defaultPrevented)return;'
        . 'setTimeout(function(){Array.prototype.forEach.call(f.elements,function(b){if(b.tagName==="BUTTON")b.disabled=true})},0)});'
        . '</script></body></html>';
}

/**
 * A client's own page, after signing in with its username and password: its indicators, sending as
 * that client and its history, all on one page. Nothing of other clients, the phones or the settings.
 */
function portal(string $self, array $c, string $sub): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
            $_SESSION['flash'] = ['err', 'That page had expired, so nothing was done. Please try again.'];
            header("Location: $self");
            return;
        }
        $back = (string) ($_POST['back'] ?? '');
        switch ((string) ($_POST['action'] ?? '')) {
            case 'logout':
                $_SESSION = [];
                session_destroy();
                header("Location: $self");
                return;
            case 'text_days':
                $days = posted_text_days($_POST['days'] ?? '');
                q('UPDATE clients SET text_days = ? WHERE id = ?', [$days, $c['id']]);
                $_SESSION['flash'] = ['ok', 'Message text is now ' . text_days_label($days) . '.'];
                break;
            case 'send':
                [$numbers, $error] = validate_send([(string) ($_POST['to'] ?? '')], (string) ($_POST['text'] ?? ''));
                $error ??= opted_out((int) $c['id'], $numbers[0]) ? opt_out_error($numbers) : null;
                if ($error !== null) {
                    $_SESSION['flash'] = ['err', h($error)];
                } else {
                    $pin = ($_POST['pin'] ?? '') !== '' && val('SELECT id FROM devices WHERE id = ? AND active = 1', [(int) $_POST['pin']])
                        ? (int) $_POST['pin'] : null;
                    enqueue((int) $c['id'], $numbers[0], (string) $_POST['text'], '', '', '', 0, 'portal', $pin);
                    $_SESSION['flash'] = ['ok', 'Message queued.'];
                }
                break;
        }
        header('Location: ' . (str_starts_with($back, $self) ? $back : $self));
        return;
    }
    housekeeping();
    $parts = explode('/', trim($sub, '/'));
    if ($parts[0] === 'live' && count($parts) === 1) {
        session_write_close();
        if (!empty($_GET['conversation'])) {
            json_response(200, ['chat' => conversation_chat((string) (normalize_number((string) ($_GET['number'] ?? '')) ?? ''), $c)]);
            return;
        }
        [, $table] = portal_history($self, $c);
        [, $incoming] = portal_incoming($self, $c);
        json_response(200, ['stats' => portal_stats($self, $c), 'messages' => $table, 'incoming' => $incoming]);
        return;
    }
    if ($parts[0] === 'conversation' && count($parts) === 1) {
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        page('Conversation · LMG-smsBridge', conversation_page($self, $flash, $c, true));
        return;
    }
    if ($sub !== '' && $sub !== '/') {
        header("Location: $self");
        return;
    }
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    [$filters, $table, $query] = portal_history($self, $c);
    [$incomingCard, , $inQuery] = portal_incoming($self, $c);
    $stranded = isset(stranded_clients()[(int) $c['id']]);
    page($c['name'] . ' · LMG-smsBridge', '<header><h1>' . brand_mark() . 'LMG-smsBridge</h1><span class="hlinks">'
        . '<span class="muted">' . h($c['name']) . '</span>' . form($self, 'logout', 'Sign out', [], 'link') . '</span></header>'
        . flash_html($flash)
        . '<section class="stats five" data-live="stats" aria-label="Your messages">' . portal_stats($self, $c) . '</section>'
        . send_card($self, 'Send an SMS', 'cs', 'send', [], 'smsbridge.portal',
            'Sent as <b>' . h($c['name']) . '</b>: your limits, phones and message lifetime apply.'
            . ($stranded ? '<br><b class="warn">No phone can send your messages now: they wait in the queue until they expire.</b>' : ''), '')
        . '<section class="card" id="history"><div class="head"><h2>History</h2><span class="hlinks">'
        . '<small class="livestate" id="livestate" role="status"></small>'
        . '<button type="button" class="livetoggle" id="livetoggle" title="Live: the list updates by itself. Static: it stays as it is.">● Live</button>'
        . '</span></div>' . $filters . '<div data-live="messages">' . $table . '</div></section>'
        . $incomingCard . portal_optouts($c)
        . portal_settings($self, $c) . fold_js()
        . live_js("$self/live" . (($query + $inQuery) ? '?' . http_build_query($query + $inQuery) : '')));
}

/** The client's history: [filter form, table with the count and pages, query of the current filters]. */
function portal_history(string $self, array $c): array
{
    $f = [
        'status' => (string) ($_GET['status'] ?? ''),
        'to' => trim((string) ($_GET['to'] ?? '')),
        'from' => (string) ($_GET['from'] ?? ''),
        'until' => (string) ($_GET['until'] ?? ''),
    ];
    $where = ['m.client_id = ?'];
    $params = [(int) $c['id']];
    if (isset(STATUS_LABELS[$f['status']]) || isset(PORTAL_GROUPS[$f['status']])) {
        $in = PORTAL_GROUPS[$f['status']][1] ?? [$f['status']];
        $where[] = 'm.status IN (' . implode(', ', array_fill(0, count($in), '?')) . ')';
        array_push($params, ...$in);
    }
    if ($f['to'] !== '') {
        $where[] = 'm.to_number LIKE ?';
        $params[] = '%' . preg_replace('/[^0-9+]/', '', $f['to']) . '%';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['from'])) {
        $where[] = 'm.created_at >= ?';
        $params[] = strtotime($f['from'] . ' 00:00:00');
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['until'])) {
        $where[] = 'm.created_at < ?';
        $params[] = strtotime($f['until'] . ' 00:00:00 +1 day');
    }
    $sqlWhere = ' WHERE ' . implode(' AND ', $where);
    $total = (int) val('SELECT COUNT(*) FROM messages m' . $sqlWhere, $params);
    $per = 50;
    $pages = max(1, (int) ceil($total / $per));
    $page = min(max(1, (int) ($_GET['page'] ?? 1)), $pages);
    $rows = q('SELECT m.* FROM messages m' . $sqlWhere . ' ORDER BY m.id DESC LIMIT ' . $per
        . ' OFFSET ' . (($page - 1) * $per), $params)->fetchAll();

    $query = array_filter($f, fn($v) => $v !== '');
    $status = '<option value="">All statuses</option>';
    foreach (array_map(fn($g) => $g[0], PORTAL_GROUPS) + STATUS_LABELS as $k => $label) {
        $status .= '<option value="' . h($k) . '"' . ($k === $f['status'] ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    $filters = '<form method="get" action="' . h($self) . '#history" class="filters">'
        . '<label>Status<select name="status">' . $status . '</select></label>'
        . '<label>Number<input name="to" value="' . h($f['to']) . '" placeholder="+1…"></label>'
        . '<label>From<input type="date" name="from" value="' . h($f['from']) . '"></label>'
        . '<label>Until<input type="date" name="until" value="' . h($f['until']) . '"></label>'
        . '<div class="fbtn"><button>Filter</button><a href="' . h($self) . '#history">Clear</a></div></form>';
    $table = '<p class="muted">' . $total . ' message' . ($total === 1 ? '' : 's')
        . ($total > $per ? " · page $page of $pages" : '')
        . ' · text kept as each client chose, encrypted · messages kept for '
        . (int) config()['retention_days'] . ' days, or as long as their text</p>' . messages_table($self, $rows, true, true);
    if ($pages > 1) {
        $link = fn(int $p, string $label) => '<a href="' . h($self . '?' . http_build_query($query + ['page' => $p])) . '#history">'
            . $label . '</a>';
        $table .= '<nav class="pager">' . ($page > 1 ? $link($page - 1, '← Newer') : '<span></span>')
            . ($page < $pages ? $link($page + 1, 'Older →') : '<span></span>') . '</nav>';
    }
    return [$filters, $table, $query + ($page > 1 ? ['page' => $page] : [])];
}

/**
 * The client sent its password in the URL (Kannel GET) in the last 30 days: logs of the web server or of a
 * proxy may keep it. '' otherwise.
 */
function kannel_get_warning(array $c, bool $portal): string
{
    $at = $c['kannel_get_at'] ?? null;
    if ($at === null || (int) $at < time() - 30 * 86400) {
        return '';
    }
    return '<p class="warn">' . ($portal ? 'Your application' : 'This client') . ' sends its password in the URL '
        . '(Kannel interface with <code>GET</code>, last ' . h(when($at)) . '), where web server logs may keep it. '
        . 'Send the same parameters with <code>POST</code>, or the username and password with HTTP Basic.</p>';
}

/** What a client needs to set up its application: addresses, username, limits. The password is never shown. */
function portal_settings(string $self, array $c): string
{
    $url = base_url(substr($self, 0, -strlen('/admin')));
    $cfg = config();
    $dcc = preg_replace('/\D/', '', (string) $cfg['default_country_code']);
    $row = fn(string $label, string $value, string $note = '', bool $copy = true) => '<tr><th>' . h($label) . '</th><td>'
        . ($copy ? '<code>' . h($value) . '</code> <button type="button" class="copy" data-v="' . h($value)
            . '" onclick="copyText(this.dataset.v,this)">Copy</button>' : $value)
        . ($note !== '' ? '<small class="sub">' . $note . '</small>' : '') . '</td></tr>';
    return '<section class="card" id="settings"><details class="fold" data-fold="portal.settings" open><summary><h2>Gateway settings</h2></summary>'
        . '<p class="muted">What your application needs to send SMS through this gateway. The '
        . '<a href="' . h(substr($self, 0, -strlen('/admin')) . '/docs') . '">integration guide</a> has examples in several languages.</p>'
        . kannel_get_warning($c, true)
        . '<div class="tw"><table class="settings">'
        . $row('Server address', $url)
        . $row('Username', $c['username'])
        . $row('Password', 'the one the administrator gave you', 'not shown here; if it is lost, ask the administrator to reset it', false)
        . $row('JSON API', $url . '/api/v1/messages', '<code>POST</code> with HTTP Basic authentication; the answer has the message id')
        . $row('Message status', $url . '/api/v1/messages/{id}', '<code>GET</code>, or give a <code>callback_url</code> when sending')
        . $row('Kannel interface', $url . '/cgi-bin/sendsms', '<code>username</code>, <code>password</code>, <code>to</code>, '
            . '<code>text</code> — send them with <code>POST</code> (or the username and password with HTTP Basic); '
            . '<code>dlr-url</code> for delivery reports')
        . $row('Numbers', $dcc !== '' ? "Without + or 00, a number gets +$dcc in front." : 'Use the international format: + and the country code first.', '', false)
        . $row('Text', 'Up to ' . (int) $cfg['max_text_length'] . ' characters; long texts go as several SMS.', '', false)
        . $row('Your limits', limits_summary($c, false), 'set by the administrator; messages over a limit wait in the queue', false)
        . $row('Incoming: pull', $url . '/api/v1/inbound?after={seq}', '<code>GET</code> with HTTP Basic; then <code>POST</code> the ids to '
            . '<code>' . h($url) . '/api/v1/inbound/ack</code>' . ((int) $c['in_pull'] ? '' : ' — <b>not switched on for you</b>: ask the administrator'))
        . $row('Incoming: webhook', $c['in_webhook_url'] !== '' ? h($c['in_webhook_url']) . '<small class="sub">'
            . ($c['in_webhook_secret'] !== '' ? 'signed: check <code>X-Smsbridge-Signature</code> with the secret the administrator gave you'
                : 'not signed') . '</small>' : 'none — the administrator sets it', '', false)
        . ($c['in_kannel_url'] !== '' ? $row('Incoming: Kannel style', h($c['in_kannel_url']), '', false) : '')
        . $row('Message text', '<form method="post" action="' . h($self) . '" class="inline textdays">' . csrf_field()
            . '<input type="hidden" name="action" value="text_days"><input type="hidden" name="back" value="' . h($self) . '#settings">'
            . 'Keep for <input type="number" name="days" min="0" placeholder="ever" value="' . ((int) $c['text_days'] < 0 ? '' : (int) $c['text_days'])
            . '" aria-label="Days"> days <button class="plain">Save</button></form>',
            'sent and received; stored encrypted on the server; now ' . text_days_label((int) $c['text_days'])
            . '; empty = for ever, 0 = erased as soon as a message is final', false)
        . $row('Message lifetime', (int) $c['ttl_seconds'] > 0 ? 'A message not sent within ' . duration((int) $c['ttl_seconds'])
            . ' expires.' : 'Messages wait until they are sent; they do not expire.', '', false)
        . '</table></div></details></section>';
}

/** Status groups of the client's history, as its indicators count them. */
const PORTAL_GROUPS = ['waiting' => ['waiting (queued or on phone)', ['queued', 'leased', 'uncertain']],
    'problem' => ['not delivered (failed, expired or not delivered)', ['failed', 'expired', 'undelivered']]];

/**
 * The client's indicators, one row: waiting, sent, delivered, not delivered, received. Each opens the
 * history (or the incoming messages) with that filter.
 */
function portal_stats(string $self, array $c): string
{
    $n = [];
    foreach (q('SELECT status, COUNT(*) AS n FROM messages WHERE client_id = ? GROUP BY status', [$c['id']])->fetchAll() as $r) {
        $n[$r['status']] = (int) $r['n'];
    }
    $sum = fn(array $states) => array_sum(array_map(fn($s) => $n[$s] ?? 0, $states));
    $received = (int) val("SELECT COUNT(*) FROM inbound_messages WHERE client_id = ? AND kind IN ('reply', 'opt_out', 'opt_in')", [$c['id']]);
    $cell = fn(int $v, string $label, string $href) => '<a href="' . h($href) . '"><b>' . $v . '</b><span>' . $label . '</span></a>';
    return $cell($sum(PORTAL_GROUPS['waiting'][1]), 'Waiting', "$self?status=waiting#history")
        . $cell($n['sent'] ?? 0, 'Sent', "$self?status=sent#history")
        . $cell($n['delivered'] ?? 0, 'Delivered', "$self?status=delivered#history")
        . $cell($sum(PORTAL_GROUPS['problem'][1]), 'Not delivered', "$self?status=problem#history")
        . $cell($received, 'Received', "$self#incoming");
}
