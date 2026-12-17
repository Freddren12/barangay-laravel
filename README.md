# Barangay Tambongan Community Services Portal

Laravel 13 resident and official portal for Barangay Tambongan, Gandara, Samar. It supports resident accounts, private document-request attachments, request tracking, an official queue with status history, timed and pinned announcements, feedback and replies, official availability, archives, and Captain-only official and system controls.

## Start locally with XAMPP

Requirements: PHP 8.3+, Composer, and the PHP `pdo_sqlite` extension. The current `.env` uses SQLite at `database/database.sqlite` and file-based sessions/cache. The SQLite database is preserved when migrations run.

1. Open this project folder in File Explorer.
2. Double-click `START-BARANGAY.bat`.
3. Keep its server window open. It prints the address to use on this PC, Android Chrome, and iPhone Safari.

The Windows launcher starts Laravel bound to the local network. Put the phone and PC on the same Wi-Fi. If Windows Firewall blocks a phone, allow TCP port 8000 on the Private network. See `MOBILE-STARTUP.md` for device steps.

You can also start the server manually from PowerShell in this folder:

```powershell
php artisan serve --host=0.0.0.0 --port=8000
```

## Fresh database setup

Keep the existing `.env`, `APP_KEY`, and `database/database.sqlite` when updating an existing install. Do not run `migrate:fresh` on a database containing barangay data.

For a new install:

1. Run `composer install`.
2. Copy `.env.example` to `.env` and set a unique `APP_KEY` with `php artisan key:generate`.
3. Set `BARANGAY_CAPTAIN_USERNAME` and a private `BARANGAY_CAPTAIN_PASSWORD` in `.env` before seeding. The seeder creates the initial Captain only when both values are present; there is no built-in default password.
4. Run `php artisan migrate --seed` and `php artisan storage:link`.

To use XAMPP MySQL/MariaDB instead of SQLite, set `DB_CONNECTION=mysql`, `DB_HOST=127.0.0.1`, `DB_PORT=3306`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` in `.env`, create that database in phpMyAdmin, then run `php artisan migrate`.

## Phone and browser support

- Android: open the printed URL in Chrome. Chrome may offer **Install app** or **Add to Home screen**.
- iPhone/iPad: open the printed URL in Safari, tap **Share → Add to Home Screen**, then enable **Open as Web App** if offered.
- Keep the XAMPP PC running for local Wi-Fi use. To use the portal outside that network, deploy it to a stable HTTPS host; do not expose the local XAMPP development server directly to the internet.

Request attachments are stored on Laravel's private local disk and can only be downloaded by their resident owner or an official. The request list checks for new activity every 15 seconds while visible and updates the list without replacing an unfinished office form.

## Verification

Run `php artisan test` for the feature suite and `npm run build` if changing Vite assets. The project uses a small inline CSS/JavaScript shell and does not require a front-end build for its Blade pages.
