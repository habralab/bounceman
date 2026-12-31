<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/func-dsn.php';

function expect_dsn_recipients(string $name, string $body, ?array $expected): void
{
    $actual = fmc_dsn_recipients($body);
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL: {$name}\nExpected: " . var_export($expected, true)
            . "\nActual:   " . var_export($actual, true) . "\n");
        exit(1);
    }
    fwrite(STDOUT, "PASS: {$name}\n");
}

$mixedRecipients = <<<'DSN'
Reporting-MTA: dns; mx.example.test

Final-Recipient: rfc822; delayed@example.test
Action: Delayed
Status: 4.2.0
Diagnostic-Code: smtp; 450 mailbox temporarily unavailable

Final-Recipient: rfc822; failed@example.test
Original-Recipient: rfc822; original@example.test
Action: FAILED
Status: 5.1.1
Diagnostic-Code: SMTP; 550 5.1.1 user unknown

Final-Recipient: rfc822; successful@example.test
Action: delivered
Status: 2.0.0

Final-Recipient: rfc822; deferred-by-code@example.test
Action: failed
Status: 4.3.2
Diagnostic-Code: smtp; 451 service temporarily unavailable
DSN;

expect_dsn_recipients('mixed recipient actions, original recipient, and 4.x.x failure', $mixedRecipients, [
    'original@example.test' => '550 5.1.1 user unknown',
    'deferred-by-code@example.test' => '451 service temporarily unavailable',
]);

$foldedAndFallback = <<<'DSN'
Reporting-MTA: dns; relay.example.test

Final-Recipient: rfc822; folded@example.test
Action: failed
Status: 5.2.2
Diagnostic-Code: smtp; 550 mailbox is full and the
 recipient is not accepting more messages

Final-Recipient: rfc822; fallback@example.test
Action: failed
Status: 5.1.1

Final-Recipient: rfc822; malformed@example.test
Action: failed
Diagnostic-Code: smtp;

Final-Recipient: rfc822; next@example.test
Action: failed
Status: 5.4.4
Diagnostic-Code: smtp; 550 destination host unavailable
DSN;

expect_dsn_recipients('folded diagnostic, status fallback, and isolated malformed block', $foldedAndFallback, [
    'folded@example.test' => '550 mailbox is full and the recipient is not accepting more messages',
    'fallback@example.test' => '5.1.1',
    'next@example.test' => '550 destination host unavailable',
]);

expect_dsn_recipients('valid delayed-only report', <<<'DSN'
Reporting-MTA: dns; relay.example.test

Final-Recipient: rfc822; pending@example.test
Action: delayed
Status: 4.4.1
DSN, []);

expect_dsn_recipients('unusable report allows legacy fallback', <<<'DSN'
Reporting-MTA: dns; relay.example.test

Final-Recipient: rfc822; pending@example.test
Action: failed
DSN, null);

expect_dsn_recipients('incomplete failure with a valid delay allows legacy fallback', <<<'DSN'
Reporting-MTA: dns; relay.example.test

Final-Recipient: rfc822; failed@example.test
Action: failed

Final-Recipient: rfc822; pending@example.test
Action: delayed
Status: 4.4.1
DSN, null);

expect_dsn_recipients('quoted ASCII local parts', <<<'DSN'
Reporting-MTA: dns; relay.example.test

Final-Recipient: rfc822; "user name"@example.test
Action: failed
Status: 5.1.1

Final-Recipient: rfc822; "user\"quote"@example.test
Action: failed
Status: 5.1.2

Final-Recipient: rfc822; "user name"@bad..test
Action: failed
Status: 5.1.1
DSN, [
    '"user name"@example.test' => '5.1.1',
    '"user\\"quote"@example.test' => '5.1.2',
]);

fwrite(STDOUT, "All synthetic DSN regression checks passed.\n");
