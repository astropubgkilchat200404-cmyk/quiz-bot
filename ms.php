<?php
/*
 * Milliy sertifikat (BMBA) formatidagi mashq variantlari:
 *  - o'quvchi variantni tanlaydi va PDF ni oladi (kalit sahifasisiz)
 *  - javoblarini chatga yozadi: 1–35 harflar, 36–40 sonlar
 *  - bot kalit bilan solishtiradi; 80% va undan yuqori bo'lsa BioKimyoAtm sertifikati beriladi
 *  - 41–43 (yozma ish) to'g'ri javoblari o'quvchiga solishtirish uchun ko'rsatiladi
 */

define('MS_BRAND', 'BioKimyoAtm');
define('MS_PASS', 80);

function ms_keys()
{
    static $k = null;
    if ($k === null) $k = json_decode(@file_get_contents(__DIR__ . '/ms_keys.json'), true) ?: [];
    return $k;
}
function vname($v) { return 'V-' . str_pad((string)$v, 2, '0', STR_PAD_LEFT); }

/** Faylni Telegram'ga yuklaydi (multipart). file_id keshda bo'lsa, qayta yuklamaydi. */
function tg_file($method, $params, $field, $path, $cacheKey = null)
{
    if ($cacheKey) {
        $ids = load('', 'file_ids') ?: [];
        if (!empty($ids[$cacheKey])) {
            $r = tg($method, $params + [$field => $ids[$cacheKey]]);
            if ($r) return $r;
        }
    }
    $post = [];
    foreach ($params as $k => $v) $post[$k] = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v;
    $post[$field] = new CURLFile($path);
    $ch = curl_init('https://api.telegram.org/bot' . BOT_TOKEN . '/' . $method);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_POSTFIELDS => $post]);
    $res = curl_exec($ch);
    curl_close($ch);
    $j = json_decode((string)$res, true);
    if (!$j || empty($j['ok'])) { error_log('TG file ' . $method . ': ' . $res); $GLOBALS['TG_ERR'] = $j['description'] ?? 'yuklanmadi'; return null; }
    $r = $j['result'];
    if ($cacheKey) {
        $fid = isset($r['document']) ? $r['document']['file_id'] : (isset($r['photo']) ? end($r['photo'])['file_id'] : null);
        if ($fid) { $ids = load('', 'file_ids') ?: []; $ids[$cacheKey] = $fid; store('', 'file_ids', $ids); }
    }
    return $r;
}

// ---------- Menyu ----------
function ms_menu($chat)
{
    $btns = [];
    foreach (array_keys(ms_keys()) as $v) $btns[] = btn(vname($v), 'ms:v:' . $v);
    $rows = array_chunk($btns, 4);
    say($chat, "🎓 <b>Sertifikat testi</b>\nMilliy sertifikat (BMBA) formatidagi biologiya mashq variantlari: 43 ta topshiriq, 180 daqiqa.\n\n"
        . "1) Variantni tanlang, bot sizga PDF faylini yuboradi.\n2) Testni yechib, javoblaringizni shu chatga yozasiz.\n"
        . "3) Bot darhol tekshiradi. <b>" . MS_PASS . "%</b> va undan yuqori natija uchun " . MS_BRAND . " sertifikati beriladi (har variantda birinchi urinish hisobga olinadi).\n\nVariantni tanlang:", kb($rows));
}

function ms_send_variant($chat, $v)
{
    $K = ms_keys();
    if (!isset($K[$v])) return say($chat, 'Bunday variant yo\'q.');
    $file = __DIR__ . '/ms/V' . str_pad((string)$v, 2, '0', STR_PAD_LEFT) . '.pdf';
    $cap = '📄 <b>Biologiya, ' . vname($v) . "</b>\n43 ta topshiriq · 180 daqiqa\n\nYechib bo'lgach, pastdagi tugmani bosing va javoblaringizni yuboring.";
    $r = tg_file('sendDocument', ['chat_id' => $chat, 'caption' => $cap, 'parse_mode' => 'HTML',
        'reply_markup' => ['inline_keyboard' => [[btn('✅ Javoblarni yuborish', 'ms:a:' . $v)]]]], 'document', $file, 'ms' . $v);
    if (!$r) say($chat, '⚠️ Faylni yuborib bo\'lmadi: ' . h($GLOBALS['TG_ERR'] ?? ''));
}

