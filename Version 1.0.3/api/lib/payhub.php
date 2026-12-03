<?php
// BEHIX — payments hub: the customer's payment-result page (signed link) with retry,
// and the admin payment ledger (filters by method / status / date) with Excel export.
if (!defined('BX')) { http_response_code(403); exit; }
require_once __DIR__ . '/gateways.php';

const PAY_PURPOSES = ['charge' => 'شارژ کیف پول', 'order' => 'سفارش خدمات', 'cart' => 'خرید از فروشگاه', 'pro' => 'اشتراک', 'studio' => 'استودیو'];
const PAY_KINDS = ['bnpl' => 'قسطی / اعتباری', 'gateway' => 'درگاه (نقدی)', 'wallet' => 'کیف پول', 'test' => 'آزمایشی'];
const PAY_STATUS = ['paid' => 'موفق', 'failed' => 'ناموفق', 'pending' => 'در انتظار'];

// A payment link that can be opened without being logged in (the browser may have lost the session on the way back)
function pay_sig(int $pid): string
{
    return substr(hash_hmac('sha256', 'payres|' . $pid, (string) (bx_config()['secret'] ?? 'bx')), 0, 20);
}
function pay_result_url(int $pid): string
{
    return base_url() . '/pay-result.html?pid=' . $pid . '&sig=' . pay_sig($pid);
}
function pay_kind(string $driver): string
{
    return isset(BNPL_PROVIDERS[$driver]) ? 'bnpl' : ($driver === 'test' ? 'test' : ($driver === 'wallet' ? 'wallet' : 'gateway'));
}
function pay_driver_label(string $d): string
{
    if (isset(BNPL_PROVIDERS[$d])) return BNPL_PROVIDERS[$d];
    if (isset(PAY_GATEWAYS[$d])) return PAY_GATEWAYS[$d];
    return $d === 'test' ? 'درگاه آزمایشی' : ($d === 'wallet' ? 'کیف پول' : $d);
}
function pay_fa_date(string $utc): array
{
    try {
        $d = new DateTime($utc, new DateTimeZone('UTC'));
        $d->setTimezone(new DateTimeZone('Asia/Tehran'));
        [$jy, $jm, $jd] = gregorian_to_jalali((int) $d->format('Y'), (int) $d->format('n'), (int) $d->format('j'));
        return [sprintf('%04d/%02d/%02d', $jy, $jm, $jd), $d->format('H:i')];
    } catch (Throwable $e) { return [$utc, '']; }
}

// What each payment was for: [description, related code] keyed by payment id (batched, no N+1)
function pay_describe(array $pays): array
{
    $ids = ['o' => [], 'i' => [], 'g' => [], 'p' => []];
    foreach ($pays as $p) {
        $r = jdec($p['ref'] ?? '', []);
        if (!empty($r['orderId'])) $ids['o'][] = (int) $r['orderId'];
        if (!empty($r['itemId'])) $ids['i'][] = (int) $r['itemId'];
        if (!empty($r['pageId'])) $ids['g'][] = (int) $r['pageId'];
        foreach ((array) ($r['items'] ?? []) as $x) $ids['p'][] = (int) $x;
    }
    $load = function (string $sql, array $list) {
        $list = array_values(array_unique(array_filter(array_map('intval', $list))));
        return $list ? array_column(rows(str_replace('{IDS}', implode(',', $list), $sql)), null, 'id') : [];
    };
    $O = $load('SELECT id, code, title FROM orders WHERE id IN ({IDS})', $ids['o']);
    $I = $load('SELECT id, kind, title FROM studio_items WHERE id IN ({IDS})', $ids['i']);
    $G = $load('SELECT id, kind, slug, title FROM pages WHERE id IN ({IDS})', $ids['g']);
    $P = $load('SELECT id, title FROM products WHERE id IN ({IDS})', $ids['p']);
    $out = [];
    foreach ($pays as $p) {
        $r = jdec($p['ref'] ?? '', []);
        $desc = PAY_PURPOSES[$p['purpose']] ?? (string) $p['purpose'];
        $rel = '';
        if ($p['purpose'] === 'order' && isset($O[(int) ($r['orderId'] ?? 0)])) {
            $o = $O[(int) $r['orderId']]; $rel = (string) $o['code']; $desc = 'سفارش ' . $o['code'] . ' — ' . $o['title'];
        } elseif ($p['purpose'] === 'studio' && isset($I[(int) ($r['itemId'] ?? 0)])) {
            $i = $I[(int) $r['itemId']]; $rel = 'طرح ' . $i['id'];
            $desc = 'استودیو: ' . (STUDIO_KINDS[$i['kind']] ?? $i['kind']) . ' — ' . $i['title'];
        } elseif ($p['purpose'] === 'studio' && isset($G[(int) ($r['pageId'] ?? 0)])) {
            $g = $G[(int) $r['pageId']]; $rel = '/c/' . $g['slug'];
            $desc = 'اشتراک ' . (PAGE_KINDS[$g['kind']] ?? 'صفحه') . ' (' . (($r['plan'] ?? '') === 'year' ? 'سالانه' : 'ماهانه') . ') — ' . $g['slug'];
        } elseif ($p['purpose'] === 'cart') {
            $t = [];
            foreach ((array) ($r['items'] ?? []) as $x) if (isset($P[(int) $x])) $t[] = $P[(int) $x]['title'];
            if ($t) $desc = 'فروشگاه: ' . mb_substr(implode('، ', $t), 0, 160);
        } elseif ($p['purpose'] === 'pro') {
            $desc = 'اشتراک X PRO' . (!empty($r['plan']) ? ' (' . (string) $r['plan'] . ')' : '');
        }
        $out[(int) $p['id']] = [$desc, $rel];
    }
    return $out;
}

