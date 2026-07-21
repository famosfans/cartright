<?php

declare(strict_types=1);

namespace HonestCartRecovery\Admin;

use HonestCartRecovery\Mail\Templates;
use HonestCartRecovery\Recovery\Recovery;

/**
 * WooCommerce → Cartright dashboard.
 *
 * Shows real recovered revenue (reconciled against actual orders) plus a transparent
 * breakdown of what was counted vs filtered — and *why* each suspicious cart was excluded.
 */
final class Dashboard
{
    private string $secret;

    public function __construct(string $secret)
    {
        $this->secret = $secret;
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'menu']);
    }

    public function menu(): void
    {
        add_submenu_page(
            'woocommerce',
            __('Cartright', 'cartright'),
            __('Cartright', 'cartright'),
            'manage_woocommerce',
            'cartright',
            [$this, 'render']
        );
    }

    public function render(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $this->handleTemplatePost();

        global $wpdb;
        $t = $wpdb->prefix . 'cartright_carts';

        $counts = [
            'verified'   => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE status = 'verified'"),
            'started'    => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE status = 'started'"),
            'suspicious' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE status = 'suspicious'"),
        ];

        $recon = (new Recovery($this->secret))->reconcileAll();

        $filtered = $wpdb->get_results(
            "SELECT session_id, score, reasons, updated FROM {$t}
             WHERE status = 'suspicious' ORDER BY updated DESC LIMIT 50",
            ARRAY_A
        ) ?: [];

        echo '<div class="wrap">';
        echo '<h1>' . esc_html__('Cartright', 'cartright') . '</h1>';

        // Extension point: the Pro add-on renders its license box + advanced widgets here.
        do_action('cartright_dashboard_after_revenue');

        // Trust headline: real money, reconciled.
        echo '<h2>' . esc_html__('Recovered revenue (reconciled to real orders)', 'cartright') . '</h2>';
        // wc_price() returns safe, WooCommerce-generated price HTML; wp_kses_post keeps the
        // markup intact (esc_html would double-escape it and print raw <span> tags).
        echo '<p style="font-size:2em;margin:0">' . wp_kses_post(wc_price($recon->recoveredRevenue())) . '</p>';
        echo '<p class="description">' . sprintf(
            /* translators: 1: recovered order count, 2: rejected attribution count */
            esc_html__('%1$d orders recovered · %2$d attribution claims rejected (unpaid / no valid token / duplicate).', 'cartright'),
            (int) $recon->recoveredCount,
            (int) $recon->rejectedCount
        ) . '</p>';

        // Bucket split.
        echo '<h2>' . esc_html__('Cart signal quality', 'cartright') . '</h2>';
        echo '<ul>';
        echo '<li><strong>' . esc_html((string) $counts['verified']) . '</strong> ' . esc_html__('verified (real human sessions — counted & mailed)', 'cartright') . '</li>';
        echo '<li><strong>' . esc_html((string) $counts['started']) . '</strong> ' . esc_html__('started (low-confidence, e.g. JS disabled — held, not mailed aggressively)', 'cartright') . '</li>';
        echo '<li><strong>' . esc_html((string) $counts['suspicious']) . '</strong> ' . esc_html__('suspicious (bot / direct-API noise — filtered OUT of your numbers)', 'cartright') . '</li>';
        echo '</ul>';

        // The transparency table: WHY each cart was filtered.
        echo '<h2>' . esc_html__('Filtered out — and why', 'cartright') . '</h2>';
        echo '<table class="widefat striped"><thead><tr>';
        echo '<th>' . esc_html__('Session', 'cartright') . '</th>';
        echo '<th>' . esc_html__('Score', 'cartright') . '</th>';
        echo '<th>' . esc_html__('Reasons', 'cartright') . '</th>';
        echo '</tr></thead><tbody>';
        if (!$filtered) {
            echo '<tr><td colspan="3">' . esc_html__('Nothing filtered yet.', 'cartright') . '</td></tr>';
        }
        foreach ($filtered as $row) {
            echo '<tr>';
            echo '<td>' . esc_html((string) $row['session_id']) . '</td>';
            echo '<td>' . esc_html((string) $row['score']) . '</td>';
            echo '<td><code>' . esc_html((string) $row['reasons']) . '</code></td>';
            echo '</tr>';
        }
        echo '</tbody></table>';

        $this->renderTemplateEditor();

        echo '</div>';
    }

    /** How many recovery steps are active (Pro extends this via the cartright_mail_sequence filter). */
    private function stepCount(): int
    {
        $seq = apply_filters('cartright_mail_sequence', [60]);

        return is_array($seq) ? max(1, count($seq)) : 1;
    }

    /** Nonce-guarded save of the per-step email templates. */
    private function handleTemplatePost(): void
    {
        if (empty($_POST['cartright_tpl_nonce'])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['cartright_tpl_nonce'])), 'cartright_templates')) {
            return;
        }
        $steps = isset($_POST['cartright_tpl']) && is_array($_POST['cartright_tpl'])
            ? wp_unslash($_POST['cartright_tpl'])
            : [];
        Templates::save($steps);
        echo '<div class="notice notice-success inline"><p>'
            . esc_html__('Recovery email templates saved.', 'cartright') . '</p></div>';
    }

    private function renderTemplateEditor(): void
    {
        $count = $this->stepCount();
        $seq = apply_filters('cartright_mail_sequence', [60]);

        echo '<h2>' . esc_html__('Recovery emails', 'cartright') . '</h2>';
        echo '<p class="description">'
            . esc_html__('Sent to verified abandoned carts through your own SMTP. Placeholders: {recovery_link}, {site_name}.', 'cartright');
        if ($count === 1) {
            echo ' ' . esc_html__('The free core sends one reminder.', 'cartright')
                . ' <a href="https://cartright.co/#pricing" target="_blank" rel="noopener noreferrer">'
                . esc_html__('Cartright Pro unlocks the full 3-step sequence.', 'cartright')
                . '</a>';
        }
        echo '</p>';

        echo '<form method="post">';
        wp_nonce_field('cartright_templates', 'cartright_tpl_nonce');
        echo '<table class="form-table" role="presentation"><tbody>';
        for ($i = 0; $i < $count; $i++) {
            $idx = absint($i);
            $tpl = Templates::get($i);
            $mins = (int) ($seq[$i] ?? 0);
            if ($mins >= 1440) {
                $days = intdiv($mins, 1440);
                /* translators: %d: number of days */
                $when = sprintf(_n('%d day', '%d days', $days, 'cartright'), $days);
            } else {
                /* translators: %d: number of minutes */
                $when = sprintf(_n('%d minute', '%d minutes', $mins, 'cartright'), $mins);
            }

            echo '<tr><th scope="row">' . sprintf(
                /* translators: 1: step number, 2: human-readable delay such as "1 day" */
                esc_html__('Step %1$d (after %2$s)', 'cartright'),
                absint($i + 1),
                esc_html($when)
            ) . '</th><td>';
            echo '<input type="text" name="cartright_tpl[' . esc_attr((string) $idx) . '][subject]" class="regular-text" style="width:100%;max-width:520px" value="'
                . esc_attr($tpl['subject']) . '" placeholder="' . esc_attr__('Subject', 'cartright') . '" /><br>';
            echo '<textarea name="cartright_tpl[' . esc_attr((string) $idx) . '][body]" rows="5" style="width:100%;max-width:520px;margin-top:6px">'
                . esc_textarea($tpl['body']) . '</textarea>';
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        submit_button(__('Save templates', 'cartright'));
        echo '</form>';
    }
}
