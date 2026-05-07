AOW Xcel PayGate
=================
Install:
1. Upload the 'aow-xcel-paygate' folder into /wp-content/plugins/
2. Activate the plugin in WP Admin -> Plugins
3. Go to Settings -> AOW Xcel PayGate, enter your API keys, configure SMS credentials (primary + optional secondary phone), and (optionally) add your Cloudflare Turnstile site/secret keys for robot protection.
4. Use shortcode [xcel_pay amount="50" name="Customer" email="cust@example.com"]

Notes:
- For Excel export (XLSX) install PhpSpreadsheet in plugin folder:
  composer require phpoffice/phpspreadsheet
- Ensure your site uses HTTPS.
