<?php
// BEHIX — dashboard: role-scoped snapshot + every panel action.
// Each action checks the caller's role and ownership before changing data.
if (!defined('BX')) { http_response_code(403); exit; }

require_once __DIR__ . '/defaults.php';
require_once __DIR__ . '/gateways.php';
require_once __DIR__ . '/public.php';

// ------------------------------------------------------------------ snapshot
function r_dash(): void
{
    $u = require_user();
    $id = (int) $u['id'];
    $role = $u['role'];
    $active = $u['status'] === 'active';
    $snap = [
        'me' => user_out($u, true),
        'impersonating' => !empty($_SESSION['impersonator']),
        'users' => [], 'orders' => [], 'products' => [], 'portfolio' => [], 'transactions' => [], 'purchases' => [],
        'payouts' => [], 'coupons' => [], 'favorites' => [], 'leads' => 0,
        'notifications' => array_map(function ($n) {
            return ['id' => (string) $n['id'], 'text' => $n['text'], 'link' => $n['link'], 'read' => (bool) $n['is_read'], 'at' => ms($n['created_at'])];
        }, rows('SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 60', [$id])),
        // staff with the tickets section see all; a staff member a ticket is assigned to sees it too
        'tickets' => tickets_out(staff_can($u, 'tickets') ? rows("SELECT * FROM tickets ORDER BY (status = 'closed'), FIELD(priority, 'urgent', 'high', 'normal', 'low'), id DESC LIMIT 400")
            : rows('SELECT * FROM tickets WHERE user_id = ? OR assignee_id = ? ORDER BY id DESC', [$id, $id]), is_staff($u)),
        'settings' => $role === 'admin' ? settings() : (is_staff($u) ? array_intersect_key(settings(), array_flip(['general', 'commission', 'orders', 'delivery', 'studio', 'pro', 'tools', 'chat', 'referral', 'invoice', 'payment'])) + public_settings() : public_settings()),
    ];
    $snap['notifications'] = array_map(function ($n) use ($id) { $n['userId'] = (string) $id; return $n; }, $snap['notifications']);
    if (setting('referral', 'enabled')) {
        $snap['referral'] = ['code' => ref_code_for($id),
            'invited' => (int) val('SELECT COUNT(*) FROM users WHERE referred_by = ?', [$id]),
            'rewarded' => (int) val('SELECT COUNT(*) FROM users WHERE referred_by = ? AND ref_rewarded = 1', [$id]),
            'earned' => (int) val("SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE user_id = ? AND type = 'referral'", [$id])];
    }
    $userIds = [$id];
    $txOf = function ($uid) { return array_map('tx_out', rows('SELECT * FROM transactions WHERE user_id = ? ORDER BY id DESC LIMIT 200', [$uid])); };

    if ($role === 'customer') {
        foreach (rows('SELECT * FROM orders WHERE user_id = ? ORDER BY id DESC', [$id]) as $o) {
            $snap['orders'][] = order_out($o);
            if ($o['designer_id']) $userIds[] = (int) $o['designer_id'];
        }
        $snap['purchases'] = array_map('purchase_out', rows('SELECT * FROM purchases WHERE user_id = ? ORDER BY id DESC', [$id]));
        $favs = array_map('intval', array_column(rows('SELECT product_id FROM favorites WHERE user_id = ?', [$id]), 'product_id'));
        $snap['favorites'] = [(string) $id => array_map('strval', $favs)];
        $pids = array_unique(array_merge($favs, array_map(function ($p) { return (int) $p['productId']; }, $snap['purchases'])));
        if ($pids) $snap['products'] = array_map(function ($p) { return product_out($p, true); }, rows('SELECT * FROM products WHERE id IN (' . implode(',', $pids) . ')'));
        $snap['transactions'] = $txOf($id);
    } elseif ($role === 'designer' && $active) {
        foreach (rows('SELECT * FROM orders WHERE designer_id = ? ORDER BY id DESC', [$id]) as $o) {
            $snap['orders'][] = order_out($o, true, false);
            $userIds[] = (int) $o['user_id'];
        }
        $skills = jdec($u['skills'], []);
        if ($skills) {
            $ph = implode(',', array_fill(0, count($skills), '?'));
            foreach (rows("SELECT * FROM orders WHERE designer_id IS NULL AND status IN ('new','review') AND service_id IN ($ph) ORDER BY id DESC", $skills) as $o) {
                $snap['orders'][] = order_out($o, false, false);
            }
        }
        $snap['portfolio'] = array_map('work_out', rows('SELECT * FROM portfolio WHERE designer_id = ? ORDER BY id DESC', [$id]));
        $snap['transactions'] = $txOf($id);
        $snap['payouts'] = array_map('payout_out', rows('SELECT * FROM payouts WHERE user_id = ? ORDER BY id DESC', [$id]));
    } elseif ($role === 'seller' && $active) {
        $snap['products'] = array_map(function ($p) { return product_out($p, true); }, rows('SELECT * FROM products WHERE seller_id = ? ORDER BY id DESC', [$id]));
        $snap['transactions'] = $txOf($id);
        $snap['payouts'] = array_map('payout_out', rows('SELECT * FROM payouts WHERE user_id = ? ORDER BY id DESC', [$id]));
        $snap['coupons'] = array_map('coupon_out', rows('SELECT * FROM coupons WHERE owner_id = ?', [$id]));
    } elseif (is_staff($u) && $active) {
        // staff get the site-wide data of the sections they can open
        $can = function ($s) use ($u) { return staff_can($u, $s); };
        $sales = $can('overview') || $can('finance');
        // contact details only for those who manage users or orders
        $private = $can('users') || $can('orders') || $can('finance');
        $snap['users'] = array_map(function ($x) use ($private) { return user_out($x, $private); }, rows('SELECT * FROM users ORDER BY id DESC'));
        $snap['orders'] = $can('orders') || $can('overview') || $can('finance') ? array_map('order_out', rows('SELECT * FROM orders ORDER BY id DESC LIMIT 500')) : [];
        $snap['products'] = $can('catalog') || $sales ? array_map(function ($p) { return product_out($p, true); }, rows('SELECT * FROM products ORDER BY id DESC')) : [];
        $snap['portfolio'] = $can('users') ? array_map('work_out', rows('SELECT * FROM portfolio ORDER BY id DESC')) : [];
        $snap['transactions'] = $sales ? array_map('tx_out', rows('SELECT * FROM transactions ORDER BY id DESC LIMIT 400')) : [];
        $snap['purchases'] = $sales ? array_map('purchase_out', rows('SELECT * FROM purchases ORDER BY id DESC LIMIT 400')) : [];
        $snap['payouts'] = $can('finance') ? array_map('payout_out', rows('SELECT * FROM payouts ORDER BY id DESC')) : [];
        $snap['coupons'] = $can('coupons') ? array_map('coupon_out', rows('SELECT * FROM coupons')) : [];
        $snap['catalogAll'] = $can('catalog') ? catalog(false) : [];
        $snap['productCategories'] = $can('catalog') ? rows('SELECT * FROM product_categories ORDER BY sort, title') : [];
        $snap['leads'] = (int) val('SELECT COUNT(*) FROM leads');
        $snap['demoUsers'] = (int) val('SELECT COUNT(*) FROM users WHERE is_demo = 1');
        $snap['supportWaiting'] = $can('support') && table_exists('chats') ? (int) val("SELECT COUNT(*) FROM chats WHERE status = 'waiting' OR admin_unread > 0") : 0;
        $snap['deliveryToday'] = $can('delivery') && table_exists('bookings') ? (int) val("SELECT COUNT(*) FROM bookings WHERE date = ? AND status = 'booked'", [(new DateTime('now', new DateTimeZone('Asia/Tehran')))->format('Y-m-d')]) : 0;
        if ($role !== 'admin') out($snap);
        $snap['smsEvents'] = [];
        foreach (sms_events_def() as $eid => $d) {
            $tok = sms_tokens($d[2]);
            $snap['smsEvents'][] = ['id' => $eid, 'title' => $d[0], 'to' => $d[1],
                'vars' => array_map(function ($v) use ($tok) { return ['key' => $v, 'label' => SMS_VARS[$v][0], 'kavenegar' => '%' . $tok[$v], 'smsir' => '#' . strtoupper($v) . '#', 'sample' => SMS_VARS[$v][2]]; }, $d[2]),
                'kavenegar' => sms_template_text($eid, 'kavenegar'), 'smsir' => sms_template_text($eid, 'smsir')];
        }
        $snap['smsLog'] = array_map(function ($r) { return ['event' => $r['event'], 'phone' => $r['phone'], 'ok' => (bool) $r['ok'], 'response' => $r['response'], 'at' => ms($r['created_at'])]; },
            rows('SELECT * FROM sms_log ORDER BY id DESC LIMIT 40'));
        out($snap);
    }
    // Non-admins only receive the people they work with (name & avatar colour)
    $userIds = array_unique(array_filter($userIds));
    foreach ($userIds as $uid) {
        $x = row('SELECT * FROM users WHERE id = ?', [$uid]);
        if ($x) $snap['users'][] = $uid === $id ? user_out($x, true) : user_out($x);
    }
    out($snap);
}

// $staff = false hides internal referral notes («↪ …») from customers
function tickets_out(array $list, bool $staff = true): array
{
    return array_map(function ($t) use ($staff) {
        return ['id' => (string) $t['id'], 'userId' => $t['user_id'] ? (string) $t['user_id'] : null, 'name' => $t['name'], 'phone' => $t['phone'],
            'subject' => $t['subject'], 'message' => $t['message'], 'status' => $t['status'], 'at' => ms($t['created_at']),
            'department' => (string) ($t['department'] ?? ''), 'priority' => (string) ($t['priority'] ?? 'normal'),
            'assigneeId' => !empty($t['assignee_id']) ? (string) $t['assignee_id'] : null,
            'assignee' => !empty($t['assignee_id']) ? (string) val('SELECT name FROM users WHERE id = ?', [(int) $t['assignee_id']]) : '',
            'updatedAt' => !empty($t['updated_at']) ? ms($t['updated_at']) : ms($t['created_at']),
            'replies' => array_map(function ($r) { return ['from' => (string) $r['user_id'], 'name' => $r['name'], 'text' => $r['body'], 'at' => ms($r['created_at'])]; },
                array_values(array_filter(rows('SELECT r.*, u.name FROM ticket_replies r LEFT JOIN users u ON u.id = r.user_id WHERE ticket_id = ? ORDER BY r.id', [$t['id']]), function ($r) use ($staff) { return $staff || strpos((string) $r['body'], '↪ ') !== 0; })))];
    }, $list);
}
function tx_out(array $t): array
{
    return ['id' => (string) $t['id'], 'userId' => (string) $t['user_id'], 'type' => $t['type'], 'amount' => (int) $t['amount'], 'note' => $t['note'], 'status' => $t['status'], 'at' => ms($t['created_at'])];
}
function purchase_out(array $p): array
{
    return ['id' => (string) $p['id'], 'userId' => (string) $p['user_id'], 'productId' => (string) $p['product_id'], 'price' => (int) $p['price'], 'at' => ms($p['created_at'])];
}
function payout_out(array $p): array
{
    return ['id' => (string) $p['id'], 'userId' => (string) $p['user_id'], 'amount' => (int) $p['amount'], 'card' => $p['card'], 'status' => $p['status'], 'at' => ms($p['created_at'])];
}
function coupon_out(array $c): array
{
    return ['code' => $c['code'], 'percent' => (int) $c['percent'], 'uses' => (int) $c['uses'], 'limit' => (int) $c['max_uses'], 'active' => (bool) $c['active'], 'ownerId' => $c['owner_id'] ? (string) $c['owner_id'] : null];
}

