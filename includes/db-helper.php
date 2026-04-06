<?php
if (!defined('ABSPATH')) exit;

function secuemdr_create_table() {
    global $wpdb;

    $charset = $wpdb->get_charset_collate();
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    // Logs table
    $table_logs = $wpdb->prefix . 'secuemdr_email_logs';
    $sql_logs = "CREATE TABLE $table_logs (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        email_from VARCHAR(255),
        subject TEXT,
        message LONGTEXT,
        is_read TINYINT(1) DEFAULT 0,
        is_replied TINYINT(1) DEFAULT 0,
        created_at DATETIME,
        PRIMARY KEY (id)
    ) $charset;";
    dbDelta($sql_logs);

    // Drafts table
    $table_drafts = $wpdb->prefix . 'secuemdr_email_drafts';
    $sql_drafts = "CREATE TABLE $table_drafts (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        log_id BIGINT(20) UNSIGNED,
        email_from VARCHAR(255),
        subject TEXT,
        draft LONGTEXT,
        created_at DATETIME,
        PRIMARY KEY (id)
    ) $charset;";
    dbDelta($sql_drafts);

    // Debug Logs table
    $table_debug = $wpdb->prefix . 'secuemdr_debug_logs';
    $sql_debug = "CREATE TABLE $table_debug (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        log_type VARCHAR(20) DEFAULT 'info',
        message LONGTEXT,
        created_at DATETIME,
        PRIMARY KEY (id)
    ) $charset;";
    dbDelta($sql_debug);
}

function secuemdr_save_submission($subject, $from, $body) {
    global $wpdb;

    $wpdb->insert(
        $wpdb->prefix . 'secuemdr_email_logs',
        [
            'email_from' => $from,
            'subject'    => $subject,
            'message'    => wp_strip_all_tags($body),
            'created_at' => current_time('mysql')
        ]
    );

    return $wpdb->insert_id;
}

function secuemdr_get_submissions() {
    global $wpdb;
    $cache_key = 'secuemdr_all_submissions';
    $results = wp_cache_get($cache_key, 'secureweb16-ai-email-assistant');

    if (false === $results) {
        $results = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}secuemdr_email_logs ORDER BY created_at DESC");
        wp_cache_set($cache_key, $results, 'secureweb16-ai-email-assistant', 300);
    }

    return $results;
}

function secuemdr_get_draft($log_id, $source = 'imap') {
    global $wpdb;
    $cache_key = 'secuemdr_draft_' . $log_id;
    $row = wp_cache_get($cache_key, 'secureweb16-ai-email-assistant');

    if (false === $row) {
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}secuemdr_email_drafts WHERE log_id = %d", absint($log_id)));
        wp_cache_set($cache_key, $row, 'secureweb16-ai-email-assistant', 300);
    }

    return $row;
}

function secuemdr_get_submission_by_id($id) {
    global $wpdb;
    $cache_key = 'secuemdr_submission_' . $id;
    $row = wp_cache_get($cache_key, 'secureweb16-ai-email-assistant');

    if (false === $row) {
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}secuemdr_email_logs WHERE id = %d", absint($id)));
        if ($row) {
            $row->source = 'imap';
        }
        wp_cache_set($cache_key, $row, 'secureweb16-ai-email-assistant', 300);
    }
    return $row;
}

function secuemdr_get_all_entries() {
    global $wpdb;
    $cache_key = 'secuemdr_all_entries';
    $entries = wp_cache_get($cache_key, 'secureweb16-ai-email-assistant');

    if (false === $entries) {
        $entries = $wpdb->get_results("SELECT id, email_from, subject, is_read, is_replied, created_at, 'imap' as source FROM {$wpdb->prefix}secuemdr_email_logs ORDER BY created_at DESC");
        wp_cache_set($cache_key, $entries, 'secureweb16-ai-email-assistant', 300);
    }
    return $entries;
}


function secuemdr_delete_submission($id) {
    global $wpdb;
    $id = absint($id);
    $wpdb->delete($wpdb->prefix . 'secuemdr_email_logs', ['id' => $id]);
    $wpdb->delete($wpdb->prefix . 'secuemdr_email_drafts', ['log_id' => $id]);
    
    // Clear cache
    wp_cache_delete('secuemdr_submission_' . $id, 'secureweb16-ai-email-assistant');
    wp_cache_delete('secuemdr_draft_' . $id, 'secureweb16-ai-email-assistant');
    wp_cache_delete('secuemdr_all_entries', 'secureweb16-ai-email-assistant');
    wp_cache_delete('secuemdr_all_submissions', 'secureweb16-ai-email-assistant');
}

function secuemdr_update_status($id, $column, $value) {
    global $wpdb;
    if ($column === 'is_read' || $column === 'is_replied') {
        $wpdb->update($wpdb->prefix . 'secuemdr_email_logs', [$column => $value], ['id' => absint($id)]);
        wp_cache_delete('secuemdr_submission_' . absint($id), 'secureweb16-ai-email-assistant');
        wp_cache_delete('secuemdr_all_entries', 'secureweb16-ai-email-assistant');
        wp_cache_delete('secuemdr_all_submissions', 'secureweb16-ai-email-assistant');
    }
}


function secuemdr_save_draft($log_id, $from, $subject, $draft) {
    global $wpdb;

    $table = $wpdb->prefix . 'secuemdr_email_drafts';
    $existing = secuemdr_get_draft($log_id);

    if ($existing) {
        $wpdb->update($table, ['draft' => $draft], ['log_id' => absint($log_id)]);
    } else {
        $wpdb->insert($table, [
            'log_id' => absint($log_id),
            'email_from' => $from,
            'subject' => $subject,
            'draft' => $draft,
            'created_at' => current_time('mysql')
        ]);
    }
    wp_cache_delete('secuemdr_draft_' . absint($log_id), 'secureweb16-ai-email-assistant');
    wp_cache_delete('secuemdr_all_entries', 'secureweb16-ai-email-assistant');
}

/**
 * Save a debug log entry
 */
function secuemdr_save_debug_log($message, $type = 'info') {
    global $wpdb;
    $wpdb->insert(
        $wpdb->prefix . 'secuemdr_debug_logs',
        [
            'log_type' => $type,
            'message'  => $message,
            'created_at' => current_time('mysql')
        ]
    );
}

/**
 * Get recent debug logs
 */
function secuemdr_get_debug_logs($limit = 50) {
    global $wpdb;
    return $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}secuemdr_debug_logs ORDER BY created_at DESC LIMIT %d",
        $limit
    ));
}

/**
 * Clear all debug logs
 */
function secuemdr_clear_debug_logs() {
    global $wpdb;
    $wpdb->query("TRUNCATE TABLE {$wpdb->prefix}secuemdr_debug_logs");
}
