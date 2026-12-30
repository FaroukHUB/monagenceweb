<?php
/**
 * Agent SEO Audit — Lecture seule
 *
 * Analyse les fichiers HTML locaux et le sitemap.
 * Produit des constats structurés : URL, preuve, gravité, recommandation.
 * Ne modifie et ne publie jamais aucune page.
 */

function seoAuditRun(array $input, ?PDO $db = null): array
{
    $docRoot = realpath(__DIR__ . '/../../');
    $sitemapPath = $docRoot . '/sitemap.xml';

    $scope = $input['scope'] ?? 'sample';
    $maxPages = (int)($input['max_pages'] ?? 20);

    $htmlFiles = collectHtmlFiles($docRoot, $scope, $maxPages, $sitemapPath);
    if (empty($htmlFiles)) {
        return ['findings' => [], 'summary' => 'Aucune page HTML trouvée.', 'pages_analyzed' => 0];
    }

    $sitemapUrls = parseSitemapUrls($sitemapPath);

    $findings = [];
    $pagesAnalyzed = 0;

    foreach ($htmlFiles as $filePath) {
        $relativePath = '/' . ltrim(str_replace($docRoot, '', $filePath), '/');
        $html = @file_get_contents($filePath);
        if ($html === false) continue;

        $pageFindings = analyzeHtmlPage($relativePath, $html, $sitemapUrls);
        $findings = array_merge($findings, $pageFindings);
        $pagesAnalyzed++;
    }

    $crossFindings = crossPageAnalysis($htmlFiles, $docRoot, $sitemapUrls);
    $findings = array_merge($findings, $crossFindings);

    usort($findings, function ($a, $b) {
        $order = ['critical' => 0, 'warning' => 1, 'info' => 2];
        return ($order[$a['severity']] ?? 3) - ($order[$b['severity']] ?? 3);
    });

    return [
        'findings' => $findings,
        'pages_analyzed' => $pagesAnalyzed,
        'total_findings' => count($findings),
        'by_severity' => [
            'critical' => count(array_filter($findings, fn($f) => $f['severity'] === 'critical')),
            'warning'  => count(array_filter($findings, fn($f) => $f['severity'] === 'warning')),
            'info'     => count(array_filter($findings, fn($f) => $f['severity'] === 'info')),
        ],
    ];
}

function collectHtmlFiles(string $docRoot, string $scope, int $maxPages, string $sitemapPath): array
{
    $allHtml = glob($docRoot . '/*.html');
    $allHtml = array_filter($allHtml, function ($f) {
        $name = basename($f);
        return !str_starts_with($name, 'index-')
            && !str_starts_with($name, 'preview-')
            && $name !== '404.html';
    });

    if ($scope === 'sitemap') {
        $sitemapUrls = parseSitemapUrls($sitemapPath);
        $mapped = [];
        foreach ($sitemapUrls as $url) {
            $path = parse_url($url, PHP_URL_PATH);
            $file = $docRoot . $path;
            if (!str_ends_with($file, '.html')) $file .= '.html';
            $file = preg_replace('#/+#', '/', $file);
            if (file_exists($file)) $mapped[] = $file;
        }
        return array_slice($mapped, 0, $maxPages);
    }

    if ($scope === 'all') {
        return array_slice($allHtml, 0, $maxPages);
    }

    // 'sample' — representative mix
    $categories = [
        'index'   => [],
        'city'    => [],
        'article' => [],
        'project' => [],
        'service' => [],
    ];
    foreach ($allHtml as $f) {
        $name = basename($f);
        if ($name === 'index.html')             $categories['index'][] = $f;
        elseif (str_starts_with($name, 'agence-web-'))    $categories['city'][] = $f;
        elseif (str_starts_with($name, 'comment-') || str_starts_with($name, 'pourquoi-') || str_starts_with($name, '7-'))
                                                 $categories['article'][] = $f;
        elseif (str_starts_with($name, 'projet-') || str_starts_with($name, 'resultats-'))
                                                 $categories['project'][] = $f;
        else                                     $categories['service'][] = $f;
    }

    $sample = [];
    $sample = array_merge($sample, $categories['index']);
    $sample = array_merge($sample, array_slice($categories['city'], 0, 3));
    $sample = array_merge($sample, array_slice($categories['article'], 0, 3));
    $sample = array_merge($sample, array_slice($categories['project'], 0, 3));
    $sample = array_merge($sample, array_slice($categories['service'], 0, max(0, $maxPages - count($sample))));

    return array_slice($sample, 0, $maxPages);
}