// ------------------------------------------------------------------ helpers
function done(string $msg = '', array $extra = []): void
{
    out(array_merge(['ok' => true, 'message' => $msg], $extra));
}
function get_order(int $id): array
{
    $o = row('SELECT * FROM orders WHERE id = ?', [$id]);
    if (!$o) fail('سفارش پیدا نشد.', 404);
    return $o;
}
function is_participant(array $o, array $u): bool
{
    return staff_can($u, 'orders') || (int) $o['user_id'] === (int) $u['id'] || (int) $o['designer_id'] === (int) $u['id'];
}
function price_of(array $o): int
{
    return $o['quote'] !== null ? (int) $o['quote'] : (int) $o['estimate'];
}
function notify_order(array $o, string $text, int $exceptId): void
{
    $targets = array_unique(array_filter([(int) $o['user_id'], (int) $o['designer_id']]));
    foreach ($targets as $t) {
        if ($t === $exceptId) continue;
        notify($t, $text, (int) $t === (int) $o['designer_id'] ? 'projects' : 'orders');
    }
    foreach (rows("SELECT id FROM users WHERE role = 'admin'") as $a) if ((int) $a['id'] !== $exceptId) notify((int) $a['id'], $text, 'orders');
}

// Pays $amount of the order from the wallet (default: everything still due).
// A deposit (staged payment) starts the work; the order is "paid" once fully covered.
function order_pay_from_wallet(array $o, int $uid, int $amount = 0): void
{
    $due = max(0, price_of($o) - (int) $o['paid_amount']);
    $amount = $amount > 0 ? min($amount, $due) : $due;
    if ($amount <= 0) return;
    $wallet = (int) val('SELECT wallet FROM users WHERE id = ?', [$uid]);
    if ($wallet < $amount) fail('موجودی کیف پول کافی نیست.', 422);
    wallet_add($uid, -$amount);
    $first = (int) $o['paid_amount'] === 0;
    $full = $amount >= $due;
    tx($uid, 'payment', -$amount, ($full && !$first ? 'مانده ' : (!$full ? 'پیش‌پرداخت ' : 'پرداخت ')) . $o['code']);
    q('UPDATE orders SET paid_amount = paid_amount + ?, paid = ? WHERE id = ?', [$amount, $full ? 1 : 0, $o['id']]);
    if ($o['designer_id'] && in_array($o['status'], ['new', 'review'], true)) order_event((int) $o['id'], 'in_progress');
    notify_order($o, ($full ? 'پرداخت ' : 'پیش‌پرداخت ') . $o['code'] . ' انجام شد.', $uid);
    if ($first) sms_user('order_paid', (int) $o['user_id'], ['code' => $o['code']]);
    referral_check($uid);
}

// ------------------------------------------------------------------ common actions
function a_notif_read(): void
{
    $u = require_user();
    q('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?', [int_in('id'), $u['id']]);
    done();
}
function a_notif_readAll(): void
{
    $u = require_user();
    q('UPDATE notifications SET is_read = 1 WHERE user_id = ?', [$u['id']]);
    done('همه اعلان‌ها خوانده شد.');
}
function a_ticket_create(): void
{
    $u = require_user();
    rate_limit('ticket', 10, 3600);
    $subject = str_in('subject', 190);
    $message = str_in('message', 5000);
    if (!$subject || mb_strlen($message) < 3) fail('موضوع و پیام را وارد کنید.', 422);
    $dep = ticket_department(str_in('department', 60));
    $pri = str_in('priority', 10);
    if (!isset(TICKET_PRIORITIES[$pri])) $pri = 'normal';
    insert('tickets', ['user_id' => $u['id'], 'name' => $u['name'], 'phone' => $u['phone'], 'subject' => $subject, 'message' => $message, 'status' => 'open',
        'department' => $dep, 'priority' => $pri, 'created_at' => now(), 'updated_at' => now()]);
    notify_admins(($pri === 'urgent' ? '🔴 ' : '') . 'تیکت جدید' . ($dep ? " ($dep)" : '') . ': ' . $subject, 'tickets');
    done('تیکت ثبت شد؛ به‌زودی پاسخ می‌دهیم.');
}
function a_ticket_reply(): void
{
    $u = require_user();
    $t = row('SELECT * FROM tickets WHERE id = ?', [int_in('id')]);
    $assigned = (int) ($t['assignee_id'] ?? 0) === (int) $u['id'];
    if (!$t || (!staff_can($u, 'tickets') && !$assigned && (int) $t['user_id'] !== (int) $u['id'])) fail('دسترسی ندارید.', 403);
    $text = str_in('text', 5000);
    if (!$text) fail('متن پاسخ را بنویسید.', 422);
    insert('ticket_replies', ['ticket_id' => $t['id'], 'user_id' => $u['id'], 'body' => $text, 'created_at' => now()]);
    if ((staff_can($u, 'tickets') || $assigned) && (int) $t['user_id'] !== (int) $u['id']) {
        q("UPDATE tickets SET status = 'answered', updated_at = ? WHERE id = ?", [now(), $t['id']]);
        if ($t['user_id']) {
            notify((int) $t['user_id'], 'پاسخ جدید برای تیکت «' . $t['subject'] . '»', 'tickets');
            sms_user('ticket_reply', (int) $t['user_id'], ['code' => (string) $t['id']]);
        }
    } else {
        q("UPDATE tickets SET status = 'open', updated_at = ? WHERE id = ?", [now(), $t['id']]);
        // the assigned staff member hears first; everyone with the tickets section otherwise
        if (!empty($t['assignee_id'])) notify((int) $t['assignee_id'], 'پاسخ مشتری در تیکت «' . $t['subject'] . '»', 'tickets');
        else notify_admins('پاسخ جدید در تیکت «' . $t['subject'] . '»', 'tickets');
    }
    done('پاسخ ارسال شد.');
}
// Staff: department, priority, status and the staff member (کارشناس) responsible
function a_ticket_update(): void
{
    $me = require_staff('tickets');
    $t = row('SELECT * FROM tickets WHERE id = ?', [int_in('id')]);
    if (!$t) fail('تیکت پیدا نشد.', 404);
    $data = ['updated_at' => now()];
    if (in('department') !== null) $data['department'] = ticket_department(str_in('department', 60));
    if (in('priority') !== null && isset(TICKET_PRIORITIES[str_in('priority', 10)])) $data['priority'] = str_in('priority', 10);
    if (in('status') !== null && in_array(str_in('status', 16), ['open', 'answered', 'closed'], true)) $data['status'] = str_in('status', 16);
    $note = '';
    if (in('assigneeId') !== null) {
        $aid = int_in('assigneeId');
        if ($aid) {
            $a = row('SELECT * FROM users WHERE id = ?', [$aid]);
            if (!$a || !is_staff($a) || $a['status'] !== 'active') fail('کارشناس باید یکی از حساب‌های تیم مدیریت (مدیر، شریک یا حسابدار) باشد.', 422);
            if ($aid !== (int) ($t['assignee_id'] ?? 0)) {
                notify($aid, '📌 تیکت «' . $t['subject'] . '» به شما ارجاع شد' . ($me['id'] != $aid ? ' (توسط ' . $me['name'] . ')' : '') . '.', 'tickets');
                insert('ticket_replies', ['ticket_id' => $t['id'], 'user_id' => $me['id'], 'body' => '↪ ارجاع به ' . $a['name'], 'created_at' => now()]);
            }
        }
        $data['assignee_id'] = $aid ?: null;
    }
    update('tickets', $data, 'id = ?', [$t['id']]);
    done('تیکت به‌روز شد.');
}
function a_ticket_close(): void
{
    $u = require_active();
    $t = row('SELECT * FROM tickets WHERE id = ?', [int_in('id')]);
    if (!$t) fail('پیدا نشد.', 404);
    if (!staff_can($u, 'tickets') && (int) ($t['assignee_id'] ?? 0) !== (int) $u['id']) fail('دسترسی ندارید.', 403);
    q("UPDATE tickets SET status = 'closed', updated_at = ? WHERE id = ?", [now(), $t['id']]);
    if ($t['user_id']) notify((int) $t['user_id'], 'تیکت «' . $t['subject'] . '» بسته شد.', 'tickets');
    done('تیکت بسته شد.');
}
function a_ticket_delete(): void
{
    require_staff('tickets');
    q('DELETE FROM ticket_replies WHERE ticket_id = ?', [int_in('id')]);
    q('DELETE FROM tickets WHERE id = ?', [int_in('id')]);
    done('تیکت حذف شد.');
}

function a_profile_save(): void
{
    $u = require_user();
    $data = ['name' => str_in('name', 120) ?: $u['name'], 'email' => str_in('email', 190) ?: null];
    if ($data['email'] && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) fail('ایمیل معتبر نیست.', 422);
    if ($u['role'] === 'customer') $data['business'] = str_in('business', 190) ?: null;
    if (in_array($u['role'], ['designer', 'seller'], true)) {
        $data['bio'] = str_in('bio', 1000);
        $data['card'] = str_in('card', 64) ?: null;
    }
    if ($u['role'] === 'seller') $data['shop_name'] = str_in('shopName', 190) ?: $u['shop_name'];
    if ($u['role'] === 'designer' && in('skills') !== null) {
        $valid = array_column(rows('SELECT id FROM services'), 'id');
        $data['skills'] = jenc(array_values(array_intersect(array_map('strval', arr_in('skills')), $valid)));
    }
    update('users', $data, 'id = ?', [$u['id']]);
    done('پروفایل ذخیره شد.');
}
function a_password_change(): void
{
    $u = require_user();
    if (!password_verify((string) in('old', ''), $u['password_hash'])) fail('رمز فعلی اشتباه است.', 422);
    $new = (string) in('new', '');
    if (strlen($new) < 6) fail('رمز جدید باید حداقل ۶ کاراکتر باشد.', 422);
    // a new password signs the account out on every other device
    update('users', ['password_hash' => password_hash($new, PASSWORD_DEFAULT), 'session_ver' => (int) ($u['session_ver'] ?? 0) + 1], 'id = ?', [$u['id']]);
    session_mark((int) $u['id']);
    sec_log('password', 'تغییر رمز', (int) $u['id']);
    done('رمز عبور تغییر کرد.');
}
function a_prefs_save(): void
{
    $u = require_user();
    $prefs = jdec($u['prefs'], ['email' => true, 'sms' => true]);
    $key = str_in('key', 20);
    if (!in_array($key, ['email', 'sms'], true)) fail('نامعتبر.', 422);
    $prefs[$key] = (bool) in('value');
    update('users', ['prefs' => jenc($prefs)], 'id = ?', [$u['id']]);
    done('ذخیره شد.');
}
function a_order_message(): void
{
    $u = require_user();
    $o = get_order(int_in('id'));
    if (!is_participant($o, $u)) fail('دسترسی ندارید.', 403);
    $text = str_in('text', 3000);
    if (!$text) fail('پیام خالی است.', 422);
    insert('order_messages', ['order_id' => $o['id'], 'user_id' => $u['id'], 'body' => $text, 'created_at' => now()]);
    notify_order($o, 'پیام جدید در ' . $o['code'] . ' از ' . $u['name'], (int) $u['id']);
    done();
}
function a_payout_request(): void
{
    $u = require_active('designer', 'seller');
    $amount = amount_in('amount');
    $min = (int) setting('commission', 'minPayout');
    if ($amount < $min) fail('حداقل مبلغ تسویه ' . toman($min) . ' است.', 422);
    if ($amount > (int) $u['wallet']) fail('موجودی کافی نیست.', 422);
    $card = str_in('card', 64);
    if (strlen($card) < 8) fail('شماره شبا یا کارت را وارد کنید.', 422);
    db()->beginTransaction();
    wallet_add((int) $u['id'], -$amount);
    update('users', ['card' => $card], 'id = ?', [$u['id']]);
    insert('payouts', ['user_id' => $u['id'], 'amount' => $amount, 'card' => $card, 'status' => 'pending', 'created_at' => now()]);
    db()->commit();
    notify_admins('درخواست تسویه ' . toman($amount) . ' از ' . $u['name'], 'finance');
    done('درخواست تسویه ثبت شد.');
}
function a_unimpersonate(): void
{
    $admin = $_SESSION['impersonator'] ?? null;
    if (!$admin) fail('نامعتبر.', 422);
    unset($_SESSION['impersonator']);
    login_as((int) $admin);
    done('به حساب مدیر برگشتید.');
}