function ms_ask_part1($chat, $uid, $v)
{
    $st = user_state($uid);
    $st['step'] = 'ms1'; $st['ms'] = ['v' => $v];
    set_state($uid, $st);
    say($chat, "✍️ <b>" . vname($v) . " — 1-qadam</b>\n\n<b>1–35</b> topshiriqlar javoblarini bitta xabarda yuboring.\n\n"
        . "Masalan, harflarni ketma-ket yozing:\n<code>abdcabcdabcdabcdabcdabcdabcdabcdabc</code>\n"
        . "yoki raqamlari bilan yozing:\n<code>1a 2b 3d 4c ...</code>\n\n"
        . "Javob bermagan topshiriqqa <code>x</code> qo'ying. 33–35 uchun A–F harflari bo'lishi mumkin.\nBekor qilish: /cancel");
}

// ---------- Javoblarni o'qish ----------
function ms_letters($txt)
{
    $txt = mb_strtoupper($txt, 'UTF-8');
    // Kirill: «АБВГ» tartibida yozilgan bo'lsa ABCD, aks holda ko'rinishi/ovozi bo'yicha (АВСД)
    $txt = strtr($txt, preg_match('/[БГ]/u', $txt) && !preg_match('/С/u', $txt)
        ? ['А' => 'A', 'Б' => 'B', 'В' => 'C', 'Г' => 'D', 'Д' => 'E', 'Е' => 'F', 'Х' => 'X']
        : ['А' => 'A', 'В' => 'B', 'С' => 'C', 'Д' => 'D', 'Е' => 'E', 'Ф' => 'F', 'Б' => 'B', 'Х' => 'X']);
    $ans = [];
    if (preg_match_all('/(\d{1,2})\s*[-.):=]?\s*([A-FX])/u', $txt, $m, PREG_SET_ORDER) && count($m) >= 5) {
        foreach ($m as $x) { $n = (int)$x[1]; if ($n >= 1 && $n <= 35) $ans[$n] = $x[2]; }
        $miss = [];
        for ($i = 1; $i <= 35; $i++) if (!isset($ans[$i])) { $ans[$i] = 'X'; $miss[] = $i; }
        ksort($ans);
        return [$ans, $miss, null];
    }
    $seq = preg_replace('/[^A-FX\-]/u', '', $txt);
    $seq = str_replace('-', 'X', $seq);
    if (strlen($seq) !== 35) return [null, [], strlen($seq)];
    foreach (str_split($seq) as $i => $c) $ans[$i + 1] = $c;
    return [$ans, [], null];
}

function ms_num($s)
{
    $s = mb_strtolower(trim((string)$s), 'UTF-8');
    $s = strtr($s, ['−' => '-', '⁰' => '0', '¹' => '1', '²' => '2', '³' => '3', '⁴' => '4', '⁵' => '5', '⁶' => '6', '⁷' => '7', '⁸' => '8', '⁹' => '9']);
    $s = preg_replace('/(?<=\d)\s*[xх]\s*(?=10)/u', '*', $s); // 2x10^8
    $s = str_replace(['·', '×', '*', ' ', "\u{00A0}"], ['*', '*', '*', '', ''], $s);
    $s = preg_replace('/[%a-zа-яʻ‘’\']+$/u', '', $s);     // birliklar: %, ta, kj, m ...
    $s = str_replace(',', '.', $s);
    if (preg_match('/^(-?\d+(?:\.\d+)?)\*10\^?(-?\d+)$/', $s, $m)) return (float)$m[1] * pow(10, (int)$m[2]);
    if (preg_match('/^-?\d+(?:\.\d+)?(?:e-?\d+)?$/', $s)) return (float)$s;
    if (preg_match('/^(\d+)\/(\d+)$/', $s, $m) && $m[2] != 0) return $m[1] / $m[2];
    return null;
}
function ms_num_eq($given, $key)
{
    $a = ms_num($given); $b = ms_num($key);
    if ($a === null || $b === null) return false;
    // 210.000 yoki 210,000 — minglar ajratib yozilgan
    if ($b >= 1000 && preg_match('/^\d{1,3}([.,]\d{3})+(?!\d)/', trim((string)$given), $m)) {
        $c = (float)str_replace(['.', ','], '', $m[0]);
        if (abs($c - $b) < 1e-9 * $b) return true;
    }
    return abs($a - $b) <= max(1e-9, abs($b) * 1e-9);
}

