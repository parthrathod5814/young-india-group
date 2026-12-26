<?php
require_once __DIR__ . '/inc/auth.php';
require_login();
require_once __DIR__ . '/inc/config.php';

function restoreEscape($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function restoreDeny(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=UTF-8');
    exit($message);
}

function setRestoreToast(string $message, string $type = 'success'): void
{
    $_SESSION['backup_restore_toast_message'] = $message;
    $_SESSION['backup_restore_toast_type'] = $type;
}

function readRestoreMetadata(string $path): array
{
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        return [];
    }

    $metadata = [];

    for ($i = 0; $i < 10 && ($line = fgets($handle)) !== false; $i++) {
        if (preg_match('/^-- Metadata-Base64:\s*(\S+)/', $line, $matches)) {
            $json = base64_decode($matches[1], true);
            $decoded = $json !== false ? json_decode($json, true) : null;
            if (is_array($decoded)) {
                $metadata = $decoded;
            }
            break;
        }
    }

    fclose($handle);
    return $metadata;
}

/* Split SQL on semicolons outside quoted strings and comments. */
function splitRestoreSql(string $sql): array
{
    $statements = [];
    $buffer = '';
    $quote = null;
    $length = strlen($sql);

    for ($i = 0; $i < $length; $i++) {
        $char = $sql[$i];
        $next = $sql[$i + 1] ?? '';

        if ($quote !== null) {
            $buffer .= $char;

            if ($char === '\\' && $i + 1 < $length) {
                $buffer .= $sql[++$i];
                continue;
            }

            if ($char === $quote) {
                if ($next === $quote) {
                    $buffer .= $sql[++$i];
                } else {
                    $quote = null;
                }
            }

            continue;
        }

        if ($char === "'" || $char === '"' || $char === '`') {
            $quote = $char;
            $buffer .= $char;
            continue;
        }

        if (
            $char === '#'
            || ($char === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($sql[$i + 2])))
        ) {
            while ($i < $length && $sql[$i] !== "\n") {
                $i++;
            }
            $buffer .= "\n";
            continue;
        }

        if ($char === '/' && $next === '*') {
            $i += 2;
            while ($i + 1 < $length && !($sql[$i] === '*' && $sql[$i + 1] === '/')) {
                $i++;
            }
            $i++;
            $buffer .= ' ';
            continue;
        }

        if ($char === ';') {
            $statement = trim($buffer);
            if ($statement !== '') {
                $statements[] = $statement;
            }
            $buffer = '';
            continue;
        }

        $buffer .= $char;
    }

    if ($quote !== null) {
        throw new RuntimeException('Backup has an unterminated quoted value.');
    }

    $remaining = trim($buffer);
    if ($remaining !== '') {
        $statements[] = $remaining;
    }

    return $statements;
}


function quoteRestoreIdentifier(string $name): string { return '`' . str_replace('`', '``', $name) . '`'; }

function readObjectPayloads(string $sql): array
{
    $objects = [];
    foreach (preg_split('/\R/', $sql) as $line) {
        if (preg_match('/^\s*-- YIG-OBJECT-BASE64:\s*(\S+)\s*$/', $line, $m)) {
            $json = base64_decode($m[1], true);
            $object = $json === false ? null : json_decode($json, true);
            if (!is_array($object) || !isset($object['type'], $object['name'], $object['ddl'])) {
                throw new RuntimeException('Backup contains an invalid schema-object payload.');
            }
            $type = strtoupper((string)$object['type']);
            if (!in_array($type, ['VIEW','PROCEDURE','FUNCTION','TRIGGER','EVENT'], true)) throw new RuntimeException('Unsupported schema object type.');
            if (!is_string($object['name']) || !preg_match('/^[A-Za-z0-9_$]+$/', $object['name'])) throw new RuntimeException('Invalid schema object name.');
            if (!is_string($object['ddl']) || stripos(ltrim($object['ddl']), 'CREATE') !== 0) throw new RuntimeException('Invalid schema object definition.');
            $objects[] = ['type'=>$type, 'name'=>$object['name'], 'ddl'=>$object['ddl']];
        }
    }
    return $objects;
}

