<?php
// lmg-smsbridge — pages for incoming SMS: the admin Inbox, conversations, the client's "Incoming messages"
// card, the phone's "SIM messages" card and the client's own view. See docs/inbound-sms.md.

declare(strict_types=1);

namespace SmsBridge;

/** Words that make an operator message worth a look (credit, balance, expiry). */
const SIM_ALERT_WORDS = '/\b(saldo|cr[eé]dito|credit|balance|expira\w*|expires?|expired|carregamento|top[- ]?up)\b/iu';

function inbound_chip(string $kind): string
{
    $class = ['reply' => 'sent', 'unassigned' => 'paused', 'opt_out' => 'failed', 'opt_in' => 'sent', 'sim' => 'queued'][$kind] ?? '';
    return '<span class="st ' . $class . '">' . h(INBOUND_KINDS[$kind] ?? $kind) . '</span>';
}

function delivery_chip(array $m): string
{
    $s = $m['delivery_status'];
    $class = ['delivered' => 'delivered', 'failed' => 'failed', 'retrying' => 'paused', 'pending' => 'leased', 'waiting' => 'leased'][$s] ?? '';
    return $m['client_id'] === null ? '—' : '<span class="st ' . $class . '">' . h(DELIVERY_LABELS[$s] ?? $s) . '</span>'
        . ($m['last_error'] !== '' && $s !== 'delivered' ? '<small class="sub">' . h($m['last_error']) . '</small>' : '');
}

/**
 * For a message linked to no client: the clients sharing that phone that wrote to the number ("—" if
 * none). A STOP from such a number opted out of all of them.
 */
function shared_hint(array $m): string
{
    if ($m['device_id'] === null || !in_array($m['kind'], ['unassigned', 'opt_out'], true)) {
        return '—';
    }
    $ids = link_candidates((int) $m['device_id'], (string) $m['sender'], (int) $m['created_at']);
    if (count($ids) < 2) {
        return '—';
    }
    $names = array_map(fn($id) => (string) (val('SELECT username FROM clients WHERE id = ?', [$id]) ?? '?'), $ids);
    return '<small class="sub" title="This phone sent to that number for several clients">'
        . ($m['kind'] === 'opt_out' ? 'opted out of ' : 'one of ') . h(implode(', ', $names)) . '</small>';
}

function inbound_text(array $m, bool $alerts = false): string
{
    $plain = unseal($m['text']);
    if ($plain === null) {
        return '<i class="muted">' . ($m['text'] === null ? 'erased' : 'unreadable') . '</i>';
    }
    $t = h($plain);
    return $alerts ? (string) preg_replace(SIM_ALERT_WORDS, '<mark>$0</mark>', $t) : $t;
}

function conversation_url(string $self, string $number, ?string $username = null): string
{
    return $self . '/conversation?' . http_build_query(array_filter(['client' => $username, 'number' => $number]));
}

/**
 * Incoming messages as a table. $mode: 'admin' (everything, with actions), 'portal' (one client's, no
 * phone), 'sim' (a phone's SIM messages).
 */
