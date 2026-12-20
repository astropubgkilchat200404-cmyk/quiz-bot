# Quiz bot (PHP)

Telegram uchun test (viktorina) boti: test yaratish, shaxsiy chat va guruhda o'tkazish, reyting.
Tayyor testlar: Laboratoriya (139 savol) va Funksional diagnostika (500 savol).

## Avtomatik yuklash
`main` ga har bir o'zgarish GitHub Actions orqali FTP bilan sysdc hostingga yuklanadi
(`.github/workflows/deploy.yml`). Repo Secrets: `FTP_SERVER`, `FTP_USERNAME`, `FTP_PASSWORD`.

`config.php` (token) va `data/` (natijalar) repoda yo'q va serverda ularga tegilmaydi.
Yangi o'rnatishda `config.example.php` dan `config.php` yarating.

## Sozlash
Testlar yangilangach: `https://SAYT/setup.php?key=WEBHOOK_SECRET` ni bir marta oching.
