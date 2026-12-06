<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class Settings
{
    /**
     * Defaults. Tax values follow the Finance Act 2026 general slabs for individuals and are
     * editable from the Settings screen. Always confirm them with a tax adviser.
     */
    public const DEFAULTS = [
        'company_name' => 'My Company Ltd.',
        'company_address' => 'Dhaka, Bangladesh',
        'currency' => 'BDT',
        'weekend_days' => [5], // 0 = Sunday ... 5 = Friday
        'overtime_multiplier' => 2,
        'monthly_work_hours' => 208,
        'tax_free_limit' => 400000,
        'tax_free_limit_female' => 450000,
        'tax_slabs' => [[300000, 10], [400000, 15], [500000, 20], [2000000, 25], [null, 30]], // [width, rate %]
        'tax_salary_exempt_fraction' => 0.333333,
        'tax_salary_exempt_cap' => 500000,
        'minimum_tax' => 5000,
    ];

    public static function all(): array
    {
        $saved = DB::table('settings')->pluck('value', 'key')->map(fn ($v) => json_decode($v, true))->all();

        return array_merge(self::DEFAULTS, $saved);
    }

    public static function get(string $key): mixed
    {
        return self::all()[$key] ?? null;
    }

    public static function set(array $values): void
    {
        foreach (array_intersect_key($values, self::DEFAULTS) as $key => $value) {
            DB::table('settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value)]);
        }
    }
}