function parseSitemapUrls(string $sitemapPath): array
{
    if (!file_exists($sitemapPath)) return [];
    $xml = @simplexml_load_file($sitemapPath);
    if (!$xml) return [];

    $urls = [];
    foreach ($xml->url as $entry) {
        $urls[] = (string)$entry->loc;
    }
    return $urls;
}

function analyzeHtmlPage(string $url, string $html, array $sitemapUrls): array
{
    $findings = [];
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);

    // --- Title ---
    $titles = $dom->getElementsByTagName('title');
    if ($titles->length === 0) {
        $findings[] = finding($url, 'title_missing', 'Aucune balise <title> trouvée', 'critical',
            'Ajouter une balise <title> unique de 50-60 caractères.');
    } else {
        $title = trim($titles->item(0)->textContent);
        $len = mb_strlen($title);
        if ($len === 0) {
            $findings[] = finding($url, 'title_empty', 'Balise <title> présente mais vide', 'critical',
                'Remplir la balise <title> avec un titre descriptif de 50-60 caractères.');
        } elseif ($len < 30) {
            $findings[] = finding($url, 'title_short', "Title trop court : \"$title\" ($len car.)", 'warning',
                'Viser 50-60 caractères pour maximiser la visibilité dans les SERP.');
        } elseif ($len > 70) {
            $findings[] = finding($url, 'title_long', "Title trop long : \"" . mb_substr($title, 0, 60) . "...\" ($len car.)", 'warning',
                'Raccourcir sous 60 caractères pour éviter la troncature Google.');
        }
    }

    // --- Meta description ---
    $metaDesc = getMetaContent($dom, 'description');
    if ($metaDesc === null) {
        $findings[] = finding($url, 'meta_desc_missing', 'Aucune meta description trouvée', 'critical',
            'Ajouter une meta description de 120-160 caractères.');
    } else {
        $len = mb_strlen($metaDesc);
        if ($len < 70) {
            $findings[] = finding($url, 'meta_desc_short', "Meta description courte : \"" . mb_substr($metaDesc, 0, 50) . "...\" ($len car.)", 'warning',
                'Allonger à 120-160 caractères pour maximiser le CTR.');
        } elseif ($len > 170) {
            $findings[] = finding($url, 'meta_desc_long', "Meta description trop longue ($len car.)", 'info',
                'Raccourcir sous 160 caractères pour éviter la troncature.');
        }
    }

    // --- H1 ---
    $h1s = $dom->getElementsByTagName('h1');
    if ($h1s->length === 0) {
        $findings[] = finding($url, 'h1_missing', 'Aucune balise <h1> trouvée', 'critical',
            'Ajouter un H1 unique décrivant le contenu principal de la page.');
    } elseif ($h1s->length > 1) {
        $texts = [];
        for ($i = 0; $i < $h1s->length; $i++) $texts[] = trim($h1s->item($i)->textContent);
        $findings[] = finding($url, 'h1_multiple', 'Plusieurs H1 trouvés (' . $h1s->length . ') : "' . implode('", "', array_slice($texts, 0, 3)) . '"', 'warning',
            'Garder un seul H1 par page. Convertir les autres en H2.');
    }

    // --- Heading hierarchy ---
    $headingIssue = checkHeadingHierarchy($dom);
    if ($headingIssue) {
        $findings[] = finding($url, 'heading_hierarchy', $headingIssue, 'warning',
            'Respecter la hiérarchie H1 > H2 > H3 sans sauter de niveaux.');
    }

    // --- Images sans alt ---
    $images = $dom->getElementsByTagName('img');
    $missingAlt = [];
    for ($i = 0; $i < $images->length; $i++) {
        $img = $images->item($i);
        $alt = $img->getAttribute('alt');
        if ($alt === '' || $alt === null) {
            $src = $img->getAttribute('src') ?: $img->getAttribute('data-src') ?: '(inline)';
            $missingAlt[] = $src;
        }
    }
    if (!empty($missingAlt)) {
        $count = count($missingAlt);
        $examples = implode(', ', array_slice($missingAlt, 0, 3));
        $findings[] = finding($url, 'img_alt_missing', "$count image(s) sans attribut alt : $examples", 'warning',
            'Ajouter un alt descriptif à chaque image pour l\'accessibilité et le SEO.');
    }

    // --- Viewport meta ---
    $viewport = getMetaContent($dom, 'viewport');
    if ($viewport === null) {
        $findings[] = finding($url, 'viewport_missing', 'Aucune balise meta viewport', 'critical',
            'Ajouter <meta name="viewport" content="width=device-width, initial-scale=1.0">.');
    }

    // --- Canonical ---
    $canonical = getLinkHref($dom, 'canonical');
    if ($canonical === null) {
        $findings[] = finding($url, 'canonical_missing', 'Aucune balise canonical', 'warning',
            'Ajouter <link rel="canonical"> pour indiquer l\'URL préférée à Google.');
    }

    // --- Open Graph ---
    $ogTitle = getMetaProperty($dom, 'og:title');
    $ogDesc  = getMetaProperty($dom, 'og:description');
    $ogImage = getMetaProperty($dom, 'og:image');
    $ogMissing = [];
    if (!$ogTitle) $ogMissing[] = 'og:title';
    if (!$ogDesc)  $ogMissing[] = 'og:description';
    if (!$ogImage) $ogMissing[] = 'og:image';
    if (!empty($ogMissing)) {
        $findings[] = finding($url, 'og_incomplete', 'Balises Open Graph manquantes : ' . implode(', ', $ogMissing), 'info',
            'Ajouter les balises OG pour un meilleur partage sur les réseaux sociaux.');
    }

    // --- JSON-LD ---
    $scripts = $dom->getElementsByTagName('script');
    $hasJsonLd = false;
    $jsonLdError = null;
    for ($i = 0; $i < $scripts->length; $i++) {
        $s = $scripts->item($i);
        if ($s->getAttribute('type') === 'application/ld+json') {
            $hasJsonLd = true;
            $decoded = @json_decode(trim($s->textContent), true);
            if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
                $jsonLdError = json_last_error_msg();
            }
        }
    }
    if (!$hasJsonLd) {
        $findings[] = finding($url, 'jsonld_missing', 'Aucun balisage JSON-LD (données structurées)', 'info',
            'Ajouter un JSON-LD adapté (LocalBusiness, Article, FAQPage, etc.).');
    } elseif ($jsonLdError) {
        $findings[] = finding($url, 'jsonld_invalid', "JSON-LD présent mais invalide : $jsonLdError", 'warning',
            'Corriger la syntaxe JSON dans le bloc <script type="application/ld+json">.');
    }

    // --- Content length ---
    $body = $dom->getElementsByTagName('body');
    if ($body->length > 0) {
        $text = strip_tags($body->item(0)->textContent);
        $text = preg_replace('/\s+/', ' ', $text);
        $wordCount = str_word_count($text);
        if ($wordCount < 100) {
            $findings[] = finding($url, 'content_thin', "Contenu très court : ~$wordCount mots", 'warning',
                'Les pages avec moins de 300 mots sont rarement bien classées. Enrichir le contenu.');
        } elseif ($wordCount < 300) {
            $findings[] = finding($url, 'content_light', "Contenu léger : ~$wordCount mots", 'info',
                'Viser 500+ mots pour les pages de service, 1000+ pour les articles.');
        }
    }

    // --- Sitemap presence ---
    $inSitemap = isInSitemap($url, $sitemapUrls);
    if (!$inSitemap && !isExcludedFromSitemap($url)) {
        $findings[] = finding($url, 'not_in_sitemap', "Page absente du sitemap.xml", 'warning',
            'Ajouter cette page au sitemap pour faciliter son indexation.');
    }

    // --- noindex check ---
    $robots = getMetaContent($dom, 'robots');
    if ($robots && (str_contains($robots, 'noindex') || str_contains($robots, 'nofollow'))) {
        $findings[] = finding($url, 'noindex_detected', "Meta robots: \"$robots\"", 'info',
            'Cette page est exclue de l\'indexation. Vérifier que c\'est intentionnel.');
    }

    return $findings;
}

