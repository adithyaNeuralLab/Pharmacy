<?php
/**
 * Pure-PHP RFC 6238 TOTP (Time-Based One-Time Password) & Backup Codes Helper.
 * Zero external dependencies (no Composer required).
 * Uses HMAC-SHA1, 30-second time step, 6 digits, RFC 4648 Base32 secret.
 */

const TOTP_BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

/**
 * Generate a cryptographically random RFC 4648 Base32 secret (default 32 chars = 160 bits).
 */
function totp_generate_secret(int $length = 32): string
{
    $secret = '';
    $max = strlen(TOTP_BASE32_ALPHABET) - 1;
    for ($i = 0; $i < $length; $i++) {
        $secret .= TOTP_BASE32_ALPHABET[random_int(0, $max)];
    }
    return $secret;
}

/**
 * Decode an RFC 4648 Base32 string into raw binary bytes.
 */
function totp_base32_decode(string $secret): string
{
    $clean = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $secret) ?? '');
    if ($clean === '') {
        return '';
    }

    $buffer = 0;
    $bitsLeft = 0;
    $output = '';
    $len = strlen($clean);

    for ($i = 0; $i < $len; $i++) {
        $val = strpos(TOTP_BASE32_ALPHABET, $clean[$i]);
        if ($val === false) {
            continue;
        }
        $buffer = ($buffer << 5) | $val;
        $bitsLeft += 5;
        if ($bitsLeft >= 8) {
            $bitsLeft -= 8;
            $output .= chr(($buffer >> $bitsLeft) & 0xFF);
        }
    }

    return $output;
}

/**
 * Compute the 6-digit RFC 6238 TOTP code for a given Base32 secret and Unix timestamp.
 */
function totp_at(string $secret, ?int $timestamp = null, int $period = 30, int $digits = 6): string
{
    $key = totp_base32_decode($secret);
    if ($key === '') {
        return '';
    }

    $ts = $timestamp ?? time();
    $counter = (int)floor($ts / $period);
    $high = (int)floor($counter / 4294967296);
    $low = $counter & 0xFFFFFFFF;
    $binCounter = pack('NN', $high, $low);

    $hash = hash_hmac('sha1', $binCounter, $key, true);
    $offset = ord($hash[19]) & 0x0F;
    $binary = ((ord($hash[$offset]) & 0x7F) << 24)
        | ((ord($hash[$offset + 1]) & 0xFF) << 16)
        | ((ord($hash[$offset + 2]) & 0xFF) << 8)
        | (ord($hash[$offset + 3]) & 0xFF);

    $mod = 10 ** $digits;
    return str_pad((string)($binary % $mod), $digits, '0', STR_PAD_LEFT);
}

/**
 * Verify a user-supplied TOTP code allowing +/- $window time steps (default +/- 30s clock skew).
 */
function totp_verify(string $secret, string $code, int $window = 1, ?int $timestamp = null, int $period = 30, int $digits = 6): bool
{
    $normalized = preg_replace('/\s+/', '', $code) ?? '';
    if (!preg_match('/^\d{' . $digits . '}$/', $normalized)) {
        return false;
    }

    $ts = $timestamp ?? time();
    for ($i = -$window; $i <= $window; $i++) {
        $expected = totp_at($secret, $ts + ($i * $period), $period, $digits);
        if ($expected !== '' && hash_equals($expected, $normalized)) {
            return true;
        }
    }
    return false;
}

/**
 * Build standard otpauth://totp/ provisioning URI for QR-less manual or app import.
 */
function totp_provisioning_uri(string $issuer, string $account, string $secret, int $period = 30, int $digits = 6): string
{
    $cleanIssuer = trim($issuer) !== '' ? trim($issuer) : 'Pharmacia';
    $cleanAccount = trim($account) !== '' ? trim($account) : 'admin';
    $label = rawurlencode($cleanIssuer) . ':' . rawurlencode($cleanAccount);
    $query = http_build_query([
        'secret' => strtoupper(preg_replace('/[^A-Z2-7]/i', '', $secret) ?? ''),
        'issuer' => $cleanIssuer,
        'algorithm' => 'SHA1',
        'digits' => $digits,
        'period' => $period,
    ], '', '&', PHP_QUERY_RFC3986);

    return 'otpauth://totp/' . $label . '?' . $query;
}

/**
 * Generate N single-use backup codes (format XXXX-XXXX) and their bcrypt hashes.
 */
function totp_generate_backup_codes(int $count = 8): array
{
    $plain = [];
    $hashes = [];
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // Exclude ambiguous 0/O/1/I
    $max = strlen($alphabet) - 1;

    for ($i = 0; $i < $count; $i++) {
        $raw = '';
        for ($j = 0; $j < 8; $j++) {
            $raw .= $alphabet[random_int(0, $max)];
        }
        $formatted = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
        $plain[] = $formatted;
        $hashes[] = password_hash($raw, PASSWORD_DEFAULT);
    }

    return ['plain' => $plain, 'hashes' => $hashes];
}

/**
 * Verify and consume a single-use backup code against a list of bcrypt hashes.
 * Returns ['valid' => bool, 'remaining_hashes' => array].
 */
function totp_consume_backup_code(string $inputCode, array $storedHashes): array
{
    $normalized = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $inputCode) ?? '');
    if (strlen($normalized) < 6) {
        return ['valid' => false, 'remaining_hashes' => $storedHashes];
    }

    foreach ($storedHashes as $idx => $hash) {
        if (is_string($hash) && $hash !== '' && password_verify($normalized, $hash)) {
            $remaining = $storedHashes;
            array_splice($remaining, $idx, 1);
            return ['valid' => true, 'remaining_hashes' => array_values($remaining)];
        }
    }

    return ['valid' => false, 'remaining_hashes' => $storedHashes];
}