// ------------------------------------------------------------------ customer
function own_order(): array
{
    $u = require_user('customer', ...STAFF_ROLES);
    $o = get_order(int_in('id'));
    if ((int) $o['user_id'] !== (int) $u['id'] && !staff_can($u, 'orders')) fail('دسترسی ندارید.', 403);
    return [$u, $o];
}
function a_order_cancel(): void
{
    [$u, $o] = own_order();
    if (!in_array($o['status'], ['new', 'review'], true) || $o['paid']) fail('این سفارش قابل لغو نیست؛ با پشتیبانی تماس بگیرید.', 422);
    order_event((int) $o['id'], 'cancelled', 'توسط مشتری');
    notify_order($o, 'سفارش ' . $o['code'] . ' توسط مشتری لغو شد.', (int) $u['id']);
    done('سفارش لغو شد.');
}
function a_order_pay(): void
{
    [$u, $o] = own_order();
    if ($o['paid']) fail('این سفارش قبلاً پرداخت شده است.', 422);
    if (in_array($o['status'], ['new', 'cancelled'], true)) fail('پیش‌فاکتور هنوز صادر نشده است.', 422);
    $due = price_of($o) - (int) $o['paid_amount'];
    // stage = deposit → pay only the deposit now; otherwise everything still due
    $amount = str_in('stage', 16) === 'deposit' && order_deposit($o) > 0 ? order_deposit($o) : $due;
    if (str_in('method', 16) === 'wallet') {
        db()->beginTransaction();
        order_pay_from_wallet($o, (int) $u['id'], $amount);
        db()->commit();
        done('پرداخت با موفقیت انجام شد.');
    }
    $need = $amount - max(0, (int) $u['wallet']);
    $url = payment_start((int) $u['id'], 'order', ['orderId' => (int) $o['id'], 'pay' => $amount], max(1000, $need), 'پرداخت سفارش ' . $o['code'], str_in('method', 16));
    done('', ['redirect' => $url]);
}
function a_order_approve(): void
{
    [$u, $o] = own_order();
    if ($o['status'] !== 'awaiting') fail('سفارش در وضعیت تأیید نیست.', 422);
    if (!$o['paid']) fail('برای تحویل نهایی، ابتدا مانده حساب سفارش را پرداخت کنید.', 422);
    db()->beginTransaction();
    if ($o['designer_id']) {
        $des = row('SELECT * FROM users WHERE id = ?', [$o['designer_id']]);
        if ($des) {
            $pct = commission_for($des); // computed before this order counts as done
            $earn = (int) round(price_of($o) * (1 - $pct / 100));
            wallet_add((int) $des['id'], $earn);
            tx((int) $des['id'], 'earning', $earn, 'درآمد ' . $o['code'] . ' (کارمزد ' . fa_digits($pct) . '٪)');
        }
    }
    order_event((int) $o['id'], 'done');
    db()->commit();
    notify_order($o, 'سفارش ' . $o['code'] . ' تأیید و تحویل شد 🎉', (int) $u['id']);
    sms_user('order_done', (int) $o['user_id'], ['code' => $o['code']]);
    done('سفارش تحویل شد.');
}
function a_order_rate(): void
{
    [$u, $o] = own_order();
    $r = int_in('rating');
    if ($o['status'] !== 'done' || $r < 1 || $r > 5) fail('امتیاز نامعتبر.', 422);
    update('orders', ['rating' => $r, 'review' => str_in('review', 1000)], 'id = ?', [$o['id']]);
    if ($o['designer_id']) {
        $avg = (float) val('SELECT AVG(rating) FROM orders WHERE designer_id = ? AND rating IS NOT NULL', [$o['designer_id']]);
        update('users', ['rating' => round($avg, 2)], 'id = ?', [$o['designer_id']]);
        notify((int) $o['designer_id'], 'امتیاز ' . fa_digits($r) . ' ستاره برای ' . $o['code'] . ' ثبت شد.', 'overview');
    }
    done('ممنون از امتیاز شما!');
}
function a_order_revise(): void
{
    [$u, $o] = own_order();
    if ($o['status'] !== 'awaiting') fail('سفارش در وضعیت بررسی نیست.', 422);
    $note = str_in('note', 2000);
    if (mb_strlen($note) < 5) fail('توضیح اصلاحات را بنویسید.', 422);
    insert('order_messages', ['order_id' => $o['id'], 'user_id' => $u['id'], 'body' => 'درخواست اصلاح: ' . $note, 'created_at' => now()]);
    order_event((int) $o['id'], 'revision', mb_substr($note, 0, 250));
    notify_order($o, 'درخواست اصلاح برای ' . $o['code'] . ' ثبت شد.', (int) $u['id']);
    if ($o['designer_id']) sms_user('revision_requested', (int) $o['designer_id'], ['code' => $o['code']]);
    done('درخواست اصلاح ارسال شد.');
}
function a_wallet_charge(): void
{
    $u = require_user();
    $amount = amount_in('amount');
    if ($amount < 10000) fail('حداقل مبلغ شارژ ۱۰ هزار تومان است.', 422);
    $m = str_in('method', 16);
    done('', ['redirect' => payment_start((int) $u['id'], 'charge', [], $amount, 'شارژ کیف پول بهیکس', isset(BNPL_PROVIDERS[$m]) ? '' : $m)]);
}
function a_fav_toggle(): void
{
    r_fav_toggle();
}

// ------------------------------------------------------------------ designer
function a_order_apply(): void
{
    $u = require_active('designer');
    $o = get_order(int_in('id'));
    if ($o['designer_id'] || !in_array($o['status'], ['new', 'review'], true)) fail('این پروژه دیگر باز نیست.', 422);
    $apps = array_map('intval', jdec($o['applicants'], []));
    if (!in_array((int) $u['id'], $apps, true)) $apps[] = (int) $u['id'];
    update('orders', ['applicants' => jenc($apps)], 'id = ?', [$o['id']]);
    notify_admins($u['name'] . ' برای ' . $o['code'] . ' اعلام آمادگی کرد.', 'orders');
    done('آمادگی شما ثبت شد؛ پس از تأیید مدیر پروژه به شما واگذار می‌شود.');
}
function assigned_order(): array
{
    $u = require_active('designer', ...STAFF_ROLES);
    $o = get_order(int_in('id'));
    if (!staff_can($u, 'orders') && (int) $o['designer_id'] !== (int) $u['id']) fail('دسترسی ندارید.', 403);
    return [$u, $o];
}
function a_order_deliver(): void
{
    [$u, $o] = assigned_order();
    if (!in_array($o['status'], ['in_progress', 'revision'], true)) fail('در این وضعیت امکان آپلود نیست.', 422);
    $files = uploaded_files();
    if (!$files) fail('فایلی انتخاب نشده است.', 422);
    foreach (array_slice($files, 0, 20) as $f) store_upload($f, 'deliverable', (int) $o['id'], (int) $u['id']);
    done(fa_digits(count($files)) . ' فایل آپلود شد.');
}
function a_order_submitReview(): void
{
    [$u, $o] = assigned_order();
    if (!in_array($o['status'], ['in_progress', 'revision'], true)) fail('در این وضعیت امکان ارسال نیست.', 422);
    if (!val("SELECT COUNT(*) FROM files WHERE kind = 'deliverable' AND ref_id = ?", [$o['id']])) fail('ابتدا حداقل یک فایل تحویلی آپلود کنید.', 422);
    order_event((int) $o['id'], 'awaiting');
    notify_order($o, 'نسخه جدید ' . $o['code'] . ' آماده بررسی است.', (int) $u['id']);
    $due = price_of($o) - (int) $o['paid_amount'];
    if (!$o['paid'] && $due > 0) sms_user('order_due', (int) $o['user_id'], ['code' => $o['code'], 'amount' => number_format($due)]);
    else sms_user('order_review', (int) $o['user_id'], ['code' => $o['code']]);
    done('برای تأیید مشتری ارسال شد.');
}
function a_file_delete(): void
{
    $u = require_user();
    $f = row('SELECT * FROM files WHERE id = ?', [int_in('id')]);
    if (!$f || (!staff_can($u, 'orders') && (int) $f['owner_id'] !== (int) $u['id'])) fail('دسترسی ندارید.', 403);
    if ($f['path']) @unlink(dirname(__DIR__, 2) . '/uploads/' . $f['path']);
    q('DELETE FROM files WHERE id = ?', [$f['id']]);
    done('فایل حذف شد.');
}
function a_work_add(): void
{
    $u = require_active('designer', ...STAFF_ROLES);
    $title = str_in('title', 190);
    $svc = find_service(str_in('service', 40));
    if (mb_strlen($title) < 3 || !$svc) fail('عنوان و خدمت را مشخص کنید.', 422);
    $designer = staff_can($u, 'users') && int_in('designerId') ? int_in('designerId') : (int) $u['id'];
    $id = insert('portfolio', ['designer_id' => $designer, 'title' => $title, 'category_id' => $svc['category_id'], 'service_id' => $svc['id'], 'likes' => 0, 'created_at' => now()]);
    foreach (array_slice(uploaded_files(), 0, 6) as $f) store_upload($f, 'portfolio', $id, (int) $u['id']);
    done('نمونه‌کار اضافه شد.');
}
function a_work_delete(): void
{
    $u = require_active('designer', ...STAFF_ROLES);
    $w = row('SELECT * FROM portfolio WHERE id = ?', [int_in('id')]);
    if (!$w || (!staff_can($u, 'users') && (int) $w['designer_id'] !== (int) $u['id'])) fail('دسترسی ندارید.', 403);
    foreach (rows("SELECT * FROM files WHERE kind = 'portfolio' AND ref_id = ?", [$w['id']]) as $f) if ($f['path']) @unlink(dirname(__DIR__, 2) . '/uploads/' . $f['path']);
    q("DELETE FROM files WHERE kind = 'portfolio' AND ref_id = ?", [$w['id']]);
    q('DELETE FROM portfolio WHERE id = ?', [$w['id']]);
    done('نمونه‌کار حذف شد.');
}

