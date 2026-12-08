# PM Scheduling System — GitHub to Render deployment

## What this package does

- Includes the latest `pm_schedule_data.json` as a read-only seed; application changes are stored separately in the live data directory.
- During container startup, imports that file into PostgreSQL only if `pm_app_state` is empty.
- Verifies the imported counts for equipment, logs, users, audit logs, auxiliary information, and checklist templates.
- If PostgreSQL already contains application data, the importer skips the seed and does not overwrite it.
- Preserves existing password hashes; deployment does not reset the ADMIN password.
- Keeps uploaded personnel photos on the existing Render persistent disk at `/var/data/pm_user_photos`.
- Runs reminders from 08:00 `Asia/Kolkata` (Ahmedabad time), with a scheduled check every 15 minutes to recover from restarts or send failures until the day’s run succeeds. Check `/var/data/pm-reminders.log` for run results.
- Sends reminders 7 days and 2 days before the due date, then daily from the due date until the PM completion is finalized.
- Uses Brevo API settings from Render environment variables; no API key is included.

## CRITICAL DATA SECURITY WARNING

The bundled JSON contains employee/user records, password hashes, logs, and audit history. **Only use this package with a private GitHub repository that you control.** Do not use a public repository, publish a release, or share the ZIP. Password hashes are not plaintext passwords, but they are still sensitive. GitHub commit history retains the file even if it is deleted in a later commit. If your organization does not permit employee data in GitHub, do not use this GitHub-seed method; use a secure one-time data transfer instead.

## Deploy to your existing Render service

1. Download and extract this ZIP on your computer.
2. Back up the existing Render PostgreSQL database and the `/var/data` persistent disk before deploying. Do not delete or recreate either resource.
3. Confirm your GitHub repository is **private**.
4. Copy the extracted package contents into the root of the existing repository, replacing the matching application/deployment files. Keep unrelated repository files if they are needed by your workflow.
5. Confirm `pm_schedule_data.json` is present in the repository root.
6. Commit and push the files to the same branch connected to your existing Render web service.
7. Render should build and deploy automatically. Do not create a new Render Blueprint from `render.yaml` if you already have a working service and database; keep using your existing resources.
8. In Render, open the web service **Logs**. Look for `Initial JSON-to-PostgreSQL import completed` and the verified record counts. If the logs say PostgreSQL application data already exists and import was skipped, that is intentional protection against overwriting the database.
9. Open the website and test login using your existing credentials. Check equipment, PM logs, users, audit history, auxiliary information, checklist templates, and email settings.


## Machine REST API (read-only)

This version includes a token-protected JSON API for machine information and PM status. It reads the same live application data used by the website (equipment, auxiliary machine details, PM schedule, completion logs, and QA review records). It does not expose user accounts or allow external systems to modify PM records.

### Configure the API token

Set `PM_API_TOKEN` as a secret environment variable on the existing Render web service (Dashboard → your service → Environment). Generate a strong token locally, for example with `openssl rand -hex 32`, and store it only in the server environment and the client application that consumes the API. Do not commit the token to GitHub or place it in a browser-based frontend. The `render.yaml` entry is marked `sync: false` so the token is not stored in this repository.

For local XAMPP development, set `PM_API_TOKEN` in the PHP/Apache environment before restarting Apache. Requests without a valid token receive HTTP 401; if the token is not configured, the API responds with HTTP 503.

### Endpoints

| Method | Endpoint | Description |
|---|---|---|
| `GET` | `/api/machines` | List all machines and their PM status for the selected year |
| `GET` | `/api/machines/{machine_id}` | Get one machine by Machine ID (for example `WMN-001`) |

Add `?year=2026` or `?year=2027` to select a supported PM calendar year. The default is the current supported ISO year.

### Authentication

Send the token in the HTTP Authorization header:

```http
Authorization: Bearer YOUR_PM_API_TOKEN
```

`X-API-Key: YOUR_PM_API_TOKEN` is also accepted. Do not send the token as a URL query parameter.

### Example requests

```bash
curl -H "Authorization: Bearer YOUR_PM_API_TOKEN" \
  "https://YOUR-WEBSITE.example.com/api/machines?year=2026"

curl -H "Authorization: Bearer YOUR_PM_API_TOKEN" \
  "https://YOUR-WEBSITE.example.com/api/machines/WMN-001?year=2026"
```

