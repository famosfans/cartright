<?php

declare(strict_types=1);

namespace HonestCartRecovery\Mail;

/**
 * Per-step recovery email templates (subject + body), editable by the store owner.
 * Stored in wp_options; sensible defaults ship so it works out of the box.
 *
 * Placeholders: {recovery_link} (required — auto-appended if missing) and {site_name}.
 * render() is pure (unit-tested); get()/save() touch wp_options (WP glue).
 */
final class Templates
{
    public const OPTION = 'cartright_templates';

    /** @return array<int,array{subject:string,body:string}> */
    public static function defaults(): array
    {
        return [
            [
                'subject' => 'You left something in your cart',
                'body'    => "Hi,\n\nYou left items in your cart at {site_name}. Pick up right where you left off:\n\n{recovery_link}\n\nThanks!",
            ],
            [
                'subject' => 'Still thinking it over?',
                'body'    => "Hi,\n\nYour cart at {site_name} is still saved. Complete your order here:\n\n{recovery_link}",
            ],
            [
                'subject' => 'Last reminder about your cart',
                'body'    => "Hi,\n\nA final reminder — your cart at {site_name} is waiting for you:\n\n{recovery_link}",
            ],
        ];
    }

    /** Effective template for a step: saved value if set, else the default (clamped). */
    public static function get(int $step): array
    {
        $saved = get_option(self::OPTION, []);
        $saved = is_array($saved) ? $saved : [];
        $defaults = self::defaults();
        $def = $defaults[$step] ?? $defaults[count($defaults) - 1];
        $s = is_array($saved[$step] ?? null) ? $saved[$step] : [];

        return [
            'subject' => isset($s['subject']) && $s['subject'] !== '' ? (string) $s['subject'] : $def['subject'],
            'body'    => isset($s['body']) && $s['body'] !== '' ? (string) $s['body'] : $def['body'],
        ];
    }

    /** @param array<int,array{subject?:string,body?:string}> $steps */
    public static function save(array $steps): void
    {
        $clean = [];
        foreach ($steps as $i => $s) {
            $clean[(int) $i] = [
                'subject' => sanitize_text_field((string) ($s['subject'] ?? '')),
                'body'    => sanitize_textarea_field((string) ($s['body'] ?? '')),
            ];
        }
        update_option(self::OPTION, $clean, false);
    }

    /**
     * Substitute placeholders. Pure — no WordPress. Guarantees the recovery link is
     * present in a body (appended if the template omitted {recovery_link}).
     *
     * @param array{recovery_link?:string,site_name?:string} $vars
     */
    public static function render(string $tpl, array $vars, bool $ensureLink = false): string
    {
        $link = (string) ($vars['recovery_link'] ?? '');
        $out = strtr($tpl, [
            '{recovery_link}' => $link,
            '{site_name}'     => (string) ($vars['site_name'] ?? ''),
        ]);

        if ($ensureLink && $link !== '' && strpos($out, $link) === false) {
            $out .= "\n\n" . $link;
        }

        return $out;
    }
}
