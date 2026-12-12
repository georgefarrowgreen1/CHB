# Auto-deploy to IONOS (GitHub Actions)

Once this is set up, **every push to the `main` branch automatically uploads the
site to your IONOS web space over SFTP.** No more dragging files in File Manager.

The workflow uses `.github/scripts/stage-site.sh` to prepare the application. It renames `htaccess.txt` to `.htaccess` and excludes the local `config.php`, setup tools, tests and development files. SQL migrations are included for `migrate.php`.

The site serves requests during an upload. The workflow sends shared PHP libraries first, then `db.php`, then mirrors the whole staged site. Keep shared helpers compatible with the previous routes during that window. A second full mirror retries any missing files. Neither pass deletes remote-only files such as uploaded photos.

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
| `CRON_SECRET`       | *(optional)* only if config.php sets `CRON_SECRET`; the same value |

Secrets are encrypted by GitHub. They are never shown in logs and are not visible
to me or anyone browsing the repo.

### 3. Get the workflow onto `main`
The workflow only runs from the default branch, so merge the branch it was added on
into `main` (open a PR from `claude/codebase-visibility-hmc5bc` → `main` and merge).

### 4. Test it
- Go to the **Actions** tab → **Deploy to IONOS** → **Run workflow** to trigger a
  manual run, or just push any change to `main`.
- Watch the run. A green tick means the files uploaded. Load your site to confirm.

From then on: **deploying = merging to `main`.**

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

## Database migrations (migrate.php)

The deploy uploads files, but it can't change your **database** schema. When a
change needs new tables/columns, run the migration tool once after deploying:

- **Visit** `https://<yoursite>/migrate.php` while logged in as admin, **or** set up
  a cron job at `https://<yoursite>/migrate.php?cron=JOB_KEY` (the job key from the
  daily jobs' address Manage → Status shows; never `APP_SECRET`, which the server
  would write into its access log). The daily `cron.php` job already runs it.
- It applies any `migration-*.sql` not yet run, records them in a
  `schema_migrations` table, and is safe to re-run (already-applied changes are
  skipped).
- **First time only**, if you've already imported those migrations by hand in
  phpMyAdmin, visit `https://<yoursite>/migrate.php?baseline=1` (as admin) once to
  mark them all as applied without re-running them.

The `.sql` files are shipped to the server for this tool, but they can't be
downloaded — `.htaccess` denies serving `*.sql`.

## Notes & troubleshooting

- **First-ever deploy to a brand-new server:** upload `config.php` once by hand
  (the workflow intentionally never touches it), then run the workflow for the rest.
- **Auth failed:** re-check the host (the SFTP host, not the DB host) and that the
  password has no stray spaces. Reset the SFTP password in IONOS if unsure.
- **Files upload to the wrong place:** adjust `IONOS_REMOTE_PATH`.
- **Want to deploy from a different branch:** change `branches: [ main ]` in
  `.github/workflows/deploy.yml`.
- **IONOS only offers FTP/FTPS on your plan, not SFTP:** tell me and I'll switch
  the upload step to FTPS.
