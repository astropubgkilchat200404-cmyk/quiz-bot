<?php
/*
 * Test (viktorina) boti — PHP, webhook. Telegram'dagi quiz-botlar uslubida:
 *  - shaxsiy chatda test yaratish (nomi, tavsifi, quiz-savollar, vaqt, aralashtirish)
 *  - testni shaxsiy chatda yoki guruhda o'tkazish ("Tayyorman" tugmasi, 3-2-1, pauza)
 *  - natijalar reytingi (to'g'ri javoblar + sarflangan vaqt), test statistikasi
 *  - tahrirlash, o'chirish, inline orqali ulashish
 */
require __DIR__ . '/config.php';
date_default_timezone_set('Asia/Tashkent');

if (!function_exists('mb_substr')) {
    function mb_substr($s, $start, $len = null) {
        $a = preg_split('//u', (string)$s, -1, PREG_SPLIT_NO_EMPTY);
        return implode('', array_slice($a, $start, $len));
    }
}
if (!function_exists('mb_strlen')) {
    function mb_strlen($s) { return count(preg_split('//u', (string)$s, -1, PREG_SPLIT_NO_EMPTY)); }
}

define('DATA', __DIR__ . '/data');
foreach (['', '/quiz', '/user', '/game', '/poll', '/fc', '/lock'] as $d) if (!is_dir(DATA . $d)) @mkdir(DATA . $d, 0755, true);

$GLOBALS['CUR_CHAT'] = null;
register_shutdown_function(function () {
    $e = error_get_last();
    if (!$e || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true) || !$GLOBALS['CUR_CHAT']) return;
    tg('sendMessage', ['chat_id' => $GLOBALS['CUR_CHAT'],
        'text' => mb_substr('⚠️ Bot xatosi: ' . $e['message'] . ' (' . basename($e['file']) . ':' . $e['line'] . ')', 0, 3500)]);
});

$TIMES = [10 => '10 soniya', 15 => '15 soniya', 20 => '20 soniya', 30 => '30 soniya', 45 => '45 soniya',
    60 => '1 daqiqa', 120 => '2 daqiqa', 180 => '3 daqiqa', 300 => '5 daqiqa'];
// Tayyor bo'limlar: kalit => [tugma nomi, tavsif, savollar fayli, test nomi]
// Yangi bo'lim qo'shish uchun shu yerga bir qator va savollar faylini qo'shish kifoya.
$CATS = [
    'lab' => ['🧪 Laboratoriya testlari', "Biologiya yo'nalishi, 203-guruh", 'lab_questions.json', 'Laboratoriya'],
    'funk' => ['🩺 Funksional diagnostika', 'Funksional diagnostika hamshirasi — yakuniy nazorat testi', 'funk_questions.json', 'Funksional diagnostika'],
];
// Guruhli bo'limlar: tests/<guruh>/<nom>.json fayllaridan o'zi topiladi.
// Fayl ko'rinishi: {"name": "7-sinf", "desc": "...", "questions": [{"q": "...", "o": ["..","..",".."], "a": 0}, ...]}
$GROUPS = [
    'nazariy' => ['📖 Nazariy testlar', "Sinflar bo'yicha biologiya nazariy testlari"],
    'mavzu' => ['🗂 Mavzulashtirilgan testlar', "Mavzular bo'yicha biologiya testlari"],
];
foreach ($GROUPS as $g => $info) {
    $files = glob(__DIR__ . "/tests/$g/*.json") ?: [];
    natsort($files);
    foreach ($files as $f) {
        // faqat boshini o'qiymiz (nom va tavsif), butun faylni emas
        $head = (string)file_get_contents($f, false, null, 0, 600);
        $nm = preg_match('/"name"\s*:\s*"([^"]+)"/u', $head, $m) ? json_decode('"' . $m[1] . '"') : basename($f, '.json');
        $ds = preg_match('/"desc"\s*:\s*"([^"]+)"/u', $head, $m) ? json_decode('"' . $m[1] . '"') : $info[1];
        $slug = $g . '_' . preg_replace('/[^a-z0-9]/', '', strtolower(basename($f, '.json')));
        $CATS[$slug] = [$nm, $ds, "tests/$g/" . basename($f), $nm, $g];
    }
}
if (!defined('PART_SIZE')) define('PART_SIZE', 20);
$SHUF = ['all' => 'Hammasini aralashtirish', 'none' => 'Aralashtirmaslik',
    'q' => 'Faqat savollarni aralashtirish', 'a' => 'Faqat javoblarni aralashtirish'];

// =================== Yordamchi funksiyalar ===================
function tg($method, $params = [])
{
    $ch = curl_init('https://api.telegram.org/bot' . BOT_TOKEN . '/' . $method);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($params, JSON_UNESCAPED_UNICODE)]);
    $res = curl_exec($ch);
    curl_close($ch);
    $j = json_decode((string)$res, true);
    if (!$j || empty($j['ok'])) {
        error_log('TG ' . $method . ': ' . $res);
        $GLOBALS['TG_ERR'] = $j['description'] ?? 'javob yo\'q';
        return null;
    }
    return $j['result'];
}
function say($chat, $text, $extra = []) { return tg('sendMessage', ['chat_id' => $chat, 'text' => $text, 'parse_mode' => 'HTML', 'disable_web_page_preview' => true] + $extra); }
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function kb($rows) { return ['reply_markup' => ['inline_keyboard' => $rows]]; }
function btn($text, $data) { return ['text' => $text, 'callback_data' => $data]; }
function ubtn($text, $url) { return ['text' => $text, 'url' => $url]; }
function rkb($rows) { return ['reply_markup' => ['keyboard' => $rows, 'resize_keyboard' => true]]; }
function nokb() { return ['reply_markup' => ['remove_keyboard' => true]]; }
function uname($u) { $n = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? '')); return $n !== '' ? $n : (isset($u['username']) ? '@' . $u['username'] : 'ID ' . $u['id']); }
function dur($sec) {
    $sec = (int)round($sec);
    if ($sec < 60) return $sec . ' son';
    $m = intdiv($sec, 60); $s = $sec % 60;
    if ($m < 60) return $m . ' daq' . ($s ? ' ' . $s . ' son' : '');
    return intdiv($m, 60) . ' soat ' . ($m % 60) . ' daq';
}
function tlabel($t) { global $TIMES; return $TIMES[$t] ?? ($t . ' soniya'); }

