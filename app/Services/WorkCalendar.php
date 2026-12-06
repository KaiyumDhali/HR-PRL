<?php

namespace App\Services;

use App\Models\Holiday;
use App\Support\Settings;
use Carbon\CarbonPeriod;

class WorkCalendar
{
    /** @return string[] working dates (Y-m-d) between two dates, excluding weekends and holidays. */
    public static function workingDates(string $from, string $to): array
    {
        if ($from > $to) {
            return [];
        }
        $weekend = Settings::get('weekend_days');
        $holidays = Holiday::whereBetween('date', [$from, $to])->pluck('date')->flip();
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