// ------------------------------------------------------------------ seller / products
function a_product_save(): void
{
    $u = require_active('seller', ...STAFF_ROLES);
    $id = int_in('id');
    $title = str_in('title', 190);
    $price = amount_in('price');
    if (mb_strlen($title) < 3 || $price < 1000) fail('عنوان و قیمت را درست وارد کنید.', 422);
    $cat = str_in('category', 40);
    if (!row('SELECT id FROM product_categories WHERE id = ?', [$cat])) fail('دسته‌بندی نامعتبر است.', 422);
    $tags = array_values(array_filter(array_map('trim', preg_split('/[,،]/u', str_in('tags', 500)))));
    $data = ['title' => $title, 'category_id' => $cat, 'price' => $price, 'discount' => max(0, min(90, int_in('discount'))), 'tags' => jenc($tags), 'descr' => str_in('desc', 5000)];
    if (staff_can($u, 'catalog')) {
        $status = str_in('status', 16);
        if (in_array($status, ['pending', 'active', 'hidden', 'rejected'], true)) $data['status'] = $status;
        $seller = int_in('sellerId');
        if ($seller) $data['seller_id'] = $seller;
        // credit / installment payment for this product
        if (in('bnplOk') !== null) $data['bnpl_ok'] = in('bnplOk') ? 1 : 0;
        if (in('bnplFee') !== null) { $f = (float) en_digits((string) in('bnplFee')); $data['bnpl_fee'] = $f > 0 ? min(50, $f) : null; }
    } else {
        $data['status'] = 'pending'; // every seller edit is reviewed again
    }
    if ($id) {
        $p = row('SELECT * FROM products WHERE id = ?', [$id]);
        if (!$p || (!staff_can($u, 'catalog') && (int) $p['seller_id'] !== (int) $u['id'])) fail('دسترسی ندارید.', 403);
        update('products', $data, 'id = ?', [$id]);
    } else {
        $data += ['seller_id' => $u['id'], 'sales' => 0, 'rating' => 0, 'created_at' => now()];
        if (!isset($data['status'])) $data['status'] = 'pending';
        $id = insert('products', $data);
    }
    foreach (array_slice(uploaded_files(), 0, 10) as $f) store_upload($f, 'product', $id, (int) $u['id']);
    // Cover image (public). A new upload replaces the old one; removeCover clears it.
    $cover = uploaded_files('cover')[0] ?? null;
    $oldCover = val('SELECT image FROM products WHERE id = ?', [$id]);
    if ($cover || in('removeCover')) {
        if ($oldCover) delete_file_row((int) $oldCover);
        update('products', ['image' => $cover ? (string) store_upload($cover, 'cover', $id, (int) $u['id'])['id'] : null], 'id = ?', [$id]);
    }
    // Gallery: extra public preview images (gallery0…gallery7), up to 8 in total
    foreach (array_map('intval', arr_in('removeGallery')) as $gid) {
        if (val("SELECT id FROM files WHERE id = ? AND kind = 'gallery' AND ref_id = ?", [$gid, $id])) delete_file_row($gid);
    }
    $room = 8 - (int) val("SELECT COUNT(*) FROM files WHERE kind = 'gallery' AND ref_id = ?", [$id]);
    for ($i = 0; $i < 8 && $room > 0; $i++) {
        $g = uploaded_files('gallery' . $i)[0] ?? null;
        if (!$g) continue;
        if (!preg_match('/\.(jpe?g|png|webp|gif)$/i', (string) $g['name'])) continue;
        store_upload($g, 'gallery', $id, (int) $u['id']);
        $room--;
    }
    if (!staff_can($u, 'catalog')) notify_admins('محصول «' . $title . '» برای تأیید ارسال شد.', 'products');
    done(staff_can($u, 'catalog') ? 'محصول ذخیره شد.' : 'محصول برای بررسی ارسال شد.');
}
// Bulk import products from CSV (Excel "Save as CSV UTF-8"). Admin only.
function a_product_import(): void
{
    $u = require_staff('catalog');
    $csv = (string) in('csv', '');
    if (strlen($csv) > 2 * 1024 * 1024) fail('فایل خیلی بزرگ است (حداکثر ۲ مگابایت).', 422);
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
    if (!mb_check_encoding($csv, 'UTF-8') && function_exists('iconv')) $csv = (string) @iconv('Windows-1256', 'UTF-8//IGNORE', $csv);
    $lines = preg_split('/\r\n|\r|\n/', trim($csv));
    if (count($lines) < 2) fail('فایل خالی است یا فقط سطر عنوان دارد.', 422);
    $delim = substr_count($lines[0], ';') > substr_count($lines[0], ',') ? ';' : (substr_count($lines[0], "\t") > substr_count($lines[0], ',') ? "\t" : ',');
    $alias = ['title' => ['title', 'عنوان', 'نام محصول', 'نام'], 'category' => ['category', 'دسته', 'دسته‌بندی', 'دسته بندی'], 'price' => ['price', 'قیمت'],
        'discount' => ['discount', 'تخفیف'], 'tags' => ['tags', 'برچسب‌ها', 'برچسب ها', 'برچسب'], 'desc' => ['desc', 'description', 'توضیحات'], 'status' => ['status', 'وضعیت']];
    $head = array_map(function ($h) { return trim(mb_strtolower((string) $h)); }, str_getcsv($lines[0], $delim));
    $col = [];
    foreach ($alias as $key => $names) foreach ($head as $i => $h) if (in_array($h, $names, true)) $col[$key] = $i;
    if (!isset($col['title'], $col['price'])) fail('ستون‌های «عنوان» و «قیمت» در سطر اول پیدا نشد. از فایل نمونه استفاده کنید.', 422);
    $cats = rows('SELECT id, title FROM product_categories');
    $findCat = function (string $v) use ($cats) {
        $v = trim($v);
        foreach ($cats as $c) if ($v !== '' && ($c['id'] === $v || $c['title'] === $v)) return $c['id'];
        return $cats[0]['id'] ?? null;
    };
    $statusMap = ['active' => 'active', 'فعال' => 'active', 'hidden' => 'hidden', 'مخفی' => 'hidden', 'pending' => 'pending', 'در انتظار' => 'pending'];
    $created = 0; $errors = [];
    foreach (array_slice($lines, 1, 500) as $n => $line) {
        if (trim($line) === '') continue;
        $r = str_getcsv($line, $delim);
        $get = function ($k) use ($r, $col) { return isset($col[$k]) ? trim((string) ($r[$col[$k]] ?? '')) : ''; };
        $title = mb_substr($get('title'), 0, 190);
        $price = (int) preg_replace('/\D/', '', en_digits($get('price')));
        if (mb_strlen($title) < 3 || $price < 1000) { $errors[] = ['row' => $n + 2, 'msg' => 'عنوان یا قیمت نامعتبر است']; continue; }
        $cat = $findCat($get('category'));
        if (!$cat) { $errors[] = ['row' => $n + 2, 'msg' => 'دسته‌بندی پیدا نشد']; continue; }
        $tags = array_values(array_filter(array_map('trim', preg_split('/[,،|]/u', $get('tags')))));
        insert('products', ['seller_id' => $u['id'], 'title' => $title, 'category_id' => $cat, 'price' => $price,
            'discount' => max(0, min(90, (int) en_digits($get('discount')))), 'tags' => jenc($tags), 'descr' => mb_substr($get('desc'), 0, 5000),
            'status' => $statusMap[$get('status')] ?? 'active', 'sales' => 0, 'rating' => 0, 'created_at' => now()]);
        $created++;
    }
    done($created ? fa_digits((string) $created) . ' محصول اضافه شد.' . ($errors ? ' ' . fa_digits((string) count($errors)) . ' سطر رد شد.' : '') : 'هیچ محصولی اضافه نشد.', ['created' => $created, 'errors' => $errors]);
}
function delete_file_row(int $fileId): void
{
    $f = row('SELECT * FROM files WHERE id = ?', [$fileId]);
    if (!$f) return;
    if ($f['path'] && is_file(dirname(__DIR__, 2) . '/uploads/' . $f['path'])) @unlink(dirname(__DIR__, 2) . '/uploads/' . $f['path']);
    q('DELETE FROM files WHERE id = ?', [$fileId]);
}
function own_product(): array
{
    $u = require_active('seller', ...STAFF_ROLES);
    $p = row('SELECT * FROM products WHERE id = ?', [int_in('id')]);
    if (!$p || (!staff_can($u, 'catalog') && (int) $p['seller_id'] !== (int) $u['id'])) fail('دسترسی ندارید.', 403);
    return [$u, $p];
}
function a_product_delete(): void
{
    [$u, $p] = own_product();
    foreach (rows("SELECT * FROM files WHERE kind = 'product' AND ref_id = ?", [$p['id']]) as $f) if ($f['path']) @unlink(dirname(__DIR__, 2) . '/uploads/' . $f['path']);
    q("DELETE FROM files WHERE kind = 'product' AND ref_id = ?", [$p['id']]);
    q('DELETE FROM favorites WHERE product_id = ?', [$p['id']]);
    q('DELETE FROM products WHERE id = ?', [$p['id']]);
    done('محصول حذف شد.');
}
function a_product_status(): void
{
    [$u, $p] = own_product();
    $status = str_in('status', 16);
    if (staff_can($u, 'catalog')) {
        if (!in_array($status, ['pending', 'active', 'hidden', 'rejected'], true)) fail('نامعتبر.', 422);
        notify((int) $p['seller_id'], 'وضعیت «' . $p['title'] . '» تغییر کرد.', 'products');
    } elseif (!in_array($p['status'], ['active', 'hidden'], true) || !in_array($status, ['active', 'hidden'], true)) {
        fail('این محصول هنوز تأیید نشده است.', 422);
    }
    update('products', ['status' => $status], 'id = ?', [$p['id']]);
    done('وضعیت محصول به‌روز شد.');
}
function a_coupon_create(): void
{
    $u = require_active();
    if ($u['role'] !== 'seller' && !staff_can($u, 'coupons')) fail('دسترسی ندارید.', 403);
    $code = strtoupper(preg_replace('/\s/', '', str_in('code', 20)));
    $pct = int_in('percent');
    if (!preg_match('/^[A-Z0-9]{3,20}$/', $code)) fail('کد باید ۳ تا ۲۰ حرف/عدد انگلیسی باشد.', 422);
    if ($pct < 1 || $pct > 90) fail('درصد تخفیف بین ۱ تا ۹۰ باشد.', 422);
    if (row('SELECT code FROM coupons WHERE code = ?', [$code])) fail('این کد قبلاً ساخته شده است.', 422);
    insert('coupons', ['code' => $code, 'percent' => $pct, 'uses' => 0, 'max_uses' => max(0, int_in('limit')), 'active' => 1, 'owner_id' => staff_can($u, 'coupons') ? null : $u['id']]);
    done('کد تخفیف ساخته شد.');
}
function own_coupon(): array
{
    $u = require_active('seller', ...STAFF_ROLES);
    $c = row('SELECT * FROM coupons WHERE code = ?', [str_in('code', 32)]);
    if (!$c || (!staff_can($u, 'coupons') && (int) $c['owner_id'] !== (int) $u['id'])) fail('دسترسی ندارید.', 403);
    return $c;
}
function a_coupon_toggle(): void
{
    $c = own_coupon();
    update('coupons', ['active' => in('active') ? 1 : 0], 'code = ?', [$c['code']]);
    done(in('active') ? 'کد فعال شد.' : 'کد غیرفعال شد.');
}
function a_coupon_delete(): void
{
    $c = own_coupon();
    q('DELETE FROM coupons WHERE code = ?', [$c['code']]);
    done('کد حذف شد.');
}

// ------------------------------------------------------------------ admin: orders
function a_order_quote(): void
{
    require_staff('orders');
    $o = get_order(int_in('id'));
    $amount = amount_in('amount');
    if ($amount < 1000) fail('مبلغ معتبر وارد کنید.', 422);
    update('orders', ['quote' => $amount], 'id = ?', [$o['id']]);
    if ($o['status'] === 'new') order_event((int) $o['id'], 'review');
    notify((int) $o['user_id'], 'پیش‌فاکتور ' . $o['code'] . ' صادر شد: ' . toman($amount), 'orders');
    sms_user('order_quote', (int) $o['user_id'], ['code' => $o['code'], 'amount' => number_format($amount)]);
    done('پیش‌فاکتور برای مشتری ارسال شد.');
}
function a_order_assign(): void
{
    $admin = require_staff('orders');
    $o = get_order(int_in('id'));
    $d = row("SELECT * FROM users WHERE id = ? AND role = 'designer' AND status = 'active'", [int_in('designerId')]);
    if (!$d) fail('طراح معتبر انتخاب کنید.', 422);
    update('orders', ['designer_id' => $d['id']], 'id = ?', [$o['id']]);
    if ($o['paid'] && in_array($o['status'], ['new', 'review'], true)) order_event((int) $o['id'], 'in_progress');
    notify((int) $d['id'], 'پروژه ' . $o['code'] . ' به شما واگذار شد.', 'projects');
    sms_user('designer_assigned', (int) $d['id'], ['code' => $o['code']]);
    notify((int) $o['user_id'], 'طراح سفارش ' . $o['code'] . ': ' . $d['name'], 'orders');
    done('طراح تخصیص یافت.');
}
function a_order_status(): void
{
    $admin = require_staff('orders');
    $o = get_order(int_in('id'));
    $st = str_in('status', 16);
    if (!in_array($st, ORDER_STATUSES, true)) fail('وضعیت نامعتبر.', 422);
    if ($st === $o['status']) done();
    order_event((int) $o['id'], $st, 'توسط مدیر');
    notify_order($o, 'وضعیت ' . $o['code'] . ': ' . ORDER_LABELS[$st], (int) $admin['id']);
    done('وضعیت به‌روز شد.');
}
function a_order_markPaid(): void
{
    $admin = require_staff('orders');
    $o = get_order(int_in('id'));
    // paid outside the site (card to card, cash…): the rest still counts as a sale for VAT
    $rest = max(0, price_of($o) - (int) $o['paid_amount']);
    require_once __DIR__ . '/tax.php';
    if ($rest > 0) tax_record('order', (int) $o['user_id'], $rest, 'پرداخت خارج از سایت ' . $o['code'], $o['code']);
    q('UPDATE orders SET paid = 1, paid_amount = ? WHERE id = ?', [price_of($o), $o['id']]);
    if ($o['designer_id'] && in_array($o['status'], ['new', 'review'], true)) order_event((int) $o['id'], 'in_progress');
    notify_order($o, 'پرداخت ' . $o['code'] . ' تأیید شد.', (int) $admin['id']);
    done('سفارش پرداخت‌شده علامت خورد.');
}
function a_order_refund(): void
{
    require_staff('finance');
    $o = get_order(int_in('id'));
    if (!$o['paid']) fail('این سفارش پرداخت نشده است.', 422);
    $amount = amount_in('amount') ?: price_of($o);
    wallet_add((int) $o['user_id'], $amount);
    tx((int) $o['user_id'], 'refund', $amount, 'بازگشت وجه ' . $o['code']);
    q('UPDATE orders SET paid = 0, paid_amount = 0 WHERE id = ?', [$o['id']]);
    order_event((int) $o['id'], 'cancelled', 'بازگشت وجه');
    notify((int) $o['user_id'], toman($amount) . ' بابت ' . $o['code'] . ' به کیف پول شما برگشت.', 'wallet');
    done('مبلغ به کیف پول مشتری برگشت.');
}
function a_order_delete(): void
{
    require_active('admin');
    $o = get_order(int_in('id'));
    foreach (rows("SELECT * FROM files WHERE kind IN ('attachment','deliverable') AND ref_id = ?", [$o['id']]) as $f) if ($f['path']) @unlink(dirname(__DIR__, 2) . '/uploads/' . $f['path']);
    q("DELETE FROM files WHERE kind IN ('attachment','deliverable') AND ref_id = ?", [$o['id']]);
    q('DELETE FROM order_events WHERE order_id = ?', [$o['id']]);
    q('DELETE FROM order_messages WHERE order_id = ?', [$o['id']]);
    q('DELETE FROM orders WHERE id = ?', [$o['id']]);
    done('سفارش حذف شد.');
}

