<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Gives consecutive numbers to documents: prefix (it accepts {year} and {month}) plus a padded counter.
 */
class GetOdooSequence extends Model
{
    protected $table = 'get_odoo_sequences';

    protected $fillable = [
        'name',
        'prefix',
        'padding',
        'next_number',
        'resets_yearly',
        'last_year',
    ];

    protected function casts(): array
    {
        return [
            'padding' => 'integer',
            'next_number' => 'integer',
            'resets_yearly' => 'boolean',
            'last_year' => 'integer',
        ];
    }

    /**
     * Takes the next number. The row stays locked, so two documents never get the same one.
     */
    public static function take(?int $id): ?string
    {
        if ($id === null) {
            return null;
        }

        return DB::transaction(function () use ($id): ?string {
            $sequence = self::query()->whereKey($id)->lockForUpdate()->first();

            if (! $sequence instanceof self) {
                return null;
            }

            $counter = $sequence->counter();
            // A number that somebody already has is skipped, for example after the owner lowers the counter.
            while (self::isUsed($number = $sequence->format($counter))) {
                $counter++;
            }

            $sequence->update(['next_number' => $counter + 1, 'last_year' => self::today()->year]);

            return $number;
        });
    }

    public function preview(): string
    {
        return $this->format($this->counter());
    }

    /** The number that comes next, already restarted if the year changed. */
    public function counter(): int
    {
        $newYear = $this->resets_yearly && $this->last_year !== null && $this->last_year < self::today()->year;

        return $newYear ? 1 : max(1, $this->next_number);
    }

    private function format(int $counter): string
    {
        $prefix = strtr($this->prefix, ['{year}' => self::today()->format('Y'), '{month}' => self::today()->format('m')]);

        return $prefix.str_pad((string) $counter, $this->padding, '0', STR_PAD_LEFT);
    }

    private static function isUsed(string $number): bool
    {
        return GetOdooPlanOrder::query()->where('number', $number)->exists()
            || GetOdooServerOrder::query()->where('number', $number)->exists()
            || GetOdooPayment::query()->where('number', $number)->exists();
    }

    private static function today(): Carbon
    {
        return now(config('app.timezone'));
    }
}
