# Aiven PostgreSQL migration (PHP/PDO application)

This application connects to PostgreSQL through PHP PDO. It does not require Prisma ORM or an Aiven-specific PHP driver. Use the standard PostgreSQL connection URL supplied by Aiven.

## Data safety first

- Keep Neon running until Aiven has been imported, verified, and tested in production.
- Keep the December 14 production JSON backup outside GitHub. It contains employee records, password hashes, logs, and audit history.
- Do not commit `DATABASE_URL`, passwords, API tokens, production backups, local seed JSON, or employee profile photos.
- This package intentionally excludes the repository's old `pm_schedule_data.json` seed and profile photos. Render's persistent disk and the current database remain the source of production data.
- Container startup creates the PostgreSQL table only. It does not automatically import a JSON file.
- The importer refuses to run if `pm_app_state` already has a row. It will not overwrite existing data.

## 1. Create an Aiven PostgreSQL service

1. Create a PostgreSQL service in the Aiven Console.
2. Wait until its status is Running.
3. Open the service's connection information and copy its PostgreSQL connection URI (usually `postgres://...` or `postgresql://...`).
4. Use the service's SSL-enabled connection string. Aiven connection strings commonly include `sslmode=require`; this application reads that parameter and enables PostgreSQL TLS.
5. Keep the URI private. Do not paste it into source files, GitHub, or support tickets.

Aiven Free has small fixed resource limits, including a 1 GB storage limit and a maximum of 20 connections under the current free offering. Confirm the limits and inactivity behavior shown in your own Aiven Console before relying on it for production.

## 2. Deploy the code to the existing GitHub/Render service

1. Extract this ZIP. Copy the contents of the `pm-scheduling-system-main` folder into the root of the existing GitHub repository.
2. Keep the repository private. Do not add the production backup or the old local seed JSON.
3. Commit and push to the branch already connected to your existing Render service.
4. Keep the existing Render service and persistent disk. Do not create a second service from `render.yaml`.
5. Do not change Render's `DATABASE_URL` yet. The live app should continue using Neon until the Aiven import is verified.

## 3. Import the production JSON backup into Aiven (one time)

Use the December 14 production backup stored securely outside the repository. Run the importer from a trusted computer/server with PHP and the `pdo_pgsql` extension enabled, plus network access to Aiven.

Linux/macOS:

```bash
export DATABASE_URL='postgresql://YOUR_AIVEN_CONNECTION_URI'
php import-json-to-postgres.php /secure/path/pm_schedule_backup_2026-12-14_153029.json
```

Windows PowerShell:

```powershell
$env:DATABASE_URL = 'postgresql://YOUR_AIVEN_CONNECTION_URI'
php .\import-json-to-postgres.php 'C:\secure\pm_schedule_backup_2026-12-14_153029.json'
```

Replace the example URL with the full URI copied from Aiven. Do not share it. The importer creates `pm_app_state` if needed, inserts the JSON as one JSONB row, and verifies counts for equipment, logs, users, audit logs, auxiliary information, and checklist templates. It exits without changing anything if the destination already contains `id = 1`.

If your computer does not have PHP `pdo_pgsql`, stop and ask for help setting it up before importing. Do not create a public web upload endpoint for the backup.

## 4. Verify the Aiven database

Run this SQL in Aiven's query tool or a PostgreSQL client:

```sql
SELECT id, revision, jsonb_typeof(data) AS data_type,
       jsonb_array_length(data->'equipment') AS equipment_count,
       jsonb_array_length(data->'logs') AS log_count,
       jsonb_array_length(data->'users') AS user_count
FROM pm_app_state WHERE id = 1;
```

Compare these counts and the importer's other verified section counts with the source backup. Also test application login and key workflows against a staging deployment if possible.

## 5. Switch Render only after verification

1. Open the existing Render web service → Environment.
2. Change only `DATABASE_URL` to the Aiven PostgreSQL connection URI. Include the SSL query parameter supplied by Aiven (normally `sslmode=require`).
3. Keep existing variables such as `PM_DATA_DIR`, `PM_TIMEZONE`, `BREVO_API_KEY`, `BREVO_FROM_EMAIL`, and `BREVO_FROM_NAME`.
4. Save and deploy/restart.
5. Check Render logs for `PostgreSQL schema is ready` and test login, dashboard, equipment, PM logs, QA workflows, reports, JSON backup download, and reminder processing.
6. Keep Neon intact until Aiven has operated correctly and you have downloaded a fresh backup from Aiven.

## 6. Connections and capacity

Aiven Free has a maximum of 20 connections under its current free offering. PHP/Apache may create multiple concurrent connections during busy periods. Monitor connection usage and errors. Do not assume the free tier is suitable for 50 simultaneous users just because the monthly employee count is 50. Test realistic concurrent use before switching production.

The application stores its state in one `pm_app_state` JSONB row. Changing providers does not normalize this structure or reduce full-state reads/writes. The JSON backup contains metadata/storage keys for procedures and manuals, but not the actual PDFs. Keep the existing Cloudflare R2 bucket and Render persistent disk; verify those files independently.

## Rollback

If the Aiven deployment fails, restore the previous `DATABASE_URL` in Render to Neon. Avoid allowing users to write to both databases. Do not delete Neon until migration is accepted.
