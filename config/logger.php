<?php
/**
 * Leafs & Thread — Laravel-Style System Logger
 *
 * Writes PSR-3 structured logs to storage/logs/app-YYYY-MM-DD.log (daily)
 * or storage/logs/app.log (single), matching Laravel/Monolog format:
 *   [YYYY-MM-DD HH:MM:SS] env.LEVEL: Message {"context":"..."}
 *   [stacktrace]
 *   #0 ...
 *
 * Also registers PHP error, uncaught exception, and fatal shutdown handlers.
 */

declare(strict_types=1);

// Block direct browser access
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    require_once dirname(__DIR__) . '/errors/error-page.php';
    lt_render_error_page(403, null, 'Direct access to system logger configuration is restricted.');
}

const LT_LOG_LEVELS = [
    'debug'     => 100,
    'info'      => 200,
    'notice'    => 250,
    'warning'   => 300,
    'error'     => 400,
    'critical'  => 500,
    'alert'     => 550,
    'emergency' => 600,
];

function lt_log_env(string $key, string $default = ''): string
{
    return function_exists('env') ? env($key, $default) : $default;
}

function lt_log_dir(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
}

function lt_log_channel(): string
{
    $channel = strtolower(trim(lt_log_env('LOG_CHANNEL', 'daily')));
    return $channel === 'single' ? 'single' : 'daily';
}

function lt_log_min_level(): string
{
    $debugFlag = in_array(strtolower(trim(lt_log_env('APP_DEBUG', 'false'))), ['1', 'true', 'yes', 'on'], true);
    $default   = $debugFlag ? 'debug' : 'info';
    $level     = strtolower(trim(lt_log_env('LOG_LEVEL', $default)));
    return array_key_exists($level, LT_LOG_LEVELS) ? $level : $default;
}

function lt_log_app_env(): string
{
    $raw = trim(lt_log_env('APP_ENV', 'local'));
    $clean = preg_replace('/[^a-zA-Z0-9_-]/', '', $raw) ?? 'local';
    return $clean !== '' ? $clean : 'local';
}

function lt_log_current_file(): string
{
    $dir = lt_log_dir();
    if (lt_log_channel() === 'single') {
        return $dir . DIRECTORY_SEPARATOR . 'app.log';
    }
    return $dir . DIRECTORY_SEPARATOR . 'app-' . date('Y-m-d') . '.log';
}

function lt_log_ensure_dir(): ?string
{
    $dir = lt_log_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
        return null;
    }
    return $dir;
}

/**
 * Prune old daily log files beyond LOG_MAX_FILES (default 14 days).
 * Runs at most once per PHP request.
 */
function lt_log_prune_daily(): void
{
    static $pruned = false;
    if ($pruned || lt_log_channel() !== 'daily') {
        return;
    }
    $pruned = true;

    $maxFiles = (int)lt_log_env('LOG_MAX_FILES', '14');
    if ($maxFiles <= 0) {
        return;
    }

    $dir = lt_log_dir();
    if (!is_dir($dir)) {
        return;
    }

    $files = glob($dir . DIRECTORY_SEPARATOR . 'app-[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9].log');
    if (!is_array($files) || count($files) <= $maxFiles) {
        return;
    }

    rsort($files, SORT_STRING);
    foreach (array_slice($files, $maxFiles) as $oldFile) {
        @unlink($oldFile);
    }
}

/**
 * Redact sensitive fields before writing context to disk.
 */
