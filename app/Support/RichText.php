<?php

namespace App\Support;

use HTMLPurifier;
use HTMLPurifier_Config;
use Illuminate\Support\Facades\File;

/**
 * Rich text from the editor (HTML) next to legacy plain text.
 * A value is HTML when it starts with a block tag, the same test the interface uses;
 * anything else is plain text and is stored unchanged (the interface prints it as text).
 */
class RichText
{
    /** Letters, record bodies. */
    public const DOCUMENT = 'document';

    /** Notes and replies. */
    public const SHORT = 'short';

    private const ALLOWED = [
        self::DOCUMENT => 'p[style|dir],br,strong,b,em,i,u,s,h2[style|dir],h3[style|dir],ul[dir],ol[dir],li[dir],blockquote[dir],a[href],hr,'
            .'table[dir],thead,tbody,tr[dir],th[colspan|rowspan|dir],td[colspan|rowspan|dir]',
        self::SHORT => 'p[dir],br,strong,em,u,ul,ol,li,a[href]',
    ];

    private const BLOCKS = 'p|h[1-6]|ul|ol|li|blockquote|table|thead|tbody|tr|hr|div|br';

    /** @var array<string, HTMLPurifier> */
    private static array $purifiers = [];

    public static function isHtml(?string $value): bool
    {
        return $value !== null && preg_match('/^\s*<(p|h2|h3|ul|ol|blockquote|table|hr)\b/i', $value) === 1;
    }

    /** Sanitized HTML, or the plain text unchanged. */
    public static function sanitize(?string $value, string $profile = self::DOCUMENT): ?string
    {
        if ($value === null || ! self::isHtml($value)) {
            return $value;
        }
        $clean = self::purifier($profile)->purify($value);

        // Every link opens in a new tab without access to the opener.
        return preg_replace_callback('/<a\b([^>]*)>/i', function ($match) {
            $attributes = preg_replace('/\s(?:rel|target)="[^"]*"/i', '', $match[1]);

            return '<a'.$attributes.' rel="noopener noreferrer" target="_blank">';
        }, $clean);
    }

    /** Sanitizes $data['body'] when present and adds the searchable plain-text copy body_text. */
    public static function withBodyText(array $data): array
    {
        if (array_key_exists('body', $data)) {
            $data['body'] = self::sanitize($data['body']);
            $data['body_text'] = self::plainText($data['body']);
        }

        return $data;
    }

    /** The text of a value: block tags become new lines, other tags are dropped, entities decoded. */
    public static function plainText(?string $value): ?string
    {
        if ($value === null || ! self::isHtml($value)) {
            return $value;
        }
        $text = preg_replace('#<(?:/(?:'.self::BLOCKS.')|(?:br|hr)\b[^>]*)>#i', "\n", $value);
        $text = preg_replace('#</t[hd]>#i', "\t", $text);
        $text = str_replace("\u{00A0}", ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = preg_replace("/[ \t]*\n[ \t]*/u", "\n", $text);

        return trim(preg_replace("/\n{3,}/", "\n\n", $text));
    }

    private static function purifier(string $profile): HTMLPurifier
    {
        if (isset(self::$purifiers[$profile])) {
            return self::$purifiers[$profile];
        }
        $cache = storage_path('framework/cache/htmlpurifier');
        File::ensureDirectoryExists($cache);

        $config = HTMLPurifier_Config::createDefault();
        $config->set('Cache.SerializerPath', $cache);
        $config->set('HTML.DefinitionID', 'archive-'.$profile);
        $config->set('HTML.DefinitionRev', 4);
        $config->set('Core.Encoding', 'UTF-8');
        $config->set('HTML.Doctype', 'HTML 4.01 Transitional');
        $config->set('HTML.Allowed', self::ALLOWED[$profile]);
        $config->set('CSS.AllowedProperties', ['text-align' => true]);
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true]);
        $config->set('AutoFormat.RemoveEmpty', false);

        return self::$purifiers[$profile] = new HTMLPurifier($config);
    }
}
