# Plugin Portability Guide

## ✅ Works On: WordPress Sites

This plugin is built specifically for **WordPress** and will work on:
- ✅ Any WordPress installation (WordPress 5.0+)
- ✅ WordPress.com (if plugins are allowed)
- ✅ Self-hosted WordPress sites
- ✅ WordPress multisite installations
- ✅ Local development environments (Local, XAMPP, etc.)

## ❌ Does NOT Work On: Non-WordPress Platforms

This plugin **will not work** on other platforms without significant rewriting:
- ❌ Drupal
- ❌ Joomla
- ❌ Laravel (standalone)
- ❌ React/Next.js
- ❌ Vue/Nuxt.js
- ❌ Custom PHP applications
- ❌ Other CMS platforms

## WordPress Dependencies

This plugin uses many WordPress-specific features:

### Core WordPress Functions:
- `register_activation_hook()` - Plugin activation
- `register_deactivation_hook()` - Plugin deactivation
- `add_action()` - WordPress hooks system
- `add_filter()` - WordPress filters
- `add_shortcode()` - Shortcode system
- `add_menu_page()` - Admin menu creation
- `register_setting()` - Settings API
- `get_option()` / `update_option()` - Options storage
- `wp_remote_get()` / `wp_remote_post()` - HTTP requests
- `wp_safe_redirect()` - Redirects
- `wp_verify_nonce()` - Security nonces
- `rest_url()` - REST API URLs
- `register_rest_route()` - REST endpoints
- `wp_schedule_event()` - Cron jobs
- `wp_enqueue_scripts()` - Script/style enqueuing

### Database:
- `$wpdb` - WordPress database abstraction
- `dbDelta()` - Database schema management

### Other WordPress Features:
- Template system (`template_redirect` hook)
- Content filters (`the_content` filter)
- WordPress REST API
- WordPress admin interface

## How to Move to Another WordPress Site

### Step 1: Copy Files
1. Copy the entire `aow-xcel-paygate` folder
2. Upload to `/wp-content/plugins/` on the new WordPress site

### Step 2: Activate Plugin
1. Go to WordPress Admin → Plugins
2. Find "AOW Xcel PayGate"
3. Click "Activate"

### Step 3: Configure Settings
1. Go to **Xcel Payments → Settings**
2. Enter all your configuration:
   - Public Key
   - Merchant ID
   - API Key
   - Country Code
   - Currency
   - Product ID
   - SMS credentials (Deywuro)
   - Admin phone number

### Step 4: Test
1. Create a test page with shortcode: `[xcel_pay amount="1" product_id="Lt6FOaIIx"]`
2. Test payment flow
3. Verify SMS notifications work

## Important Notes

1. **Database**: The plugin creates its own table on activation, so database is automatically set up on each WordPress site

2. **Settings**: Settings are stored in WordPress options table, so you'll need to reconfigure on each new site

3. **No Data Transfer Needed**: Each WordPress installation will have its own transaction records

4. **Requirements**:
   - PHP 7.4 or higher
   - MySQL 5.6+ or MariaDB 10.0+
   - WordPress 5.0+
   - HTTPS (for payment security)

5. **Optional**: If you need XLSX export, run `composer require phpoffice/phpspreadsheet` in the plugin folder

## To Use on Non-WordPress Platforms

If you need this functionality on a non-WordPress platform, you would need to:

1. **Rewrite the entire plugin** in that platform's framework
2. **Implement equivalent features**:
   - Admin interface
   - Settings storage
   - Database management
   - REST API endpoints
   - Webhook handling
   - Cron/scheduled tasks
   - Shortcode system (or equivalent)

This would essentially be creating a new application from scratch.

## Summary

✅ **Yes** - It works on any WordPress site (just copy and activate)  
❌ **No** - It does NOT work on other platforms without complete rewrite


