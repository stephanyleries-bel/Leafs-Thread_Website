<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/errors/error-page.php';
lt_render_error_page(403, null, 'Direct access to internal storage files is restricted.');

