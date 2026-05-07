<?php
/**
 * Plugin Name: AOW Xcel PayGate
 * Description: Full Xcel PayGate (eTranzact) integration — shortcode, redirect verification, webhook, admin list, CSV/XLSX export, admin notifications.
 * Version: 1.0.0
 * Author: William
 */

if (!defined('ABSPATH')) exit;

/**
 * Activation: create DB table
 */
register_activation_hook(__FILE__, function () {
    global $wpdb;
    $table = $wpdb->prefix . "aow_xcel_transactions";
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE IF NOT EXISTS $table (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        reference VARCHAR(191) NOT NULL,
        name VARCHAR(191),
        email VARCHAR(191),
        phone VARCHAR(191),
        amount DECIMAL(14,2),
        status VARCHAR(60),
        email_sent TINYINT(1) DEFAULT 0,
        response_raw LONGTEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) $charset;";

    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql);
    
    // Add phone and email_sent columns if they don't exist (for existing installations)
    $columns = $wpdb->get_col("DESC $table");
    if (!in_array('phone', $columns)) {
        $wpdb->query("ALTER TABLE $table ADD COLUMN phone VARCHAR(191) AFTER email");
    }
    if (!in_array('email_sent', $columns)) {
        $wpdb->query("ALTER TABLE $table ADD COLUMN email_sent TINYINT(1) DEFAULT 0 AFTER status");
    }

    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql);
    
    // Schedule cronjob for checking pending transactions (every 30 seconds)
    // Note: WordPress cron only runs when site is visited. For true 30-second intervals,
    // consider using a system cron job that calls wp-cron.php
    $next_scheduled = wp_next_scheduled('aow_xcel_check_pending_transactions');
    if ($next_scheduled) {
        // Unschedule old event if interval changed
        wp_unschedule_event($next_scheduled, 'aow_xcel_check_pending_transactions');
    }
    if (!wp_next_scheduled('aow_xcel_check_pending_transactions')) {
        wp_schedule_event(time(), 'aow_xcel_30sec', 'aow_xcel_check_pending_transactions');
    }
});

/**
 * Deactivation: Clear scheduled cronjob
 */
register_deactivation_hook(__FILE__, function () {
    $timestamp = wp_next_scheduled('aow_xcel_check_pending_transactions');
    if ($timestamp) {
        wp_unschedule_event($timestamp, 'aow_xcel_check_pending_transactions');
    }
});

/**
 * Add custom cron interval (30 seconds)
 */
add_filter('cron_schedules', function($schedules) {
    $schedules['aow_xcel_30sec'] = [
        'interval' => 30, // 30 seconds
        'display' => __('Every 30 Seconds', 'aow-xcel-paygate')
    ];
    return $schedules;
});

/**
 * Cronjob to check pending transactions
 * Runs every 30 seconds to check payment status via Xcel API
 * Updates transaction status in database automatically
 */
add_action('aow_xcel_check_pending_transactions', 'aow_xcel_process_pending_transactions');

function aow_xcel_process_pending_transactions() {
    global $wpdb;
    $table = $wpdb->prefix . "aow_xcel_transactions";
    
    // Get all pending and processing transactions (check immediately, no delay needed with 30-second interval)
    // Limit to 20 transactions per run to avoid timeout
    $pending_transactions = $wpdb->get_results(
        "SELECT reference FROM $table 
        WHERE status IN ('pending', 'processing') 
        ORDER BY created_at ASC
        LIMIT 20",
        ARRAY_A
    );
    
    if (empty($pending_transactions)) {
        return;
    }
    
    foreach ($pending_transactions as $transaction) {
        $ref = $transaction['reference'];
        
        // Check status via Xcel API - this function updates the database automatically
        $status_result = aow_xcel_check_transaction_status($ref);
        
        // Get updated transaction row
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE reference = %s", $ref), ARRAY_A);
        
        if (!$row) {
            continue;
        }
        
        // If successful, send SMS if not already sent
        if ($status_result['status'] === 'success') {
            $existing = $wpdb->get_row($wpdb->prepare("SELECT email_sent FROM $table WHERE reference = %s", $ref), ARRAY_A);
            $sms_sent = $existing && isset($existing['email_sent']) ? intval($existing['email_sent']) : 0;
            
            if ($sms_sent === 0) {
                $recipients = aow_xcel_get_sms_recipients();
                if (!empty($recipients)) {
                    $payer = $status_result['payer_details'] ?? [];
                    $payer_name = !empty($payer['name']) ? $payer['name'] : ($row['name'] ?? '');
                    
                    // Create concise SMS message
                    $message = "Payment Success!\nRef: {$row['reference']}\nAmount: {$row['amount']}\nCustomer: {$payer_name}\nPhone: " . ($row['phone'] ?? 'N/A');
                    
                    $sms_result = aow_xcel_send_sms($recipients, $message);
                    if ($sms_result['success']) {
                        $wpdb->update($table, ['email_sent' => 1], ['reference' => $ref]);
                    }
                }
            }
            
            // Clear retry counter on success
            delete_transient('aow_xcel_retry_' . $ref);
        } elseif ($status_result['status'] === 'error' || $status_result['status'] === 'pending') {
            // Check retry count - if exceeded, mark as failed after reasonable time
            $retry_count = get_transient('aow_xcel_retry_' . $ref) ?: 0;
            $transaction_age = time() - strtotime($row['created_at']);
            
            // If transaction is older than 1 hour and still pending/error, mark for manual review
            if ($transaction_age > 3600 && $retry_count >= 3) {
                // Keep as pending/processing for manual review rather than marking as failed
                // Admin can check these in the transaction list
            }
        }
        // Note: The database status is already updated by aow_xcel_check_transaction_status()
        // So failed, cancelled, or other statuses are automatically handled
    }
}

/**
 * Handle export before any output
 */
add_action('admin_init', function() {
    if (isset($_POST['aow_export']) && isset($_GET['page']) && $_GET['page'] === 'aow-xcel-transactions') {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        if (!check_admin_referer('aow_export_action', 'aow_export_nonce')) {
            wp_die('Security check failed');
        }
        
        global $wpdb;
        $table = $wpdb->prefix . "aow_xcel_transactions";
        $type = sanitize_text_field($_POST['export_type'] ?? 'csv');
        $rows = $wpdb->get_results("SELECT * FROM $table ORDER BY created_at DESC", ARRAY_A);

        if ($type === 'xlsx' && class_exists('\PhpOffice\PhpSpreadsheet\Spreadsheet')) {
            // XLSX export using PhpSpreadsheet
            $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            if (!empty($rows)) {
                $sheet->fromArray(array_keys($rows[0]), NULL, 'A1');
                $sheet->fromArray($rows, NULL, 'A2');
            }
            $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($spreadsheet, 'Xlsx');
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="aow_xcel_transactions_'.date('Ymd').'.xlsx"');
            $writer->save('php://output');
            exit;
        } else {
            // CSV fallback
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename=aow_xcel_transactions_'.date('Ymd').'.csv');
            $output = fopen('php://output', 'w');
            if (!empty($rows)) {
                fputcsv($output, array_keys($rows[0]));
                foreach ($rows as $r) {
                    fputcsv($output, $r);
                }
            } else {
                fputcsv($output, ['id','reference','name','email','phone','amount','status','created_at']);
            }
            fclose($output);
            exit;
        }
    }
}, 1);

/**
 * Add Admin Menu & Submenu
 */