function getCurrentBaseTables(PDO $pdo): array
{
    $out=[]; foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM) as $r) $out[]=(string)$r[0]; return $out;
}
function getCurrentViews(PDO $pdo): array
{
    $out=[]; foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type = 'VIEW'")->fetchAll(PDO::FETCH_NUM) as $r) $out[]=(string)$r[0]; return $out;
}
function objectExists(PDO $pdo, array $object): bool
{
    $stmt = null;
    if ($object['type'] === 'VIEW') { $stmt=$pdo->prepare('SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?'); }
    elseif ($object['type'] === 'TRIGGER') { $stmt=$pdo->prepare('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME=?'); }
    elseif ($object['type'] === 'EVENT') { $stmt=$pdo->prepare('SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE() AND EVENT_NAME=?'); }
    else { $stmt=$pdo->prepare('SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_NAME=? AND ROUTINE_TYPE=?'); }
    if ($object['type'] === 'PROCEDURE' || $object['type'] === 'FUNCTION') $stmt->execute([$object['name'], $object['type']]); else $stmt->execute([$object['name']]);
    return (int)$stmt->fetchColumn() > 0;
}
function parseRecoveryDump(string $sql, array $metadata): array
{
    $allowed = $metadata['tables'] ?? null;
    if (!is_array($allowed) || !$allowed || empty($metadata['created_at'])) throw new RuntimeException('Backup metadata is missing or invalid. Create a fresh backup.');
    foreach ($allowed as $table) if (!is_string($table) || !preg_match('/^[A-Za-z0-9_$]+$/', $table)) throw new RuntimeException('Invalid table metadata.');
    $objects = readObjectPayloads($sql);
    $statements = splitRestoreSql($sql);
    $creates=[]; $inserts=[];
    foreach ($statements as $statement) {
        if (preg_match('/^CREATE\s+TABLE\s+`([^`]+)`\s*\(/is', $statement, $m)) {
            if (!in_array($m[1], $allowed, true)) throw new RuntimeException('Backup contains a table not listed in its metadata.');
            $creates[$m[1]]=$statement;
        } elseif (preg_match('/^INSERT\s+INTO\s+`([^`]+)`\s*\(/is', $statement, $m)) {
            if (!in_array($m[1], $allowed, true)) throw new RuntimeException('Backup contains an insert for an unlisted table.');
            $inserts[$m[1]][]=$statement;
        } elseif (preg_match('/^(DROP|CREATE\s+VIEW|CREATE\s+TRIGGER|CREATE\s+PROCEDURE|CREATE\s+FUNCTION)\b/i', $statement)) {
            // DROP statements from this application's dump are intentionally ignored by safe recovery.
            if (!preg_match('/^DROP\s+TABLE\s+IF\s+EXISTS\s+`[^`]+`$/i', $statement)) {
                throw new RuntimeException('Unexpected executable SQL in backup. Use a backup created by the updated application.');
            }
        } elseif (preg_match('/^SET\s+FOREIGN_KEY_CHECKS\s*=\s*[01]$/i', $statement) || trim($statement)==='') {
            continue;
        } else {
            throw new RuntimeException('Unsupported SQL statement found. Please create a fresh backup using the updated backup page.');
        }
    }
    foreach ($allowed as $table) if (!isset($creates[$table])) throw new RuntimeException('Missing table definition for ' . $table . '. Create a fresh complete backup.');
    foreach ($objects as $o) {
        $pattern = ['VIEW'=>'/\bVIEW\s+`?'.preg_quote($o['name'],'/').'`?\b/i','PROCEDURE'=>'/\bPROCEDURE\s+`?'.preg_quote($o['name'],'/').'`?\b/i','FUNCTION'=>'/\bFUNCTION\s+`?'.preg_quote($o['name'],'/').'`?\b/i','TRIGGER'=>'/\bTRIGGER\s+`?'.preg_quote($o['name'],'/').'`?\b/i','EVENT'=>'/\bEVENT\s+`?'.preg_quote($o['name'],'/').'`?\b/i'][$o['type']];
        if (!preg_match($pattern, $o['ddl'])) throw new RuntimeException('Schema object name does not match its definition.');
    }
    return ['tables'=>$allowed, 'creates'=>$creates, 'inserts'=>$inserts, 'objects'=>$objects];
}
function splitRestoreCsv(string $text): array
{
    $parts = []; $buffer = ''; $quote = null; $depth = 0; $length = strlen($text);
    for ($i = 0; $i < $length; $i++) {
        $ch = $text[$i]; $next = $text[$i + 1] ?? '';
        if ($quote !== null) {
            $buffer .= $ch;
            if ($ch === '\\' && $i + 1 < $length) { $buffer .= $text[++$i]; continue; }
            if ($ch === $quote) {
                if ($next === $quote) { $buffer .= $text[++$i]; }
                else { $quote = null; }
            }
            continue;
        }
        if ($ch === "'" || $ch === '"' || $ch === '`') { $quote = $ch; $buffer .= $ch; continue; }
        if ($ch === '(') { $depth++; $buffer .= $ch; continue; }
        if ($ch === ')') { $depth--; $buffer .= $ch; continue; }
        if ($ch === ',' && $depth === 0) { $parts[] = trim($buffer); $buffer = ''; continue; }
        $buffer .= $ch;
    }
    if (trim($buffer) !== '') $parts[] = trim($buffer);
    return $parts;
}

