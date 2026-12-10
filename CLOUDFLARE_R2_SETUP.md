# Cloudflare R2 setup for PM procedure PDFs

New procedure PDFs are stored in a private Cloudflare R2 bucket. Render continues to host the PHP application and database.

## 1. Create the R2 bucket
1. Sign in to Cloudflare and open **R2 Object Storage**.
2. Create a private bucket, for example `pm-procedures`. Do not enable public access.
3. Create an R2 API token with **Object Read & Write** permission scoped to this bucket.
4. Copy the Access Key ID and Secret Access Key when shown. The secret is shown only once.
5. Copy your Cloudflare Account ID.

## 2. Add Render environment variables
In Render → your web service → Environment, add:

- `R2_ACCOUNT_ID` = your Cloudflare account ID
- `R2_ACCESS_KEY_ID` = the R2 token access key ID
- `R2_SECRET_ACCESS_KEY` = the R2 token secret access key
- `R2_BUCKET` = the exact bucket name (for example `pm-procedures`)

Do not put these secrets in GitHub or commit them to the repository. Leave the bucket private. No public bucket URL is needed because PHP reads files through authenticated R2 API calls.

## 3. Deploy
Commit and push the updated project. The Docker build installs the AWS PHP SDK and the app will use R2 for new PDF uploads. If R2 is not configured, new procedure uploads are blocked with a clear error instead of silently saving to Render's temporary filesystem. Existing local PDFs remain readable only while their old files still exist on the Render instance; they are not automatically migrated by this deployment.

## 4. Existing PDF migration
Before deploying, download/backup all existing procedure PDFs while they are still accessible. They must then be uploaded to the R2 bucket and their procedure records updated with the corresponding `storage_key` (`pm-procedures/<32-character-file-name>.pdf`). Do not delete the old files until you have verified the R2 copies.

## Notes
- R2 bucket is private; application login/access checks remain in force.
- New object keys are stored as `pm-procedures/<random-32-hex>.pdf`.
- Individual View and Download links continue to use the existing application routes.
- The configured application upload limit remains 10 MB.
