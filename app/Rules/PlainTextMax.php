<?php

namespace App\Rules;

use App\Support\RichText;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Limits the visible text of a rich-text field; the HTML markup does not count. */
class PlainTextMax implements ValidationRule
{
    public function __construct(private int $max, private bool $required = false) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }
        $text = (string) RichText::plainText(RichText::sanitize($value));
        if ($this->required && trim($text) === '') {
            $fail('هذا الحقل مطلوب.');
        } elseif (mb_strlen($text) > $this->max) {
            $fail("يجب ألا يتجاوز النص {$this->max} حرف.");
        }
    }

    /** Rules for a rich-text field: the plain-text limit plus a hard cap of 4x on the raw HTML. */
    public static function rules(int $max, bool $required = false): array
    {
        return [$required ? 'required' : 'nullable', 'string', 'max:'.($max * 4), new self($max, $required)];
    }
}
