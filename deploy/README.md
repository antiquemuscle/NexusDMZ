# Deploying NexusDMZ

The long-term home is still open (intent/32 issue 5: a Linode on Luis's
account was the plan). For testing it runs on **aisa** from 2026-12-04:

| | |
|---|---|
| Address | https://nexusdmz.lexainova.com (its own Let's Encrypt certificate, renewed by certbot) |
| Folder | `/var/www/nexusdmz.lexainova.com` |
| Front | the server's nginx, `/etc/nginx/sites-available/nexusdmz.conf` (copy in `host-nginx.conf`) |
| Stack | compose project `nexusdmz`; its nginx on `127.0.0.1:8090` only; no published database port |
| Backups | `/var/backups/nexusdmz`, a dump before each deploy, kept 14 days |

## Files

- `docker-compose.prod.yml`: the server's stack. Always run it through `compose`.
- `compose`: `docker compose` with the production file and the stack's `.env`.
- `backup.sh`: the database dump (skipped on the first deploy).
- `deploy.sh`: on the server: build, start, `composer install --no-dev`,
  migrate, cache, restart the workers, health check (`/up`).
- `push.sh`: from a workstation: copies the committed code (HEAD) to the
  server with rsync, then runs `backup.sh` and `deploy.sh`. The server has no
  GitHub key for this repo yet, so it doesn't pull.
- `host-nginx.conf`: the server's nginx site for the name.

## Deploy

```
deploy/push.sh aisa /var/www/nexusdmz.lexainova.com
```

The server's `.env` (POSTGRES_PASSWORD, DMZ_HTTP_PORT) and `backend/.env`
(APP_KEY, DB_PASSWORD and the rest) are made once on the server and never
copied; `push.sh` leaves them, `backend/storage` and `backend/vendor` alone.

## Several DMZs on one server (a Sun and its satellites)

From 2026-12-09 aisa runs four: the Sun and three satellites (from 2026-12-12 an instructor DMZ, and from 2026-12-16 three more satellites), each its own
folder, compose project, database and nginx port.

| Site | Folder | `DMZ_PROJECT` | `DMZ_HTTP_PORT` | Role |
|---|---|---|---|---|
| nexusdmz.lexainova.com | /var/www/nexusdmz.lexainova.com | (unset = nexusdmz) | 8090 | Sun: the schools send here |
| testdmz.lexainova.com | /var/www/testdmz.lexainova.com | testdmz | 8091 | satellite |
| lonestardmz.lexainova.com | /var/www/lonestardmz.lexainova.com | lonestardmz | 8092 | satellite |
| genericdmz.lexainova.com | /var/www/genericdmz.lexainova.com | genericdmz | 8093 | satellite |
| kioskdmz.lexainova.com | /var/www/kioskdmz.lexainova.com | kioskdmz | 8094 | instructor DMZ (`DMZ_KIND=instructor` in backend/.env; added to the Sun with `--instructor`; nginx `client_max_body_size 21M` for 20 MB files) |
| trinitydmz.lexainova.com | /var/www/trinitydmz.lexainova.com | trinitydmz | 8095 | satellite (2026-12-16; console: Trinity Portal) |
| pegasusdmz.lexainova.com | /var/www/pegasusdmz.lexainova.com | pegasusdmz | 8096 | satellite (2026-12-16; console: Pegasus Portal) |
| skylinedmz.lexainova.com | /var/www/skylinedmz.lexainova.com | skylinedmz | 8097 | satellite (2026-12-16; console: Skyline Portal) |

**kioskdmz.lexainova.com is shared (from 2026-12-12, set up by Hal's agent).** Its host
nginx site (copy in `deploy/kioskdmz-host-nginx.conf`) sends `/v1/`, `/admin`,
`/instructor`, `/up` and `/build/` to this app (127.0.0.1:8094), and everything else,
including `/` and `/api/`, to Hal's governance suite v2.5 (127.0.0.1:8100 API, 8101 web;
the same containers as gov.lexainova.com). A new top-level route in this app must be
added to that site or it reaches Hal's app. Upload limit there is 50M.

`DMZ_PROJECT` in a site's `.env` names its compose project and its backup
folder (`/var/backups/<project>`), so the stacks never touch each other.
Each has its own nginx site (a copy of `host-nginx.conf` with the name and
port changed) and its own Let's Encrypt certificate. Deploy each with
`push.sh` to its own folder.

A new satellite's folder: make the two `.env` files on the server from an
existing satellite's (new POSTGRES_PASSWORD, matching DB_PASSWORD, new
APP_KEY, its own APP_URL, DMZ_PROJECT and DMZ_HTTP_PORT). Ownership must
match the others or the app falls back to SQLite on the first deploy:
`.env` root:root 600, `backend/.env` root:www-data 640. Then `push.sh`, the
nginx site, `certbot --nginx -d <name>.lexainova.com`.

Connecting a satellite to the Sun (`docs/api/sun.md` has the push format):

```
# on the satellite: a key for the Sun (shown once)
deploy/compose exec dmz_php php artisan dmz:sun:key:issue --label=sun
# on the Sun: the satellite, with that key; secret on standard input
echo "<secret>" | deploy/compose exec -T dmz_php php artisan dmz:satellite:add testdmz https://testdmz.lexainova.com <key_id>
deploy/compose exec dmz_php php artisan dmz:satellite:list
```

The Sun's scheduler pushes every minute; Admin → Satellites shows how far
each has got and the last error.

## Admins

Each admin chooses their own password; nobody types one for someone else.
Invite one on the server (add `--role=auditor` for a read-only admin: every page, report and export, no changes; re-inviting keeps the role):

```
cd /var/www/nexusdmz.lexainova.com && sudo deploy/compose exec dmz_php php artisan dmz:admin:invite <email> "<name>"
```

It prints a one-use set-password link, good for 7 days. The DMZ sends no
email, so pass the link on privately. Running it again for the same email
sends a fresh link (use it when someone forgets their password). Admins
change their password under **My password**; their other sign-ins end.

`dmz:admin:add <email> "<name>"` still works for setting your own password
at the server.

## Moving it later

Make the two `.env` files on the new server, run `push.sh` to it, restore a
dump from `/var/backups/nexusdmz` if the data should come along, point the
DNS name at the new server and run certbot there.

## Never overwrite someone else's change

`deploy/push.sh` first checks that the server holds exactly what we deployed
last (its `REVISION`). If any file there was changed, added or removed since
then (by anyone, Hal's agent included), it stops and lists them. Bring those
changes into the repo and commit them, then push again. Only use `FORCE=1`
to overwrite them on purpose.
