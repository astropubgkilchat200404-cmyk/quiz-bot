<?php
/*
 * 🃏 Flashcard: konspekt rasmidan (yoki matnidan) savol-javob kartochkalari.
 *  - Talaba daftar rasmini yuboradi -> AI (Anthropic Claude API) o'qiydi -> 10–15 ta kartochka
 *  - Takrorlash: savol -> "Javobni ko'rish" -> "Bildim / Bilmadim" (Leitner qutilari)
 *  - To'plamni test (viktorina) ga aylantirish va guruhda o'tkazish
 *  - Kunlik limit: FC_DAILY_LIMIT (config.php), standart 5 ta rasm
 * config.php da: define('ANTHROPIC_API_KEY', 'sk-ant-...');  ixtiyoriy: FC_DAILY_LIMIT, FC_MODEL
 */

function fc_key() { return defined('ANTHROPIC_API_KEY') ? trim(ANTHROPIC_API_KEY) : ''; }
function fc_limit() { return defined('FC_DAILY_LIMIT') ? (int)FC_DAILY_LIMIT : 5; }
function fc_model() { return defined('FC_MODEL') ? FC_MODEL : 'claude-haiku-5-5'; }
function fc_ready() { $k = fc_key(); return $k !== '' && strpos($k, 'BU_YERGA') === false; }

function fc_load($uid) { return load('fc', $uid) ?: ['decks' => [], 'day' => '', 'used' => 0]; }
function fc_save($uid, $d) { store('fc', $uid, $d); }

// ---------- Menyu ----------
function fc_menu($chat, $uid)
{
    $d = fc_load($uid);
    $left = fc_limit() - ($d['day'] === date('Y-m-d') ? $d['used'] : 0);
    $t = "🃏 <b>Flashcard — konspektdan kartochkalar</b>\n\n"
        . "Daftaringizdagi konspekt rasmini yuboring. Bot undan takrorlash uchun <b>savol-javob kartochkalari</b> tuzib beradi.\n"
        . "Keyin ularni «Bildim / Bilmadim» usulida takrorlaysiz yoki testga aylantirib guruhda o'tkazasiz.\n\n";
    if (!fc_ready()) $t .= "⏳ <i>Bu bo'lim tez orada ishga tushadi.</i>";
    else $t .= "📸 Bugun yana <b>" . max(0, $left) . "</b> ta rasm yuborishingiz mumkin (kuniga " . fc_limit() . " ta).\n"
        . "Rasm aniq va yorug' bo'lsin, bitta rasmda bitta sahifa. Matnni nusxalab yuborsangiz ham bo'ladi.";
    $rows = [];
    if (fc_ready()) $rows[] = [btn('📸 Konspekt yuborish', 'fc:new')];
    if ($d['decks']) $rows[] = [btn('🗂 Mening kartochkalarim (' . count($d['decks']) . ')', 'fc:list')];
    say($chat, $t, kb($rows ?: [[btn('⬅️ Bosh menyu', 'fc:home')]]));
}

function fc_list($chat, $uid)
{
    $d = fc_load($uid);
    if (!$d['decks']) return say($chat, "Sizda hali kartochkalar yo'q. Konspekt rasmini yuboring.", kb([[btn('📸 Konspekt yuborish', 'fc:new')]]));
    $rows = [];
    foreach (array_reverse($d['decks'], true) as $i => $dk) {
        $n = count($dk['cards']);
        $learned = count(array_filter($dk['cards'], function ($c) { return ($c['box'] ?? 0) >= 3; }));
        $rows[] = [btn(mb_substr($dk['title'], 0, 34) . " · $learned/$n", 'fc:d:' . $i)];
    }
    say($chat, "🗂 <b>Mening kartochkalarim</b>\nOxiridagi raqam: o'zlashtirilgan / jami kartochka.", kb(array_slice($rows, 0, 40)));
}