function lt_log_sanitize_context(array $context, int $depth = 0): array
{
    if ($depth > 4) {
        return ['...' => '[max depth]'];
    }

    $sensitivePattern = '/(password|passwd|pass|secret|token|api[_-]?key|authorization|cookie|credit|card_num)/i';
    $sanitized = [];

    foreach ($context as $key => $value) {
        $keyStr = (string)$key;
        if (preg_match($sensitivePattern, $keyStr)) {
            $sanitized[$keyStr] = '[REDACTED]';
            continue;
        }

        if (is_array($value)) {
            $sanitized[$keyStr] = lt_log_sanitize_context($value, $depth + 1);
        } elseif ($value instanceof Throwable) {
            $sanitized[$keyStr] = get_class($value) . ': ' . $value->getMessage()
                . ' in ' . $value->getFile() . ':' . $value->getLine();
        } elseif (is_object($value)) {
            $sanitized[$keyStr] = method_exists($value, '__toString')
                ? (string)$value
                : get_class($value);
        } elseif (is_string($value)) {
            $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? '';
            $sanitized[$keyStr] = mb_strlen($clean) > 500
                ? mb_substr($clean, 0, 500) . '...'
                : $clean;
        } elseif (is_scalar($value) || $value === null) {
            $sanitized[$keyStr] = $value;
        } else {
            $sanitized[$keyStr] = gettype($value);
        }
    }

    return $sanitized;
}

/**
 * Write a Laravel-style log entry to storage/logs/.
 */
function lt_log(string $level, string $message, array $context = [], ?Throwable $exception = null): void
{
    $levelLower = strtolower(trim($level));
    if (!array_key_exists($levelLower, LT_LOG_LEVELS)) {
        $levelLower = 'info';
    }

    $minLevel = lt_log_min_level();
    if (LT_LOG_LEVELS[$levelLower] < LT_LOG_LEVELS[$minLevel]) {
        return;
    }

    if (lt_log_ensure_dir() === null) {
        return;
    }

    // Attach lightweight HTTP request metadata when available
    if (PHP_SAPI !== 'cli') {
        if (!array_key_exists('method', $context) && !empty($_SERVER['REQUEST_METHOD'])) {
            $context['method'] = (string)$_SERVER['REQUEST_METHOD'];
        }
        if (!array_key_exists('uri', $context) && !empty($_SERVER['REQUEST_URI'])) {
            $parsedUri = parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH);
            $context['uri'] = is_string($parsedUri) && $parsedUri !== '' ? $parsedUri : '/';
        }
        if (!array_key_exists('ip', $context)) {
            $context['ip'] = function_exists('get_client_ip')
                ? get_client_ip()
                : (string)($_SERVER['REMOTE_ADDR'] ?? '');
        }
    }

    if ($exception !== null) {
        $context['exception'] = get_class($exception);
        $context['file']      = $exception->getFile();
        $context['line']      = $exception->getLine();
        if ($exception->getCode() !== 0) {
            $context['code'] = $exception->getCode();
        }
    }

    // Collapse newlines in the primary message line so each entry starts cleanly
    $cleanMessage = str_replace(["\r\n", "\r", "\n"], ' ', trim($message));
    if ($cleanMessage === '' && $exception !== null) {
        $cleanMessage = str_replace(["\r\n", "\r", "\n"], ' ', $exception->getMessage());
    }

    $sanitizedContext = lt_log_sanitize_context($context);
    $contextJson = $sanitizedContext !== []
        ? json_encode($sanitizedContext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
        : '';

    $timestamp = date('Y-m-d H:i:s');
    $envName   = lt_log_app_env();
    $levelTag  = strtoupper($levelLower);

    $entry = "[{$timestamp}] {$envName}.{$levelTag}: {$cleanMessage}";
    if (is_string($contextJson) && $contextJson !== '' && $contextJson !== '[]') {
        $entry .= ' ' . $contextJson;
    }
    $entry .= PHP_EOL;

    if ($exception !== null) {
        $trace = trim($exception->getTraceAsString());
        if ($trace !== '') {
            $entry .= "[stacktrace]" . PHP_EOL . $trace . PHP_EOL;
        }
    }

    $logFile = lt_log_current_file();
    $isNewFile = !is_file($logFile);

    @file_put_contents($logFile, $entry, FILE_APPEND | LOCK_EX);

    if ($isNewFile) {
        lt_log_prune_daily();
    }
}

function lt_log_info(string $message, array $context = []): void
{
    lt_log('info', $message, $context);
}

function lt_log_warning(string $message, array $context = [], ?Throwable $e = null): void
{
    lt_log('warning', $message, $context, $e);
}

