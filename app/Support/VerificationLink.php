<?php

namespace App\Support;

/**
 * Public verification links printed as QR codes on issued documents.
 * Tokens are random bytes stored as VARBINARY and shown as base64url: 9 bytes (12 characters) for
 * new documents, 32 bytes (43 characters) for documents issued before links were shortened.
 * 72 random bits cannot be guessed, and the verification page is rate limited.
 */
class VerificationLink
{
    public const TOKEN_BYTES = 9;

    /** Link length (characters) => token length (bytes). */
    private const LENGTHS = [12 => 9, 43 => 32];

    public static function url(string $hexToken): string
    {
        return rtrim(config('app.url'), '/').route('document.verify', ['token' => self::shortToken($hexToken)], absolute: false);
    }

    public static function shortToken(string $hexToken): string
    {
        return rtrim(strtr(base64_encode(hex2bin($hexToken)), '+/', '-_'), '=');
    }

    /** Returns the hex token for a link token or a legacy 64-character hex token, or null when malformed. */
    public static function toHex(string $token): ?string
    {
        if (strlen($token) === 64) {
            return $token;
        }
        $bytes = base64_decode(strtr($token, '-_', '+/'), true);
        if ($bytes === false || strlen($bytes) !== (self::LENGTHS[strlen($token)] ?? -1)) {
            return null;
        }
        $hex = bin2hex($bytes);

        return self::shortToken($hex) === $token ? $hex : null;
    }
}
