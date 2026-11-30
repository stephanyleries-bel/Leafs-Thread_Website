<?php
declare(strict_types=1);
require_once __DIR__ . '/error-page.php';
lt_render_error_page(403, null, 'Directory browsing in the errors folder is restricted.');

