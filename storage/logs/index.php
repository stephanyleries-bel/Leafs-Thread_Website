<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/errors/error-page.php';
lt_render_error_page(403, null, 'Direct access to system log files is restricted.');