function fc_deck($chat, $uid, $i)
{
    $d = fc_load($uid);
    if (!isset($d['decks'][$i])) return say($chat, 'Topilmadi.');
    $dk = $d['decks'][$i];
    $n = count($dk['cards']);
    $boxes = array_count_values(array_map(function ($c) { return min(3, $c['box'] ?? 0); }, $dk['cards']));
    say($chat, "🃏 <b>" . h($dk['title']) . "</b>\n\n📇 Kartochkalar: $n\n✅ O'zlashtirilgan: " . ($boxes[3] ?? 0)
        . "\n🔁 Takrorlanmoqda: " . (($boxes[1] ?? 0) + ($boxes[2] ?? 0)) . "\n🆕 Yangi yoki bilinmagan: " . ($boxes[0] ?? 0)
        . "\n📅 " . date('d.m.Y', $dk['t']), kb([
        [btn('▶️ Takrorlash', 'fc:s:' . $i)],
        [btn('📝 Testga aylantirish', 'fc:q:' . $i), btn('📄 Hammasini ko\'rish', 'fc:a:' . $i)],
        [btn('🗑 O\'chirish', 'fc:x:' . $i), btn('⬅️ Orqaga', 'fc:list')],
    ]));
}

function fc_all($chat, $uid, $i)
{
    $d = fc_load($uid);
    if (!isset($d['decks'][$i])) return;
    $t = "📄 <b>" . h($d['decks'][$i]['title']) . "</b>\n";
    foreach ($d['decks'][$i]['cards'] as $k => $c) $t .= "\n<b>" . ($k + 1) . '. ' . h($c['q']) . "</b>\n" . h($c['a']) . "\n";
    foreach (str_split_utf($t, 4000) as $p) say($chat, $p);
}

// ---------- Takrorlash (Leitner) ----------
function fc_pick($cards)
{
    $best = null;
    foreach ($cards as $k => $c) {
        $key = [($c['box'] ?? 0), ($c['seen'] ?? 0)];
        if ($best === null || $key < $best[1]) $best = [$k, $key];
    }
    return $best[0];
}
function fc_show($chat, $uid, $i, $mid = null)
{
    $d = fc_load($uid);
    if (!isset($d['decks'][$i])) return;
    $k = fc_pick($d['decks'][$i]['cards']);
    $c = $d['decks'][$i]['cards'][$k];
    $sess = $d['sess'] ?? ['deck' => $i, 'ok' => 0, 'no' => 0];
    $t = "🃏 <b>" . h($d['decks'][$i]['title']) . "</b> · " . ($sess['ok'] + $sess['no'] + 1) . "-kartochka\n\n❓ <b>" . h($c['q']) . "</b>";
    $kb = ['inline_keyboard' => [[btn('👁 Javobni ko\'rish', "fc:r:$i:$k")], [btn('⏹ Tugatish', "fc:e:$i")]]];
    if ($mid) tg('editMessageText', ['chat_id' => $chat, 'message_id' => $mid, 'text' => $t, 'parse_mode' => 'HTML', 'reply_markup' => $kb]);
    else say($chat, $t, ['reply_markup' => $kb]);
}
function fc_reveal($chat, $uid, $i, $k, $mid)
{
    $d = fc_load($uid);
    $c = $d['decks'][$i]['cards'][$k] ?? null;
    if (!$c) return;
    tg('editMessageText', ['chat_id' => $chat, 'message_id' => $mid, 'parse_mode' => 'HTML',
        'text' => "❓ <b>" . h($c['q']) . "</b>\n\n💡 " . h($c['a']) . "\n\nBu javobni bildingizmi?",
        'reply_markup' => ['inline_keyboard' => [[btn('✅ Bildim', "fc:y:$i:$k"), btn('❌ Bilmadim', "fc:n:$i:$k")], [btn('⏹ Tugatish', "fc:e:$i")]]]]);
}
function fc_mark($chat, $uid, $i, $k, $ok, $mid)
{
    $d = fc_load($uid);
    if (!isset($d['decks'][$i]['cards'][$k])) return;
    $c = &$d['decks'][$i]['cards'][$k];
    $c['box'] = $ok ? min(5, ($c['box'] ?? 0) + 1) : 0;
    $c['seen'] = microtime(true);
    unset($c);
    if (($d['sess']['deck'] ?? null) !== $i) $d['sess'] = ['deck' => $i, 'ok' => 0, 'no' => 0];
    $d['sess'][$ok ? 'ok' : 'no']++;
    $done = $d['sess']['ok'] + $d['sess']['no'];
    fc_save($uid, $d);
    if ($done >= count($d['decks'][$i]['cards'])) return fc_end($chat, $uid, $i, $mid);
    fc_show($chat, $uid, $i, $mid);
}
function fc_end($chat, $uid, $i, $mid = null)
{
    $d = fc_load($uid);
    $s = $d['sess'] ?? ['ok' => 0, 'no' => 0];
    unset($d['sess']);
    fc_save($uid, $d);
    $t = "🏁 <b>Takrorlash tugadi</b>\n\n✅ Bildim: {$s['ok']}\n❌ Bilmadim: {$s['no']}\n\n"
        . ($s['no'] ? "Bilmagan kartochkalaringiz keyingi takrorlashda birinchi bo'lib chiqadi." : "Ajoyib! 👏");
    $kb = ['inline_keyboard' => [[btn('🔄 Yana takrorlash', 'fc:s:' . $i)], [btn('🗂 Kartochkalarim', 'fc:list')]]];
    if ($mid) tg('editMessageText', ['chat_id' => $chat, 'message_id' => $mid, 'text' => $t, 'parse_mode' => 'HTML', 'reply_markup' => $kb]);
    else say($chat, $t, ['reply_markup' => $kb]);
}

