<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/errors/error-page.php';
lt_render_error_page(403, null, 'Directory browsing in the assets folder is restricted.');