// ------------------------------------------------------------------ admin: users
function a_user_save(): void
{
    $admin = require_staff('users');
    $isAdmin = $admin['role'] === 'admin';
    $id = int_in('id');
    $old = $id ? row('SELECT * FROM users WHERE id = ?', [$id]) : null;
    if ($id && !$old) fail('کاربر پیدا نشد.', 404);
    // only the admin manages staff accounts (admin, accountant, partner)
    if (!$isAdmin && $old && is_staff($old)) fail('فقط مدیر کل می‌تواند حساب‌های مدیریتی را ویرایش کند.', 403);
    $name = str_in('name', 120);
    if (mb_strlen($name) < 2) fail('نام را وارد کنید.', 422);
    $phone = phone_in();
    $role = str_in('role', 16);
    // one phone may own several account types, but only one of each
    $dup = row('SELECT id FROM users WHERE phone = ? AND role = ? AND id <> ?', [$phone, $role, $id]);
    if ($dup) fail('این شماره قبلاً حسابی از همین نوع دارد.', 422);
    $status = str_in('status', 16);
    if (!in_array($role, ROLES, true) || !in_array($status, USER_STATUSES, true)) fail('نقش یا وضعیت نامعتبر است.', 422);
    if (!$isAdmin && in_array($role, STAFF_ROLES, true)) fail('فقط مدیر کل می‌تواند حساب مدیر، حسابدار یا شریک بسازد.', 403);
    if ($id === (int) $admin['id'] && ($role !== $admin['role'] || $status !== 'active')) fail('نمی‌توانید نقش یا وضعیت حساب خودتان را تغییر دهید.', 422);
    $commission = trim(en_digits((string) in('commission', '')));
    $email = str_in('email', 190) ?: null;
    if ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('ایمیل معتبر نیست.', 422);
    $data = ['name' => $name, 'phone' => $phone, 'email' => $email, 'role' => $role, 'status' => $status,
        'business' => str_in('business', 190) ?: null, 'shop_name' => str_in('shopName', 190) ?: null, 'bio' => str_in('bio', 1000) ?: null,
        'level' => str_in('level', 64) ?: null, 'card' => str_in('card', 64) ?: null,
        'commission' => $commission === '' ? null : max(0, min(100, (float) $commission))];
    if (in('note') !== null) $data['admin_note'] = mb_substr(trim((string) in('note', '')), 0, 2000) ?: null;
    if (in('skills') !== null) {
        $valid = array_column(rows('SELECT id FROM services'), 'id');
        $data['skills'] = jenc(array_values(array_intersect(array_map('strval', arr_in('skills')), $valid)));
    }
    $pass = (string) in('password', '');
    if ($pass !== '') {
        if (strlen($pass) < 6) fail('رمز عبور باید حداقل ۶ کاراکتر باشد.', 422);
        $data['password_hash'] = password_hash($pass, PASSWORD_DEFAULT);
    }
    db()->beginTransaction();
    if ($id) {
        update('users', $data, 'id = ?', [$id]);
        if ($old['status'] !== $status && $status === 'active' && $old['status'] === 'pending') notify($id, 'حساب شما تأیید و فعال شد 🎉', 'overview');
    } else {
        if ($pass === '') fail('برای کاربر جدید رمز عبور تعیین کنید.', 422);
        $data += ['hue' => random_int(0, 359), 'created_at' => now()];
        $id = insert('users', $data);
    }
    $adj = (int) en_digits((string) in('walletAdjust', '0'));
    if ($adj !== 0 && !staff_can($admin, 'finance')) fail('اصلاح کیف پول فقط با دسترسی «مالی» ممکن است.', 403);
    if ($adj !== 0) {
        wallet_add($id, $adj);
        tx($id, 'adjust', $adj, 'اصلاح موجودی توسط مدیر'); // not a sale (no VAT row)
    }
    db()->commit();
    done('اطلاعات کاربر ذخیره شد.', ['id' => (string) $id]);
}
function a_user_status(): void
{
    $admin = require_staff('users');
    $id = int_in('id');
    $st = str_in('status', 16);
    if ($id === (int) $admin['id'] || !in_array($st, USER_STATUSES, true)) fail('نامعتبر.', 422);
    $t = row('SELECT * FROM users WHERE id = ?', [$id]);
    if (!$t) fail('کاربر پیدا نشد.', 404);
    if ($admin['role'] !== 'admin' && is_staff($t)) fail('فقط مدیر کل می‌تواند حساب‌های مدیریتی را تغییر دهد.', 403);
    update('users', ['status' => $st], 'id = ?', [$id]);
    notify($id, $st === 'active' ? 'حساب شما تأیید و فعال شد 🎉' : ($st === 'rejected' ? 'درخواست همکاری شما تأیید نشد.' : 'وضعیت حساب شما تغییر کرد.'), 'overview');
    done('وضعیت کاربر به‌روز شد.');
}
function a_user_note(): void
{
    $me = require_staff('users');
    $t = row('SELECT * FROM users WHERE id = ?', [int_in('id')]);
    if (!$t) fail('کاربر پیدا نشد.', 404);
    if ($me['role'] !== 'admin' && is_staff($t)) fail('فقط مدیر کل.', 403);
    update('users', ['admin_note' => mb_substr(trim((string) in('note', '')), 0, 2000) ?: null], 'id = ?', [$t['id']]);
    done('یادداشت ذخیره شد.');
}
// Everything about one user for the admin's detail drawer
function a_user_detail(): void
{
    $me = require_staff('users');
    $u = row('SELECT * FROM users WHERE id = ?', [int_in('id')]);
    if (!$u) fail('کاربر پیدا نشد.', 404);
    $id = (int) $u['id'];
    $fin = staff_can($me, 'finance') || staff_can($me, 'overview');
    $orders = rows('SELECT * FROM orders WHERE user_id = ? OR designer_id = ? ORDER BY id DESC LIMIT 50', [$id, $id]);
    $spent = (int) val("SELECT COALESCE(-SUM(amount), 0) FROM transactions WHERE user_id = ? AND type IN ('payment', 'purchase')", [$id]);
    $earned = (int) val("SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE user_id = ? AND type IN ('earning', 'sale')", [$id]);
    out([
        'user' => user_out($u, true) + ['note' => (string) ($u['admin_note'] ?? ''), 'lastIp' => (string) ($u['last_ip'] ?? '')],
        'stats' => [
            'orders' => (int) val('SELECT COUNT(*) FROM orders WHERE user_id = ?', [$id]),
            'ordersDone' => (int) val("SELECT COUNT(*) FROM orders WHERE user_id = ? AND status = 'done'", [$id]),
            'jobs' => (int) val('SELECT COUNT(*) FROM orders WHERE designer_id = ?', [$id]),
            'purchases' => (int) val('SELECT COUNT(*) FROM purchases WHERE user_id = ?', [$id]),
            'products' => (int) val('SELECT COUNT(*) FROM products WHERE seller_id = ?', [$id]),
            'tickets' => (int) val('SELECT COUNT(*) FROM tickets WHERE user_id = ?', [$id]),
            'invited' => (int) val('SELECT COUNT(*) FROM users WHERE referred_by = ?', [$id]),
            'spent' => $fin ? $spent : null, 'earned' => $fin ? $earned : null,
        ],
        'orders' => array_map(function ($o) { return ['id' => (string) $o['id'], 'code' => $o['code'], 'title' => $o['title'], 'status' => $o['status'], 'price' => (int) ($o['quote'] ?? $o['estimate']), 'paid' => (bool) $o['paid'], 'at' => ms($o['created_at'])]; }, $orders),
        'transactions' => $fin ? array_map('tx_out', rows('SELECT * FROM transactions WHERE user_id = ? ORDER BY id DESC LIMIT 30', [$id])) : [],
        'accounts' => array_map(function ($a) { return ['id' => (string) $a['id'], 'role' => $a['role'], 'status' => $a['status']]; }, rows('SELECT id, role, status FROM users WHERE phone = ? AND id <> ?', [$u['phone'], $id])),
        'referrer' => $u['referred_by'] ? (string) val('SELECT name FROM users WHERE id = ?', [(int) $u['referred_by']]) : '',
    ]);
}
function delete_user_data(int $id): void
{
    foreach (rows('SELECT id FROM orders WHERE user_id = ?', [$id]) as $o) {
        q('DELETE FROM order_events WHERE order_id = ?', [$o['id']]);
        q('DELETE FROM order_messages WHERE order_id = ?', [$o['id']]);
        q("DELETE FROM files WHERE kind IN ('attachment','deliverable') AND ref_id = ?", [$o['id']]);
    }
    q('DELETE FROM orders WHERE user_id = ?', [$id]);
    q('UPDATE orders SET designer_id = NULL WHERE designer_id = ?', [$id]);
    foreach (rows('SELECT id FROM products WHERE seller_id = ?', [$id]) as $p) {
        q("DELETE FROM files WHERE kind = 'product' AND ref_id = ?", [$p['id']]);
        q('DELETE FROM favorites WHERE product_id = ?', [$p['id']]);
    }
    q('DELETE FROM products WHERE seller_id = ?', [$id]);
    foreach (rows('SELECT id FROM portfolio WHERE designer_id = ?', [$id]) as $w) q("DELETE FROM files WHERE kind = 'portfolio' AND ref_id = ?", [$w['id']]);
    q('DELETE FROM portfolio WHERE designer_id = ?', [$id]);
    foreach (['transactions', 'payouts', 'payments', 'purchases', 'notifications', 'favorites'] as $t) q("DELETE FROM $t WHERE user_id = ?", [$id]);
    foreach (rows('SELECT id FROM tickets WHERE user_id = ?', [$id]) as $t) q('DELETE FROM ticket_replies WHERE ticket_id = ?', [$t['id']]);
    q('DELETE FROM tickets WHERE user_id = ?', [$id]);
    q('DELETE FROM coupons WHERE owner_id = ?', [$id]);
    q('DELETE FROM users WHERE id = ?', [$id]);
}
function a_user_delete(): void
{
    $admin = require_active('admin');
    $id = int_in('id');
    if ($id === (int) $admin['id']) fail('نمی‌توانید حساب خودتان را حذف کنید.', 422);
    if (!row('SELECT id FROM users WHERE id = ?', [$id])) fail('کاربر پیدا نشد.', 404);
    db()->beginTransaction();
    delete_user_data($id);
    db()->commit();
    done('کاربر و اطلاعات مرتبط حذف شد.');
}
function a_user_impersonate(): void
{
    $admin = require_active('admin');
    $target = row('SELECT * FROM users WHERE id = ?', [int_in('id')]);
    if (!$target || (int) $target['id'] === (int) $admin['id']) fail('نامعتبر.', 422);
    $_SESSION['impersonator'] = (int) $admin['id'];
    login_as((int) $target['id']);
    $_SESSION['impersonator'] = (int) $admin['id'];
    done('وارد پنل کاربر شدید.');
}
function a_demo_purge(): void
{
    require_active('admin');
    db()->beginTransaction();
    foreach (rows('SELECT id FROM users WHERE is_demo = 1') as $u) delete_user_data((int) $u['id']);
    q("DELETE FROM coupons WHERE code IN ('WELCOME10', 'MEHR25')");
    q('DELETE FROM tickets WHERE user_id IS NULL');
    db()->commit();
    $g = setting('general');
    $g['demoMode'] = false;
    save_setting('general', $g);
    done('داده‌های نمایشی حذف شد و حالت نمایشی خاموش شد.');
}

