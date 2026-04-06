<?php
if (!defined('ABSPATH')) exit;

function secuemdr_admin_page() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'secureweb16-ai-email-assistant'));
    }

    // 1. Process Actions (Before any output)
    $action = isset($_GET['action']) ? sanitize_text_field(wp_unslash($_GET['action'])) : 'list';
    $id = isset($_GET['id']) ? intval($_GET['id']) : 0;
    $current_tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : 'imap';

    // Handle Clear Logs
    if (isset($_GET['clear_logs']) && sanitize_text_field(wp_unslash($_GET['clear_logs'])) === 'yes') {
        check_admin_referer('secuemdr_clear_logs_nonce');
        secuemdr_clear_debug_logs();
        secuemdr_log('Logs cleared by user.', 'info');
        wp_safe_redirect(admin_url('admin.php?page=secuemdr-emails&tab=logs&secuemdr_msg=logs_cleared'));
        exit;
    }

    // Handle Manual Fetch (Redirect to avoid re-fetch on refresh)
    if (isset($_GET['fetch']) && sanitize_text_field(wp_unslash($_GET['fetch'])) === 'now') {
        check_admin_referer('secuemdr_fetch_now');
        if (function_exists('imap_open')) {
            secuemdr_read_emails();
            wp_safe_redirect(admin_url('admin.php?page=secuemdr-emails&tab=imap&secuemdr_msg=fetched'));
            exit;
        } else {
            wp_safe_redirect(admin_url('admin.php?page=secuemdr-emails&tab=imap&secuemdr_msg=no_imap'));
            exit;
        }
    }

    // Handle Deletion
    if ($action === 'delete' && $id) {
        check_admin_referer('secuemdr_delete_action_' . $id);
        secuemdr_delete_submission($id);
        wp_safe_redirect(admin_url('admin.php?page=secuemdr-emails&tab=' . $current_tab . '&secuemdr_msg=deleted'));
        exit;
    }

    // Handle Bulk Action
    if (isset($_POST['secuemdr_bulk_action']) && sanitize_text_field(wp_unslash($_POST['secuemdr_bulk_action'])) === 'delete') {
        check_admin_referer('secuemdr_bulk_action_nonce');
        $selected_ids = isset($_POST['secuemdr_entry_ids']) ? array_map('absint', (array) wp_unslash($_POST['secuemdr_entry_ids'])) : [];
        if (!empty($selected_ids)) {
            foreach ($selected_ids as $val) {
                secuemdr_delete_submission($val);
            }
            wp_safe_redirect(admin_url('admin.php?page=secuemdr-emails&tab=' . $current_tab . '&secuemdr_msg=bulk_deleted&count=' . count($selected_ids)));
            exit;
        }
    }

    // Handle Save Settings
    if (isset($_POST['secuemdr_save_settings'])) {
        check_admin_referer('secuemdr_save_settings_nonce');
        update_option('secuemdr_email_user', isset($_POST['secuemdr_email_user']) ? sanitize_email(wp_unslash($_POST['secuemdr_email_user'])) : '');
        update_option('secuemdr_email_pass', isset($_POST['secuemdr_email_pass']) ? sanitize_text_field(wp_unslash($_POST['secuemdr_email_pass'])) : '');
        update_option('secuemdr_openai_key', isset($_POST['secuemdr_openai_key']) ? sanitize_text_field(wp_unslash($_POST['secuemdr_openai_key'])) : '');
        update_option('secuemdr_ai_context', isset($_POST['secuemdr_ai_context']) ? sanitize_textarea_field(wp_unslash($_POST['secuemdr_ai_context'])) : '');
        update_option('secuemdr_signature_text', isset($_POST['secuemdr_signature_text']) ? sanitize_textarea_field(wp_unslash($_POST['secuemdr_signature_text'])) : '');
        update_option('secuemdr_signature_image', isset($_POST['secuemdr_signature_image']) ? sanitize_text_field(wp_unslash($_POST['secuemdr_signature_image'])) : '');
        update_option('secuemdr_excluded_senders', isset($_POST['secuemdr_excluded_senders']) ? sanitize_textarea_field(wp_unslash($_POST['secuemdr_excluded_senders'])) : '');
        update_option('secuemdr_spam_keywords', isset($_POST['secuemdr_spam_keywords']) ? sanitize_textarea_field(wp_unslash($_POST['secuemdr_spam_keywords'])) : '');
        update_option('secuemdr_enable_draft_save', isset($_POST['secuemdr_enable_draft_save']) ? 1 : 0);
        update_option('secuemdr_auto_generate_on_fetch', isset($_POST['secuemdr_auto_generate_on_fetch']) ? 1 : 0);

        wp_safe_redirect(admin_url('admin.php?page=secuemdr-emails&tab=settings&secuemdr_msg=settings_saved'));
        exit;
    }

    // Handle Send Reply OR Save as Draft
    if (isset($_POST['secuemdr_send_reply']) || isset($_POST['secuemdr_save_as_draft'])) {
        check_admin_referer('secuemdr_send_reply_action');
        
        $is_draft = isset($_POST['secuemdr_save_as_draft']);
        $raw_to = isset($_POST['reply_to']) ? wp_unslash($_POST['reply_to']) : '';
        $to = secuemdr_extract_email($raw_to);

        $subject = isset($_POST['reply_subject']) ? sanitize_text_field(wp_unslash($_POST['reply_subject'])) : '';
        $message = isset($_POST['reply_body']) ? wp_kses_post(wp_unslash($_POST['reply_body'])) : '';
        $html_message = nl2br($message);

        if ($is_draft) {
             $saved = secuemdr_create_and_save_draft($id, $to, $subject, $message);
             if ($saved) {
                 wp_safe_redirect(admin_url('admin.php?page=secuemdr-emails&tab=imap&secuemdr_msg=draft_saved'));
                 exit;
             } else {
                 $error_msg = "Failed to save draft. Please check your settings and IMAP connection.";
             }
        } else {
            // SEND EMAIL
            $set_html = function() { return 'text/html'; };
            add_filter('wp_mail_content_type', $set_html);
            
            $sent = wp_mail($to, $subject, $html_message);
            
            remove_filter('wp_mail_content_type', $set_html);

            if ($sent) {
                // SYNC TO GMAIL SENT FOLDER
                $host = '{imap.gmail.com:993/imap/ssl}[Gmail]/Sent Mail';
                $user = get_option('secuemdr_email_user');
                $password = get_option('secuemdr_email_pass');
                
                if ($user && $password) {
                    $imap_sent = secuemdr_imap_connect($host);
                    if ($imap_sent) {
                        $msg = "From: $user\r\n" .
                               "To: $to\r\n" .
                               "Subject: $subject\r\n" .
                               "MIME-Version: 1.0\r\n" .
                               "Content-Type: text/html; charset=UTF-8\r\n" .
                               "\r\n" .
                               $html_message;
                        
                        imap_append($imap_sent, $host, $msg);
                        imap_close($imap_sent);
                    }
                }

                secuemdr_update_status($id, 'is_replied', 1);
                secuemdr_save_draft($id, $to, $subject, $message);
                wp_safe_redirect(admin_url('admin.php?page=secuemdr-emails&tab=imap&secuemdr_msg=reply_sent'));
                exit;
            } else {
                 $error_msg = "Failed to send reply. Please check your SMTP settings.";
            }
        }
    }

    // 2. Start Rendering
    echo '<div class="wrap">';
    echo '<h1>' . esc_html__('Form Email Reader', 'secureweb16-ai-email-assistant') . '</h1>';

    // Display Messages
    if (isset($_GET['secuemdr_msg'])) {
        $msg_type = 'updated';
        $msg_text = '';
        switch (sanitize_text_field(wp_unslash($_GET['secuemdr_msg']))) {
            case 'fetched': $msg_text = __('Successfully checked for new emails!', 'secureweb16-ai-email-assistant'); break;
            case 'no_imap': $msg_text = __('The IMAP extension is not enabled on your server.', 'secureweb16-ai-email-assistant'); $msg_type = 'error'; break;
            case 'deleted': $msg_text = esc_html__('Entry deleted successfully.', 'secureweb16-ai-email-assistant'); break;
            /* translators: %d: number of entries */
            case 'bulk_deleted': $msg_text = sprintf(esc_html__('Deleted %d entries.', 'secureweb16-ai-email-assistant'), intval($_GET['count'] ?? 1)); break;
            case 'settings_saved': $msg_text = __('Settings saved successfully!', 'secureweb16-ai-email-assistant'); break;
            case 'reply_sent': $msg_text = __('Reply sent successfully!', 'secureweb16-ai-email-assistant'); break;
            case 'draft_saved': $msg_text = __('Draft saved to your email account!', 'secureweb16-ai-email-assistant'); break;
            case 'logs_cleared': $msg_text = __('Debug logs cleared successfully.', 'secureweb16-ai-email-assistant'); break;
        }
        if ($msg_text) echo '<div class="' . esc_attr($msg_type) . '"><p>' . esc_html($msg_text) . '</p></div>';
    }
    if (isset($error_msg)) {
        echo '<div class="error"><p>' . esc_html($error_msg) . '</p></div>';
    }

    // Navigation Tabs
    if ($action === 'list') {
        echo '<h2 class="nav-tab-wrapper">';
        echo '<a href="' . esc_url(admin_url('admin.php?page=secuemdr-emails&tab=imap')) . '" class="nav-tab ' . ($current_tab === 'imap' ? 'nav-tab-active' : '') . '">' . esc_html__('IMAP Emails', 'secureweb16-ai-email-assistant') . '</a>';
        echo '<a href="' . esc_url(admin_url('admin.php?page=secuemdr-emails&tab=settings')) . '" class="nav-tab ' . ($current_tab === 'settings' ? 'nav-tab-active' : '') . '">' . esc_html__('Settings', 'secureweb16-ai-email-assistant') . '</a>';
        echo '<a href="' . esc_url(admin_url('admin.php?page=secuemdr-emails&tab=logs')) . '" class="nav-tab ' . ($current_tab === 'logs' ? 'nav-tab-active' : '') . '">' . esc_html__('Logs', 'secureweb16-ai-email-assistant') . '</a>';
        echo '</h2>';
    }

    if ($action === 'reply' && $id) {
        secuemdr_reply_page($id);
    } elseif ($action === 'view' && $id) {
        secuemdr_view_page($id);
    } else {
        if ($current_tab === 'settings') {
            secuemdr_settings_page();
        } elseif ($current_tab === 'logs') {
            secuemdr_logs_page();
        } else {
            secuemdr_list_page($current_tab);
        }
    }

    echo '</div>';
    
    echo '<style>
        .secuemdr-badge { padding: 2px 8px; border-radius: 4px; font-size: 11px; font-weight: bold; margin-right: 5px; }
        .secuemdr-unread { background: #d63638; color: #fff; }
        .secuemdr-read { background: #72aee6; color: #fff; }
        .secuemdr-replied { background: #00a32a; color: #fff; }
        .secuemdr-draft { background: #dba617; color: #fff; }
        .secuemdr-not-generated { background: #ccc; color: #333; }
        .secuemdr-msg-box { background: #f0f0f1; padding: 15px; border-left: 4px solid #0073aa; margin-bottom: 20px; }
        .tablenav .actions { margin-bottom: 5px; }
    </style>';
}

function secuemdr_settings_page() {
    $email = get_option('secuemdr_email_user');
    $pass  = get_option('secuemdr_email_pass');
    $key   = get_option('secuemdr_openai_key');
    $context = get_option('secuemdr_ai_context');
    $sig_text = get_option('secuemdr_signature_text');
    $sig_img  = get_option('secuemdr_signature_image');

    echo '<h2>' . esc_html__('Configuration Settings', 'secureweb16-ai-email-assistant') . '</h2>';
    echo '<form method="post">';
    wp_nonce_field('secuemdr_save_settings_nonce');
    echo '<table class="form-table">';
    echo '<tr><th scope="row">' . esc_html__('IMAP Email (Gmail)', 'secureweb16-ai-email-assistant') . '</th><td><input type="email" name="secuemdr_email_user" value="' . esc_attr($email) . '" class="regular-text"></td></tr>';
    echo '<tr><th scope="row">' . esc_html__('Gmail App Password', 'secureweb16-ai-email-assistant') . '</th><td><input type="password" name="secuemdr_email_pass" value="' . esc_attr($pass) . '" class="regular-text"></td></tr>';
    echo '<tr><th scope="row">' . esc_html__('OpenAI API Key', 'secureweb16-ai-email-assistant') . '</th><td><input type="password" name="secuemdr_openai_key" value="' . esc_attr($key) . '" class="regular-text"></td></tr>';
    echo '<tr><th scope="row">' . esc_html__('AI Response Context / Points', 'secureweb16-ai-email-assistant') . '</th><td><textarea name="secuemdr_ai_context" rows="6" cols="50" class="large-text" placeholder="' . esc_attr__('Add points you want the AI to include in replies (e.g., pricing, services, response time)...', 'secureweb16-ai-email-assistant') . '">' . esc_textarea($context) . '</textarea></td></tr>';
    
    echo '<tr><th scope="row">' . esc_html__('Signature Text', 'secureweb16-ai-email-assistant') . '</th><td><textarea name="secuemdr_signature_text" rows="4" cols="50" class="large-text" placeholder="' . esc_attr__('Regards, [Your Name]', 'secureweb16-ai-email-assistant') . '">' . esc_textarea($sig_text) . '</textarea></td></tr>';
    
    echo '<tr><th scope="row">' . esc_html__('Signature Image', 'secureweb16-ai-email-assistant') . '</th><td>';
    echo '<input type="text" name="secuemdr_signature_image" id="secuemdr_signature_image" value="' . esc_attr($sig_img) . '" class="regular-text"> ';
    echo '<button type="button" class="button" id="secuemdr_upload_sig_img">' . esc_html__('Upload/Choose Image', 'secureweb16-ai-email-assistant') . '</button>';
    echo '<div id="secuemdr_sig_img_preview" style="margin-top:10px;">' . ($sig_img ? '<img src="'.esc_url($sig_img).'" style="max-width:150px;">' : '') . '</div>';
    echo '</td></tr>';
echo '<tr><th colspan="2"><h3>' . esc_html__('Filtering & Spam Prevention', 'secureweb16-ai-email-assistant') . '</h3></th></tr>';
    $excluded = get_option('secuemdr_excluded_senders');
    $keywords = get_option('secuemdr_spam_keywords');
    echo '<tr><th scope="row">' . esc_html__('Exclude Senders', 'secureweb16-ai-email-assistant') . '</th><td><textarea name="secuemdr_excluded_senders" rows="3" cols="50" class="large-text" placeholder="' . esc_attr__('e.g., spam@domain.com, noreply@, system@', 'secureweb16-ai-email-assistant') . '">' . esc_textarea($excluded) . '</textarea><p class="description">' . esc_html__('Comma-separated emails or domains to skip.', 'secureweb16-ai-email-assistant') . '</p></td></tr>';
    echo '<tr><th scope="row">' . esc_html__('Spam Keywords', 'secureweb16-ai-email-assistant') . '</th><td><textarea name="secuemdr_spam_keywords" rows="3" cols="50" class="large-text" placeholder="' . esc_attr__('e.g., offer, lucky, lottery, viagra', 'secureweb16-ai-email-assistant') . '">' . esc_textarea($keywords) . '</textarea><p class="description">' . esc_html__('Comma-separated words. If found in subject or body, email is skipped.', 'secureweb16-ai-email-assistant') . '</p></td></tr>';
    
    echo '<tr><th colspan="2"><h3>' . esc_html__('Advanced Options', 'secureweb16-ai-email-assistant') . '</h3></th></tr>';
    $draft_enabled = get_option('secuemdr_enable_draft_save');
    $auto_draft_enabled = get_option('secuemdr_auto_generate_on_fetch');
    echo '<tr><th scope="row">' . esc_html__('Enable Save as Draft', 'secureweb16-ai-email-assistant') . '</th><td><label><input type="checkbox" name="secuemdr_enable_draft_save" value="1" ' . checked(1, $draft_enabled, false) . '> ' . esc_html__('Enable "Save as Draft" option in reply box', 'secureweb16-ai-email-assistant') . '</label></td></tr>';
    echo '<tr><th scope="row">' . esc_html__('Auto-generate on Fetch', 'secureweb16-ai-email-assistant') . '</th><td><label><input type="checkbox" name="secuemdr_auto_generate_on_fetch" value="1" ' . checked(1, $auto_draft_enabled, false) . '> ' . esc_html__('Auto-generate AI Draft and sync to Gmail whenever new emails are fetched', 'secureweb16-ai-email-assistant') . '</label></td></tr>';

    echo '<tr><th scope="row">' . esc_html__('Connect Account', 'secureweb16-ai-email-assistant') . '</th><td>';
    echo '<button type="button" id="secuemdr-google-login-btn" class="button" onclick="secuemdrLoginGoogle()">';
    echo esc_html__('Login with Google to Link Gmail', 'secureweb16-ai-email-assistant') . '</button>';
    echo '<p class="description"><strong>' . esc_html__('Note:', 'secureweb16-ai-email-assistant') . '</strong> ' . esc_html__('Login with Google will auto-fill your email. However, you MUST still provide a "Gmail App Password" below for the plugin to fetch emails in the background.', 'secureweb16-ai-email-assistant') . '</p>';
    echo '</td></tr>';

    echo '</table>';
    echo '<p class="submit"><input type="submit" name="secuemdr_save_settings" class="button button-primary" value="' . esc_attr__('Save Settings', 'secureweb16-ai-email-assistant') . '"></p>';
    echo '</form>';

    echo '<script>
    jQuery(document).ready(function($){
        $("#secuemdr_upload_sig_img").click(function(e) {
            e.preventDefault();
            var frame = wp.media({
                title: "Select or Upload Signature Image",
                button: { text: "Use this image" },
                multiple: false
            });
            frame.on("select", function() {
                var attachment = frame.state().get("selection").first().toJSON();
                $("#secuemdr_signature_image").val(attachment.url);
                $("#secuemdr_sig_img_preview").html(\'<img src="\' + attachment.url + \'" style="max-width:150px;">\');
            });
            frame.open();
        });
    });

    // Firebase Initialization and Login
    async function secuemdrLoginGoogle() {
        const btn = document.getElementById("secuemdr-google-login-btn");
        const originalText = btn.innerHTML;

        if (typeof firebase === "undefined") {
            alert("Firebase SDK not loaded. Please check your internet connection.");
            return;
        }

        if (!firebase.apps.length) {
            try {
                firebase.initializeApp(SECUEMDR_DATA.firebase);
            } catch (e) {
                alert("Firebase Initialization Error: " + e.message);
                return;
            }
        }

        btn.disabled = true;
        btn.innerHTML = "Opening Google...";

        const auth = firebase.auth();
        const provider = new firebase.auth.GoogleAuthProvider();

        try {
            const result = await auth.signInWithPopup(provider);
            const user = result.user;
            
            // Auto-fill the email field
            document.querySelector("input[name=\'secuemdr_email_user\']").value = user.email;
            
            alert("Successfully connected to: " + user.email + "\n\nDon\'t forget to click \'Save Settings\' at the bottom.");
            
            btn.innerHTML = "Connected (" + user.email + ")";
            btn.classList.add("button-disabled");
        } catch (error) {
            console.error(error);
            alert("Login error: " + error.message);
            btn.disabled = false;
            btn.innerHTML = originalText;
        }
    }
    </script>';
}

function secuemdr_list_page($tab) {
    $entries = secuemdr_get_all_entries();

    echo '<form method="post">';
    echo '<div class="tablenav top">';
    
    echo '<div class="alignleft actions bulkactions">';
    echo '<select name="secuemdr_bulk_action">';
    echo '<option value="-1">' . esc_html__('Bulk Actions', 'secureweb16-ai-email-assistant') . '</option>';
    echo '<option value="delete">' . esc_html__('Delete', 'secureweb16-ai-email-assistant') . '</option>';
    echo '</select>';
    echo '<input type="submit" class="button action" value="' . esc_attr__('Apply', 'secureweb16-ai-email-assistant') . '">';
    echo '</div>';

    if ($tab === 'imap') {
        echo '<div class="alignright actions">';
        $fetch_url = wp_nonce_url(admin_url('admin.php?page=secuemdr-emails&tab=imap&fetch=now'), 'secuemdr_fetch_now');
        echo '<a href="' . esc_url($fetch_url) . '" class="button button-primary secuemdr-fetch-btn">' . esc_html__('Fetch Emails Now', 'secureweb16-ai-email-assistant') . '</a>';
        echo '<span class="secuemdr-loading-msg" style="display:none; margin-left:10px; font-style:italic;">' . esc_html__('Fetching and generating drafts... please wait.', 'secureweb16-ai-email-assistant') . '</span>';
        echo '</div>';
        
        echo '<script>
        jQuery(document).ready(function($){
            $(".secuemdr-fetch-btn").click(function(){
                $(this).hide();
                $(".secuemdr-loading-msg").show();
            });
        });
        </script>';
    }
    
    wp_nonce_field('secuemdr_bulk_action_nonce');
    echo '</div>';

    echo '<table class="wp-list-table widefat fixed striped">';
    echo '<thead><tr>';
    echo '<td id="cb" class="manage-column column-cb check-column"><input id="cb-select-all-1" type="checkbox"></td>';
    echo '<th width="150">' . esc_html__('Date', 'secureweb16-ai-email-assistant') . '</th><th>' . esc_html__('From', 'secureweb16-ai-email-assistant') . '</th><th>' . esc_html__('Subject', 'secureweb16-ai-email-assistant') . '</th><th>' . esc_html__('Status', 'secureweb16-ai-email-assistant') . '</th><th>' . esc_html__('Actions', 'secureweb16-ai-email-assistant') . '</th>';
    echo '</tr></thead>';
    echo '<tbody>';

    if (empty($entries)) {
        echo '<tr><td colspan="6">No entries found.</td></tr>';
    } else {
        foreach ($entries as $entry) {
            $view_url = admin_url('admin.php?page=secuemdr-emails&tab=' . $tab . '&action=view&id=' . $entry->id);
            $reply_url = admin_url('admin.php?page=secuemdr-emails&tab=' . $tab . '&action=reply&id=' . $entry->id);
            $delete_url = wp_nonce_url(admin_url('admin.php?page=secuemdr-emails&tab=' . $tab . '&action=delete&id=' . $entry->id), 'secuemdr_delete_action_' . $entry->id);
            
            echo '<tr>';
            echo '<th scope="row" class="check-column"><input type="checkbox" name="secuemdr_entry_ids[]" value="' . esc_attr($entry->id) . '"></th>';
            echo '<td>' . esc_html($entry->created_at) . '</td>';
            echo '<td>' . esc_html($entry->email_from) . '</td>';
            echo '<td>' . esc_html($entry->subject) . '</td>';
            echo '<td>';
            if (!$entry->is_read) echo '<span class="secuemdr-badge secuemdr-unread">' . esc_html__('Unread', 'secureweb16-ai-email-assistant') . '</span>';
            else echo '<span class="secuemdr-badge secuemdr-read">' . esc_html__('Read', 'secureweb16-ai-email-assistant') . '</span>';
            if ($entry->is_replied) echo '<span class="secuemdr-badge secuemdr-replied">' . esc_html__('Replied', 'secureweb16-ai-email-assistant') . '</span>';
            
            // Check for draft
            if (!$entry->is_replied && function_exists('secuemdr_get_draft')) {
                $draft = secuemdr_get_draft($entry->id);
                if ($draft && !empty($draft->draft)) {
                    echo '<span class="secuemdr-badge secuemdr-draft">' . esc_html__('Draft Generated', 'secureweb16-ai-email-assistant') . '</span>';
                } else {
                    echo '<span class="secuemdr-badge secuemdr-not-generated">' . esc_html__('Not Generated', 'secureweb16-ai-email-assistant') . '</span>';
                }
            }
            echo '</td>';
            echo '<td>';
            echo '<a href="' . esc_url($view_url) . '" class="button button-small">' . esc_html__('View', 'secureweb16-ai-email-assistant') . '</a> ';
            echo '<a href="' . esc_url($reply_url) . '" class="button button-small button-primary">' . esc_html__('Reply', 'secureweb16-ai-email-assistant') . '</a> ';
            echo '<a href="' . esc_url($delete_url) . '" class="button button-small" onclick="return confirm(\'' . esc_js(__('Delete this entry?', 'secureweb16-ai-email-assistant')) . '\')">' . esc_html__('Delete', 'secureweb16-ai-email-assistant') . '</a>';
            echo '</td>';
            echo '</tr>';
        }
    }

    echo '</tbody></table>';
    echo '</form>';
    
    echo '<script>
    document.getElementById("cb-select-all-1").onchange = function() {
        var checkboxes = document.getElementsByName("secuemdr_entry_ids[]");
        for (var i = 0; i < checkboxes.length; i++) {
            checkboxes[i].checked = this.checked;
        }
    };
    </script>';
}

function secuemdr_view_page($id) {
    secuemdr_update_status($id, 'is_read', 1);
    $submission = secuemdr_get_submission_by_id($id);
    
    if (!$submission) {
        echo '<p>Submission not found.</p>';
        return;
    }

    /* translators: %d: entry ID */
    echo '<h2>' . sprintf(esc_html__('View Entry #%d', 'secureweb16-ai-email-assistant'), absint($id)) . '</h2>';
    echo '<p><a href="' . esc_url(admin_url('admin.php?page=secuemdr-emails&tab=imap')) . '" class="button">' . esc_html__('Back to List', 'secureweb16-ai-email-assistant') . '</a> ';
    echo '<a href="' . esc_url(admin_url('admin.php?page=secuemdr-emails&tab=imap&action=reply&id=' . absint($id))) . '" class="button button-primary">' . esc_html__('Proceed to Reply', 'secureweb16-ai-email-assistant') . '</a></p>';

    echo '<div class="secuemdr-msg-box">';
    echo '<strong>' . esc_html__('Created At:', 'secureweb16-ai-email-assistant') . '</strong> ' . esc_html($submission->created_at) . '<br>';
    echo '<strong>' . esc_html__('From:', 'secureweb16-ai-email-assistant') . '</strong> ' . esc_html($submission->email_from) . '<br>';
    echo '<strong>' . esc_html__('Subject:', 'secureweb16-ai-email-assistant') . '</strong> ' . esc_html($submission->subject) . '<hr>';
    
    echo nl2br(esc_html($submission->message));
    echo '</div>';
}

function secuemdr_reply_page($id) {
    secuemdr_update_status($id, 'is_read', 1);

    $submission = secuemdr_get_submission_by_id($id);
    if (!$submission) {
        echo '<p>Submission not found.</p>';
        return;
    }

    $draft_row = secuemdr_get_draft($id);
    $draft_content = $draft_row ? $draft_row->draft : '';

    $is_regenerate = isset($_POST['secuemdr_regenerate_ai']);
    if ($is_regenerate) {
        check_admin_referer('secuemdr_send_reply_action');
    }

    if (empty($draft_content) || $is_regenerate) {
        $draft_content = secuemdr_create_and_save_draft($id, secuemdr_extract_email($submission->email_from), $submission->subject, $submission->message);
    }

    /* translators: %d: entry ID */
    echo '<h2>' . sprintf(esc_html__('Reply to Entry #%d', 'secureweb16-ai-email-assistant'), absint($id)) . '</h2>';
    echo '<p><a href="' . esc_url(admin_url('admin.php?page=secuemdr-emails&tab=imap')) . '" class="button">' . esc_html__('Back to List', 'secureweb16-ai-email-assistant') . '</a> ';
    echo '<a href="' . esc_url(admin_url('admin.php?page=secuemdr-emails&tab=imap&action=view&id=' . absint($id))) . '" class="button">' . esc_html__('View Submission', 'secureweb16-ai-email-assistant') . '</a></p>';
    
    echo '<form method="post">';
    wp_nonce_field('secuemdr_send_reply_action');
    
    echo '<table class="form-table">';
    echo '<tr><th>' . esc_html__('To', 'secureweb16-ai-email-assistant') . '</th><td><input type="email" name="reply_to" value="' . esc_attr(secuemdr_extract_email($submission->email_from)) . '" class="regular-text"></td></tr>';
    echo '<tr><th>' . esc_html__('Subject', 'secureweb16-ai-email-assistant') . '</th><td><input type="text" name="reply_subject" value="Re: ' . esc_attr($submission->subject) . '" class="regular-text"></td></tr>';
    echo '<tr><th>' . esc_html__('AI Draft', 'secureweb16-ai-email-assistant') . '</th><td>';
    echo '<textarea name="reply_body" rows="12" cols="50" class="large-text">' . esc_textarea($draft_content) . '</textarea>';
    echo '</td></tr>';
    echo '</table>';
    
    echo '<p class="submit">';
    echo '<input type="submit" name="secuemdr_send_reply" class="button button-primary" value="' . esc_attr__('Send Reply Now', 'secureweb16-ai-email-assistant') . '"> ';
    
    if (get_option('secuemdr_enable_draft_save')) {
        echo '<input type="submit" name="secuemdr_save_as_draft" class="button" value="' . esc_attr__('Save as Draft', 'secureweb16-ai-email-assistant') . '"> ';
    }
    
    echo '<input type="submit" name="secuemdr_regenerate_ai" class="button" value="' . esc_attr__('Regenerate AI Draft', 'secureweb16-ai-email-assistant') . '">';
    echo '</p>';
    echo '</form>';
}
function secuemdr_logs_page() {
    $logs = secuemdr_get_debug_logs(100);
    $clear_url = wp_nonce_url(admin_url('admin.php?page=secuemdr-emails&tab=logs&clear_logs=yes'), 'secuemdr_clear_logs_nonce');

    echo '<div style="display:flex; justify-content:space-between; align-items:center;">';
    echo '<h2>' . esc_html__('Debug Logs', 'secureweb16-ai-email-assistant') . '</h2>';
    echo '<a href="' . esc_url($clear_url) . '" class="button" onclick="return confirm(\'' . esc_js(__('Clear all logs?', 'secureweb16-ai-email-assistant')) . '\')">' . esc_html__('Clear Logs', 'secureweb16-ai-email-assistant') . '</a>';
    echo '</div>';

    echo '<table class="wp-list-table widefat fixed striped">';
    echo '<thead><tr><th width="180">' . esc_html__('Timestamp', 'secureweb16-ai-email-assistant') . '</th><th width="100">' . esc_html__('Type', 'secureweb16-ai-email-assistant') . '</th><th>' . esc_html__('Message', 'secureweb16-ai-email-assistant') . '</th></tr></thead>';
    echo '<tbody>';

    if (empty($logs)) {
        echo '<tr><td colspan="3">' . esc_html__('No logs found.', 'secureweb16-ai-email-assistant') . '</td></tr>';
    } else {
        foreach ($logs as $log) {
            $type_style = '';
            switch ($log->log_type) {
                case 'error': $type_style = 'color:#d63638; font-weight:bold;'; break;
                case 'success': $type_style = 'color:#00a32a; font-weight:bold;'; break;
                case 'warning': $type_style = 'color:#dba617; font-weight:bold;'; break;
            }
            echo '<tr>';
            echo '<td>' . esc_html($log->created_at) . '</td>';
            echo '<td style="' . esc_attr($type_style) . '">' . esc_html(strtoupper($log->log_type)) . '</td>';
            echo '<td>' . esc_html($log->message) . '</td>';
            echo '</tr>';
        }
    }
    echo '</tbody></table>';
}
