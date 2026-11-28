<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

class ValidImageSignature implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!$value instanceof UploadedFile
            || !$value->isValid()
            || @getimagesize($value->getRealPath()) === false) {
            $fail('The :attribute must contain a valid image.');
        }
    }
}
