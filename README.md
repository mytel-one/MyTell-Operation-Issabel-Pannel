<div align="center">

<img src="control_panel/images/mytel.svg" alt="MyTel.one" width="280">

# MyTel Operation Panel for Issabel

**Open-source operator workspace for Issabel 5: live calls, queues, registrations and permission-aware call controls**

<p>فضای کار اپراتور متن‌باز برای ایزابل ۵، با رابط فارسی و انگلیسی</p>

[![Release](https://img.shields.io/github/v/release/mytel-one/MyTell-Operation-Issabel-Pannel?style=flat-square&label=release&cacheSeconds=300)](https://github.com/mytel-one/MyTell-Operation-Issabel-Pannel/releases) [![Verify panel](https://img.shields.io/github/actions/workflow/status/mytel-one/MyTell-Operation-Issabel-Pannel/verify.yml?branch=main&style=flat-square&label=verify)](https://github.com/mytel-one/MyTell-Operation-Issabel-Pannel/actions/workflows/verify.yml) [![License](https://img.shields.io/badge/license-GPL--2.0-3DA639?style=flat-square&label=license)](LICENSE)

![for Issabel 5](https://img.shields.io/badge/for-Issabel%205-1F6FEB?style=flat-square) ![PHP 7.4 or newer](https://img.shields.io/badge/PHP-%3E%3D%207.4-777BB4?style=flat-square) ![English and Persian](https://img.shields.io/badge/languages-English%20%2B%20Persian-8B949E?style=flat-square)

🌐 **[English](#english)  ·  [فارسی](#fa)**

</div>

---

<a name="english"></a>
<h2 align="center">🌐 English</h2>

**On this page:** [What is this?](#en-intro) · [Features](#en-features) · [What's new](#en-new) · [Requirements](#en-requirements) · [Install](#en-install) · [Installer options](#en-installer) · [What the installer does](#en-how) · [Using the workspace](#en-usage) · [Security](#en-security) · [Testing](#en-testing) · [Upgrade and rollback](#en-upgrade) · [Repository structure](#en-structure) · [FOP2 and upstream](#en-upstream) · [Support](#en-support) · [License](#en-license)

<a name="en-intro"></a>
## 📖 What is this?

MyTel Operation is an open-source operator panel for Issabel 5. It shows what your PBX is doing right now: who is on a call, which phone is ringing, who is waiting in a queue. And it lets operators act on it from the same screen, by dialing, transferring, picking up, parking or ending calls.

Nothing is open by default. Each action is granted per group through Issabel permissions, and an account without grants can only watch.

The panel installs as an Issabel module with one command, leaves extensions, queues and dialplan untouched, and ships with an English (LTR) interface by default plus a Persian (RTL) variant.

![English operator workspace with synthetic demonstration data](docs/images/operator-workspace-demo.jpg)

*The preview shows synthetic test data. Live information comes from your own PBX.*

<a name="en-features"></a>
## ✨ Features

- 📞 **Live calls:** one list of conversations in progress and ringing calls across the PBX, with status and direction filters (incoming, outgoing, internal, unknown) and live counts. An extension with several simultaneous calls shows each call separately.
- 🧭 **Operator overview:** four tiles for online extensions, ringing calls, waiting callers and offline extensions. Each tile jumps to the matching list, and the longest wait in your queues stays visible.
- 📱 **Extensions and registrations:** registration and call activity are tracked separately. Open an extension to see every current PJSIP contact, the Contact route, the client-advertised Via address and reachability. Green means registered; gray means offline or unconfirmed.
- 🔎 **Fast search:** search by name, extension number or contact address. Ordinary, Persian and Arabic digits all work. Filter by status, team or personal favorites.
- 🕓 **Connection changes:** a short history of the last 20 registration or address changes observed in the open tab.
- 📋 **Queues and agents:** waiting callers with timers, agent states and answered/abandoned counters. Pause or resume an agent in one queue, or sign dynamic agents in and out with a separate permission.
- 🎛️ **Call controls:** callback dialing, blind transfer, consultation transfer, directed pickup, call parking and hangup that acts only on the exact current channel.
- 🧰 **Operator tools:** one menu for the installed tools the signed-in user may open: address book, conference rooms, call records (CDR), voicemail, call recordings and, where FOP2 is installed, its console and manager.
- ⭐ **Personal workspace:** favorites, team filters and display preferences are kept for your operator account in your browser.
- 🔐 **Permission-aware:** eight action privileges, granted independently in Issabel Group Permissions and enforced on the server.
- 🌐 **Bilingual interface:** English (LTR) by default and a Persian (RTL) variant, with a layout that reflows on narrow screens.
- 📡 **Honest live data:** the last good snapshot stays on screen during a connection failure, marked as stale. Fields the PBX did not report are labeled, never guessed.

<a name="en-new"></a>
## 🆕 What's new in 2.2.0

- Registration addresses refresh even when an extension stays online. Withdrawn addresses disappear from cards and open details.
- All simultaneous PJSIP bindings are shown, and the registration contact is kept apart from the client-advertised Via address.
- A compact operator overview, address search and a short history of connection changes.

The full history is in [CHANGELOG.md](CHANGELOG.md), and each item is evidenced in the [2.2.0 verification report](docs/releases/2.2.0/verification.md).

<a name="en-requirements"></a>
## 📋 Requirements

| Item | Needed |
| --- | --- |
| Issabel | Issabel 5. Acceptance was recorded on Rocky Linux 8.10, PHP 7.4.33 and Asterisk 20.12.0. Other versions need their own acceptance check. |
| Access | A root shell on the Issabel server |
| Network | HTTPS access to GitHub for the public download (no token), or a local checkout or extracted release |
| PHP | 7.4 or newer, with `sqlite3`, `pdo_sqlite`, `mysqli`, `json`, `session`, `SimpleXML` and `mbstring` |
| System tools | `issabel-menumerge`, `tar`, `flock`, `curl` for the download, and standard coreutils |
| PBX configuration | Extensions, queues and trunks already configured in Issabel. The panel does not create them. |

<a name="en-install"></a>
## ⚡ Install

### 🌐 From GitHub, on the Issabel server

Run as root:

```bash
curl -fL --retry 3 -o /root/mytel-operation-install.sh \
  https://raw.githubusercontent.com/mytel-one/MyTell-Operation-Issabel-Pannel/v2.2.0/install.sh
bash /root/mytel-operation-install.sh --ref v2.2.0 --lang en
```

Then sign in to Issabel and open **PBX → MyTel Operation**, or go directly to:

```text
https://YOUR-ISSABEL/index.php?menu=control_panel
```

- Sign-in uses your existing Issabel accounts. No new user or default password is created.
- Use `--lang fa` for the Persian interface.
- Only the administrator group gets the menu at installation. To let other groups in, open **System → Users → Group Permissions**, grant access to **MyTel Operation** and select the action privileges that group needs.

The repository is public, so the download needs no GitHub token.

Want to check first? `--check` validates the prerequisites without downloading or changing anything:

```bash
bash /root/mytel-operation-install.sh --ref v2.2.0 --check
```

### 📦 From a release archive or a local checkout

Each [release](https://github.com/mytel-one/MyTell-Operation-Issabel-Pannel/releases) publishes a ready-to-install `MyTel-Operation-<version>.zip` next to a `SHA256SUMS-<version>` file. From an extracted archive or a checkout, the installer uses the package next to its own location, so no download happens:

```bash
bash /path/to/MyTel-Operation-Issabel-Pannel/install.sh --check
bash /path/to/MyTel-Operation-Issabel-Pannel/install.sh --lang en
```

<a name="en-installer"></a>
## 🛠️ Installer options

- `--lang fa|en`: panel language. English is the unattended default; on a terminal the installer asks.
- `--ref REF`: release tag, branch or commit to install. Default: `main`.
- `--check`: verify prerequisites without downloading or changing files.
- `--root PATH`: Issabel document root. Default: `/var/www/html`.
- `--db-dir PATH`: Issabel SQLite directory. Default: `../db` beside the document root.
- `--backup-dir PATH`: private backup location. Default: `/root/mytel-operation-backups`.
- `--help`: show the full help.

The environment variables `MYTEL_REF` and `MYTEL_REPO` select the release and override the repository.

<a name="en-how"></a>
## 🔍 What the installer does

1. Checks the prerequisites: root, the Issabel tree, the PHP version and extensions, the required commands and the Issabel databases. With `--check` it stops here.
2. Downloads the public package for the chosen ref, rejects unsafe archive paths and runs a syntax check on every PHP file.
3. Takes a root-only backup (mode 700, outside the web root) of `menu.db`, `acl.db`, the panel layout database, the previous module and `control.xml`, and writes `README-restore.txt` next to it.
4. Preserves your existing AMI settings (`libs/config.php`) and layout data.
5. Swaps the module directory into place atomically, registers the menu and verifies the administrator grant.
6. Restores the previous module and databases automatically if any step fails.

> [!NOTE]
> Asterisk is never restarted and no SIP or dialplan configuration is changed. Running calls are not touched.

<a name="en-usage"></a>
## 🧭 Using the workspace

- Pick your own extension in **My extension** before dialing. The PBX rings you first, then calls the destination. The choice is saved for your account.
- In **Live calls**, filter by status or direction and open an extension to inspect each of its calls.
- Transfer, consult, pick up, park or hang up from the details of the exact channel. The panel refuses to act on a row whose channel identity is no longer current.
- In **Agents**, pause or resume an agent in one queue. Signing a dynamic agent in or out needs its own permission and a fresh snapshot.
- **Operator tools** lists the installed tools you are allowed to open.
- To review control requests on the server, run `journalctl -t mytel-operation`.

The [operator guide](docs/OPERATOR_GUIDE.md) explains live-call semantics, queue counters and every call control in detail.

<a name="en-security"></a>
## 🔐 Security

- Access follows the Issabel ACL resource `control_panel`. Eight privileges (`call`, `transfer`, `pickup`, `park`, `hangup`, `queues`, `membership`, `layout`) are enforced independently on the server. Module access alone is read-only.
- State-changing requests require POST, a session CSRF token and bounded parameters.
- Caller, extension and queue text is treated as untrusted input.
- No GitHub token is needed at runtime. Never commit PBX credentials or installation backups.
- Keep the panel behind the same trusted network and HTTPS access as Issabel.
- FOP2 keeps its own login, permissions and license. Embedding it grants nothing and forwards no credentials.

> [!IMPORTANT]
> When upgrading from 2.0.x, non-administrator groups that already have module access need explicit grants for each action.

<a name="en-testing"></a>
## 🧪 Testing and verification

Every push and pull request runs the [Verify panel](.github/workflows/verify.yml) workflow on PHP 7.4 and 8.3: PHP syntax checks, PHP regressions, browser-logic regressions on Node 22 and installer integration tests.

To run the suites locally from the repository root:

```bash
# PHP regressions (repeat each line with control_panel_en)
php tests/backend_regressions.php control_panel
php tests/backend_contacts.php control_panel
php tests/backend_live.php control_panel
php tests/backend_operator.php control_panel
php tests/direction_regressions.php control_panel
php tests/snapshot_startup.php control_panel
php tests/queue_member_regressions.php control_panel
php tests/queue_membership_regressions.php control_panel
php tests/operator_access.php control_panel

# Browser logic, installer and shell syntax
node --test tests/*.cjs
sudo python3 -m unittest discover -s tests -p 'installer_test.py' -v
bash -n install.sh
```

The PHP and Node suites use isolated PBX doubles. The installer tests use a temporary filesystem and a fake menu merger, and need an `asterisk` system user. None of them touch a live module.

- Acceptance evidence per release: [2.2.0](docs/releases/2.2.0/verification.md), [2.1.0](docs/releases/2.1.0/verification.md), [2.0.0](docs/releases/2.0.0/verification.md).
- Synthetic visual fixtures: run `python3 tests/ui-preview.py` and `python3 tests/endpoint-preview.py`, start `python3 tests/ui-preview-server.py`, then open `http://127.0.0.1:18764/artifacts/ui/preview.html?state=connected` or `/artifacts/ui/endpoint-preview.html`. Both fixtures use synthetic data.

Automated regressions and target checks document the behavior that was actually exercised. Real handset audio and production call-control workflows need their own test extensions.

<a name="en-upgrade"></a>
## 🔄 Upgrade and rollback

- To upgrade, run the installer again with the new tag. It backs up the previous module and databases before changing anything.
- For a manual rollback, use a maintenance window, close panel tabs and follow `README-restore.txt` inside the backup directory.
- Restoring an older ACL or menu database also reverts unrelated changes made after that backup. Use the backup from the immediately preceding installation.

<a name="en-structure"></a>
## 🗂️ Repository structure

```text
control_panel/       Persian (RTL) module package
control_panel_en/    English (LTR) module package, installed by default
docs/                Operator guide, FOP2 comparison, release verification reports
tests/               PHP, Node and Python suites plus synthetic UI fixtures
install.sh           Installer with preflight, backup and rollback
control.xml          Issabel menu entry and action privileges
```

<a name="en-upstream"></a>
## 🧩 FOP2 and upstream

- **FOP2** is not bundled or redistributed here. Where it is installed, authorized users can open its console and manager from **Operator tools**. The [feature comparison](docs/FOP2-COMPARISON.md) lists what MyTel does natively and where the boundary is.
- **Not included natively:** presence, DND and forwarding controls, voicemail playback and deletion in the browser, a company contacts database, chat and notes, conference invite, mute, eject and lock, and listen, whisper or coaching. For those, use FOP2 or the Issabel configuration itself.
- **Upstream.** This is a modified distribution of [voiz-issabel-monitoring](https://github.com/voipiran/voiz-issabel-monitoring) by Hamed Koohfallah / VOIPIRAN, itself built on the PaloSanto/Issabel operator module. Original copyright and GPL notices are retained.

<a name="en-support"></a>
## 🤝 Support

For questions, bug reports or deployment help, visit [mytel.one](https://mytel.one). Issues are enabled on this repository, and pull requests are welcome.

<a name="en-license"></a>
## 📜 License

Released under [GPL-2.0](LICENSE), without warranty. The bundled open fonts, Vazirmatn and Estedad, keep their own OFL notices. MyTel branding identifies this distribution and does not replace the upstream authorship notices.

---

<a name="fa"></a>
<h2 align="center">💬 فارسی</h2>

<div dir="rtl">

**در این صفحه:** [معرفی](#fa-intro) · [امکانات](#fa-features) · [تازه‌های نسخه](#fa-new) · [پیش‌نیازها](#fa-requirements) · [نصب](#fa-install) · [گزینه‌های نصب‌کننده](#fa-installer) · [کار نصب‌کننده](#fa-how) · [کار با پنل](#fa-usage) · [امنیت](#fa-security) · [آزمون و تأیید](#fa-testing) · [ارتقا و بازگردانی](#fa-upgrade) · [ساختار ریپو](#fa-structure) · [رابطه با FOP2 و پروژهٔ بالادستی](#fa-upstream) · [پشتیبانی](#fa-support) · [مجوز](#fa-license)

<a name="fa-intro"></a>
## 📖 معرفی

پنل اپراتور MyTel Operation یک ماژول متن‌باز برای ایزابل ۵ است. این پنل نشان می‌دهد مرکز تلفن شما همین حالا چه می‌گذرد: کدام داخلی در حال مکالمه است، کدام تلفن زنگ می‌خورد و چه کسی در صف منتظر مانده است. اپراتور هم می‌تواند از همین صفحه تماس برقرار کند، تماس را منتقل کند، به تماس زنگ‌خورده پاسخ بدهد، آن را پارک کند یا به پایان برساند.

هیچ کنترلی به‌صورت پیش‌فرض باز نیست. هر کارکرد باید در مجوزهای گروهی ایزابل به گروه مربوط داده شود. حسابی که این مجوزها را ندارد، فقط می‌تواند وضعیت را تماشا کند.

پنل با یک دستور به‌عنوان ماژول ایزابل نصب می‌شود، به داخلی‌ها، صف‌ها و دیال‌پلن دست نمی‌زند و در دو زبان عرضه می‌شود: انگلیسی (چپ‌به‌راست) که پیش‌فرض است و فارسی (راست‌به‌چپ).

<p align="center">
<img src="docs/images/operator-workspace-demo-fa.jpg" alt="فضای کار اپراتور فارسی با دادهٔ آزمایشی ساختگی">
</p>

*پیش‌نمایش با دادهٔ آزمایشی ساختگی تهیه شده است. اطلاعات زنده از مرکز تلفن خودتان می‌آید.*

<a name="fa-features"></a>
## ✨ امکانات

- 📞 **تماس‌های زنده:** یک فهرست از مکالمات در جریان و تماس‌های زنگ‌خورده در کل مرکز تلفن، با فیلتر وضعیت و فیلتر جهت (ورودی، خروجی، داخلی، نامشخص) و شمارندهٔ زندهٔ هر دسته. داخلی‌ای که چند تماس هم‌زمان دارد، هر تماسش را جدا نشان می‌دهد.
- 🧭 **نمای کلی اپراتور:** چهار کاشی برای داخلی‌های آنلاین، تماس‌های زنگ‌خورده، تماس‌های منتظر و داخلی‌های آفلاین. کلیک روی هر کاشی فهرست مربوط را باز می‌کند و طولانی‌ترین انتظار صف‌ها همیشه دیده می‌شود.
- 📱 **داخلی‌ها و ثبت‌نام‌ها:** وضعیت ثبت‌نام و وضعیت مکالمه جدا از هم دنبال می‌شوند. با بازکردن هر داخلی، همهٔ Contactهای فعلی PJSIP، مسیر Contact، نشانی Via و وضعیت دسترس‌پذیری را می‌بینید. رنگ سبز یعنی ثبت‌شده و رنگ خاکستری یعنی آفلاین یا تأییدنشده.
- 🔎 **جست‌وجوی سریع:** جست‌وجو بر اساس نام، شمارهٔ داخلی یا نشانی Contact. ارقام فارسی و عربی هم پذیرفته می‌شوند. فیلتر بر اساس وضعیت، تیم یا علاقه‌مندی‌های شخصی.
- 🕓 **تغییرهای اتصال:** تاریخچهٔ کوتاه از ۲۰ تغییر ثبت‌نام یا نشانی که در همان تب باز دیده شده است.
- 📋 **صف‌ها و کارشناس‌ها:** تماس‌های منتظر با زمان انتظارشان، وضعیت هر کارشناس و شمارندهٔ تماس‌های پاسخ‌شده و بی‌پاسخ. توقف یا فعال‌کردن یک کارشناس در یک صف، و ورود و خروج کارشناس‌های پویا با مجوز جداگانه.
- 🎛️ **کنترل تماس:** برقراری تماس از داخلی خود اپراتور، انتقال مستقیم، انتقال با مشاوره، پاسخ‌دادن به تماس زنگ‌خورده، پارک تماس و قطع تماسی که فقط روی کانال دقیق و فعلی اجرا می‌شود.
- 🧰 **ابزارهای اپراتور:** یک منو از ابزارهای نصب‌شده‌ای که کاربر واردشده اجازهٔ بازکردنشان را دارد: دفترچهٔ تلفن، اتاق‌های کنفرانس، گزارش تماس‌ها، صندوق صوتی، ضبط تماس‌ها و در صورت نصب FOP2، کنسول و مدیریت آن.
- ⭐ **فضای شخصی:** علاقه‌مندی‌ها، فیلتر تیم و ترجیح‌های نمایش برای حساب اپراتور، در مرورگر خودش نگه داشته می‌شود.
- 🔐 **مجوزدهی دقیق:** هشت مجوز کنش که هرکدام جداگانه در مجوزهای گروهی ایزابل داده می‌شود و روی سرور بررسی می‌شود.
- 🌐 **دوزبانه:** رابط انگلیسی چپ‌به‌راست به‌عنوان پیش‌فرض و نسخهٔ فارسی راست‌به‌چپ؛ چیدمان در صفحه‌های باریک هم مرتب می‌ماند.
- 📡 **دادهٔ صادق:** آخرین اطلاعات سالم در زمان قطعی ارتباط روی صفحه می‌ماند و کهنه‌بودنش مشخص است. هر چیزی که مرکز تلفن گزارش نکرده باشد «گزارش‌نشده» علامت می‌خورد و حدس زده نمی‌شود.

<a name="fa-new"></a>
## 🆕 تازه‌های نسخهٔ 2.2.0

- نشانی ثبت‌نام حتی وقتی داخلی آنلاین مانده است به‌روز می‌شود. نشانی‌ای که دیگر معتبر نیست از کارت داخلی و پنجرهٔ جزئیات پاک می‌شود.
- همهٔ اتصال‌های هم‌زمان PJSIP نمایش داده می‌شود و مسیر Contact ثبت‌شده از نشانی Via که خود کلاینت اعلام کرده جدا دیده می‌شود.
- نمای کلی کوتاه، جست‌وجوی نشانی و تاریخچهٔ کوتاه تغییرهای اتصال اضافه شده است.

تاریخچهٔ کامل در [CHANGELOG.md](CHANGELOG.md) و شاهد هر مورد در [گزارش تأیید نسخهٔ 2.2.0](docs/releases/2.2.0/verification.md) آمده است.

<a name="fa-requirements"></a>
## 📋 پیش‌نیازها

| مورد | چه چیزی لازم است |
| --- | --- |
| ایزابل | نسخهٔ ۵. پذیرش این نسخه روی Rocky Linux 8.10، PHP 7.4.33 و Asterisk 20.12.0 ثبت شده است. نسخه‌های دیگر آزمون پذیرش خودشان را می‌خواهند. |
| دسترسی | ترمینال با کاربر root روی سرور ایزابل |
| شبکه | دسترسی HTTPS به گیت‌هاب برای دانلود عمومی و بدون توکن، یا یک نسخهٔ محلی از ریپو |
| زبان PHP | نسخهٔ 7.4 یا جدیدتر، همراه با افزونه‌های `sqlite3`، `pdo_sqlite`، `mysqli`، `json`، `session`، `SimpleXML` و `mbstring` |
| دستورهای سیستمی | `issabel-menumerge`، `tar`، `flock` و `curl` برای دانلود، به‌همراه دستورهای پایه |
| پیکربندی مرکز تلفن | داخلی‌ها، صف‌ها و ترانک‌ها از قبل در ایزابل تعریف شده باشند. پنل چیزی نمی‌سازد. |

<a name="fa-install"></a>
## ⚡ نصب

### 🌐 از گیت‌هاب، روی سرور ایزابل

روی سرور ایزابل و با کاربر root:

<div dir="ltr" align="left">

```bash
curl -fL --retry 3 -o /root/mytel-operation-install.sh \
  https://raw.githubusercontent.com/mytel-one/MyTell-Operation-Issabel-Pannel/v2.2.0/install.sh
bash /root/mytel-operation-install.sh --ref v2.2.0 --lang fa
```

</div>

سپس وارد ایزابل شوید و از منوی **PBX → MyTel Operation** پنل را باز کنید. آدرس مستقیم:

<div dir="ltr" align="left">

```text
https://YOUR-ISSABEL/index.php?menu=control_panel
```

</div>

- ورود با حساب‌های موجود ایزابل انجام می‌شود. هیچ کاربر یا گذرواژهٔ پیش‌فرض تازه‌ای ساخته نمی‌شود.
- مقدار `fa` رابط فارسی را نصب می‌کند و مقدار `en` رابط انگلیسی را.
- در پایان نصب فقط گروه administrator به منو دسترسی دارد. برای سایر گروه‌ها مسیر System → Users → Group Permissions را باز کنید، دسترسی به MyTel Operation را بدهید و مجوزهای کنش لازم را انتخاب کنید.

ریپو عمومی است و دانلود به توکن گیت‌هاب نیاز ندارد.

می‌خواهید اول بررسی کنید؟ همان نصب‌کننده می‌تواند فقط پیش‌نیازها را بسنجد، بدون دانلود و بدون هیچ تغییری:

<div dir="ltr" align="left">

```bash
bash /root/mytel-operation-install.sh --ref v2.2.0 --check
```

</div>

### 📦 از آرشیو انتشار یا نسخهٔ محلی

هر [انتشار](https://github.com/mytel-one/MyTell-Operation-Issabel-Pannel/releases) یک فایل فشردهٔ آمادهٔ نصب و کنارش یک فایل جمع‌آزمایش SHA256 دارد. اگر آرشیو را باز کرده‌اید یا ریپو را کلون کرده‌اید، نصب‌کننده بسته را کنار خودش پیدا می‌کند و دانلودی انجام نمی‌شود:

<div dir="ltr" align="left">

```bash
bash /path/to/MyTel-Operation-Issabel-Pannel/install.sh --check
bash /path/to/MyTel-Operation-Issabel-Pannel/install.sh --lang fa
```

</div>

<a name="fa-installer"></a>
## 🛠️ گزینه‌های نصب‌کننده

- <span dir="ltr">`--lang`</span>: زبان پنل. مقدار `fa` برای فارسی و `en` برای انگلیسی. پیش‌فرض انگلیسی است و در ترمینال تعاملی پرسیده می‌شود.
- <span dir="ltr">`--ref`</span>: نسخهٔ نصب؛ تگ، شاخه یا کامیت انتشار. پیش‌فرض `main` است.
- <span dir="ltr">`--check`</span>: سنجش پیش‌نیازها بدون دانلود و بدون تغییر فایل.
- <span dir="ltr">`--root`</span>: پوشهٔ اصلی ایزابل. پیش‌فرض <span dir="ltr">`/var/www/html`</span>.
- <span dir="ltr">`--db-dir`</span>: پوشهٔ دیتابیس‌های SQLite ایزابل. پیش‌فرض پوشهٔ `db` در کنار پوشهٔ اصلی.
- <span dir="ltr">`--backup-dir`</span>: پوشهٔ خصوصی پشتیبان. پیش‌فرض <span dir="ltr">`/root/mytel-operation-backups`</span>.
- <span dir="ltr">`--help`</span>: نمایش همهٔ گزینه‌ها.

با متغیر محیطی `MYTEL_REF` نسخه را انتخاب می‌کنید و با `MYTEL_REPO` ریپو را عوض می‌کنید.

<a name="fa-how"></a>
## 🔍 نصب‌کننده چه می‌کند؟

1. پیش‌نیازها را بررسی می‌کند: کاربر root، درخت ایزابل، نسخه و افزونه‌های PHP، دستورهای لازم و دیتابیس‌های ایزابل. اگر فقط بررسی خواسته باشید، کار در همین مرحله تمام می‌شود.
2. بستهٔ عمومی نسخهٔ انتخاب‌شده را دانلود می‌کند (بدون توکن)، مسیرهای ناامن آرشیو را رد می‌کند و نحو همهٔ فایل‌های PHP را می‌سنجد.
3. یک پشتیبان فقط برای root می‌گیرد (با سطح دسترسی ۷۰۰ و بیرون از ریشهٔ وب) از `menu.db`، `acl.db`، دیتابیس چیدمان پنل، ماژول قبلی و `control.xml`، و کنارش `README-restore.txt` را می‌نویسد.
4. تنظیمات AMI موجود (`libs/config.php`) و دادهٔ چیدمان را حفظ می‌کند.
5. پوشهٔ ماژول را به‌صورت اتمیک جایگزین می‌کند، منو را ثبت می‌کند و دسترسی گروه administrator را تأیید می‌کند.
6. اگر هر مرحله‌ای شکست بخورد، ماژول و دیتابیس‌های قبلی را خودکار برمی‌گرداند.

> ℹ️ **نکته:** آستریک هیچ‌وقت از نو راه‌اندازی نمی‌شود و هیچ تنظیمی در SIP یا دیال‌پلن تغییر نمی‌کند. تماس‌های در جریان دست‌نخورده می‌مانند.

<a name="fa-usage"></a>
## 🧭 کار با پنل

- پیش از برقراری تماس، در فیلد **My extension** داخلی خودتان را انتخاب کنید. مرکز تلفن اول داخلی شما را زنگ می‌زند و بعد از پاسخ، مقصد را می‌گیرد. این انتخاب برای حسابتان ذخیره می‌شود.
- در بخش **Live calls** با فیلتر وضعیت یا جهت تماس، ردیف موردنظر را پیدا کنید. با بازکردن هر داخلی، جزئیات تک‌تک تماس‌های هم‌زمانش را می‌بینید.
- برای انتقال، مشاوره، پاسخ‌دادن، پارک یا قطع تماس، از جزئیات همان کانال دقیق استفاده کنید. پنل روی ردیفی که هویت کانالش دیگر معتبر نیست، هیچ کاری انجام نمی‌دهد.
- در بخش کارشناس‌های صف می‌توانید یک کارشناس را در یک صف متوقف یا فعال کنید. ورود و خروج کارشناس پویا مجوز جداگانه می‌خواهد و فقط با وضعیت تازه‌ای اجرا می‌شود که همین حالا از مرکز تلفن گرفته شده است.
- **Operator tools** فهرست ابزارهای نصب‌شده‌ای است که شما اجازهٔ بازکردنشان را دارید.
- برای بررسی درخواست‌های کنترل روی سرور:

<div dir="ltr" align="left">

```bash
journalctl -t mytel-operation
```

</div>

[راهنمای کامل اپراتور](docs/OPERATOR_GUIDE.md) (به انگلیسی) معنای دادهٔ تماس‌های زنده، شمارنده‌های صف و همهٔ کنترل‌های تماس را با جزئیات توضیح می‌دهد.

<a name="fa-security"></a>
## 🔐 امنیت

- دسترسی با منبع ACL ایزابل به نام `control_panel` تعیین می‌شود. هشت مجوز (`call`، `transfer`، `pickup`، `park`، `hangup`، `queues`، `membership` و `layout`) هرکدام جداگانه و روی سرور بررسی می‌شوند. دسترسی به ماژول بدون این مجوزها یعنی فقط تماشا.
- هر درخواست تغییردهنده به روش POST، توکن CSRF نشست و پارامترهای محدود نیاز دارد.
- متن نام تماس‌گیرنده، داخلی و صف به‌عنوان ورودی نامطمئن رفتار می‌شود.
- زمان اجرا به توکن گیت‌هاب نیاز ندارد. هرگز گذرواژهٔ مرکز تلفن یا پشتیبان‌های نصب را کامیت نکنید.
- پنل را پشت HTTPS و در همان شبکهٔ مطمئن ایزابل نگه دارید.
- کنسول FOP2 ورود، مجوز و لایسنس خودش را دارد. جاسازی‌کردنش در پنل هیچ دسترسی‌ای اضافه نمی‌کند و هیچ اعتبارنامه‌ای به آن فرستاده نمی‌شود.

> ⚠️ **مهم:** هنگام ارتقا از 2.0.x، گروه‌های غیرمدیریتی که از قبل به ماژول دسترسی دارند باید مجوز هر کنش را صریح بگیرند.

<a name="fa-testing"></a>
## 🧪 آزمون و تأیید

با هر پوش یا درخواست ادغام (pull request)، گردش کار [بررسی پنل](.github/workflows/verify.yml) روی PHP 7.4 و 8.3 اجرا می‌شود: بررسی نحو PHP، رگرسیون‌های PHP، رگرسیون منطق مرورگر روی Node 22 و آزمون‌های یکپارچه نصب‌کننده.

برای اجرای همهٔ آزمون‌ها روی سیستم خودتان، از ریشهٔ ریپو:

<div dir="ltr" align="left">

```bash
# PHP regressions (repeat each line with control_panel_en)
php tests/backend_regressions.php control_panel
php tests/backend_contacts.php control_panel
php tests/backend_live.php control_panel
php tests/backend_operator.php control_panel
php tests/direction_regressions.php control_panel
php tests/snapshot_startup.php control_panel
php tests/queue_member_regressions.php control_panel
php tests/queue_membership_regressions.php control_panel
php tests/operator_access.php control_panel

# Browser logic, installer and shell syntax
node --test tests/*.cjs
sudo python3 -m unittest discover -s tests -p 'installer_test.py' -v
bash -n install.sh
```

</div>

آزمون‌های PHP و Node به‌جای مرکز تلفن واقعی از یک نسخهٔ شبیه‌سازی‌شدهٔ ایزوله استفاده می‌کنند. آزمون‌های نصب‌کننده روی یک پوشهٔ موقت و با یک نسخهٔ ساختگی از ابزار ثبت منو اجرا می‌شوند و به کاربر سیستمی `asterisk` نیاز دارند. هیچ‌کدام به ماژول زنده دست نمی‌زنند.

- شواهد پذیرش هر انتشار: [2.2.0](docs/releases/2.2.0/verification.md)، [2.1.0](docs/releases/2.1.0/verification.md)، [2.0.0](docs/releases/2.0.0/verification.md).
- پیش‌نمایش رابط با دادهٔ ساختگی: `python3 tests/ui-preview.py` و `python3 tests/endpoint-preview.py` را اجرا کنید، `python3 tests/ui-preview-server.py` را بالا بیاورید و نشانی `http://127.0.0.1:18764/artifacts/ui/preview.html?state=connected` را باز کنید.

آزمون‌های خودکار و بررسی‌های هدفمند فقط رفتاری را ثبت می‌کنند که واقعاً آزمون شده است. صدای گوشی واقعی و روند کنترل تماس در محیط عملیاتی، داخلی‌های آزمایشی مخصوص خودش را می‌خواهد.

<a name="fa-upgrade"></a>
## 🔄 ارتقا و بازگردانی

- برای ارتقا، نصب‌کننده را با تگ نسخهٔ تازه دوباره اجرا کنید. پیش از هر تغییر، از ماژول قبلی و دیتابیس‌ها پشتیبان گرفته می‌شود.
- برای بازگردانی دستی، یک بازهٔ نگهداری انتخاب کنید، تب‌های پنل را ببندید و راهنمای `README-restore.txt` را در پوشهٔ پشتیبان دنبال کنید.
- بازگردانی دیتابیس ACL یا منوی قدیمی، تغییرهای نامرتبطی را که بعد از آن پشتیبان انجام شده هم برمی‌گرداند. از پشتیبان همان نصب قبلی استفاده کنید.

<a name="fa-structure"></a>
## 🗂️ ساختار ریپو

<div dir="ltr" align="left">

```text
control_panel/       بستهٔ ماژول فارسی (راست‌به‌چپ)
control_panel_en/    بستهٔ ماژول انگلیسی (چپ‌به‌راست)؛ پیش‌فرض نصب
docs/                راهنمای اپراتور، مقایسه با FOP2 و گزارش‌های تأیید انتشارها
tests/               آزمون‌های PHP و Node و Python و پیش‌نمایش‌های ساختگی رابط
install.sh           نصب‌کننده با بررسی پیش‌نیاز، پشتیبان‌گیری و بازگردانی
control.xml          تعریف منوی ایزابل و مجوزهای کنش
```

</div>

<a name="fa-upstream"></a>
## 🧩 رابطه با FOP2 و پروژهٔ بالادستی

- این ریپو FOP2 را همراه خودش ندارد و بازنشرش نمی‌کند. اگر FOP2 روی ایزابل نصب باشد، کاربران مجاز می‌توانند کنسول و مدیریت آن را از Operator tools باز کنند. [مقایسهٔ امکانات](docs/FOP2-COMPARISON.md) نشان می‌دهد چه چیزی به‌صورت بومی در خود پنل هست و مرز کجاست.
- به‌صورت بومی در پنل نیست: کنترل حضور، مزاحم‌نشدن (DND) و انتقال به شمارهٔ دیگر، پخش و حذف پیام صوتی در مرورگر، دفترچهٔ مخاطبان شرکت، گفت‌وگو و یادداشت، دعوت و بی‌صداکردن و قفل اتاق کنفرانس، و گوش‌دادن یا کوچینگ. برای این‌ها سراغ خود FOP2 یا پیکربندی ایزابل بروید.
- این توزیع، نسخهٔ تغییریافتهٔ پروژهٔ [voiz-issabel-monitoring](https://github.com/voipiran/voiz-issabel-monitoring) از Hamed Koohfallah / VOIPIRAN است که خودش روی ماژول اپراتور PaloSanto/Issabel بنا شده. کپی‌رایت و یادداشت‌های مجوز نسخهٔ اصلی حفظ شده‌اند.

<a name="fa-support"></a>
## 🤝 پشتیبانی

برای پرسش، گزارش باگ یا کمک در استقرار به [mytel.one](https://mytel.one) سر بزنید. بخش Issues این ریپو فعال است و درخواست‌های ادغام هم خوش‌آمدند.

<a name="fa-license"></a>
## 📜 مجوز

این ماژول تحت مجوز [GPL-2.0](LICENSE) و بدون هیچ تضمینی منتشر می‌شود. فونت‌های آزاد همراهش، Vazirmatn و Estedad، مجوز OFL خودشان را نگه داشته‌اند. برند MyTel فقط نشان‌دهندهٔ این توزیع است و جای نام نویسندگان اصلی را نمی‌گیرد.

</div>