function inbound_table(string $self, array $rows, string $mode): string
{
    $admin = $mode === 'admin';
    // The text goes on a line under the row, across all columns ("Text: …").
    $cols = 2 + ($admin ? 3 : 0) + ($mode !== 'sim' ? 2 : 0);
    $html = '<div class="tw"><table><tr><th>Received</th><th>From</th>'
        . ($admin ? '<th>Client</th><th class="opt">Phone</th>' : '')
        . ($mode !== 'sim' ? '<th>Kind</th><th>Delivery</th>' : '') . ($admin ? '<th></th>' : '') . '</tr>';
    if (!$rows) {
        $html .= '<tr><td colspan="' . $cols . '" class="empty">No messages.</td></tr>';
    }
    $clients = $admin ? array_column(q('SELECT id, name FROM clients ORDER BY LOWER(name), id')->fetchAll(), 'name', 'id') : [];
    foreach ($rows as $m) {
        $from = $mode === 'sim' ? h($m['sender']) : h(mask_number($m['sender']));
        if ($mode !== 'sim' && ($m['client_id'] !== null || ($admin && admin_reply($m))) && str_starts_with($m['sender'], '+')) {
            $from = '<a href="' . h(conversation_url($self, $m['sender'], $admin ? ($m['username'] ?? null) : null)) . '">' . $from . '</a>';
        }
        $html .= '<tr class="hasspan"><td class="nowrap" title="' . date('Y-m-d H:i:s', (int) $m['received_at']) . '">'
            . date_cell($m['received_at']) . '</td><td class="nowrap">' . $from . '</td>';
        if ($admin) {
            $phone = ($m['device_alias'] ?? '') !== '' ? $m['device_alias'] : ($m['device'] ?? '—');
            $html .= '<td>' . (admin_reply($m) ? '<i class="muted">admin</i>' : ($m['client_id'] === null ? shared_hint($m) : ($m['username'] !== null ? h($m['username']) : '<i class="muted">deleted client</i>')))
                . '</td><td class="opt">' . h($phone) . '</td>';
        }
        if ($mode !== 'sim') {
            $html .= '<td>' . inbound_chip($m['kind']) . '</td><td>' . delivery_chip($m) . '</td>';
        }
        if ($admin) {
            $html .= '<td class="actions"><div class="rowacts">';
            if (($m['kind'] === 'unassigned' || admin_reply($m)) && $clients) {
                $opts = '';
                foreach ($clients as $id => $name) {
                    $opts .= '<option value="' . (int) $id . '">' . h($name) . '</option>';
                }
                $html .= '<form method="post" action="' . h($self) . '" class="inline assign">' . csrf_field()
                    . '<input type="hidden" name="action" value="inbound_assign"><input type="hidden" name="id" value="' . (int) $m['id'] . '">'
                    . '<input type="hidden" name="back" value="' . h($_SERVER['REQUEST_URI'] ?? $self) . '">'
                    . '<select name="client_id" aria-label="Client">' . $opts . '</select><button>Assign</button></form>';
            }
            if (in_array($m['delivery_status'], ['failed', 'retrying'], true)) {
                $html .= form($self, 'inbound_retry', 'Retry now', ['id' => $m['id']], 'link');
            }
            if (in_array($m['kind'], ['unassigned', 'sim'], true) || admin_reply($m)) {
                $html .= form($self, 'inbound_delete', 'Delete', ['id' => $m['id']], 'danger');
            }
            $html .= '</div></td>';
        }
        $html .= '</tr>' . span_row($cols, [['Text', '<span class="intext">' . inbound_text($m, $mode === 'sim') . '</span>']]);
    }
    return $html . '</table></div>';
}

/** Filters of the Inbox (admin) or of a client's Incoming card (portal). Returns [where, params, filters]. */
function inbound_filters(bool $admin): array
{
    $f = [
        'kind' => (string) ($_GET['kind'] ?? ''),
        'delivery' => (string) ($_GET['delivery'] ?? ''),
        'from_number' => trim((string) ($_GET['from_number'] ?? '')),
        'client' => $admin ? strtolower(trim((string) ($_GET['client'] ?? ''))) : '',
        'phone' => $admin ? trim((string) ($_GET['phone'] ?? '')) : '',
        'rfrom' => (string) ($_GET['rfrom'] ?? ''),
        'runtil' => (string) ($_GET['runtil'] ?? ''),
    ];
    $where = [];
    $params = [];
    if (isset(INBOUND_KINDS[$f['kind']])) {
        $where[] = 'i.kind = ?';
        $params[] = $f['kind'];
    }
    if (isset(DELIVERY_LABELS[$f['delivery']])) {
        $where[] = 'i.delivery_status = ?';
        $params[] = $f['delivery'];
    }
    if ($f['from_number'] !== '') {
        $where[] = 'i.sender LIKE ?';
        $params[] = '%' . preg_replace('/[^0-9A-Za-z+]/', '', $f['from_number']) . '%';
    }
    if ($f['client'] !== '') {
        $where[] = 'i.client_id = (SELECT id FROM clients WHERE username = ?)';
        $params[] = $f['client'];
    }
    if ($f['phone'] !== '') {
        $where[] = 'i.device_id = (SELECT id FROM devices WHERE slug = ?)';
        $params[] = $f['phone'];
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['rfrom'])) {
        $where[] = 'i.received_at >= ?';
        $params[] = strtotime($f['rfrom'] . ' 00:00:00');
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['runtil'])) {
        $where[] = 'i.received_at < ?';
        $params[] = strtotime($f['runtil'] . ' 00:00:00 +1 day');
    }
    return [$where, $params, $f];
}

/**
 * The filtered, paged list: [filter form, table with count and pager, current query].
 * $baseWhere limits it (a client's own messages on its page).
 */