// ---------- Testga aylantirish ----------
function fc_to_quiz($chat, $uid, $i)
{
    $d = fc_load($uid);
    $dk = $d['decks'][$i] ?? null;
    if (!$dk) return;
    $qs = [];
    foreach ($dk['cards'] as $c) {
        $w = array_values(array_unique(array_filter(array_map('trim', $c['w'] ?? []), function ($x) use ($c) { return $x !== '' && $x !== $c['a']; })));
        if (count($w) < 2 || mb_strlen($c['a']) > 100) continue;
        $opts = array_merge([$c['a']], array_slice($w, 0, 3));
        $qs[] = ['q' => $c['q'], 'o' => array_map(function ($o) { return mb_substr($o, 0, 100); }, $opts), 'a' => 0, 'e' => '', 'm' => null];
    }
    if (count($qs) < 3) return say($chat, "Bu kartochkalardan test tuzib bo'lmadi: javoblar juda uzun yoki variantlar yetarli emas.");
    if (!empty($dk['quiz']) && load('quiz', $dk['quiz'])) return quiz_card($chat, load('quiz', $dk['quiz']));
    $q = ['id' => new_id(), 'owner' => $uid, 'title' => '🃏 ' . $dk['title'], 'desc' => 'Konspekt asosida avtomatik tuzilgan test',
        'questions' => $qs, 'time' => 30, 'shuffle' => 'all', 'created' => time(), 'plays' => 0, 'people' => []];
    store('quiz', $q['id'], $q);
    $d['decks'][$i]['quiz'] = $q['id'];
    fc_save($uid, $d);
    $st = user_state($uid); $st['quizzes'][] = $q['id']; set_state($uid, $st);
    quiz_card($chat, $q, "📝 Test tayyor: " . count($qs) . " ta savol.\n\n");
}

// ---------- Rasm / matndan kartochka yaratish ----------
function fc_prompt()
{
    return "Bu talabaning daftaridagi konspekt (asosan biologiya/kimyo). Undan takrorlash uchun flashcard kartochkalari tuz.\n"
        . "Qoidalar:\n- Faqat konspektda yozilgan ma'lumotdan foydalan, o'zingdan yangi fakt qo'shma.\n"
        . "- 8–15 ta kartochka. Savol qisqa va aniq, javob 1–2 jumla (iloji bo'lsa 100 belgigacha).\n"
        . "- Har bir kartochkaga test uchun 3 ta noto'g'ri, lekin ishonarli variant (\"w\") qo'sh; ular ham qisqa bo'lsin.\n"
        . "- Til: o'zbek tili, lotin alifbosi (o‘, g‘ harflari bilan).\n"
        . "- Agar rasmda konspekt bo'lmasa yoki o'qib bo'lmasa, {\"error\": \"sababi qisqa qilib\"} qaytar.\n"
        . "Faqat JSON qaytar, boshqa hech narsa yozma:\n"
        . "{\"title\": \"mavzu nomi (3–6 so'z)\", \"cards\": [{\"q\": \"...\", \"a\": \"...\", \"w\": [\"...\", \"...\", \"...\"]}]}";
}

