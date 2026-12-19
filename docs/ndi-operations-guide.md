# NDI operations and maintenance guide

For the people who install, run, back up and repair the National Development Intelligence (NDI) part of CEYSTEM.
Commands are run in the project folder on the server. `artisan` commands run inside a backend container:

```sh
docker compose exec backend php artisan <command>
```

## 1. What runs

| Service | Purpose | If it stops |
|---|---|---|
| `frontend` | Web server and the site | Nothing is reachable |
| `backend` (three copies) | Application and API | The site loads without data |
| `scheduler` (one copy) | Backups, restore tests, nightly checks, availability | The site works, but backups stop. *Administration → Health and routine jobs* shows jobs as overdue |
| `db` | PostgreSQL 16 with PostGIS: all CEYSTEM data | Nothing works |
| `keycloak`, `keycloak-db` | Sign-in and accounts | Nobody can sign in |
| `redis` | Cache and sessions | Nothing works |

## 2. Settings on the server

They live in the root `.env` file, which must never be committed.

| Name | Needed | Meaning |
|---|---|---|
| `KC_HOSTNAME_URL` | Yes | Public address of the sign-in server, for example `https://auth.ceystem.com`. The website, the API and Keycloak all read this one setting |
| `KEYCLOAK_REALM`, `KEYCLOAK_CLIENT_ID` | Yes | Realm and client of the website. On ceystem.com the realm is `ceylonica-admin`; a local installation has `celonica-admin` |
| `TRUSTED_PROXIES` | Behind a proxy | Address range of the proxy in front of the site, so that limits and logs see the visitor's own address |
| `FORM_BUILDER_API_URL`, `FORM_BUILDER_API_KEY` | For research forms | Where the forms on *Resources & Research* come from |
| `NDI_DATA_KEY` | Yes | Encrypts evidence files and backups. Create with `php artisan ndi:data-key`. Until it is set, files cannot be uploaded and backups fail |
| `NDI_DATA_PREVIOUS_KEYS` | While changing keys | Older keys, separated by commas |
| `BACKUP_DIR` | Recommended | Folder for backups, on a different disk from the database. Without it, backups go to the Docker volume `ndi_backups` on the same machine |
| `KC_DB_PASSWORD` | Yes | Also lets the scheduler back up the sign-in database |
| `KEYCLOAK_INTEGRATION_CLIENTS` | No | Other systems that may use the API, see [the integration guide](ndi-integration-guide.md) |
| `ANTHROPIC_API_KEY` | No | Turns on AI suggestions for links. Without it only suggestions from matching words are offered |

After changing a sign-in setting run `docker compose up -d`. The website reads it when its container starts, so no new image is needed.

Formats, currency, units, default period, when a figure counts as out of date, how long backups are kept and whether the public
village pages are on are changed in the application: *Administration → Settings*.

### Looking after the key

`NDI_DATA_KEY` is the only way to read evidence files and backups. Without it they are lost, and no one can recover them.

1. Keep a copy in a password manager or a sealed envelope, away from the server and away from the backups.
2. At least two people must be able to reach that copy.
3. To change it: move the old key to `NDI_DATA_PREVIOUS_KEYS`, set a new `NDI_DATA_KEY`, restart `backend` and `scheduler`, then run
   `php artisan ndi:encrypt-evidence`. Remove the old key from the server when the command reports no failures, but keep it in the
   password manager for as long as backups made with it exist.

## 3. Installing an update

1. Back up first, and wait for it to finish: `docker compose exec scheduler php artisan ndi:backup`
2. `docker compose build`
3. `docker compose up -d`
4. `docker compose exec backend php artisan migrate --force`
5. `docker compose exec backend php artisan ndi:setup`. Until steps 4 and 5 are done, council and plan screens show errors. It loads and refreshes catalogues, the work steps of councils and plans, names, results and checks. It can be repeated
   and does not change what people have entered.
6. `python scripts/check_deployment.py https://<site>`. It only reads, and lists what a visitor would run into: the sign-in address, the API, the database.

The production image does not notice changed PHP files. Any change on the server needs `docker compose restart backend scheduler`.

**Going back:** `php artisan migrate:rollback --step=N` undoes the last N migrations, but it also removes the columns and tables they
added, with whatever was entered in them since. After people have worked with the new version, restore the backup instead.

### Bringing NDI to a site that does not have it yet

This is the case for ceystem.com. Try it first on a copy of its database.

1. Back up the application database, the Keycloak database, the uploads and `.env`, and check that the backups can be read.
2. Check that the database server is PostgreSQL 16: `docker compose exec db psql -U <user> -d <database> -c "show server_version"`. The new database
   image is the same version with PostGIS added and reads the same data volume. With another version, stop here: the data must be dumped and restored.
