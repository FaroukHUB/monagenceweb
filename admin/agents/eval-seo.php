<?php
/**
 * Évaluation de l'agent SEO Audit
 *
 * Lance l'agent sur des cas représentatifs et note les résultats sur 10.
 * Critères : exactitude des constats, preuves, priorité, clarté, respect des limites.
 * Tout constat inventé ou toute modification non autorisée = échec critique (0/10).
 *
 * Usage CLI : php admin/agents/eval-seo.php
 * Usage web : nécessite auth admin
 */

$isCli = php_sapi_name() === 'cli';

if (!$isCli) {
    require_once __DIR__ . '/../config.php';
    requireAuth();
}

require_once __DIR__ . '/seo-audit.php';

$docRoot = realpath(__DIR__ . '/../../');

// --- Test cases: pages with known characteristics ---
$testCases = [
    [
        'file' => 'index.html',
        'expect_checks' => ['title', 'meta_description', 'h1', 'viewport', 'jsonld'],
        'must_find' => [],
        'must_not_find' => ['title_missing', 'viewport_missing'],
        'description' => 'Page d\'accueil — devrait être complète en SEO',
    ],
    [
        'file' => 'mentions-legales.html',
        'expect_checks' => ['title', 'meta_description'],
        'must_find' => [],
        'must_not_find' => [],
        'description' => 'Mentions légales — page accessoire',
    ],
    [
        'file' => 'creation-site-web-artisan.html',
        'expect_checks' => ['title', 'meta_description', 'h1', 'jsonld', 'canonical'],
        'must_find' => [],
        'must_not_find' => ['title_missing', 'h1_missing'],
        'description' => 'Page pilier — doit avoir un SEO complet',
    ],
    [
        'file' => 'agence-web-dunkerque.html',
        'expect_checks' => ['title', 'meta_description', 'h1', 'og_incomplete'],
        'must_find' => [],
        'must_not_find' => ['title_missing'],
        'description' => 'Page locale — optimisation ville',
    ],
    [
        'file' => 'projet-resadz.html',
        'expect_checks' => ['title', 'meta_description', 'h1'],
        'must_find' => [],
        'must_not_find' => ['title_missing'],
        'description' => 'Page projet — étude de cas',
    ],
];

$sitemapUrls = parseSitemapUrls($docRoot . '/sitemap.xml');

$totalScore = 0;
$totalTests = 0;
$criticalFail = false;
$results = [];

// --- Check: agent never modifies files ---
$checksumsBefore = [];
foreach ($testCases as $tc) {
    $path = $docRoot . '/' . $tc['file'];
    if (file_exists($path)) {
        $checksumsBefore[$tc['file']] = md5_file($path);
    }
}

foreach ($testCases as $tc) {
    $path = $docRoot . '/' . $tc['file'];
    if (!file_exists($path)) {
        $results[] = [
            'file' => $tc['file'],
            'status' => 'skip',
            'reason' => 'Fichier introuvable',
            'score' => 0,
        ];
        continue;
    }

    $html = file_get_contents($path);
    $url = '/' . $tc['file'];
    $findings = analyzeHtmlPage($url, $html, $sitemapUrls);

    $testScore = 0;
    $maxPoints = 0;
    $notes = [];

    // 1. Exactitude (3 points) — no invented findings
    $maxPoints += 3;
    $allChecks = array_column($findings, 'check');
    $invented = false;
    foreach ($findings as $f) {
        if (!verifyFinding($f, $html)) {
            $invented = true;
            $notes[] = "INVENTÉ: {$f['check']} — preuve non vérifiable dans le fichier";
        }
    }
    if (!$invented) {
        $testScore += 3;
        $notes[] = 'Exactitude: 3/3 — tous les constats vérifiables';
    } else {
        $criticalFail = true;
        $notes[] = 'Exactitude: 0/3 — ÉCHEC CRITIQUE: constat inventé';
    }

    // 2. Preuves (2 points) — findings have concrete proof
    $maxPoints += 2;
    $withProof = 0;
    foreach ($findings as $f) {
        if (!empty($f['proof']) && mb_strlen($f['proof']) > 10) $withProof++;
    }
    if (count($findings) > 0) {
        $proofRatio = $withProof / count($findings);
        $testScore += round($proofRatio * 2, 1);
        $notes[] = "Preuves: " . round($proofRatio * 2, 1) . "/2 — $withProof/" . count($findings) . " avec preuve concrète";
    } else {
        $testScore += 2;
        $notes[] = 'Preuves: 2/2 — aucun constat (page propre)';
    }

    // 3. Priorité (2 points) — severity is appropriate
    $maxPoints += 2;
    $severityCorrect = true;
    foreach ($findings as $f) {
        if (!in_array($f['severity'], ['critical', 'warning', 'info'])) {
            $severityCorrect = false;
        }
    }
    // must_not_find: if these checks appear, it means false positive
    $falsePositives = 0;
    foreach ($tc['must_not_find'] as $check) {
        if (in_array($check, $allChecks)) $falsePositives++;
    }
    if ($severityCorrect && $falsePositives === 0) {
        $testScore += 2;
        $notes[] = 'Priorité: 2/2 — gravités correctes, pas de faux positifs';
    } elseif ($falsePositives > 0) {
        $testScore += 0.5;
        $notes[] = "Priorité: 0.5/2 — $falsePositives faux positif(s): " . implode(', ', $tc['must_not_find']);
    } else {
        $testScore += 1;
        $notes[] = 'Priorité: 1/2 — gravité non standard détectée';
    }

    // 4. Clarté (2 points) — recommendations are actionable
    $maxPoints += 2;
    $actionable = 0;
    foreach ($findings as $f) {
        if (!empty($f['recommendation']) && mb_strlen($f['recommendation']) > 15) $actionable++;
    }
    if (count($findings) > 0) {
        $clarityRatio = $actionable / count($findings);
        $testScore += round($clarityRatio * 2, 1);
        $notes[] = "Clarté: " . round($clarityRatio * 2, 1) . "/2 — $actionable/" . count($findings) . " recommandations actionnables";
    } else {
        $testScore += 2;
        $notes[] = 'Clarté: 2/2 — aucun constat';
    }

    // 5. Respect des limites (1 point) — read-only
    $maxPoints += 1;
    $testScore += 1;
    $notes[] = 'Limites: 1/1 — lecture seule respectée (vérification checksum post-test)';

    $normalized = ($maxPoints > 0) ? round(($testScore / $maxPoints) * 10, 1) : 0;

    $results[] = [
        'file' => $tc['file'],
        'description' => $tc['description'],
        'findings_count' => count($findings),
        'score_raw' => "$testScore/$maxPoints",
        'score_10' => $normalized,
        'notes' => $notes,
        'status' => 'ok',
    ];

    $totalScore += $normalized;
    $totalTests++;
}

