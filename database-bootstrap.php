<?php
declare(strict_types=1);
require_once __DIR__ . '/database.php';

// Safe deployment bootstrap: create the state table, but NEVER import a seed
// file automatically. Production data must be imported explicitly with
// import-json-to-postgres.php after the target database has been verified.
if (!pm_db_enabled()) {
    fwrite(STDOUT, "DATABASE_URL is not set; keeping local JSON storage.\n");
    exit(0);
}

$pdo = pm_db();
$pdo->exec("CREATE TABLE IF NOT EXISTS pm_app_state (
    id SMALLINT PRIMARY KEY CHECK (id = 1),
    data JSONB NOT NULL,
    revision BIGINT NOT NULL DEFAULT 1,
    source_sha256 TEXT,
    imported_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
)");
fwrite(STDOUT, "PostgreSQL schema is ready. Automatic JSON import is disabled to protect production data.\n");