// Only same-site pages may be used as a "continue" target
function pay_safe_next(string $u): string
{
    return preg_match('~^[a-z0-9\-]+\.html(\?[\w=&%.\-]*)?(#[\w/\-]*)?$~i', $u) ? $u : '';
}

// ------------------------------------------------------------------ customer: result page
function r_pay_result(): void
{
    $pid = (int) ($_GET['pid'] ?? 0);
    $p = row('SELECT * FROM payments WHERE id = ?', [$pid]);
    if (!$p || !hash_equals(pay_sig($pid), (string) ($_GET['sig'] ?? ''))) fail('این پیوند پرداخت معتبر نیست.', 404);
    $ref = jdec($p['ref'], []);
    [$desc, $rel] = pay_describe([$p])[$pid];
    $fee = (int) ($p['fee'] ?? 0);
    $base = max(0, (int) $p['amount'] - $fee);
    $viewer = me();
    $methods = [];
    if ($p['status'] !== 'paid') {
        foreach (gw_enabled() as $g) $methods[] = ['id' => $g, 'label' => PAY_GATEWAYS[$g], 'kind' => 'gateway', 'same' => $g === $p['driver']];
        if ($p['purpose'] !== 'charge') {
            [$allowed, $pct] = bnpl_rule($p['purpose'], $ref);
            if ($allowed) {
                $bfee = $pct > 0 ? (int) round($base * $pct / 100) : 0;
                foreach (bnpl_available($base + $bfee) as $b) $methods[] = ['id' => $b, 'label' => BNPL_PROVIDERS[$b], 'kind' => 'bnpl', 'same' => $b === $p['driver']];
            }
        }
        if (!$methods && test_pay_allowed((int) $p['user_id'])) $methods[] = ['id' => 'test', 'label' => 'درگاه آزمایشی', 'kind' => 'test', 'same' => $p['driver'] === 'test'];
    }
    $go = ['charge' => ['dashboard.html#wallet', 'کیف پول'], 'order' => ['dashboard.html#orders', 'سفارش‌ها'], 'cart' => ['dashboard.html#downloads', 'دانلودها'],
        'studio' => ['dashboard.html#studio', 'ساخته‌های من'], 'pro' => ['dashboard.html#pro', 'اشتراک']][$p['purpose']] ?? ['dashboard.html', 'پنل کاربری'];
    $back = pay_safe_next((string) ($ref['back'] ?? ''));
    out([
        'status' => $p['status'], 'statusLabel' => PAY_STATUS[$p['status']] ?? $p['status'], 'id' => (int) $p['id'],
        'amount' => (int) $p['amount'], 'fee' => $fee, 'purpose' => $p['purpose'], 'purposeTitle' => PAY_PURPOSES[$p['purpose']] ?? '',
        'desc' => $desc, 'rel' => $rel, 'driver' => $p['driver'], 'driverLabel' => pay_driver_label($p['driver']), 'kind' => pay_kind($p['driver']),
        'refId' => (string) ($p['ref_id'] ?? ''), 'at' => ms($p['created_at']),
        'mine' => $viewer && (int) $viewer['id'] === (int) $p['user_id'], 'loggedIn' => (bool) $viewer,
        'methods' => $methods, 'next' => $back ?: $go[0], 'nextLabel' => $back ? 'ادامه' : $go[1],
    ]);
}
// Pay the same thing again, with the same or another method
function a_pay_retry(): void
{
    $u = require_user();
    $p = row('SELECT * FROM payments WHERE id = ? AND user_id = ?', [int_in('pid'), (int) $u['id']]);
    if (!$p) fail('پرداخت پیدا نشد.', 404);
    if ($p['status'] === 'paid') fail('این پرداخت قبلاً با موفقیت انجام شده است.', 409);
    $ref = jdec($p['ref'], []);
    // it may have been settled in the meantime (e.g. from the wallet)
    if (!empty($ref['itemId']) && val('SELECT paid FROM studio_items WHERE id = ?', [(int) $ref['itemId']])) fail('این طرح قبلاً خریداری شده است.', 409);
    if (!empty($ref['orderId']) && val('SELECT paid FROM orders WHERE id = ?', [(int) $ref['orderId']])) fail('این سفارش قبلاً پرداخت شده است.', 409);
    $method = str_in('method', 16) ?: (string) $p['driver'];
    $base = max(0, (int) $p['amount'] - (int) ($p['fee'] ?? 0));
    update('payments', ['status' => 'failed'], 'id = ? AND status = ?', [(int) $p['id'], 'pending']);
    out(['redirect' => payment_start((int) $u['id'], (string) $p['purpose'], $ref, $base, 'پرداخت مجدد — ' . (PAY_PURPOSES[$p['purpose']] ?? ''), $method)]);
}

