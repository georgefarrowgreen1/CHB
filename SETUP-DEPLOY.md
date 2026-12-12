# Auto-deploy to IONOS (GitHub Actions)

Once this is set up, **every push to the `main` branch automatically uploads the
site to your IONOS web space over SFTP.** No more dragging files in File Manager.

The workflow uses `.github/scripts/stage-site.sh` to prepare the application. It renames `htaccess.txt` to `.htaccess` and excludes the local `config.php`, setup tools, tests and development files. SQL migrations are included for `migrate.php`.

The site stays open during uploads. GitHub waits for an active upload to finish and builds the preceding release from the commit recorded on the host. Two ordered SFTP passes send dependencies first and the browser entry points last. Each file is renamed into place individually. Requests can see a mix of versions during the transfer, so keep shared helpers and database changes compatible with the preceding release.

The workflow checks critical files against the build, verifies the migration report and makes read-only requests for the homepage, the pinned JavaScript, public data, a cottage with a usable slug and availability. Only then does it publish and read back `.deploy-commit`. The release log entry is best effort. Daily correspondence runs on the scheduler.

If an upload, migration, public check or marker check fails, GitHub attempts to restore the previous application files and tests them. The run stays red so the failure is visible. Check the **Restore the previous release** step for confirmation. File rollback leaves the database, configuration, photos and remote-only files intact. Additive migrations and new files can remain after a rollback. If the host is unavailable the recovery attempt can also fail. Check the host before rerunning a failed deploy.

---

## One-time setup (about 10 minutes)

### 1. Find your IONOS SFTP details
In the IONOS control panel: **Hosting → SFTP & SSH** (sometimes under "Web space"
or "Users"). You need:

- **Server / Host** — looks like `access-1234567.webspace-host.com` (this is the
  SFTP host; it is **not** the same as your `…hosting-data.io` database host).
- **Username** — your SFTP user.
- **Password** — set or reset it here if you don't know it.
- **Port** — almost always `22`.

You may also need the **path to your web root**. For most IONOS plans the SFTP
login lands directly in the servable folder, so the path is just `/`. If your site
lives in a subfolder, use that (e.g. `/cottages`).

### 2. Add them as GitHub repository secrets
In GitHub: **your repo → Settings → Secrets and variables → Actions →
New repository secret.** Add each of these (the names must match exactly):

| Secret name         | Value                                             |
|---------------------|---------------------------------------------------|
| `IONOS_SFTP_HOST`   | the SFTP host from step 1                         |
| `IONOS_SFTP_USER`   | your SFTP username                                |
| `IONOS_SFTP_PASS`   | your SFTP password                                |
| `IONOS_REMOTE_PATH` | your web root, usually `/`                         |
| `IONOS_SFTP_PORT`   | *(optional)* `22` — omit to use the default       |
| `APP_SECRET` | Site application secret used to derive the job key when no separate key is configured |
| `SITE_URL` | Optional site origin, defaults to the live CHB domain |
| `CRON_SECRET`       | *(optional)* only if config.php sets `CRON_SECRET`; the same value |

Secrets are encrypted by GitHub. They are never shown in logs and are not visible
to me or anyone browsing the repo.

### 3. Verify a release

The workflow targets `main`. Select **Actions → Deploy to IONOS → Run workflow** on that branch for a manual release. A green run confirms the public checks and published marker. The current installation requires a deployed marker naming a commit in the branch history. If that marker is missing, verify the web root and recover the last known release ID before publishing.

---

## Daily automation

Keep the daily IONOS task in place. GitHub Actions also checks the site's
completion record at 09:17, 14:17 and 20:17 UTC. If today's run is missing, it starts
the usual jobs in order and checks that the site recorded completion.
Both schedulers use the same database lock and skip a completed UTC day.
At 22:31 UTC a separate read-only audit checks the GitHub schedule, the host check-in and completion. To cover an outage of GitHub itself, set `CRON_HEARTBEAT_URL` in the private server configuration to an independent monitoring service. The host pings it only after a clean run.

**Manage → Status → Daily jobs** shows up to 14 UTC dates, including missed days. Preview today's outstanding work before acting. Only a confirmed failure of database updates or calendar import can be retried individually. The server rechecks the attempt under the daily lock. Older gaps require review in the activity log.

The **Check daily automation** workflow uses the deploy's existing site URL
and job key settings. In Actions, **Run workflow** defaults to checking only.
Untick **Check the heartbeat without starting any jobs** to recover a missed
day. This can send due guest messages and process authorised payments.
Check the CHB activity log for individual failures before intervening.
A completed run with a failing job is recorded as a warning and the workflow
doesn't submit the whole batch again.