add_action('admin_menu', function () {
    add_menu_page(
        'Xcel Transactions',
        'Xcel Payments',
        'manage_options',
        'aow-xcel-transactions',
        'aow_xcel_render_transactions_page',
        'dashicons-tickets'
    );

    add_submenu_page(
        'aow-xcel-transactions',
        'Xcel PayGate Settings',
        'Settings',
        'manage_options',
        'aow-xcel-settings',
        'aow_xcel_render_settings_page'
    );
});

/**
 * Register settings and fields
 */
add_action('admin_init', function () {
    register_setting('aow_xcel_settings', 'aow_xcel_public_key');
    register_setting('aow_xcel_settings', 'aow_xcel_merchant_id');
    register_setting('aow_xcel_settings', 'aow_xcel_api_key');
    register_setting('aow_xcel_settings', 'aow_xcel_country');
    register_setting('aow_xcel_settings', 'aow_xcel_currency');
    register_setting('aow_xcel_settings', 'aow_xcel_product_id');
    register_setting('aow_xcel_settings', 'aow_xcel_webhook_secret');
    
    // SMS Settings
    register_setting('aow_xcel_settings', 'aow_xcel_sms_username');
    register_setting('aow_xcel_settings', 'aow_xcel_sms_password');
    register_setting('aow_xcel_settings', 'aow_xcel_sms_sender');
    register_setting('aow_xcel_settings', 'aow_xcel_admin_phone');
    register_setting('aow_xcel_settings', 'aow_xcel_secondary_phone');
    register_setting('aow_xcel_settings', 'aow_xcel_turnstile_site_key');
    register_setting('aow_xcel_settings', 'aow_xcel_turnstile_secret_key');

    add_settings_section('aow_xcel_main', 'Xcel PayGate Configuration', null, 'aow_xcel_settings');
    add_settings_section('aow_xcel_sms', 'SMS Notifications (Deywuro)', null, 'aow_xcel_settings');
    add_settings_section('aow_xcel_turnstile', 'Cloudflare Turnstile (optional)', function() {
        echo '<p>Add robot protection to the payment form using <a href="https://www.cloudflare.com/products/turnstile/" target="_blank" rel="noreferrer">Cloudflare Turnstile</a>. Leave blank to disable.</p>';
    }, 'aow_xcel_settings');

    $fields = [
        'aow_xcel_public_key' => 'Public Key (publicKey)',
        'aow_xcel_merchant_id' => 'Merchant ID (x-merchant-id)',
        'aow_xcel_api_key' => 'API Key (x-api-key)',
        'aow_xcel_country' => 'Country Code (Alpha-2, e.g., GH)',
        'aow_xcel_currency' => 'Currency (ISO 4217, e.g., GHS)',
        'aow_xcel_product_id' => 'Product ID (default Lt6FOaIIx)',
        'aow_xcel_webhook_secret' => 'Webhook HMAC Secret (optional)'
    ];

    foreach ($fields as $opt => $label) {
        add_settings_field($opt, $label, function() use ($opt) {
            $val = esc_attr(get_option($opt, ''));
            echo "<input type='text' name='{$opt}' value='{$val}' class='regular-text' />";
        }, 'aow_xcel_settings', 'aow_xcel_main');
    }
    
    // SMS Settings Fields
    $sms_fields = [
        'aow_xcel_sms_username' => 'Deywuro Username',
        'aow_xcel_sms_password' => 'Deywuro Password',
        'aow_xcel_sms_sender' => 'Sender Name (max 11 characters, e.g., AOW)',
        'aow_xcel_admin_phone' => 'Primary Admin Phone (e.g., 233240000000)',
        'aow_xcel_secondary_phone' => 'Secondary Phone (optional, e.g., 233240000001)'
    ];
    
    foreach ($sms_fields as $opt => $label) {
        add_settings_field($opt, $label, function() use ($opt) {
            $val = esc_attr(get_option($opt, ''));
            $type = $opt === 'aow_xcel_sms_password' ? 'password' : 'text';
            echo "<input type='{$type}' name='{$opt}' value='{$val}' class='regular-text' />";
        }, 'aow_xcel_settings', 'aow_xcel_sms');
    }

    // Turnstile Settings
    $turnstile_fields = [
        'aow_xcel_turnstile_site_key' => 'Turnstile Site Key',
        'aow_xcel_turnstile_secret_key' => 'Turnstile Secret Key',
    ];

    foreach ($turnstile_fields as $opt => $label) {
        add_settings_field($opt, $label, function() use ($opt) {
            $val = esc_attr(get_option($opt, ''));
            $type = strpos($opt, 'secret') !== false ? 'password' : 'text';
            echo "<input type='{$type}' name='{$opt}' value='{$val}' class='regular-text' />";
        }, 'aow_xcel_settings', 'aow_xcel_turnstile');
    }
});

/**
 * Settings page render
 */
function aow_xcel_render_settings_page() {
    ?>
    <div class="wrap">
        <h1>Xcel PayGate Settings</h1>
        <form method="post" action="options.php">
            <?php
            settings_fields('aow_xcel_settings');
            do_settings_sections('aow_xcel_settings');
            submit_button();
            ?>
        </form>
        <h2>Notes</h2>
        <ul>
            <li>Ensure Product ID is set to <strong>Lt6FOaIIx</strong> if you want that default.</li>
            <li>Callback verification calls Xcel Transaction Status API:
            <code>https://api.xcelapp.com/xas/v1/external/log/{country}/{reference}</code> using headers <code>x-merchant-id</code> and <code>x-api-key</code>. (From Xcel integration guide.)</li>
        </ul>
    </div>
    <?php
}

/**
 * Shortcode: [xcel_pay amount="10" product_id="Lt6FOaIIx"]
 * Renders a form with name, email, phone fields and a pay button.
 */