function fpath($kind, $id) { return DATA . '/' . $kind . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string)$id) . '.json'; }
function load($kind, $id)
{
    // yozilayotgan faylni yarim holda o'qib qolmaslik uchun qulf bilan o'qiladi
    $f = @fopen(fpath($kind, $id), 'r');
    if (!$f) return null;
    flock($f, LOCK_SH);
    $r = stream_get_contents($f);
    flock($f, LOCK_UN); fclose($f);
    return $r ? json_decode($r, true) : null;
}
/** Bitta odamning xabarlari navbat bilan ishlanadi: bir vaqtda kelgan savollar bir-birini o'chirib yubormaydi. */
function user_lock($uid)
{
    $f = @fopen(DATA . '/lock/' . (int)$uid, 'c');
    if ($f) { flock($f, LOCK_EX); $GLOBALS['USER_LOCK'] = $f; }
}
function user_unlock()
{
    if (empty($GLOBALS['USER_LOCK'])) return;
    flock($GLOBALS['USER_LOCK'], LOCK_UN); fclose($GLOBALS['USER_LOCK']); $GLOBALS['USER_LOCK'] = null;
}
function store($kind, $id, $v) { file_put_contents(fpath($kind, $id), json_encode($v, JSON_UNESCAPED_UNICODE), LOCK_EX); }
function drop($kind, $id) { @unlink(fpath($kind, $id)); }
/** Faylni qulflab o'qiydi, $fn(holat) ni chaqiradi va qaytganini yozadi (null => o'chiradi). */
function locked($kind, $id, callable $fn)
{
    $p = fpath($kind, $id);
    $f = fopen($p, 'c+');
    if (!$f) { if ($GLOBALS['CUR_CHAT']) say($GLOBALS['CUR_CHAT'], "⚠️ data papkasiga yozib bo'lmadi (ruxsatni 755 qiling)."); exit('ok'); }
    flock($f, LOCK_EX);
    $raw = stream_get_contents($f);
    $v = $raw ? json_decode($raw, true) : null;
    $new = $fn($v);
    ftruncate($f, 0); rewind($f);
    if ($new !== null) fwrite($f, json_encode($new, JSON_UNESCAPED_UNICODE));
    fflush($f); flock($f, LOCK_UN); fclose($f);
    if ($new === null) @unlink($p);
    return $new;
}
function me()
{
    $m = load('', 'me');
    if (!$m) { $m = tg('getMe'); if ($m) store('', 'me', $m); }
    return $m['username'] ?? 'bot';
}
function new_id() { $c = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789'; $s = ''; for ($i = 0; $i < 8; $i++) $s .= $c[random_int(0, strlen($c) - 1)]; return $s; }
function link_start($id) { return 'https://t.me/' . me() . '?start=' . $id; }
function link_group($id) { return 'https://t.me/' . me() . '?startgroup=' . $id; }
function is_admin($chat, $uid)
{
    if ($chat == $uid) return true;
    $m = tg('getChatMember', ['chat_id' => $chat, 'user_id' => $uid]);
    return $m && in_array($m['status'], ['creator', 'administrator'], true);
}

// =================== Test kartochkasi ===================
function quiz_summary($q)
{
    global $SHUF;
    $t = '<b>' . h($q['title']) . "</b>\n";
    if (!empty($q['desc'])) $t .= h($q['desc']) . "\n";
    $t .= "\n🖊 " . count($q['questions']) . ' ta savol · ⏱ ' . tlabel($q['time']) . "\n🔀 " . $SHUF[$q['shuffle']];
    return $t;
}
function quiz_card($chat, $q, $prefix = '')
{
    if (!$q) return say($chat, 'Bu test topilmadi, o\'chirilgan bo\'lishi mumkin.', nokb());
    say($chat, $prefix . quiz_summary($q) . "\n\n<i>Havola:</i> " . h(link_start($q['id'])), kb([
        [btn('▶️ Testni boshlash', 'st:' . $q['id'])],
        [ubtn('👥 Guruhda boshlash', link_group($q['id']))],
        [['text' => '📤 Testni ulashish', 'switch_inline_query' => $q['id']]],
        [btn('✏️ Tahrirlash', 'ed:' . $q['id']), btn('📊 Statistika', 'sx:' . $q['id'])],
    ]));
}

// =================== Test yaratish (shaxsiy chat) ===================
function user_state($uid) { return load('user', $uid) ?: ['step' => null, 'quizzes' => []]; }
function set_state($uid, $st) { store('user', $uid, $st); }

function save_question_from_poll($p, &$list, $media)
{
    // Telegram 2026-yil apreldan boshlab correct_option_id o'rniga correct_option_ids ro'yxatini yuboradi
    $right = $p['correct_option_ids'] ?? (isset($p['correct_option_id']) ? [$p['correct_option_id']] : []);
    if (($p['type'] ?? '') !== 'quiz' || count($right) !== 1) return false;
    $list[] = ['q' => $p['question'], 'o' => array_map(function ($o) { return $o['text']; }, $p['options']),
        'a' => (int)$right[0], 'e' => $p['explanation'] ?? '', 'm' => $media];
    return true;
}
function media_of($msg)
{
    foreach (['photo', 'video', 'animation', 'document', 'audio'] as $t) if (isset($msg[$t])) {
        $f = $t === 'photo' ? end($msg[$t]) : $msg[$t];
        return ['t' => $t, 'id' => $f['file_id']];
    }
    return null;
}
function ask_question_kb()
{
    return rkb([[['text' => '➕ Savol yaratish', 'request_poll' => ['type' => 'quiz']]]]);
}

function private_message($msg)
{
    global $TIMES, $SHUF;
    $uid = $msg['from']['id'];
    $chat = $msg['chat']['id'];
    $text = trim($msg['text'] ?? '');
    $st = user_state($uid);
    $cmd = strtolower(preg_replace('/@\S+/', '', strtok($text, ' ') ?: ''));

    // --- buyruqlar har doim ishlaydi ---
    if ($cmd === '/start' && strlen($text) > 7) {
        $id = trim(substr($text, 7));
        $q = load('quiz', $id);
        if ($q) return game_intro($chat, $q, $uid);
        return say($chat, 'Bunday test topilmadi.');
    }
    if ($cmd === '/start' || $cmd === '/help') {
        $st['step'] = null; set_state($uid, $st);
        $nm = h($msg['from']['first_name'] ?? '');
        return say($chat, "🧬 <b>" . ($nm !== '' ? "$nm, " : '') . "BioKimyoAtm botiga xush kelibsiz!</b>\n\n"
            . "🎓 <b>Sertifikat testi</b> — milliy sertifikat (BMBA) formatidagi 30 ta biologiya varianti. Javoblaringizni yozasiz, bot darhol tekshiradi. " . MS_PASS . "% va undan yuqori natija uchun sertifikat beriladi\n"
            . "📘 <b>Sertifikat nazariyasi</b> — milliy sertifikatga tayyorlanish uchun nazariy materiallar\n"
            . "📖 <b>Nazariy testlar</b> — sinflar bo'yicha (7-sinf, 10-sinf va boshqalar)\n"
            . "🗂 <b>Mavzulashtirilgan testlar</b> — mavzular bo'yicha testlar\n"
            . "🃏 <b>Flashcard</b> — daftaringiz rasmini yuboring, bot undan takrorlash uchun savol-javob kartochkalari tuzadi\n"
            . "📚 <b>Boshqa testlar</b> — laboratoriya, funksional diagnostika\n"
            . "👤 <b>Natijalarim</b> — sizning natijalaringiz va sertifikatlaringiz\n"
            . "➕ <b>Test yaratish</b> — o'z testingizni tuzib, guruhda o'tkazing\n\n"
            . "/stop — joriy testni to'xtatish",
            kb([[btn('🎓 Sertifikat testi', 'ms:menu'), btn('📘 Sertifikat nazariyasi', 'th:menu')],
                [btn('📖 Nazariy testlar', 'ct:g_nazariy'), btn('🗂 Mavzulashtirilgan', 'ct:g_mavzu')],
                [btn('🃏 Flashcard (konspektdan kartochka)', 'fc:menu')],
                [btn('📚 Boshqa testlar', 'ct:menu'), btn('👤 Natijalarim', 'ms:me')],
                [btn('➕ Test yaratish', 'nw'), btn('📁 Mening testlarim', 'my')]]));
    }
    if ($cmd === '/id') return say($chat, 'Sizning ID: <code>' . $uid . '</code>');
    if ($cmd === '/sertifikat') { $st['step'] = null; set_state($uid, $st); return ms_menu($chat); }
    if ($cmd === '/natijalarim') return ms_my_results($chat, $uid);
    if ($cmd === '/flashcard') { $st['step'] = null; set_state($uid, $st); return fc_menu($chat, $uid); }

    // --- flashcard: konspekt rasmi yoki matni ---
    $isImg = isset($msg['photo']) || (isset($msg['document']) && strpos($msg['document']['mime_type'] ?? '', 'image/') === 0);
    if (($isImg && empty($st['step'])) || ($st['step'] === 'fc_wait' && ($isImg || ($text !== '' && $text[0] !== '/')))) {
        if ($st['step'] === 'fc_wait') { $st['step'] = null; set_state($uid, $st); }
        return fc_handle_input($msg);
    }
    if ($cmd === '/newquiz') return start_create($chat, $uid);
    if ($cmd === '/mytests' || $cmd === '/myquizzes') return list_my($chat, $uid);
    if ($cmd === '/lab') return list_cat($chat, 'lab');
    if ($cmd === '/funk') return list_cat($chat, 'funk');
    if ($cmd === '/test') return cat_menu($chat);
    if ($cmd === '/stop') return stop_game($chat, $uid);
    if (preg_match('~^/q_([A-Za-z0-9_-]+)~', $text, $m)) {
        $q = load('quiz', $m[1]);
        return $q ? quiz_card($chat, $q) : say($chat, 'Test topilmadi.');
    }
    if ($cmd === '/cancel') {
        $st['step'] = null; set_state($uid, $st);
        return say($chat, 'Bekor qilindi.', nokb());
    }

    // --- sertifikat testi javoblari ---
    if (in_array($st['step'], ['ms1', 'ms2', 'ms_name'], true)) return ms_on_text($msg, $st);

    // --- bosqichma-bosqich yaratish ---
    switch ($st['step']) {
        case 'title':
            if ($text === '' || $text[0] === '/') return say($chat, 'Test nomini matn qilib yuboring. Bekor qilish: /cancel');
            $st['draft'] = ['title' => mb_substr($text, 0, 150), 'desc' => '', 'questions' => []];
            $st['step'] = 'desc'; set_state($uid, $st);
            return say($chat, "Yaxshi. Endi testingiz tavsifini yuboring. Bu ixtiyoriy, o'tkazib yuborish uchun /skip bosing.");
        case 'desc':
            if ($cmd !== '/skip') $st['draft']['desc'] = mb_substr($text, 0, 500);
            $st['step'] = 'questions'; set_state($uid, $st);
            return say($chat, "Endi birinchi savolni yuboring.\n\nPastdagi <b>➕ Savol yaratish</b> tugmasini bosing va viktorina tuzing: "
                . "savol, variantlar va to'g'ri javobni belgilang.\n\nSavoldan oldin rasm yoki video ham yuborishingiz mumkin, u savol bilan birga ko'rsatiladi.",
                ask_question_kb());
        case 'questions':
        case 'add_q':
            $isAdd = $st['step'] === 'add_q';
            if ($m = media_of($msg)) {
                $st['media'] = $m; set_state($uid, $st);
                return say($chat, "Rasm/video saqlandi. Endi unga tegishli savolni yuboring.", ask_question_kb());
            }
            if (isset($msg['poll'])) {
                if ($isAdd) {
                    $ok = false;
                    locked('quiz', $st['edit'], function ($q) use ($msg, $st, &$ok) {
                        if (!$q) return null;
                        $ok = save_question_from_poll($msg['poll'], $q['questions'], $st['media'] ?? null);
                        return $q;
                    });
                    $n = count(load('quiz', $st['edit'])['questions'] ?? []);
                } else {
                    $ok = save_question_from_poll($msg['poll'], $st['draft']['questions'], $st['media'] ?? null);
                    $n = count($st['draft']['questions']);
                }
                if (!$ok) return say($chat, "Iltimos, oddiy so'rovnoma emas, <b>viktorina</b> (quiz) turini tanlang va bitta to'g'ri javobni belgilang.", ask_question_kb());
                unset($st['media']); set_state($uid, $st);
                return say($chat, "✅ $n-savol qo'shildi.\n\nKeyingi savolni yuboring. Tugatgan bo'lsangiz /done, oxirgi savolni o'chirish uchun /undo bosing.", ask_question_kb());
            }
            if ($cmd === '/undo') {
                if ($isAdd) {
                    locked('quiz', $st['edit'], function ($q) { if ($q && count($q['questions']) > 1) array_pop($q['questions']); return $q; });
                    $n = count(load('quiz', $st['edit'])['questions'] ?? []);
                } else { array_pop($st['draft']['questions']); $n = count($st['draft']['questions']); set_state($uid, $st); }
                return say($chat, "Oxirgi savol o'chirildi. Hozir $n ta savol bor.");
            }
            if ($cmd === '/done') {
                if ($isAdd) {
                    $st['step'] = null; set_state($uid, $st);
                    say($chat, 'Saqlandi.', nokb());
                    return quiz_card($chat, load('quiz', $st['edit']));
                }
                if (!$st['draft']['questions']) return say($chat, 'Kamida bitta savol qo\'shing.');
                $st['step'] = 'time'; set_state($uid, $st);
                $rows = array_chunk(array_map(function ($l) { return ['text' => $l]; }, array_values($TIMES)), 3);
                return say($chat, "Har bir savolga qancha vaqt beriladi? Guruhda vaqt tugagach keyingi savol chiqadi.", rkb($rows));
            }
            return say($chat, "Savolni <b>➕ Savol yaratish</b> tugmasi orqali viktorina qilib yuboring. Tugatish: /done", ask_question_kb());
        case 'time':
            $t = array_search($text, $TIMES, true);
            if ($t === false) return say($chat, 'Pastdagi tugmalardan birini tanlang.');
            $st['draft']['time'] = $t; $st['step'] = 'shuffle'; set_state($uid, $st);
            return say($chat, "Savollar va javoblarni aralashtiraymi?", rkb(array_map(function ($l) { return [['text' => $l]]; }, array_values($SHUF))));
        case 'shuffle':
            $s = array_search($text, $SHUF, true);
            if ($s === false) return say($chat, 'Pastdagi tugmalardan birini tanlang.');
            $q = $st['draft'] + ['shuffle' => $s];
            $q['id'] = new_id(); $q['owner'] = $uid; $q['created'] = time(); $q['plays'] = 0; $q['people'] = [];
            store('quiz', $q['id'], $q);
            $st['quizzes'][] = $q['id']; $st['step'] = null; unset($st['draft']); set_state($uid, $st);
            say($chat, '👍 Test yaratildi!', nokb());
            return quiz_card($chat, $q);
        case 'e_title':
        case 'e_desc':
            $field = $st['step'] === 'e_title' ? 'title' : 'desc';
            $val = $cmd === '/skip' && $field === 'desc' ? '' : mb_substr($text, 0, $field === 'title' ? 150 : 500);
            if (($val === '' || $val[0] === '/') && $field === 'title') return say($chat, 'Nomni matn qilib yuboring.');
            locked('quiz', $st['edit'], function ($q) use ($field, $val) { if ($q) $q[$field] = $val; return $q; });
            $st['step'] = null; set_state($uid, $st);
            return quiz_card($chat, load('quiz', $st['edit']), "✅ O'zgartirildi.\n\n");
    }

    if (isset($msg['poll'])) {
        // Savol to'g'ridan-to'g'ri yuborilsa — yangi test boshlaymiz
        return say($chat, "Yangi test yaratish uchun avval /newquiz bosing.");
    }
    return say($chat, "Buyruqni tushunmadim. /help ni bosing.");
}

function start_create($chat, $uid)
{
    $st = user_state($uid);
    $st['step'] = 'title'; unset($st['draft'], $st['media']); set_state($uid, $st);
    say($chat, "Keling, yangi test yaratamiz. Avval testingiz <b>nomini</b> yuboring.\n\nMasalan: «Biologiya, 1-qism»", nokb());
}
function list_my($chat, $uid)
{
    $st = user_state($uid);
    $lines = [];
    foreach (array_reverse($st['quizzes'] ?? []) as $id) {
        $q = load('quiz', $id);
        if ($q) $lines[] = '<b>' . h($q['title']) . '</b> — ' . count($q['questions']) . " ta savol\n/q_" . $id;
    }
    if (!$lines) return say($chat, "Sizda hali test yo'q. /newquiz bilan yarating.");
    foreach (str_split_utf("📚 <b>Mening testlarim</b>\n\n" . implode("\n\n", $lines), 3500) as $part) say($chat, $part);
}
/** Bo'lim testlarini savollar faylidan yaratadi; fayl o'zgargan bo'lsa yangilaydi. */
function seed_cats()
{
    global $CATS;
    $mark = load('', 'seeded') ?: [];
    $changed = false;
    foreach ($CATS as $cat => $c) {
        $file = __DIR__ . '/' . $c[2];
        $mt = @filemtime($file);
        if (!$mt || ($mark[$cat]['mt'] ?? 0) == $mt) continue;
        $all = json_decode(file_get_contents($file), true);
        if (!$all) continue;
        // bo'limlar: {"sections": [{"title", "questions"}]} yoki oddiy ro'yxat
        $secs = isset($all['sections']) ? $all['sections'] : [['title' => null, 'questions' => $all['questions'] ?? $all]];
        $grouped = !empty($c[4]);
        $parts = []; $smap = [];
        foreach ($secs as $si => $sec) {
            $qs = $sec['questions'];
            foreach ($qs as $k => $x) if (!isset($qs[$k]['n'])) $qs[$k]['n'] = $k + 1;
            $chunks = array_chunk($qs, PART_SIZE);
            $ids = [];
            foreach ($chunks as $ci => $ch) {
                $range = $ch[0]['n'] . '–' . end($ch)['n'];
                if ($sec['title'] === null) $title = $c[3] . ' ' . (count($parts) + 1) . '-qism (' . $range . ')';
                else $title = $c[3] . ' · ' . $sec['title'] . (count($chunks) > 1 ? ' (' . $range . ')' : '');
                $parts[] = ['title' => $title, 'qs' => $ch, 'numbered' => $sec['title'] === null];
                $ids[] = count($parts);
            }
            if ($sec['title'] !== null) $smap[] = ['t' => $sec['title'], 'ids' => $ids];
        }
        foreach ($parts as $i => $part) {
            $id = $cat . ($i + 1);
            $old = load('quiz', $id) ?: [];
            store('quiz', $id, ['id' => $id, 'owner' => ADMIN_ID, 'title' => $part['title'],
                'desc' => $c[1], 'time' => $old['time'] ?? 30, 'shuffle' => $old['shuffle'] ?? ($grouped ? 'a' : 'none'),
                'questions' => array_map(function ($x) use ($part) {
                    return ['q' => ($part['numbered'] ? $x['n'] . '. ' : '') . $x['q'], 'o' => $x['o'], 'a' => $x['a'], 'e' => $x['e'] ?? '',
                        'm' => null, 'img' => $x['img'] ?? null, 'fix' => !empty($x['fix'])];
                }, $part['qs']),
                'created' => $old['created'] ?? time(), 'plays' => $old['plays'] ?? 0, 'people' => $old['people'] ?? []]);
        }
        for ($i = count($parts) + 1; load('quiz', $cat . $i); $i++) drop('quiz', $cat . $i); // ortiqcha qismlar
        $mark[$cat] = ['mt' => $mt, 'parts' => count($parts), 'sections' => $smap];
        $changed = true;
    }
    if ($changed) store('', 'seeded', $mark);
    return $mark;
}

function list_cat($chat, $cat)
{
    global $CATS;
    if (!isset($CATS[$cat])) return;
    $name = $CATS[$cat][0]; $desc = $CATS[$cat][1];
    $mk = seed_cats()[$cat] ?? [];
    $n = $mk['parts'] ?? 0;
    $act = $chat < 0 ? 'st:' : 'cd:';
    $back = [btn('⬅️ Orqaga', !empty($CATS[$cat][4]) ? 'ct:g_' . $CATS[$cat][4] : 'ct:menu')];
    if (!empty($mk['sections'])) {
        $rows = [];
        foreach ($mk['sections'] as $si => $sec) {
            $cnt = 0;
            foreach ($sec['ids'] as $id) { $q = load('quiz', $cat . $id); $cnt += $q ? count($q['questions']) : 0; }
            $label = mb_substr($sec['t'], 0, 48) . " · $cnt";
            $rows[] = [count($sec['ids']) === 1 ? btn($label, $act . $cat . $sec['ids'][0]) : btn($label . ' ▸', 'cs:' . $cat . ':' . $si)];
        }
        $rows[] = $back;
        return say($chat, "<b>" . h($name) . "</b>\n" . h($desc) . "\n\nMavzuni tanlang (oxiridagi son — savollar soni):", kb($rows));
    }
    $btns = [];
    for ($i = 1; $i <= $n; $i++) if ($q = load('quiz', $cat . $i)) {
        $t = preg_replace('/^.*?(\d+-qism)/u', '$1', $q['title']);
        $btns[] = btn($t, $act . $cat . $i);
    }
    if (!$btns) return say($chat, "Bu testlar hali yuklanmagan (setup.php ni ishga tushiring).");
    $rows = array_chunk($btns, $n > 10 ? 2 : 1);
    $rows[] = $back;
    say($chat, "<b>" . $name . "</b>\n" . h($desc) . "\n\nQismni tanlang:", kb($rows));
}
function list_section($chat, $cat, $si)
{
    $mk = seed_cats()[$cat] ?? [];
    $sec = $mk['sections'][$si] ?? null;
    if (!$sec) return;
    $act = $chat < 0 ? 'st:' : 'cd:';
    $rows = [];
    foreach ($sec['ids'] as $id) if ($q = load('quiz', $cat . $id)) {
        $rows[] = [btn(preg_match('/\(([^()]*)\)$/u', $q['title'], $m) ? $m[1] . '-savollar' : $q['title'], $act . $cat . $id)];
    }
    $rows[] = [btn('⬅️ Orqaga', 'ct:' . $cat)];
    say($chat, "<b>" . h($sec['t']) . "</b>\nQismni tanlang:", kb($rows));
}
function cat_menu($chat)
{
    global $CATS, $GROUPS;
    $rows = [];
    foreach ($GROUPS as $g => $info) $rows[] = [btn($info[0], 'ct:g_' . $g)];
    foreach ($CATS as $k => $c) if (empty($c[4])) $rows[] = [btn($c[0], 'ct:' . $k)];
    say($chat, "📚 <b>Tayyor testlar</b>\nBo'limni tanlang:", kb($rows));
}
function group_menu($chat, $g)
{
    global $CATS, $GROUPS;
    if (!isset($GROUPS[$g])) return;
    $btns = [];
    foreach ($CATS as $k => $c) if (($c[4] ?? '') === $g) $btns[] = btn($c[0], 'ct:' . $k);
    $rows = array_chunk($btns, 2);
    $rows[] = [btn('⬅️ Bo\'limlar', 'ct:menu')];
    $txt = "<b>" . $GROUPS[$g][0] . "</b>\n" . h($GROUPS[$g][1]) . "\n\n";
    say($chat, $txt . ($btns ? "Tanlang:" : "⏳ Bu bo'limga testlar tez orada qo'shiladi."), kb($rows));
}

// =================== Sertifikat nazariyasi (materiallar) ===================
// nazariya/index.json: [{"title": "Hujayra", "file": "hujayra.pdf"}, ...]; fayllar nazariya/ papkasida
function theory_list()
{
    $l = json_decode(@file_get_contents(__DIR__ . '/nazariya/index.json'), true);
    return is_array($l) ? $l : [];
}
function theory_menu($chat)
{
    $l = theory_list();
    $rows = [];
    foreach ($l as $i => $t) $rows[] = [btn('📄 ' . $t['title'], 'th:' . $i)];
    say($chat, "📘 <b>Milliy sertifikat nazariyasi</b>\nBiologiyadan milliy sertifikatga tayyorlanish uchun nazariy materiallar.\n\n"
        . ($l ? "Mavzuni tanlang:" : "⏳ Materiallar tez orada qo'shiladi."), kb($rows ?: [[btn('🎓 Sertifikat testi', 'ms:menu')]]));
}
function theory_send($chat, $i)
{
    $l = theory_list();
    if (!isset($l[$i])) return;
    $f = __DIR__ . '/nazariya/' . basename($l[$i]['file']);
    if (!is_file($f)) return say($chat, 'Fayl topilmadi.');
    tg_file('sendDocument', ['chat_id' => $chat, 'caption' => '📘 ' . $l[$i]['title']], 'document', $f, 'th_' . basename($f) . '_' . filemtime($f));
}

// =================== O'yin (test o'tkazish) ===================
function game_intro($chat, $q, $by)
{
    $g = load('game', $chat);
    $busy = $g && (($g['state'] === 'running' && time() < ($g['deadline'] ?? time()) + 600)
        || ($g['state'] === 'countdown' && time() < ($g['deadline'] ?? 0) + 30));
    if ($busy) return say($chat, "Bu chatda boshqa test ketyapti. Avval uni /stop bilan to'xtating.");
    if ($g) cleanup($g); // tayyorlanish yoki pauzada qolib ketgan eski test
    $private = $chat > 0;
    $order = range(0, count($q['questions']) - 1);
    if (in_array($q['shuffle'], ['all', 'q'], true)) shuffle($order);
    $g = ['quiz' => $q['id'], 'title' => $q['title'], 'time' => $q['time'], 'order' => $order, 'idx' => -1,
        'state' => 'lobby', 'by' => $by, 'ready' => [], 'players' => [], 'missed' => 0, 'current' => null,
        'private' => $private, 'started' => null];
    $text = "🎲 <b>«" . h($q['title']) . "»</b> testiga tayyorlaning\n" . (!empty($q['desc']) ? h($q['desc']) . "\n" : '')
        . "\n🖊 " . count($q['questions']) . " ta savol\n⏱ Har bir savolga " . tlabel($q['time'])
        . ($private ? '' : "\n📰 Ovozlar guruh a'zolariga ko'rinadi")
        . "\n\n" . ($private ? "Tayyor bo'lsangiz, pastdagi tugmani bosing. To'xtatish: /stop"
            : "Test kamida " . GROUP_MIN_READY . " kishi tayyor bo'lganda boshlanadi. To'xtatish: /stop");
    $m = say($chat, $text, kb([[btn('✅ Tayyorman!', 'rd')]]));
    $g['intro'] = $m['message_id'] ?? null;
    $g['intro_text'] = $text;
    store('game', $chat, $g);
}

function on_ready($cq)
{
    $chat = $cq['message']['chat']['id'];
    $u = $cq['from'];
    $start = false; $count = 0; $text = '';
    locked('game', $chat, function ($g) use ($u, &$start, &$count, &$text) {
        if (!$g || $g['state'] !== 'lobby') return $g;
        $g['ready']['u' . $u['id']] = uname($u);
        $count = count($g['ready']);
        $text = $g['intro_text'];
        if ($g['private'] || $count >= GROUP_MIN_READY) { $g['state'] = 'countdown'; $g['deadline'] = time(); $start = true; }
        return $g;
    });
    tg('answerCallbackQuery', ['callback_query_id' => $cq['id'], 'text' => $start || $count ? '' : 'Test allaqachon boshlangan.']);
    if (!$start) {
        if ($count) tg('editMessageText', ['chat_id' => $chat, 'message_id' => $cq['message']['message_id'], 'parse_mode' => 'HTML',
            'text' => $text . "\n\n👥 Tayyor: $count / " . GROUP_MIN_READY, 'reply_markup' => ['inline_keyboard' => [[btn('✅ Tayyorman!', 'rd')]]]]);
        return;
    }
    $mid = $cq['message']['message_id'];
    foreach (['3️⃣', '2️⃣', '1️⃣'] as $n) {
        tg('editMessageText', ['chat_id' => $chat, 'message_id' => $mid, 'parse_mode' => 'HTML', 'text' => $text . "\n\n🚀 Boshlanmoqda... $n"]);
        sleep(1);
    }
    tg('editMessageText', ['chat_id' => $chat, 'message_id' => $mid, 'parse_mode' => 'HTML', 'text' => $text . "\n\n🏁 Boshlandi!"]);
    $pid = null;
    locked('game', $chat, function ($g) use ($chat, &$pid) {
        if (!$g || $g['state'] !== 'countdown') return $g;
        $g['state'] = 'running'; $g['started'] = microtime(true);
        return next_question($chat, $g, $pid);
    });
    if ($pid) schedule_tick($chat, $pid);
}

/** Aynan bir xil variantlar bittadan qoladi (to'g'risi albatta), aks holda to'g'ri javob ham "xato" bo'lib chiqadi. */
function uniq_opts($o, $a)
{
    $n = function ($s) { return trim(preg_replace('/\s+/u', ' ', (string)$s)); };
    $seen = [$n($o[$a]) => 1]; $keep = [];
    foreach ($o as $k => $t) {
        if ($k != $a) { if (isset($seen[$n($t)])) continue; $seen[$n($t)] = 1; }
        $keep[] = $k;
    }
    return count($keep) >= 2 ? $keep : array_keys($o);
}

/** Keyingi savolni yuboradi yoki testni yakunlaydi. Yangi holatni qaytaradi. */
function next_question($chat, $g, &$pid)
{
    $g['idx']++;
    if ($g['idx'] >= count($g['order'])) { finish_game($chat, $g); return null; }
    $q = load('quiz', $g['quiz']);
    $x = $q['questions'][$g['order'][$g['idx']]] ?? null;
    if (!$x) { // test o'yin paytida o'chirilgan yoki qisqargan
        $g['idx']--;
        say($chat, "⚠️ Bu test o'chirilgan yoki o'zgartirilgan, shuning uchun to'xtatildi.");
        finish_game($chat, $g, true);
        return null;
    }
    $perm = empty($x['fix']) ? uniq_opts($x['o'], $x['a']) : range(0, count($x['o']) - 1);
    if (in_array($q['shuffle'], ['all', 'a'], true) && empty($x['fix'])) shuffle($perm);
    $texts = []; $correct = 0;
    foreach ($perm as $k => $orig) { $texts[] = $x['o'][$orig]; if ($orig == $x['a']) $correct = $k; }
    if (!empty($x['m'])) {
        $map = ['photo' => 'sendPhoto', 'video' => 'sendVideo', 'animation' => 'sendAnimation', 'document' => 'sendDocument', 'audio' => 'sendAudio'];
        tg($map[$x['m']['t']], ['chat_id' => $chat, $x['m']['t'] => $x['m']['id']]);
    }
    $n = count($g['order']);
    $head = '[' . ($g['idx'] + 1) . '/' . $n . '] ';
    if (!empty($x['img']) && is_file($f = __DIR__ . '/tests/img/' . basename($x['img']))) {
        tg_file('sendPhoto', ['chat_id' => $chat, 'caption' => $head . 'savol rasmi ⬇️'], 'photo', $f, 'img_' . basename($x['img']));
    }
    $long = mb_strlen($head . $x['q']) > 290;
    foreach ($texts as $t) if (mb_strlen($t) > 100) $long = true;
    if ($long) {
        // So'rovnomaga sig'maydi: to'liq matn alohida xabarda, so'rovnomada harflar
        $L = 'ABCDEFGHIJKL';
        $body = '<b>' . $head . '</b>' . h($x['q']) . "\n";
        foreach ($texts as $k => $t) $body .= "\n<b>" . $L[$k] . ')</b> ' . h($t);
        say($chat, mb_substr($body, 0, 4000));
        $question = $head . 'Savol yuqorida ⬆️ To‘g‘ri javob harfini tanlang:';
        $opts = array_map(function ($k) use ($L) { return ['text' => $L[$k]]; }, array_keys($texts));
    } else {
        $question = $head . $x['q'];
        $opts = array_map(function ($t) { return ['text' => $t]; }, $texts);
    }
    $params = ['chat_id' => $chat, 'question' => mb_substr($question, 0, 300),
        'options' => $opts, 'type' => 'quiz', 'correct_option_ids' => [$correct], 'is_anonymous' => false, 'open_period' => $g['time']];
    if (!empty($x['e'])) $params['explanation'] = mb_substr($x['e'], 0, 200);
    $m = tg('sendPoll', $params);
    if (!$m && stripos($GLOBALS['TG_ERR'] ?? '', 'correct') !== false) { // eski format
        unset($params['correct_option_ids']);
        $m = tg('sendPoll', $params + ['correct_option_id' => $correct]);
    }
    if (!$m) {
        say($chat, '⚠️ Savol yuborilmadi: ' . h($GLOBALS['TG_ERR'] ?? '') . "\nTest to'xtatildi.");
        finish_game($chat, $g, true);
        return null;
    }
    $pid = $m['poll']['id'];
    store('poll', $pid, ['chat' => $chat, 'a' => $correct]);
    $g['current'] = $pid; $g['current_msg'] = $m['message_id'];
    $g['sent'] = microtime(true); $g['deadline'] = time() + $g['time'];
    $g['answered'] = [];
    $g['polls'][] = $pid;
    return $g;
}

function on_poll_answer($a)
{
    $info = load('poll', $a['poll_id']);
    if (!$info || empty($a['user'])) return;
    $chat = $info['chat'];
    $GLOBALS['CUR_CHAT'] = $chat;
    $u = $a['user'];
    $pid = $a['poll_id'];
    $newpid = null; $advanced = false; $oldmsg = null;
    locked('game', $chat, function ($g) use ($a, $u, $pid, $info, $chat, &$newpid, &$advanced, &$oldmsg) {
        if (!$g || $g['state'] !== 'running' || $g['current'] !== $pid) return $g;
        $key = 'u' . $u['id'];
        if (isset($g['answered'][$key]) || empty($a['option_ids'])) return $g;
        $g['answered'][$key] = 1;
        if (!isset($g['players'][$key])) $g['players'][$key] = ['name' => uname($u), 'ok' => 0, 'bad' => 0, 'time' => 0.0];
        $p = &$g['players'][$key];
        if ($a['option_ids'][0] == $info['a']) $p['ok']++; else $p['bad']++;
        $p['time'] += microtime(true) - $g['sent'];
        unset($p);
        $g['missed'] = 0;
        // Shaxsiy chatda — darhol keyingi savol. Guruhda — hamma tayyorlar javob bergan bo'lsa.
        $everyone = !$g['private'] && count($g['ready']) > 0 && !array_diff_key($g['ready'], $g['answered']);
        if ($g['private'] || $everyone) {
            $advanced = true; $oldmsg = $g['current_msg'];
            return next_question($chat, $g, $newpid);
        }
        return $g;
    });
    if ($advanced && $oldmsg) tg('stopPoll', ['chat_id' => $chat, 'message_id' => $oldmsg]);
    if ($newpid) schedule_tick($chat, $newpid);
}

/** Savol vaqti tugadi. */
function on_timeout($chat, $pid)
{
    $newpid = null; $paused = false;
    locked('game', $chat, function ($g) use ($chat, $pid, &$newpid, &$paused) {
        if (!$g || $g['state'] !== 'running' || $g['current'] !== $pid) return $g;
        if (!$g['answered']) $g['missed']++;
        $limit = $g['private'] ? 1 : 2;
        if ($g['missed'] >= $limit) {
            $g['state'] = 'paused'; $paused = true;
            return $g;
        }
        return next_question($chat, $g, $newpid);
    });
    if ($paused) say($chat, "⏸ <b>Test to'xtab turibdi</b>, chunki " . ($chat > 0 ? 'siz javob bermadingiz.' : "hech kim javob bermayapti.")
        . "\n\nDavom ettirish uchun pastdagi tugmani bosing.", kb([[btn('▶️ Davom ettirish', 'rs')], [btn('⏹ Tugatish', 'sp')]]));
    if ($newpid) schedule_tick($chat, $newpid);
}

function on_resume($cq)
{
    $chat = $cq['message']['chat']['id'];
    $newpid = null;
    locked('game', $chat, function ($g) use ($chat, &$newpid) {
        if (!$g || $g['state'] !== 'paused') return $g;
        $g['state'] = 'running'; $g['missed'] = 0;
        return next_question($chat, $g, $newpid);
    });
    tg('answerCallbackQuery', ['callback_query_id' => $cq['id']]);
    tg('deleteMessage', ['chat_id' => $chat, 'message_id' => $cq['message']['message_id']]);
    if ($newpid) schedule_tick($chat, $newpid);
}

function stop_game($chat, $uid)
{
    $g = load('game', $chat);
    if (!$g || $g['state'] === 'done') return say($chat, 'Hozir hech qanday test ketmayapti.');
    if (!$g['private'] && $uid != $g['by'] && !is_admin($chat, $uid))
        return say($chat, "Testni faqat uni boshlagan odam yoki guruh adminlari to'xtata oladi.");
    $old = null;
    locked('game', $chat, function ($g) use (&$old) { $old = $g; return null; });
    if (!$old) return;
    if (!empty($old['current_msg']) && $old['state'] === 'running') tg('stopPoll', ['chat_id' => $chat, 'message_id' => $old['current_msg']]);
    if ($old['state'] === 'lobby' || $old['state'] === 'countdown') { cleanup($old); return say($chat, "Test bekor qilindi."); }
    finish_game($chat, $old, true);
}

function cleanup($g) { foreach ($g['polls'] ?? [] as $p) drop('poll', $p); }

function finish_game($chat, $g, $stopped = false)
{
    cleanup($g);
    $asked = $stopped ? max(0, min($g['idx'] + 1, count($g['order']))) : count($g['order']);
    $q = load('quiz', $g['quiz']);
    // statistika
    locked('quiz', $g['quiz'], function ($q) use ($g) {
        if (!$q) return null;
        $q['plays'] = ($q['plays'] ?? 0) + 1;
        foreach ($g['players'] as $k => $p) $q['people'][$k] = 1;
        $q['answers'] = ($q['answers'] ?? 0) + array_sum(array_map(function ($p) { return $p['ok'] + $p['bad']; }, $g['players']));
        $q['correct'] = ($q['correct'] ?? 0) + array_sum(array_column($g['players'], 'ok'));
        return $q;
    });
    $title = h($g['title']);
    $head = ($stopped ? "⏹ <b>«{$title}»</b> testi to'xtatildi!" : "🏁 <b>«{$title}»</b> testi yakunlandi!");
    $buttons = [[btn('🔄 Qaytadan', 'st:' . $g['quiz'])], [ubtn('👥 Guruhda boshlash', link_group($g['quiz']))],
        [['text' => '📤 Ulashish', 'switch_inline_query' => $g['quiz']]]];
    if ($g['private']) {
        $p = reset($g['players']) ?: ['ok' => 0, 'bad' => 0, 'time' => 0];
        $miss = max(0, $asked - $p['ok'] - $p['bad']);
        $txt = "$head\n\nSiz $asked ta savolga javob berdingiz:\n\n✅ To'g'ri — {$p['ok']}\n❌ Xato — {$p['bad']}\n⌛️ O'tkazib yuborilgan — $miss\n⏱ " . dur($p['time']);
        say($chat, $txt, kb($buttons));
    } else {
        $ps = array_values($g['players']);
        usort($ps, function ($a, $b) { return $b['ok'] <=> $a['ok'] ?: $a['time'] <=> $b['time']; });
        $med = ['🥇', '🥈', '🥉'];
        $lines = [];
        foreach ($ps as $i => $p) $lines[] = ($med[$i] ?? ($i + 1) . '.') . ' ' . h($p['name']) . ' — <b>' . $p['ok'] . '</b> (' . dur($p['time']) . ')';
        $txt = "$head\n\n$asked ta savolga javob berildi\n\n" . ($lines ? implode("\n", $lines) . "\n\n🏆 G'oliblarni tabriklaymiz!" : 'Hech kim javob bermadi.');
        foreach (str_split_utf($txt, 4000) as $i => $part) say($chat, $part, $i ? [] : kb($buttons));
    }
}
/** Uzun matnni qator oxiridan bo'ladi (teglar o'rtasidan kesilmasligi uchun). */
function str_split_utf($s, $n)
{
    $o = []; $cur = '';
    foreach (explode("\n", $s) as $line) {
        if ($cur !== '' && mb_strlen($cur) + mb_strlen($line) + 1 > $n) { $o[] = $cur; $cur = ''; }
        $cur .= ($cur === '' ? '' : "\n") . $line;
    }
    if (trim($cur) !== '') $o[] = $cur;
    return $o;
}

// =================== Taymer ===================
function schedule_tick($chat, $pid)
{
    $url = 'https://' . $_SERVER['HTTP_HOST'] . $_SERVER['SCRIPT_NAME']
        . '?tick=1&chat=' . urlencode($chat) . '&pid=' . urlencode($pid) . '&key=' . urlencode(WEBHOOK_SECRET);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 1500, CURLOPT_NOSIGNAL => 1,
        CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0]);
    curl_exec($ch);
    curl_close($ch);
}