// Clean slate before launch: wipes the chosen kinds of test data. Settings,
// services/categories and admin accounts are always kept.
function wipe_files(string $kinds): void
{
    $root = dirname(__DIR__, 2) . '/uploads/';
    foreach (rows("SELECT id, path FROM files WHERE kind IN ($kinds)") as $f) {
        if ($f['path'] && is_file($root . $f['path'])) @unlink($root . $f['path']);
    }
    q("DELETE FROM files WHERE kind IN ($kinds)");
}
function a_fresh_start(): void
{
    $me = require_active('admin');
    if (trim((string) in('confirm', '')) !== 'پاکسازی') fail('برای تأیید، کلمه «پاکسازی» را بنویسید.', 422);
    $parts = array_map('strval', arr_in('parts'));
    $done = [];
    db()->beginTransaction();
    if (in_array('users', $parts, true)) {
        foreach (rows("SELECT id FROM users WHERE role <> 'admin'") as $u) delete_user_data((int) $u['id']);
        $done[] = 'کاربران';
    } elseif (in_array('demo', $parts, true)) {
        foreach (rows('SELECT id FROM users WHERE is_demo = 1') as $u) delete_user_data((int) $u['id']);
        $done[] = 'حساب‌های نمونه';
    }
    if (in_array('orders', $parts, true)) {
        if (table_exists('bookings')) q('DELETE FROM bookings');
        foreach (['order_events', 'order_messages', 'orders', 'payments', 'transactions', 'payouts', 'purchases', 'ticket_replies', 'tickets', 'notifications'] as $t) q("DELETE FROM $t");
        wipe_files("'attachment','deliverable'");
        q('UPDATE users SET wallet = 0');
        $done[] = 'سفارش‌ها، پرداخت‌ها و تیکت‌ها';
    }
    if (in_array('products', $parts, true)) {
        q('DELETE FROM purchases');
        q('DELETE FROM favorites');
        if (table_exists('product_reviews')) q('DELETE FROM product_reviews');
        q('DELETE FROM products');
        wipe_files("'product','cover','gallery'");
        q("DELETE FROM settings WHERE k = 'tpl_seed'"); // ready-made templates come back on the next cron
        $done[] = 'محصولات فروشگاه';
    }
    if (in_array('portfolio', $parts, true)) {
        q('DELETE FROM portfolio');
        wipe_files("'portfolio'");
        $done[] = 'نمونه‌کارها';
    }
    if (in_array('tools', $parts, true)) {
        foreach (['tool_events', 'short_clicks', 'short_links'] as $t) if (table_exists($t)) q("DELETE FROM $t");
        $done[] = 'آمار ابزارها و لینک‌های کوتاه';
    }
    if (in_array('studio', $parts, true)) {
        foreach (['studio_items', 'pages'] as $t) if (table_exists($t)) q("DELETE FROM $t");
        wipe_files("'page'");
        $done[] = 'طرح‌ها و صفحه‌های استودیو';
    }
    if (in_array('chats', $parts, true)) {
        foreach (['chat_messages', 'chats'] as $t) if (table_exists($t)) q("DELETE FROM $t");
        $done[] = 'گفتگوهای پشتیبانی';
    }
    if (in_array('coupons', $parts, true)) {
        q('DELETE FROM coupons');
        $done[] = 'کدهای تخفیف';
    }
    db()->commit();
    $g = setting('general');
    $g['demoMode'] = false;
    save_setting('general', $g);
    done($done ? 'پاک شد: ' . implode('، ', $done) . '.' : 'چیزی انتخاب نشده بود.');
}

// ------------------------------------------------------------------ admin: finance
function a_payout_paid(): void
{
    require_staff('finance');
    $p = row("SELECT * FROM payouts WHERE id = ? AND status = 'pending'", [int_in('id')]);
    if (!$p) fail('درخواست پیدا نشد.', 404);
    update('payouts', ['status' => 'paid'], 'id = ?', [$p['id']]);
    tx((int) $p['user_id'], 'payout', -(int) $p['amount'], 'تسویه حساب');
    notify((int) $p['user_id'], 'مبلغ ' . toman((int) $p['amount']) . ' به حساب شما واریز شد.', 'earnings');
    sms_user('payout_paid', (int) $p['user_id'], ['amount' => number_format((int) $p['amount'])]);
    done('واریز ثبت شد.');
}
function a_payout_reject(): void
{
    require_staff('finance');
    $p = row("SELECT * FROM payouts WHERE id = ? AND status = 'pending'", [int_in('id')]);
    if (!$p) fail('درخواست پیدا نشد.', 404);
    update('payouts', ['status' => 'rejected'], 'id = ?', [$p['id']]);
    wallet_add((int) $p['user_id'], (int) $p['amount']);
    notify((int) $p['user_id'], 'درخواست تسویه رد شد و مبلغ به موجودی برگشت.', 'earnings');
    done('درخواست رد شد و مبلغ برگشت.');
}

// ------------------------------------------------------------------ admin: catalog
function slug_in(string $k): string
{
    $s = strtolower(str_in($k, 40));
    if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,39}$/', $s)) fail('شناسه باید با حروف انگلیسی کوچک، عدد، - یا _ باشد.', 422);
    return $s;
}
function a_category_save(): void
{
    require_staff('catalog');
    $id = slug_in('id');
    $isNew = (bool) in('isNew');
    if ($isNew && row('SELECT id FROM categories WHERE id = ?', [$id])) fail('این شناسه قبلاً استفاده شده است.', 422);
    $title = str_in('title', 120);
    if (!$title) fail('عنوان را وارد کنید.', 422);
    q('REPLACE INTO categories (id, title, en, icon, hue, descr, sort, active) VALUES (?,?,?,?,?,?,?,?)',
        [$id, $title, str_in('en', 60), (preg_replace('/[^a-z0-9-]/', '', str_in('icon', 40)) ?: 'sparkle'), max(0, min(360, int_in('hue', 25))), str_in('desc', 255), int_in('sort'), in('active', true) ? 1 : 0]);
    done('شاخه ذخیره شد.');
}
function a_category_delete(): void
{
    require_staff('catalog');
    $id = str_in('id', 40);
    if (val('SELECT COUNT(*) FROM services WHERE category_id = ?', [$id])) fail('ابتدا خدمات این شاخه را حذف یا جابه‌جا کنید.', 422);
    q('DELETE FROM categories WHERE id = ?', [$id]);
    done('شاخه حذف شد.');
}
function clean_fields(array $raw): array
{
    $types = ['number', 'select', 'cards', 'chips', 'text', 'textarea'];
    $out = [];
    $seen = [];
    foreach (array_slice($raw, 0, 30) as $f) {
        if (!is_array($f)) continue;
        $id = strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($f['id'] ?? '')));
        $type = in_array($f['type'] ?? '', $types, true) ? $f['type'] : 'text';
        $label = mb_substr(trim((string) ($f['label'] ?? '')), 0, 120);
        if (!$id || !$label || isset($seen[$id])) continue;
        $seen[$id] = true;
        $c = ['id' => $id, 'type' => $type, 'label' => $label];
        if (!empty($f['required'])) $c['required'] = true;
        if (!empty($f['placeholder'])) $c['placeholder'] = mb_substr((string) $f['placeholder'], 0, 120);
        if (!empty($f['dir']) && $f['dir'] === 'ltr') $c['dir'] = 'ltr';
        if ($type === 'number') {
            foreach (['min' => 0, 'max' => 100, 'value' => 1, 'included' => 0, 'perUnit' => 0, 'step' => 1] as $k => $d) $c[$k] = (int) en_digits((string) ($f[$k] ?? $d));
            if ($c['max'] < $c['min']) $c['max'] = $c['min'];
            $c['value'] = max($c['min'], min($c['max'], $c['value']));
            $c['step'] = max(1, $c['step']);
            $c['suffix'] = mb_substr((string) ($f['suffix'] ?? ''), 0, 30);
        }
        if (in_array($type, ['select', 'cards', 'chips'], true)) {
            $opts = [];
            $ov = [];
            foreach (array_slice((array) ($f['options'] ?? []), 0, 30) as $i => $o) {
                if (!is_array($o)) continue;
                $label2 = mb_substr(trim((string) ($o['label'] ?? '')), 0, 120);
                if (!$label2) continue;
                $v = strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($o['v'] ?? ''))) ?: 'o' . ($i + 1);
                if (isset($ov[$v])) $v .= $i;
                $ov[$v] = true;
                $opt = ['v' => $v, 'label' => $label2, 'price' => (int) en_digits((string) ($o['price'] ?? 0))];
                if (!empty($o['icon'])) $opt['icon'] = preg_replace('/[^a-z0-9-]/', '', (string) $o['icon']);
                $opts[] = $opt;
            }
            if (!$opts) continue;
            $c['options'] = $opts;
        }
        $out[] = $c;
    }
    return $out;
}
function a_service_save(): void
{
    require_staff('catalog');
    $id = slug_in('id');
    $isNew = (bool) in('isNew');
    if ($isNew && row('SELECT id FROM services WHERE id = ?', [$id])) fail('این شناسه قبلاً استفاده شده است.', 422);
    $cat = str_in('category', 40);
    if (!row('SELECT id FROM categories WHERE id = ?', [$cat])) fail('شاخه نامعتبر است.', 422);
    $title = str_in('title', 160);
    if (!$title) fail('عنوان خدمت را وارد کنید.', 422);
    $fields = clean_fields(arr_in('fields'));
    q('REPLACE INTO services (id, category_id, title, icon, base, days, descr, fields, sort, active, delivery) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
        [$id, $cat, $title, (preg_replace('/[^a-z0-9-]/', '', str_in('icon', 40)) ?: 'sparkle'), amount_in('base'), max(1, int_in('days', 3)), str_in('desc', 1000), jenc($fields), int_in('sort'), in('active', true) ? 1 : 0, in('delivery') ? 1 : 0]);
    done('خدمت ذخیره شد.');
}
function a_service_delete(): void
{
    require_staff('catalog');
    $id = str_in('id', 40);
    if (val('SELECT COUNT(*) FROM orders WHERE service_id = ?', [$id])) {
        q('UPDATE services SET active = 0 WHERE id = ?', [$id]);
        done('این خدمت سفارش ثبت‌شده دارد؛ به‌جای حذف غیرفعال شد.');
    }
    q('DELETE FROM services WHERE id = ?', [$id]);
    done('خدمت حذف شد.');
}
function a_productCategory_save(): void
{
    require_staff('catalog');
    $id = slug_in('id');
    if (in('isNew') && row('SELECT id FROM product_categories WHERE id = ?', [$id])) fail('این شناسه قبلاً استفاده شده است.', 422);
    $title = str_in('title', 120);
    if (!$title) fail('عنوان را وارد کنید.', 422);
    q('REPLACE INTO product_categories (id, title, icon, sort) VALUES (?,?,?,?)', [$id, $title, (preg_replace('/[^a-z0-9-]/', '', str_in('icon', 40)) ?: 'box'), int_in('sort')]);
    done('دسته‌بندی ذخیره شد.');
}
function a_productCategory_delete(): void
{
    require_staff('catalog');
    $id = str_in('id', 40);
    if (val('SELECT COUNT(*) FROM products WHERE category_id = ?', [$id])) fail('این دسته محصول دارد؛ ابتدا محصولات را جابه‌جا کنید.', 422);
    q('DELETE FROM product_categories WHERE id = ?', [$id]);
    done('دسته‌بندی حذف شد.');
}