### Response fields

Each machine contains `machine_id`, `machine_name`, `serial_number`, `category`, `station`, `location`, `model_number`, `status`, `next_due_date`, `status_counts`, and `pm_tasks`. Each scheduled PM task includes its year, ISO work week, frequency, due date, status, completion details, and available QA review details.

Possible task/machine statuses are `CALLBACK`, `QA_APPROVAL`, `QA_RETURNED`, `OVERDUE`, `DUE_TODAY`, `UPCOMING`, `COMPLETED`, and `NO_SCHEDULE`. A machine is `CALLBACK` while a callback submission is pending QA review or has been returned for correction. Callback items are also listed in a dedicated Dashboard section until QA resolves them. A PM is only `COMPLETED` when it exists in the approved/completed PM log; a normal submission still waiting for QA is `QA_APPROVAL`.

### Important deployment notes

- Deploy this update to the existing private repository and existing Render service. Keep the same PostgreSQL database and persistent disk.
- Set `PM_API_TOKEN` in Render before testing the API.
- Use HTTPS and keep the token on a trusted server-to-server client. Never expose it in public JavaScript, a mobile app bundle, or a public repository.
- The API is read-only. It does not provide create, update, delete, or QA approval operations.

## Data protection and JSON backup

- The bundled `pm_schedule_data.json` is not modified by normal application saves. On first local startup, its contents are copied into `pm_data/pm_schedule_data.json`; later changes are saved only to that live file.
- On Render, live data remains on the `/var/data` persistent disk when `PM_DATA_DIR=/var/data` is configured. PostgreSQL remains authoritative when `DATABASE_URL` is configured.
- Administrators can use **Download JSON Backup** in the top navigation to download the complete current dataset, including newly added and edited records. When PostgreSQL is enabled, the download is generated from the current database state.
- Store downloaded backups securely. They contain user records and password hashes.

## Render environment variables

Keep these on the existing web service:

| Variable | Value |
|---|---|
| `DATABASE_URL` | Render PostgreSQL **Internal Database URL** |
| `PM_DATA_DIR` | `/var/data` |
| `PM_TIMEZONE` | `Asia/Kolkata` |
| `BREVO_API_KEY` | Your Brevo API v3 key |
| `BREVO_FROM_EMAIL` | Your verified Brevo sender email |
| `BREVO_FROM_NAME` | `PM Scheduling System` |

Do not put database credentials or Brevo keys in GitHub. Do not add `PM_ADMIN_INITIAL_PASSWORD`; this package preserves the password hashes in the latest JSON.

## After the first successful import

For ongoing security, the preferred next step is to remove the seed JSON from the repository and from Git history (history rewriting is required; a normal delete commit is not enough), after confirming PostgreSQL has the full dataset and taking a backup. The Docker build and bootstrap will then need a small follow-up adjustment so later deploys no longer expect the seed file. Do not remove it before the successful import has been verified and backed up.

## Important limitations

- This is a one-time seed migration into a single JSONB row in PostgreSQL, preserving the application's existing data structure. It is not a normalized relational-table redesign.
- The importer is intentionally non-destructive: it never overwrites an existing PostgreSQL state. If a previous import partially succeeded, inspect the database and logs before trying again.
- A successful import log verifies stored JSON section counts; it does not replace functional testing of every application workflow.
- Keep one Render web-service instance because the app uses one shared application state document and a persistent disk for uploaded photos.
- Verify the Render PostgreSQL plan and expiry/backup policy in the dashboard.

## Procedure PDF folder organization

- New procedure PDFs are stored on the persistent disk under `pm_procedures/<Category>/<Machine Name>/<Model>/<random-id>.pdf`.
- Category, machine name, and model folder names are sanitized for safe filesystem use. The original values remain in the application data/database.
- PDFs uploaded before this update remain accessible in the old flat `pm_procedures` folder. They are not automatically moved or deleted; replacing an older PDF through the application saves the replacement in the new folder structure.
- On Render, the default location is `/var/data/pm_procedures`. Keep the same persistent disk mounted at `/var/data` when deploying updates.
