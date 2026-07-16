<?php

declare(strict_types=1);

/**
 * Tests the pure parts of the email template engine (placeholder substitution + the
 * "recovery link is always present" guarantee). No WordPress.
 *
 * Run:  docker run --rm -v "$PWD":/app -w /app php:8.2-cli php tests/templates_test.php
 */

require dirname(__DIR__) . '/src/Mail/Templates.php';

use HonestCartRecovery\Mail\Templates;

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $d = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else { $fail++; echo "  \033[31mFAIL\033[0m  $l" . ($d ? "  ($d)" : '') . "\n"; }
}

$vars = ['recovery_link' => 'https://shop.test/checkout?cartright_rt=TOK', 'site_name' => 'Test Shop'];

echo "\n== Templates::render ==\n";
$r = Templates::render('Come back to {site_name}: {recovery_link}', $vars);
check('substitutes site_name', str_contains($r, 'Test Shop'));
check('substitutes recovery_link', str_contains($r, 'https://shop.test/checkout?cartright_rt=TOK'));
check('no leftover placeholders', !str_contains($r, '{'));

echo "\n== ensureLink guarantee ==\n";
$noLink = Templates::render('Just a subject with no link', $vars, true);
check('appends link when body omits it', str_contains($noLink, $vars['recovery_link']));
$withLink = Templates::render('Here: {recovery_link}', $vars, true);
check('does not double-append when present', substr_count($withLink, $vars['recovery_link']) === 1);
check('ensureLink off = no append', !str_contains(Templates::render('no link', $vars, false), $vars['recovery_link']));

echo "\n== defaults ==\n";
$d = Templates::defaults();
check('has 3 default steps', count($d) === 3);
$allHaveLink = true;
foreach ($d as $step) {
    if (!str_contains($step['body'], '{recovery_link}') || ($step['subject'] ?? '') === '') { $allHaveLink = false; }
}
check('every default has {recovery_link} + a subject', $allHaveLink);

echo "\n----------------------------------------\n";
echo "  $pass passed, $fail failed\n\n";
exit($fail === 0 ? 0 : 1);
