<?php
// lg-smsbridge — administration page: phones, clients, queue and a test send.

declare(strict_types=1);

namespace SmsBridge;

function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function when(?int $t): string
{
    if ($t === null) {
        return '—';
    }
    $ago = time() - $t;
    if ($ago < 60) {
        return "há {$ago} s";
    }
    if ($ago < 3600) {
        return 'há ' . intdiv($ago, 60) . ' min';
    }
    return date('d/m H:i', $t);
}

function admin(string $base): void
{
    session_name('smsbridge');
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict',
        'secure' => ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off', 'path' => $base . '/admin']);
    session_start();
    header('X-Frame-Options: DENY');
    header('Cache-Control: no-store');
    $self = $base . '/admin';

    if (empty($_SESSION['admin'])) {
        $error = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $hash = config()['admin_password_hash'];
            if ($hash !== '' && password_verify((string) ($_POST['password'] ?? ''), $hash)) {
                session_regenerate_id(true);
                $_SESSION['admin'] = true;
                $_SESSION['csrf'] = bin2hex(random_bytes(16));
                header("Location: $self");
                return;
            }
            sleep(1);
            $error = $hash === '' ? 'Falta definir admin_password_hash na configuração.' : 'Palavra-passe errada.';
        }
        page('Entrar · LG-smsBridge', '<form method="post" class="card narrow"><h2>LG-smsBridge</h2>'
            . ($error ? '<p class="errtxt">' . h($error) . '</p>' : '')
            . '<label>Palavra-passe<input type="password" name="password" autofocus required></label>'
            . '<button>Entrar</button></form>');
        return;
    }

    ensure_schema();
    $flash = [];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
            http_response_code(400);
            exit('Pedido inválido.');
        }
        $flash = admin_action((string) ($_POST['action'] ?? ''));
        if ($flash === null) {
            header("Location: $self");
            return;
        }
    }
    housekeeping();
    page('LG-smsBridge', dashboard($self, $flash));
}

