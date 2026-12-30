<?php
/**
 * Interface Agents IA — mon-agenceweb.fr
 * Gestion des tâches : lancer, consulter, valider/rejeter.
 */
require_once __DIR__ . '/config.php';
requireAuth();
require_once __DIR__ . '/db.php';

$message = '';
$messageType = '';
$dbOk = false;

try {
    $db = getDB();
    $stmt = $db->query("SHOW TABLES LIKE 'agent_tasks'");
    $dbOk = $stmt->rowCount() > 0;
} catch (Exception $e) {
    $message = 'Base de données non configurée. Remplir admin/db.php d\'abord.';
    $messageType = 'error';
}

// --- Actions POST ---
if ($dbOk && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'install_table') {
        try {
            $db->exec("CREATE TABLE IF NOT EXISTS agent_tasks (
                id INT AUTO_INCREMENT PRIMARY KEY,
                agent_type VARCHAR(50) NOT NULL,
                status ENUM('pending','running','done','failed','reviewed','rejected') DEFAULT 'pending',
                input JSON NOT NULL,
                output JSON DEFAULT NULL,
                score DECIMAL(3,1) DEFAULT NULL,
                error_message TEXT DEFAULT NULL,
                lock_token VARCHAR(64) DEFAULT NULL,
                locked_at DATETIME DEFAULT NULL,
                started_at DATETIME DEFAULT NULL,
                completed_at DATETIME DEFAULT NULL,
                reviewed_at DATETIME DEFAULT NULL,
                reviewed_by VARCHAR(100) DEFAULT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_status (status),
                INDEX idx_agent (agent_type),
                INDEX idx_lock (lock_token)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $dbOk = true;
            $message = 'Table agent_tasks créée.';
            $messageType = 'success';
        } catch (Exception $e) {
            $message = 'Erreur création table : ' . $e->getMessage();
            $messageType = 'error';
        }
    }

    if ($action === 'create_task' && $dbOk) {
        $scope = $_POST['scope'] ?? 'sample';
        $maxPages = max(1, min(50, (int)($_POST['max_pages'] ?? 20)));
        $stmt = $db->prepare("INSERT INTO agent_tasks (agent_type, input) VALUES (?, ?)");
        $stmt->execute(['seo_audit', json_encode([
            'scope' => $scope,
            'max_pages' => $maxPages,
        ], JSON_UNESCAPED_UNICODE)]);
        $newId = $db->lastInsertId();
        $message = "Tâche #$newId créée (scope: $scope, max: $maxPages pages).";
        $messageType = 'success';
    }

    if ($action === 'run_task' && $dbOk) {
        $taskId = (int)($_POST['task_id'] ?? 0);
        if ($taskId > 0) {
            $ch = curl_init('http' . ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 's' : '') . '://' . $_SERVER['HTTP_HOST'] . '/admin/api/agent-run.php');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Cookie: ' . ($_SERVER['HTTP_COOKIE'] ?? '')],
                CURLOPT_POSTFIELDS => json_encode(['task_id' => $taskId]),
                CURLOPT_TIMEOUT => 120,
            ]);
            $resp = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $data = json_decode($resp, true);
            if ($httpCode === 200 && !empty($data['message'])) {
                $message = $data['message'];
                $messageType = 'success';
            } else {
                $message = 'Erreur exécution : ' . ($data['error'] ?? "HTTP $httpCode");
                $messageType = 'error';
            }
        }
    }

    if (($action === 'review_approve' || $action === 'review_reject') && $dbOk) {
        $taskId = (int)($_POST['task_id'] ?? 0);
        $newStatus = $action === 'review_approve' ? 'reviewed' : 'rejected';
        if ($taskId > 0) {
            $stmt = $db->prepare("UPDATE agent_tasks SET status = ?, reviewed_at = NOW(), reviewed_by = ? WHERE id = ? AND status = 'done'");
            $stmt->execute([$newStatus, ADMIN_USER, $taskId]);
            $message = $stmt->rowCount() > 0 ? "Tâche #$taskId : " . ($newStatus === 'reviewed' ? 'validée' : 'rejetée') . '.' : "Tâche #$taskId non trouvée ou déjà traitée.";
            $messageType = $stmt->rowCount() > 0 ? 'success' : 'error';
        }
    }
}

