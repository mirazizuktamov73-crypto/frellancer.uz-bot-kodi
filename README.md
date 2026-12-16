# NUQTA AI Freelancer v1.0

NUQTA frilans buyurtmalarini qabul qiladi, mijoz talabini tahlil qiladi, narx va muddatni hisoblaydi, uch tilda taklif va javob loyihalarini tayyorlaydi. Tasdiqlangan ishlar navbat orqali generatsiya, avtomatik sinov, tuzatish va ZIP tayyorlash bosqichlaridan o‘tadi. Panel va Telegram bot bitta SQLite bazasidan foydalanadi.

## 1. SYSDC VPS’ni tayyorlash

1. SYSDC boshqaruv panelida imkon bo‘lsa **Ubuntu 24.04 LTS** tasvirini tanlang. SSH orqali kiring va resurslarni tekshiring.

   ```bash
   cat /etc/os-release
   uname -m
   nproc
   free -h
   df -h / /var/lib
   systemd --version
   ```

2. 20 GB diskda asosiy o‘rnatish uchun kamida 3,5 GB bo‘sh joy va 700 MB RAM kerak. O‘rnatuvchi paketlarni yuklashdan oldin mavjud resurslarni tekshiradi. Android uchun x86_64 hamda taxminan 2 GiB RAM va 6,5 GB bo‘sh joy kerak. Android qismini keyin yoqish mumkin.
3. Domen yoki subdomenning A yozuvini VPS IP manziliga qarating. AAAA yozuvi bo‘lsa, u ham shu VPS’ga qarashi kerak. SYSDC tarmoq sozlamalarida SSH hamda 80 va 443-portlarga kirish ochiq bo‘lishi kerak. FastAPI VPS ichida 127.0.0.1:8780 orqali ishlaydi.

## 2. O‘rnatish

1. Manba ZIP faylini VPS’ga yuklang. Masalan, faylni yuklab olgan kompyuterda:

   ```bash
   scp NUQTA-AI-Freelancer-v1.0.zip ubuntu@VPS_IP:~/
   ```

2. VPS’da ZIP’ni oching va o‘rnatuvchini ishga tushiring. SSH foydalanuvchisi nomini hostingdagi hisobingizga moslang.

   ```bash
   mkdir -p ~/nuqta-source
   python3 -m zipfile -e ~/NUQTA-AI-Freelancer-v1.0.zip ~/nuqta-source
   cd ~/nuqta-source
   sudo bash ops/install.sh
   ```

   Skript Python venv, Nginx, Certbot, rootless Podman va systemd birliklarini o‘rnatadi. Shu VPS’da izolyatsiyalangan Python va web testlarini ham bajaradi. Agar Podman sinovi bajarilmasa, skript xizmatlarni ishga tushirmasdan xato bilan chiqadi.

3. Panel parolini yarating va konfiguratsiyani to‘ldiring.

   ```bash
   openssl rand -hex 32
   sudoedit /etc/nuqta/nuqta.env
   ```

   | Sozlama | Qiymat |
   |---|---|
   | `ADMIN_USER`, `ADMIN_PASSWORD` | Panel uchun login va yaratilgan parol |
   | `PUBLIC_ORIGIN` | Masalan, `https://nuqta.example.uz` |
   | `NUQTA_DATA` | Standart VPS katalogi `/var/lib/nuqta/data` |
   | `OPENAI_API_KEY` | Ushbu xizmat uchun alohida OpenAI loyiha kaliti |
   | `DAILY_AI_LIMIT_MICRO_USD` | Kunlik limit. 1 USD = 1 000 000 mikro-USD |
   | `TELEGRAM_BOT_TOKEN` | BotFather bergan token |
   | `TELEGRAM_USER_IDS` | Operatorlarning raqamli Telegram ID’lari, vergul bilan ajratiladi |
   | `GITHUB_OWNER`, `GITHUB_TOKEN` | Shaxsiy GitHub hisob nomi va shu hisob tokeni |

   GitHub’da repo yaratish, manba va CI workflow yozish uchun shaxsiy hisob tokeniga mos repo va workflow ruxsatlarini bering. Alohida GitHub hisobida NUQTA repolarini yuritish token ta’sir doirasini kichraytiradi. Kalitlarni faqat VPS’dagi `0600` konfiguratsiya fayliga kiriting. `.env.example` repoda bo‘sh qiymatlar bilan yuritiladi. Nginx va FastAPI jurnallariga kalit yozmang.

