# surf-keepalive

A small, generic watchdog for a [SURF Research Cloud](https://www.surf.nl/en/services/surf-research-cloud)
workspace. It polls a status endpoint once a minute, posts Discord notifications when reservations start,
end, or are about to expire, and pauses the workspace through the SURF API after a configurable number
of consecutive "not alive" checks — saving credits when nobody is actually using the machine.

This is the cleaned-up, generalised version of an internal script. **No secrets, hostnames, user names
or Discord IDs are hardcoded** — everything lives in `.env` and an optional Discord-user mapping file.

## Features

- Multi-reservation aware (notifies only the relevant user per event).
- "Reservation started", "Reservation ended", "Low time warning" and "Server pausing" Discord embeds.
- Optional Discord user-ID mapping so notifications turn into real pings instead of plain names.
- Auto-pause through the SURF Research Cloud API after `FAIL_THRESHOLD` consecutive `alive:false` checks.
- Persistent state in a single JSON file — survives restarts of the cron/systemd unit.
- Pure bash + `curl` + `jq`. No runtime, no package manager, no daemons.

## Requirements

- bash 4+
- `curl`
- `jq`

## Status endpoint contract

The script expects `STATUS_URL` to return JSON of this shape:

```json
{
  "alive": true,
  "message": "optional human-readable status",
  "reservations": [
    {
      "reserved_by": "Alice Example",
      "end_time": "2025-01-01T15:00:00Z",
      "remaining_minutes": 42
    }
  ]
}
```

When `alive` is `false`, no `reservations` array is needed; `message` is logged.

You can implement this endpoint however you like. A typical setup wraps the SURF Research Cloud
reservations API behind a small PHP/Python script that also tracks "currently reserved by whom" in
a database.

## Setup

```bash
git clone <this repo> surf-keepalive
cd surf-keepalive
cp .env.example .env
$EDITOR .env                       # fill in URLs, tokens, workspace ID
cp discord_users.example.json discord_users.json   # optional
$EDITOR discord_users.json         # map names → Discord user IDs (optional)
chmod +x check.sh
./check.sh                         # one-shot test
```

Then schedule it. Cron:

```cron
* * * * * /opt/surf-keepalive/check.sh >> /var/log/surf-keepalive.log 2>&1
```

Or as a systemd timer (`/etc/systemd/system/surf-keepalive.service` + `.timer`):

```ini
[Unit]
Description=SURF Research Cloud keep-alive watchdog

[Service]
Type=oneshot
Environment=ENV_FILE=/etc/surf-keepalive.env
ExecStart=/opt/surf-keepalive/check.sh
```

```ini
[Unit]
Description=Run surf-keepalive every minute

[Timer]
OnBootSec=1min
OnUnitActiveSec=1min

[Install]
WantedBy=timers.target
```

## Configuration

All configuration lives in `.env`. See `.env.example` for the full list and inline comments.
The most important variables:

| Variable               | Description                                                                  |
| ---------------------- | ---------------------------------------------------------------------------- |
| `STATUS_URL`           | Endpoint returning the JSON described above.                                 |
| `DISCORD_WEBHOOK`      | Discord webhook URL for notifications.                                       |
| `SURF_API_BASE`        | Base URL of the SURF Research Cloud workspace API.                           |
| `SURF_API_TOKEN`       | API token used to call the pause endpoint.                                   |
| `SURF_WORKSPACE_ID`    | UUID of the workspace to manage.                                             |
| `LOW_TIME_THRESHOLD`   | Minutes-remaining at which a low-time warning fires (once per reservation).  |
| `FAIL_THRESHOLD`       | Consecutive `alive:false` checks before the workspace is paused.             |
| `DISCORD_USER_MAP_FILE`| Optional JSON file mapping `reserved_by` names to Discord user IDs.         |
| `DASHBOARD_URL`        | Optional URL added as a button to every Discord embed.                       |
| `STATE_DIR`            | Where `state.json` and `fail_count` are kept (created if missing).           |

## State files

- `state/state.json` — per-user warning state, e.g. `{"users":{"Alice":{"low_time_warned":true}}}`.
- `state/fail_count` — consecutive `alive:false` counter, reset to `0` on a successful check.

Both are recreated automatically if deleted.

## Security notes

- `.env` and `discord_users.json` should never be committed. A `.gitignore` is included.
- The SURF API token grants full control over the workspace — store `.env` with `chmod 600`.
- The script does **not** attempt any retries or back-off on Discord/SURF API failures by design;
  cron will simply try again on the next tick.

## License

MIT.