// =================== Tahrirlash va statistika ===================
function edit_menu($chat, $q, $mid = null)
{
    $rows = [[btn('📝 Nomi', 'en:' . $q['id']), btn('📄 Tavsifi', 'eds:' . $q['id'])],
        [btn('⏱ Vaqt', 'et:' . $q['id']), btn('🔀 Aralashtirish', 'eh:' . $q['id'])],
        [btn('➕ Savol qo\'shish', 'ea:' . $q['id'])],
        [btn('🗑 Testni o\'chirish', 'dl:' . $q['id'])],
        [btn('⬅️ Orqaga', 'cd:' . $q['id'])]];
    $t = "✏️ <b>Tahrirlash</b>\n\n" . quiz_summary($q);
    if ($mid) tg('editMessageText', ['chat_id' => $chat, 'message_id' => $mid, 'text' => $t, 'parse_mode' => 'HTML', 'reply_markup' => ['inline_keyboard' => $rows]]);
    else say($chat, $t, kb($rows));
}

function on_callback($cq)
{
    global $TIMES, $SHUF;
    $data = $cq['data'] ?? '';
    $uid = $cq['from']['id'];
    $chat = $cq['message']['chat']['id'] ?? null;
    $mid = $cq['message']['message_id'] ?? null;
    $GLOBALS['CUR_CHAT'] = $chat;
    list($act, $id, $arg) = array_pad(explode(':', $data, 3), 3, null);
    $ans = function ($t = '', $alert = false) use ($cq) { tg('answerCallbackQuery', ['callback_query_id' => $cq['id'], 'text' => $t, 'show_alert' => $alert]); };

    if ($act === 'rd') return on_ready($cq);
    if ($act === 'rs') return on_resume($cq);
    if ($act === 'sp') { $ans(); return stop_game($chat, $uid); }
    if ($act === 'nw') { $ans(); return start_create($chat, $uid); }
    if ($act === 'my') { $ans(); return list_my($chat, $uid); }
    if ($act === 'ms') return ms_callback($cq, $id, $arg);
    if ($act === 'fc') return fc_callback($cq, $id, $arg);
    if ($act === 'ct') {
        $ans();
        if ($id === 'menu') return cat_menu($chat);
        if (strpos($id, 'g_') === 0) return group_menu($chat, substr($id, 2));
        return list_cat($chat, $id);
    }
    if ($act === 'cs') { $ans(); return list_section($chat, $id, (int)$arg); }
    if ($act === 'th') { $ans(); return $id === 'menu' ? theory_menu($chat) : theory_send($chat, (int)$id); }
    if (!$chat) return $ans();

    $q = $id ? load('quiz', $id) : null;
    if (!$q) return $ans('Test topilmadi.', true);
    if ($act === 'st') { $ans(); return game_intro($chat, $q, $uid); }
    if ($act === 'cd') { $ans(); return quiz_card($chat, $q); }
    if ($act === 'sx') {
        $ans();
        $avg = !empty($q['answers']) ? round($q['correct'] / $q['answers'] * 100) : 0;
        return say($chat, "📊 <b>" . h($q['title']) . "</b>\n\n🎲 O'tkazildi: " . ($q['plays'] ?? 0) . " marta\n👥 Qatnashganlar: "
            . count($q['people'] ?? []) . " kishi\n🎯 To'g'ri javoblar ulushi: $avg%");
    }
    // quyidagilar faqat egasi uchun
    if ($q['owner'] != $uid) return $ans('Bu testni faqat uning egasi tahrirlay oladi.', true);
    $st = user_state($uid);
    switch ($act) {
        case 'ed': $ans(); return edit_menu($chat, $q, $mid);
        case 'en': $ans(); $st['step'] = 'e_title'; $st['edit'] = $id; set_state($uid, $st); return say($chat, 'Yangi nomni yuboring:');
        case 'eds': $ans(); $st['step'] = 'e_desc'; $st['edit'] = $id; set_state($uid, $st); return say($chat, 'Yangi tavsifni yuboring (yoki /skip — tavsifsiz):');
        case 'ea': $ans(); $st['step'] = 'add_q'; $st['edit'] = $id; set_state($uid, $st);
            return say($chat, "Yangi savollarni yuboring. Tugatgach /done.", ask_question_kb());
        case 'et':
            $ans();
            $rows = array_chunk(array_map(function ($t, $l) use ($id) { return btn($l, "ts:$id:$t"); }, array_keys($TIMES), $TIMES), 3);
            return tg('editMessageReplyMarkup', ['chat_id' => $chat, 'message_id' => $mid, 'reply_markup' => ['inline_keyboard' => $rows]]);
        case 'ts':
            $ans('Saqlandi');
            $q = locked('quiz', $id, function ($q) use ($arg) { if ($q) $q['time'] = (int)$arg; return $q; });
            return edit_menu($chat, $q, $mid);
        case 'eh':
            $ans();
            $rows = array_map(function ($k, $l) use ($id) { return [btn($l, "hs:$id:$k")]; }, array_keys($SHUF), $SHUF);
            return tg('editMessageReplyMarkup', ['chat_id' => $chat, 'message_id' => $mid, 'reply_markup' => ['inline_keyboard' => $rows]]);
        case 'hs':
            $ans('Saqlandi');
            $q = locked('quiz', $id, function ($q) use ($arg, $SHUF) { if ($q && isset($SHUF[$arg])) $q['shuffle'] = $arg; return $q; });
            return edit_menu($chat, $q, $mid);
        case 'dl':
            $ans();
            return tg('editMessageReplyMarkup', ['chat_id' => $chat, 'message_id' => $mid, 'reply_markup' => ['inline_keyboard' => [
                [btn("Ha, o'chirilsin", 'dy:' . $id)], [btn('Yo\'q', 'ed:' . $id)]]]]);
        case 'dy':
            $ans("O'chirildi");
            drop('quiz', $id);
            $st['quizzes'] = array_values(array_diff($st['quizzes'] ?? [], [$id])); set_state($uid, $st);
            return tg('editMessageText', ['chat_id' => $chat, 'message_id' => $mid, 'text' => "🗑 Test o'chirildi."]);
    }
    $ans();
}