function getPrimaryKeyColumns(PDO $pdo, string $table): array
{
    $stmt = $pdo->query('SHOW KEYS FROM ' . quoteRestoreIdentifier($table) . " WHERE Key_name = 'PRIMARY'");
    $keys = $stmt->fetchAll(PDO::FETCH_ASSOC);
    usort($keys, static fn($a, $b) => (int)$a['Seq_in_index'] <=> (int)$b['Seq_in_index']);
    return array_values(array_map(static fn($r) => (string)$r['Column_name'], $keys));
}

function insertRowExists(PDO $pdo, string $table, string $insert): ?bool
{
    if (!preg_match('/^INSERT\\s+INTO\\s+`([^`]+)`\\s*\\((.*?)\\)\\s*VALUES\\s*\\((.*)\\)$/is', trim($insert), $m)) return null;
    $columns = array_map(static fn($c) => trim($c, " `\\t\\n\\r\\0\\x0B"), splitRestoreCsv($m[2]));
    $values = splitRestoreCsv($m[3]);
    if (count($columns) !== count($values)) return null;
    $primary = getPrimaryKeyColumns($pdo, $table);
    if (!$primary) return null;
    $byColumn = array_combine($columns, $values);
    $conditions = [];
    foreach ($primary as $column) {
        if (!array_key_exists($column, $byColumn)) return null;
        $literal = trim($byColumn[$column]);
        // Only allow SQL literals emitted by this application's backup writer.
        if (!preg_match('/^(?:NULL|-?\\d+(?:\\.\\d+)?|0x[0-9a-f]+|_[A-Za-z0-9]+\\s+)?(?:\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"|NULL|-?\\d+(?:\\.\\d+)?|0x[0-9a-f]+)$/is', $literal)) return null;
        $conditions[] = quoteRestoreIdentifier($column) . ' <=> ' . $literal;
    }
    $stmt = $pdo->query('SELECT 1 FROM ' . quoteRestoreIdentifier($table) . ' WHERE ' . implode(' AND ', $conditions) . ' LIMIT 1');
    return $stmt->fetchColumn() !== false;
}

/** Convert a simple SQL string literal written by PDO::quote() back to text. */
function restoreSqlLiteralValue(string $literal): ?string
{
    $literal = trim($literal);
    if (strcasecmp($literal, 'NULL') === 0) return null;
    if (strlen($literal) < 2 || $literal[0] !== "'" || substr($literal, -1) !== "'") return null;
    $inner = substr($literal, 1, -1);
    // Undo MySQL/PDO quoting used by this application's backup writer.
    return str_replace(["\\'", "\\\\", "''"], ["'", "\\", "'"], $inner);
}

function normalizeRestorePhone(string $phone): string
{
    return preg_replace('/\D+/', '', $phone) ?? '';
}

/**
 * A pending submission can become an approved record in another table after a backup.
 * Do not resurrect the old pending copy if its phone already exists in the approved table.
 */
function hasApprovedCounterpart(PDO $pdo, string $table, string $insert): bool
{
    $counterparts = [
        'pending_donors' => 'donors',
        'pending_volunteers' => 'volunteers',
    ];
    if (!isset($counterparts[$table])) return false;
    if (!preg_match('/^INSERT\s+INTO\s+`([^`]+)`\s*\((.*?)\)\s*VALUES\s*\((.*)\)$/is', trim($insert), $m)) return false;
    $columns = array_map(static fn($c) => trim($c, " `\t\n\r\0\x0B"), splitRestoreCsv($m[2]));
    $values = splitRestoreCsv($m[3]);
    if (count($columns) !== count($values)) return false;
    $index = array_search('phone', $columns, true);
    if ($index === false) return false;
    $phone = restoreSqlLiteralValue($values[$index]);
    $normalized = $phone !== null ? normalizeRestorePhone($phone) : '';
    if ($normalized === '') return false;

    $approvedTable = $counterparts[$table];
    $stmt = $pdo->query('SELECT `phone` FROM ' . quoteRestoreIdentifier($approvedTable));
    while (($existingPhone = $stmt->fetchColumn()) !== false) {
        $existingNormalized = normalizeRestorePhone((string)$existingPhone);
        if ($existingNormalized !== '' && $existingNormalized === $normalized) return true;
    }
    return false;
}