function lt_log_error(string $message, array $context = [], ?Throwable $e = null): void
{
    lt_log('error', $message, $context, $e);
}

function lt_log_exception(Throwable $e, string $message = '', array $context = [], string $level = 'error'): void
{
    $msg = $message !== '' ? ($message . ': ' . $e->getMessage()) : $e->getMessage();
    lt_log($level, $msg, $context, $e);
}

/**
 * Register global PHP error, uncaught exception, and fatal shutdown handlers
 * (similar to Laravel's HandleExceptions bootstrapper).
 */
function lt_register_error_handlers(): void
{
    static $registered = false;
    if ($registered) {
        return;
    }
    $registered = true;

    @ini_set('zend.exception_ignore_args', '1');
    if (lt_log_ensure_dir() !== null) {
        @ini_set('error_log', lt_log_current_file());
    }

    set_error_handler(static function (int $errno, string $errstr, string $errfile = '', int $errline = 0): bool {
        // Respect @-suppressed expressions
        if (!(error_reporting() & $errno)) {
            return false;
        }

        $levelMap = [
            E_ERROR             => 'error',
            E_WARNING           => 'warning',
            E_PARSE             => 'critical',
            E_NOTICE            => 'notice',
            E_CORE_ERROR        => 'critical',
            E_CORE_WARNING      => 'warning',
            E_COMPILE_ERROR     => 'critical',
            E_COMPILE_WARNING   => 'warning',
            E_USER_ERROR        => 'error',
            E_USER_WARNING      => 'warning',
            E_USER_NOTICE       => 'notice',
            E_RECOVERABLE_ERROR => 'error',
            E_DEPRECATED        => 'notice',
            E_USER_DEPRECATED   => 'notice',
        ];

        $level = $levelMap[$errno] ?? 'warning';
        lt_log($level, $errstr, [
            'php_errno' => $errno,
            'file'      => $errfile,
            'line'      => $errline,
        ]);

        // In debug mode, allow PHP's default display handler to also render the error
        $debug = in_array(strtolower(trim(lt_log_env('APP_DEBUG', 'false'))), ['1', 'true', 'yes', 'on'], true);
        return !$debug;
    });

    set_exception_handler(static function (Throwable $e): void {
        lt_log_exception($e, 'Uncaught exception', [], 'critical');

        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, 'Uncaught ' . get_class($e) . ': ' . $e->getMessage() . PHP_EOL);
            return;
        }

        $debug = in_array(strtolower(trim(lt_log_env('APP_DEBUG', 'false'))), ['1', 'true', 'yes', 'on'], true);
        $uri   = (string)($_SERVER['REQUEST_URI'] ?? '');
        $accept = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
        $uriPath = (string)(parse_url($uri, PHP_URL_PATH) ?? '');
        $isJson  = str_contains($uriPath, '/api/') || str_ends_with($uriPath, '-api.php') || str_contains($accept, 'application/json');

        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: ' . ($isJson ? 'application/json' : 'text/plain') . '; charset=utf-8');
        }

        if ($isJson) {
            echo json_encode([
                'success' => false,
                'message' => $debug
                    ? (get_class($e) . ': ' . $e->getMessage())
                    : 'An unexpected server error occurred. Please try again shortly.',
            ], JSON_UNESCAPED_UNICODE);
        } else {
            echo $debug
                ? ('Uncaught ' . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString())
                : 'An unexpected server error occurred. Please try again shortly.';
        }
    });

    register_shutdown_function(static function (): void {
        $lastError = error_get_last();
        if ($lastError === null) {
            return;
        }

        $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
        if (!in_array($lastError['type'], $fatalTypes, true)) {
            return;
        }

        lt_log('emergency', (string)($lastError['message'] ?? 'Fatal PHP error'), [
            'php_errno' => (int)$lastError['type'],
            'file'      => (string)($lastError['file'] ?? ''),
            'line'      => (int)($lastError['line'] ?? 0),
        ]);
    });
}