// ------------------------------------------------------------------ admin: ledger
function payhub_filters(): array
{
    $d = function ($v) { return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : ''; };
    return ['kind' => str_in('kind', 10), 'status' => str_in('status', 10), 'purpose' => str_in('purpose', 10), 'driver' => str_in('driver', 16),
        'q' => trim(str_in('q', 60)), 'from' => $d(str_in('from', 10)), 'to' => $d(str_in('to', 10))];
}
function pay_wallet_purpose(string $note): string
{
    if (strpos($note, 'استودیو') !== false || strpos($note, 'اشتراک کارت') !== false || strpos($note, 'اشتراک منو') !== false) return 'studio';
    return strpos($note, 'سفارش') !== false ? 'order' : '';
}
// Every payment (gateway, installment, test) plus the purchases paid only from the wallet
function payhub_rows(array $f, int $cap = 20000): array
{
    $rows = [];
    $drv = function (string $k) { return $k === 'bnpl' ? array_keys(BNPL_PROVIDERS) : ($k === 'gateway' ? array_keys(PAY_GATEWAYS) : ($k === 'test' ? ['test'] : [])); };
    if ($f['kind'] !== 'wallet') {
        $w = ['1 = 1']; $a = [];
        if ($f['kind'] && $drv($f['kind'])) { $l = $drv($f['kind']); $w[] = 'p.driver IN (' . implode(',', array_fill(0, count($l), '?')) . ')'; $a = array_merge($a, $l); }
        if ($f['driver']) { $w[] = 'p.driver = ?'; $a[] = $f['driver']; }
        if ($f['status'] && isset(PAY_STATUS[$f['status']])) { $w[] = 'p.status = ?'; $a[] = $f['status']; }
        if ($f['purpose']) { $w[] = 'p.purpose = ?'; $a[] = $f['purpose']; }
        if ($f['from']) { $w[] = 'p.created_at >= ?'; $a[] = $f['from'] . ' 00:00:00'; }
        if ($f['to']) { $w[] = 'p.created_at < ?'; $a[] = gmdate('Y-m-d', strtotime($f['to'] . ' UTC') + 86400) . ' 00:00:00'; }
        if ($f['q'] !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $f['q']) . '%';
            $w[] = '(u.name LIKE ? OR u.phone LIKE ? OR p.authority LIKE ? OR p.ref_id LIKE ? OR p.id = ?)';
            $a = array_merge($a, [$like, $like, $like, $like, (int) $f['q']]);
        }
        $list = rows('SELECT p.*, u.name uname, u.phone uphone FROM payments p LEFT JOIN users u ON u.id = p.user_id WHERE ' . implode(' AND ', $w) . ' ORDER BY p.id DESC LIMIT ' . (int) $cap, $a);
        $desc = pay_describe($list);
        foreach ($list as $p) {
            $rows[] = ['key' => 'P' . $p['id'], 'src' => 'payment', 'id' => (int) $p['id'], 'at' => $p['created_at'], 'userId' => (int) $p['user_id'], 'user' => (string) $p['uname'], 'phone' => (string) $p['uphone'],
                'purpose' => $p['purpose'], 'purposeTitle' => PAY_PURPOSES[$p['purpose']] ?? $p['purpose'], 'desc' => $desc[(int) $p['id']][0], 'rel' => $desc[(int) $p['id']][1],
                'amount' => (int) $p['amount'], 'fee' => (int) ($p['fee'] ?? 0), 'driver' => $p['driver'], 'driverLabel' => pay_driver_label($p['driver']), 'kind' => pay_kind($p['driver']),
                'status' => $p['status'], 'authority' => (string) $p['authority'], 'refId' => (string) $p['ref_id']];
        }
    }
    // Wallet-only purchases: a purchase made right after an online payment credited the wallet belongs to that payment
    if (($f['kind'] === '' || $f['kind'] === 'wallet') && ($f['status'] === '' || $f['status'] === 'paid') && !$f['driver']) {
        $w = ["t.type IN ('purchase', 'payment')", 't.amount < 0',
            "NOT EXISTS (SELECT 1 FROM transactions c WHERE c.user_id = t.user_id AND c.type = 'charge' AND c.note = 'پرداخت آنلاین' AND ABS(TIMESTAMPDIFF(SECOND, c.created_at, t.created_at)) <= 3)"];
        $a = [];
        if ($f['from']) { $w[] = 't.created_at >= ?'; $a[] = $f['from'] . ' 00:00:00'; }
        if ($f['to']) { $w[] = 't.created_at < ?'; $a[] = gmdate('Y-m-d', strtotime($f['to'] . ' UTC') + 86400) . ' 00:00:00'; }
        if ($f['q'] !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $f['q']) . '%';
            $w[] = '(u.name LIKE ? OR u.phone LIKE ? OR t.note LIKE ?)';
            $a = array_merge($a, [$like, $like, $like]);
        }
        foreach (rows('SELECT t.*, u.name uname, u.phone uphone FROM transactions t LEFT JOIN users u ON u.id = t.user_id WHERE ' . implode(' AND ', $w) . ' ORDER BY t.id DESC LIMIT ' . (int) $cap, $a) as $t) {
            $pu = pay_wallet_purpose((string) $t['note']);
            if ($f['purpose'] && $f['purpose'] !== $pu) continue;
            $rows[] = ['key' => 'W' . $t['id'], 'src' => 'wallet', 'id' => (int) $t['id'], 'at' => $t['created_at'], 'userId' => (int) $t['user_id'], 'user' => (string) $t['uname'], 'phone' => (string) $t['uphone'],
                'purpose' => $pu, 'purposeTitle' => PAY_PURPOSES[$pu] ?? 'خرید از کیف پول', 'desc' => (string) $t['note'], 'rel' => '',
                'amount' => -(int) $t['amount'], 'fee' => 0, 'driver' => 'wallet', 'driverLabel' => 'کیف پول', 'kind' => 'wallet', 'status' => 'paid', 'authority' => '', 'refId' => ''];
        }
    }
    usort($rows, function ($x, $y) { return strcmp($y['at'], $x['at']) ?: strcmp($y['key'], $x['key']); });
    return array_slice($rows, 0, $cap);
}
function payhub_out(array $r): array
{
    return ['key' => $r['key'], 'id' => $r['id'], 'at' => ms($r['at']), 'user' => $r['user'], 'phone' => $r['phone'], 'userId' => $r['userId'],
        'purpose' => $r['purpose'], 'purposeTitle' => $r['purposeTitle'], 'desc' => $r['desc'], 'rel' => $r['rel'], 'amount' => $r['amount'], 'fee' => $r['fee'],
        'driver' => $r['driver'], 'driverLabel' => $r['driverLabel'], 'kind' => $r['kind'], 'kindLabel' => PAY_KINDS[$r['kind']] ?? $r['kind'],
        'status' => $r['status'], 'statusLabel' => PAY_STATUS[$r['status']] ?? $r['status'], 'authority' => $r['authority'], 'refId' => $r['refId']];
}
function payhub_stats(array $rows): array
{
    $s = ['byKind' => [], 'byDriver' => [], 'paidN' => 0, 'paidSum' => 0, 'feeSum' => 0, 'failedN' => 0, 'pendingN' => 0];
    foreach (array_keys(PAY_KINDS) as $k) $s['byKind'][$k] = ['n' => 0, 'sum' => 0, 'failed' => 0];
    foreach ($rows as $r) {
        if ($r['status'] === 'failed') { $s['failedN']++; $s['byKind'][$r['kind']]['failed']++; continue; }
        if ($r['status'] === 'pending') { $s['pendingN']++; continue; }
        $s['paidN']++; $s['paidSum'] += $r['amount']; $s['feeSum'] += $r['fee'];
        $s['byKind'][$r['kind']]['n']++; $s['byKind'][$r['kind']]['sum'] += $r['amount'];
        $d = $r['driver'];
        if (!isset($s['byDriver'][$d])) $s['byDriver'][$d] = ['label' => $r['driverLabel'], 'kind' => $r['kind'], 'n' => 0, 'sum' => 0];
        $s['byDriver'][$d]['n']++; $s['byDriver'][$d]['sum'] += $r['amount'];
    }
    return $s;
}
function a_pay_list(): void
{
    require_staff('finance');
    $f = payhub_filters();
    $rows = payhub_rows($f);
    $size = 40;
    $pages = max(1, (int) ceil(count($rows) / $size));
    $page = min($pages, max(1, int_in('page') ?: 1));
    $drivers = [];
    foreach (BNPL_PROVIDERS as $id => $n) $drivers[] = ['id' => $id, 'label' => $n, 'kind' => 'bnpl'];
    foreach (PAY_GATEWAYS as $id => $n) $drivers[] = ['id' => $id, 'label' => $n, 'kind' => 'gateway'];
    $drivers[] = ['id' => 'test', 'label' => 'درگاه آزمایشی', 'kind' => 'test'];
    out(['rows' => array_map('payhub_out', array_slice($rows, ($page - 1) * $size, $size)), 'total' => count($rows), 'page' => $page, 'pages' => $pages,
        'stats' => payhub_stats($rows), 'drivers' => $drivers, 'purposes' => PAY_PURPOSES, 'kinds' => PAY_KINDS, 'statuses' => PAY_STATUS, 'capped' => count($rows) >= 20000]);
}

