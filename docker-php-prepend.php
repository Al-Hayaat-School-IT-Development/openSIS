<?php
// Injected via auto_prepend_file (see Dockerfile). openSIS sets
// error_reporting(0) at runtime, which also suppresses fatal-error LOGGING —
// making silent 500s undebuggable. This shutdown hook reports fatals to
// stderr (container log) regardless of error_reporting.
register_shutdown_function(static function (): void {
    $e = error_get_last();
    if ($e !== null && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        file_put_contents(
            'php://stderr',
            sprintf("[opensis-fatal] %s in %s:%d\n", $e['message'], $e['file'], $e['line'])
        );
    }
});
