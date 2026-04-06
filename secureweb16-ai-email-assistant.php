<?php
/*
Plugin Name: SecureWeb16 Email Draft Assistant
Plugin URI: https://github.com/secureweb16/secureweb16-email-draft-assistant
Description: Read incoming form emails from Gmail/IMAP, store them in your WordPress backend, and respond using AI-powered drafts.
Version: 1.1.5
Author: secureweb16
Author URI: https://github.com/secureweb16
License: GPL2
Text Domain: secureweb16-ai-email-assistant
*/

if (!defined('ABSPATH')) exit;



require_once plugin_dir_path(__FILE__) . 'includes/db-helper.php';
require_once plugin_dir_path(__FILE__) . 'includes/logs.php';
require_once plugin_dir_path(__FILE__) . 'includes/imap-reader.php';
require_once plugin_dir_path(__FILE__) . 'includes/admin-settings.php';
require_once plugin_dir_path(__FILE__) . 'includes/ai-helper.php';

/* Create table on activation */
register_activation_hook(__FILE__, function() {
    secuemdr_create_table();
    secuemdr_log('Plugin activated.', 'success');
});


/* Admin Menu */
add_action('admin_menu', function () {
    add_menu_page(
        __('Form Emails', 'secureweb16-ai-email-assistant'),
        __('Form Emails', 'secureweb16-ai-email-assistant'),
        'manage_options',
        'secuemdr-emails',
        'secuemdr_admin_page',
        'dashicons-email-alt'
    );
});

/* Enqueue Media and Firebase for Settings */
add_action('admin_enqueue_scripts', function ($hook) {
    if (strpos($hook, 'secuemdr-emails') !== false) {
        wp_enqueue_media();

        wp_enqueue_script(
            'firebase-app',
            plugins_url('assets/js/firebase-app-compat.js', __FILE__),
            [],
            '10.7.0',
            true
        );

        wp_enqueue_script(
            'firebase-auth',
            plugins_url('assets/js/firebase-auth-compat.js', __FILE__),
            ['firebase-app'],
            '10.7.0',
            true
        );

        wp_localize_script('firebase-auth', 'SECUEMDR_DATA', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('secuemdr_nonce'),
            'firebase' => [
                'apiKey'            => 'AIzaSyA6w34d2_sJjwVF4qXrXLbZndDlMh-sQ3U',
                'authDomain'        => 'my-o-auth-95f54.firebaseapp.com',
                'projectId'         => 'my-o-auth-95f54',
                'storageBucket'     => 'my-o-auth-95f54.firebasestorage.app',
                'messagingSenderId' => '431730450014',
                'appId'             => '1:431730450014:web:5b917e9ed9bcdc84431ecf',
            ]
        ]);
    }
});

/* Schedule cron */
if (!wp_next_scheduled('secuemdr_check_emails')) {
    wp_schedule_event(time(), 'every_five_minutes', 'secuemdr_check_emails');
}

add_action('secuemdr_check_emails', 'secuemdr_read_emails');

/* Custom cron interval */
add_filter('cron_schedules', function ($schedules) {
    $schedules['every_five_minutes'] = [
        'interval' => 300,
        'display'  => __('Every 5 Minutes', 'secureweb16-ai-email-assistant')
    ];
    return $schedules;
});
/**
 * Extract email address from a string like "Name <email@example.com>"
 */
function secuemdr_extract_email($from_string) {
    if (preg_match('/<([^>]+)>/', $from_string, $matches)) {
        return sanitize_email($matches[1]);
    }
    return sanitize_email($from_string);
}

/**
 * Add "View details" and other links to plugin page
 */
add_filter('plugin_action_links_' . plugin_basename(__FILE__), function($links) {
    $url = add_query_arg([
        'tab'       => 'plugin-information',
        'plugin'    => 'secureweb16-ai-email-assistant',
        'TB_iframe' => 'true',
        'width'     => '600',
        'height'    => '550'
    ], admin_url('plugin-install.php'));

    $details_link = sprintf(
        '<a href="%s" class="thickbox open-plugin-details-modal" aria-label="%s" data-title="%s">%s</a>',
        esc_url($url),
        esc_attr__('More information about SecureWeb16 Email Draft Assistant', 'secureweb16-ai-email-assistant'),
        esc_attr__('SecureWeb16 Email Draft Assistant', 'secureweb16-ai-email-assistant'),
        __('View details', 'secureweb16-ai-email-assistant')
    );

    $settings_link = '<a href="' . admin_url('admin.php?page=secuemdr-emails&tab=settings') . '">' . __('Settings', 'secureweb16-ai-email-assistant') . '</a>';
    
    array_unshift($links, $settings_link);
    array_unshift($links, $details_link);
    return $links;
});

/**
 * Ensure ThickBox is loaded on the plugins page for our modal
 */
add_action('admin_enqueue_scripts', function($hook) {
    if ('plugins.php' === $hook) {
        add_thickbox();
    }
});