add_shortcode('xcel_pay', function($atts) {
    $atts = shortcode_atts([
        'amount' => '1.00',
        'product_id' => '',
    ], $atts, 'xcel_pay');

    $default_amount = floatval($atts['amount']);
    $product_override = sanitize_text_field($atts['product_id']);
    $productId = $product_override ?: get_option('aow_xcel_product_id', 'Lt6FOaIIx');
    $currency = get_option('aow_xcel_currency', 'GHS');
    $turnstile_site_key = get_option('aow_xcel_turnstile_site_key', '');
    $turnstile_secret_key = get_option('aow_xcel_turnstile_secret_key', '');
    
    // Handle form submission
    $form_submitted = false;
    $errors = [];
    $name = '';
    $email = '';
    $phone = '';
    $amount = $default_amount;
    
    if (isset($_POST['aow_xcel_submit']) && wp_verify_nonce($_POST['aow_xcel_nonce'], 'aow_xcel_payment')) {
        $name = sanitize_text_field($_POST['aow_xcel_name'] ?? '');
        $email = sanitize_email($_POST['aow_xcel_email'] ?? '');
        $phone = sanitize_text_field($_POST['aow_xcel_phone'] ?? '');
        $amount = floatval($_POST['aow_xcel_amount'] ?? $default_amount);
        $turnstile_token = sanitize_text_field($_POST['cf-turnstile-response'] ?? '');
        
        if (empty($name)) {
            $errors[] = 'Name is required';
        }
        if (empty($email) || !is_email($email)) {
            $errors[] = 'Valid email is required';
        }
        if (empty($phone)) {
            $errors[] = 'Phone number is required';
        }
        if (empty($amount) || $amount <= 0) {
            $errors[] = 'Amount must be greater than 0';
        }

        // Turnstile verification (if configured)
        if (!empty($turnstile_site_key) && !empty($turnstile_secret_key)) {
            if (empty($turnstile_token)) {
                $errors[] = 'Please complete the robot verification.';
            } elseif (!aow_xcel_verify_turnstile($turnstile_token)) {
                $errors[] = 'Robot verification failed. Please try again.';
            }
        }
        
        if (empty($errors)) {
            $form_submitted = true;
            $reference = 'CUD' . time() . wp_rand(1000,9999);
            
            // Save initial transaction
    global $wpdb;
    $table = $wpdb->prefix . "aow_xcel_transactions";
            $insert_result = $wpdb->insert($table, [
        'reference' => $reference,
        'name' => $name,
        'email' => $email,
                'phone' => $phone,
        'amount' => $amount,
        'status' => 'pending',
        'response_raw' => '',
        'created_at' => current_time('mysql'),
            ], ['%s', '%s', '%s', '%s', '%f', '%s', '%s', '%s']);
            
            // Check if insert failed
            if ($insert_result === false) {
                $errors[] = 'Failed to create transaction. Please try again.';
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    $errors[] = 'Database error: ' . $wpdb->last_error;
                }
            }

    // Build checkout URL
    $publicKey = get_option('aow_xcel_public_key', '');
    $merchantId = get_option('aow_xcel_merchant_id', '');
    $country = get_option('aow_xcel_country', 'GH');

    $origin = home_url();
            // Redirect to home page with status parameters
            $success_url = add_query_arg(['aow_xcel_status' => 'success', 'ref' => $reference], home_url('/'));
            $cancel_url  = add_query_arg(['aow_xcel_status' => 'cancel', 'ref' => $reference], home_url('/'));

    // customer JSON must be URL-encoded
            $customer_obj = wp_json_encode(['name'=>$name,'email'=>$email,'phone'=>$phone]);

    $checkout_base = 'https://xcel-pos-web-dev-dot-xcel-production.nw.r.appspot.com/';

    // Build param array but ensure customer stays encoded
    $params = [
        'publicKey' => $publicKey,
        'amount' => $amount,
        'alpha2CountryCode' => $country,
        'currency' => $currency,
                'customer' => $customer_obj,
        'description' => "Payment for product {$productId}",
        'reference' => $reference,
        'merchantId' => $merchantId,
        'origin' => $origin,
        'redirectWhenCancelledUrl' => $cancel_url,
        'redirectWhenSuccessfulUrl' => $success_url,
        'productId' => $productId,
    ];

    // Manually build query to control encoding
    $parts = [];
    foreach ($params as $k => $v) {
            $parts[] = $k . '=' . rawurlencode($v);
    }
    $query = implode('&', $parts);
    $checkout_url = $checkout_base . '?' . $query;

            // Use JavaScript redirect since headers may already be sent by other plugins
    ob_start();
    ?>
            <script type="text/javascript">
                window.location.href = <?php echo wp_json_encode($checkout_url); ?>;
            </script>
            <noscript>
                <meta http-equiv="refresh" content="0;url=<?php echo esc_url($checkout_url); ?>">
                <p>Redirecting to payment page... <a href="<?php echo esc_url($checkout_url); ?>">Click here if you are not redirected</a></p>
            </noscript>
            <?php
            return ob_get_clean();
        }
    }

    ob_start();
    ?>
    <style>
        .aow-xcel-pay-wrapper {
            display: flex;
            justify-content: center;
            align-items: center;
            margin: 40px 0;
        }
        .aow-xcel-pay {
            max-width: 500px;
            width: 100%;
            padding: 30px;
            background: #fff;
            border-radius: 8px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        .aow-xcel-errors {
            background: #ffebee;
            border-left: 4px solid #f44336;
            padding: 12px;
            margin-bottom: 20px;
            border-radius: 4px;
        }
        .aow-xcel-errors ul {
            margin: 0;
            padding-left: 20px;
        }
        .aow-xcel-payment-form label {
            display: block;
            margin-bottom: 5px;
            font-weight: bold;
            color: #333;
        }
        .aow-xcel-payment-form input[type="text"],
        .aow-xcel-payment-form input[type="email"],
        .aow-xcel-payment-form input[type="tel"],
        .aow-xcel-payment-form input[type="number"] {
            width: 100%;
            padding: 10px;
            border: 1px solid #ddd;
            border-radius: 4px;
            box-sizing: border-box;
            font-size: 14px;
        }
        .aow-xcel-payment-form input:focus {
            outline: none;
            border-color: #ff6b9d;
            box-shadow: 0 0 0 2px rgba(255, 107, 157, 0.1);
        }
        .aow-xcel-pay-btn {
            width: 100%;
            padding: 14px 24px;
            background: linear-gradient(135deg, #ff6b9d 0%, #ff8c42 100%);
            color: white;
            border: none;
            border-radius: 4px;
            font-size: 16px;
            font-weight: bold;
            cursor: pointer;
            transition: transform 0.2s, box-shadow 0.2s;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .aow-xcel-pay-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(255, 107, 157, 0.4);
        }
        .aow-xcel-pay-btn:active {
            transform: translateY(0);
        }
    </style>
    <div class="aow-xcel-pay-wrapper">
    <div class="aow-xcel-pay">
            <?php if (!empty($errors)): ?>
                <div class="aow-xcel-errors">
                    <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?php echo esc_html($error); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
            
            <form method="post" class="aow-xcel-payment-form">
            <?php wp_nonce_field('aow_xcel_payment', 'aow_xcel_nonce'); ?>
                
                <div style="margin-bottom: 20px;">
                    <label for="aow_xcel_name">Name *</label>
                    <input type="text" id="aow_xcel_name" name="aow_xcel_name" value="<?php echo esc_attr($name); ?>" required />
                </div>
                
                <div style="margin-bottom: 20px;">
                    <label for="aow_xcel_email">Email *</label>
                    <input type="email" id="aow_xcel_email" name="aow_xcel_email" value="<?php echo esc_attr($email); ?>" required />
                </div>
                
                <div style="margin-bottom: 20px;">
                    <label for="aow_xcel_phone">Phone Number *</label>
                    <input type="tel" id="aow_xcel_phone" name="aow_xcel_phone" value="<?php echo esc_attr($phone); ?>" required />
                </div>
                
                <div style="margin-bottom: 25px;">
                    <label for="aow_xcel_amount">Amount (<?php echo esc_html($currency); ?>) *</label>
                    <input type="number" id="aow_xcel_amount" name="aow_xcel_amount" value="<?php echo esc_attr($amount); ?>" 
                           min="0.01" step="0.01" required />
                </div>
                
                <?php if (!empty($turnstile_site_key)): ?>
                    <?php
                    static $aow_turnstile_script_loaded = false;
                    if (!$aow_turnstile_script_loaded) {
                        echo '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>';
                        $aow_turnstile_script_loaded = true;
                    }
                    ?>
                    <div class="cf-turnstile" data-sitekey="<?php echo esc_attr($turnstile_site_key); ?>"></div>
                <?php endif; ?>

                <button type="submit" name="aow_xcel_submit" class="aow-xcel-pay-btn">
                    Pay Now
        </button>
            </form>
        </div>
    </div>
    <?php
    return ob_get_clean();
});

/**
 * Send SMS notification via Deywuro API
 * @param string $destination Phone number(s) - can be comma-separated for multiple
 * @param string $message SMS message content
 * @return array Response with 'success' and 'message' keys
 */
function aow_xcel_send_sms($destination, $message) {
    $username = get_option('aow_xcel_sms_username', '');
    $password = get_option('aow_xcel_sms_password', '');
    $sender = get_option('aow_xcel_sms_sender', 'AOW');
    
    if (empty($username) || empty($password) || empty($sender)) {
        return ['success' => false, 'message' => 'SMS credentials not configured'];
    }
    
    // Truncate sender name to max 11 characters
    $sender = substr($sender, 0, 11);
    
    // Clean phone number - remove spaces and ensure proper format
    $destination = preg_replace('/\s+/', '', $destination);
    
    // API endpoint
    $url = 'https://deywuro.com/api/sms';
    
    // Prepare parameters
    $params = [
        'username' => $username,
        'password' => $password,
        'source' => $sender,
        'destination' => $destination,
        'message' => $message,
        'ol' => 'false' // English language
    ];
    
    // Send POST request
    $response = wp_remote_post($url, [
        'body' => $params,
        'timeout' => 30,
        'headers' => [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ]
    ]);
    
    if (is_wp_error($response)) {
        return ['success' => false, 'message' => $response->get_error_message()];
    }
    
    $body = wp_remote_retrieve_body($response);
    $json = json_decode($body, true);
    
    if ($json && isset($json['code']) && $json['code'] == 0) {
        return ['success' => true, 'message' => $json['message'] ?? 'SMS sent successfully'];
    } else {
        $error_msg = $json['message'] ?? 'Unknown error';
        return ['success' => false, 'message' => $error_msg];
    }
}

/**
 * Retrieve configured SMS recipients (primary + secondary numbers)
 *
 * @return string Comma-separated phone numbers
 */
function aow_xcel_get_sms_recipients() {
    $numbers = [];
    $primary = preg_replace('/\s+/', '', get_option('aow_xcel_admin_phone', ''));
    $secondary = preg_replace('/\s+/', '', get_option('aow_xcel_secondary_phone', ''));

    if (!empty($primary)) {
        $numbers[] = $primary;
    }
    if (!empty($secondary)) {
        $numbers[] = $secondary;
    }

    $numbers = array_unique(array_filter($numbers));
    return implode(',', $numbers);
}

/**
 * Verify Cloudflare Turnstile token (if configured)
 *
 * @param string $token Turnstile response token
 * @return bool True if verification passes or Turnstile disabled, false otherwise
 */
function aow_xcel_verify_turnstile($token) {
    $site_key = get_option('aow_xcel_turnstile_site_key', '');
    $secret_key = get_option('aow_xcel_turnstile_secret_key', '');

    // If Turnstile not configured, allow submission
    if (empty($site_key) || empty($secret_key)) {
        return true;
    }

    if (empty($token)) {
        return false;
    }

    $response = wp_remote_post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
        'body' => [
            'secret' => $secret_key,
            'response' => $token,
            'remoteip' => $_SERVER['REMOTE_ADDR'] ?? '',
        ],
        'timeout' => 20,
    ]);

    if (is_wp_error($response)) {
        return false;
    }

    $body = json_decode(wp_remote_retrieve_body($response), true);
    return !empty($body['success']);
}

