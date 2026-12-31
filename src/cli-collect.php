<?php

declare(strict_types=1);

include_once __DIR__ . '/func-dsn.php';

// Null is an IMAP error, false is unrecognized mail, and an array is a recognized report.
function fmc_collect_reports($imap, int $uid, array $headers): array|false|null
{
    $structure = imap_fetchstructure($imap, $uid, FT_UID);
    if ($structure === false) {
        return null;
    };

    if ($structure->type === TYPEMULTIPART && strcasecmp($structure->subtype ?? '', 'report') === 0) {
        foreach ($structure->parts ?? [] as $index => $part) {
            if ($part->type !== TYPEMESSAGE || strcasecmp($part->subtype ?? '', 'delivery-status') !== 0) {
                continue;
            };
            $body = imap_fetchbody($imap, $uid, (string) ($index + 1), FT_UID | FT_PEEK);
            if ($body === false) {
                return null;
            };
            $body = match ($part->encoding) {
                ENCBASE64 => base64_decode($body, true),
                ENCQUOTEDPRINTABLE => quoted_printable_decode($body),
                default => $body
            };
            $reports = $body === false ? null : fmc_dsn_recipients($body);
            if ($reports !== null) {
                return $reports;
            };
            break;
        };
    };

    if (empty($headers['x-failed-recipients']) || empty($headers['envelope-to']) || empty($headers['delivery-date'])) {
        return false;
    };

    $body = imap_body($imap, $uid, FT_UID | FT_PEEK);
    if ($body === false) {
        return null;
    };
    $body = explode('------ This is a copy of the message, including all the headers. ------', $body, 2)[0];
    $text = explode('The following address(es) failed:', $body, 2);
    return [$headers['x-failed-recipients'] => trim($text[1] ?? $text[0])];
}

function fmc_collect_process(array $mbox, PDO $mysql, PDOStatement $bounce_stmt, PDOStatement $log_stmt): void
{
    printf("Mailbox: %s\n", $mbox['name']);
    $start_time = time();

    $spec = sprintf("{%s%s}%s", $mbox['host'], $mbox['secure'] ? '/ssl' : '', $mbox['finbox']);
    $imap = @imap_open($spec, $mbox['username'], $mbox['password'], CL_EXPUNGE);
    if (!$imap) {
        printf("Unable to connect: %s\n", imap_last_error());
        return;
    };

    $mids = imap_search($imap, 'ALL', SE_UID) ?: [];
    $mcount = count($mids);
    $skipped = $added = $failed = 0;
    printf("Messages: %d\n", $mcount);

    foreach ($mids as $idx => $mid) {

        if ($idx && ($idx % 100 == 0)) {
            printf('[%d]', $idx);
        };

        $ov = imap_fetch_overview($imap, strval($mid), FT_UID);
        if (!$ov) {
            echo 'E';
            error_log(imap_last_error() ?: 'Cannot fetch IMAP overview for UID ' . $mid);
            continue;
        };
        if ($ov[0]->deleted ?? false) {
            echo 'D';
            continue;
        };

        $hinfo = imap_fetchheader($imap, $mid, FT_UID);
        $headers = $hinfo === false ? [] : fmc_collect_headers($hinfo);
        $reports = $hinfo === false ? null : fmc_collect_reports($imap, $mid, $headers);
        if ($reports === null) {
            ++$failed;
            echo 'E';
            error_log(imap_last_error() ?: 'Cannot fetch IMAP report for UID ' . $mid);
            continue;
        };
        if ($reports === false || $reports === []) {
            $folder = $reports === false ? $mbox['fjunk'] : $mbox['ftrash'];
            if (imap_mail_move($imap, strval($mid), $folder, CP_UID)) {
                ++$skipped;
                echo $reports === false ? '!' : '~';
            } else {
                ++$failed;
                echo 'E';
                error_log(imap_last_error() ?: 'Cannot move IMAP message to ' . $folder . ' for UID ' . $mid);
            };
            continue;
        };

        $date = empty($headers['delivery-date']) ? false : strtotime($headers['delivery-date']);
        if ($date === false) {
            $date = $ov[0]->udate ?? 0;
        };
        if ($date <= 0) {
            ++$failed;
            echo 'E';
            error_log('Missing delivery timestamp for message UID ' . $mid);
            continue;
        };

        try {
            $mysql->beginTransaction();
            foreach ($reports as $recipient => $error_text) {
                $encoded = quoted_printable_encode(substr($error_text, 0, 65535));
                if (strlen($encoded) > 65535) {
                    // Leave room for encoding expansion and soft line breaks in a TEXT column.
                    $encoded = quoted_printable_encode(substr($error_text, 0, 20000));
                };
                $bounce_stmt->execute([
                    'mbox_id' => $mbox['id'],
                    'date' => $date,
                    'env_to' => ($headers['envelope-to'] ?? '') ?: $mbox['username'],
                    'fld_rcpt' => $recipient,
                    'err_txt' => $encoded
                ]);
            };
            $mysql->commit();
        } catch (PDOException $ex) {
            if ($mysql->inTransaction()) {
                $mysql->rollBack();
            };
            ++$failed;
            echo 'E';
            error_log($ex->getMessage());
            continue;
        };

        if (imap_mail_move($imap, strval($mid), $mbox['ftrash'], CP_UID)) {
            ++$added;
            echo '.';
        } else {
            ++$failed;
            echo 'E';
            error_log(imap_last_error() ?: 'Cannot move IMAP message to Trash for UID ' . $mid);
        };
    };

    if ($mcount) {
        printf("\n");
    };

    $finish_time = time();

    try {
        $log_stmt->execute([
            'mbox_id' => $mbox['id'],
            'ctime' => $start_time,
            'duration' => $finish_time - $start_time,
            'processed' => $mcount,
            'success' => $added,
            'fail' => $failed,
            'skip' => $skipped
        ]);
    } catch (PDOException $ex) {
        printf("Cannot save log: %s\n" . $ex->getMessage());
    };

    imap_expunge($imap);
    imap_close($imap);
    printf("Done\n");
};

return function (array $config, array $argv): int
{
    $mysql = dbc($config['mysql']);

    if (!$mysql->query('select get_lock("imap_collect", 0)')->fetchColumn()) {
        printf("Already running\n");
        return 0;
    };

    printf(
        "Collecting\n" .
        "Legend:\n" .
        ". - bounce recorded and moved to \"Trash\"\n" .
        "~ - recognized report without a bounce, moved to \"Trash\"\n" .
        "! - unrecognized message moved to \"Junk\"\n" .
        "D - skipped because marked as deleted\n" .
        "E - error on message processing\n"
    );

    $bounce_stmt = $mysql->prepare(
        'insert into `bounce` ' .
        '(`mbox_id`, `delivery_date`, `envelope_to`, `recipient`, `error_text`) '.
        'values ' .
        '(:mbox_id, :date, :env_to, :fld_rcpt, :err_txt)'
    );

    $log_stmt = $mysql->prepare(
        'insert into `log` ' .
        '(`mbox_id`, `ctime`, `duration`, `processed`, `success`, `fail`, `skip`) ' .
        'values ' .
        '(:mbox_id, :ctime, :duration, :processed, :success, :fail, :skip)'
    );

    $mboxes = $mysql->query('select * from `mbox` where `is_active`')->fetchAll();

    foreach ($mboxes as $mbox) {
        fmc_collect_process($mbox, $mysql, $bounce_stmt, $log_stmt);
    };

    // Remove all IMAP errors. Otherwise they will be printed.
    imap_errors();

    $mysql->query('select release_lock("imap_collect")')->fetchColumn();

    return 0;
};
