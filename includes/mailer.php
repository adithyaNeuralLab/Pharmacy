<?php
/**
 * Pure-PHP Email Delivery Helper (No Composer / No External Dependencies).
 * Supports both PHP's native `mail()` transport and direct RFC 5321 SMTP sockets
 * with STARTTLS (`tls`), implicit TLS (`ssl`), and `AUTH LOGIN`.
 */

require_once __DIR__ . '/pharmacy_helpers.php';

function mailer_sanitize_header(string $value): string
{
    return trim(str_replace(["\r", "\n", "\0"], ' ', $value));
}

function mailer_is_valid_email(string $email): bool
{
    $clean = trim($email);
    if ($clean === '' || preg_match('/[\r\n\0]/', $clean)) {
        return false;
    }
    return filter_var($clean, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Read a complete single-line or multi-line SMTP server response.
 * Returns [code (int), rawResponse (string)].
 */
function mailer_smtp_read($socket): array
{
    $response = '';
    $code = 0;
    while (!feof($socket)) {
        $line = fgets($socket, 1024);
        if ($line === false) {
            break;
        }
        $response .= $line;
        if (preg_match('/^(\d{3})([\s-])/', $line, $m)) {
            $code = (int)$m[1];
            if ($m[2] === ' ') {
                break;
            }
        } else {
            break;
        }
    }
    return [$code, trim($response)];
}

/**
 * Send an SMTP command and validate expected response code(s).
 */
function mailer_smtp_cmd($socket, string $command, array $expectedCodes): string
{
    fwrite($socket, $command . "\r\n");
    [$code, $resp] = mailer_smtp_read($socket);
    if (!in_array($code, $expectedCodes, true)) {
        throw new RuntimeException('SMTP error (' . $code . '): ' . ($resp !== '' ? $resp : 'No response from server'));
    }
    return $resp;
}

/**
 * Build MIME headers and body (plain text or multipart/alternative with HTML).
 */
function mailer_build_mime_message(
    string $fromEmail,
    string $fromName,
    string $toEmail,
    string $subject,
    string $textBody,
    ?string $htmlBody = null
): array {
    $safeFromName = mailer_sanitize_header($fromName);
    $encodedName = $safeFromName !== '' ? ('=?UTF-8?B?' . base64_encode($safeFromName) . '?=') : '';
    $fromHeader = $encodedName !== '' ? ($encodedName . ' <' . $fromEmail . '>') : $fromEmail;
    $encodedSubject = '=?UTF-8?B?' . base64_encode(mailer_sanitize_header($subject)) . '?=';
    $dateHeader = gmdate('D, d M Y H:i:s +0000');
    $msgId = '<pharmacia-' . bin2hex(random_bytes(8)) . '@' . preg_replace('/[^a-zA-Z0-9.-]/', '', (string)($_SERVER['SERVER_NAME'] ?? 'localhost')) . '>';

    $headers = [
        'Date: ' . $dateHeader,
        'Message-ID: ' . $msgId,
        'From: ' . $fromHeader,
        'Reply-To: ' . $fromEmail,
        'MIME-Version: 1.0',
        'X-Mailer: Pharmacia-DBMS/2.5',
    ];

    $normText = str_replace(["\r\n", "\r"], "\n", $textBody);
    $normText = str_replace("\n", "\r\n", $normText);

    if ($htmlBody !== null && trim($htmlBody) !== '') {
        $boundary = 'b1_' . bin2hex(random_bytes(12));
        $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';

        $normHtml = str_replace(["\r\n", "\r"], "\n", $htmlBody);
        $normHtml = str_replace("\n", "\r\n", $normHtml);

        $body = "--{$boundary}\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($normText))
            . "--{$boundary}\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($normHtml))
            . "--{$boundary}--\r\n";
    } else {
        $headers[] = 'Content-Type: text/plain; charset=UTF-8';
        $headers[] = 'Content-Transfer-Encoding: base64';
        $body = chunk_split(base64_encode($normText));
    }

    return [
        'to' => $toEmail,
        'subject' => $encodedSubject,
        'headers' => $headers,
        'body' => $body,
    ];
}

/**
 * Send email via direct SMTP socket (supports none, tls/STARTTLS, ssl/SMTPS, and AUTH LOGIN).
 */
function mailer_send_smtp(array $cfg, array $mime, string $fromEmail): void
{
    $host = trim((string)($cfg['smtp_host'] ?? ''));
    $port = (int)($cfg['smtp_port'] ?? 587);
    $enc = strtolower(trim((string)($cfg['smtp_encryption'] ?? 'tls')));
    $user = (string)($cfg['smtp_username'] ?? '');
    $pass = (string)($cfg['smtp_password'] ?? '');

    if ($host === '' || $port < 1 || $port > 65535) {
        throw new RuntimeException('SMTP host and valid port are required when using SMTP transport.');
    }

    $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $ctx = stream_context_create([
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
        ],
    ]);

    $errno = 0;
    $errstr = '';
    $socket = @stream_socket_client($remote, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
    if (!$socket) {
        throw new RuntimeException('Could not connect to SMTP server ' . $host . ':' . $port . ' (' . $errstr . ').');
    }

    stream_set_timeout($socket, 10);
    try {
        [$greetCode, $greetResp] = mailer_smtp_read($socket);
        if ($greetCode !== 220) {
            throw new RuntimeException('Unexpected SMTP greeting (' . $greetCode . '): ' . $greetResp);
        }

        $ehloHost = preg_replace('/[^a-zA-Z0-9.-]/', '', (string)(gethostname() ?: 'localhost')) ?: 'localhost';
        mailer_smtp_cmd($socket, 'EHLO ' . $ehloHost, [250]);

        if ($enc === 'tls') {
            mailer_smtp_cmd($socket, 'STARTTLS', [220]);
            $cryptoOk = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if ($cryptoOk !== true) {
                throw new RuntimeException('SMTP STARTTLS negotiation failed.');
            }
            mailer_smtp_cmd($socket, 'EHLO ' . $ehloHost, [250]);
        }

        if ($user !== '') {
            mailer_smtp_cmd($socket, 'AUTH LOGIN', [334]);
            mailer_smtp_cmd($socket, base64_encode($user), [334]);
            mailer_smtp_cmd($socket, base64_encode($pass), [235]);
        }

        mailer_smtp_cmd($socket, 'MAIL FROM:<' . $fromEmail . '>', [250]);
        mailer_smtp_cmd($socket, 'RCPT TO:<' . $mime['to'] . '>', [250, 251]);
        mailer_smtp_cmd($socket, 'DATA', [354]);

        $rawHeaders = implode("\r\n", array_merge(
            ['To: <' . $mime['to'] . '>', 'Subject: ' . $mime['subject']],
            $mime['headers']
        ));
        $dataPayload = $rawHeaders . "\r\n\r\n" . $mime['body'];
        // RFC 5321 transparency: dot-stuff lines starting with "."
        $dataPayload = preg_replace('/^\./m', '..', $dataPayload);
        fwrite($socket, $dataPayload . "\r\n.\r\n");

        [$dataCode, $dataResp] = mailer_smtp_read($socket);
        if ($dataCode !== 250) {
            throw new RuntimeException('SMTP DATA rejected (' . $dataCode . '): ' . $dataResp);
        }

        @fwrite($socket, "QUIT\r\n");
    } finally {
        fclose($socket);
    }
}

/**
 * Send an email using pharmacy settings (`mail` or `smtp` transport).
 * Returns ['ok' => bool, 'error' => string, 'transport' => string].
 */
function send_pharmacy_email(
    mysqli $conn,
    string $to,
    string $subject,
    string $textBody,
    ?string $htmlBody = null,
    ?array $settingsOverride = null
): array {
    $cfg = $settingsOverride ?? get_pharmacy_settings($conn);
    $transport = strtolower(trim((string)($cfg['mail_transport'] ?? 'mail')));
    if (!in_array($transport, ['mail', 'smtp'], true)) {
        $transport = 'mail';
    }

    $toClean = trim($to);
    $fromEmail = trim((string)($cfg['mail_from_email'] ?? 'noreply@pharmacia.local'));
    $fromName = trim((string)($cfg['mail_from_name'] ?? ($cfg['pharmacy_name'] ?? 'Pharmacia Alerts')));

    if (!mailer_is_valid_email($toClean)) {
        return ['ok' => false, 'error' => 'Invalid recipient email address.', 'transport' => $transport];
    }
    if (!mailer_is_valid_email($fromEmail)) {
        return ['ok' => false, 'error' => 'Invalid sender (From) email address in Pharmacy Settings.', 'transport' => $transport];
    }

    $mime = mailer_build_mime_message($fromEmail, $fromName, $toClean, $subject, $textBody, $htmlBody);

    try {
        if ($transport === 'smtp') {
            mailer_send_smtp($cfg, $mime, $fromEmail);
            return ['ok' => true, 'error' => '', 'transport' => 'smtp'];
        }

        $headerStr = implode("\r\n", $mime['headers']);
        $sent = @mail($mime['to'], $mime['subject'], $mime['body'], $headerStr);
        if (!$sent) {
            return [
                'ok' => false,
                'error' => 'PHP mail() returned false. Verify sendmail/SMTP is configured in php.ini or switch transport to SMTP in Pharmacy Settings.',
                'transport' => 'mail',
            ];
        }
        return ['ok' => true, 'error' => '', 'transport' => 'mail'];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage(), 'transport' => $transport];
    }
}