In **Manage → Status → Automation**, check the most recent attempt for each job. The start time, duration and result stay in the database for 90 days. A resumed day skips claimed work. An interrupted collection can have taken payment, so reconcile it before sending a reminder. A definite migration failure or an explicitly safe backup failure can retry once in the dispatcher. The daily checks flag failed jobs, including failures in a run that recorded a heartbeat.

## Backup recovery

The first scheduled run each ISO week checks a consistent database snapshot. It verifies the saved bytes and tests restoring bookings, guests, properties and payments into temporary tables scoped to that connection. Missing temporary-table permission leaves the snapshot available and the restore check unconfirmed. The integration suite separately restores a full synthetic dump into a disposable database and compares every table's row count.

Status distinguishes a verified snapshot from a successful restore check and an encrypted copy accepted by the mail service. Acceptance cannot prove inbox delivery. Keep the passphrase separately. Check the backup inbox and download the uploads archive separately. A failed uploads archive can retry without sending the database copy again. The daily workflow flags a missing or stale confirmation after the first recorded backup check.

Once per month the backup process rehearses every table. Deploys can also complete that check without sending anything or moving the weekly marker. MySQL cannot create full-text indexes on temporary InnoDB tables, so the rehearsal checks the data in those tables separately. Use the empty-database integration test for index and schema recovery.

### Optional encrypted storage

The external archive is off by default. In the host's private `config.php`, set `CHB_ARCHIVE_URL` to a dedicated HTTPS WebDAV directory, `CHB_ARCHIVE_TOKEN` to its bearer token and `CHB_ARCHIVE_KEY` to a separate random 32-byte key encoded as 64 hexadecimal characters. Keep the key in an independent recovery store. Keep the site's original configuration available separately to recover private photo and guest data. Choose a provider approved for guest data and configure retention there. Retain blocks for as long as any index needs them.

Each snapshot stores authenticated AES-256-GCM blocks and an encrypted `.index`. Unchanged photos are read back and verified without another upload. An interrupted upload cannot create a valid index for a partial snapshot. Preserve older indexes and their blocks when changing keys.

To rehearse recovery offline, download the chosen index and the blocks to one local folder. With the matching `CHB_ARCHIVE_KEY` in the local environment, run `php .github/scripts/restore-archive.php /path/to/FILE.index /new/recovery-folder`. The tool verifies hashes and writes files to a new private directory. Import the decompressed SQL into an empty recovery database. Run migrations there to recreate change tracking, then check stays, payment totals and private photos before switching the site.

## Database migrations

Each deploy and the daily scheduler run `migrate.php`. The tool records applied files in `schema_migrations` and skips them on later runs. Review a failed migration in the activity log and correct it in a new compatible release. Avoid a manual rerun while a migration may still be running.

## Performance

Status summarises slow requests over seven UTC dates. Thresholds are 500 ms for public data, 800 ms for the public bootstrap and page routes using the shared database connection, and 1,500 ms for selected back-office endpoints. An individual database statement reaching 250 ms also counts. Only aggregate counts and maximum times by route are stored for 30 days.

Owner sync uses transactional triggers when the host allows them. One changed booking refreshes its range of 32 IDs. A missing trigger activates the checksum reader. Status projects storage after at least seven samples. Payments can reuse a report for 30 seconds while its inputs match. Analytics can reuse an aggregate for 60 seconds. The booking and payment write paths always read current data.

### Release checks

Within the app folder run `node run-checks.js`. Focused checks are available via `--only=booking`, `--only=payments` or `--only=calendar`. From the repository root, run `bash .github/scripts/stage-site.sh "Cottage Holidays Blakeney" /tmp/chb-release` followed by `node .github/scripts/test-built-ui.js /tmp/chb-release`. The latter compares phone and desktop screenshots, checks transfer limits and loads each feature. It uses local fixtures.

The release compares SHA-256 hashes with the previous build and uploads changed files. Versioned feature scripts go first. Previous release directories remain available for open pages. Full rollback remains available for the shared PHP web root. The release marker is published after public checks. Review the separate restore and scheduler results even on a successful deploy.

## Notes & troubleshooting

- **First-ever deploy to a brand-new server:** upload `config.php` once by hand
  and install a known build made by `stage-site.sh` including its `.deploy-commit` marker. Later releases can then roll back to that version.
- **Auth failed:** re-check the host (the SFTP host, not the DB host) and that the
  password has no stray spaces. Reset the SFTP password in IONOS if unsure.
- **Files upload to the wrong place:** adjust `IONOS_REMOTE_PATH`.
