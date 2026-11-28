# HisaabKitab (حساب کتاب) – Group Expense Tracker, now with PHP + Fetch

**CS-344 Web Engineering · Assignment 2 (PHP and Fetch application)**
**Student:** Muhammad Zun U Rain Tahir · **CMS:** 527352 · **Class:** BESE 15 B
**Assigned idea:** #38 – Group Expense Tracker
**Assigned extra rule / data variant:** _<write the rule from page 4 of the brief here>_
**Assignment 1 repo (client-side version):** https://github.com/MZunurainTahir/HisaabKitaab

## What it is

HisaabKitab is a web app for friends who travel together and share costs. One person pays for the hotel, another for fuel, someone else for dinner, and not everybody joins every activity. The app records each expense, works out what every person really owes, and shrinks the settlement to the fewest possible payments.

In Assignment 1 everything lived in the browser's `localStorage`. For Assignment 2 I kept the same problem, the same records and the same look, and added a real server:

- the data now lives in a **SQLite database** and is read and written by **PHP 8 with PDO**
- the page talks to the server through a **JSON endpoint** (`public/api.php`) using **`fetch` and `async/await`**
- you must **sign in**, and every ledger belongs to one account
- the **server validates everything again**, because browser checks can be bypassed

Unchanged from Assignment 1: equal / exact / percentage / weighted splits in whole paisa, the greedy debt-simplification engine, filters and search, charts, dark mode, Urdu (RTL) mode and the Hunza & Skardu sample trip.

## What is new in Assignment 2

| Requirement | Where it is |
|---|---|
| PHP 8 + PDO + SQLite, schema and seed script | `database/schema.sql`, `database/seed.php`, `src/bootstrap.php` |
| Create / read / update / delete workflow with prepared statements | `src/Ledger.php` (every query with user input uses `prepare()` + bound parameters) |
| JSON endpoint called with Fetch and async/await | `public/api.php`, `public/js/app.js` (`api()`, `mutate()`) |
| Loading, success, empty and error states without page reloads | status bar + spinner + Retry, toasts, empty-ledger box, inline error messages |
| Server-side validation | `Ledger::parseExpense()`, `computeShares()`, `validDate()`, `cleanText()`, `toPaisa()` |
| Output encoding | `e()` (`htmlspecialchars`) in PHP pages, `escapeHtml()` in the front end, JSON sent with `JSON_HEX_TAG\|JSON_HEX_AMP` |
| Session ownership | every query is scoped by `trip_id` taken from the logged-in session, never from the request |
| CSRF protection | per-session token, sent as `X-CSRF-Token` header (API) or hidden field (forms), compared with `hash_equals` |
| 4+ tests | `tests/run_tests.php` – 47 checks in 5 groups |
| Browser storage only for a non-sensitive preference | `localStorage` keeps only theme and language |

## Run it (PHP 8.1 or newer, with the `pdo_sqlite` extension)

```bash
git clone https://github.com/MZunurainTahir/HisaabKitaab.git
cd HisaabKitaab

php database/seed.php          # creates the database + a demo account (password is printed once)
php -S localhost:8000 -t public
```

Open <http://localhost:8000> and sign in with the printed demo account, or click **Create an account** (a new account is filled with the 8 sample records automatically).
Pick your own demo login with `php database/seed.php --fresh --user=zun --password='YourPass123'`.

Docker alternative: `docker build -t hisaabkitab . && docker run -p 8000:8000 hisaabkitab`

> GitHub Pages can only serve static files, so it cannot run PHP. The code is on GitHub; the running app is started with the commands above (or shown live in class).

## Run the tests

```bash
php tests/run_tests.php
```

The script starts its own server on port 8099 with a temporary database, registers two users and calls the API like a browser. Expected last line: `ALL 47 TESTS PASSED`.

| Group | What it proves |
|---|---|
| TC1 | Invalid or missing input is rejected with 422 (short text, negative or non-numeric amount, future date, unknown payer/category, percentages not 100, exact amounts not adding up, empty split) and nothing is saved |
| TC2 | Successful create, **successful update**, delete and undo; shares always add up to the bill (Rs 1000 ÷ 3 = 33334 + 33333 + 33333 paisa) |
| TC3 | **Unauthorized / invalid operations**: not logged in → 401; another user editing, deleting or copying my expense → 404; wrong method → 405; bad or unknown id → 400 / 404; removing a member who is in expenses → 409 |
| TC4 | **CSRF** (missing or forged token → 403, cross-origin → 403, wrong content type → 415), SQL-injection text stored harmlessly, `<script>` text encoded, logout needs a token |
| TC5 | Members, budget, settlements and reset endpoints |

## API summary (`public/api.php`)