// ------------------------------------------------------------------ Excel (.xlsx, no library)
function xl_col(int $i): string
{
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s;
    return $s;
}
// $sheets: [title => ['widths' => [...], 'rows' => [[cell, ...], ...]]] — row 0 is the header; a cell is a string or a number
function payhub_xlsx(array $sheets): string
{
    require_once __DIR__ . '/render/office.php';
    $files = [];
    $ct = '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
    $wb = ''; $wrels = ''; $n = 0;
    foreach ($sheets as $title => $sh) {
        $n++;
        $ct .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $wb .= '<sheet name="' . ox_esc(mb_substr(preg_replace('/[\[\]:*?\/\\\\]/u', ' ', (string) $title), 0, 31)) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        $wrels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
        $cols = '';
        foreach ($sh['widths'] as $i => $w) $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . (int) $w . '" customWidth="1"/>';
        $data = '';
        foreach ($sh['rows'] as $ri => $row) {
            $data .= '<row r="' . ($ri + 1) . '"' . ($ri === 0 ? ' ht="24" customHeight="1"' : '') . '>';
            foreach ($row as $ci => $v) {
                $ref = xl_col($ci) . ($ri + 1);
                if ($ri === 0) $data .= '<c r="' . $ref . '" s="1" t="inlineStr"><is><t>' . ox_esc((string) $v) . '</t></is></c>';
                elseif (is_int($v) || is_float($v)) $data .= '<c r="' . $ref . '" s="2"><v>' . $v . '</v></c>';
                else $data .= '<c r="' . $ref . '" s="3" t="inlineStr"><is><t xml:space="preserve">' . ox_esc((string) $v) . '</t></is></c>';
            }
            $data .= '</row>';
        }
        $last = xl_col(max(0, count($sh['rows'][0] ?? [0]) - 1)) . max(1, count($sh['rows']));
        $files['xl/worksheets/sheet' . $n . '.xml'] = OX_XML . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView rightToLeft="1" workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>' . $cols . '</cols><sheetData>' . $data . '</sheetData><autoFilter ref="A1:' . $last . '"/></worksheet>';
    }
    $files['[Content_Types].xml'] = OX_XML . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>' . $ct . '</Types>';
    $files['_rels/.rels'] = OX_XML . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';
    $files['xl/workbook.xml'] = OX_XML . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $wb . '</sheets></workbook>';
    $files['xl/_rels/workbook.xml.rels'] = OX_XML . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $wrels . '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
    $files['xl/styles.xml'] = OX_XML . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Tahoma"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Tahoma"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFFF7A1A"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf><xf numFmtId="3" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf></cellXfs></styleSheet>';
    return ox_zip($files);
}
function a_pay_export(): void
{
    require_staff('finance');
    rate_limit('pay-export', 20, 600);
    $f = payhub_filters();
    $rows = payhub_rows($f);
    $head = ['شناسه', 'تاریخ (شمسی)', 'ساعت', 'تاریخ میلادی (UTC)', 'نام کاربر', 'موبایل', 'بابت', 'شرح / سفارش', 'کد مرتبط', 'مبلغ کل (تومان)', 'کارمزد (تومان)', 'مبلغ خالص (تومان)',
        'روش پرداخت', 'نوع پرداخت', 'وضعیت', 'کد پیگیری درگاه', 'شماره مرجع'];
    $data = [$head];
    foreach ($rows as $r) {
        [$jd, $jt] = pay_fa_date($r['at']);
        $data[] = [$r['key'], $jd, $jt, $r['at'], $r['user'], $r['phone'], $r['purposeTitle'], $r['desc'], $r['rel'], $r['amount'], $r['fee'], $r['amount'] - $r['fee'],
            $r['driverLabel'], PAY_KINDS[$r['kind']] ?? $r['kind'], PAY_STATUS[$r['status']] ?? $r['status'], $r['authority'], $r['refId']];
    }
    $st = payhub_stats($rows);
    $sum = [['نوع / روش پرداخت', 'تعداد پرداخت موفق', 'جمع مبلغ (تومان)', 'پرداخت ناموفق']];
    foreach ($st['byKind'] as $k => $x) $sum[] = [PAY_KINDS[$k], $x['n'], $x['sum'], $x['failed']];
    $sum[] = ['جمع کل', $st['paidN'], $st['paidSum'], $st['failedN']];
    $sum[] = ['', '', '', ''];
    $sum[] = ['به تفکیک روش', 'تعداد', 'جمع مبلغ (تومان)', 'نوع'];
    foreach ($st['byDriver'] as $x) $sum[] = [$x['label'], $x['n'], $x['sum'], PAY_KINDS[$x['kind']] ?? ''];
    $xlsx = payhub_xlsx([
        'پرداخت‌ها' => ['widths' => [9, 13, 8, 20, 22, 14, 16, 48, 16, 16, 14, 16, 18, 16, 11, 26, 20], 'rows' => $data],
        'خلاصه' => ['widths' => [28, 20, 22, 18], 'rows' => $sum],
    ]);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header("Content-Disposition: attachment; filename=\"payments.xlsx\"; filename*=UTF-8''" . rawurlencode('پرداخت‌ها-' . gmdate('Y-m-d') . '.xlsx'));
    header('Content-Length: ' . strlen($xlsx));
    header('Cache-Control: no-store');
    echo $xlsx;
    exit;
}
