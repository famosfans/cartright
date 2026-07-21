<?php

/**
 * Plugin Name:       Cartright for WooCommerce
 * Plugin URI:        https://cartright.co/
 * Description:       Session-verified abandoned-cart recovery for WooCommerce: tracks genuine human shopping sessions, reports revenue reconciled against real completed orders, and sends a recovery reminder through your own SMTP. Self-hosted, no external service.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * Author:            famosMedia Technologies
 * Author URI:        https://cartright.co/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cartright
 *
 * FREE CORE (WordPress.org-ready): no paid gating, no phone-home. The paid multi-step
 * sequence lives in the separate "Cartright Pro" add-on, which extends this core purely
 * via public hooks (`cartright_mail_sequence`, `cartright_dashboard_after_revenue`).
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

define('CARTRIGHT_VERSION', '0.1.0');
define('CARTRIGHT_FILE', __FILE__);
define('CARTRIGHT_PATH', plugin_dir_path(__FILE__));
define('CARTRIGHT_URL', plugin_dir_url(__FILE__));

// Lightweight PSR-4 autoloader for the HonestCartRecovery\ namespace.
spl_autoload_register(static function (string $class): void {
    $prefix = 'HonestCartRecovery\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = CARTRIGHT_PATH . 'src/' . $relative . '.php';
    if (is_file($file)) {
        require $file;
    }
});

register_activation_hook(__FILE__, static function (): void {
    \HonestCartRecovery\Tracking\CartRepository::installTable();
});

register_deactivation_hook(__FILE__, static function (): void {
    $ts = wp_next_scheduled('cartright_process_queue');
    if ($ts) {
        wp_unschedule_event($ts, 'cartright_process_queue');
    }
});

add_action('plugins_loaded', static function (): void {
    if (!class_exists('WooCommerce')) {
        return;
    }
    (new \HonestCartRecovery\Plugin())->boot();
});
