<?php
/**
 * Leafs & Thread — Branded 404 & 403 Error Page Renderer
 */

declare(strict_types=1);

function lt_render_error_page(int $statusCode = 404, ?string $requestPath = null, ?string $customReason = null): void
{
    $isForbidden = ($statusCode === 403);
    $code        = $isForbidden ? 403 : 404;

    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: text/html; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    }

    // Resolve base URL ("" at server root, or "/subfolder" under XAMPP htdocs)
    $baseUrl     = '';
    $projectRoot = realpath(dirname(__DIR__));
    $docRoot     = isset($_SERVER['DOCUMENT_ROOT']) ? realpath((string)$_SERVER['DOCUMENT_ROOT']) : false;
    if ($projectRoot !== false && $docRoot !== false) {
        $normProject = str_replace('\\', '/', $projectRoot);
        $normDoc     = rtrim(str_replace('\\', '/', $docRoot), '/');
        if (stripos($normProject, $normDoc) === 0) {
            $rel     = '/' . trim(substr($normProject, strlen($normDoc)), '/');
            $baseUrl = ($rel === '/') ? '' : $rel;
        }
    }

    // Extract safe display path (no query secrets or control chars)
    $rawPath  = $requestPath ?? (string)($_SERVER['REQUEST_URI'] ?? '/');
    $safePath = parse_url($rawPath, PHP_URL_PATH);
    $safePath = is_string($safePath) && $safePath !== '' ? $safePath : '/';
    $safePath = preg_replace('/[\x00-\x1F\x7F]/', '', $safePath) ?? '/';
    if (strlen($safePath) > 72) {
        $safePath = substr($safePath, 0, 69) . '...';
    }

    $h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $pageTitle    = $isForbidden ? '403 Restricted Access | Leafs & Thread' : '404 Page Not Found | Leafs & Thread';
    $badgeText    = $isForbidden ? 'HTTP 403 · Restricted Access' : 'HTTP 404 · Page Not Found';
    $headingHtml  = $isForbidden ? 'Restricted <em>Access</em>' : 'Page Not <em>Found</em>';
    $leadText     = $customReason ?? ($isForbidden
        ? 'Direct access to this protected route or system resource is not permitted.'
        : 'The link you followed may be mistyped, moved, or no longer available.');
    $variantClass = $isForbidden ? 'lt-error-restricted' : 'lt-error-notfound';
    $eventRef     = ($isForbidden ? 'LT-SEC-' : 'LT-NAV-') . gmdate('Ymd') . '-' . strtoupper(substr(md5($safePath), 0, 6));
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="robots" content="noindex, nofollow">
  <meta name="theme-color" content="#4B5320">
  <script>try{if(localStorage.getItem('lt-dark-mode')==='1'){document.documentElement.classList.add('lt-dark-mode');document.documentElement.style.colorScheme='dark';var m=document.querySelector('meta[name="theme-color"]');if(m)m.setAttribute('content','#141712');}}catch(e){}</script>
  <title><?= $h($pageTitle) ?></title>
  <link rel="icon" type="image/png" href="<?= $h($baseUrl) ?>/assets/logo.png">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,500;0,600;0,700;1,400;1,500;1,600;1,700&family=DM+Sans:ital,opsz,wght@0,9..40,400;0,9..40,500;0,9..40,600;0,9..40,700;1,9..40,400&family=Roboto:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= $h($baseUrl) ?>/assets/css/style.css?v=20261204">
</head>
<body class="portal-page lt-error-page <?= $variantClass ?>">

  <header class="portal-topbar">
    <div class="container portal-topbar-inner">
      <a href="<?= $h($baseUrl) ?>/index.html" class="brand" aria-label="Leafs &amp; Thread home">
        <img src="<?= $h($baseUrl) ?>/assets/logo.png" alt="Leafs &amp; Thread logo" class="brand-icon">
        <span class="brand-lockup">
          <span class="brand-text">Leafs <em>&amp;</em> Thread</span>
          <span class="brand-sub">Sustainable Apparel</span>
        </span>
      </a>
      <span class="portal-tagline">Woven by Nature, <em>Made with Purpose.</em></span>
    </div>
  </header>

  <main class="lt-error-main">
    <div class="container">
      <section class="lt-error-card" aria-labelledby="errorHeading">
        <div class="lt-error-watermark" aria-hidden="true"><?= $code ?></div>

        <div class="lt-error-emblem" aria-hidden="true">
          <?php if ($isForbidden): ?>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
              <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/>
              <rect x="9" y="11" width="6" height="5" rx="1"/>
              <path d="M10 11V9a2 2 0 1 1 4 0v2"/>
            </svg>
          <?php else: ?>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
              <circle cx="11" cy="11" r="7"/>
              <path d="m21 21-4.35-4.35"/>
              <path d="M8.75 8.75 13.25 13.25"/>
              <path d="M13.25 8.75 8.75 13.25"/>
            </svg>
          <?php endif; ?>
        </div>

        <div class="lt-error-badge">
          <span class="lt-error-dot" aria-hidden="true"></span>
          <span><?= $h($badgeText) ?></span>
        </div>

        <h1 id="errorHeading" class="lt-error-title"><?= $headingHtml ?></h1>
        <p class="lt-error-lead"><?= $h($leadText) ?></p>

        <div class="lt-error-notice" role="status">
          <div class="lt-error-notice-row">
            <span class="lt-error-notice-label"><?= $isForbidden ? 'Blocked Resource' : 'Requested Resource' ?></span>
            <code class="lt-error-path"><?= $h($safePath) ?></code>
          </div>
          <div class="lt-error-meta">
            <span><strong>Status:</strong> <?= $isForbidden ? 'Protected Route · Access Denied' : 'Not Found on Server' ?></span>
            <span><strong>Ref:</strong> <?= $h($eventRef) ?></span>
          </div>
        </div>

        <div class="lt-error-actions">
          <a href="<?= $h($baseUrl) ?>/index.html" class="btn btn-primary">
            <svg class="ui-icon ui-icon-back" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M19 12H5"/>
              <path d="M12 19l-7-7 7-7"/>
            </svg>
            <span>Return to Home</span>
          </a>
        </div>
      </section>
    </div>
  </main>

  <footer class="portal-footer lt-error-footer">
    <div class="container">
      <p>&copy; <?= date('Y') ?> Leafs &amp; Thread Apparel · Protected Storefront &amp; Portal.</p>
    </div>
  </footer>
</body>
</html>
    <?php
    exit;
}

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    lt_render_error_page(403, null, 'Direct access to internal template files is restricted.');
}