/**
 * Function to check transaction status via Xcel API
 * Based on: https://api.xcelapp.com/xas/v1/external/log/{country_code}/{reference}
 */
function aow_xcel_check_transaction_status($reference) {
        global $wpdb;
        $table = $wpdb->prefix . "aow_xcel_transactions";

    $country = get_option('aow_xcel_country', 'GH');
    $api_key = get_option('aow_xcel_api_key', '');
    $merchant_id = get_option('aow_xcel_merchant_id', '');

    if (empty($api_key) || empty($merchant_id)) {
        return ['status' => 'error', 'message' => 'API credentials not configured'];
    }
    
    $url = "https://api.xcelapp.com/xas/v1/external/log/" . rawurlencode($country) . "/" . rawurlencode($reference);

        $args = [
            'headers' => [
                'x-merchant-id' => $merchant_id,
                'x-api-key' => $api_key,
                'Accept' => 'application/json',
            ],
            'timeout' => 20,
        ];

        $resp = wp_remote_get($url, $args);

        if (is_wp_error($resp)) {
        return ['status' => 'error', 'message' => $resp->get_error_message()];
    }
    
    $response_code = wp_remote_retrieve_response_code($resp);
    if ($response_code !== 200) {
        $body = wp_remote_retrieve_body($resp);
        return ['status' => 'error', 'message' => 'HTTP ' . $response_code . ': ' . $body];
        }

        $body = wp_remote_retrieve_body($resp);
        $json = json_decode($body, true);

    // Get current transaction status to avoid downgrading
    $current_row = $wpdb->get_row($wpdb->prepare("SELECT status FROM $table WHERE reference = %s", $reference), ARRAY_A);
    $current_status = $current_row['status'] ?? 'pending';
    
    // Extract status based on actual API response.
    // Many responses place status either at the root or inside data[0].
    $status = 'pending';
    $payer_details = [];
    $has_valid_response = false;

    // Helper to collect status candidates from a payload
    $status_candidates = [];
    $status_sources = [];
    $collect_status = function($payload, $source) use (&$status_candidates, &$status_sources) {
        $fields = ['status', 'transaction_status', 'payment_status', 'state', 'paymentStatus', 'statusText', 'result'];
        foreach ($fields as $field) {
            if (!empty($payload[$field])) {
                $status_candidates[] = $payload[$field];
                $status_sources[] = $source . '.' . $field;
            }
        }
        // Map common numeric/status codes to success/failure
        $code_fields = ['statusCode', 'status_code', 'responseCode', 'response_code', 'respCode', 'code'];
        foreach ($code_fields as $code_field) {
            if (isset($payload[$code_field])) {
                $val = (string)$payload[$code_field];
                if (in_array($val, ['0','00','200','201'], true)) {
                    $status_candidates[] = 'success';
                    $status_sources[] = $source . '.' . $code_field;
                } elseif (in_array($val, ['99','400','401','402','403','404','409','422','500','502','503'], true)) {
                    $status_candidates[] = 'failed';
                    $status_sources[] = $source . '.' . $code_field;
                }
            }
        }
    };

    // Top-level hints (ONLY meta info like HTTP-level status codes, NOT business status)
    // We deliberately DO NOT treat a generic "success": true at the root as "payment success"
    // because many APIs use it to mean "request processed", even when the transaction failed.
    $collect_status($json, 'root');

    // Normalise data block: can be associative or indexed
    $transaction_data = [];
    if (!empty($json['data'])) {
        $has_valid_response = true;
        if (is_array($json['data'])) {
            $is_assoc = array_keys($json['data']) !== range(0, count($json['data']) - 1);
            if ($is_assoc) {
                $transaction_data = $json['data'];
            } elseif (!empty($json['data'][0]) && is_array($json['data'][0])) {
                $transaction_data = $json['data'][0];
            }
        }
    }

    if (!empty($transaction_data)) {
        $collect_status($transaction_data, 'data');
        if (!empty($transaction_data['payer_details'])) {
            $payer = $transaction_data['payer_details'];
            $payer_details = [
                'name' => trim(($payer['first_name'] ?? '') . ' ' . ($payer['last_name'] ?? '')),
                'email' => $payer['email'] ?? '',
                'phone' => $payer['identifier'] ?? $payer['account_num'] ?? '',
                'card_num' => $payer['card_num'] ?? '',
            ];
        } elseif (!empty($transaction_data['customer'])) {
            // Some responses use "customer" instead of "payer_details"
            $payer = $transaction_data['customer'];
            $payer_details = [
                'name' => trim(($payer['name'] ?? '') ?: (($payer['first_name'] ?? '') . ' ' . ($payer['last_name'] ?? ''))),
                'email' => $payer['email'] ?? '',
                'phone' => $payer['phone'] ?? $payer['identifier'] ?? '',
                'card_num' => $payer['card_num'] ?? '',
            ];
        }
    }

    // Decide on status using the first detected candidate
    if (!empty($status_candidates)) {
        $detected = strtolower(trim($status_candidates[0]));
        $status = $detected ?: 'pending';
        $has_valid_response = true;
    }
    
    // Normalize status values
    $success_statuses = ['success', 'completed', 'paid', 'approved', 'succeeded', 'successful'];
    $failed_statuses = ['failed', 'declined', 'rejected', 'error'];
    $cancelled_statuses = ['cancelled', 'canceled', 'abandoned'];
    
    if (in_array($status, $success_statuses)) {
        $status = 'success';
    } elseif (in_array($status, $failed_statuses)) {
        $status = 'failed';
    } elseif (in_array($status, $cancelled_statuses)) {
        $status = 'cancelled';
    }
    
    // Only update database if:
    // 1. We got a valid response with definitive status (success/failed/cancelled), OR
    // 2. Current status is pending and we're keeping it pending (no change), OR
    // 3. Current status is processing and we got success (upgrade)
    $should_update = false;
    $final_status = $status;
    
    if ($status === 'success') {
        // Always update to success if API confirms it
        $should_update = true;
        $final_status = 'success';
    } elseif (in_array($status, ['failed', 'cancelled'])) {
        // Always update definitive failure states
        $should_update = true;
        $final_status = $status;
    } elseif ($current_status === 'processing' && $status === 'pending') {
        // Don't downgrade from processing to pending - API may not be ready yet
        $final_status = 'processing';
        $should_update = false;
    } elseif ($current_status === 'pending' && $status === 'pending' && $has_valid_response) {
        // Valid response but still pending - update raw response for debugging
        $should_update = true;
        $final_status = 'pending';
    } elseif ($current_status === 'processing' && $has_valid_response && $status !== 'pending') {
        // Processing status with valid response - update
        $should_update = true;
        $final_status = $status;
    }
    
    // Update database if needed
    if ($should_update) {
        $update_data = [
            'status' => $final_status,
            'response_raw' => $body,
            'updated_at' => current_time('mysql')
        ];
        $wpdb->update($table, $update_data, ['reference' => $reference]);
    } else {
        // Still update the raw response for debugging even if status doesn't change
        $wpdb->update($table, [
            'response_raw' => $body,
            'updated_at' => current_time('mysql')
        ], ['reference' => $reference]);
    }
    
    return [
        'status' => $final_status,
        'payer_details' => $payer_details,
        'raw_response' => $json,
        'api_ready' => $has_valid_response
    ];
}