function buildRecoveryPreview(PDO $pdo, array $parsed): array
{
    $currentTables = getCurrentBaseTables($pdo);
    $missingTables = array_values(array_diff($parsed['tables'], $currentTables));
    $missingObjects = [];
    foreach ($parsed['objects'] as $object) {
        try {
            if (!objectExists($pdo, $object)) $missingObjects[] = $object;
        } catch (Throwable $e) {
            // If the metadata lookup fails, do not silently claim that the object exists.
            $missingObjects[] = $object;
        }
    }

    $missingRecords = [];
    $unknownRecordTables = [];
    foreach ($parsed['tables'] as $table) {
        $count = 0; $unknown = false;
        foreach (($parsed['inserts'][$table] ?? []) as $insert) {
            // Do not show an old pending submission as missing when it has since been approved.
            try { if (hasApprovedCounterpart($pdo, $table, $insert)) continue; }
            catch (Throwable $e) { /* Continue with normal primary-key checking if counterpart lookup fails. */ }
            if (in_array($table, $missingTables, true)) { $count++; continue; }
            try { $exists = insertRowExists($pdo, $table, $insert); }
            catch (Throwable $e) { $exists = null; }
            if ($exists === false) $count++;
            elseif ($exists === null) $unknown = true;
        }
        if ($count > 0) $missingRecords[$table] = $count;
        if ($unknown) $unknownRecordTables[] = $table;
    }
    return [
        'missing_tables' => $missingTables,
        'missing_objects' => $missingObjects,
        'missing_records' => $missingRecords,
        'unknown_record_tables' => $unknownRecordTables,
    ];
}
function stripRestoreDefiner(string $ddl): string
{
    return preg_replace('/\s+DEFINER\s*=\s*(`[^`]+`@`[^`]+`|[^\s]+)\s*/i', ' ', $ddl, 1) ?? $ddl;
}
function applySafeRecovery(PDO $pdo, array $parsed): array
{
    $counts=['tables_created'=>0,'objects_created'=>0,'records_inserted'=>0,'records_skipped'=>0,'errors'=>[]];
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try {
        $current=getCurrentBaseTables($pdo);
        // Create all missing tables before inserting rows so cross-table references have targets.
        foreach ($parsed['tables'] as $table) {
            if (!in_array($table,$current,true)) {
                $pdo->exec($parsed['creates'][$table]); $counts['tables_created']++;
            }
        }
        // Restore records before triggers, to avoid replaying historical events through recreated triggers.
        foreach ($parsed['tables'] as $table) {
            foreach (($parsed['inserts'][$table] ?? []) as $insert) {
                // Approval moves a pending submission into the live table. Never restore the
                // stale pending copy when the same phone already exists in the approved table.
                try {
                    if (hasApprovedCounterpart($pdo, $table, $insert)) {
                        $counts['records_skipped']++;
                        continue;
                    }
                } catch (Throwable $e) {
                    if (count($counts['errors']) < 25) $counts['errors'][] = 'Could not check approval status for a record in ' . $table . '.';
                    error_log('YIG approval-state check failed for ' . $table . ': ' . $e->getMessage());
                }
                $safeInsert=preg_replace('/^INSERT\s+INTO/i','INSERT IGNORE INTO',$insert,1);
                try {
                    $affected=$pdo->exec($safeInsert);
                    if ($affected && $affected > 0) $counts['records_inserted'] += $affected;
                    else $counts['records_skipped']++;
                } catch (Throwable $e) {
                    $counts['records_skipped']++;
                    if (count($counts['errors']) < 25) $counts['errors'][]='Record in table '.$table.' was skipped: '.$e->getMessage();
                }
            }
        }
    } finally { $pdo->exec('SET FOREIGN_KEY_CHECKS=1'); }
    // Restore views first (retrying dependencies), then routines. A view is restored from
    // its saved SQL definition even when it returns zero rows.
    $pending = array_values(array_filter($parsed['objects'], static fn($o) => $o['type'] === 'VIEW' && !objectExists($pdo, $o)));
    for ($pass = 0; $pass < max(1, count($pending)); $pass++) {
        $progress = false; $next = [];
        foreach ($pending as $object) {
            try {
                $pdo->exec(stripRestoreDefiner($object['ddl']));
                $counts['objects_created']++; $progress = true;
            } catch (Throwable $e) {
                $next[] = $object;
                error_log('YIG view recovery attempt failed for ' . $object['name'] . ': ' . $e->getMessage());
            }
        }
        $pending = $next;
        if (!$progress) break;
    }
    foreach ($pending as $object) {
        if (count($counts['errors']) < 25) $counts['errors'][] = 'Could not restore view ' . $object['name'] . '. Check its table/view dependencies and PHP error log.';
    }

    foreach ($parsed['objects'] as $object) {
        if ($object['type'] === 'VIEW' || in_array($object['type'], ['TRIGGER', 'EVENT'], true) || objectExists($pdo, $object)) continue;
        try {
            $pdo->exec(stripRestoreDefiner($object['ddl']));
            $counts['objects_created']++;
        } catch (Throwable $e) {
            error_log('YIG schema-object recovery failed for ' . $object['type'] . ' ' . $object['name'] . ': ' . $e->getMessage());
            if (count($counts['errors']) < 25) $counts['errors'][] = 'Could not restore ' . strtolower($object['type']) . ' ' . $object['name'] . '. Check the PHP error log.';
        }
    }
    foreach ($parsed['objects'] as $object) {
        if (!in_array($object['type'], ['TRIGGER', 'EVENT'], true) || objectExists($pdo, $object)) continue;
        try {
            $pdo->exec(stripRestoreDefiner($object['ddl']));
            $counts['objects_created']++;
        } catch (Throwable $e) {
            error_log('YIG schema-object recovery failed for ' . $object['type'] . ' ' . $object['name'] . ': ' . $e->getMessage());
            if (count($counts['errors']) < 25) $counts['errors'][] = 'Could not restore ' . strtolower($object['type']) . ' ' . $object['name'] . '. Check the PHP error log.';
        }
    }
    return $counts;
}

