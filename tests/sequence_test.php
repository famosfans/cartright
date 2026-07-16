<?php

declare(strict_types=1);

/**
 * Tests SequencePlanner — the "which recovery mail is due" logic. No WordPress.
 * Run:  docker run --rm -v "$PWD":/app -w /app php:8.2-cli php tests/sequence_test.php
 */

require dirname(__DIR__) . '/src/Mail/SequencePlanner.php';

use HonestCartRecovery\Mail\SequencePlanner;

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $d = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else { $fail++; echo "  \033[31mFAIL\033[0m  $l" . ($d ? "  ($d)" : '') . "\n"; }
}

$MIN = 60;
$p = new SequencePlanner([60, 1440, 4320]); // 1h, 24h, 72h
$t0 = 1_700_000_000;

echo "\n== SequencePlanner ==\n";
check('nothing due before 1h', $p->dueStep($t0, $t0 + 30 * $MIN, 0, false, false) === null);
check('step 0 due at 1h', $p->dueStep($t0, $t0 + 60 * $MIN, 0, false, false) === 0);
check('step 0 still due at 2h if none sent', $p->dueStep($t0, $t0 + 120 * $MIN, 0, false, false) === 0);
check('step 1 not due at 2h (only 1 sent, needs 24h)', $p->dueStep($t0, $t0 + 120 * $MIN, 1, false, false) === null);
check('step 1 due at 24h', $p->dueStep($t0, $t0 + 1440 * $MIN, 1, false, false) === 1);
check('step 2 due at 72h', $p->dueStep($t0, $t0 + 4320 * $MIN, 2, false, false) === 2);
check('sequence exhausted after 3 sent', $p->dueStep($t0, $t0 + 9999 * $MIN, 3, false, false) === null);
check('recovered → nothing due', $p->dueStep($t0, $t0 + 4320 * $MIN, 0, true, false) === null);
check('opted out → nothing due', $p->dueStep($t0, $t0 + 4320 * $MIN, 0, false, true) === null);
check('stepCount = 3', $p->stepCount() === 3);

echo "\n----------------------------------------\n";
echo "  $pass passed, $fail failed\n\n";
exit($fail === 0 ? 0 : 1);
