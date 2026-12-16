# NUQTA AI Freelancer — SYSDC xosting versiyasi

Bu paketda panel, foydalanuvchi tasdig‘i, SQLite, OpenAI javoblari, Telegram webhook va GitHub boshqaruvi PHP xostingda ishlaydi. Izolyatsiyalangan sinov va Android APK yig‘ilishi operatorga tegishli xususiy GitHub Actions reposida bajariladi. Avvalgi Ubuntu/FastAPI paketi alohida.

## SYSDC

1. ispmanager saytida **PHP LSAPI 8.2 yoki yangiroq**, HTTPS va **curl**, **pdo_sqlite**, **zip** kengaytmalarini tekshiring. PHP CLI ham shu kengaytmalarni yuklashi kerak.
2. `public` hujjat ildizida yoki mavjud HTTPS saytning bo‘sh `/nuqta/` katalogida ishlaydi. `private` katalogini **barcha saytlarning hujjat ildizidan tashqarida** saqlang. Standart joylashuvda `public` va `private` bir ota katalogda. Boshqa joyda `NUQTA_PRIVATE_DIR` muhit o‘zgaruvchisini yoki `public/index.php` dagi maxfiy katalog yo‘lini sozlang. Public katalogga SQLite, ZIP, konfiguratsiya yoki ish fayllarini joylamang.
3. `index.php?r=%2Fhealthz` manzilini tekshiring. `ok:true` kerakli PHP kengaytmalari va SQLite yozilishini bildiradi. `configured:false` bo‘lsa panel bloklangan.
4. Webroot tashqarisida `private/config.example.php` faylini `private/config.php` nomiga nusxalang. `origin` qiymati to‘liq HTTPS URL bo‘lsin. Masalan, `https://nuqta.example.uz` yoki `https://example.uz/nuqta`. `admin_password_hash` uchun `password_hash(..., PASSWORD_DEFAULT)` dan foydalaning. `admin.php password-hash` parolni standart kirishdan o‘qiydi. `php private/admin.php secret` runner va Telegram webhook uchun alohida tasodifiy qiymatlarni yaratadi. Kalitlarni GitHub kodi yoki brauzerga yuklanadigan JS ichiga yozmang.
5. ispmanager’da `php /MUTLAQ_YOL/private/worker.php` cron vazifasini platforma ruxsat bergan eng qisqa intervalga sozlang. Masalan, har daqiqa. Hostingning tegishli PHP CLI binarini tanlang. `private/backup.php` ni har kuni alohida ishga tushirish mumkin. Saqlanadigan oxirgi 3 snapshot SQLite va joriy ZIP’larni o‘z ichiga oladi.
6. `telegram_token`, vakolatli raqamli `telegram_users` va `telegram_webhook_secret` ni kiriting. `php private/admin.php telegram-webhook` ni bir marta bajarib webhook’ni ro‘yxatdan o‘tkazing. Bu botning avvalgi polling yoki webhook sozlamasini almashtiradi. NUQTA uchun alohida bot ishlating.
7. `openai_key` ni kiriting. Kunlik limit standart 2 USD. Codex modeli uchun akkauntda ruxsat bo‘lishi kerak. `gpt-5.4` va `gpt-5.4-mini` ham sozlanishi mumkin. Mahalliy sinovda tashqi kalitlar o‘rniga tarmoqsiz test ma’lumotlari ishlatiladi.
8. Gemini orqali ishlash uchun `gemini_key` va `ai_provider=gemini` ni sozlang. Bepul rejimda hisob-kitob yoqilmagan Google AI Studio loyihasidan foydalaning. Bepul tarif kvotasi tugaganda so‘rov xato bilan qaytadi. Google bepul rejimdagi matnlardan o‘z mahsulotlarini takomillashtirishda foydalanishi mumkin. [Gemini tariflari](https://ai.google.dev/gemini-api/docs/pricing)

## Freelancer.com e’lonlari

Freelancer.com OAuth access tokenini hostdagi yopiq `private/config.php` faylida `freelancer_oauth_token` qiymatiga kiriting. Sozlama bo‘sh bo‘lsa e’lonlar so‘ralmaydi. Mavjud cron `private/worker.php` ni ishga tushirganda, worker rasmiy API orqali sayt, WordPress, Telegram bot va Telegram Mini App bo‘yicha faol e’lonlarni har daqiqada tekshiradi. Birinchi tekshiruv oxirgi bir soatni qamrab oladi. Har bir qidiruv so‘zi uchun eng yangi 25 ta natija olinadi. API `429` va `Retry-After` qaytarsa, worker qayta tekshirishni shu muddatga kechiktiradi. Topilgan e’lonlar `/jobs` ro‘yxatiga tushadi va Telegram bildirishi e’lon havolasini hamda API bergan budjetni ko‘rsatadi. Bildirishnomani olish uchun botda `/start` ishlatilgan bo‘lishi kerak. [Freelancer.com API](https://developers.freelancer.com/)

Cron jurnalida `job_feed_failed` hodisasini yoki `freelancer.last_success` sozlamasini tekshirish mumkin. Bir xil xato (masalan, muddati o‘tgan token) jurnalga soatiga bir martadan ko‘p yozilmaydi; oxirgi xato `freelancer.last_error` sozlamasida turadi.

Telegram’da `/start` faqat bildirishnomalarga obuna qiladi. Favqulodda `/stop` dan keyin tizimni faqat `/resume` qayta yoqadi. Har cron ishga tushishida har bir foydalanuvchiga 20 tagacha xabar yuboriladi. Bir foydalanuvchiga yuborishdagi xato boshqalarini to‘xtatmaydi.

### Ochiq obuna (bitta botdan hamma foydalanadi)

`telegram_users` ro‘yxatida bo‘lmagan har qanday odam botda `/start` bossa, Freelancer.com’dagi yangi mos ishlar (sarlavha, budjet, havola) unga ham yuboriladi. `/stop` obunani bekor qiladi. Bunday obunachilar boshqaruv buyruqlari, tasdiqlar, moliya, ZIP va ichki xabarlarni ko‘rmaydi va ishlata olmaydi. Botni bloklagan obunachi avtomatik o‘chiriladi. Har cron ishga tushishida ko‘pi bilan 300 ta xabar yoki 35 soniya ishlatiladi, qolgani keyingi daqiqada yuboriladi. Obunachilar soni `/admin` panelida ko‘rinadi. Baza avtomatik ravishda 2-versiyaga yangilanadi: faqat yangi `subscribers` va `public_notices` jadvallari qo‘shiladi, mavjud ma’lumotlar o‘zgarmaydi.

Panel va `connections.php` ga bitta IP’dan 15 daqiqada 10 marta noto‘g‘ri parol kiritilsa, kirish 15 daqiqaga bloklanadi.

Freelancer.com’dan yangi import qilingan va USD budjet minimumi $20 dan yuqori bo‘lgan e’lonlar avtomatik tahlil navbatiga qo‘yiladi. Boshqa valyutalarni bot kursga aylantirmaydi. AI tahlili kunlik xarajat limitiga bo‘ysunadi. Taklif yuborish, Freelancer shartnomasini qabul qilish va buildni boshlash uchun operator tasdig‘i saqlanadi; bot budjetning o‘zidan ish yutib olinganini bilolmaydi.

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