4. HTTPS va xizmatlarni yoqing.

   ```bash
   sudo /opt/nuqta/ops/deploy.sh nuqta.example.uz admin@example.uz
   sudo systemctl status nuqta-web nuqta-worker
   curl -fsS https://nuqta.example.uz/healthz
   ```

5. HTTPS manzilini ochib, panel logini va parolini kiriting. Telegram botga shaxsiy chatda `/start` yuboring. Bu buyruq bot boshqaruvi va bildirishnomalarni yoqadi hamda to‘xtatilgan navbatni davom ettiradi. Navbatni `/resume` bilan ham davom ettirish mumkin. Buyruqlar ro‘yxatini holatni o‘zgartirmasdan ko‘rish uchun `/help` ishlating.

## 3. Birinchi buyurtma

1. Paneldagi **Yangi loyiha** formasini to‘ldiring. Telegram orqali masalan `/new web | Nonvoyxona sayti | Mobilga mos bir sahifa, manzil va ish vaqti`.
2. `/analyze 1` ni yuboring. Natijani `/status 1` bilan ko‘ring. `/response 1 ru` taklif va javobni ruscha ko‘rsatadi. `uz` va `en` ham mumkin. Narx so‘mda, ishlash vaqti soatda diapazon bilan beriladi.
3. `/request 1 proposal uz` orqali taklif tasdig‘ini yarating. `/approve` bilan mazmun va tasdiq ID’sini ko‘ring. So‘ng `/approve TASDIQ_ID` ni yuboring. Taklifni mijozga qo‘lda yuborgach, `/complete TASDIQ_ID` bilan qayd eting.
4. `/build 1` orqali Codex’ni navbatga qo‘ying. Kod generatsiya qilinadi va rootless Podman ichida tekshiriladi. Test xatosi yuz bersa, Codex’ga diagnostika beriladi va jami uch urinishgacha bajariladi. ZIP tarkibida manba, README va test natijasi bor. `/start` orqali obuna bo‘lgan operatorga ZIP yuboriladi, `/files 1` bilan qayta olish mumkin.
5. GitHub uchun `/request 1 github main`, keyin `/approve TASDIQ_ID`. Tasdiq ZIP SHA-256 qiymati va branch nomiga bog‘lanadi. NUQTA xususiy repo yaratadi va yangi commit’ni yozadi. Yangi branch ko‘rsatilsa, GitHub’dagi standart branch asosida yaratiladi. ZIP’dagi test logi va APK GitHub’ga yuborilmaydi.
6. Mijozga yakuniy yetkazish uchun `/request 1 delivery mijoz@example.uz, mijoz portali`, keyin `/approve TASDIQ_ID`. Faylni mijozga yuborgach `/complete TASDIQ_ID` bilan loyiha **Yetkazilgan** holatiga o‘tadi. `contract` va `payment` tasdiqlaridan keyin bajarilgan tashqi amal ham shu tartibda qayd qilinadi.
7. `/income 200000 Sayt uchun to‘lov` yoki `/expenses 50000 Domen` bilan hisob yozuvi qo‘shing. `/income` va `/expenses` umumiy summani ko‘rsatadi. Hisob yozuvi bank o‘tkazmasini boshlamaydi.

Qo‘shimcha buyruqlar `/jobs [sahifa]`, `/projects [sahifa]`, `/server`, `/deploy LOYIHA_ID`, `/reject TASDIQ_ID` va `/stop`. Panel tili yuqoridagi til menyusidan tanlanadi. AI tahlilining talablar va taxminlar qismi o‘zbekcha, taklif va javoblar o‘zbekcha, ruscha va inglizcha.

## 4. Dowork.uz va ruxsatli ish manbasi