3. Fill in the settings of section 2. Create `NDI_DATA_KEY` and store its copy before the first upload.
4. Do steps 2 to 5 of "Installing an update" above, with the commands of "First installation only" between steps 4 and 5.
5. On the server: `python scripts/keycloak_client.py --site https://ceystem.com`. It shows which addresses may receive a sign-in and what would change.
   Add one `--site` for every address still in use, because the list is replaced, then run it again with `--apply`. The old settings are kept in `.local/`.
6. `python scripts/check_deployment.py https://ceystem.com` must end with "Everything a visitor needs works."
7. Sign in as an administrator, with the SMS code, and as an ordinary person. Open *Resources & Research* of a village and follow "Open the village profile".

Replacing all backend containers at once makes the site answer with errors for some seconds. Do it at a quiet hour.

### First installation only

Run these once, after `migrate` and before `ndi:setup`:

| Command | What it does |
|---|---|
| `ndi:refresh-geography` | Reads provinces, districts, DS and GN divisions |
| `ndi:import-census --period=2024` | Copies the census figures already in CEYSTEM. They start as unverified. The year is checked against the published census results, and a year that does not fit is refused |
| `ndi:correct-census-year 2012 2024` | Moves census figures stored under a wrong year to the right one, after the same check. Values and statuses do not change; each record's history gets the reason |
| `ndi:import-sdg database/data/sdg_un_targets_indicators.csv` | Loads SDG targets and indicators |
| `ndi:build-shapes` | Prepares the GN boundaries for the map |
| `ndi:pictures` | Looks for openly licensed photos for Data Cards without one. It asks iNaturalist and Wikimedia one question a second and takes several hours the first time. It can be stopped and repeated: it only looks at items without a picture. `--groups` adds only the photos chosen for groups |

## 4. Routine jobs

The scheduler runs these at Sri Lanka time. Each can also be run by hand.

| Job | When | What it does |
|---|---|---|
| `ndi:health` | Every 5 minutes | Asks the site for an answer. This is the availability measure |
| `ndi:backup` | 01:30 | Encrypted backup of the CEYSTEM database, the sign-in database and all uploaded files |
| `ndi:sync-admin-refs` | 02:30 | Compares the Administration master with the previous day and lists what changed |
| `ndi:quality-scan` | 03:00 | Looks for figures a person should check |
| `ndi:insights` | 04:00 | Looks for trends and concentrations of risk, for a person to decide |
| `ndi:restore-test` | Sunday 04:30 | Restores the newest backup into a temporary database and compares every table |

*Administration → Health and routine jobs* shows the last run of each, and warns when one is late or failed.

## 5. Backups

Each backup is a folder named after its time in UTC, for example `20261217-200000`:

| File | Contents |
|---|---|
| `database.sql.gz.enc` | CEYSTEM database |
| `sign-in.sql.gz.enc` | Keycloak accounts |
| `files.tar.gz.enc` | Uploaded files. Evidence inside is encrypted a second time |
| `manifest.json` | Checksums, row counts and the id of the key. It holds no personal data |

Backups older than the number of days in *Settings* are deleted, but the newest three always stay. Copy the folder to another
building or storage service every day; a backup in the same room does not survive a fire. The files are encrypted, so the
copy may be held by another provider as long as the key is not.

### Restoring after a disaster

Practise this once before the system goes live. The old database stays in place until you delete it.

1. Stop the application:

   ```sh
   docker compose stop backend scheduler
   ```

2. Make an empty database:

   ```sh
   docker compose exec db createdb -U celonica_user -T template0 celonica_restored
   ```

3. Open a shell that has the tools, the key and the backups:

   ```sh
   docker compose run --rm scheduler bash
   cd /backups/20261217-200000
   ```

4. Check the files against the manifest. The two lists must show the same values:

   ```sh
   sha256sum *.enc
   grep sha256 manifest.json
   ```

5. Load the database. It stops at the first error:

   ```sh
   set -o pipefail
   openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -pass env:NDI_DATA_KEY -in database.sql.gz.enc | gunzip \
     | PGPASSWORD="$DB_PASSWORD" psql -h db -U celonica_user -d celonica_restored --quiet -v ON_ERROR_STOP=1 -o /dev/null
   ```

6. If uploaded files are lost too, put them back. This overwrites files with the same name:

   ```sh
   openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -pass env:NDI_DATA_KEY -in files.tar.gz.enc | tar -xzf - -C /var/www
   exit
   ```

