if (!defined('ABSPATH')) exit;

/**
 * Log a message to the database debug log.
 *
 * @param string $message The message to log.
 * @param string $type    The type of log (info, error, warning, success).
 */
function sw16ea_log($message, $type = 'info') {
    if (function_exists('sw16ea_save_debug_log')) {
        // Limit message length to avoid database bloat
        $message = mb_strimwidth($message, 0, 5000, '...');
        sw16ea_save_debug_log($message, $type);
    }
}
