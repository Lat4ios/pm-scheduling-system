<?php
declare(strict_types=1);
require_once __DIR__ . '/database.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}
if (!pm_db_enabled()) {
    fwrite(STDERR, "ERROR: Set DATABASE_URL before running this importer.\n");
    exit(1);
}
$path = $argv[1] ?? '';
if ($path === '' || !is_file($path) || !is_readable($path)) {
    fwrite(STDERR, "Usage: DATABASE_URL='postgresql://...' php import-json-to-postgres.php /secure/path/backup.json\n");
    exit(1);
}
$raw = file_get_contents($path);
if ($raw === false || $raw === '') throw new RuntimeException('Backup file is empty or unreadable.');
$decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
if (!is_array($decoded) || !isset($decoded['equipment'], $decoded['users'], $decoded['logs'])) {
    throw new RuntimeException('Backup JSON is missing required application sections (equipment, users, logs).');
}
$pdo = pm_db();
$pdo->exec("CREATE TABLE IF NOT EXISTS pm_app_state (
    id SMALLINT PRIMARY KEY CHECK (id = 1), data JSONB NOT NULL,
    revision BIGINT NOT NULL DEFAULT 1, source_sha256 TEXT,
    imported_at TIMESTAMPTZ NOT NULL DEFAULT NOW(), updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
)");
$exists = $pdo->query('SELECT id FROM pm_app_state WHERE id = 1')->fetch();
if ($exists) {
    fwrite(STDERR, "STOP: pm_app_state already contains production data. Nothing was changed. Inspect it before proceeding.\n");
    exit(2);
}
$hash = hash('sha256', $raw);
$normalized = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$pdo->beginTransaction();
try {
    $stmt = $pdo->prepare('INSERT INTO pm_app_state (id, data, revision, source_sha256) VALUES (1, CAST(:data AS JSONB), 1, :hash)');
    $stmt->execute([':data' => $normalized, ':hash' => $hash]);
    $stored = $pdo->query('SELECT data, jsonb_typeof(data) AS data_type FROM pm_app_state WHERE id = 1')->fetch();
    if (!$stored || $stored['data_type'] !== 'object') throw new RuntimeException('Database verification failed: stored JSON is not an object.');
    $check = json_decode((string)$stored['data'], true, 512, JSON_THROW_ON_ERROR);
    $sections = ['equipment', 'logs', 'users', 'audit_logs', 'aux_information', 'checklist_templates'];
    $counts = [];
    foreach ($sections as $section) {
        $sourceCount = is_array($decoded[$section] ?? null) ? count($decoded[$section]) : 0;
        $storedCount = is_array($check[$section] ?? null) ? count($check[$section]) : 0;
        if ($sourceCount !== $storedCount) throw new RuntimeException("Verification failed for {$section}: source={$sourceCount}, stored={$storedCount}");
        $counts[$section] = $storedCount;
    }
    $pdo->commit();
    fwrite(STDOUT, "IMPORT SUCCESS\nSHA-256: {$hash}\nVerified section counts: " . json_encode($counts, JSON_PRETTY_PRINT) . "\n");
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
}
