<?php
// Brauzerda oching: setup.php?key=WEBHOOK_SECRET. Kalitsiz ochilmaydi.
require __DIR__ . '/config.php';
header('Content-Type: text/plain; charset=utf-8');

// Faqat maxfiy kalit bilan ochiladi: setup.php?key=WEBHOOK_SECRET
if (!hash_equals(WEBHOOK_SECRET, (string)($_GET['key'] ?? ''))) {
    http_response_code(403);
    exit("Ruxsat yo'q. Manzil oxiriga ?key=WEBHOOK_SECRET qo'shing (config.php dagi maxfiy so'z).\n");
}

function api($m, $p) {
    $ch = curl_init('https://api.telegram.org/bot' . BOT_TOKEN . '/' . $m);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode($p, JSON_UNESCAPED_UNICODE)]);
    $r = curl_exec($ch); curl_close($ch);
    return json_decode((string)$r, true) ?: ['ok' => false, 'description' => 'Telegramga ulanib bo\'lmadi'];
}

$data = __DIR__ . '/data';
foreach (['', '/quiz', '/user', '/game', '/poll'] as $d) if (!is_dir($data . $d)) mkdir($data . $d, 0755, true);
if (!is_writable($data . '/quiz')) exit("XATO: data papkasiga yozib bo'lmayapti. Ruxsatni 755 qiling.\n");

// 1) Webhook
$url = 'https://' . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/bot.php';
$r = api('setWebhook', ['url' => $url, 'secret_token' => WEBHOOK_SECRET, 'drop_pending_updates' => true,
    'allowed_updates' => ['message', 'callback_query', 'poll', 'poll_answer', 'inline_query']]);
echo "1) Webhook ($url): " . ($r['ok'] ? 'OK' : 'XATO — ' . $r['description']) . "\n";
if (!$r['ok']) exit("Token to'g'riligini va sayt https bilan ochilishini tekshiring.\n");

// 2) Buyruqlar menyusi
api('setMyCommands', ['commands' => [
    ['command' => 'sertifikat', 'description' => 'Sertifikat testi (BMBA formatida)'],
    ['command' => 'natijalarim', 'description' => 'Natijalarim'],
    ['command' => 'newquiz', 'description' => 'Yangi test yaratish'],
    ['command' => 'mytests', 'description' => 'Mening testlarim'],
    ['command' => 'test', 'description' => 'Tayyor testlar'],
    ['command' => 'lab', 'description' => 'Laboratoriya testlari'],
    ['command' => 'funk', 'description' => 'Funksional diagnostika testlari'],
    ['command' => 'stop', 'description' => "Testni to'xtatish"],
    ['command' => 'help', 'description' => 'Yordam']], 'scope' => ['type' => 'all_private_chats']]);
api('setMyCommands', ['commands' => [
    ['command' => 'test', 'description' => 'Test boshlash (bo\'lim tanlash)'],
    ['command' => 'stop', 'description' => "Testni to'xtatish"]], 'scope' => ['type' => 'all_group_chats']]);
echo "2) Buyruqlar menyusi: OK\n";

// 3) Tayyor testlar: laboratoriya (139 savol) va funksional diagnostika (500 savol), 20 tadan
$sets = [
    'lab' => ['lab_questions.json', 'Laboratoriya', "Biologiya yo'nalishi, 203-guruh"],
    'funk' => ['funk_questions.json', 'Funksional diagnostika', 'Funksional diagnostika hamshirasi — yakuniy nazorat testi'],
];
$ids = [];
foreach ($sets as $cat => $info) {
    $all = json_decode(file_get_contents(__DIR__ . '/' . $info[0]), true);
    if (!$all) { echo "XATO: {$info[0]} topilmadi\n"; continue; }
    $c = 0;
    foreach (array_chunk($all, 20) as $i => $part) {
        $id = $cat . ($i + 1);
        $old = @json_decode(@file_get_contents("$data/quiz/$id.json"), true) ?: [];
        $q = ['id' => $id, 'owner' => ADMIN_ID, 'title' => $info[1] . ' ' . ($i + 1) . '-qism (' . $part[0]['n'] . '–' . end($part)['n'] . ')',
            'desc' => $info[2], 'time' => $old['time'] ?? 30, 'shuffle' => $old['shuffle'] ?? 'none',
            'questions' => array_map(function ($x) { return ['q' => $x['n'] . '. ' . $x['q'], 'o' => $x['o'], 'a' => $x['a'], 'e' => '', 'm' => null]; }, $part),
            'created' => $old['created'] ?? time(), 'plays' => $old['plays'] ?? 0, 'people' => $old['people'] ?? []];
        file_put_contents("$data/quiz/$id.json", json_encode($q, JSON_UNESCAPED_UNICODE));
        $ids[] = $id; $c++;
    }
    echo "3) {$info[1]}: $c ta test (" . count($all) . " savol) yuklandi\n";
}
if (ADMIN_ID) {
    $uf = "$data/user/" . ADMIN_ID . '.json';
    $u = @json_decode(@file_get_contents($uf), true) ?: ['step' => null, 'quizzes' => []];
    $u['quizzes'] = array_values(array_unique(array_merge($ids, $u['quizzes'] ?? [])));
    file_put_contents($uf, json_encode($u));
}
echo "\n";
echo "Tayyor!\n";
