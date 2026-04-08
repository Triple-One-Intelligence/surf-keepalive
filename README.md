# surf-keepalive

A small two-part toolkit for keeping a [SURF Research Cloud](https://www.surf.nl/en/services/surf-research-cloud)
workspace online only when somebody is actually using it — and pausing it (saving credits) the
moment nobody is.

```
                                +--------------------+
                                |   server-php/      |
   user --browser-->            |   surf_dashboard   |
                                |   reservation API  |
                                |   status.php (json)|
                                +---------^----------+
                                          |
                                       polls /status.php
                                          |
                                +---------+----------+
                                |   keepalive-sh/    |    Discord
                                |   check.sh (cron)  |---->  notifications
                                |                    |
                                +---------+----------+
                                          | pause when nobody is left
                                          v
                                  SURF Research Cloud API
```

The two components can be deployed independently:

| Component | What it is | Where it runs |
| --- | --- | --- |
| **[`server-php/`](./server-php)** | A small PHP web app: dashboard for reserving the workspace, JSON API, and a public `status.php` endpoint that exposes the current reservation as JSON. | A regular PHP+MySQL host. |
| **[`keepalive-sh/`](./keepalive-sh)** | A pure-bash watchdog that polls `status.php` every minute, sends Discord notifications when reservations start / end / run low, and pauses the workspace via the SURF API after `FAIL_THRESHOLD` consecutive `alive:false` checks. | Anywhere with `bash`, `curl`, `jq` and outbound HTTPS — a cheap VPS, a Pi, a free tier instance. |

Both components are fully generic — **no domains, credentials, Discord webhooks, user names or
workspace UUIDs are hardcoded.** Everything goes through example config files (`config.example.php`
and `.env.example`).

## Why split it?

The PHP side knows *who is using the workspace and until when*. The bash side actually has the
SURF API token and the authority to pause. Splitting the two means:

- The pause-the-workspace logic keeps running even when the PHP host is down.
- The PHP host doesn't need outbound credentials to the SURF API beyond what the dashboard uses.
- You can deploy `keepalive-sh` next to the workspace network, and `server-php` wherever your
  users already log in.

## Quick start

1. **PHP side** — see [`server-php/README.md`](./server-php/README.md). Configure DB + SURF token,
   import the schema, sign in, make sure `https://your-host/status.php` returns JSON.
2. **Bash side** — see [`keepalive-sh/`](./keepalive-sh) (`.env.example` + the inline header in
   `check.sh`). Point `STATUS_URL` at the PHP host's `status.php`, fill in the SURF token and
   workspace UUID, and run it from cron once a minute.

## Repository layout

```
.
├── README.md
├── keepalive-sh/        # bash watchdog (poll status.php, ping Discord, pause via SURF API)
│   ├── check.sh
│   ├── .env.example
│   └── discord_users.example.json
└── server-php/          # PHP web app (dashboard + reservations + status.php)
    ├── api_surf.php
    ├── auth.php
    ├── config.example.php
    ├── login.php
    ├── logout.php
    ├── status.php
    ├── style.css
    ├── surf_dashboard.php
    ├── surf_token.php
    ├── README.md
    └── sql/schema.sql
```

## Status endpoint contract

The contract between the two halves is exactly this JSON shape, returned by `server-php/status.php`
and consumed by `keepalive-sh/check.sh`:

```json
{
  "alive": true,
  "reservations": [
    {
      "reserved_by": "Alice Example",
      "end_time": "2025-01-01T15:00:00+01:00",
      "remaining_minutes": 42
    }
  ]
}
```

When `alive` is `false`, no reservations are required. You can implement your own status endpoint
in any language as long as it produces this shape — the bash watchdog has no other dependency on
the PHP side.

## License

MIT for both components.
