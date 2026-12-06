<?php

namespace App\Services;

use App\Models\Holiday;
use App\Support\Settings;
use Carbon\CarbonPeriod;

class WorkCalendar
{
    /** @return array<string,true> every date covered by a holiday (ranges allowed) between two dates. */
    public static function holidayDates(string $from, string $to): array
    {
        $out = [];
        $rows = Holiday::where('date', '<=', $to)->whereRaw('COALESCE(end_date, date) >= ?', [$from])->get();
        foreach ($rows as $h) {
            $start = max($h->date, $from);
            $end = min($h->end_date ?: $h->date, $to);
            foreach (CarbonPeriod::create($start, $end) as $day) {
                $out[$day->toDateString()] = true;
            }
        }

        return $out;
    }

    public static function isWeekend(string $date, ?array $weekend = null): bool
    {
        return in_array(\Carbon\Carbon::parse($date)->dayOfWeek, $weekend ?? Settings::get('weekend_days'));
    }

    /** @return string[] working dates (Y-m-d) between two dates, excluding weekends and holidays. */
    public static function workingDates(string $from, string $to): array
    {
        if ($from > $to) {
            return [];
        }
        $weekend = Settings::get('weekend_days');
        $holidays = self::holidayDates($from, $to);
        $days = [];
        foreach (CarbonPeriod::create($from, $to) as $day) {
            $date = $day->toDateString();
            if (! in_array($day->dayOfWeek, $weekend) && ! isset($holidays[$date])) {
                $days[] = $date;
            }
        }

        return $days;
    }
}