function fc_ai($content)
{
    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90,
        CURLOPT_HTTPHEADER => ['x-api-key: ' . fc_key(), 'anthropic-version: 2023-06-01', 'content-type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['model' => fc_model(), 'max_tokens' => 6000,
            'messages' => [['role' => 'user', 'content' => $content]]], JSON_UNESCAPED_UNICODE)]);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $j = json_decode((string)$res, true);
    if ($code !== 200 || !isset($j['content'][0]['text'])) {
        error_log('AI xato ' . $code . ': ' . $res);
        return ['error' => 'AI xizmati javob bermadi (' . $code . ($j['error']['message'] ?? '' ? ': ' . $j['error']['message'] : '') . ')'];
    }
    $txt = $j['content'][0]['text'];
    $a = strpos($txt, '{'); $b = strrpos($txt, '}');
    $out = ($a !== false && $b !== false) ? json_decode(substr($txt, $a, $b - $a + 1), true) : null;
    return is_array($out) ? $out : ['error' => "AI javobini o'qib bo'lmadi"];
}

/** Kunlik limitni tekshirib, bittasini band qiladi. */
function fc_take_quota($uid)
{
    $d = fc_load($uid);
    if ($d['day'] !== date('Y-m-d')) { $d['day'] = date('Y-m-d'); $d['used'] = 0; }
    if ($d['used'] >= fc_limit()) return false;
    $d['used']++;
    fc_save($uid, $d);
    return true;
}
function fc_refund($uid) { $d = fc_load($uid); if ($d['used'] > 0) $d['used']--; fc_save($uid, $d); }

/** Telegram'ga darhol javob berib, uzoq ishni fonda davom ettirish. */
function fc_detach()
{
    user_unlock();
    ignore_user_abort(true);
    @set_time_limit(180);
    echo 'ok';
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
    else { @ob_end_flush(); @flush(); }
}