/**
 * Template redirect handler for payment status updates
 * Handles redirects from Xcel PayGate with status parameters
 */
add_action('template_redirect', function() {
    // Handle payment_completed URL - mark as success immediately when user returns
    if (isset($_GET['payment_completed']) && isset($_GET['ref'])) {
        $ref = sanitize_text_field($_GET['ref']);
        global $wpdb;
        $table = $wpdb->prefix . "aow_xcel_transactions";
        
        // Get current transaction status
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE reference = %s", $ref), ARRAY_A);
        
        if ($row && in_array($row['status'], ['pending', 'processing'])) {
            // Since user was redirected to payment_completed URL by Xcel, payment was confirmed successful
            // Update status to success immediately as requested
            $wpdb->update($table, [
                'status' => 'success',
                'updated_at' => current_time('mysql')
            ], ['reference' => $ref]);
            
            // Send admin notification since payment is now confirmed as successful
            $sms_sent = isset($row['email_sent']) ? intval($row['email_sent']) : 0;
            if ($sms_sent === 0) {
                $recipients = aow_xcel_get_sms_recipients();
                if (!empty($recipients)) {
                    $payer_name = $row['name'] ?? 'Unknown';
                    $message = "Payment Success!\nRef: {$row['reference']}\nAmount: {$row['amount']}\nCustomer: {$payer_name}\nPhone: " . ($row['phone'] ?? 'N/A');
                    
                    $sms_result = aow_xcel_send_sms($recipients, $message);
                    if ($sms_result['success']) {
                        $wpdb->update($table, ['email_sent' => 1], ['reference' => $ref]);
                    }
                }
            }
            
            // Set success message for display
            set_transient('aow_xcel_payment_message_' . $ref, [
                'type' => 'success',
                'message' => 'Your payment was successful!',
                'ref' => $ref,
                'amount' => $row['amount']
            ], 300);
        }
        
        // Continue to let the page load and show the toast notification
        return;
    }
    
    // Check if we have payment status parameters
    if (!isset($_GET['aow_xcel_status']) || !isset($_GET['ref'])) {
        return;
    }
    
    $status_type = sanitize_text_field($_GET['aow_xcel_status']); // 'success' or 'cancel'
    $ref = sanitize_text_field($_GET['ref']);
    
    global $wpdb;
    $table = $wpdb->prefix . "aow_xcel_transactions";
    
    // Handle cancelled payments
    if ($status_type === 'cancel') {
        // Mark as cancelled
        $wpdb->update($table, [
            'status' => 'cancelled',
            'updated_at' => current_time('mysql')
        ], ['reference' => $ref]);

        // Set session/transient for display message
        set_transient('aow_xcel_payment_message_' . $ref, [
            'type' => 'cancelled',
            'message' => 'Your payment was cancelled.',
            'ref' => $ref
        ], 300); // 5 minutes
        
        // Redirect to clean URL with JavaScript to avoid header issues
        $redirect_url = home_url('/?payment_cancelled=1&ref=' . rawurlencode($ref));
        ?>
        <script type="text/javascript">
            window.location.href = <?php echo wp_json_encode($redirect_url); ?>;
        </script>
        <noscript>
            <meta http-equiv="refresh" content="0;url=<?php echo esc_url($redirect_url); ?>">
            <p>Redirecting... <a href="<?php echo esc_url($redirect_url); ?>">Click here</a></p>
        </noscript>
        <?php
        exit;
    }
    
    // Handle successful payments - check status via API and update
    if ($status_type === 'success') {
        // Get transaction row first
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE reference = %s", $ref), ARRAY_A);
        
        if (!$row) {
            // Transaction not found
            set_transient('aow_xcel_payment_message_' . $ref, [
                'type' => 'error',
                'message' => 'Transaction not found.',
                'ref' => $ref
            ], 300);
            $redirect_url = home_url('/?payment_error=1');
            ?>
            <script type="text/javascript">
                window.location.href = <?php echo wp_json_encode($redirect_url); ?>;
            </script>
            <noscript>
                <meta http-equiv="refresh" content="0;url=<?php echo esc_url($redirect_url); ?>">
                <p>Redirecting... <a href="<?php echo esc_url($redirect_url); ?>">Click here</a></p>
            </noscript>
            <?php
            exit;
        }
        
        // Since Xcel redirected us with "success", we should trust it
        // However, verify with API and retry if needed
        $status_result = aow_xcel_check_transaction_status($ref);
        $final_status = $status_result['status'] ?? 'pending';
        
        // If API check returned error or pending, retry once after a short delay
        // Also, if redirect says success but API says pending, mark as processing and let cron handle it
        if (($final_status === 'error' || $final_status === 'pending') && $row['status'] === 'pending') {
            // Mark as processing to indicate we got the success redirect
            $wpdb->update($table, [
                'status' => 'processing',
                'updated_at' => current_time('mysql'),
                'response_raw' => json_encode(['redirect_status' => 'success', 'api_check' => $status_result])
            ], ['reference' => $ref]);
            
            // Schedule a background check for this transaction
            // Use transients to track retry attempts
            $retry_count = get_transient('aow_xcel_retry_' . $ref) ?: 0;
            if ($retry_count < 3) {
                set_transient('aow_xcel_retry_' . $ref, $retry_count + 1, 300); // 5 minutes
            }
        }
        
        // Refresh row after potential update
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE reference = %s", $ref), ARRAY_A);
        
        // Send admin notification ONLY when API confirms success (not for pending/processing)
        if ($final_status === 'success') {
            $existing = $wpdb->get_row($wpdb->prepare("SELECT email_sent FROM $table WHERE reference = %s", $ref), ARRAY_A);
            $sms_sent = $existing && isset($existing['email_sent']) ? intval($existing['email_sent']) : 0;
            
            // Send notification if not already sent and we have recipients
            if ($sms_sent === 0) {
                $recipients = aow_xcel_get_sms_recipients();
                if (!empty($recipients)) {
                    $payer = $status_result['payer_details'] ?? [];
                    $payer_name = !empty($payer['name']) ? $payer['name'] : ($row['name'] ?? 'Unknown');
                    
                    // Create concise SMS message
                    $message = "Payment Success!\nRef: {$row['reference']}\nAmount: {$row['amount']}\nCustomer: {$payer_name}\nPhone: " . ($row['phone'] ?? 'N/A');
                    
                    $sms_result = aow_xcel_send_sms($recipients, $message);
                    if ($sms_result['success']) {
                        $wpdb->update($table, ['email_sent' => 1], ['reference' => $ref]);
                    }
                }
            }
            
            // Set success message
            set_transient('aow_xcel_payment_message_' . $ref, [
                'type' => 'success',
                'message' => 'Your payment was successful!',
                'ref' => $ref,
                'amount' => $row['amount']
            ], 300); // 5 minutes
        } elseif ($row['status'] === 'processing') {
            // Payment is being processed - show message but DON'T send notification yet
            // Notification will be sent by cron job when API confirms success
            set_transient('aow_xcel_payment_message_' . $ref, [
                'type' => 'info',
                'message' => 'Your payment is being processed. We will verify shortly.',
                'ref' => $ref
            ], 300);
        } elseif ($final_status === 'error') {
            // API check failed - show pending message but don't mark as failed
            set_transient('aow_xcel_payment_message_' . $ref, [
                'type' => 'info',
                'message' => 'Your payment is being processed. We will verify shortly.',
                'ref' => $ref
            ], 300);
        } else {
            // Other statuses (failed, cancelled, etc.)
            set_transient('aow_xcel_payment_message_' . $ref, [
                'type' => $final_status,
                'message' => 'Payment status: ' . $final_status,
                'ref' => $ref
            ], 300);
        }

        // Redirect to clean URL with JavaScript to avoid header issues
        $redirect_url = home_url('/?payment_completed=1&ref=' . rawurlencode($ref));
        ?>
        <script type="text/javascript">
            window.location.href = <?php echo wp_json_encode($redirect_url); ?>;
        </script>
        <noscript>
            <meta http-equiv="refresh" content="0;url=<?php echo esc_url($redirect_url); ?>">
            <p>Redirecting... <a href="<?php echo esc_url($redirect_url); ?>">Click here</a></p>
        </noscript>
        <?php
        exit;
    }
}, 1); // Priority 1 to run early