// ------------------------------------------------------------------ admin: settings
// Accepts only known keys and coerces each value to the type of its default.
function coerce_like($default, $v)
{
    if (is_bool($default)) return (bool) $v;
    if (is_int($default)) return (int) en_digits((string) $v);
    if (is_float($default)) return (float) en_digits((string) $v);
    if (is_array($default)) return is_array($v) ? $v : $default;
    return is_scalar($v) ? (string) $v : (string) $default;
}
function a_settings_save(): void
{
    require_active('admin');
    $group = str_in('group', 32);
    $defaults = default_settings();
    if (!isset($defaults[$group]) || !is_array($defaults[$group])) fail('بخش تنظیمات نامعتبر است.', 422);
    $value = in('value', []);
    if (!is_array($value)) fail('مقدار نامعتبر است.', 422);
    $current = setting($group);
    sec_log('admin_action', 'تغییر تنظیمات: ' . $group, (int) me()['id']);
    foreach ($defaults[$group] as $k => $d) {
        if (array_key_exists($k, $value)) $current[$k] = coerce_like($d, $value[$k]);
    }
    if ($group === 'roles') {
        foreach (['partner', 'accountant'] as $r) $current[$r] = array_values(array_intersect((array) ($current[$r] ?? []), array_keys(STAFF_SECTIONS)));
    }
    if ($group === 'commission') {
        foreach (['percent', 'newcomerPercent'] as $k) $current[$k] = max(0, min(100, (float) $current[$k]));
        $current['newcomerUntil'] = max(0, (int) $current['newcomerUntil']);
    }
    if ($group === 'theme') {
        foreach (['brand', 'brand2'] as $k) if (!preg_match('/^#[0-9a-fA-F]{6}$/', $current[$k])) $current[$k] = $defaults['theme'][$k];
        if (!in_array($current['defaultTheme'], ['dark', 'light'], true)) $current['defaultTheme'] = 'dark';
    }
    if ($group === 'fest') {
        if (!in_array($current['mode'], ['discount', 'free', 'quota'], true)) $current['mode'] = 'discount';
        $current['percent'] = max(0, min(100, (int) $current['percent']));
        $current['count'] = max(0, min(99, (int) $current['count']));
        $current['days'] = max(0, min(366, (int) $current['days']));
        $current['title'] = mb_substr(trim((string) $current['title']), 0, 60);
        $current['tools'] = array_values(array_intersect(FEST_TOOLS, (array) $current['tools']));
        // a festival (re)starts when switched on or its length changes: the end is counted from now
        $old = setting('fest');
        $running = !empty($old['on']) && !empty($old['start']) && (empty($old['until']) || strtotime($old['until'] . ' UTC') > time());
        if (!empty($current['on']) && (!$running || (int) $old['days'] !== $current['days'] || ($old['mode'] ?? '') !== $current['mode'])) {
            $current['start'] = now();
            $current['until'] = $current['days'] ? gmdate('Y-m-d H:i:s', time() + $current['days'] * 86400) : '';
        }
    }
    if ($group === 'pro') {
        $current['plans'] = array_values(array_filter(array_map(function ($x) {
            if (!is_array($x) || trim((string) ($x['title'] ?? '')) === '') return null;
            return ['id' => substr(preg_replace('/[^a-z0-9]/i', '', (string) ($x['id'] ?? '')), 0, 12) ?: 'p' . substr(md5(json_encode($x)), 0, 5), 'title' => mb_substr(trim((string) $x['title']), 0, 60),
                'months' => max(1, min(36, (int) en_digits((string) ($x['months'] ?? 1)))), 'price' => max(0, (int) en_digits((string) ($x['price'] ?? 0))), 'old' => max(0, (int) en_digits((string) ($x['old'] ?? 0))),
                'business' => !empty($x['business']), 'note' => mb_substr(trim((string) ($x['note'] ?? '')), 0, 40)];
        }, (array) $current['plans'])));
        foreach (['freeQuota', 'proQuota'] as $q) foreach ($defaults['pro'][$q] as $k => $d) $current[$q][$k] = max(0, (int) en_digits((string) ($current[$q][$k] ?? $d)));
        foreach (['studioFiles', 'studioFilesBiz'] as $k) $current[$k] = max(0, min(999, (int) $current[$k]));
        $current['discount'] = max(0, min(50, (int) $current['discount']));
    }
    if ($group === 'delivery') {
        $current['weekdays'] = array_values(array_unique(array_filter(array_map('intval', (array) $current['weekdays']), function ($d) { return $d >= 0 && $d <= 6; })));
        $current['slots'] = array_values(array_filter(array_map(function ($x) {
            if (!is_array($x) || trim((string) ($x['label'] ?? '')) === '') return null;
            $t = function ($v) { $v = en_digits((string) $v); return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : ''; };
            return ['id' => substr(preg_replace('/[^a-z0-9]/i', '', (string) ($x['id'] ?? '')), 0, 20) ?: 's' . substr(md5(json_encode($x)), 0, 6), 'label' => mb_substr(trim((string) $x['label']), 0, 40),
                'from' => $t($x['from'] ?? ''), 'to' => $t($x['to'] ?? ''), 'cap' => max(0, min(999, (int) ($x['cap'] ?? 0))),
                'days' => array_values(array_filter(array_map('intval', (array) ($x['days'] ?? [])), function ($d) { return $d >= 0 && $d <= 6; }))];
        }, (array) $current['slots'])));
        $current['closed'] = array_values(array_filter(array_map(function ($l) { return mb_substr(trim((string) $l), 0, 20); }, (array) $current['closed'])));
        foreach (['minDays' => [0, 60], 'maxDays' => [1, 180], 'changeHours' => [0, 240]] as $k => [$lo, $hi]) $current[$k] = max($lo, min($hi, (int) $current[$k]));
    }
    if ($group === 'orders') {
        $current['deadlines'] = array_values(array_filter(array_map(function ($d) {
            if (!is_array($d) || empty($d['v']) || empty($d['label'])) return null;
            return ['v' => preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $d['v'])), 'label' => mb_substr((string) $d['label'], 0, 40),
                'hint' => mb_substr((string) ($d['hint'] ?? ''), 0, 60), 'mult' => max(0.1, (float) ($d['mult'] ?? 1)),
                'daysMult' => max(0.1, (float) ($d['daysMult'] ?? 1)), 'icon' => preg_replace('/[^a-z0-9-]/', '', (string) ($d['icon'] ?? 'clock'))];
        }, $current['deadlines'])));
        if (!$current['deadlines']) $current['deadlines'] = $defaults['orders']['deadlines'];
        $current['addons'] = array_values(array_filter(array_map(function ($a) {
            if (!is_array($a) || empty($a['v']) || empty($a['label'])) return null;
            return ['v' => preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $a['v'])), 'label' => mb_substr((string) $a['label'], 0, 80), 'pct' => max(0, (float) ($a['pct'] ?? 0))];
        }, $current['addons'])));
        $current['styles'] = array_values(array_filter(array_map(function ($x) { return mb_substr(trim((string) $x), 0, 40); }, (array) $current['styles'])));
        $current['budgets'] = array_values(array_filter(array_map(function ($x) { return mb_substr(trim((string) $x), 0, 60); }, (array) $current['budgets'])));
    }
    if ($group === 'home') {
        $current['morphItems'] = array_values(array_filter(array_map(function ($m) {
            if (!is_array($m)) return null;
            $w = mb_substr(trim((string) ($m['word'] ?? '')), 0, 24);
            return $w === '' ? null : ['word' => $w, 'caption' => mb_substr(trim((string) ($m['caption'] ?? '')), 0, 160)];
        }, (array) $current['morphItems'])));
        if (!$current['morphItems']) $current['morphItems'] = $defaults['home']['morphItems'];
        $current['morphIntro'] = mb_substr(trim((string) $current['morphIntro']), 0, 160);
        $current['morphInterval'] = max(1.5, min(30, (float) $current['morphInterval']));
        $current['packages'] = array_values(array_filter(array_map(function ($p) {
            if (!is_array($p) || empty($p['title'])) return null;
            return ['id' => preg_replace('/[^a-z0-9_-]/', '', strtolower((string) ($p['id'] ?? ''))) ?: 'p' . random_int(100, 999), 'title' => mb_substr((string) $p['title'], 0, 120),
                'price' => (int) en_digits((string) ($p['price'] ?? 0)), 'days' => max(1, (int) en_digits((string) ($p['days'] ?? 1))), 'selected' => !empty($p['selected'])];
        }, $current['packages'])));
    }
    if ($group === 'sms_events') {
        $clean = [];
        foreach (array_keys(sms_events_def()) as $eid) {
            $e = (array) ($current[$eid] ?? []);
            $clean[$eid] = ['on' => !empty($e['on']), 'template' => mb_substr(trim((string) ($e['template'] ?? '')), 0, 60)];
        }
        $current = $clean;
    }
    if (strpos($group, 'bnpl_') === 0) {
        foreach (['min', 'max'] as $k) $current[$k] = max(0, (int) $current[$k]);
        $current['installments'] = max(0, min(24, (int) $current['installments']));
        $current['apiUrl'] = preg_match('~^https://[^\s]+$~', trim((string) $current['apiUrl'])) ? rtrim(trim((string) $current['apiUrl']), '/') : '';
        foreach (['label', 'note'] as $k) $current[$k] = mb_substr(trim((string) $current[$k]), 0, 80);
        if ($current['label'] === '') $current['label'] = $defaults[$group]['label'];
    }
    if ($group === 'tools') {
        $current['disabled'] = array_values(array_intersect(array_map('strval', (array) $current['disabled']), array_keys(BX_TOOLS)));
        $current['blockedDomains'] = array_values(array_filter(array_map(function ($d) {
            return preg_replace('/[^a-z0-9.-]/', '', strtolower(trim((string) $d)));
        }, (array) $current['blockedDomains'])));
        $current['shortGuestDaily'] = max(1, min(1000, (int) $current['shortGuestDaily']));
    }
    if ($group === 'payment' && !in_array($current['driver'], ['test', 'zarinpal', 'zibal'], true)) $current['driver'] = 'test';
    if ($group === 'payment' && $current['default'] !== '' && !isset(PAY_GATEWAYS[$current['default']])) $current['default'] = '';
    if ($group === 'sms' && !in_array($current['driver'], ['none', 'kavenegar', 'smsir'], true)) $current['driver'] = 'none';
    save_setting($group, $current);
    done('تنظیمات ذخیره شد.');
}
// Sends one event SMS with sample values to the admin's own phone
function a_sms_eventTest(): void
{
    $u = require_active('admin');
    $event = str_in('event', 32);
    $defs = sms_events_def();
    if (!isset($defs[$event])) fail('رویداد نامعتبر است.', 422);
    if (setting('sms', 'driver') === 'none' || !setting('sms', 'apiKey')) fail('ابتدا در «تنظیمات ← پیامک» سرویس و کلید API را ذخیره کنید.', 422);
    if (empty((setting('sms_events') ?: [])[$event]['template'])) fail('نام / شناسه الگو برای این رویداد وارد نشده است.', 422);
    $vars = [];
    foreach ($defs[$event][2] as $v) $vars[$v] = SMS_VARS[$v][2];
    $ok = sms_notify($event, (string) $u['phone'], $vars, true);
    $resp = (string) val('SELECT response FROM sms_log ORDER BY id DESC LIMIT 1');
    if (!$ok) fail('ارسال ناموفق بود' . ($resp ? ": $resp" : '') . ' — نام الگو، تأیید الگو در پنل پیامک و اعتبار را بررسی کنید.', 502);
    done('پیامک آزمایشی «' . $defs[$event][0] . '» به شماره شما ارسال شد.');
}
// Checks one gateway: creates a 1,000 Toman wallet top-up and returns its payment URL
function a_payment_test(): void
{
    $u = require_active('admin');
    $id = str_in('id', 16);
    if (!isset(PAY_GATEWAYS[$id])) fail('درگاه نامعتبر است.', 422);
    if (!in_array($id, gw_enabled(), true)) fail('ابتدا تیک «فعال باشد» را بزنید و ذخیره کنید.', 422);
    $url = payment_start((int) $u['id'], 'charge', [], 1000, 'تست درگاه ' . PAY_GATEWAYS[$id], 'gw:' . $id);
    done('اتصال به ' . PAY_GATEWAYS[$id] . ' برقرار شد ✅ برای اطمینان کامل، یک پرداخت ۱٬۰۰۰ تومانی انجام دهید.', ['payUrl' => $url]);
}
// Checks an installment provider's credentials (login only — no purchase)
function a_bnpl_test(): void
{
    require_active('admin');
    $id = str_in('id', 16);
    if (!isset(BNPL_PROVIDERS[$id])) fail('درگاه نامعتبر است.', 422);
    $c = bnpl_cfg($id);
    try {
        if ($id === 'azki') {
            if (empty($c['merchantId']) || empty($c['key'])) fail('Merchant ID و کلید را وارد و ذخیره کنید.', 422);
            [$code, $b] = http_call('POST', bnpl_api($c, 'https://api.azkivam.com') . '/payment/status', ['ticket_id' => 'connection-test'],
                ['Signature: ' . azki_signature('/payment/status', (string) $c['key']), 'MerchantId: ' . $c['merchantId']]);
            if (!$code) fail('سرور ازکی پاسخ نداد؛ اتصال اینترنت هاست را بررسی کنید.', 502);
            if ((int) ($b['rsCode'] ?? -1) === 18 || (int) ($b['rsCode'] ?? -1) === 15) fail('امضا یا دسترسی نامعتبر است؛ Merchant ID و کلید را بررسی کنید.', 502);
            done('ارتباط با ازکی وام برقرار است و امضا پذیرفته شد ✅');
        }
        if ($id === 'tara') { tara_login($c); done('ورود به تارا موفق بود ✅ نام کاربری و رمز درست است.'); }
        $api = bnpl_api($c, ['snapppay' => 'https://fms-gateway-staging.apps.public.teh-1.snappcloud.io', 'torobpay' => 'https://cpg.torobpay.com', 'digipay' => 'https://api.mydigipay.com'][$id]);
        $url = $id === 'digipay' ? "$api/digipay/api/oauth/token" : "$api/api/online/v1/oauth/token";
        $tok = bnpl_oauth($url, $c, $id !== 'snapppay', $id === 'snapppay' ? ['scope' => 'online-merchant'] : []);
        if ($id === 'snapppay') {
            // Step 2: the Eligible service (also proves the server IP is whitelisted)
            [$ec, $eb, $el] = snapp_eligible($api, $tok, 10000000);
            $env = empty($c['apiUrl']) ? 'محیط تست (Stage)' : $api;
            if ($ec < 200 || $ec >= 300) fail('ورود موفق بود اما سرویس Eligible خطا داد: ' . bnpl_detail($ec, $eb) . ' | آدرس: ' . $env . ' | IP خروجی سرور: ' . server_public_ip(), 502);
            done('ورود به اسنپ‌پی و سرویس Eligible موفق بود ✅ | آدرس: ' . $env . ' | eligible=' . var_export($el, true) . ' | آدرس بازگشت: ' . base_url() . '/api/index.php?r=pay.callback');
        }
        done('ورود به ' . BNPL_PROVIDERS[$id] . ' موفق بود ✅ اطلاعات پذیرنده درست است.');
    } catch (RuntimeException $e) {
        $extra = '';
        if ($id === 'snapppay') $extra = ' | آدرس: ' . (empty($c['apiUrl']) ? 'محیط تست (Stage)' : bnpl_api($c, '')) . ' | IP خروجی سرور: ' . server_public_ip();
        fail('ورود ناموفق بود. ' . $e->getMessage() . $extra, 502);
    }
}
function a_sms_test(): void
{
    $u = require_active('admin');
    if (!otp_enabled()) fail('ابتدا سرویس پیامک (یا توکن api.ir) را ذخیره کنید.', 422);
    if (!sms_send_code($u['phone'], '12345')) fail('ارسال ناموفق بود؛ کلید، الگو و اعتبار پنل پیامک را بررسی کنید.', 502);
    done('پیامک آزمایشی به شماره شما ارسال شد.');
}