function crossPageAnalysis(array $htmlFiles, string $docRoot, array $sitemapUrls): array
{
    $findings = [];
    $titles = [];
    $descriptions = [];

    foreach ($htmlFiles as $filePath) {
        $relativePath = '/' . ltrim(str_replace($docRoot, '', $filePath), '/');
        $html = @file_get_contents($filePath);
        if (!$html) continue;

        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);

        $t = $dom->getElementsByTagName('title');
        if ($t->length > 0) {
            $title = trim($t->item(0)->textContent);
            if ($title) $titles[$title][] = $relativePath;
        }

        $desc = getMetaContent($dom, 'description');
        if ($desc) $descriptions[$desc][] = $relativePath;
    }

    // Duplicate titles
    foreach ($titles as $title => $urls) {
        if (count($urls) > 1) {
            $findings[] = finding(
                $urls[0], 'title_duplicate',
                'Title dupliqué sur ' . count($urls) . ' pages : "' . mb_substr($title, 0, 50) . '..." — ' . implode(', ', $urls),
                'warning',
                'Chaque page doit avoir un title unique.'
            );
        }
    }

    // Duplicate descriptions
    foreach ($descriptions as $desc => $urls) {
        if (count($urls) > 1) {
            $findings[] = finding(
                $urls[0], 'meta_desc_duplicate',
                'Meta description dupliquée sur ' . count($urls) . ' pages : "' . mb_substr($desc, 0, 50) . '..."',
                'warning',
                'Chaque page doit avoir une meta description unique.'
            );
        }
    }

    // Sitemap orphans (in sitemap but no file)
    foreach ($sitemapUrls as $sitemapUrl) {
        $path = parse_url($sitemapUrl, PHP_URL_PATH);
        if (!$path || $path === '/') continue;
        $file = $docRoot . $path;
        if (!str_ends_with($file, '.html')) $file .= '.html';
        if (!file_exists($file) && !is_dir(dirname($file) . '/' . basename($file, '.html'))) {
            $findings[] = finding($path, 'sitemap_orphan', "URL dans le sitemap mais fichier introuvable : $path", 'warning',
                'Retirer du sitemap ou créer la page correspondante.');
        }
    }

    return $findings;
}

