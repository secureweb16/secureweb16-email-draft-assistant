<?php
/*
Plugin Name: SecureWeb16 Email Draft Assistant
Plugin URI: https://github.com/secureweb16/secureweb16-email-draft-assistant
Description: Read incoming form emails from Gmail/IMAP, store them in your WordPress backend, and respond using AI-powered drafts.
Version: 1.1.4
Author: secureweb16
Author URI: https://github.com/secureweb16
License: GPL2
Text Domain: secureweb16-email-draft-assistant
*/

if (!defined('ABSPATH')) exit;



require_once plugin_dir_path(__FILE__) . 'includes/db-helper.php';
require_once plugin_dir_path(__FILE__) . 'includes/logs.php';
require_once plugin_dir_path(__FILE__) . 'includes/imap-reader.php';
require_once plugin_dir_path(__FILE__) . 'includes/admin-settings.php';
require_once plugin_dir_path(__FILE__) . 'includes/ai-helper.php';

/* Create table on activation */
register_activation_hook(__FILE__, function() {
    sw16ea_create_table();
    sw16ea_log('Plugin activated.', 'success');
});


/* Admin Menu */
add_action('admin_menu', function () {
    add_menu_page(
        __('Form Emails', 'secureweb16-email-draft-assistant'),
        __('Form Emails', 'secureweb16-email-draft-assistant'),
        'manage_options',
        'form-emails',
        'sw16ea_admin_page',
        'dashicons-email-alt'
    );
});

/* Enqueue Media and Firebase for Settings */
add_action('admin_enqueue_scripts', function ($hook) {
    if (strpos($hook, 'form-emails') !== false) {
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

        wp_localize_script('firebase-auth', 'SW16EA_DATA', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('sw16ea_nonce'),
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
if (!wp_next_scheduled('sw16ea_check_emails')) {
    wp_schedule_event(time(), 'every_five_minutes', 'sw16ea_check_emails');
}

add_action('sw16ea_check_emails', 'sw16ea_read_emails');

/* Custom cron interval */
add_filter('cron_schedules', function ($schedules) {
    $schedules['every_five_minutes'] = [
        'interval' => 300,
        'display'  => __('Every 5 Minutes', 'secureweb16-email-draft-assistant')
    ];
    return $schedules;
});
/**
 * Extract email address from a string like "Name <email@example.com>"
 */
function sw16ea_extract_email($from_string) {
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
        'plugin'    => 'secureweb16-email-draft-assistant',
        'TB_iframe' => 'true',
        'width'     => '600',
        'height'    => '550'
    ], admin_url('plugin-install.php'));

    $details_link = sprintf(
        '<a href="%s" class="thickbox open-plugin-details-modal" aria-label="%s" data-title="%s">%s</a>',
        esc_url($url),
        esc_attr__('More information about Form Email Reader', 'secureweb16-email-draft-assistant'),
        esc_attr__('Form Email Reader', 'secureweb16-email-draft-assistant'),
        __('View details', 'secureweb16-email-draft-assistant')
    );

    $settings_link = '<a href="' . admin_url('admin.php?page=form-emails&tab=settings') . '">' . __('Settings', 'secureweb16-email-draft-assistant') . '</a>';
    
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

/*
// Mock the Plugins API for this plugin to show details locally if needed
add_filter('plugins_api', function($res, $action, $args) {
    if ($action !== 'plugin_information') return $res;
    if ($args->slug !== 'secureweb16-email-draft-assistant') return $res;

    $res = new stdClass();
    $res->name = 'Form Email Reader';
    $res->slug = 'secureweb16-email-draft-assistant';
    $res->version = '1.1.0';
    $res->author = '<a href="https://github.com/secureweb16">secureweb16</a>';
    $res->author_profile = 'https://github.com/secureweb16';
    $res->homepage = 'https://github.com/secureweb16/secureweb16-email-draft-assistant';
    $res->requires = '5.0';
    $res->tested = '6.9.1';
    $res->added = '2024-01-01';
    $res->last_updated = '2024-01-28';
    $res->sections = [
        'description'  => 'Form Email Reader is a powerful utility for businesses that want to manage their incoming lead or contact form emails directly from WordPress. It connects to your Gmail (or any IMAP-enabled) inbox, fetches emails, and organizes them in a clean dashboard.',
        'installation' => '1. Upload the plugin folder to /wp-content/plugins/.<br>2. Activate the plugin.<br>3. Configure settings in Form Emails -> Settings.',
        'changelog'    => '<h4>1.1.0</h4><ul><li>Added signature support.</li><li>Improved email extraction.</li></ul><h4>1.0.0</h4><ul><li>Initial release.</li></ul>',
    ];
    
    $res->screenshots = [
        '1' => [
            'src'     => plugins_url('assets/screenshot-1.png', __FILE__),
            'caption' => 'The main dashboard showing fetched emails.'
        ],
        '2' => [
            'src'     => plugins_url('assets/screenshot-2.png', __FILE__),
            'caption' => 'The reply interface with AI-generated content.'
        ]
    ];

    return $res;
}, 10, 3);
*/

