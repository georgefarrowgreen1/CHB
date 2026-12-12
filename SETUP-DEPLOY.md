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
completion record at 09:17 and 14:17 UTC. If today's run is missing, it starts
the usual jobs in order and checks that the site recorded completion.
Both schedulers use the same database lock and skip a completed UTC day.
An explicit manual run from the back office still works.

The **Check daily automation** workflow uses the deploy's existing site URL
and job key settings. In Actions, **Run workflow** defaults to checking only.
Untick **Check the heartbeat without starting any jobs** to recover a missed
day. This can send due guest messages and process authorised payments.
Check the CHB activity log for individual failures before intervening.
A completed run with a failing job is recorded as a warning and the workflow
doesn't submit the whole batch again.

In **Manage → Status → Automation**, check the most recent attempt for each job. The start time, duration and result stay in the database for 90 days. A resumed day skips claimed work. An interrupted collection can have taken payment, so reconcile it before sending a reminder. A definite migration failure or an explicitly safe backup failure can retry once in the dispatcher. Both daily checks flag failed jobs, including failures in a run that recorded a heartbeat.

## Backup recovery

The first scheduled run each ISO week checks a consistent database snapshot. It verifies the saved bytes and tests restoring bookings, guests, properties and payments into temporary tables scoped to that connection. Missing temporary-table permission leaves the snapshot available and the restore check unconfirmed. The integration suite separately restores a full synthetic dump into a disposable database and compares every table's row count.

Status distinguishes a verified snapshot from a successful restore check and an encrypted copy accepted by the mail service. Acceptance cannot prove inbox delivery. Keep the passphrase separately. Check the backup inbox and download the uploads archive separately. A failed uploads archive can retry without sending the database copy again. The daily workflow flags a missing or stale confirmation after the first recorded backup check.

## Database migrations

Each deploy and the daily scheduler run `migrate.php`. The tool records applied files in `schema_migrations` and skips them on later runs. Review a failed migration in the activity log and correct it in a new compatible release. Avoid a manual rerun while a migration may still be running.

## Performance

Status summarises slow requests over seven UTC dates. Thresholds are 500 ms for public data, 800 ms for the public bootstrap and page routes using the shared database connection, and 1,500 ms for selected back-office endpoints. An individual database statement reaching 250 ms also counts. Only aggregate counts and maximum times by route are stored for 30 days.

## Notes & troubleshooting

- **First-ever deploy to a brand-new server:** upload `config.php` once by hand
  and install a known build made by `stage-site.sh` including its `.deploy-commit` marker. Later releases can then roll back to that version.
- **Auth failed:** re-check the host (the SFTP host, not the DB host) and that the
  password has no stray spaces. Reset the SFTP password in IONOS if unsure.
- **Files upload to the wrong place:** adjust `IONOS_REMOTE_PATH`.