function ms_parse_part2($txt)
{
    $lines = preg_split('/[\n;]+/u', trim($txt));
    $vals = [];
    foreach ($lines as $l) {
        $l = trim($l);
        if ($l === '') continue;
        $vals[] = $l;
    }
    // Raqam (36., 37) ...) faqat tartib raqami bo'lsa olib tashlanadi: "38.5" javobning o'zi bo'lishi mumkin
    $all = count($vals) === 5;
    foreach ($vals as $i => $l) if (!preg_match('/^' . (36 + $i) . '\s*[-.):=]\s*\S/u', $l)) $all = false;
    foreach ($vals as $i => $l) $vals[$i] = preg_replace($all ? '/^\d\d\s*[-.):=]\s*/u' : '/^(3[6-9]|40)\s*(?:[-):=]|\.\s)\s*/u', '', $l);
    if (count($vals) === 1) { // bir qatorda bo'sh joy bilan yozilgan bo'lsa
        $p = preg_split('/\s+/', $vals[0]);
        if (count($p) === 5) $vals = $p;
    }
    return count($vals) === 5 ? array_combine(range(36, 40), $vals) : null;
}

// ---------- Matnli qadamlar ----------
function ms_on_text($msg, &$st)
{
    $chat = $msg['chat']['id'];
    $uid = $msg['from']['id'];
    $text = trim($msg['text'] ?? '');
    $v = $st['ms']['v'] ?? null;
    $K = ms_keys();

    if ($st['step'] === 'ms1') {
        list($ans, $miss, $cnt) = ms_letters($text);
        if (!$ans) return say($chat, "Men $cnt ta javob topdim, 35 ta bo'lishi kerak. Qaytadan yuboring (javob bermaganiga <code>x</code> qo'ying).");
        $st['ms']['p1'] = $ans; $st['step'] = 'ms2'; set_state($uid, $st);
        $note = $miss ? "\n⚠️ Quyidagilarga javob topilmadi, ular javobsiz hisoblanadi: " . implode(', ', $miss) : '';
        return say($chat, "✅ 1–35 qabul qilindi: <code>" . implode('', $ans) . "</code>$note\n\n✍️ <b>2-qadam.</b> <b>36–40</b> topshiriqlar javoblarini (5 ta son) har birini yangi qatorda yuboring:\n<code>380\n18\n56,25\n6144\n210000</code>\n\nJavob bermagan topshiriqqa <code>x</code> yozing.");
    }
    if ($st['step'] === 'ms2') {
        $p2 = ms_parse_part2($text);
        if (!$p2) return say($chat, "5 ta javob kerak, har biri yangi qatorda. Qaytadan yuboring.");
        $st['step'] = null;
        // birinchi tekshiruvdan keyin to'g'ri javoblar ko'rsatiladi, shuning uchun sertifikat faqat birinchi urinishda
        $again = !empty($st['ms_done'][$v]) || in_array((string)$v, array_map('strval', array_column($st['ms_results'] ?? [], 'v')), true);
        $st['ms_done'][$v] = 1;
        $res = ms_check($v, $st['ms']['p1'], $p2);
        $st['ms_results'][] = ['v' => $v, 'ok' => $res['ok'], 'pct' => $res['pct'], 't' => time()];
        $st['ms_results'] = array_slice($st['ms_results'], -50);
        unset($st['ms']);
        $pass = $res['pct'] >= MS_PASS && !$again;
        if ($again && $res['pct'] >= MS_PASS) $res['text'] .= "\n\nℹ️ Bu variantni avval ham topshirgansiz va to'g'ri javoblarini ko'rgansiz. Sertifikat faqat <b>birinchi urinish</b> uchun beriladi, boshqa variantni yechib ko'ring.";
        if ($pass) $st['ms_pending'] = ['v' => $v, 'ok' => $res['ok'], 'pct' => $res['pct']];
        set_state($uid, $st);
        say($chat, $res['text'], kb([[btn('🔄 Boshqa variant', 'ms:menu')], [btn('👤 Natijalarim', 'ms:me')]]));
        if ($pass) {
            if (empty($st['cert_name'])) {
                $st['step'] = 'ms_name'; set_state($uid, $st);
                return say($chat, "🎉 Tabriklaymiz! Siz sertifikat oldingiz.\n\nSertifikatga yoziladigan <b>ism-familiyangizni</b> yuboring (masalan: <i>Aliyev Vali</i>):");
            }
            return ms_send_cert($chat, $uid);
        }
        return;
    }
    if ($st['step'] === 'ms_name') {
        if (mb_strlen($text) < 3 || mb_strlen($text) > 60 || $text[0] === '/') return say($chat, 'Ism-familiyani 3–60 harf oralig\'ida yuboring.');
        $st['cert_name'] = $text; $st['step'] = null; set_state($uid, $st);
        return ms_send_cert($chat, $uid);
    }
}