// ------------------------------------------------------------------ product reviews (admin)
function a_review_list(): void
{
    $u = require_active('seller', ...STAFF_ROLES);
    $where = staff_can($u, 'catalog') ? '1 = 1' : 'p.seller_id = ' . (int) $u['id'];
    $list = rows("SELECT r.*, u.name uname, p.title ptitle FROM product_reviews r JOIN users u ON u.id = r.user_id JOIN products p ON p.id = r.product_id WHERE $where ORDER BY r.id DESC LIMIT 300");
    out(['reviews' => array_map(function ($r) { return review_out($r, true); }, $list)]);
}
function review_owned(array $u): array
{
    $r = row('SELECT r.*, p.seller_id FROM product_reviews r JOIN products p ON p.id = r.product_id WHERE r.id = ?', [int_in('id')]);
    if (!$r || (!staff_can($u, 'catalog') && (int) $r['seller_id'] !== (int) $u['id'])) fail('نظر پیدا نشد.', 404);
    return $r;
}
function a_review_toggle(): void
{
    $u = require_staff('catalog');
    $r = review_owned($u);
    update('product_reviews', ['hidden' => (int) $r['hidden'] ? 0 : 1], 'id = ?', [$r['id']]);
    product_rating_refresh((int) $r['product_id']);
    done((int) $r['hidden'] ? 'نظر نمایش داده شد.' : 'نظر مخفی شد.');
}
function a_review_reply(): void
{
    $u = require_active('seller', ...STAFF_ROLES);
    $r = review_owned($u);
    $text = str_in('reply', 1500);
    update('product_reviews', ['reply' => $text !== '' ? $text : null], 'id = ?', [$r['id']]);
    if ($text !== '') notify((int) $r['user_id'], 'به نظر شما درباره محصول پاسخ داده شد.', 'shop.html?product=' . $r['product_id']);
    done('پاسخ ذخیره شد.');
}
function a_review_delete(): void
{
    $u = require_staff('catalog');
    $r = review_owned($u);
    q('DELETE FROM product_reviews WHERE id = ?', [$r['id']]);
    product_rating_refresh((int) $r['product_id']);
    done('نظر حذف شد.');
}

// ------------------------------------------------------------------ blog (admin)
function post_out(array $p, bool $full = false): array
{
    $o = ['id' => (int) $p['id'], 'slug' => $p['slug'], 'title' => $p['title'], 'excerpt' => (string) $p['excerpt'], 'cover' => $p['cover'], 'category' => $p['category'],
        'tags' => jdec($p['tags'], []) ?: [], 'status' => $p['status'], 'views' => (int) $p['views'], 'seoTitle' => $p['seo_title'], 'seoDesc' => $p['seo_desc'], 'focus' => (string) ($p['focus_kw'] ?? ''),
        'publishedAt' => ms($p['published_at']), 'updatedAt' => ms($p['updated_at'])];
    if ($full) $o['body'] = (string) $p['body'];
    return $o;
}
function a_post_list(): void
{
    require_staff('blog');
    out(['posts' => array_map('post_out', rows('SELECT * FROM posts ORDER BY COALESCE(published_at, created_at) DESC LIMIT 500'))]);
}
function a_post_get(): void
{
    require_staff('blog');
    $p = row('SELECT * FROM posts WHERE id = ?', [int_in('id')]);
    if (!$p) fail('مطلب پیدا نشد.', 404);
    out(['post' => post_out($p, true)]);
}
function post_slug(string $s): string
{
    $s = mb_strtolower(trim(en_digits($s)));
    $s = preg_replace('/[\x{200C}\s_]+/u', '-', $s);
    $s = preg_replace('/[^\p{L}\p{N}-]+/u', '', $s);
    return trim(preg_replace('/-+/', '-', $s), '-') ?: 'post';
}
function a_post_save(): void
{
    $u = require_staff('blog');
    require_once __DIR__ . '/seo.php';
    $id = int_in('id');
    $title = str_in('title', 255);
    if (mb_strlen($title) < 3) fail('عنوان مطلب را بنویسید.', 422);
    $slug = post_slug(str_in('slug', 190) ?: $title);
    $base = $slug;
    for ($i = 2; val('SELECT id FROM posts WHERE slug = ? AND id <> ?', [$slug, $id]); $i++) $slug = $base . '-' . $i;
    $status = str_in('status', 12) === 'published' ? 'published' : 'draft';
    $tags = array_values(array_unique(array_filter(array_map('trim', preg_split('/[,،#]/u', str_in('tags', 500))))));
    $pub = str_in('publishedAt', 30);
    $pubAt = $pub !== '' && strtotime($pub) ? gmdate('Y-m-d H:i:s', strtotime($pub)) : null;
    $data = ['title' => $title, 'slug' => $slug, 'excerpt' => str_in('excerpt', 600), 'body' => seo_clean_html((string) in('body', '')), 'category' => str_in('category', 80),
        'tags' => jenc($tags), 'status' => $status, 'seo_title' => str_in('seoTitle', 255), 'seo_desc' => str_in('seoDesc', 400), 'focus_kw' => str_in('focus', 120), 'updated_at' => now()];
    $old = $id ? row('SELECT * FROM posts WHERE id = ?', [$id]) : null;
    if ($id && !$old) fail('مطلب پیدا نشد.', 404);
    if ($status === 'published') $data['published_at'] = $pubAt ?: ($old['published_at'] ?? null) ?: now();
    elseif ($pubAt) $data['published_at'] = $pubAt;
    if ($old) update('posts', $data, 'id = ?', [$id]);
    else $id = insert('posts', $data + ['author_id' => $u['id'], 'views' => 0, 'created_at' => now()]);
    $cover = uploaded_files('cover')[0] ?? null;
    if ($cover || in('removeCover')) {
        if (!empty($old['cover'])) delete_file_row((int) $old['cover']);
        update('posts', ['cover' => $cover ? (string) store_upload($cover, 'blog', $id, (int) $u['id'])['id'] : null], 'id = ?', [$id]);
    }
    out(['ok' => true, 'id' => $id, 'slug' => $slug, 'message' => $status === 'published' ? 'مطلب منتشر شد.' : 'پیش‌نویس ذخیره شد.']);
}
function a_post_delete(): void
{
    require_staff('blog');
    $p = row('SELECT * FROM posts WHERE id = ?', [int_in('id')]);
    if (!$p) fail('مطلب پیدا نشد.', 404);
    foreach (rows("SELECT id FROM files WHERE kind = 'blog' AND ref_id = ?", [$p['id']]) as $f) delete_file_row((int) $f['id']);
    q('DELETE FROM posts WHERE id = ?', [$p['id']]);
    done('مطلب حذف شد.');
}
// Image inside a post body → public URL
function a_post_image(): void
{
    $u = require_staff('blog');
    $f = uploaded_files('image')[0] ?? null;
    if (!$f || !preg_match('/\.(jpe?g|png|webp|gif)$/i', (string) $f['name'])) fail('یک تصویر JPG، PNG یا WebP انتخاب کنید.', 422);
    $r = store_upload($f, 'blog', int_in('id') ?: null, (int) $u['id']);
    out(['url' => 'api/index.php?r=file&id=' . $r['id']]);
}