function fc_handle_input($msg)
{
    $chat = $msg['chat']['id'];
    $uid = $msg['from']['id'];
    if (!fc_ready()) return say($chat, "⏳ Flashcard bo'limi tez orada ishga tushadi.");
    $photo = isset($msg['photo']) ? end($msg['photo']) : null;
    if (!$photo && isset($msg['document']) && strpos($msg['document']['mime_type'] ?? '', 'image/') === 0) $photo = $msg['document'];
    $text = trim($msg['text'] ?? ($msg['caption'] ?? ''));
    if (!$photo && mb_strlen($text) < 80) return say($chat, "Konspekt <b>rasmini</b> yuboring yoki kamida bir necha jumla matn yozing.");
    if ($photo && ($photo['file_size'] ?? 0) > 3700000) return say($chat, "⚠️ Rasm fayli juda katta. Uni fayl qilib emas, oddiy <b>rasm</b> qilib yuboring.");
    if (!fc_take_quota($uid)) return say($chat, "📵 Bugungi limit tugadi (kuniga " . fc_limit() . " ta). Ertaga yana yuboring. Hozircha bor kartochkalaringizni takrorlang 🙂", kb([[btn('🗂 Mening kartochkalarim', 'fc:list')]]));
    $wait = say($chat, "⏳ Konspektni o'qiyapman va kartochkalar tuzyapman… (10–30 soniya)");
    fc_detach();
    if ($photo) {
        $f = tg('getFile', ['file_id' => $photo['file_id']]);
        $bin = $f ? @file_get_contents('https://api.telegram.org/file/bot' . BOT_TOKEN . '/' . $f['file_path']) : false;
        if (!$bin) { fc_refund($uid); return say($chat, "⚠️ Rasmni yuklab bo'lmadi, qaytadan yuboring."); }
        $mime = substr($bin, 0, 4) === "\x89PNG" ? 'image/png' : (substr($bin, 0, 2) === "\xFF\xD8" ? 'image/jpeg' : (substr($bin, 8, 4) === 'WEBP' ? 'image/webp' : null));
        if (!$mime) { fc_refund($uid); return say($chat, "⚠️ Bu turdagi faylni o'qiy olmayman. Uni oddiy <b>rasm</b> qilib yuboring."); }
        $content = [['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($bin)]],
            ['type' => 'text', 'text' => fc_prompt() . ($text !== '' ? "\nTalabaning izohi: " . $text : '')]];
    } else {
        $content = [['type' => 'text', 'text' => fc_prompt() . "\n\nKonspekt matni:\n" . mb_substr($text, 0, 12000)]];
    }
    $r = fc_ai($content);
    if ($wait) tg('deleteMessage', ['chat_id' => $chat, 'message_id' => $wait['message_id']]);
    $cards = [];
    foreach ($r['cards'] ?? [] as $c) {
        if (empty($c['q']) || empty($c['a'])) continue;
        $cards[] = ['q' => mb_substr(trim($c['q']), 0, 300), 'a' => mb_substr(trim($c['a']), 0, 600),
            'w' => array_slice(array_map('strval', (array)($c['w'] ?? [])), 0, 3), 'box' => 0, 'seen' => 0];
    }
    if (!$cards) {
        fc_refund($uid);
        return say($chat, "😕 Kartochka tuza olmadim: " . h($r['error'] ?? 'konspekt topilmadi') . ".\nRasm aniqroq bo'lsin: yorug' joyda, to'g'ridan-to'g'ri, bitta sahifa.");
    }
    $d = fc_load($uid);
    $d['decks'][] = ['title' => mb_substr(trim($r['title'] ?? 'Konspekt'), 0, 60) ?: 'Konspekt', 't' => time(), 'cards' => $cards];
    $i = count($d['decks']) - 1;
    fc_save($uid, $d);
    $prev = '';
    foreach (array_slice($cards, 0, 3) as $k => $c) $prev .= "\n" . ($k + 1) . '. ' . h($c['q']);
    say($chat, "✅ <b>" . h($d['decks'][$i]['title']) . "</b>: " . count($cards) . " ta kartochka tayyor!\n$prev\n…\n\n"
        . "<i>Kartochkalar konspektingiz asosida avtomatik tuzildi, xato bo'lishi mumkin. Javoblarni daftaringiz bilan solishtirib turing.</i>",
        kb([[btn('▶️ Takrorlashni boshlash', 'fc:s:' . $i)], [btn('📝 Testga aylantirish', 'fc:q:' . $i), btn('📄 Hammasi', 'fc:a:' . $i)]]));
}

function fc_callback($cq, $id, $arg)
{
    $chat = $cq['message']['chat']['id'];
    $uid = $cq['from']['id'];
    $mid = $cq['message']['message_id'];
    tg('answerCallbackQuery', ['callback_query_id' => $cq['id']]);
    if ($chat < 0) return say($chat, "🃏 Flashcard botning shaxsiy chatida ishlaydi: https://t.me/" . me());
    $p = explode(':', (string)$arg);
    switch ($id) {
        case 'menu': return fc_menu($chat, $uid);
        case 'home': return private_message(['chat' => ['id' => $chat], 'from' => $cq['from'], 'text' => '/start']);
        case 'list': return fc_list($chat, $uid);
        case 'new':
            $st = user_state($uid); $st['step'] = 'fc_wait'; set_state($uid, $st);
            return say($chat, "📸 Konspekt rasmini yuboring (yoki matnini nusxalab yuboring).\nBekor qilish: /cancel");
        case 'd': return fc_deck($chat, $uid, (int)$p[0]);
        case 'a': return fc_all($chat, $uid, (int)$p[0]);
        case 's': $d = fc_load($uid); $d['sess'] = ['deck' => (int)$p[0], 'ok' => 0, 'no' => 0]; fc_save($uid, $d); return fc_show($chat, $uid, (int)$p[0]);
        case 'r': return fc_reveal($chat, $uid, (int)$p[0], (int)$p[1], $mid);
        case 'y': return fc_mark($chat, $uid, (int)$p[0], (int)$p[1], true, $mid);
        case 'n': return fc_mark($chat, $uid, (int)$p[0], (int)$p[1], false, $mid);
        case 'e': return fc_end($chat, $uid, (int)$p[0], $mid);
        case 'q': return fc_to_quiz($chat, $uid, (int)$p[0]);
        case 'x':
            return tg('editMessageReplyMarkup', ['chat_id' => $chat, 'message_id' => $mid, 'reply_markup' => ['inline_keyboard' => [
                [btn("Ha, o'chirilsin", 'fc:xy:' . (int)$p[0])], [btn("Yo'q", 'fc:d:' . (int)$p[0])]]]]);
        case 'xy':
            $d = fc_load($uid); unset($d['decks'][(int)$p[0]]); $d['decks'] = array_values($d['decks']); unset($d['sess']); fc_save($uid, $d);
            tg('editMessageText', ['chat_id' => $chat, 'message_id' => $mid, 'text' => "🗑 Kartochkalar to'plami o'chirildi."]);
            return fc_list($chat, $uid);
    }
}