function ms_check($v, $p1, $p2)
{
    $key = ms_keys()[$v];
    $ok = 0; $wrong = [];
    for ($i = 1; $i <= 35; $i++) {
        if ($p1[$i] === $key['key'][$i]) $ok++;
        else $wrong[] = "$i: " . ($p1[$i] === 'X' ? '—' : $p1[$i]) . ' → <b>' . $key['key'][$i] . '</b>';
    }
    $ok1 = $ok;
    for ($i = 36; $i <= 40; $i++) {
        if (ms_num_eq($p2[$i], $key['key'][$i])) $ok++;
        else $wrong[] = "$i: " . h($p2[$i] === 'x' ? '—' : $p2[$i]) . ' → <b>' . h($key['key'][$i]) . '</b>';
    }
    $pct = (int)round($ok / 40 * 100);
    $t = "📊 <b>" . vname($v) . " natijasi</b>\n\n"
        . "1–35 (test): <b>$ok1</b> / 35\n36–40 (son javob): <b>" . ($ok - $ok1) . "</b> / 5\n"
        . "Jami: <b>$ok / 40</b> — <b>$pct%</b> " . ($pct >= MS_PASS ? '✅' : '') . "\n";
    if ($wrong) $t .= "\n❌ <b>Xatolar</b> (sizniki → to'g'risi):\n" . implode("\n", $wrong) . "\n";
    $t .= "\n✍️ <b>Yozma ish (41–43)</b> — to'g'ri javoblar, o'zingiz solishtiring:\n" . h($key['yozma']) . "\n\n"
        . "<i>Natija 1–40 topshiriqlar bo'yicha hisoblanadi. Bu rasmiy milliy sertifikat bali emas, mashq natijasi.</i>";
    return ['ok' => $ok, 'pct' => $pct, 'text' => $t];
}

