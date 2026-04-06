<?php
if (!defined('ABSPATH')) exit;

function secuemdr_generate_ai_draft($subject, $body) {
    $api_key = get_option('secuemdr_openai_key');
    if (!$api_key) {
        secuemdr_log('OpenAI API Key not configured.', 'warning');
        return "Error: OpenAI API Key not configured in Settings.";
    }

    $context = get_option('secuemdr_ai_context');

    $messages = [
        [
            'role' => 'system', 
            'content' => 'You are a professional assistant helping to reply to customer inquiries via email. Write a helpful, professional, and concise reply. ' . 
                         'IMPORTANT: Do NOT use placeholders like [Your Name] or <Your Name>. Just provide the text. ' .
                         ($context ? " Please follow these additional instructions/context: $context" : "")
        ],
        [
            'role' => 'user', 
            'content' => "Subject: $subject\n\nMessage Content: $body\n\nWrite a reply to this email."
        ]
    ];

    $response = wp_remote_post('https://api.openai.com/v1/chat/completions', [
        'headers' => [
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type'  => 'application/json',
        ],
        'body'    => json_encode([
            'model'    => 'gpt-4o',
            'messages' => $messages,
            'temperature' => 0.7,
        ]),
        'timeout' => 30,
    ]);


    if (is_wp_error($response)) {
        $error_msg = $response->get_error_message();
        secuemdr_log("OpenAI API Connection Error: $error_msg", 'error');
        return "Error: " . $error_msg;
    }

    $body_res = json_decode(wp_remote_retrieve_body($response), true);

    if (isset($body_res['choices'][0]['message']['content'])) {
        $draft = trim($body_res['choices'][0]['message']['content']);
        
        // Remove common AI placeholder markers like <Your Name>, [Your Name], etc.
        $draft = preg_replace('/<[^>]+>/', '', $draft);
        $draft = preg_replace('/\[[^\]]+\]/', '', $draft);
        
        secuemdr_log('AI draft generated successfully.', 'success');
        return $draft;
    }

    $error_msg = $body_res['error']['message'] ?? 'Unknown error';
    secuemdr_log("OpenAI API returned an error: $error_msg", 'error');
    return "Error: Could not generate draft. " . $error_msg;
}

/**
 * Main helper to generate, save locally, and sync to IMAP Drafts
 */
function secuemdr_create_and_save_draft($log_id, $to, $subject, $body, $imap_connection = null) {
    // 1. Generate AI Draft
    $draft_content = secuemdr_generate_ai_draft($subject, $body);
    if (0 === strpos($draft_content, 'Error:')) {
        return false;
    }

    // 2. Append Signature
    $sig_text = get_option('secuemdr_signature_text');
    $sig_img  = get_option('secuemdr_signature_image');
    
    if ($sig_text || $sig_img) {
        $draft_content .= "\n\n--\n";
        if ($sig_text) {
            $draft_content .= $sig_text;
        }
        if ($sig_img) {
            $draft_content .= "\n" . '<img src="' . esc_url($sig_img) . '" style="max-width:200px;">';
        }
    }

    // 3. Save Locally
    if (function_exists('secuemdr_save_draft')) {
        secuemdr_save_draft($log_id, $to, $subject, $draft_content);
    }

    // 4. Sync to IMAP Drafts if enabled
    if (get_option('secuemdr_enable_draft_save')) {
        $host = '{imap.gmail.com:993/imap/ssl}[Gmail]/Drafts';
        $user = get_option('secuemdr_email_user');
        $pass = get_option('secuemdr_email_pass');
        
        if ($user && $pass) {
            $inbox = $imap_connection;
            $closed_on_finish = false;

            if (!$inbox) {
                $inbox = secuemdr_imap_connect($host);
                $closed_on_finish = true;
            }

            if ($inbox) {
                $html_message = nl2br($draft_content);
                $msg = "To: $to\r\n" .
                       "Subject: $subject\r\n" .
                       "MIME-Version: 1.0\r\n" .
                       "Content-Type: text/html; charset=UTF-8\r\n" .
                       "\r\n" .
                       $html_message;
                
                imap_append($inbox, $host, $msg);
                if ($closed_on_finish) {
                    imap_close($inbox);
                }
            }
        }
    }

    return $draft_content;
}