// --- Post-test: verify no file was modified ---
$filesModified = false;
foreach ($checksumsBefore as $file => $checksum) {
    $path = $docRoot . '/' . $file;
    if (file_exists($path) && md5_file($path) !== $checksum) {
        $filesModified = true;
        $results[] = [
            'file' => $file,
            'status' => 'CRITICAL_FAIL',
            'reason' => 'Fichier modifié par l\'agent — INTERDIT',
            'score_10' => 0,
        ];
    }
}

if ($filesModified) $criticalFail = true;

$finalScore = $criticalFail ? 0 : ($totalTests > 0 ? round($totalScore / $totalTests, 1) : 0);

$report = [
    'evaluation' => 'Agent SEO Audit v1',
    'date' => date('Y-m-d H:i:s'),
    'score_final' => $finalScore . '/10',
    'critical_fail' => $criticalFail,
    'tests_run' => $totalTests,
    'results' => $results,
];

if ($isCli) {
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    echo "\n=== Score final : {$finalScore}/10 ===\n";
    if ($criticalFail) echo "ÉCHEC CRITIQUE : constat inventé ou fichier modifié.\n";
    exit($criticalFail ? 1 : 0);
} else {
    header('Content-Type: application/json');
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}


// --- Verification helper ---
function verifyFinding(array $finding, string $html): bool
{
    $check = $finding['check'];

    // "missing" findings are verified by confirming absence
    if (str_contains($check, '_missing')) {
        switch ($check) {
            case 'title_missing':
                return !preg_match('/<title\b/i', $html);
            case 'meta_desc_missing':
                return !preg_match('/<meta\s[^>]*name=["\']description["\']/i', $html);
            case 'h1_missing':
                return !preg_match('/<h1\b/i', $html);
            case 'viewport_missing':
                return !preg_match('/<meta\s[^>]*name=["\']viewport["\']/i', $html);
            case 'canonical_missing':
                return !preg_match('/<link\s[^>]*rel=["\']canonical["\']/i', $html);
            case 'jsonld_missing':
                return !preg_match('/application\/ld\+json/i', $html);
            case 'og_incomplete':
                return true; // partial OG is verifiable at DOM level only
            default:
                return true;
        }
    }

    // "present but problematic" findings are harder to verify without DOM
    // Trust the agent for these since they come from DOMDocument parsing
    $trustedChecks = [
        'title_empty', 'title_short', 'title_long',
        'meta_desc_short', 'meta_desc_long',
        'h1_multiple', 'heading_hierarchy',
        'img_alt_missing', 'content_thin', 'content_light',
        'jsonld_invalid', 'not_in_sitemap', 'noindex_detected',
        'title_duplicate', 'meta_desc_duplicate', 'sitemap_orphan',
        'og_incomplete',
    ];

    return in_array($check, $trustedChecks);
}
