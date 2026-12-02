<?php

namespace App\Actions\Alarms;

use App\Alarms\AlarmStatus;
use App\Models\AlarmMonitor;
use App\Models\AlarmRule;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Moves a monitor with one reading of the sensor it watches.
 *
 * Pure: it reads no clock and touches no database. `$now` is the instant the
 * caller is evaluating at, and the monitor is left changed in memory for the
 * caller to save. Whether the status moved is `isDirty('status')` on it.
 *
 * Entering and leaving alarm are the same operation. A value on the side
 * opposite the status stamps `pending_since`, and the duration of that side —
 * `trigger_after` leaving `ok`, `clear_after` leaving `alarm` — decides when the
 * status flips. A value back on the side of the status clears the stamp, so any
 * single reading resets the count — unless the rule tolerates escapes.
 *
 * With an `escape_tolerance` above zero, a value back on the side of the status
 * opens an escape at `escaped_since` and the count goes on. Each reading stands
 * until the next, so an escape lasts until the next reading on the side being
 * entered. An escape longer than the tolerance resets the count, whichever
 * reading finds it; if that reading is on the side being entered, a new count
 * starts from it. A tolerance shorter than the sensor's reading interval
 * tolerates nothing.
 *
 * The duration is measured between readings, on the device's own clock, so a
 * batch that arrives late is still judged by how long the equipment was out of
 * range. `next_check_at` is anchored on ours instead, which is why a device
 * whose clock is offset cannot move the schedule with it.
 *
 * Stamps are stored in whole seconds, so durations and escapes are judged to
 * the second.
 *
 * Readings are judged in the order they arrive. One older than a stamp, which a
 * device ahead of our clock can deliver, counts as no time against it.
 */
class EvaluateAlarmRule
{
    public function handle(
        AlarmRule $rule,
        AlarmMonitor $monitor,
        CarbonImmutable $time,
        float $value,
        CarbonImmutable $now,
    ): void {
        if ($monitor->evaluated_through !== null && ! $time->greaterThan($monitor->evaluated_through)) {
            return;
        }

        if ($time->lessThan($now->subSeconds($rule->maxReadingAge()))) {
            return;
        }

        if ($monitor->status === AlarmStatus::Waiting) {
            $monitor->status = AlarmStatus::Ok;
            $monitor->status_since = $time;
        }

        $breaching = $rule->direction->breaches($value, $rule->threshold);

        if ($monitor->status === AlarmStatus::Ok ? $breaching : ! $breaching) {
            if ($monitor->escaped_since !== null && $this->outlasted($monitor->escaped_since, $time, $rule->escape_tolerance)) {
                $monitor->pending_since = null;
            }

            $monitor->escaped_since = null;
            $monitor->pending_since ??= $time;

            $duration = $monitor->status === AlarmStatus::Ok ? $rule->trigger_after : $rule->clear_after;

            // A reading older than the stamp has spent no time on that side:
            // the stamp came from a reading further ahead of it.
            $elapsed = max(0, (int) $monitor->pending_since->diffInSeconds($time));

            if ($elapsed >= $duration) {
                $monitor->status = $monitor->status === AlarmStatus::Ok ? AlarmStatus::Alarm : AlarmStatus::Ok;
                $monitor->status_since = $time;
                $monitor->pending_since = null;
            } else {
                $monitor->next_check_at = $now->addSeconds($duration - $elapsed);
            }
        } elseif ($monitor->pending_since !== null) {
            if ($rule->escape_tolerance === 0 || ($monitor->escaped_since !== null && $this->outlasted($monitor->escaped_since, $time, $rule->escape_tolerance))) {
                $monitor->pending_since = null;
                $monitor->escaped_since = null;
            } else {
                $monitor->escaped_since ??= $time;
            }
        }

        if ($monitor->pending_since === null) {
            $monitor->next_check_at = null;
        }

        $monitor->evaluated_through = $time->lessThan($now) ? $time : $now;
    }

    /** Whether the escape lasted longer than the tolerance, in whole seconds. */
    private function outlasted(CarbonInterface $escapedSince, CarbonImmutable $time, int $tolerance): bool
    {
        return $time->getTimestamp() - $escapedSince->getTimestamp() > $tolerance;
    }
}