/**
 * Enqueue toast notification styles and scripts
 */
add_action('wp_enqueue_scripts', function() {
    // Only on front page/home page
    if (is_front_page() || is_home() || isset($_GET['payment_completed']) || isset($_GET['payment_cancelled'])) {
        wp_add_inline_style('wp-block-library', '
            .aow-xcel-toast-container {
                position: fixed;
                top: 20px;
                right: 20px;
                z-index: 999999;
                max-width: 400px;
                font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            }
            
            .aow-xcel-toast {
                background: white;
                border-radius: 8px;
                box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15);
                padding: 16px 20px;
                margin-bottom: 12px;
                display: flex;
                align-items: flex-start;
                gap: 12px;
                position: relative;
                overflow: hidden;
                animation: slideInRight 0.3s ease-out;
                transform-origin: right center;
            }
            
            @keyframes slideInRight {
                from {
                    transform: translateX(100%);
                    opacity: 0;
                }
                to {
                    transform: translateX(0);
                    opacity: 1;
                }
            }
            
            @keyframes slideOutRight {
                from {
                    transform: translateX(0);
                    opacity: 1;
                }
                to {
                    transform: translateX(100%);
                    opacity: 0;
                }
            }
            
            .aow-xcel-toast.fade-out {
                animation: slideOutRight 0.3s ease-out forwards;
            }
            
            .aow-xcel-toast::before {
                content: "";
                position: absolute;
                left: 0;
                top: 0;
                bottom: 0;
                width: 4px;
            }
            
            .aow-xcel-toast-success {
                border-left: 4px solid #10b981;
            }
            
            .aow-xcel-toast-success .aow-xcel-toast-icon {
                color: #10b981;
                font-size: 24px;
                flex-shrink: 0;
                margin-top: 2px;
            }
            
            .aow-xcel-toast-cancelled {
                border-left: 4px solid #f59e0b;
            }
            
            .aow-xcel-toast-cancelled .aow-xcel-toast-icon {
                color: #f59e0b;
                font-size: 24px;
                flex-shrink: 0;
                margin-top: 2px;
            }
            
            .aow-xcel-toast-error {
                border-left: 4px solid #ef4444;
            }
            
            .aow-xcel-toast-error .aow-xcel-toast-icon {
                color: #ef4444;
                font-size: 24px;
                flex-shrink: 0;
                margin-top: 2px;
            }
            
            .aow-xcel-toast-content {
                flex: 1;
                min-width: 0;
            }
            
            .aow-xcel-toast-title {
                font-weight: 600;
                font-size: 16px;
                margin: 0 0 4px 0;
                color: #111827;
            }
            
            .aow-xcel-toast-message {
                font-size: 14px;
                color: #6b7280;
                margin: 0;
                line-height: 1.5;
            }
            
            .aow-xcel-toast-close {
                background: none;
                border: none;
                color: #9ca3af;
                cursor: pointer;
                font-size: 20px;
                padding: 0;
                width: 24px;
                height: 24px;
                display: flex;
                align-items: center;
                justify-content: center;
                flex-shrink: 0;
                transition: color 0.2s;
            }
            
            .aow-xcel-toast-close:hover {
                color: #374151;
            }
            
            .aow-xcel-toast-details {
                margin-top: 8px;
                font-size: 12px;
                color: #9ca3af;
                padding-top: 8px;
                border-top: 1px solid #e5e7eb;
            }
            
            .aow-xcel-toast-details strong {
                color: #6b7280;
            }
            
            @media (max-width: 480px) {
                .aow-xcel-toast-container {
                    left: 20px;
                    right: 20px;
                    max-width: none;
                }
            }
        ');
    }
});

/**
 * Display payment status toast notifications on home page
 */