| Method | `?r=` | Purpose |
|---|---|---|
| GET | `state` | Whole ledger of the logged-in user |
| POST | `expenses` | Create expense |
| PUT | `expenses&id=N` | Correct an expense |
| DELETE | `expenses&id=N` | Delete (soft) |
| POST | `expenses_restore&id=N` / `expenses_repeat&id=N` | Undo delete / repeat for today |
| POST / DELETE | `members` | Add / remove member |
| PUT | `budget` | Set trip budget |
| POST | `settlements` | Record a payment between two members |
| POST | `import`, `reset` | Restore a JSON backup / reload sample data |
| DELETE | `activity` | Clear the activity log |

Responses are `{"ok":true,"state":{...}}` or `{"ok":false,"error":{"code","message","field"}}`.

## Database

`users` → `trips` (one per user) → `members`, `expenses` → `expense_shares`, plus `activity_log`. Money is stored as integer paisa. `expense_shares` has a composite primary key and foreign keys; deleted expenses are soft-deleted so the Undo toast can restore them. See `database/schema.sql`.

## Security notes

- **SQL injection:** prepared statements with bound parameters everywhere user input is used.
- **XSS:** user text is stored as plain text and encoded when displayed (`htmlspecialchars` in PHP, `escapeHtml` in JS); a strict Content-Security-Policy blocks inline scripts.
- **CSRF:** token per session + same-origin check on every state-changing request; session cookie is `HttpOnly` and `SameSite=Lax`.
- **Sessions / passwords:** `password_hash`, `session_regenerate_id` on login, strict session mode.
- **Ownership:** a user can only see and change rows of their own trip (tests TC3).
- **Not included:** login rate-limiting and HTTPS setup; they would be the next hardening steps for a public deployment.

## Folder structure

```
HisaabKitaab/
├── public/               web root (php -S ... -t public)
│   ├── index.php         the app page (needs login)
│   ├── login.php  logout.php
│   ├── api.php           JSON endpoint
│   ├── css/  js/  icon.svg
├── src/                  bootstrap.php (session, PDO, CSRF) and Ledger.php (rules + queries)
├── database/             schema.sql, seed.php
├── tests/run_tests.php
├── screenshots/          Assignment 2 screenshots
├── docs/assignment1-screenshots/
├── Dockerfile
└── README.md
```

## Screenshots

| | |
|---|---|
| ![Sign in](screenshots/01-login.png) Sign in | ![Wrong password](screenshots/02-login-error.png) Failed sign-in message |
| ![Loading](screenshots/03-loading-state.png) **Loading** state while Fetch waits for the server | ![Dashboard](screenshots/04-dashboard.png) Dashboard loaded from the database |
| ![Added](screenshots/05-add-success-toast.png) **Success** after Create | ![Server validation](screenshots/06-server-validation-error.png) **Server-side validation** error (future date) |
| ![Edit](screenshots/07-edit-form.png) Correcting an expense | ![Updated](screenshots/08-update-success.png) **Success** after Update |
| ![XSS](screenshots/09-xss-escaped.png) HTML in a description shown as text | ![Undo](screenshots/10-delete-undo-toast.png) Delete with Undo |
| ![Empty](screenshots/11-empty-state.png) **Empty** state | ![Error](screenshots/12-error-state-retry.png) **Error** state with Retry |
| ![Balances](screenshots/13-balances.png) Balances and simplified debts | ![Insights](screenshots/14-insights.png) Analytics |
| ![JSON](screenshots/15-json-endpoint.png) JSON endpoint | ![Tests](screenshots/18-test-results.png) Test results |
| ![Dark](screenshots/16-dark-mode.png) Dark mode | ![Mobile](screenshots/17-mobile.png) Mobile |

## Live change (viva) cheat sheet

- **Change the description limit:** `Ledger::parseExpense()` → `cleanText(..., 'Description', 3, 60)` (and `maxlength` in `index.php`).
- **Add a currency:** `Ledger::RATES` in `src/Ledger.php` and `EXCHANGE_RATES` + the `<select>` in the front end.
- **Add a category:** `Ledger::CATEGORIES` and `CATEGORIES` in `public/js/app.js`.
- **Show where CSRF is checked:** `public/api.php`, step 2.
- **Show prepared statements:** any `->prepare(` in `src/Ledger.php`.

## AI assistance and credits

I used an AI assistant (Claude) to help build and document this assignment, as allowed by the course. I reviewed the code, ran the tests and can explain every part. Fonts: Plus Jakarta Sans, Fira Code, Noto Naskh Arabic (Google Fonts, OFL). Course lecture slides W06–W08 were the reference for Fetch, sessions, PDO and output encoding. No third-party PHP or JS libraries are used. All names and amounts are fictional.