// ---------- Sertifikat ----------
function ms_send_cert($chat, $uid)
{
    $st = user_state($uid);
    $p = $st['ms_pending'] ?? null;
    $new = (bool)$p;
    if ($new) {
        // umumiy hisoblagich: raqam hech kimda takrorlanmaydi
        $c = locked('', 'cert_no', function ($x) { return ['n' => max(10100, (int)($x['n'] ?? 0)) + 1]; });
        $no = 'BKA-' . date('Y') . '-' . $c['n']; $t = time();
    } else { // oxirgi sertifikatni (yangi ism bilan) qayta yuborish
        $last = end($st['certs']) ?: null;
        if (!$last) return;
        $p = ['v' => $last['v'], 'pct' => $last['pct'], 'ok' => (int)round($last['pct'] * 0.4)];
        $no = $last['no']; $t = $last['t'];
    }
    $name = $st['cert_name'];
    $line = "Biologiya fanidan milliy sertifikat (BMBA) formatidagi " . vname($p['v']) . " mashq variantida";
    $line2 = "40 ta topshiriqdan " . $p['ok'] . " tasiga to‘g‘ri javob berib, " . $p['pct'] . "% natija ko‘rsatgani uchun beriladi.";
    $img = ms_cert_png($name, $line, $line2, date('d.m.Y', $t), $no);
    $cap = "🎓 <b>" . MS_BRAND . " sertifikati</b>\n" . h($name) . " — " . vname($p['v']) . ", " . $p['pct'] . "%\n№ " . $no;
    $sent = null;
    if ($img) {
        $sent = tg_file('sendPhoto', ['chat_id' => $chat, 'caption' => $cap, 'parse_mode' => 'HTML'], 'photo', $img);
        @unlink($img);
    }
    if (!$sent) {
        say($chat, "🎓 <b>SERTIFIKAT</b> · " . MS_BRAND . "\n\nUshbu sertifikat\n<b>" . h($name) . "</b>ga\n" . h($line) . "\n" . h($line2) . "\n\n📅 " . date('d.m.Y', $t) . "\n№ " . $no);
    }
    if (!$new) return;
    unset($st['ms_pending']);
    $st['certs'][] = ['no' => $no, 'v' => $p['v'], 'pct' => $p['pct'], 't' => time()];
    set_state($uid, $st);
}

/** PNG sertifikat (GD + FreeType kerak). Bo'lmasa null qaytaradi. */
function ms_cert_png($name, $line, $line2, $date, $no)
{
    if (!function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) return null;
    $W = 2000; $H = 1414;
    $fR = __DIR__ . '/fonts/DejaVuSans.ttf'; $fB = __DIR__ . '/fonts/DejaVuSans-Bold.ttf'; $fS = __DIR__ . '/fonts/DejaVuSerif-Bold.ttf';
    $im = imagecreatetruecolor($W, $H);
    $bg = imagecolorallocate($im, 250, 252, 247);
    $green = imagecolorallocate($im, 20, 110, 70);
    $light = imagecolorallocate($im, 214, 233, 221);
    $gold = imagecolorallocate($im, 196, 150, 45);
    $ink = imagecolorallocate($im, 30, 38, 34);
    $grey = imagecolorallocate($im, 95, 110, 102);
    imagefilledrectangle($im, 0, 0, $W, $H, $bg);
    imagefilledrectangle($im, 0, 0, $W, 26, $green); imagefilledrectangle($im, 0, $H - 26, $W, $H, $green);
    imagefilledrectangle($im, 0, 0, 26, $H, $green); imagefilledrectangle($im, $W - 26, 0, $W, $H, $green);
    imagesetthickness($im, 4); imagerectangle($im, 60, 60, $W - 60, $H - 60, $gold);
    imagesetthickness($im, 2); imagerectangle($im, 76, 76, $W - 76, $H - 76, $light);
    $center = function ($text, $font, $size, $y, $col) use ($im, $W) {
        $b = imagettfbbox($size, 0, $font, $text);
        imagettftext($im, $size, 0, (int)(($W - ($b[2] - $b[0])) / 2), $y, $col, $font, $text);
    };
    $wrap = function ($text, $font, $size, $max) {
        $out = []; $cur = '';
        foreach (explode(' ', $text) as $w) {
            $try = $cur === '' ? $w : "$cur $w";
            $b = imagettfbbox($size, 0, $font, $try);
            if ($b[2] - $b[0] > $max && $cur !== '') { $out[] = $cur; $cur = $w; } else $cur = $try;
        }
        if ($cur !== '') $out[] = $cur;
        return $out;
    };
    $center(MS_BRAND, $fB, 40, 205, $green);
    $center('biologiya va kimyo kursi', $fR, 22, 250, $grey);
    $center('SERTIFIKAT', $fS, 104, 430, $ink);
    imagesetthickness($im, 3); imageline($im, 760, 475, 1240, 475, $gold);
    $center('Ushbu sertifikat', $fR, 30, 560, $grey);
    $ns = 66; while ($ns > 34) { $b = imagettfbbox($ns, 0, $fB, $name); if ($b[2] - $b[0] < 1500) break; $ns -= 2; }
    $center($name, $fB, $ns, 680, $green);
    $y = 790;
    foreach (array_merge($wrap($line, $fR, 30, 1600), $wrap($line2, $fR, 30, 1600)) as $l) { $center($l, $fR, 30, $y, $ink); $y += 56; }
    imagettftext($im, 26, 0, 200, 1220, $ink, $fB, 'Sana: ' . $date);
    imagettftext($im, 22, 0, 200, 1266, $grey, $fR, '№ ' . $no);
    $b = imagettfbbox(26, 0, $fB, MS_BRAND);
    imageline($im, 1450, 1200, 1800, 1200, $ink);
    imagettftext($im, 26, 0, (int)(1625 - ($b[2] - $b[0]) / 2), 1245, $ink, $fB, MS_BRAND);
    $center('Mashq natijasi asosida berilgan. Rasmiy milliy sertifikat emas.', $fR, 18, 1325, $grey);
    $path = DATA . '/cert_' . bin2hex(random_bytes(4)) . '.png';
    imagepng($im, $path, 6);
    imagedestroy($im);
    return $path;
}