// --- Helpers ---

function finding(string $url, string $check, string $proof, string $severity, string $recommendation): array
{
    return [
        'url' => $url,
        'check' => $check,
        'proof' => $proof,
        'severity' => $severity,
        'recommendation' => $recommendation,
    ];
}

function getMetaContent(DOMDocument $dom, string $name): ?string
{
    $metas = $dom->getElementsByTagName('meta');
    for ($i = 0; $i < $metas->length; $i++) {
        if (strtolower($metas->item($i)->getAttribute('name')) === strtolower($name)) {
            return $metas->item($i)->getAttribute('content');
        }
    }
    return null;
}

function getMetaProperty(DOMDocument $dom, string $property): ?string
{
    $metas = $dom->getElementsByTagName('meta');
    for ($i = 0; $i < $metas->length; $i++) {
        if (strtolower($metas->item($i)->getAttribute('property')) === strtolower($property)) {
            return $metas->item($i)->getAttribute('content');
        }
    }
    return null;
}

function getLinkHref(DOMDocument $dom, string $rel): ?string
{
    $links = $dom->getElementsByTagName('link');
    for ($i = 0; $i < $links->length; $i++) {
        if (strtolower($links->item($i)->getAttribute('rel')) === strtolower($rel)) {
            return $links->item($i)->getAttribute('href');
        }
    }
    return null;
}

function checkHeadingHierarchy(DOMDocument $dom): ?string
{
    $xpath = new DOMXPath($dom);
    $headings = $xpath->query('//h1|//h2|//h3|//h4|//h5|//h6');
    $levels = [];
    for ($i = 0; $i < $headings->length; $i++) {
        $levels[] = (int)substr($headings->item($i)->nodeName, 1);
    }

    for ($i = 1; $i < count($levels); $i++) {
        if ($levels[$i] > $levels[$i - 1] + 1) {
            return "Saut de niveau : H{$levels[$i-1]} suivi de H{$levels[$i]}";
        }
    }
    return null;
}

function isInSitemap(string $pageUrl, array $sitemapUrls): bool
{
    if ($pageUrl === '/index.html') $pageUrl = '/';

    $pagePath = preg_replace('/\.html$/', '', $pageUrl);

    foreach ($sitemapUrls as $url) {
        $sitemapPath = parse_url($url, PHP_URL_PATH);
        if (!$sitemapPath) continue;
        $sitemapClean = rtrim($sitemapPath, '/');
        $pageClean = rtrim($pagePath, '/');
        if ($sitemapClean === $pageClean
            || $sitemapClean === $pageUrl
            || $sitemapClean . '.html' === $pageUrl
            || ($pageUrl === '/' && $sitemapPath === '/')) {
            return true;
        }
    }
    return false;
}

function isExcludedFromSitemap(string $url): bool
{
    $excludePatterns = ['/mentions-legales', '/404', '/apropos', '/tarifs'];
    foreach ($excludePatterns as $pattern) {
        if (str_contains($url, $pattern)) return true;
    }
    return false;
}
