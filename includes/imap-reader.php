<?php
if (!defined('ABSPATH')) exit;

/**
 * Centralized IMAP connection helper with validation
 */
function sw16ea_imap_connect($custom_host = null) {
    if (!function_exists('imap_open')) return false;

    $username = get_option('sw16ea_email_user');
    $password = get_option('sw16ea_email_pass');
    $hostname = $custom_host ?: '{imap.gmail.com:993/imap/ssl}INBOX';

    if (!$username || !$password) {
        sw16ea_log('IMAP credentials missing. Please set your Gmail App Password in Settings.', 'warning');
        return false;
    }

    if (strlen($password) < 8) {
        sw16ea_log('Invalid IMAP password. App Passwords should be 16 characters.', 'warning');
        return false;
    }

    $inbox = @imap_open($hostname, $username, $password);

    if (!$inbox) {
        $error = imap_last_error();
        // If we hit "Too many login failures", let's log it clearly and avoid spamming
        sw16ea_log("Failed IMAP connection ($username): $error", 'error');
        return false;
    }

    return $inbox;
}

/**
 * Read unseen emails from the server and save them to the DB.
 */
function sw16ea_read_emails() {
    $inbox = sw16ea_imap_connect();
    if (!$inbox) return;

    sw16ea_log('IMAP connection opened successfully.', 'success');
    $emails = imap_search($inbox, 'UNSEEN');

    if (!$emails) {
        sw16ea_log('No unseen emails found.', 'info');
        imap_close($inbox);
        return;
    }

    sw16ea_log(sprintf('Found %d unseen emails.', count($emails)), 'info');

    foreach ($emails as $email_number) {
        $overview = imap_fetch_overview($inbox, $email_number, 0);
        $subject = $overview[0]->subject ?? '';
        $from    = $overview[0]->from ?? '';
        $body    = sw16ea_get_combined_body($inbox, $email_number);

        // Filtering logic
        if (sw16ea_is_filtered_email($from, $subject, $body)) {
            imap_setflag_full($inbox, $email_number, "\\Seen");
            continue;
        }

        // Save the submission
        $id = sw16ea_save_submission($subject, $from, $body);
        sw16ea_log("Saved new submission #$id from $from", 'info');

        // Auto-generate AI Draft if enabled
        if (get_option('sw16ea_auto_generate_on_fetch')) {
            $to = sw16ea_extract_email($from);
            sw16ea_log("Auto-generating AI draft for #$id", 'info');
            sw16ea_create_and_save_draft($id, $to, $subject, $body, $inbox);
        }

        imap_setflag_full($inbox, $email_number, "\\Seen");
    }

    imap_close($inbox);
}

/**
 * Check if an email should be filtered (Spam, Marketing, No-Reply)
 */
function sw16ea_is_filtered_email($from, $subject, $body) {
    $from = strtolower($from);
    $subject = strtolower($subject);
    $body = strtolower($body);

    // 1. Built-in hardcoded filters
    $blacklist_senders = ['no-reply', 'noreply', 'mailer-daemon', 'marketing', 'newsletter', 'spam', 'promotions'];
    foreach ($blacklist_senders as $bad_sender) {
        if (strpos($from, $bad_sender) !== false) return true;
    }

    // 2. User-defined excluded senders
    $user_excluded = get_option('sw16ea_excluded_senders');
    if ($user_excluded) {
        $excluded_array = array_map('trim', explode(',', strtolower($user_excluded)));
        foreach ($excluded_array as $ex) {
            if ($ex && strpos($from, $ex) !== false) return true;
        }
    }

    // 3. User-defined spam keywords (Subject/Body)
    $spam_keywords = get_option('sw16ea_spam_keywords');
    if ($spam_keywords) {
        $keywords_array = array_map('trim', explode(',', strtolower($spam_keywords)));
        foreach ($keywords_array as $word) {
            if ($word && (strpos($subject, $word) !== false || strpos($body, $word) !== false)) return true;
        }
    }
    return false;
}

/**
 * Get the most readable body from a multipart IMAP message
 */
function sw16ea_get_combined_body($inbox, $email_num) {
    $structure = imap_fetchstructure($inbox, $email_num);
    
    if (!isset($structure->parts)) {
        // Not multipart
        return sw16ea_get_decoded_part($inbox, $email_num, 1, $structure);
    } else {
        // Multipart - find the best part (Plain Text preferred for now, or HTML stripped)
        return sw16ea_parse_multipart($inbox, $email_num, $structure->parts);
    }
}

/**
 * Recursively parse multipart structures
 */
function sw16ea_parse_multipart($inbox, $email_num, $parts, $prefix = "") {
    $data = "";
    foreach ($parts as $index => $part) {
        $part_num = $prefix . ($index + 1);
        
        if ($part->type == 1) { // TYPEMULTIPART
            $data .= sw16ea_parse_multipart($inbox, $email_num, $part->parts, $part_num . ".");
        } elseif ($part->type == 0) { // TYPETEXT
            // We prefer Plain Text (subtype 0) or HTML (subtype 1)
            $content = sw16ea_get_decoded_part($inbox, $email_num, $part_num, $part);
            if ($part->ifparameters) {
                // Check if it's an attachment disguised as text? Usually type 0 is fine.
            }
            $data .= $content;
        }
        
        // If we found significant content, we can stop if we only want one part
        // But for "nested/replied", sometimes we want to combine or just find the best.
        // For simplicity, we combine text parts here.
    }
    return $data;
}

/**
 * Decode content based on encoding type
 */
function sw16ea_get_decoded_part($inbox, $email_num, $part_num, $part) {
    $data = imap_fetchbody($inbox, $email_num, $part_num);
    
    // Decode
    if ($part->encoding == 3) { // BASE64
        $data = base64_decode($data);
    } elseif ($part->encoding == 4) { // QUOTED-PRINTABLE
        $data = quoted_printable_decode($data);
    }
    
    // Convert charset if necessary (Basic implementation)
    if ($part->ifparameters) {
        foreach ($part->parameters as $param) {
            if (strtolower($param->attribute) == 'charset' && strtolower($param->value) != 'utf-8') {
                $data = mb_convert_encoding($data, 'UTF-8', $param->value);
            }
        }
    }

    // If it's HTML, strip tags for the DB (or keep if desired, but plugin currently strips in sw16ea_save_submission)
    return $data;
}