// ---------- Natijalarim ----------
function ms_my_results($chat, $uid)
{
    $st = user_state($uid);
    $r = $st['ms_results'] ?? [];
    if (!$r) return say($chat, "Siz hali sertifikat testi yechmagansiz.", kb([[btn('🎓 Sertifikat testi', 'ms:menu')]]));
    $best = max(array_column($r, 'pct'));
    $avg = round(array_sum(array_column($r, 'pct')) / count($r));
    $lines = [];
    foreach (array_reverse(array_slice($r, -10)) as $x)
        $lines[] = date('d.m', $x['t']) . ' · ' . vname($x['v']) . ' — <b>' . $x['ok'] . '/40</b> (' . $x['pct'] . '%)' . ($x['pct'] >= MS_PASS ? ' 🎓' : '');
    $rows = [];
    if (!empty($st['ms_pending'])) $rows[] = [btn('🎓 Sertifikatimni olish', 'ms:nm')];
    elseif (!empty($st['certs'])) $rows[] = [btn('✏️ Ismni o\'zgartirib, sertifikatni qayta olish', 'ms:nm')];
    $rows[] = [btn('🎓 Sertifikat testi', 'ms:menu')];
    say($chat, "👤 <b>Natijalarim</b>\n\n📝 Yechilgan variantlar: " . count($r) . "\n🏆 Eng yaxshi natija: $best%\n📈 O'rtacha natija: $avg%\n🎓 Sertifikatlar: "
        . count($st['certs'] ?? []) . "\n\n<b>Oxirgi natijalar:</b>\n" . implode("\n", $lines), kb($rows));
}

function ms_callback($cq, $id, $arg)
{
    $chat = $cq['message']['chat']['id'];
    $uid = $cq['from']['id'];
    tg('answerCallbackQuery', ['callback_query_id' => $cq['id']]);
    if ($chat < 0) return say($chat, "🎓 Sertifikat testi botning shaxsiy chatida ishlaydi: https://t.me/" . me());
    if ($id === 'menu') return ms_menu($chat);
    if ($id === 'me') return ms_my_results($chat, $uid);
    if ($id === 'nm') {
        $st = user_state($uid);
        if (empty($st['ms_pending']) && empty($st['certs'])) return ms_my_results($chat, $uid);
        $st['step'] = 'ms_name'; set_state($uid, $st);
        return say($chat, "Sertifikatga yoziladigan <b>ism-familiyangizni</b> yuboring (masalan: <i>Aliyev Vali</i>). Bekor qilish: /cancel");
    }
    if ($id === 'v') return ms_send_variant($chat, (string)(int)$arg);
    if ($id === 'a') return ms_ask_part1($chat, $uid, (string)(int)$arg);
}