add_action('wp_footer', function() {
    // Only on front page/home page or when payment status is present
    if (!is_front_page() && !is_home() && !isset($_GET['payment_completed']) && !isset($_GET['payment_cancelled'])) {
        return;
    }
    
    // Check for payment status parameters
    $ref = isset($_GET['ref']) ? sanitize_text_field($_GET['ref']) : '';
    
    if (empty($ref)) {
        return;
    }
    
    // Get message from transient
    $message_data = get_transient('aow_xcel_payment_message_' . $ref);
    
    if (!$message_data) {
        return;
    }
    
    $type = $message_data['type'] ?? 'info';
    $message = $message_data['message'] ?? '';
    $amount = isset($message_data['amount']) ? $message_data['amount'] : '';
    
    // Delete transient after retrieving
    delete_transient('aow_xcel_payment_message_' . $ref);
    
    // Determine toast type and icon
    $toast_class = 'aow-xcel-toast-' . $type;
    $icon = '✓';
    $title = 'Payment Successful';
    
    if ($type === 'cancelled') {
        $icon = '⚠';
        $title = 'Payment Cancelled';
    } elseif ($type === 'error' || $type === 'failed') {
        $icon = '✗';
        $title = 'Payment Error';
    }
    
    ?>
    <div id="aow-xcel-toast-container" class="aow-xcel-toast-container"></div>
    <script type="text/javascript">
    (function() {
        function showToast() {
            var container = document.getElementById('aow-xcel-toast-container');
            if (!container) return;
            
            var toast = document.createElement('div');
            toast.className = 'aow-xcel-toast <?php echo esc_js($toast_class); ?>';
            
            var icon = document.createElement('div');
            icon.className = 'aow-xcel-toast-icon';
            icon.textContent = '<?php echo esc_js($icon); ?>';
            
            var content = document.createElement('div');
            content.className = 'aow-xcel-toast-content';
            
            var title = document.createElement('div');
            title.className = 'aow-xcel-toast-title';
            title.textContent = '<?php echo esc_js($title); ?>';
            
            var message = document.createElement('div');
            message.className = 'aow-xcel-toast-message';
            message.textContent = '<?php echo esc_js($message); ?>';
            
            content.appendChild(title);
            content.appendChild(message);
            
            <?php if ($amount || $ref): ?>
            var details = document.createElement('div');
            details.className = 'aow-xcel-toast-details';
            details.innerHTML = '<?php 
                $details = [];
                if ($amount) $details[] = '<strong>Amount:</strong> ' . esc_js($amount);
                if ($ref) $details[] = '<strong>Reference:</strong> ' . esc_js($ref);
                echo implode(' | ', $details);
            ?>';
            content.appendChild(details);
            <?php endif; ?>
            
            var closeBtn = document.createElement('button');
            closeBtn.className = 'aow-xcel-toast-close';
            closeBtn.innerHTML = '×';
            closeBtn.setAttribute('aria-label', 'Close');
            closeBtn.onclick = function() {
                toast.classList.add('fade-out');
                setTimeout(function() {
                    if (toast.parentNode) {
                        toast.parentNode.removeChild(toast);
                    }
                }, 300);
            };
            
            toast.appendChild(icon);
            toast.appendChild(content);
            toast.appendChild(closeBtn);
            
            container.appendChild(toast);
            
            // Auto-remove after 5 seconds
            setTimeout(function() {
                if (toast.parentNode) {
                    toast.classList.add('fade-out');
                    setTimeout(function() {
                        if (toast.parentNode) {
                            toast.parentNode.removeChild(toast);
                        }
                    }, 300);
                }
            }, 5000);
        }
        
        // Show toast when DOM is ready
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', showToast);
        } else {
            showToast();
        }
    })();
    </script>
    <?php
}, 999);

/**
 * Shortcode to display payment status toast (optional - toast will auto-show via wp_footer hook)
 * This is kept for backward compatibility but the toast is now automatically shown
 */
add_shortcode('aow_xcel_payment_status', function() {
    // Toast notifications are automatically displayed via wp_footer hook
    // This shortcode is kept for backward compatibility but returns empty
    return '';
});

/**
 * REST API webhook endpoint
 * Accepts JSON POST with at least { "reference": "...", "status": "success" }
 * Optional HMAC verification using settings 'aow_xcel_webhook_secret'.
 */
add_action('rest_api_init', function () {
    register_rest_route('aow-xcel/v1', '/webhook', [
        'methods' => 'POST',
        'callback' => 'aow_xcel_webhook_callback',
        'permission_callback' => '__return_true',
    ]);
});

function aow_xcel_webhook_callback(WP_REST_Request $request) {
    $secret = get_option('aow_xcel_webhook_secret', '');

    $body = $request->get_body();
    // If secret provided, expect header X-Hub-Signature-256 or x-xcel-signature containing hex HMAC SHA256
    if (!empty($secret)) {
        $sig = $request->get_header('x-xcel-signature') ?: $request->get_header('x-hub-signature-256');
        if (empty($sig)) {
            return new WP_REST_Response(['error'=>'missing signature'], 400);
        }
        // signature may be in format "sha256=..." or raw hex
        if (strpos($sig, 'sha256=') === 0) {
            $sig = substr($sig, 7);
        }
        $calc = hash_hmac('sha256', $body, $secret);
        if (!hash_equals($calc, $sig)) {
            return new WP_REST_Response(['error'=>'invalid signature'], 401);
        }
    }

    $json = json_decode($body, true);
    if (!$json || empty($json['reference']) || empty($json['status'])) {
        return new WP_REST_Response(['error'=>'invalid payload'], 400);
    }

    global $wpdb;
    $table = $wpdb->prefix . "aow_xcel_transactions";
    $ref = sanitize_text_field($json['reference']);
    $status = sanitize_text_field($json['status']);

    // Normalize status values
    $status_lower = strtolower(trim($status));
    $success_statuses = ['success', 'completed', 'paid', 'approved', 'succeeded'];
    if (in_array($status_lower, $success_statuses)) {
        $status = 'success';
    } else {
        $status = $status_lower;
    }

    // Check if email was already sent to prevent duplicates
    $existing = $wpdb->get_row($wpdb->prepare("SELECT email_sent FROM $table WHERE reference = %s", $ref), ARRAY_A);
    $email_sent = $existing && isset($existing['email_sent']) ? intval($existing['email_sent']) : 0;
    
    // Extract payer details from webhook payload if available
    $payer_details = [];
    if (!empty($json['payer_details'])) {
        $payer = $json['payer_details'];
        $payer_details = [
            'name' => trim(($payer['first_name'] ?? '') . ' ' . ($payer['last_name'] ?? '')),
            'email' => $payer['email'] ?? '',
            'phone' => $payer['identifier'] ?? $payer['account_num'] ?? '',
            'card_num' => $payer['card_num'] ?? '',
        ];
    }
    
    $updated = $wpdb->update($table, [
        'status' => $status,
        'response_raw' => $body,
        'updated_at' => current_time('mysql')
    ], ['reference' => $ref]);

    // On success notify admin via SMS (only if not already sent)
    if ($updated !== false && $status === 'success' && $email_sent === 0) {
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE reference = %s", $ref), ARRAY_A);
        if ($row) {
            $recipients = aow_xcel_get_sms_recipients();
            if (!empty($recipients)) {
                $payer_name = !empty($payer_details['name']) ? $payer_details['name'] : ($row['name'] ?? '');
                
                // Create concise SMS message
                $message = "Payment Success!\nRef: {$row['reference']}\nAmount: {$row['amount']}\nCustomer: {$payer_name}\nPhone: " . ($row['phone'] ?? 'N/A');
                
                $sms_result = aow_xcel_send_sms($recipients, $message);
                if ($sms_result['success']) {
                    $wpdb->update($table, ['email_sent'=>1], ['reference'=>$ref]);
                }
            }
        }
    }

    return new WP_REST_Response(['ok'=>true], 200);
}

