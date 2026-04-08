# server-php

Minimal PHP web app that the [`keepalive-sh`](../keepalive-sh) watchdog talks to.

It exposes:

- **`status.php`** — public JSON endpoint that the keepalive script polls every minute. Returns
  whether any user currently holds an active reservation, who they are, and how much time is left.
- **`surf_dashboard.php`** — logged-in dashboard for reserving / extending / cancelling workspace
  time, plus Resume / Pause buttons that hit the SURF Research Cloud API directly.
- **`surf_token.php`** — generates a personal API token (single token per user) so a script can
  drive the API from outside the browser.
- **`api_surf.php`** — JSON API behind the dashboard. Accepts either a session cookie or a Bearer
  token.

## Requirements

- PHP 8.0+ with `mysqli` and `curl` extensions
- MySQL 8 or MariaDB 10.5+
- A SURF Research Cloud API token and workspace UUID

## Setup

```bash
cd server-php
cp config.example.php config.php
$EDITOR config.php                       # set DB credentials, SURF_API_TOKEN, SURF_WORKSPACE_ID

mysql -u root -p < sql/schema.sql        # create the tables

# Create your first user (run inside `mysql` after generating a hash):
#   php -r 'echo password_hash("change-me", PASSWORD_DEFAULT), PHP_EOL;'
# Then:
#   INSERT INTO users (username, password, full_name, is_admin)
#     VALUES ('alice', '<hash>', 'Alice Example', 1);
```

Point your webserver document root at `server-php/` (or alias the files into an existing site).

Then verify:

- `https://your-host/login.php` — sign in.
- `https://your-host/surf_dashboard.php` — make a reservation, hit Resume.
- `https://your-host/status.php` — should return JSON with `alive: true` and your reservation.

Finally, plug that `status.php` URL into [`../keepalive-sh/.env`](../keepalive-sh/.env.example) as
`STATUS_URL` and start the cron / systemd timer.

## File layout

```
server-php/
├── api_surf.php            JSON API (session or bearer token)
├── auth.php                Session helpers (isLoggedIn, requireLogin, …)
├── config.example.php      Copy to config.php and fill in
├── login.php               Username/password sign-in
├── logout.php
├── README.md
├── sql/
│   └── schema.sql          Tables: users, api_tokens, server_reservations, surf_log
├── status.php              Public JSON endpoint polled by keepalive-sh
├── style.css
├── surf_dashboard.php      Reserve / Resume / Pause / Health UI
└── surf_token.php          Generate or revoke a personal API token
```

## Database tables

- **`users`** — `id, username, password (hashed), full_name, is_admin, created_at`
- **`api_tokens`** — `id, user_id, token_hash (sha256), label, created_at, last_used_at`
- **`server_reservations`** — `id, user_id, start_time, end_time, created_at`
- **`surf_log`** — `id, user_id, action, result, created_at` (audit trail of API calls)

## Security notes

- `config.php` is **gitignored** — keep it that way; it contains the SURF API token and the DB password.
- API tokens are stored hashed (`sha256`) — the raw token is shown exactly once, when generated.
- Consider running this behind HTTPS only, especially because the dashboard auto-resumes the
  workspace when a reservation is created.
- This is intentionally a small, single-purpose app: there is no email/password reset flow,
  no multi-tenancy, no rate limiting. Bring your own webserver hardening.

## License

MIT.