function on_inline($iq)
{
    $uid = $iq['from']['id'];
    $qs = trim($iq['query'] ?? '');
    $ids = [];
    if ($qs !== '' && load('quiz', $qs)) $ids[] = $qs;
    else {
        $st = user_state($uid);
        foreach (array_reverse($st['quizzes'] ?? []) as $id) {
            $q = load('quiz', $id);
            if ($q && ($qs === '' || stripos($q['title'], $qs) !== false)) $ids[] = $id;
        }
        global $CATS;
        $seeded = seed_cats();
        foreach ($CATS as $c => $info) for ($i = 1; $i <= ($seeded[$c]['parts'] ?? 0); $i++) {
            $q = load('quiz', $c . $i);
            if ($q && ($qs === '' || stripos($q['title'], $qs) !== false)) $ids[] = $c . $i;
        }
    }
    $res = [];
    foreach (array_slice(array_unique($ids), 0, 20) as $id) {
        $q = load('quiz', $id);
        $res[] = ['type' => 'article', 'id' => $id, 'title' => $q['title'],
            'description' => count($q['questions']) . ' ta savol · ' . tlabel($q['time']),
            'input_message_content' => ['message_text' => "🎲 " . quiz_summary($q), 'parse_mode' => 'HTML'],
            'reply_markup' => ['inline_keyboard' => [[ubtn('▶️ Testni boshlash', link_start($id))], [ubtn('👥 Guruhda boshlash', link_group($id))]]]];
    }
    tg('answerInlineQuery', ['inline_query_id' => $iq['id'], 'results' => $res, 'cache_time' => 5, 'is_personal' => true]);
}

