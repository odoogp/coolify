<?php

namespace App\Rules;

use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A real birth date (Y-m-d) of someone who is at least User::MINIMUM_AGE years old today.
 */
class AdultBirthDate implements ValidationRule
{
    private const OLDEST_AGE = 120;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $birthDate = self::parse($value);
        if ($birthDate === null) {
            $fail(__('Enter a valid date of birth.'));

            return;
        }

        $age = $birthDate->age;
        if ($birthDate->isFuture() || $age > self::OLDEST_AGE) {
            $fail(__('Enter a valid date of birth.'));

            return;
        }

        if ($age < User::MINIMUM_AGE) {
            $fail(__('You must be at least :age years old to use :product.', [
                'age' => User::MINIMUM_AGE,
                'product' => product_name(),
            ]));
        }
    }

    /**
     * Strict Y-m-d parse: rejects overflow such as 2000-02-31.
     */
    public static function parse(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) !== 1) {
            return null;
        }
        [$year, $month, $day] = array_map('intval', explode('-', $value));
        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return CarbonImmutable::createFromDate($year, $month, $day)->startOfDay();
    }
}
