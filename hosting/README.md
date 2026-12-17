# NUQTA AI Freelancer — SYSDC xosting versiyasi

Bu paketda panel, foydalanuvchi tasdig‘i, SQLite, OpenAI javoblari, Telegram webhook va GitHub boshqaruvi PHP xostingda ishlaydi. Izolyatsiyalangan sinov va Android APK yig‘ilishi operatorga tegishli xususiy GitHub Actions reposida bajariladi. Avvalgi Ubuntu/FastAPI paketi alohida.

## SYSDC

1. ispmanager saytida **PHP LSAPI 8.2 yoki yangiroq**, HTTPS va **curl**, **pdo_sqlite**, **zip**, **openssl** kengaytmalarini tekshiring. PHP CLI ham shu kengaytmalarni yuklashi kerak.
2. `public` hujjat ildizida yoki mavjud HTTPS saytning bo‘sh `/nuqta/` katalogida ishlaydi. `private` katalogini **barcha saytlarning hujjat ildizidan tashqarida** saqlang. Standart joylashuvda `public` va `private` bir ota katalogda. Boshqa joyda `NUQTA_PRIVATE_DIR` muhit o‘zgaruvchisini yoki `public/index.php` dagi maxfiy katalog yo‘lini sozlang. Public katalogga SQLite, ZIP, konfiguratsiya yoki ish fayllarini joylamang.
3. `index.php?r=%2Fhealthz` manzilini tekshiring. `ok:true` kerakli PHP kengaytmalari va SQLite yozilishini bildiradi. `configured:false` bo‘lsa panel bloklangan.
4. Webroot tashqarisida `private/config.example.php` faylini `private/config.php` nomiga nusxalang. `origin` qiymati to‘liq HTTPS URL bo‘lsin. Masalan, `https://nuqta.example.uz` yoki `https://example.uz/nuqta`. `admin_password_hash` uchun `password_hash(..., PASSWORD_DEFAULT)` dan foydalaning. `admin.php password-hash` parolni standart kirishdan o‘qiydi. `php private/admin.php secret` runner va Telegram webhook uchun alohida tasodifiy qiymatlarni yaratadi. Kalitlarni GitHub kodi yoki brauzerga yuklanadigan JS ichiga yozmang.
5. ispmanager’da `php /MUTLAQ_YOL/private/worker.php` cron vazifasini platforma ruxsat bergan eng qisqa intervalga sozlang. Masalan, har daqiqa. Hostingning tegishli PHP CLI binarini tanlang. `private/backup.php` ni har kuni alohida ishga tushirish mumkin. Saqlanadigan oxirgi 3 snapshot SQLite va joriy ZIP’larni o‘z ichiga oladi.
6. `telegram_token`, bot egasining raqamli Telegram ID’si (`telegram_users`) va `telegram_webhook_secret` ni kiriting. `php private/admin.php telegram-webhook` ni bir marta bajarib webhook’ni ro‘yxatga o‘tkazing. Boshqa odamlar shu botga shaxsiy chatda `/start` yuborib ro‘yxatdan o‘tadi; ularga alohida bot tokeni kerak emas.
7. `openai_key` ni kiriting. Kunlik limit standart 2 USD. Codex modeli uchun akkauntda ruxsat bo‘lishi kerak. `gpt-5.4` va `gpt-5.4-mini` ham sozlanishi mumkin. Mahalliy sinovda tashqi kalitlar o‘rniga tarmoqsiz test ma’lumotlari ishlatiladi.
8. Gemini orqali ishlash uchun `gemini_key` va `ai_provider=gemini` ni sozlang. Bepul rejimda hisob-kitob yoqilmagan Google AI Studio loyihasidan foydalaning. Bepul tarif kvotasi tugaganda so‘rov xato bilan qaytadi. Google bepul rejimdagi matnlardan o‘z mahsulotlarini takomillashtirishda foydalanishi mumkin. [Gemini tariflari](https://ai.google.dev/gemini-api/docs/pricing)
9. Claude orqali ishlash uchun [platform.claude.com](https://platform.claude.com) da API kalitini yarating va uni `connections.php` sahifasidagi **Claude API kaliti** maydoniga kiriting. Kalit tekshirilgach `ai_provider=claude` avtomatik yoqiladi. Qo‘lda sozlash uchun `claude_key` va `ai_provider=claude` ni yozing. Standart model `claude-opus-5-5` ($4 / $20 har 1M token); arzonroq variant uchun `claude_model` ga `claude-sonnet-5-5` yoki `claude-haiku-5-5` yozing. Xarajat umumiy `daily_limit` ga bo‘ysunadi. Claude mijozga javob va taklif matnlarini tayyorlaydi, lekin ular faqat siz `/request` va `/approve` orqali tasdiqlaganingizdan keyin yuboriladi.

## Freelancer.com e’lonlari

Botda `/connect` yuborgan odam o‘zining Freelancer.com Access Token’ini xavfsiz ulash sahifasiga kiritadi. Token API orqali tekshiriladi va SQLite’da shifrlangan holda saqlanadi; foydalanuvchiga faqat o‘zining loyihalari va xabarlari ko‘rinadi. Eski `freelancer_oauth_token` sozlamasi birinchi admin hisobiga bog‘lanadi. Worker har bir ulangan akkauntning sayt, WordPress, Telegram bot va Telegram Mini App bo‘yicha ishlarini alohida tekshiradi. Birinchi tekshiruv oxirgi bir soatni qamrab oladi. Har bir qidiruv so‘zi uchun eng yangi 25 ta natija olinadi. API `429` va `Retry-After` qaytarsa, worker tegishli akkaunt uchun tekshiruvni kechiktiradi. [Freelancer.com API](https://developers.freelancer.com/)

Cron jurnalida `job_feed_failed` hodisasini yoki `freelancer.<telegram_id>.last_success` sozlamasini tekshirish mumkin.

Freelancer.com’dan yangi import qilingan va USD budjet minimumi $20 dan yuqori bo‘lgan e’lonlar avtomatik tahlil navbatiga qo‘yiladi. Boshqa valyutalarni bot kursga aylantirmaydi. Bot foydalanuvchilarining AI ishlatishi umumiy `daily_limit` ga bo‘ysunadi. Taklif yuborish yoki shartnomani qabul qilish avtomatik bajarilmaydi.

## Contra ish e’lonlari

Telegram’da `/connect` yuboring va shaxsiy havoladagi Contra OAuth oynasini tasdiqlang. Har bir foydalanuvchi o‘z Contra akkauntini ulaydi. NUQTA `list_job_feed` orqali shu akkauntga ko‘rinadigan ishlarni har daqiqada o‘qiydi. E’lonlar foydalanuvchining shaxsiy ro‘yxatiga saqlanadi va unga yuboriladi. OAuth tokenlari xususiy SQLite bazasida shifrlab saqlanadi. USD budjet minimumi $20 dan yuqori bo‘lgan yangilari avtomatik tahlil qilinadi; ariza tayyorlash yoki yuborish bu pollerda yo‘q.

Yangi paket SQLite `user_version=1` bazasini birinchi ochishda avtomatik ravishda foydalanuvchi bo‘yicha ajratilgan `user_version=2` ga ko‘chiradi. Yangilashdan oldin `private/backup.php` bilan zaxira nusxa oling. `telegram_webhook_secret` ulangan akkaunt tokenlarini shifrlash kaliti hosil qilishda qatnashadi; uni o‘zgartirsangiz platforma akkauntlarini qayta ulash kerak bo‘ladi. `/admin`, `/stop`, `/resume`, moliya, GitHub publish va deploy buyruqlari faqat bot egasiga ochiq. Har bir Telegram foydalanuvchisi faqat o‘z loyihalarini ko‘radi.

Multi-foydalanuvchili versiyani joylashtirganda `hosting/public` ichidagi yangilangan fayllarni webroot’ga yuklang. `hosting/public/connect.php` ham shu webroot’da `connect.php` nomi bilan bo‘lishi kerak. `hosting/ops/connections.php` faylini esa webroot’da `connections.php` nomida joylashtiring: Contra OAuth qaytish manzili shu faylga keladi. Avval `private/backup.php` bilan SQLite zaxirasini oling; ilk so‘rovda 1-versiya baza avtomatik yangilanadi. Keyin botga `/start`, akkaunt ulash uchun `/connect` yuboriladi.

## GitHub Actions runner

1. Operator hisobida **xususiy, alohida** runner repozitoriysini yarating. `runner/` ichidagi fayllarni repo ildiziga yuklang. `main` branchiga faqat ishonchli operatorlar yozish huquqiga ega bo‘lsin.
2. Actions Settings’da `NUQTA_RUNNER_URL` repository variable sifatida xostingdagi aniq HTTPS `index.php` manzilini kiriting. `NUQTA_RUNNER_KEY` repository secret qiymati xostingdagi `runner_key` bilan bir xil bo‘lsin. Android kerak bo‘lsa SDK shartlarini ko‘rib chiqqach `NUQTA_ANDROID_ENABLED=yes` repository variable va xostingda `android_enabled=true` ni yoqing. [Android SDK shartlari](https://developer.android.com/studio#command-line-tools-only)
3. Xosting konfiguratsiyasiga `runner_repo=OWNER/REPO`, ishonchli `runner_ref=main` va shu repoga **Actions: Write** huquqli `runner_dispatch_token` kiriting. Runner faqat sinov va APK uchun yuborilgan fayllarni oladi. Unga OpenAI/Telegram yoki GitHub publish tokenlari berilmaydi. [GitHub dispatch huquqlari](https://docs.github.com/en/rest/actions/workflows#create-a-workflow-dispatch-event)
4. Mijoz loyihalarini GitHub’ga chiqarish uchun alohida `github_token` va `github_owner` ni sozlang. Repo faqat operator tasdiqlagach yaratiladi. Agar production deploy kerak bo‘lsa, operator nazoratidagi `workflow_dispatch` uchun `deploy_repo`, `deploy_workflow`, `deploy_ref` ni to‘ldiring.
5. Sinov ishini yarating va tahlilni navbatga qo‘ying. Taklifni tasdiqlab **Build** bosing. GitHub Actions konteynerida tarmoq o‘chiq, manba faqat o‘qish uchun, CPU/RAM/vaqt chegaralari bor. Hosting qaytgan ZIP’dagi manba fayllarni boshlang‘ich manifest bilan byte darajasida tekshiradi. APK javobi 38 MiB so‘rov limitiga sig‘ishi va provayder tomonidan qabul qilinishi kerak. O‘tgan test, tayyor ZIP va runner ID panelda ko‘rinadi. GitHub qabul qilib bo‘lgan tashqi ishni favqulodda to‘xtatilganda GitHub panelidan ham bekor qiling.
6. Mijozga topshirish, shartnoma, pul o‘tkazmasi va Dowork taklifi operator tomonidan tasdiqlanadi va qo‘lda bajariladi. Dowork tavsiflarini panelga yoki Telegram botga kiriting.

## Holatni tekshirish

- Mahalliy sinov uchun `php tests/smoke.php` buyrug‘ini faqat paketning bo‘sh test nusxasida ishlating. U test SQLite/ZIP fayllarini yaratadi.
- `python -m pytest -q hosting/tests/test_runner.py` runner manifesti va shaklini tekshiradi.
- PHP versiyasining panelda ko‘rinishi PHP CLI kengaytmalari, tashqi HTTPS ulanishlari, hostingning cron limiti va GitHub Actions kvotasi ishlashini o‘zi tasdiqlamaydi. Bular jonli ishga tushirishda alohida tekshiriladi.
- Shared xosting foydalanuvchiga serverning to‘liq CPU/RAM statistikasini bermaydi. Paneldagi tegishli kataklar ispmanager’ga yo‘naltiradi. Workerni cron boshqaradi, Podman yoki systemd xostingda ishlatilmaydi.

