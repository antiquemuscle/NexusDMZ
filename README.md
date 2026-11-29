# NexusDMZ

The central store of student data between NexusLMS schools and management
consoles. The design is NexusLMS `intent/32-dmz.md` (decisions 1–38).

```
NexusLMS schools ──push──▶ NexusDMZ ◀──request── management consoles
```

- NexusLMS pushes. Consoles request. NexusDMZ never calls out and never
  writes back to NexusLMS, which stays the record (decision 30).
- Round 1 (2026-11-28) holds only what is decided: schools and keys, signed
  intake, student registration and matching, the first events, the question
  bank by serial and version, companies, the purge, and the admin pages
  (schools, keys, people, audit log).
- The console read API (2026-11-28; first console LEXaiNOVA): the feed
  "since my last position", lists and lookups by scope, question content
  for privileged consoles, and the who-sees-what rules. Admin pages:
  Consoles. Statistics served directly come later.

## Run it locally

```sh
cp .env.example .env                 # set POSTGRES_PASSWORD
cp backend/.env.example backend/.env # same password in DB_PASSWORD
docker compose up -d --build
docker exec dmz_php composer install
docker exec dmz_php php artisan key:generate
docker exec dmz_php php artisan migrate
chmod -R a+rwX backend/storage backend/bootstrap/cache
```

- Admin pages: http://localhost:8090/admin (add the first admin with
  `docker exec -it dmz_php php artisan dmz:admin:add <email> "<name>"`).
- NexusLMS development reaches it at `http://host.docker.internal:8090`.
- Tests: `docker exec dmz_php php artisan test` (database `nexusdmz_test`:
  `docker exec dmz_postgres createdb -U nexusdmz nexusdmz_test`).

## Setup commands

| Command | Does |
|---|---|
| `dmz:school:add <uid> "<name>"` | Connect a NexusLMS school (its ID is on School Settings). |
| `dmz:key:issue <uid> [--label=]` | Issue a key; the secret is shown once. |
| `dmz:key:revoke <key_id>` | Revoke a key. |
| `dmz:company:add <company_id> "<name>"` | Add or rename a company. |
| `dmz:admin:add <email> "<name>"` | Add an admin (asks for the password). |
| `dmz:purge <dmz_id> --reason="…"` | Remove a person and everything about them (decision 27). |
| `dmz:console:add "<name>" [--manages-access]` | Add a management console. |
| `dmz:console:key:issue <console> [--label=]` | Issue a console key; the secret is shown once. |
| `dmz:console:key:revoke <key_id>` | Revoke a console key. |
| `dmz:console:scope <console> [--school=<uid>] [--company=<id>] [--questions]` | Let a console have a school and company (none = all). |
| `dmz:console:scope:remove <scope_id>` | Remove a scope. |
| `dmz:feed:backfill` | Fill the console feed from data received before it existed (once). |

Each is recorded in the DMZ's own audit log.

## API

- `docs/api/intake.md`: what NexusLMS sends, and how requests are signed.
- `docs/api/console.md`: the console read API. Written for the LEXaiNOVA
  team, to hand over as it is.

## Deploying

To a new Linode on Luis's account, once hosting is agreed (intent/32 issue
5: root, keys, backups, how we deploy). `deploy/` will hold the scripts,
modelled on NexusLMS's.