function inbound_list(string $self, string $here, bool $admin, array $baseWhere = [], array $baseParams = [], string $anchor = ''): array
{
    [$where, $params, $f] = inbound_filters($admin);
    $where = array_merge($baseWhere, $where);
    $params = array_merge($baseParams, $params);
    $sqlWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $total = (int) val('SELECT COUNT(*) FROM inbound_messages i' . $sqlWhere, $params);
    $per = 50;
    $pages = max(1, (int) ceil($total / $per));
    $page = min(max(1, (int) ($_GET['ipage'] ?? 1)), $pages);
    $rows = q('SELECT i.*, c.username, d.name AS device, d.alias AS device_alias FROM inbound_messages i
               LEFT JOIN clients c ON c.id = i.client_id LEFT JOIN devices d ON d.id = i.device_id' . $sqlWhere
        . ' ORDER BY i.id DESC LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per), $params)->fetchAll();

    $opt = fn(string $v, string $label, string $cur) => '<option value="' . h($v) . '"' . ($v === $cur ? ' selected' : '') . '>' . h($label) . '</option>';
    $kinds = $opt('', 'All kinds', $f['kind']);
    foreach ($admin ? INBOUND_KINDS : array_intersect_key(INBOUND_KINDS, ['reply' => 1, 'opt_out' => 1, 'opt_in' => 1]) as $k => $l) {
        $kinds .= $opt($k, $l, $f['kind']);
    }
    $deliveries = $opt('', 'Any delivery', $f['delivery']);
    foreach (DELIVERY_LABELS as $k => $l) {
        $deliveries .= $opt($k, $l, $f['delivery']);
    }
    $form = '<form method="get" action="' . h($here . $anchor) . '" class="filters">'
        . '<label>Kind<select name="kind">' . $kinds . '</select></label>'
        . '<label>Delivery<select name="delivery">' . $deliveries . '</select></label>'
        . '<label>From<input name="from_number" value="' . h($f['from_number']) . '" placeholder="+1…"></label>';
    if ($admin) {
        $clients = $opt('', 'All clients', $f['client']);
        foreach (q('SELECT username, name FROM clients ORDER BY LOWER(name), id')->fetchAll() as $c) {
            $clients .= $opt($c['username'], $c['name'], $f['client']);
        }
        $phones = $opt('', 'All phones', $f['phone']);
        foreach (q("SELECT * FROM devices ORDER BY LOWER(CASE WHEN alias <> '' THEN alias ELSE name END), id")->fetchAll() as $d) {
            $phones .= $opt((string) $d['slug'], device_label($d), $f['phone']);
        }
        $form .= '<label>Client<select name="client">' . $clients . '</select></label>'
            . '<label>Phone<select name="phone">' . $phones . '</select></label>';
    }
    $form .= '<label>Received from<input type="date" name="rfrom" value="' . h($f['rfrom']) . '"></label>'
        . '<label>Until<input type="date" name="runtil" value="' . h($f['runtil']) . '"></label>'
        . '<div class="fbtn"><button>Filter</button><a href="' . h($here . $anchor) . '">Clear</a></div></form>';

    $query = array_filter($f, fn($v) => $v !== '');
    $table = '<p class="muted">' . $total . ' message' . ($total === 1 ? '' : 's') . ($total > $per ? " · page $page of $pages" : '')
        . ' · text stored encrypted, kept as long as each client chose (unassigned: '
        . (int) config()['inbound_unassigned_days'] . ' days)</p>' . inbound_table($self, $rows, $admin ? 'admin' : 'portal');
    if ($pages > 1) {
        $link = fn(int $p, string $label) => '<a href="' . h($here . '?' . http_build_query($query + ['ipage' => $p]) . $anchor) . '">' . $label . '</a>';
        $table .= '<nav class="pager">' . ($page > 1 ? $link($page - 1, '← Newer') : '<span></span>')
            . ($page < $pages ? $link($page + 1, 'Older →') : '<span></span>') . '</nav>';
    }
    return [$form, $table, $query + ($page > 1 ? ['ipage' => $page] : [])];
}

/** The admin Inbox: every incoming message, with filters, assignment of unassigned ones and retries. */
function inbox_page(string $self, ?array $flash): string
{
    [$form, $table, $query] = inbound_list($self, "$self/inbox", true);
    $counts = inbound_counts();
    return '<header><h1>' . brand_mark() . 'LMG-smsBridge</h1><a href="' . h($self) . '">← Dashboard</a></header>' . flash_html($flash)
        . '<section class="card"><div class="head"><h2>Inbox <small>' . $counts . '</small></h2><span class="hlinks">'
        . '<small class="livestate" id="livestate" role="status"></small>'
        . '<button type="button" class="livetoggle" id="livetoggle" title="Live: the list updates by itself. Static: it stays as it is.">● Live</button>'
        . '</span></div>' . $form . '<div data-live="inbox">' . $table . '</div>'
        . '<p class="muted">Unassigned messages answer no message of a client (or one sent from this page): they are deleted after '
        . (int) config()['inbound_unassigned_days'] . ' days. The gateway phone\'s own SMS app keeps its copy of every message.</p></section>'
        . live_js("$self/live?" . http_build_query(['inbox' => 1] + $query));
}

/** "3 today · 1 unassigned · 2 not delivered". */
function inbound_counts(): string
{
    $today = strtotime('today');
    $parts = [(int) val('SELECT COUNT(*) FROM inbound_messages WHERE received_at >= ?', [$today]) . ' today'];
    if ($n = (int) val("SELECT COUNT(*) FROM inbound_messages WHERE kind = 'unassigned'")) {
        $parts[] = $n . ' unassigned';
    }
    if ($n = (int) val("SELECT COUNT(*) FROM inbound_messages WHERE delivery_status = 'failed'")) {
        $parts[] = '<span class="warn">' . $n . ' not delivered</span>';
    }
    return implode(' · ', $parts);
}

/** Dashboard card: counters and the latest incoming messages. */
function inbox_card(string $self): string
{
    $rows = q('SELECT i.*, c.username, d.name AS device, d.alias AS device_alias FROM inbound_messages i
               LEFT JOIN clients c ON c.id = i.client_id LEFT JOIN devices d ON d.id = i.device_id
               ORDER BY i.id DESC LIMIT 5')->fetchAll();
    return '<section class="card"><details class="fold" data-fold="incoming" open><summary><h2>Incoming '
        . '<small data-live="inbox_sum">' . inbound_counts() . '</small></h2>'
        . '<span class="hlinks"><a href="' . h("$self/inbox") . '">Open the inbox →</a></span></summary>'
        . '<div data-live="inbox_latest">' . inbound_table($self, $rows, 'admin') . '</div></details></section>';
}

/**
 * Sent and received messages with one number, in time order. In the admin it is one client's (or the
 * admin's own, client 0); on a client's page always that client's.
 */
function conversation_page(string $self, ?array $flash, ?array $client, bool $portal): string
{
    $number = (string) (normalize_number((string) ($_GET['number'] ?? '')) ?? '');
    $back = $portal ? $self : "$self/inbox";
    $head = '<header><h1>' . brand_mark() . 'LMG-smsBridge</h1><a href="' . h($back) . '">← ' . ($portal ? 'Your page' : 'Inbox') . '</a></header>'
        . flash_html($flash);
    if ($number === '') {
        return $head . '<section class="card"><h2>Conversation</h2><p class="muted">No number given.</p></section>';
    }
    $live = "$self/live?" . http_build_query(array_filter(['conversation' => 1, 'client' => $client && !$portal ? $client['username'] : null,
        'number' => $number]));
    return $head . '<section class="card"><h2>Conversation with ' . h($number) . ($client && !$portal ? ' <small>' . h($client['name']) . '</small>' : '')
        . ' <small class="livestate" id="livestate" role="status"></small></h2><div class="chat" data-live="chat">'
        . conversation_chat($number, $client) . '</div>'
        . conversation_form($self, $number, $client, $portal)
        . '<p class="muted">Sent on the right, received on the left. Text is shown only while it is kept. New messages appear by themselves.</p></section>'
        . live_js($live) . '<script>(function(){var c=document.querySelector("[data-live=chat]"),n=c.children.length;'
        . 'new MutationObserver(function(){if(c.children.length>n){n=c.children.length;c.lastElementChild.scrollIntoView({block:"nearest",behavior:"smooth"})}})'
        . '.observe(c,{childList:true})})();</script>';
}

/** The messages of a conversation, oldest first (the part that updates by itself). */
function conversation_chat(string $number, ?array $client): string
{
    $cid = $client ? (int) $client['id'] : 0;
    $items = [];
    foreach (q('SELECT * FROM messages WHERE to_number = ? AND client_id = ? ORDER BY id DESC LIMIT 200', [$number, $cid])->fetchAll() as $m) {
        $items[] = [(int) ($m['sent_at'] ?? $m['created_at']), 'out', $m];
    }
    foreach (q('SELECT * FROM inbound_messages WHERE sender = ? AND ' . ($cid ? 'client_id = ?' : 'client_id IS NULL')
                 . ' ORDER BY id DESC LIMIT 200', $cid ? [$number, $cid] : [$number])->fetchAll() as $m) {
        $items[] = [(int) $m['received_at'], 'in', $m];
    }
    usort($items, fn($a, $b) => $a[0] <=> $b[0]);
    $list = '';
    foreach ($items as [$at, $dir, $m]) {
        $text = $dir === 'out' ? (($t = unseal($m['text'])) !== null ? h($t) : '<i class="muted">text not kept</i>') : inbound_text($m);
        $meta = date('Y-m-d H:i', $at) . ' · ' . ($dir === 'out'
            ? h(STATUS_LABELS[$m['status']] ?? $m['status']) . (($m['origin'] ?? '') === 'auto' ? ' · automatic reply' : '')
            : h(INBOUND_KINDS[$m['kind']] ?? $m['kind']));
        $list .= '<div class="bubble ' . $dir . '"><div>' . $text . '</div><small>' . $meta . '</small></div>';
    }
    return $list ?: '<p class="muted">No messages.</p>';
}

/**
 * The phone this conversation goes through: the one the person last wrote to, else the one that last
 * sent to them. A reply then comes from the number they know. Null = any phone.
 */
function conversation_phone(string $number, int $clientId): ?array
{
    $in = row('SELECT device_id, received_at AS at FROM inbound_messages WHERE sender = ? AND device_id IS NOT NULL AND '
        . ($clientId ? 'client_id = ?' : 'client_id IS NULL') . ' ORDER BY id DESC LIMIT 1', $clientId ? [$number, $clientId] : [$number]);
    $out = row('SELECT device_id, sent_at AS at FROM messages WHERE to_number = ? AND client_id = ? AND device_id IS NOT NULL
                ORDER BY sent_at DESC, id DESC LIMIT 1', [$number, $clientId]);
    $pick = $in && (!$out || (int) $in['at'] >= (int) $out['at']) ? $in : $out;
    return $pick ? row('SELECT * FROM devices WHERE id = ? AND active = 1', [$pick['device_id']]) : null;
}

/** Writing in a conversation: as that client (or as admin), to that number, through the same phone. */
function conversation_form(string $self, string $number, ?array $client, bool $portal): string
{
    $cid = $client ? (int) $client['id'] : 0;
    if (opted_out($cid, $number)) {
        return '<p class="warn">This number sent STOP: messages to it are refused until it sends '
            . h(implode(' or ', config()['optin_keywords'])) . '.</p>';
    }
    $phone = conversation_phone($number, $cid);
    $action = $portal ? 'send' : ($client ? 'client_send' : 'test');
    return '<form method="post" action="' . h($self) . '" class="reply">' . csrf_field()
        . '<input type="hidden" name="action" value="' . $action . '">'
        . ($client && !$portal ? '<input type="hidden" name="id" value="' . $cid . '">' : '')
        . '<input type="hidden" name="to" value="' . h($number) . '">'
        . ($phone ? '<input type="hidden" name="pin" value="' . (int) $phone['id'] . '">' : '')
        . '<input type="hidden" name="back" value="' . h($_SERVER['REQUEST_URI'] ?? $self) . '">'
        . '<textarea id="cvtext" name="text" rows="2" maxlength="' . (int) config()['max_text_length'] . '" required placeholder="Write a message"></textarea>'
        . '<button class="go">Send</button></form>'
        . '<div class="testinfo"><div class="smsinfo" tabindex="0" aria-describedby="cvtip"><span id="cvcount"></span>'
        . '<div class="tip" id="cvtip" role="tooltip"></div></div><small class="muted">'
        . ($client ? 'Sent as ' . h($client['name']) . ', with its limits' : 'Sent as admin')
        . ($phone ? ' · through ' . h(device_label($phone)) . ', the phone this person writes to' : ' · through any phone') . '</small></div>'
        . sms_counter_js('cv');
}

/** The client page's "Incoming messages" card (inside the autosave form). */
function client_incoming_card(string $self, array $c): array
{
    $optouts = q('SELECT * FROM opt_outs WHERE client_id = ? ORDER BY created_at DESC', [$c['id']])->fetchAll();
    $list = '';
    foreach ($optouts as $o) {
        $list .= '<li><code>' . h(mask_number($o['number'])) . '</code> <small class="muted">since ' . date('Y-m-d', (int) $o['created_at'])
            . ($o['source'] === 'admin' ? ' · by the administrator' : '') . '</small> '
            . '<button form="optout-' . h(md5($o['number'])) . '" class="link">Remove</button></li>';
    }
    $http = str_starts_with(strtolower($c['in_webhook_url']), 'http://') || str_starts_with(strtolower($c['in_kannel_url']), 'http://');
    $html = '<h2>Incoming messages</h2>'
        . '<p class="muted">Replies to this client\'s messages reach it in the ways set here, and are always on its own page.</p>'
        . '<div class="fields"><label>Webhook URL (JSON)<input name="in_webhook_url" type="url" value="' . h($c['in_webhook_url'])
        . '" placeholder="https://myapp.example/sms/in"><small>each message is POSTed as JSON, signed with the webhook secret</small></label>'
        . '<label>Kannel-style URL<input name="in_kannel_url" value="' . h($c['in_kannel_url'])
        . '" placeholder="https://myapp.example/mo?from=%p&amp;text=%b"><small>called with GET: %p sender, %b text, %t time, %I id</small></label></div>'
        . ($http ? '<p class="warn">An http:// address sends the messages unencrypted: use https:// if the application has it.</p>' : '')
        . '<div class="field"><input type="hidden" name="in_pull" value="0"><label class="check"><input type="checkbox" name="in_pull" value="1"'
        . ((int) $c['in_pull'] ? ' checked' : '') . '> Pull API: the application fetches them with <code>GET /api/v1/inbound</code></label></div>'
        . '<div class="field"><label for="c-secret">Webhook secret</label><div class="withbtn"><input id="c-secret" value="'
        . ($c['in_webhook_secret'] !== '' ? 'set — shown only when generated' : 'none (requests are not signed)') . '" disabled>'
        . '<button form="client-secret" class="plain">' . ($c['in_webhook_secret'] !== '' ? 'New secret' : 'Generate') . '</button></div></div>'
        . '<label>Automatic reply<input name="auto_reply" maxlength="500" value="' . h($c['auto_reply'])
        . '" placeholder="e.g. This number does not receive messages. Contact us at …"><small>sent at most once a day to each number '
        . 'that writes, through the same phone; counts against the limits; empty = none</small></label>'
        . '<h3>Opted out <small>' . count($optouts) . ' number' . (count($optouts) === 1 ? '' : 's') . '</small></h3>'
        . ($list !== '' ? '<ul class="optouts">' . $list . '</ul>' : '<p class="muted">Nobody has sent STOP to this client.</p>')
        . '<p class="muted">A number that sends ' . h(implode(', ', config()['optout_keywords'])) . ' gets no more messages from this client '
        . '(they are refused at once); ' . h(implode(' or ', config()['optin_keywords'])) . ' undoes it.</p>';
    $ways = array_filter([$c['in_webhook_url'] !== '' ? 'webhook' : '', $c['in_kannel_url'] !== '' ? 'Kannel URL' : '',
        (int) $c['in_pull'] ? 'pull' : '']);
    $sum = ($ways ? implode(', ', $ways) : 'only on its page') . ($c['auto_reply'] !== '' ? ' · automatic reply' : '')
        . ' · ' . count($optouts) . ' opted out';
    return ['client.incoming', $html, $sum];
}

/** Hidden forms used by the buttons of the Incoming messages card. */
function client_incoming_forms(string $self, array $c): string
{
    $html = hidden_form($self, 'client-secret', 'client_secret', (int) $c['id'], $c['in_webhook_secret'] !== ''
        ? 'Make a new webhook secret for “' . $c['name'] . '”? The current one stops being used at once: the application must check '
        . 'signatures with the new one.' : '', 'New secret');
    foreach (q('SELECT number FROM opt_outs WHERE client_id = ?', [$c['id']])->fetchAll() as $o) {
        $html .= '<form method="post" action="' . h($self) . '" id="optout-' . h(md5($o['number'])) . '" hidden data-confirm="'
            . h('Remove ' . mask_number($o['number']) . ' from the opt-out list? The person asked for no more messages; remove it only '
                . 'if they asked to receive them again.') . '" data-confirm-ok="Remove">' . csrf_field()
            . '<input type="hidden" name="action" value="optout_remove"><input type="hidden" name="id" value="' . (int) $c['id'] . '">'
            . '<input type="hidden" name="number" value="' . h($o['number']) . '">'
            . '<input type="hidden" name="back" value="' . h($_SERVER['REQUEST_URI'] ?? $self) . '"></form>';
    }
    return $html;
}

/** The phone page's "Incoming SMS" card (inside the autosave form): forwarding switch and the SIM's own messages. */
function device_incoming_card(string $self, array $d): array
{
    $rows = q("SELECT * FROM inbound_messages WHERE device_id = ? AND kind = 'sim' ORDER BY id DESC LIMIT 20", [$d['id']])->fetchAll();
    $today = (int) val('SELECT COUNT(*) FROM inbound_messages WHERE device_id = ? AND received_at >= ?', [$d['id'], strtotime('today')]);
    $html = '<h2>Incoming SMS</h2>'
        . '<div class="field"><input type="hidden" name="inbound" value="0"><label class="check"><input type="checkbox" name="inbound" value="1"'
        . ((int) $d['inbound'] ? ' checked' : '') . '> Keep the SMS this phone forwards</label>'
        . '<small class="muted">off: what it forwards is dropped and the app stops forwarding</small></div>'
        . '<h3>SIM messages <small>from the operator and other short or named senders, last 20</small></h3>'
        . inbound_table($self, $rows, 'sim')
        . '<p class="muted">Words about credit, balance or expiry are highlighted. Replies from people are in the '
        . '<a href="' . h("$self/inbox?phone=" . rawurlencode($d['slug'])) . '">inbox</a>.</p>';
    return ['phone.incoming', $html, ((int) $d['inbound'] ? 'forwarding on' : '<span class="warn">forwarding off</span>')
        . ' · ' . $today . ' today' . ($rows ? ' · ' . count($rows) . ' SIM message' . (count($rows) === 1 ? '' : 's') : '')];
}

/** The client's own page: its incoming messages, with filters. Returns [card html, live table, query]. */
function portal_incoming(string $self, array $c): array
{
    [$form, $table, $query] = inbound_list($self, $self, false, ["i.client_id = ?", "i.kind IN ('reply', 'opt_out', 'opt_in')"],
        [(int) $c['id']], '#incoming');
    $failed = (int) val("SELECT COUNT(*) FROM inbound_messages WHERE client_id = ? AND delivery_status = 'failed'", [$c['id']]);
    $html = '<section class="card" id="incoming"><details class="fold" data-fold="portal.incoming" open><summary><h2>Incoming</h2></summary>'
        . ($failed ? '<p class="warn">' . $failed . ' message' . ($failed === 1 ? '' : 's') . ' could not be delivered to your application: '
            . '<a href="' . h($self . '?delivery=failed#incoming') . '">see which</a>.</p>' : '')
        . $form . '<div data-live="incoming">' . $table . '</div>'
        . '<p class="muted">Replies to your messages, and STOP / START from the people you write to. Open a number to see the conversation.</p>'
        . '</details></section>';
    return [$html, $table, $query];
}

/** The client's opt-out list, masked and read-only. */
function portal_optouts(array $c): string
{
    $rows = q('SELECT * FROM opt_outs WHERE client_id = ? ORDER BY created_at DESC', [$c['id']])->fetchAll();
    $list = '';
    foreach ($rows as $o) {
        $list .= '<li><code>' . h(mask_number($o['number'])) . '</code> <small class="muted">since ' . date('Y-m-d', (int) $o['created_at']) . '</small></li>';
    }
    return '<section class="card"><details class="fold" data-fold="portal.optouts"' . ($rows ? ' open' : '') . '><summary><h2>Opted out <small>'
        . count($rows) . ' number' . (count($rows) === 1 ? '' : 's') . '</small></h2></summary>'
        . ($list !== '' ? '<ul class="optouts">' . $list . '</ul>' : '<p class="muted">Nobody has sent STOP to you.</p>')
        . '<p class="muted">Messages to these numbers are refused at once. A person who sends '
        . h(implode(' or ', config()['optin_keywords'])) . ' is removed; otherwise only the administrator can remove a number.</p>'
        . '</details></section>';
}
