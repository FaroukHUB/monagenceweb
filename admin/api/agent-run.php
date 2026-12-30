<?php
/**
 * Runner d'agents — mon-agenceweb.fr
 *
 * Usage :
 *   Manuel (web)  : POST /admin/api/agent-run.php  (nécessite session admin)
 *   Cron (CLI)    : php /chemin/admin/api/agent-run.php
 *
 * Protection double exécution : verrou MySQL (lock_token + locked_at).
 * Une tâche verrouillée depuis plus de 5 minutes est considérée abandonnée.
 */

$isCli = php_sapi_name() === 'cli';

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php';

if (!$isCli) {
    requireAuth();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        jsonResponse(['error' => 'POST uniquement'], 405);
    }
}

$lockTimeout = 300; // 5 minutes
$maxRuntime  = 55;  // secondes — marge sous max_execution_time (60)

try {
    $db = getDB();
} catch (Exception $e) {
    fail('Base de données non configurée : ' . $e->getMessage(), $isCli);
}

// --- Specific task or next pending ---
$input = $isCli ? [] : (json_decode(file_get_contents('php://input'), true) ?: []);
$taskId = $input['task_id'] ?? ($argv[1] ?? null);

$lockToken = bin2hex(random_bytes(16));
$now = date('Y-m-d H:i:s');

if ($taskId) {
    // Run specific task
    $stmt = $db->prepare("
        UPDATE agent_tasks
        SET status = 'running', lock_token = ?, locked_at = ?, started_at = COALESCE(started_at, ?)
        WHERE id = ? AND (status = 'pending' OR (status = 'running' AND locked_at < DATE_SUB(?, INTERVAL ? SECOND)))
    ");
    $stmt->execute([$lockToken, $now, $now, $taskId, $now, $lockTimeout]);
} else {
    // Pick next pending task (FIFO)
    $stmt = $db->prepare("
        UPDATE agent_tasks
        SET status = 'running', lock_token = ?, locked_at = ?, started_at = COALESCE(started_at, ?)
        WHERE status = 'pending'
        ORDER BY created_at ASC
        LIMIT 1
    ");
    $stmt->execute([$lockToken, $now, $now]);
}

if ($stmt->rowCount() === 0) {
    output(['message' => 'Aucune tâche en attente.', 'processed' => 0], $isCli);
    exit;
}

// Fetch the locked task
$stmt = $db->prepare("SELECT * FROM agent_tasks WHERE lock_token = ?");
$stmt->execute([$lockToken]);
$task = $stmt->fetch();

if (!$task) {
    fail('Impossible de récupérer la tâche verrouillée.', $isCli);
}

// --- Execute the agent ---
$startTime = microtime(true);
$agentType = $task['agent_type'];
$taskInput = json_decode($task['input'], true) ?: [];

try {
    $result = runAgent($agentType, $taskInput, $db, $maxRuntime);

    $elapsed = round(microtime(true) - $startTime, 1);
    $stmt = $db->prepare("
        UPDATE agent_tasks
        SET status = 'done',
            output = ?,
            completed_at = ?,
            lock_token = NULL,
            locked_at = NULL
        WHERE id = ? AND lock_token = ?
    ");
    $stmt->execute([
        json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
        date('Y-m-d H:i:s'),
        $task['id'],
        $lockToken,
    ]);

    output([
        'message'  => "Tâche #{$task['id']} terminée en {$elapsed}s.",
        'task_id'  => (int)$task['id'],
        'agent'    => $agentType,
        'findings' => $result['total_findings'] ?? 0,
        'pages'    => $result['pages_analyzed'] ?? 0,
    ], $isCli);

} catch (Throwable $e) {
    $stmt = $db->prepare("
        UPDATE agent_tasks
        SET status = 'failed',
            error_message = ?,
            completed_at = ?,
            lock_token = NULL,
            locked_at = NULL
        WHERE id = ? AND lock_token = ?
    ");
    $stmt->execute([
        mb_substr($e->getMessage(), 0, 2000),
        date('Y-m-d H:i:s'),
        $task['id'],
        $lockToken,
    ]);

    fail("Tâche #{$task['id']} échouée : " . $e->getMessage(), $isCli);
}


// --- Agent dispatcher ---

function runAgent(string $type, array $input, PDO $db, int $maxRuntime): array
{
    switch ($type) {
        case 'seo_audit':
            require_once __DIR__ . '/../agents/seo-audit.php';
            return seoAuditRun($input, $db);

        default:
            throw new RuntimeException("Agent inconnu : $type");
    }
}


// --- Output helpers ---

function output(array $data, bool $isCli): void
{
    if ($isCli) {
        fwrite(STDOUT, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
    } else {
        jsonResponse($data);
    }
}

function fail(string $message, bool $isCli): void
{
    if ($isCli) {
        fwrite(STDERR, "[ERREUR] $message\n");
        exit(1);
    } else {
        jsonResponse(['error' => $message], 500);
    }
}