// --- Load tasks ---
$tasks = [];
if ($dbOk) {
    $tasks = $db->query("SELECT * FROM agent_tasks ORDER BY created_at DESC LIMIT 50")->fetchAll();
}

$page = 'agents';
$pageTitle = 'Agents IA';
include __DIR__ . '/templates/header.php';
?>

<?php if ($message): ?>
    <div class="alert alert--<?= $messageType ?>"><?= sanitize($message) ?></div>
<?php endif; ?>

<?php if (!$dbOk): ?>
    <div class="card">
        <h2 class="card-title">Installation requise</h2>
        <?php if (!DB_NAME || !DB_USER): ?>
            <p>Configurez d'abord les identifiants MySQL dans <code>admin/db.php</code>.</p>
        <?php else: ?>
            <p>La table <code>agent_tasks</code> n'existe pas encore.</p>
            <form method="POST" style="margin-top:1rem">
                <input type="hidden" name="action" value="install_table">
                <button type="submit" class="btn btn--primary">Créer la table agent_tasks</button>
            </form>
        <?php endif; ?>
    </div>
<?php else: ?>

<div class="dashboard-grid">
    <!-- New task form -->
    <div class="card">
        <h2 class="card-title">Nouvel audit SEO</h2>
        <form method="POST">
            <input type="hidden" name="action" value="create_task">
            <div class="form-group">
                <label for="scope">Périmètre</label>
                <select id="scope" name="scope">
                    <option value="sample">Échantillon représentatif (~15 pages)</option>
                    <option value="sitemap">Pages du sitemap</option>
                    <option value="all">Toutes les pages HTML</option>
                </select>
            </div>
            <div class="form-group">
                <label for="max_pages">Nombre max de pages</label>
                <input type="number" id="max_pages" name="max_pages" value="20" min="1" max="50">
            </div>
            <button type="submit" class="btn btn--primary btn--full">Créer la tâche</button>
        </form>
    </div>

    <!-- Stats -->
    <div class="card">
        <h2 class="card-title">Tableau de bord</h2>
        <?php
        $stats = ['pending' => 0, 'running' => 0, 'done' => 0, 'failed' => 0, 'reviewed' => 0, 'rejected' => 0];
        foreach ($tasks as $t) $stats[$t['status']]++;
        ?>
        <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:1rem;margin:1rem 0">
            <div style="text-align:center">
                <div style="font-size:1.8rem;font-weight:700;color:var(--warning)"><?= $stats['pending'] ?></div>
                <div style="font-size:0.8rem;color:var(--text-muted)">En attente</div>
            </div>
            <div style="text-align:center">
                <div style="font-size:1.8rem;font-weight:700;color:var(--accent)"><?= $stats['done'] ?></div>
                <div style="font-size:0.8rem;color:var(--text-muted)">Terminées</div>
            </div>
            <div style="text-align:center">
                <div style="font-size:1.8rem;font-weight:700;color:var(--success)"><?= $stats['reviewed'] ?></div>
                <div style="font-size:0.8rem;color:var(--text-muted)">Validées</div>
            </div>
        </div>
        <?php if (!CLAUDE_API_KEY): ?>
            <div class="alert alert--warning" style="margin-top:1rem">Clé API Claude non configurée. Les agents avec synthèse IA nécessitent une clé dans Paramètres.</div>
        <?php endif; ?>
    </div>
</div>