[Dowork.uz](https://dowork.uz/) uchun foydalanish mumkin bo‘lgan ochiq rasmiy API hujjati aniqlanmadi. Ish tavsifini panel yoki Telegram orqali qo‘lda kiriting. Taklif yuborish, shartnoma, to‘lov va mijozga yakuniy topshirish operator bajaradigan amallar. NUQTA ularning tasdig‘i va bajarilganini auditga yozadi.

Platformadan yozma ruxsat va integratsiya hujjati olinsa, operatorning ruxsatli adapteri quyidagi JSON shaklida HTTPS endpoint berishi mumkin:

```json
{"jobs": [
  {"id": "job-103", "title": "Python API", "description": "Mijoz briefi", "kind": "api"}
]}
```

`AUTHORIZED_JOB_FEED_URL` ga shu endpointni, zarur bo‘lsa `AUTHORIZED_JOB_FEED_TOKEN` ga Bearer tokenni kiriting. `JOB_KEYWORDS` vergul bilan ajratiladi va sarlavha/tavsif bo‘yicha filtrlaydi. Worker taxminan har besh daqiqada so‘raydi, manba hosti va ish ID’si bo‘yicha takrorlarni chiqarib tashlaydi. `kind` qiymatlari `web`, `telegram`, `python`, `javascript`, `api`, `database` va `android`. Feed faqat o‘qish uchun. Dowork sahifalaridan scraping, yashirin API, CAPTCHA yechish yoki sessiya ko‘chirish yo‘li mavjud emas.

## 5. OpenAI, Codex va izolyatsiya

- Tahlil OpenAI Responses API’ga yuboriladi. Standart kod generatsiyasi `gpt-5.3-codex` modelidan foydalanadi. OpenAI ushbu modelni deprecated deb belgilagan. Akkauntingizda model mavjud bo‘lmasa, `OPENAI_CODEX_MODEL=gpt-5.4` yoki `gpt-5.4-mini` ni tanlang va worker’ni qayta ishga tushiring. Tarifi `app/ai.py` da mavjud modelga o‘tish kerak. [Codex modeli](https://developers.openai.com/api/docs/models/gpt-5.3-codex) · [GPT-5.4](https://developers.openai.com/api/docs/models/gpt-5.4)
- AI so‘rovidan oldin uning konservativ qiymati Toshkent kuni bo‘yicha SQLite’da rezerv qilinadi. Muvaffaqiyatli javobda token sarfi bilan hisob-kitob yangilanadi. Noaniq API xatosida rezerv saqlanadi. Limit NUQTA yuboradigan so‘rovlarga tatbiq qilinadi. Hisobdagi boshqa integratsiyalar va OpenAI fakturasi mustaqil. [OpenAI tariflari](https://developers.openai.com/api/docs/pricing)
- Veb va JavaScript loyihalari Node.js 22 va ichki test runner’ini ishlatadi. Python, Telegram, HTTP API va SQLite loyihalari Python 3.12 standart kutubxonasiga mo‘ljallangan. Tashqi paket talab qiladigan loyihalar uchun operator boshqaradigan tekshirilgan runner tasviri va test buyrug‘i kerak.
- Generatsiya qilingan kodga tarmoq, xizmat API kalitlari va host fayl kataloglari berilmaydi. Podman ichida faqat o‘qiladigan manba mount’i, vaqtinchalik fayl tizimi, CPU/RAM va jarayon cheklovlari ishlatiladi. Fayl yo‘llari va keng tarqalgan maxfiy token shakllari ZIP’dan oldin tekshiriladi. Mijoz briefidan API kalitlari va ortiqcha shaxsiy ma’lumotlarni olib tashlang.
- Testlarning o‘tishi avtomatik testlar bergan natijani tasdiqlaydi. Mijoz talablari, litsenziya va foydalanuvchi tajribasini yakuniy yuborishdan oldin operator ko‘rib chiqadi.
- Xato holatida paneldagi **Vazifalar va xatolar** bo‘limida vazifa holati va qisqa diagnostika bor.

## 6. Android APK

Android SDK shartlarini o‘qib, qabul qilsangiz quyidagi buyruqni bajaring. [Android SDK litsenziyasi va paketlar](https://developer.android.com/studio#command-line-tools-only)

```bash
sudo /opt/nuqta/ops/build-android-runner.sh --accept-android-sdk-licenses
sudoedit /etc/nuqta/nuqta.env
sudo systemctl restart nuqta-worker nuqta-web
```

`ANDROID_RUNNER_IMAGE=localhost/nuqta-android:1` ni yozing. Runner Java, Gradle 8.9, AGP 8.7.3, Android SDK 35 va JUnit bilan offline build bajaradi. Lokal unit-testlar o‘tganda debug APK ZIP’ga qo‘shiladi. Emulyator, Play Store release imzosi va Play Store’ga yuklash bu oqimdan tashqarida. Uchinchi tomon Android kutubxonasi keshda bo‘lmasa build xato bilan tugaydi.

## 7. GitHub CI va production deploy

Android’dan tashqari generatsiya qilingan repolarga GitHub Actions CI qo‘shiladi. U manbani izolyatsiyalangan konteynerda sinaydi. Katta yoki maxsus loyihalar uchun workflow’ni operator kengaytiradi.

Production uchun tasdiqlangan immutable commit SHA operatorning alohida boshqaruv repoidagi `workflow_dispatch` ga yuboriladi. `ops/pages-deploy.yml` statik web loyihasini haqiqiy GitHub Pages saytiga joylashtirish uchun tayyor namuna:

1. Boshqaruv reposida Pages manbasini **GitHub Actions** qilib tanlang. `ops/pages-deploy.yml` ni `.github/workflows/nuqta-pages.yml` sifatida o‘sha repoga joylang.
2. Boshqaruv reposida `NUQTA_SOURCE_OWNER` o‘zgaruvchisini NUQTA ishlatadigan GitHub egasi nomiga tenglang. Manba reposini o‘qishga ruxsatli tokenni `NUQTA_READ_TOKEN` GitHub Actions secret sifatida kiriting. `github-pages` muhitiga operator tasdig‘i qo‘shilishi mumkin.
3. VPS env faylida `DEPLOY_WORKFLOW_REPO=OWNER/CONTROL_REPO`, `DEPLOY_WORKFLOW_FILE=nuqta-pages.yml` va `DEPLOY_WORKFLOW_REF=main` ni sozlang. Bu branch’ni himoyalang. NUQTA’dagi token shu repoda Actions workflow chaqira olishi kerak. Worker’ni qayta ishga tushiring.
4. Manba GitHub’ga chiqib, commit SHA ko‘ringach `/deploy LOYIHA_ID` va `/approve TASDIQ_ID` ni bajaring. NUQTA GitHub workflow chaqiruvini qayd qiladi. Production deploy natijasi va sayt manzili GitHub Actions ishida ko‘rinadi. API, bot va Android deploy uchun o‘zingizning ishonchli workflow’ingiz shu uchta inputni qabul qilishi kerak. [GitHub Actions workflow API](https://docs.github.com/en/rest/actions/workflows)

Favqulodda to‘xtatish navbatni bloklaydi va faol mahalliy build yoki API so‘rovini bekor qilishga urinadi. GitHub allaqachon qabul qilgan workflow yoki commit holatini GitHub’da alohida tekshiring. Xato yoki xizmat qayta ishga tushganidan keyin yarim bajarilgan tashqi amal avtomatik takrorlanmaydi.

## 8. Xizmat va zaxira

```bash
sudo journalctl -u nuqta-web -u nuqta-worker -n 100 --no-pager
sudo systemctl list-timers nuqta-backup.timer
sudo systemctl start nuqta-backup.service
sudo ls -lh /var/lib/nuqta/backups
sudo certbot renew --dry-run
```

SQLite WAL bazasi va joriy ZIP fayllari har kuni Toshkent vaqti bilan 03:20 da zaxiralanadi. Oxirgi uch kunlik muvaffaqiyatli zaxira saqlanadi. Zaxirani boshqa saqlash joyiga ham nusxalang. Tiklash uchun xizmatlarni to‘xtating, joriy ma’lumot katalogini saqlab qo‘ying, tanlangan snapshot’dagi `nuqta.sqlite3` va `artifacts/` ni yangi ma’lumot katalogiga qo‘ying, egasini `nuqta:nuqta` qilib xizmatlarni qayta yoqing. Xizmatlar to‘xtagan paytda yangi katalogda avvalgi SQLite WAL yoki SHM fayllari qolmasligi kerak. Eski loyiha ZIP’lari ishchi katalogda qoladi, disk sarfini panel orqali kuzating.

Nginx loglariga Ubuntu paketining logrotate konfiguratsiyasi amal qiladi. O‘rnatuvchi journald uchun disk va saqlash muddati chegarasini qo‘shadi. API kalitlari zaxiraga kirmaydi. Audit, narx hisobi, buyurtmalar va tasdiqlar SQLite faylida saqlanadi.

## 9. Mahalliy testlar

Python 3.12 bilan virtual muhit yarating va test paketlarini o‘rnating:

```bash
python -m venv .venv
source .venv/bin/activate
pip install -r requirements-dev.txt
python -m pytest -q
node --check app/static/app.js
```

Windows’da aktivatsiya qilish shart emas. PowerShell’da `.\.venv\Scripts\python.exe -m pytest -q` ni bajaring.

Mahalliy panel uchun `ADMIN_PASSWORD` ni muhitda belgilang va `python -m uvicorn app.main:app --host 127.0.0.1 --port 8780` buyrug‘ini ishga tushiring. Navbat uchun ikkinchi terminalda bir xil `NUQTA_DATA` bilan `python -m app.worker` ni ishga tushiring. Linux image sinovi uchun rootless Podman, qurilgan runner tasviri va `bash ops/smoke-runner.sh` kerak. Tashqi integratsiya kontraktlari testlarda HTTP test transporti orqali tekshiriladi. Jonli OpenAI, Telegram, GitHub va Android sinovlari tegishli kalitlar va Ubuntu/Podman muhiti bilan alohida bajariladi.