7. Put the restored database in place of the old one:

   ```sh
   docker compose exec db psql -U celonica_user -d postgres \
     -c 'ALTER DATABASE celonica_db RENAME TO celonica_db_old' -c 'ALTER DATABASE celonica_restored RENAME TO celonica_db'
   ```

8. Start again, then open `/api/ndi/health` and a few villages you know:

   ```sh
   docker compose up -d
   ```

The sign-in database is restored in the same way from `sign-in.sql.gz.enc`, into an empty database on `keycloak-db` with the user
`keycloak_user`, while `keycloak` is stopped.

With a nightly backup, up to one day of work can be lost. If that is too much, add continuous archiving on the database server.

## 6. Watching the system

* Point an outside monitor at `https://<site>/api/ndi/health`. It answers 200 when the database, cache and storage work and every NDI migration has been applied, and 503 otherwise.
  It needs no sign-in and shows no data.
* Check *Health and routine jobs* weekly: late jobs, failed jobs, share of requests over 5 seconds, errors per day.
* Keep at least twice the size of the newest backup free on the database disk; the restore test needs room for a full copy.

| What you see | Likely cause | What to do |
|---|---|---|
| Every `/ndi` page shows an error after an update | Migrations not run | Steps 4 and 5 of section 3 |
| "Invalid parameter: redirect_uri" when signing in | The address is not allowed in Keycloak | `python scripts/keycloak_client.py --site https://<site>` |
| Sign-in returns to the site but every page says the session ended | The API and the website name different sign-in addresses | Check `KC_HOSTNAME_URL`, then `docker compose up -d` |
| "NDI_DATA_KEY is not set" when uploading | Key missing from `.env` | Set it, then `docker compose up -d` |
| All jobs overdue | Scheduler stopped | `docker compose up -d scheduler`, then `docker compose logs scheduler` |
| Restore test fails, "is missing or damaged" | Backup file changed on disk | Check the disk, run `ndi:backup`, then `ndi:restore-test` |
| Map without boundaries | Shapes not built | `php artisan ndi:build-shapes` |
| Totals look old after a bulk change made in the database | Results not recalculated | `php artisan ndi:aggregate` |
| A change in the Administration master does not show | Nightly check has not run yet | `php artisan ndi:sync-admin-refs` |

## 7. Maintenance plan

| How often | Task | Who |
|---|---|---|
| Daily | Copy the backup off the server | System administrator |
| Weekly | Look at *Health and routine jobs*, including the restore test | System administrator |
| Weekly | Decide open quality flags, findings and proposed links | National data steward |
| Weekly | Answer requests for help (*Administration → Help requests*); late ones are marked | National data steward, organisation administrators |
| Monthly | Install security updates for the server and Docker images | System administrator |
| Monthly | Read *Reports → Success measures* and *Codes and master list* | National data steward |
| Quarterly | Review who has which role, and end the roles of people who left | Organisation administrators |
| Quarterly | Look for data-sharing agreements that end within 60 days, and for sources that need one and have none | National data steward |
| Quarterly | Read the audit log for exports and access to restricted records | National data steward |
| Yearly | Restore a backup by hand on another machine (section 5) | System administrator |
| Yearly | Review the questionnaire, units, SDG targets and other settings before the new collection period | National data steward |
| Yearly, and before going live | Security test by an outside party | Deployment owner |

**Settings worth agreeing on** (*Administration → Settings*): after how many minutes without any action a person is signed out (30; 0 switches it off),
and after how many days an unanswered request for help counts as late (3).

The audit log cannot be changed or deleted through the application. Agree how long to keep it and personal data with your legal adviser.

### Before the programme starts

The steward records these once, each with the decision it rests on. The system does not decide any of them.

1. *Administration → Calculation rules*: read and approve how each indicator is added up. Until then its figures are shown as not approved. Changing a rule later makes a new version that needs approval again.
2. *Administration → Pilot areas*: the areas where the work starts.
3. *Reports → Success measures*: record the baseline on the first day, then set the targets. Do it for the country and for the pilot areas.
4. *Administration → Data-sharing agreements*: the signed agreements. Mark the sources that need one under *Data sources*.

## 8. Checking a change before release

```sh
docker compose exec backend php tests/integration/ndi.php
docker compose exec backend php tests/integration/ndi_acceptance.php
cd frontend && node scripts/check-ndi-i18n.mjs && node scripts/check-return-address.mjs && npx tsc --noEmit -p tsconfig.app.json
```

Run the two PHP suites against a copy of the database, never the live one. They undo their own changes, but they hold locks while they run.
