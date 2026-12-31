<?php

declare(strict_types=1);

function fmc_collect_headers(string $text): array
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = preg_replace("/\n[ \t]+/", ' ', $text);
    $headers = [];
    foreach (explode("\n", $text) as $line) {
        if ($line === '') {
            break;
        };
        $separator = strpos($line, ':');
        if ($separator !== false) {
            $name = strtolower(substr($line, 0, $separator));
            $headers[$name] = trim(substr($line, $separator + 1));
        };
    };
    return $headers;
}

function fmc_dsn_address(string $field): ?string
{
    [$type, $address] = array_pad(explode(';', $field, 2), 2, '');
    if (strcasecmp(trim($type), 'rfc822') !== 0) {
        return null;
    };

    $address = trim($address);
    if (str_starts_with($address, '<') && str_ends_with($address, '>')) {
        $address = substr($address, 1, -1);
    };
    if (filter_var($address, FILTER_VALIDATE_EMAIL)) {
        return $address;
    };

    // FILTER_VALIDATE_EMAIL rejects spaces even in a quoted SMTP local part.
    if (strlen($address) <= 254
        && preg_match('~^"(?:[\x20-\x21\x23-\x5b\x5d-\x7e]|\\\\[\x20-\x7e])+"(@[^@]+)$~D', $address, $parts)
        && strlen($address) - strlen($parts[1]) <= 64
        && filter_var('user' . $parts[1], FILTER_VALIDATE_EMAIL)) {
        return $address;
    };
    return null;
}

// A null result allows the legacy parser to handle an unusable report.
function fmc_dsn_recipients(string $body): ?array
{
    $body = str_replace(["\r\n", "\r"], "\n", $body);
    $blocks = preg_split("/\n{2,}/", trim($body));
    $reports = null;
    $incompleteFailure = false;
    foreach (array_slice($blocks, 1) as $block) {
        $fields = fmc_collect_headers($block);
        $action = strtolower($fields['action'] ?? '');
        $status = $fields['status'] ?? '';
        $final = $fields['final-recipient'] ?? '';
        if (!in_array($action, ['failed', 'delayed', 'delivered', 'relayed', 'expanded'], true)
            || $final === ''
            || !preg_match('/^[245]\.\d{1,3}\.\d{1,3}(?:[ \t]*\(.*\))?$/D', $status)) {
            if ($action === 'failed') {
                $incompleteFailure = true;
            };
            continue;
        };
        if ($action !== 'failed' || $status[0] === '2') {
            $reports ??= [];
            continue;
        };
        $recipient = fmc_dsn_address($fields['original-recipient'] ?? '') ?? fmc_dsn_address($final);
        if ($recipient === null) {
            continue;
        };

        $diagnostic = explode(';', $fields['diagnostic-code'] ?? '', 2);
        $reports[$recipient] = trim($diagnostic[1] ?? '') ?: $status;
    };
    // A valid delay must not hide an incomplete failure from the legacy parser.
    return $reports === [] && $incompleteFailure ? null : $reports;
}