function group_message($msg)
{
    $chat = $msg['chat']['id'];
    $uid = $msg['from']['id'] ?? 0;
    $text = trim($msg['text'] ?? '');
    $cmd = strtolower(preg_replace('/@\S+/', '', strtok($text, ' ') ?: ''));
    $arg = trim((string)strtok(' '));
    if ($cmd === '/start' && $arg !== '') {
        $q = load('quiz', $arg);
        return $q ? game_intro($chat, $q, $uid) : say($chat, 'Test topilmadi.');
    }
    if ($cmd === '/stop') return stop_game($chat, $uid);
    if ($cmd === '/test') return cat_menu($chat);
    if ($cmd === '/lab') return list_cat($chat, 'lab');
    if ($cmd === '/funk') return list_cat($chat, 'funk');
    if ($cmd === '/start' || $cmd === '/help')
        return say($chat, "Guruhda test o'tkazish uchun /test bosing yoki botning shaxsiy chatida test yaratib, «👥 Guruhda boshlash» tugmasidan foydalaning.\n/stop — testni to'xtatish",
            kb([[ubtn('➕ Test yaratish', 'https://t.me/' . me() . '?start')]]));
}

require __DIR__ . '/ms.php';
require __DIR__ . '/fc.php';

// =================== Kirish nuqtasi ===================
$IS_TICK = isset($_GET['tick']) && hash_equals(WEBHOOK_SECRET, (string)($_GET['key'] ?? ''));
if (!$IS_TICK && ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '') !== WEBHOOK_SECRET) {
    http_response_code(403);
    exit('forbidden');
}