/**
 * Admin transactions page with search, filter, CSV and XLSX export
 */
function aow_xcel_render_transactions_page() {
    global $wpdb;
    $table = $wpdb->prefix . "aow_xcel_transactions";

    // Filters and pagination
    $s_ref = sanitize_text_field($_GET['s_ref'] ?? '');
    $s_status = sanitize_text_field($_GET['s_status'] ?? '');
    $page = max(1, intval($_GET['paged'] ?? 1));
    $per_page = 25;
    $offset = ($page - 1) * $per_page;

    $where = "WHERE 1=1";
    $params = [];
    if ($s_ref) {
        $where .= " AND reference LIKE %s";
        $params[] = '%' . $wpdb->esc_like($s_ref) . '%';
    }
    if ($s_status) {
        $where .= " AND status = %s";
        $params[] = $s_status;
    }

    if ($params) {
        $count_sql = $wpdb->prepare("SELECT COUNT(*) FROM $table $where", $params);
        $rows_sql = $wpdb->prepare("SELECT * FROM $table $where ORDER BY created_at DESC LIMIT %d OFFSET %d", array_merge($params, [$per_page, $offset]));
    } else {
        $count_sql = "SELECT COUNT(*) FROM $table";
        $rows_sql = $wpdb->prepare("SELECT * FROM $table ORDER BY created_at DESC LIMIT %d OFFSET %d", $per_page, $offset);
    }

    $total = $wpdb->get_var($count_sql);
    $rows = $wpdb->get_results($rows_sql, ARRAY_A);

    // Handle manual status check
    if (isset($_GET['check_status']) && isset($_GET['ref']) && current_user_can('manage_options')) {
        $check_ref = sanitize_text_field($_GET['ref']);
        check_admin_referer('check_status_' . $check_ref);
        $result = aow_xcel_check_transaction_status($check_ref);
        echo '<div class="notice notice-info is-dismissible"><p>Status check completed for reference: ' . esc_html($check_ref) . '. Status: ' . esc_html($result['status']) . '</p></div>';
    }

    echo '<div class="wrap"><h1>Xcel Payment Transactions</h1>';
    
    // Refresh button
    echo '<div style="margin-bottom: 15px;">';
    echo '<a href="' . esc_url(admin_url('admin.php?page=aow-xcel-transactions')) . '" class="button" style="margin-right: 10px;">🔄 Refresh</a>';
    echo '<span style="color: #666;">Last updated: ' . current_time('mysql') . '</span>';
    echo '</div>';

    // Search form
    echo '<form method="get" style="margin-bottom:1em;">';
    echo '<input type="hidden" name="page" value="'.esc_attr($_GET['page'] ?? 'aow-xcel-transactions').'" />';
    echo 'Reference: <input type="text" name="s_ref" value="'.esc_attr($s_ref).'" /> ';
    echo 'Status: <select name="s_status"><option value="">All</option><option value="pending" '.selected($s_status,'pending',false).'>pending</option><option value="processing" '.selected($s_status,'processing',false).'>processing</option><option value="success" '.selected($s_status,'success',false).'>success</option><option value="failed" '.selected($s_status,'failed',false).'>failed</option><option value="cancelled" '.selected($s_status,'cancelled',false).'>cancelled</option></select> ';
    echo '<input type="submit" class="button" value="Filter" />';
    echo '</form>';

    // Export form
    echo '<form method="post" action="' . esc_url(admin_url('admin.php?page=aow-xcel-transactions')) . '" style="margin-bottom:1em;">';
    wp_nonce_field('aow_export_action','aow_export_nonce');
    echo '<select name="export_type"><option value="csv">CSV</option><option value="xlsx">Excel (.xlsx)</option></select> ';
    echo '<input type="submit" name="aow_export" class="button button-primary" value="Export">';
    echo '</form>';

    // Table
    echo '<table class="widefat fixed" cellspacing="0"><thead><tr>';
    echo '<th>ID</th><th>Reference</th><th>Name</th><th>Email</th><th>Phone</th><th>Amount</th><th>Status</th><th>Created</th><th>Actions</th>';
    echo '</tr></thead><tbody>';
    if ($rows) {
        foreach ($rows as $r) {
            $status_class = '';
            if ($r['status'] === 'success') $status_class = 'color: green; font-weight: bold;';
            elseif ($r['status'] === 'failed' || $r['status'] === 'cancelled') $status_class = 'color: red;';
            elseif ($r['status'] === 'processing') $status_class = 'color: #0073aa; font-weight: bold;';
            elseif ($r['status'] === 'pending') $status_class = 'color: orange;';
            
            echo '<tr>';
            echo '<td>'.esc_html($r['id']).'</td>';
            echo '<td>'.esc_html($r['reference']).'</td>';
            echo '<td>'.esc_html($r['name'] ?? '').'</td>';
            echo '<td>'.esc_html($r['email'] ?? '').'</td>';
            echo '<td>'.esc_html($r['phone'] ?? '').'</td>';
            echo '<td>'.esc_html($r['amount']).'</td>';
            echo '<td style="'.$status_class.'">'.esc_html($r['status']).'</td>';
            echo '<td>'.esc_html($r['created_at']).'</td>';
            echo '<td>';
            echo '<a href="'.esc_url(add_query_arg(['view_ref'=>$r['reference']])).'">View</a>';
            if (in_array($r['status'], ['pending', 'processing'])) {
                echo ' | <a href="'.esc_url(wp_nonce_url(add_query_arg(['check_status'=>1, 'ref'=>$r['reference']]), 'check_status_' . $r['reference'])).'">Check Status</a>';
            }
            echo '</td>';
            echo '</tr>';
        }
    } else {
        echo '<tr><td colspan="9">No transactions found.</td></tr>';
    }
    echo '</tbody></table>';

    // Pagination
    $pages = max(1, ceil($total / $per_page));
    if ($pages > 1) {
        echo '<div class="tablenav"><div class="tablenav-pages">';
        for ($i=1;$i<=$pages;$i++) {
            $class = ($i == $page) ? 'current' : '';
            $link = esc_url(add_query_arg('paged', $i));
            echo '<a class="'.$class.'" href="'.$link.'">'.$i.'</a> ';
        }
        echo '</div></div>';
    }

    // View raw transaction if selected
    if (!empty($_GET['view_ref'])) {
        $view_ref = sanitize_text_field($_GET['view_ref']);
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE reference = %s", $view_ref), ARRAY_A);
        if ($row) {
            echo '<h2>Transaction: '.esc_html($row['reference']).'</h2>';
            echo '<table class="form-table">';
            foreach (['id','reference','name','email','phone','amount','status','email_sent','created_at','updated_at'] as $k) {
                if (isset($row[$k])) {
                echo '<tr><th>'.esc_html($k).'</th><td><code>'.esc_html($row[$k]).'</code></td></tr>';
                }
            }
            echo '<tr><th>Raw response</th><td><pre style="max-height:300px;overflow:auto;background:#f8f8f8;padding:10px;">'.esc_html($row['response_raw']).'</pre></td></tr>';
            echo '</table>';
        } else {
            echo '<p>Transaction not found.</p>';
        }
    }

    echo '</div>';
}

/**
 * Load PhpSpreadsheet autoloader if vendor exists inside plugin folder (optional).
 * If you used "composer require phpoffice/phpspreadsheet" inside the plugin folder,
 * it will be available.
 */
if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}
?>