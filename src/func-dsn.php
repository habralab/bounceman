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
    $address = trim($address, " \t<>");
    return strcasecmp(trim($type), 'rfc822') === 0 && filter_var($address, FILTER_VALIDATE_EMAIL)
        ? $address
        : null;
}

function fmc_dsn_recipients(string $body): array
{
    $body = str_replace(["\r\n", "\r"], "\n", $body);
    $blocks = preg_split("/\n{2,}/", trim($body));
    $reports = [];
    foreach (array_slice($blocks, 1) as $block) {
        $fields = fmc_collect_headers($block);
        $status = $fields['status'] ?? '';
        if (strcasecmp($fields['action'] ?? '', 'failed') !== 0
            || !preg_match('/^[45]\.\d{1,3}\.\d{1,3}(?:[ \t]*\(.*\))?$/D', $status)) {
            continue;
        };

        $final = $fields['final-recipient'] ?? '';
        if ($final === '') {
            continue;
        };
        $recipient = fmc_dsn_address($fields['original-recipient'] ?? '') ?? fmc_dsn_address($final);
        if ($recipient === null) {
            continue;
        };

        $diagnostic = explode(';', $fields['diagnostic-code'] ?? '', 2);
        $reports[$recipient] = trim($diagnostic[1] ?? '') ?: $status;
    };
    return $reports;
}
