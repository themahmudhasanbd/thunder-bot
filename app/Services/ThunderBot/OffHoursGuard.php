<?php

namespace App\Services\ThunderBot;

use App\Models\Workspace;

/**
 * Off-hours / holiday gate for the conversational brain.
 *
 * Workspace settings involved:
 *   holiday_mode     bool — when on, the bot sends holiday_message and skips AI.
 *   holiday_message  nullable string (500)
 *   off_hours_mode   disabled|pause|away_message
 *   away_message     nullable string (500)
 *   business_hours   nullable string — when it parses as a weekly schedule
 *                    JSON object it drives the off-hours check; any other
 *                    value (free text like "9am-6pm") is ignored for
 *                    scheduling (treated as always open — fail open).
 *   timezone         IANA name, default Asia/Dhaka.
 *
 * Schedule JSON shape:
 *   {"mon":[["09:00","18:00"]],"tue":[["09:00","18:00"]],...,"sun":[]}
 * A day with no entry (or an empty list) means closed that day.
 *
 * Fail-open by design: any unparsable value, unknown timezone, or missing
 * schedule means "open" — when in doubt the bot replies normally.
 */
class OffHoursGuard
{
    public const MODE_DISABLED = 'disabled';
    public const MODE_PAUSE = 'pause';
    public const MODE_AWAY = 'away_message';

    public const DEFAULT_HOLIDAY_MESSAGE = "We're currently on holiday and will reply as soon as we're back. Thank you for your patience! 🙏";
    public const DEFAULT_AWAY_MESSAGE = "Thanks for messaging! We're currently away — we'll get back to you shortly. 🙏";

    /**
     * Decide what the brain should do for this workspace right now.
     * Returns 'holiday' | 'away' | 'pause' | null (null = business as usual).
     */
    public static function state(Workspace $workspace): ?string
    {
        if ((bool) $workspace->setting('holiday_mode', false)) {
            return 'holiday';
        }

        $mode = (string) $workspace->setting('off_hours_mode', self::MODE_DISABLED);
        if (!in_array($mode, [self::MODE_PAUSE, self::MODE_AWAY], true)) {
            return null;
        }

        return self::isOffHours($workspace) ? $mode : null;
    }

    /** True when the workspace is currently outside its scheduled hours. */
    public static function isOffHours(Workspace $workspace): bool
    {
        $schedule = self::parseSchedule((string) ($workspace->setting('business_hours') ?? ''));
        if ($schedule === null) {
            return false;
        }

        try {
            $tz = (string) ($workspace->setting('timezone', 'Asia/Dhaka') ?: 'Asia/Dhaka');
            $now = now($tz);
        } catch (\Throwable) {
            return false;
        }

        $day = strtolower($now->format('D')); // mon..sun
        $intervals = $schedule[$day] ?? [];
        if (!is_array($intervals) || $intervals === []) {
            return true; // closed this day
        }

        $t = $now->format('H:i');
        foreach ($intervals as $interval) {
            if (!is_array($interval) || count($interval) < 2) {
                continue;
            }
            [$open, $close] = $interval;
            if (!is_string($open) || !is_string($close)) {
                continue;
            }
            if ($t >= $open && $t < $close) {
                return false;
            }
        }

        return true;
    }

    /**
     * Parse the business_hours schedule JSON. Returns null when the value
     * is not a schedule (free text, empty, invalid JSON) — callers treat
     * null as "always open".
     */
    public static function parseSchedule(string $raw): ?array
    {
        $raw = trim($raw);
        if ($raw === '' || !str_starts_with($raw, '{')) {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }

        $days = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
        $out = [];
        $anyDay = false;
        foreach ($days as $day) {
            if (!array_key_exists($day, $decoded)) {
                continue;
            }
            $anyDay = true;
            $out[$day] = is_array($decoded[$day]) ? array_values($decoded[$day]) : [];
        }

        return $anyDay ? $out : null;
    }

    public static function holidayMessage(Workspace $workspace): string
    {
        $custom = trim((string) ($workspace->setting('holiday_message') ?? ''));

        return $custom !== '' ? $custom : self::DEFAULT_HOLIDAY_MESSAGE;
    }

    public static function awayMessage(Workspace $workspace): string
    {
        $custom = trim((string) ($workspace->setting('away_message') ?? ''));

        return $custom !== '' ? $custom : self::DEFAULT_AWAY_MESSAGE;
    }
}