if ($IS_TICK) {
    $chat = $_GET['chat'] ?? '';
    $pid = $_GET['pid'] ?? '';
    $GLOBALS['CUR_CHAT'] = $chat;
    ignore_user_abort(true);
    @set_time_limit(400);
    echo 'ok';
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
    else { @ob_end_flush(); @flush(); }
    $g = load('game', $chat);
    if (!$g || ($g['current'] ?? null) !== $pid) exit;
    // savolga javob berilib, keyingisi chiqqan bo'lsa, kutib o'tirmaydi (serverni band qilmaydi)
    $end = min((int)$g['deadline'] + 1, time() + 310);
    while (($left = $end - time()) > 0) {
        sleep(min($left, 2));
        if ((load('game', $chat)['current'] ?? null) !== $pid) exit;
    }
    on_timeout($chat, $pid);
    exit;
}

$u = json_decode(file_get_contents('php://input'), true);
if (!$u) exit('ok');
seed_cats();

if (isset($u['message'])) {
    $msg = $u['message'];
    $GLOBALS['CUR_CHAT'] = $msg['chat']['id'];
    if ($msg['chat']['type'] === 'private') { user_lock($msg['from']['id']); private_message($msg); }
    elseif (isset($msg['text']) && $msg['text'][0] === '/') group_message($msg);
} elseif (isset($u['callback_query'])) {
    if (!in_array($u['callback_query']['data'] ?? '', ['rd', 'rs', 'sp'], true)) user_lock($u['callback_query']['from']['id']);
    on_callback($u['callback_query']);
} elseif (isset($u['poll_answer'])) {
    on_poll_answer($u['poll_answer']);
} elseif (isset($u['poll']) && !empty($u['poll']['is_closed'])) {
    $info = load('poll', $u['poll']['id']);
    if ($info) { $GLOBALS['CUR_CHAT'] = $info['chat']; on_timeout($info['chat'], $u['poll']['id']); }
} elseif (isset($u['inline_query'])) {
    on_inline($u['inline_query']);
}
echo 'ok';