/** Runs a form action. Returns messages to show, or null to redirect. */
function admin_action(string $action): ?array
{
    $id = (int) ($_POST['id'] ?? 0);
    switch ($action) {
        case 'logout':
            $_SESSION = [];
            session_destroy();
            return null;
        case 'pair':
            return ['ok', 'Código de emparelhamento (válido 15 minutos, uma só utilização): <code class="big">'
                . h(new_pairing_code()) . '</code>'];
        case 'device_toggle':
            q('UPDATE devices SET active = 1 - active WHERE id = ?', [$id]);
            return null;
        case 'device_delete':
            q("UPDATE messages SET status = 'queued', device_id = NULL, lease_until = NULL
               WHERE device_id = ? AND status = 'leased'", [$id]);
            q('DELETE FROM devices WHERE id = ?', [$id]);
            return null;
        case 'client_add':
            $user = strtolower(trim((string) ($_POST['username'] ?? '')));
            if (!preg_match('/^[a-z0-9._-]{3,64}$/', $user)) {
                return ['err', 'Utilizador inválido (3–64 caracteres: letras, números, . _ -).'];
            }
            if (val('SELECT COUNT(*) FROM clients WHERE username = ?', [$user])) {
                return ['err', 'Esse utilizador já existe.'];
            }
            $pass = bin2hex(random_bytes(16));
            q('INSERT INTO clients (name, username, password_hash, created_at) VALUES (?, ?, ?, ?)',
                [trim((string) ($_POST['name'] ?? '')) ?: $user, $user, password_hash($pass, PASSWORD_DEFAULT), time()]);
            return ['ok', 'Cliente criado. Utilizador <code>' . h($user) . '</code>, palavra-passe <code>'
                . h($pass) . '</code> — guarde-a agora, não volta a ser mostrada.'];
        case 'client_reset':
            $pass = bin2hex(random_bytes(16));
            q('UPDATE clients SET password_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $id]);
            return ['ok', 'Nova palavra-passe: <code>' . h($pass) . '</code> — guarde-a agora.'];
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
                return ['err', 'Crie primeiro um cliente.'];
            }
            enqueue((int) $client['id'], $numbers[0], (string) $_POST['text'], 'admin', '', '', 0);
            return ['ok', 'Mensagem de teste na fila.'];
        case 'cancel':
            $m = row("SELECT * FROM messages WHERE id = ? AND status IN ('queued', 'leased')", [$id]);
            if ($m !== null) {
                set_status($m, 'failed', 'cancelled by the administrator');
            }
            return null;
    }
    return ['err', 'Ação desconhecida.'];
}

function form(string $self, string $action, string $label, array $hidden = [], string $class = ''): string
{
    $f = '<form method="post" action="' . h($self) . '" class="inline"><input type="hidden" name="csrf" value="'
        . h($_SESSION['csrf']) . '"><input type="hidden" name="action" value="' . h($action) . '">';
    foreach ($hidden as $k => $v) {
        $f .= '<input type="hidden" name="' . h($k) . '" value="' . h((string) $v) . '">';
    }
    return $f . '<button class="' . h($class) . '">' . h($label) . '</button></form>';
}

function dashboard(string $self, array $flash): string
{
    $csrf = '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
    $html = '<header><h1>LG-smsBridge</h1>' . form($self, 'logout', 'Sair', [], 'link') . '</header>';
    if ($flash) {
        $html .= '<p class="' . $flash[0] . '">' . $flash[1] . '</p>';
    }

    $counts = [];
    foreach (q('SELECT status, COUNT(*) AS n FROM messages GROUP BY status')->fetchAll() as $r) {
        $counts[$r['status']] = (int) $r['n'];
    }
    $html .= '<section class="stats">';
    foreach (['queued' => 'Na fila', 'leased' => 'No telemóvel', 'sent' => 'Enviadas', 'delivered' => 'Entregues',
                 'failed' => 'Falhadas', 'expired' => 'Expiradas'] as $k => $label) {
        $html .= '<div><b>' . ($counts[$k] ?? 0) . '</b><span>' . $label . '</span></div>';
    }
    $html .= '</section>';

    // Phones
    $html .= '<section class="card"><h2>Telemóveis</h2><div class="tw"><table><tr><th>Nome</th><th>Último contacto</th>'
        . '<th>Estado</th><th>App</th><th>24 h</th><th></th></tr>';
    $poll = config()['poll_seconds'];
    foreach (q('SELECT * FROM devices ORDER BY id')->fetchAll() as $d) {
        $seen = $d['last_seen_at'] === null ? null : (int) $d['last_seen_at'];
        $online = $seen !== null && time() - $seen < max(60, $poll * 6);
        $sent = val('SELECT COUNT(*) FROM messages WHERE device_id = ? AND sent_at > ?', [$d['id'], time() - 86400]);
        $html .= '<tr><td>' . h($d['name']) . '</td><td><span class="dot ' . ($online ? 'on' : 'off') . '"></span>'
            . when($seen) . '</td><td>' . h($d['info']) . '</td><td>' . h($d['app_version']) . '</td><td>'
            . $sent . '/' . config()['daily_cap'] . '</td><td class="actions">'
            . form($self, 'device_toggle', $d['active'] ? 'Suspender' : 'Reativar', ['id' => $d['id']])
            . form($self, 'device_delete', 'Remover', ['id' => $d['id']], 'danger') . '</td></tr>';
    }
    $html .= '</table></div>' . form($self, 'pair', 'Emparelhar um telemóvel') . '</section>';

    // Clients
    $html .= '<section class="card"><h2>Clientes</h2><div class="tw"><table><tr><th>Nome</th><th>Utilizador</th><th>Estado</th><th></th></tr>';
    foreach (q('SELECT * FROM clients ORDER BY id')->fetchAll() as $c) {
        $html .= '<tr><td>' . h($c['name']) . '</td><td><code>' . h($c['username']) . '</code></td><td>'
            . ($c['active'] ? 'ativo' : 'suspenso') . '</td><td class="actions">'
            . form($self, 'client_reset', 'Nova palavra-passe', ['id' => $c['id']])
            . form($self, 'client_toggle', $c['active'] ? 'Suspender' : 'Reativar', ['id' => $c['id']]) . '</td></tr>';
    }
    $html .= '</table></div><form method="post" class="row">' . $csrf . '<input type="hidden" name="action" value="client_add">'
        . '<input name="name" placeholder="Nome (ex.: My app)"><input name="username" placeholder="utilizador" required>'
        . '<button>Criar cliente</button></form></section>';

    // Test
    $html .= '<section class="card"><h2>Enviar teste</h2><form method="post" class="row">' . $csrf
        . '<input type="hidden" name="action" value="test"><input name="to" placeholder="+351…" required>'
        . '<input name="text" placeholder="Texto" value="Teste lg-smsbridge" required><button>Pôr na fila</button></form></section>';

    // Messages
    $html .= '<section class="card"><h2>Últimas mensagens</h2><div class="tw"><table><tr><th>Criada</th><th>Para</th><th>Cliente</th>'
        . '<th>Partes</th><th>Estado</th><th>Tent.</th><th>Erro</th><th></th></tr>';
    $labels = ['queued' => 'na fila', 'leased' => 'no telemóvel', 'sent' => 'enviada', 'delivered' => 'entregue',
        'undelivered' => 'não entregue', 'failed' => 'falhou', 'expired' => 'expirou'];
    foreach (q('SELECT m.*, c.username FROM messages m LEFT JOIN clients c ON c.id = m.client_id
                ORDER BY m.id DESC LIMIT 50')->fetchAll() as $m) {
        $html .= '<tr><td>' . when((int) $m['created_at']) . '</td><td>' . h($m['to_number']) . '</td><td>'
            . h($m['username']) . '</td><td>' . (int) $m['parts'] . '</td><td><span class="st ' . h($m['status']) . '">'
            . h($labels[$m['status']] ?? $m['status']) . '</span></td><td>' . (int) $m['attempts'] . '</td><td class="errtxt">'
            . str_replace('_', '_<wbr>', h($m['error'])) . '</td><td>'
            . (in_array($m['status'], ['queued', 'leased'], true) ? form($self, 'cancel', 'Cancelar', ['id' => $m['id']], 'link') : '')
            . '</td></tr>';
    }
    return $html . '</table></div></section>';
}

function page(string $title, string $body): void
{
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="pt"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . h($title) . '</title><style>'
        . ':root{--fg:#1d2430;--mut:#667085;--bd:#e4e7ec;--bg:#f6f7f9;--ac:#2554c7;--ok:#127a3e;--err:#b42318}'
        . '*{box-sizing:border-box}body{margin:0;font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif;color:var(--fg);background:var(--bg)}'
        . 'main{max-width:1000px;margin:0 auto;padding:24px 16px}header{display:flex;justify-content:space-between;align-items:center}'
        . 'h1{font-size:20px;margin:0}h2{font-size:16px;margin:0 0 12px}.card{background:#fff;border:1px solid var(--bd);border-radius:10px;padding:16px;margin:16px 0}'
        . '.narrow{max-width:360px;margin:15vh auto}table{width:100%;border-collapse:collapse;margin-bottom:12px;font-size:14px}'
        . 'th,td{text-align:left;padding:6px 8px;border-bottom:1px solid var(--bd);vertical-align:middle}th{white-space:nowrap}.tw{overflow-x:auto;margin-bottom:12px}.tw table{margin:0}td.nowrap{white-space:nowrap;overflow-wrap:normal}td.errtxt{font-size:12px;color:var(--mut);min-width:14ch;overflow-wrap:anywhere}th{color:var(--mut);font-weight:500}'
        . 'input{font:inherit;padding:7px 10px;border:1px solid var(--bd);border-radius:6px;min-width:0}label{display:grid;gap:4px;margin-bottom:12px}'
        . 'button{font:inherit;padding:7px 14px;border:0;border-radius:6px;background:var(--ac);color:#fff;cursor:pointer}'
        . 'button.danger{background:var(--err)}button.link{background:none;color:var(--ac);padding:0}form.inline{display:inline}'
        . '.actions form{display:inline-block;margin:2px 0}.actions form+form{margin-left:6px}.actions button{padding:4px 10px;font-size:13px}'
        . '.row{display:flex;gap:8px;flex-wrap:wrap}.row input{flex:1}.ok,.err{padding:10px 14px;border-radius:8px}'
        . '.ok{background:#e7f6ec;color:var(--ok)}.err{background:#fdecea;color:var(--err)}code.big{font-size:22px;letter-spacing:2px}'
        . '.stats{display:grid;grid-template-columns:repeat(6,1fr);gap:8px;margin-top:16px}.stats div{background:#fff;border:1px solid var(--bd);border-radius:10px;padding:10px;text-align:center}'
        . '.stats b{display:block;font-size:22px}.stats span{color:var(--mut);font-size:13px}'
        . '.dot{display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:6px}.dot.on{background:var(--ok)}.dot.off{background:#c4c9d2}'
        . '.st{padding:2px 8px;border-radius:10px;font-size:12px;background:#eef0f3}.st.delivered,.st.sent{background:#e7f6ec;color:var(--ok)}'
        . '.st.failed,.st.expired,.st.undelivered{background:#fdecea;color:var(--err)}.st.leased{background:#e8eefc;color:var(--ac)}'
        . '@media(max-width:700px){.stats{grid-template-columns:repeat(3,1fr)}th,td{padding:6px 4px}.card{padding:14px 12px}}'
        . '</style></head><body><main>' . $body . '</main></body></html>';
}
