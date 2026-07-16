<?php

declare(strict_types=1);

namespace HonestCartRecovery\Mail;

use HonestCartRecovery\Recovery\RecoveryToken;

/**
 * Sends the recovery sequence via wp_mail() — which routes through whatever SMTP/SES
 * plugin the store already uses (FluentSMTP, WP Mail SMTP, …). We run NO sending infra:
 * that's what keeps this a pay-once, self-hosted product instead of a $50/mo SaaS.
 *
 * Only carts the tracking core marked `verified` + `recoverable` (real human + has email)
 * ever receive mail — the honest-tracking guarantee extends to "we don't spam bots or
 * inflate your send volume".
 */
final class Mailer
{
    private SequencePlanner $planner;
    private RecoveryToken $tokens;

    /** @param int[] $delaysMinutes */
    public function __construct(string $secret, array $delaysMinutes = [60, 1440, 4320])
    {
        $this->planner = new SequencePlanner($delaysMinutes);
        $this->tokens = new RecoveryToken($secret);
    }

    /** Cron entrypoint: scan due carts, send the next step, advance the counter. */
    public function processQueue(): void
    {
        global $wpdb;
        $t = $wpdb->prefix . 'cartright_carts';
        $now = time();

        $carts = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$t}
                 WHERE status = 'verified' AND recoverable = 1
                   AND recovered = 0 AND opted_out = 0
                   AND email IS NOT NULL AND steps_sent < %d",
                $this->planner->stepCount()
            ),
            ARRAY_A
        ) ?: [];

        foreach ($carts as $cart) {
            $due = $this->planner->dueStep(
                abandonedAt: (int) $cart['abandoned_at'],
                now: $now,
                stepsSent: (int) $cart['steps_sent'],
                recovered: (bool) $cart['recovered'],
                optedOut: (bool) $cart['opted_out'],
            );
            if ($due === null) {
                continue;
            }

            if ($this->sendStep($cart, $due, $now)) {
                $wpdb->update($t, [
                    'steps_sent' => (int) $cart['steps_sent'] + 1,
                    'updated'    => $now,
                ], ['id' => (int) $cart['id']]);
            }
        }
    }

    private function sendStep(array $cart, int $step, int $now): bool
    {
        $token = $this->tokens->issue((int) $cart['id'], (string) $cart['session_id'], $now);
        $link = esc_url_raw(add_query_arg('cartright_rt', $token, wc_get_checkout_url()));

        $tpl = Templates::get($step);
        $vars = ['recovery_link' => $link, 'site_name' => get_bloginfo('name')];
        $subject = Templates::render($tpl['subject'], $vars);
        $body = Templates::render($tpl['body'], $vars, true); // ensure the link is present

        $headers = ['Content-Type: text/plain; charset=UTF-8'];

        return (bool) wp_mail((string) $cart['email'], $subject, $body, $headers);
    }
}
