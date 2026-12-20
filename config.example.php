<?php
// ================= SOZLAMALAR =================
// @BotFather bergan token. Bu faylni hech kimga ko'rsatmang.
define('BOT_TOKEN', 'BU_YERGA_TOKEN');

// Webhook maxfiy so'zi: o'zingiz o'ylab toping (lotin harflari va raqamlar, 10–60 belgi).
define('WEBHOOK_SECRET', 'BuYergaUzunMaxfiySoz123');

// Sizning Telegram ID raqamingiz (laboratoriya testlari shu odamga tegishli bo'ladi).
// Bilmasangiz, bo'sh qoldiring: botga /id yozsangiz, ID ingizni aytadi.
define('ADMIN_ID', 0);

// Guruhda test boshlanishi uchun nechta odam "Tayyorman" bosishi kerak.
define('GROUP_MIN_READY', 2);

// Flashcard bo'limi uchun Anthropic API kaliti (console.anthropic.com). Bo'sh bo'lsa bo'lim "tez orada" deb turadi.
define('ANTHROPIC_API_KEY', '');
// Har bir talabaga kuniga nechta konspekt rasmi.
define('FC_DAILY_LIMIT', 5);