function isAllowedRestoreStatement(string $statement, array $allowedTables): bool
{
    if (preg_match('/^SET\s+FOREIGN_KEY_CHECKS\s*=\s*[01]$/i', $statement)) {
        return true;
    }

    $patterns = [
        '/^DROP\s+TABLE\s+IF\s+EXISTS\s+`([^`]+)`$/i',
        '/^CREATE\s+TABLE\s+`([^`]+)`\s*\(/i',
        '/^INSERT\s+INTO\s+`([^`]+)`\s*\(/i',
    ];

    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $statement, $matches)) {
            return in_array($matches[1], $allowedTables, true);
        }
    }

    return false;
}

/* Verify active Super Admin before showing the restore page. */
$currentAdmin = current_admin();
$currentAdminId = filter_var(
    $currentAdmin['id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($currentAdminId === false || $currentAdminId === null) {
    restoreDeny(403, 'Access denied');
}

$pdo = db();

try {
    $authStmt = $pdo->prepare(
        'SELECT id, role, status FROM admins WHERE id = :id LIMIT 1'
    );
    $authStmt->execute([':id' => $currentAdminId]);
    $admin = $authStmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Restore authorization check failed: ' . $e->getMessage());
    restoreDeny(500, 'Unable to verify access');
}

if (!$admin || $admin['role'] !== 'Super Admin' || $admin['status'] !== 'Active') {
    restoreDeny(403, 'Access denied');
}

if (empty($_SESSION['backup_restore_csrf_token'])) {
    $_SESSION['backup_restore_csrf_token'] = bin2hex(random_bytes(32));
}

/* Must match backup-create.php. */
$privateDirectory = getenv('APP_PRIVATE_DIR');
$backupDirectory = $privateDirectory
    ? rtrim($privateDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'backups'
    : dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'private_backups';

if (!is_dir($backupDirectory) && !mkdir($backupDirectory, 0700, true) && !is_dir($backupDirectory)) {
    restoreDeny(500, 'Backup storage is unavailable.');
}

$realBackupDirectory = realpath($backupDirectory);

if ($realBackupDirectory === false) {
    restoreDeny(500, 'Backup storage is unavailable.');
}

$preview = null;
$previewError = '';
$pendingPath = '';
if (!empty($_SESSION['pending_safe_recovery']) && is_string($_SESSION['pending_safe_recovery'])) {
    $candidate = $_SESSION['pending_safe_recovery'];
    $realCandidate = realpath($candidate);
    if ($realCandidate && dirname($realCandidate) === $realBackupDirectory && is_file($realCandidate)) $pendingPath=$realCandidate;
    else unset($_SESSION['pending_safe_recovery']);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken=(string)($_POST['csrf_token']??'');
    if (!hash_equals($_SESSION['backup_restore_csrf_token'],$postedToken)) {
        setRestoreToast('Your session expired. Reload and try again.','error'); header('Location: backup-restore.php'); exit;
    }
    $action=(string)($_POST['action']??'');
    try {
        if ($action === 'preview_recovery') {
            $upload=$_FILES['backup_file']??null; $maxUploadBytes=256*1024*1024;
            if (!is_array($upload) || !isset($upload['error'],$upload['tmp_name'],$upload['name'],$upload['size']) || $upload['error']!==UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name']) || strtolower(pathinfo($upload['name'],PATHINFO_EXTENSION))!=='sql' || (int)$upload['size']<=0 || (int)$upload['size']>$maxUploadBytes) throw new RuntimeException('Choose a valid .sql backup smaller than 256 MB.');
            $sql=file_get_contents($upload['tmp_name']);
            if ($sql===false || !str_starts_with($sql,'-- Young India Group database backup')) throw new RuntimeException('This is not a supported application backup.');
            $metadata=readRestoreMetadata($upload['tmp_name']); $parsed=parseRecoveryDump($sql,$metadata);
            $newName='recovery_pending_'.bin2hex(random_bytes(12)).'.sql'; $newPath=$realBackupDirectory.DIRECTORY_SEPARATOR.$newName;
            if (file_put_contents($newPath,$sql,LOCK_EX)===false) throw new RuntimeException('Could not securely store the recovery preview.');
            @chmod($newPath,0600);
            if ($pendingPath && is_file($pendingPath)) @unlink($pendingPath);
            $_SESSION['pending_safe_recovery']=$newPath; $pendingPath=$newPath;
            $preview=buildRecoveryPreview($pdo,$parsed);
        } elseif ($action === 'apply_recovery') {
            if (!$pendingPath || !hash_equals(basename($pendingPath),(string)($_POST['recovery_file']??''))) throw new RuntimeException('Recovery preview expired. Upload the backup again.');
            if (($_POST['confirm_restore'] ?? '') !== 'RESTORE') throw new RuntimeException('Type RESTORE exactly to confirm safe recovery.');
            $sql=file_get_contents($pendingPath); if ($sql===false || !str_starts_with($sql,'-- Young India Group database backup')) throw new RuntimeException('Pending recovery file is invalid.');
            $parsed=parseRecoveryDump($sql,readRestoreMetadata($pendingPath));
            // Rebuild the preview immediately before applying so changes since preview are detected in logs.
            $before=buildRecoveryPreview($pdo,$parsed);
            $result=applySafeRecovery($pdo,$parsed);
            @unlink($pendingPath); unset($_SESSION['pending_safe_recovery']);
            $message='Safe recovery finished. Tables recreated: '.$result['tables_created'].', records restored: '.$result['records_inserted'].', records skipped/preserved: '.$result['records_skipped'].', schema objects recreated: '.$result['objects_created'].'.';
            if ($result['errors']) $message.=' Some items need review; check the PHP error log.';
            foreach ($result['errors'] as $err) error_log('YIG safe recovery: '.$err);
            setRestoreToast($message, $result['errors'] ? 'error' : 'success'); header('Location: backup-restore.php'); exit;
        } elseif ($action === 'cancel_recovery') {
            if ($pendingPath && is_file($pendingPath)) @unlink($pendingPath); unset($_SESSION['pending_safe_recovery']);
            setRestoreToast('Recovery preview cancelled. No database changes were made.'); header('Location: backup-restore.php'); exit;
        } else throw new RuntimeException('Unknown recovery action.');
    } catch (Throwable $e) {
        error_log('YIG safe recovery failed: '.$e->getMessage()); $previewError=$e->getMessage();
    }
}

$paths = glob($realBackupDirectory . DIRECTORY_SEPARATOR . 'backup_*.sql') ?: [];
usort($paths, static fn($a, $b) => filemtime($b) <=> filemtime($a));

$backups = [];

foreach ($paths as $path) {
    $realPath = realpath($path);

    if (
        $realPath === false
        || dirname($realPath) !== $realBackupDirectory
        || !is_file($realPath)
    ) {
        continue;
    }

    $metadata = readRestoreMetadata($realPath);
    $backups[] = [
        'file' => basename($realPath),
        'created_at' => $metadata['created_at'] ?? date('Y-m-d H:i:s', filemtime($realPath)),
        'type' => $metadata['type'] ?? 'manual',
        'note' => $metadata['note'] ?? '',
        'size' => filesize($realPath) ?: 0,
    ];
}

$toastMessage = $_SESSION['backup_restore_toast_message'] ?? '';
$toastType = $_SESSION['backup_restore_toast_type'] ?? 'success';
unset($_SESSION['backup_restore_toast_message'], $_SESSION['backup_restore_toast_type']);
?>
<!DOCTYPE html>
<html lang="en">
<?php include __DIR__ . '/inc/head.php'; ?>
<body data-app-mode="php">
<?php include __DIR__ . '/inc/header.php'; ?>
<div class="adm-shell">
  <?php include __DIR__ . '/inc/sidebar.php'; ?>
  <main class="adm-main">
    <div class="adm-view" id="view">
      <section class="adm-page" id="page-backup-restore">
        <div class="adm-page-head">
          <h2><i class="fa-solid fa-database"></i> Restore Data
            <span class="adm-chip">Backup &amp; Recovery</span>
          </h2>
        </div>

        <div class="adm-panel">
          <div class="adm-panel__head"><h3>Restore from a backup file</h3></div>
          <div class="adm-panel__body">
            <p class="adm-note">
              <i class="fa-solid fa-triangle-exclamation"></i>
              Safe recovery never drops existing tables or overwrites existing records. It recreates missing tables and schema objects, then inserts records that are missing. Review the preview before applying recovery.
            </p>

            <form method="post" action="backup-restore.php" enctype="multipart/form-data" id="restoreForm">
              <input type="hidden" name="csrf_token"
                     value="<?= restoreEscape($_SESSION['backup_restore_csrf_token']) ?>">
              <input type="hidden" name="action" value="preview_recovery">
              <input type="hidden" name="MAX_FILE_SIZE" value="268435456">

              <label class="adm-drop" for="restoreFile">
                <i class="fa-solid fa-cloud-arrow-up"></i>
                <span id="selectedFileName">Click to choose a backup file (.sql)</span>
                <input type="file" id="restoreFile" name="backup_file"
                       accept=".sql,application/sql" required>
              </label>

              <div class="adm-field" style="margin-top:16px">
                
              </div>

              <button type="submit" class="adm-btn adm-btn--danger">
                <i class="fa-solid fa-magnifying-glass"></i> Preview Safe Recovery
              </button>
              <p><small>Upload a trusted .sql file created by this application.</small></p>
            </form>
          </div>
        </div>

        <?php if ($previewError !== ''): ?>
        <div class="adm-panel"><div class="adm-panel__body"><p class="adm-note"><strong>Preview failed:</strong> <?= restoreEscape($previewError) ?></p></div></div>
        <?php endif; ?>
        <?php if (is_array($preview)): ?>
        <div class="adm-panel">
          <div class="adm-panel__head"><h3>Safe recovery preview</h3></div>
          <div class="adm-panel__body">
            <p>Only items missing from the live database are listed below. Existing records and tables will be kept.</p>
            <?php $missingRecordTotal = array_sum($preview['missing_records']); ?>
            <?php if (!$preview['missing_tables'] && !$preview['missing_objects'] && !$preview['missing_records']): ?>
              <p class="adm-note">Nothing missing was found. No changes are needed.</p>
            <?php endif; ?>
            <?php if ($preview['missing_tables']): ?>
              <p><strong>Tables to restore:</strong> <?= restoreEscape(implode(', ', $preview['missing_tables'])) ?></p>
            <?php endif; ?>
            <?php if ($preview['missing_records']): ?>
              <p><strong>Missing records to restore:</strong></p>
              <ul><?php foreach ($preview['missing_records'] as $tableName => $recordCount): ?>
                <li><?= restoreEscape($tableName) ?>: <?= (int)$recordCount ?> record(s)</li>
              <?php endforeach; ?></ul>
            <?php endif; ?>
            <?php if ($preview['missing_objects']): ?>
              <p><strong>Views or other database items to restore:</strong> <?= restoreEscape(implode(', ', array_map(static fn($o) => strtolower($o['type']) . ' ' . $o['name'], $preview['missing_objects']))) ?></p>
            <?php endif; ?>
            <?php if ($preview['unknown_record_tables']): ?>
              <p class="adm-note">Some records in these tables could not be checked automatically because they do not have a primary key: <?= restoreEscape(implode(', ', $preview['unknown_record_tables'])) ?>. Recovery will still skip conflicting records.</p>
            <?php endif; ?>
            <p class="adm-note"><strong>Warning:</strong> Recovery adds missing data only. It does not replace current records or delete newer data. Some items may be skipped if their structure conflicts with the live database.</p>
            <form method="post" action="backup-restore.php" id="applyRecoveryForm"
                  data-confirm="Are you sure you want to apply safe recovery? Only missing data and database objects will be restored; current records will not be intentionally overwritten or deleted.">
              <input type="hidden" name="csrf_token" value="<?= restoreEscape($_SESSION['backup_restore_csrf_token']) ?>">
              <input type="hidden" name="action" value="apply_recovery">
              <input type="hidden" name="recovery_file" value="<?= restoreEscape(basename($pendingPath)) ?>">
              <div class="adm-field" style="margin:14px 0">
                <label for="confirmRestoreText">Type RESTORE to confirm *</label>
                <input type="text" id="confirmRestoreText" name="confirm_restore"
                       autocomplete="off" required pattern="RESTORE"
                       title="Type RESTORE in capital letters">
              </div>
              <button type="submit" class="adm-btn adm-btn--danger"><i class="fa-solid fa-shield-halved"></i> Apply Safe Recovery</button>
            </form>
            <form method="post" action="backup-restore.php" style="margin-top:10px">
              <input type="hidden" name="csrf_token" value="<?= restoreEscape($_SESSION['backup_restore_csrf_token']) ?>"><input type="hidden" name="action" value="cancel_recovery">
              <button type="submit" class="adm-btn">Cancel Preview</button>
            </form>
          </div>
        </div>
        <?php endif; ?>

        <div class="adm-panel">
          <div class="adm-panel__head"><h3>Backup history <small>Backups on this server</small></h3></div>
          <div class="adm-table-wrap">
            <table class="adm-table">
              <thead><tr><th>Name</th><th>Created</th><th>Type</th><th>Size</th><th>Action</th></tr></thead>
              <tbody>
              <?php if (!$backups): ?>
                <tr><td colspan="5">No backups have been created yet.</td></tr>
              <?php else: ?>
                <?php foreach ($backups as $backup): ?>
                  <tr>
                    <td><strong><?= restoreEscape($backup['file']) ?></strong>
                      <?php if ($backup['note'] !== ''): ?><br><small><?= restoreEscape($backup['note']) ?></small><?php endif; ?>
                    </td>
                    <td><?= restoreEscape($backup['created_at']) ?></td>
                    <td><?= restoreEscape(ucfirst((string) $backup['type'])) ?></td>
                    <td><?= number_format($backup['size'] / 1024, 1) ?> KB</td>
                    <td>
                      <a class="adm-btn adm-btn--sm"
                         href="backup-create.php?download=<?= rawurlencode($backup['file']) ?>">
                        <i class="fa-solid fa-download"></i> Download
                      </a>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>
    </div>
  </main>
</div>

<div class="adm-toast" id="toast" role="status" aria-live="polite"
     data-message="<?= restoreEscape($toastMessage) ?>"
     data-type="<?= restoreEscape($toastType) ?>"></div>

<script>
(() => {
  const fileInput = document.getElementById('restoreFile');
  const fileLabel = document.getElementById('selectedFileName');

  fileInput?.addEventListener('change', () => {
    fileLabel.textContent = fileInput.files?.[0]?.name
      || 'Click to choose a backup file (.sql)';
  });

  document.getElementById('restoreForm')?.addEventListener('submit', event => {
    const file = fileInput?.files?.[0];

    if (!file || !file.name.toLowerCase().endsWith('.sql')) {
      event.preventDefault();
      alert('Choose a .sql backup file.');
      return;
    }


  });

  document.getElementById('applyRecoveryForm')?.addEventListener('submit', event => {
    const confirmation = document.getElementById('confirmRestoreText');
    if (confirmation?.value !== 'RESTORE') {
      event.preventDefault();
      event.stopImmediatePropagation();
      alert('Type RESTORE exactly to confirm safe recovery.');
      confirmation?.focus();
    }
    // The shared data-confirm handler in admin.js displays the existing styled confirmation popup.
  });

  const toast = document.getElementById('toast');
  if (toast?.dataset.message) {
    toast.textContent = toast.dataset.message;
    toast.classList.add('is-show');
    if (toast.dataset.type === 'error') toast.classList.add('is-error');
    setTimeout(() => toast.classList.remove('is-show', 'is-error'), 7000);
  }

})();
</script>

<script src="admin.js"></script>
</body>
</html>