<!-- Task list -->
<div class="card mt-2">
    <h2 class="card-title">Tâches</h2>
    <?php if (empty($tasks)): ?>
        <p class="text-muted">Aucune tâche. Créez un audit SEO ci-dessus.</p>
    <?php else: ?>
        <table style="width:100%;border-collapse:collapse;margin-top:1rem">
            <thead>
                <tr style="border-bottom:2px solid var(--border)">
                    <th style="text-align:left;padding:8px;font-size:0.85rem;color:var(--text-muted)">#</th>
                    <th style="text-align:left;padding:8px;font-size:0.85rem;color:var(--text-muted)">Agent</th>
                    <th style="text-align:left;padding:8px;font-size:0.85rem;color:var(--text-muted)">Statut</th>
                    <th style="text-align:left;padding:8px;font-size:0.85rem;color:var(--text-muted)">Résultat</th>
                    <th style="text-align:left;padding:8px;font-size:0.85rem;color:var(--text-muted)">Date</th>
                    <th style="text-align:right;padding:8px;font-size:0.85rem;color:var(--text-muted)">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($tasks as $t):
                $inp = json_decode($t['input'], true);
                $out = $t['output'] ? json_decode($t['output'], true) : null;
                $statusColors = [
                    'pending' => 'var(--warning)', 'running' => 'var(--accent)',
                    'done' => '#3b82f6', 'failed' => 'var(--danger)',
                    'reviewed' => 'var(--success)', 'rejected' => 'var(--danger)',
                ];
                $statusLabels = [
                    'pending' => 'En attente', 'running' => 'En cours',
                    'done' => 'Terminée', 'failed' => 'Échec',
                    'reviewed' => 'Validée', 'rejected' => 'Rejetée',
                ];
            ?>
                <tr style="border-bottom:1px solid var(--border)">
                    <td style="padding:8px;font-weight:600"><?= $t['id'] ?></td>
                    <td style="padding:8px"><?= sanitize($t['agent_type']) ?></td>
                    <td style="padding:8px">
                        <span style="display:inline-block;padding:2px 10px;border-radius:12px;font-size:0.8rem;font-weight:600;background:<?= $statusColors[$t['status']] ?? 'var(--border)' ?>;color:#fff">
                            <?= $statusLabels[$t['status']] ?? $t['status'] ?>
                        </span>
                    </td>
                    <td style="padding:8px;font-size:0.85rem">
                        <?php if ($out): ?>
                            <?= (int)($out['pages_analyzed'] ?? 0) ?> pages, <?= (int)($out['total_findings'] ?? 0) ?> constats
                            <?php if (!empty($out['by_severity'])): ?>
                                <span style="color:var(--danger)"><?= $out['by_severity']['critical'] ?? 0 ?>C</span>
                                <span style="color:var(--warning)"><?= $out['by_severity']['warning'] ?? 0 ?>W</span>
                                <span style="color:var(--text-muted)"><?= $out['by_severity']['info'] ?? 0 ?>I</span>
                            <?php endif; ?>
                        <?php elseif ($t['error_message']): ?>
                            <span style="color:var(--danger);font-size:0.8rem"><?= sanitize(mb_substr($t['error_message'], 0, 80)) ?></span>
                        <?php else: ?>
                            —
                        <?php endif; ?>
                    </td>
                    <td style="padding:8px;font-size:0.8rem;color:var(--text-muted)"><?= date('d/m H:i', strtotime($t['created_at'])) ?></td>
                    <td style="padding:8px;text-align:right;white-space:nowrap">
                        <?php if ($t['status'] === 'pending'): ?>
                            <form method="POST" style="display:inline">
                                <input type="hidden" name="action" value="run_task">
                                <input type="hidden" name="task_id" value="<?= $t['id'] ?>">
                                <button class="btn btn--primary" style="font-size:0.8rem;padding:4px 12px">Lancer</button>
                            </form>
                        <?php elseif ($t['status'] === 'done'): ?>
                            <button class="btn btn--secondary" style="font-size:0.8rem;padding:4px 12px" onclick="toggleFindings(<?= $t['id'] ?>)">Voir</button>
                            <form method="POST" style="display:inline">
                                <input type="hidden" name="action" value="review_approve">
                                <input type="hidden" name="task_id" value="<?= $t['id'] ?>">
                                <button class="btn" style="font-size:0.8rem;padding:4px 12px;background:var(--success);color:#fff">Valider</button>
                            </form>
                            <form method="POST" style="display:inline">
                                <input type="hidden" name="action" value="review_reject">
                                <input type="hidden" name="task_id" value="<?= $t['id'] ?>">
                                <button class="btn" style="font-size:0.8rem;padding:4px 12px;background:var(--danger);color:#fff">Rejeter</button>
                            </form>
                        <?php elseif ($t['status'] === 'reviewed' || $t['status'] === 'rejected'): ?>
                            <button class="btn btn--secondary" style="font-size:0.8rem;padding:4px 12px" onclick="toggleFindings(<?= $t['id'] ?>)">Voir</button>
                        <?php elseif ($t['status'] === 'failed'): ?>
                            <form method="POST" style="display:inline">
                                <input type="hidden" name="action" value="run_task">
                                <input type="hidden" name="task_id" value="<?= $t['id'] ?>">
                                <button class="btn btn--secondary" style="font-size:0.8rem;padding:4px 12px">Relancer</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php if ($out && !empty($out['findings'])): ?>
                <tr id="findings-<?= $t['id'] ?>" style="display:none">
                    <td colspan="6" style="padding:0">
                        <div style="background:var(--bg);border:1px solid var(--border);border-radius:var(--radius);margin:8px;padding:16px;max-height:500px;overflow-y:auto">
                            <h3 style="margin-bottom:12px">Constats — Tâche #<?= $t['id'] ?></h3>
                            <?php foreach ($out['findings'] as $f):
                                $sevColor = match($f['severity']) { 'critical' => 'var(--danger)', 'warning' => 'var(--warning)', default => 'var(--text-muted)' };
                            ?>
                            <div style="border-left:3px solid <?= $sevColor ?>;padding:8px 12px;margin-bottom:8px;background:var(--bg-card);border-radius:0 var(--radius) var(--radius) 0">
                                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px">
                                    <code style="font-size:0.8rem;color:var(--accent)"><?= sanitize($f['url']) ?></code>
                                    <span style="font-size:0.75rem;padding:1px 8px;border-radius:8px;background:<?= $sevColor ?>;color:#fff;font-weight:600"><?= strtoupper($f['severity']) ?></span>
                                </div>
                                <div style="font-size:0.85rem;margin-bottom:4px"><strong><?= sanitize($f['check']) ?></strong> — <?= sanitize($f['proof']) ?></div>
                                <div style="font-size:0.8rem;color:var(--text-muted)"><?= sanitize($f['recommendation']) ?></div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </td>
                </tr>
                <?php endif; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<div class="card mt-2">
    <h2 class="card-title">Commande cron</h2>
    <p class="text-muted" style="margin-bottom:0.5rem">Pour exécuter automatiquement les tâches en attente, ajouter ce cron dans cPanel :</p>
    <pre style="background:var(--bg);border:1px solid var(--border);padding:12px;border-radius:var(--radius);overflow-x:auto;font-size:0.85rem">*/15 * * * * /usr/local/bin/php <?= realpath(__DIR__) ?>/api/agent-run.php >> /dev/null 2>&1</pre>
    <p class="text-muted" style="margin-top:0.5rem;font-size:0.8rem">Le chemin PHP exact peut varier sur o2switch. Vérifier avec <code>which php</code> en SSH. Le runner traite une seule tâche par exécution et se termine en moins de 55 secondes.</p>
</div>

<?php endif; ?>

<script>
function toggleFindings(id) {
    var row = document.getElementById('findings-' + id);
    if (row) row.style.display = row.style.display === 'none' ? 'table-row' : 'none';
}
</script>

<?php include __DIR__ . '/templates/footer.php'; ?>
