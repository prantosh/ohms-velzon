# Test Sandbox — production setup and use

Test users work in a separate copy of the database (`ohms_sandbox`). Nothing they do
reaches live data, reports or accounts, no WhatsApp or email is sent, and only Admins
can see their activity (via **Sandbox view**). Code: `app/Support/Sandbox.php`,
`app/Services/SandboxRefresher.php`, `app/Http/Middleware/SandboxMode.php`,
`app/Http/Controllers/SandboxController.php`.

---

## Part 1 — One-time setup on production

Status: step 1 done (06-12-2026, `ohms_sandbox` created).

1. **Create the database** — done.

2. **Give the app's database user access to it.**
   Hosting panel → MySQL Databases → *Add user to database*: the same user as
   `DB_USERNAME` in `.env`, to the sandbox database, **ALL PRIVILEGES**.
   That user already reads the live database, which the refresh also needs.
   Note the database's **exact full name** — panels like cPanel add a prefix
   (e.g. `abcuser_ohms_sandbox`).

3. **Back up the live database.**

4. **Upload the files.**

   New:
   - `app/Support/Sandbox.php`
   - `app/Support/SandboxState.php`
   - `app/Services/SandboxRefresher.php`
   - `app/Http/Middleware/SandboxMode.php`
   - `app/Http/Controllers/SandboxController.php`
   - `app/Console/Commands/RefreshSandbox.php`
   - `database/migrations/2026_12_06_000100_add_is_test_user_to_users_table.php`
   - `resources/views/apps-sandbox.blade.php`
   - `resources/views/sandbox-unavailable.blade.php`

   Changed:
   - `app/Http/Kernel.php`
   - `app/Models/User.php`
   - `app/Support/OfflineMode.php`
   - `config/database.php`
   - `routes/web.php`
   - `resources/views/layouts/master.blade.php`
   - `resources/views/layouts/sidebar.blade.php`

5. **Edit `.env`** — add one line, with the exact name from step 2:

   ```
   SANDBOX_DB_DATABASE=ohms_sandbox
   ```

   Only if the sandbox uses a *different* MySQL user, also add
   `SANDBOX_DB_USERNAME=` and `SANDBOX_DB_PASSWORD=` (that user must also be able
   to read the live database).

6. **Clear cached config and routes** (if present) by deleting these files:
   - `bootstrap/cache/config.php` — otherwise the new `.env` line is ignored
   - `bootstrap/cache/routes-v7.php` — otherwise the new Test Sandbox page gives 404

7. **Run the migration** — Admin → **Database Migrations**.
   - The row `2026_12_06_000100_add_is_test_user_to_users_table` shows red
     *Not applied* (✗ add users.is_test_user). That is expected.
   - If it is the only row: click **Run pending migrations**. The result shows
     `... DONE` and the list says *Nothing to migrate*.
   - If other rows are listed, *Run* runs all of them:
     - green *Already in database* (ticked) → click **Mark ticked as already run** first;
     - red *Not applied* → leave unticked; they run with *Run pending migrations*;
     - yellow *Check manually* → find out what it does before running.

8. **Create the test logins** — User Master: one login per role to test, e.g.
   `TEST Reception`, `TEST Supervisor`, `TEST Employee`. Never an Admin
   (Admins use Sandbox view instead).

9. **Fill the sandbox** — Admin → **Test Sandbox** → **Refresh sandbox now** → confirm.
   The page shows a progress bar (about a minute for ~400 MB; longer on a busy
   server) and reloads when done. *Copy of live data as of* shows the time.
   Best done when the clinic is quiet.

10. **Flag the test users** — same page, *Test users* → pick each test login → **Add**.

11. **Check it works.**
    - In a private/incognito window, log in as a test user: a **red
      "TEST SANDBOX" bar** is at the bottom of every page.
    - Create a diagnostic invoice: its number starts with **`TST`** (e.g.
      `TSTLAB/1226/0xx/0001`); no WhatsApp is sent.
    - Log in as a normal staff user: that invoice is **not** in any list or report.
    - As Admin: Test Sandbox → **Turn Sandbox view on** → the invoice is visible.
      Click *Turn off Sandbox view* on the red bar to return to live data.

---

## Part 2 — Day-to-day

| Task | How |
|---|---|
| Start testing | Log in with a test login. Everything stays in the sandbox. |
| See test activity (Admin) | Test Sandbox → **Turn Sandbox view on**. Anything you change while it is on also goes to the sandbox. Turn it off from the red bar. |
| Get fresh live data into the sandbox | Test Sandbox → **Refresh sandbox now**. Test users are blocked during the refresh. |
| Keep test results | Each refresh first saves sandbox invoices, invoice lines, transactions, doctor payables and appointments as CSV — *Saved test activity* on the same page. |
| Stop a user being a tester | Test Sandbox → *Test users* → **Remove**. From their next click they work on **live** data. |

Refresh is on demand only — nothing is scheduled, so test data stays until an
Admin refreshes. (With shell access: `php artisan sandbox:refresh` does the same.)

---

## Troubleshooting

| What you see | Cause / fix |
|---|---|
| Test Sandbox page: *Not set up* | `SANDBOX_DB_DATABASE` missing from `.env`, or config is cached (Part 1, steps 5–6). |
| Test Sandbox page gives 404 | Routes cached — delete `bootstrap/cache/routes-v7.php`. |
| Yellow *Run the pending database migration* | Part 1, step 7. |
| *Last refresh failed: … Access denied … ohms_sandbox* | The database user has no rights on the sandbox database (Part 1, step 2). |
| *Last refresh failed: SELECT command denied …* | The sandbox user can't read the live database — use the same user as `DB_USERNAME`. |
| *Last refresh failed* with a timeout, or the progress bar stalls | The host stopped the long-running script. Click Refresh again when the clinic is quiet. A stuck refresh unblocks test users automatically after 30 minutes. |
| Test user sees *sandbox has not been filled with data yet* | Run a refresh (Part 1, step 9). |
| Test user sees *being refreshed* | Wait for the refresh to finish. |
| No red bar for a test login | The user isn't flagged — check *Test users* on the Test Sandbox page. |

## Switching it off

- Remove every test user on the Test Sandbox page — they then work on live data like anyone else.
- Removing `SANDBOX_DB_DATABASE` from `.env` while users are still flagged does **not**
  send them to live data: they get a *sandbox unavailable* page instead.
- The sandbox database itself can then be deleted from the hosting panel.
