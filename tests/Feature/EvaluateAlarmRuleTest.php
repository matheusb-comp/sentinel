<?php

use App\Actions\Alarms\EvaluateAlarmRule;
use App\Alarms\AlarmDirection;
use App\Alarms\AlarmStatus;
use App\Models\AlarmMonitor;
use App\Models\AlarmRule;
use Carbon\CarbonImmutable;

// Prefixed because Pest loads every test file into the same process, and a
// redeclared global function is a fatal error.
function alarmRule(array $attributes = []): AlarmRule
{
    return AlarmRule::factory()->make([
        // Given, so that nothing in this file touches the database.
        'company_id' => 1,
        'direction' => AlarmDirection::High,
        'threshold' => 8.0,
        'trigger_after' => 600,
        'clear_after' => 0,
        'max_reading_age' => 3600,
        ...$attributes,
    ]);
}

function alarmMonitor(array $attributes = []): AlarmMonitor
{
    return new AlarmMonitor([
        'status' => AlarmStatus::Ok,
        'status_since' => CarbonImmutable::parse('2026-09-23T10:00:00Z'),
        ...$attributes,
    ]);
}

function evaluateReading(AlarmRule $rule, AlarmMonitor $monitor, string $time, float $value, string $now = '2026-09-23T10:00:00Z'): void
{
    app(EvaluateAlarmRule::class)->handle(
        $rule,
        $monitor,
        CarbonImmutable::parse($time),
        $value,
        CarbonImmutable::parse($now),
    );
}

it('stamps the crossing without alarming yet', function () {
    $monitor = alarmMonitor();

    evaluateReading(alarmRule(), $monitor, '2026-09-23T10:00:00Z', 9.0);

    expect($monitor->status)->toBe(AlarmStatus::Ok)
        ->and($monitor->pending_since->toIso8601String())->toBe('2026-09-23T10:00:00+00:00');
});

it('alarms when the reading clock passes the duration', function () {
    $monitor = alarmMonitor(['pending_since' => CarbonImmutable::parse('2026-09-23T10:00:00Z')]);

    evaluateReading(alarmRule(), $monitor, '2026-09-23T10:10:00Z', 9.0, '2026-09-23T10:10:00Z');

    expect($monitor->status)->toBe(AlarmStatus::Alarm)
        ->and($monitor->pending_since)->toBeNull()
        ->and($monitor->status_since->toIso8601String())->toBe('2026-09-23T10:10:00+00:00');
});

it('does not alarm one second early', function () {
    $monitor = alarmMonitor(['pending_since' => CarbonImmutable::parse('2026-09-23T10:00:00Z')]);

    evaluateReading(alarmRule(), $monitor, '2026-09-23T10:09:59Z', 9.0, '2026-09-23T10:09:59Z');

    expect($monitor->status)->toBe(AlarmStatus::Ok);
});

it('clears the stamp when the value comes back', function () {
    $monitor = alarmMonitor(['pending_since' => CarbonImmutable::parse('2026-09-23T10:00:00Z')]);

    evaluateReading(alarmRule(), $monitor, '2026-09-23T10:05:00Z', 7.0, '2026-09-23T10:05:00Z');

    expect($monitor->pending_since)->toBeNull()
        ->and($monitor->status)->toBe(AlarmStatus::Ok);
});

it('treats the threshold itself as inside a high rule', function () {
    $monitor = alarmMonitor();

    evaluateReading(alarmRule(), $monitor, '2026-09-23T10:00:00Z', 8.0);

    expect($monitor->pending_since)->toBeNull();
});

it('treats the threshold itself as inside a low rule', function () {
    $monitor = alarmMonitor();

    evaluateReading(alarmRule(['direction' => AlarmDirection::Low, 'threshold' => -20.0]), $monitor, '2026-09-23T10:00:00Z', -20.0);

    expect($monitor->pending_since)->toBeNull();
});

it('alarms on the crossing reading when the duration is zero', function () {
    $monitor = alarmMonitor();

    evaluateReading(alarmRule(['trigger_after' => 0]), $monitor, '2026-09-23T10:00:00Z', 9.0);

    expect($monitor->status)->toBe(AlarmStatus::Alarm)
        ->and($monitor->pending_since)->toBeNull();
});

it('recovers on the first reading back inside by default', function () {
    $monitor = alarmMonitor(['status' => AlarmStatus::Alarm]);

    evaluateReading(alarmRule(), $monitor, '2026-09-23T10:00:00Z', 7.0);

    expect($monitor->status)->toBe(AlarmStatus::Ok);
});

it('holds the alarm until the recovery duration passes', function () {
    $monitor = alarmMonitor(['status' => AlarmStatus::Alarm]);
    $rule = alarmRule(['clear_after' => 300]);

    evaluateReading($rule, $monitor, '2026-09-23T10:00:00Z', 7.0);

    expect($monitor->status)->toBe(AlarmStatus::Alarm)
        ->and($monitor->pending_since->toIso8601String())->toBe('2026-09-23T10:00:00+00:00');

    evaluateReading($rule, $monitor, '2026-09-23T10:05:00Z', 7.0, '2026-09-23T10:05:00Z');

    expect($monitor->status)->toBe(AlarmStatus::Ok);
});

it('starts a waiting monitor at ok, never straight at alarm', function () {
    $monitor = alarmMonitor(['status' => AlarmStatus::Waiting]);

    evaluateReading(alarmRule(), $monitor, '2026-09-23T10:00:00Z', 99.0);

    expect($monitor->status)->toBe(AlarmStatus::Ok)
        ->and($monitor->pending_since->toIso8601String())->toBe('2026-09-23T10:00:00+00:00');
});

it('ignores a reading not newer than the cursor', function () {
    $monitor = alarmMonitor(['evaluated_through' => CarbonImmutable::parse('2026-09-23T10:00:00Z')]);

    evaluateReading(alarmRule(), $monitor, '2026-09-23T10:00:00Z', 9.0);

    expect($monitor->pending_since)->toBeNull()
        ->and($monitor->evaluated_through->toIso8601String())->toBe('2026-09-23T10:00:00+00:00');
});

it('ignores a reading older than the maximum age', function () {
    $monitor = alarmMonitor();

    evaluateReading(alarmRule(['max_reading_age' => 3600]), $monitor, '2026-09-23T08:00:00Z', 9.0, '2026-09-23T10:00:00Z');

    expect($monitor->pending_since)->toBeNull()
        ->and($monitor->evaluated_through)->toBeNull();
});

it('holds the cursor at our own clock for a reading from the future', function () {
    $monitor = alarmMonitor();

    evaluateReading(alarmRule(), $monitor, '2026-09-23T10:03:00Z', 9.0, '2026-09-23T10:00:00Z');

    expect($monitor->evaluated_through->toIso8601String())->toBe('2026-09-23T10:00:00+00:00')
        ->and($monitor->pending_since->toIso8601String())->toBe('2026-09-23T10:03:00+00:00');
});

it('schedules the check for what is left of the duration', function () {
    $monitor = alarmMonitor(['pending_since' => CarbonImmutable::parse('2026-09-23T10:00:00Z')]);

    evaluateReading(alarmRule(), $monitor, '2026-09-23T10:04:00Z', 9.0, '2026-09-23T10:04:30Z');

    expect($monitor->next_check_at->toIso8601String())->toBe('2026-09-23T10:10:30+00:00');
});

it('schedules nothing while the value is on the side of the status', function () {
    $monitor = alarmMonitor(['next_check_at' => CarbonImmutable::parse('2026-09-23T10:10:00Z')]);

    evaluateReading(alarmRule(), $monitor, '2026-09-23T10:00:00Z', 7.0);

    expect($monitor->next_check_at)->toBeNull();
});

it('does not push the check past the duration when readings arrive out of order', function () {
    $monitor = alarmMonitor();

    // Stamped from the future, then a reading older than the stamp: the time
    // between the two cannot count as less than nothing.
    evaluateReading(alarmRule(), $monitor, '2026-09-23T10:03:00Z', 9.0, '2026-09-23T10:00:00Z');
    evaluateReading(alarmRule(), $monitor, '2026-09-23T10:01:00Z', 9.0, '2026-09-23T10:01:00Z');

    expect($monitor->next_check_at->toIso8601String())->toBe('2026-09-23T10:11:00+00:00');
});

it('opens the escape at the first reading back inside', function () {
    $monitor = alarmMonitor(['pending_since' => CarbonImmutable::parse('2026-09-23T10:00:00Z')]);

    evaluateReading(alarmRule(['escape_tolerance' => 30]), $monitor, '2026-09-23T10:04:00Z', 7.0, '2026-09-23T10:04:00Z');

    expect($monitor->status)->toBe(AlarmStatus::Ok)
        ->and($monitor->pending_since->toIso8601String())->toBe('2026-09-23T10:00:00+00:00')
        ->and($monitor->escaped_since->toIso8601String())->toBe('2026-09-23T10:04:00+00:00');
});

it('keeps counting through an escape that ends exactly the tolerance later', function () {
    $monitor = alarmMonitor([
        'pending_since' => CarbonImmutable::parse('2026-09-23T10:00:00Z'),
        'escaped_since' => CarbonImmutable::parse('2026-09-23T10:04:00Z'),
    ]);

    evaluateReading(alarmRule(['escape_tolerance' => 30]), $monitor, '2026-09-23T10:04:30Z', 9.0, '2026-09-23T10:04:30Z');

    expect($monitor->pending_since->toIso8601String())->toBe('2026-09-23T10:00:00+00:00')
        ->and($monitor->escaped_since)->toBeNull();
});

it('tolerates an escape of exactly the tolerance', function () {
    $monitor = alarmMonitor([
        'pending_since' => CarbonImmutable::parse('2026-09-23T10:00:00Z'),
        'escaped_since' => CarbonImmutable::parse('2026-09-23T10:04:00Z'),
    ]);

    evaluateReading(alarmRule(['escape_tolerance' => 30]), $monitor, '2026-09-23T10:04:30Z', 7.0, '2026-09-23T10:04:30Z');

    expect($monitor->pending_since->toIso8601String())->toBe('2026-09-23T10:00:00+00:00')
        ->and($monitor->escaped_since->toIso8601String())->toBe('2026-09-23T10:04:00+00:00');
});

it('restarts the count at a reading outside that ends an escape longer than the tolerance', function () {
    $monitor = alarmMonitor([
        'pending_since' => CarbonImmutable::parse('2026-09-23T10:00:00Z'),
        'escaped_since' => CarbonImmutable::parse('2026-09-23T10:04:00Z'),
    ]);

    evaluateReading(alarmRule(['escape_tolerance' => 30]), $monitor, '2026-09-23T10:04:31Z', 9.0, '2026-09-23T10:04:31Z');

    expect($monitor->status)->toBe(AlarmStatus::Ok)
        ->and($monitor->pending_since->toIso8601String())->toBe('2026-09-23T10:04:31+00:00')
        ->and($monitor->escaped_since)->toBeNull();
});

it('judges an escape in whole seconds, the precision its stamp is stored with', function () {
    $rule = alarmRule(['escape_tolerance' => 30]);

    $sameBatch = alarmMonitor(['pending_since' => CarbonImmutable::parse('2026-09-23T10:00:00Z')]);
    evaluateReading($rule, $sameBatch, '2026-09-23T10:04:00.900Z', 7.0, '2026-09-23T10:04:01Z');
    evaluateReading($rule, $sameBatch, '2026-09-23T10:04:30.500Z', 7.0, '2026-09-23T10:04:31Z');

    $stored = alarmMonitor([
        'pending_since' => CarbonImmutable::parse('2026-09-23T10:00:00Z'),
        'escaped_since' => CarbonImmutable::parse('2026-09-23T10:04:00Z'),
    ]);
    evaluateReading($rule, $stored, '2026-09-23T10:04:30.500Z', 7.0, '2026-09-23T10:04:31Z');

    expect($sameBatch->pending_since->toIso8601String())->toBe('2026-09-23T10:00:00+00:00')
        ->and($stored->pending_since->toIso8601String())->toBe('2026-09-23T10:00:00+00:00');
});

it('closes an escape as tolerated by a reading from before it began', function () {
    // A device ahead of our clock: the cursor is capped at ours, so a reading
    // older than the escape still gets through.
    $monitor = alarmMonitor([
        'pending_since' => CarbonImmutable::parse('2026-09-23T10:00:00Z'),
        'escaped_since' => CarbonImmutable::parse('2026-09-23T10:03:00Z'),
        'evaluated_through' => CarbonImmutable::parse('2026-09-23T10:00:00Z'),
    ]);

    evaluateReading(alarmRule(['escape_tolerance' => 30]), $monitor, '2026-09-23T10:01:00Z', 9.0, '2026-09-23T10:00:30Z');

    expect($monitor->pending_since->toIso8601String())->toBe('2026-09-23T10:00:00+00:00')
        ->and($monitor->escaped_since)->toBeNull();
});

it('clears both stamps when a reading inside finds the escape too long', function () {
    $monitor = alarmMonitor([
        'pending_since' => CarbonImmutable::parse('2026-09-23T10:00:00Z'),
        'escaped_since' => CarbonImmutable::parse('2026-09-23T10:04:00Z'),
    ]);

    evaluateReading(alarmRule(['escape_tolerance' => 30]), $monitor, '2026-09-23T10:04:31Z', 7.0, '2026-09-23T10:04:31Z');

    expect($monitor->pending_since)->toBeNull()
        ->and($monitor->escaped_since)->toBeNull();
});

it('alarms at the original time through a tolerated escape', function () {
    $monitor = alarmMonitor();
    $rule = alarmRule(['escape_tolerance' => 30]);

    evaluateReading($rule, $monitor, '2026-09-23T10:00:00Z', 9.0, '2026-09-23T10:00:00Z');
    evaluateReading($rule, $monitor, '2026-09-23T10:04:00Z', 7.0, '2026-09-23T10:04:00Z');
    evaluateReading($rule, $monitor, '2026-09-23T10:04:20Z', 9.0, '2026-09-23T10:04:20Z');
    evaluateReading($rule, $monitor, '2026-09-23T10:10:00Z', 9.0, '2026-09-23T10:10:00Z');

    expect($monitor->status)->toBe(AlarmStatus::Alarm)
        ->and($monitor->status_since->toIso8601String())->toBe('2026-09-23T10:10:00+00:00')
        ->and($monitor->pending_since)->toBeNull()
        ->and($monitor->escaped_since)->toBeNull();
});

it('never alarms on a reading inside the threshold', function () {
    $monitor = alarmMonitor([
        'pending_since' => CarbonImmutable::parse('2026-09-23T10:00:00Z'),
        'escaped_since' => CarbonImmutable::parse('2026-09-23T10:09:50Z'),
    ]);

    evaluateReading(alarmRule(['escape_tolerance' => 30]), $monitor, '2026-09-23T10:10:05Z', 7.0, '2026-09-23T10:10:05Z');

    expect($monitor->status)->toBe(AlarmStatus::Ok)
        ->and($monitor->pending_since->toIso8601String())->toBe('2026-09-23T10:00:00+00:00')
        ->and($monitor->escaped_since->toIso8601String())->toBe('2026-09-23T10:09:50+00:00');
});

it('times the escape from its first reading inside, not its latest', function () {
    $monitor = alarmMonitor(['pending_since' => CarbonImmutable::parse('2026-09-23T10:00:00Z')]);
    $rule = alarmRule(['escape_tolerance' => 30]);

    foreach (['10:04:00', '10:04:20', '10:04:40'] as $time) {
        evaluateReading($rule, $monitor, "2026-09-23T{$time}Z", 7.0, "2026-09-23T{$time}Z");
    }

    expect($monitor->pending_since)->toBeNull()
        ->and($monitor->escaped_since)->toBeNull();
});

it('alarms on the next reading outside once the duration passed during an escape', function () {
    $monitor = alarmMonitor([
        'pending_since' => CarbonImmutable::parse('2026-09-23T10:00:00Z'),
        'escaped_since' => CarbonImmutable::parse('2026-09-23T10:09:50Z'),
    ]);

    evaluateReading(alarmRule(['escape_tolerance' => 30]), $monitor, '2026-09-23T10:10:10Z', 9.0, '2026-09-23T10:10:10Z');

    expect($monitor->status)->toBe(AlarmStatus::Alarm)
        ->and($monitor->status_since->toIso8601String())->toBe('2026-09-23T10:10:10+00:00');
});

it('measures each escape on its own', function () {
    $monitor = alarmMonitor(['pending_since' => CarbonImmutable::parse('2026-09-23T10:00:00Z')]);
    $rule = alarmRule(['escape_tolerance' => 30]);

    foreach (['10:01', '10:02', '10:03'] as $minute) {
        evaluateReading($rule, $monitor, "2026-09-23T{$minute}:00Z", 7.0, "2026-09-23T{$minute}:00Z");
        evaluateReading($rule, $monitor, "2026-09-23T{$minute}:20Z", 9.0, "2026-09-23T{$minute}:20Z");
    }

    expect($monitor->pending_since->toIso8601String())->toBe('2026-09-23T10:00:00+00:00')
        ->and($monitor->escaped_since)->toBeNull();
});

it('keeps the recovery count through an escape back above', function () {
    $monitor = alarmMonitor([
        'status' => AlarmStatus::Alarm,
        'pending_since' => CarbonImmutable::parse('2026-09-23T10:30:00Z'),
    ]);
    $rule = alarmRule(['clear_after' => 600, 'escape_tolerance' => 30]);

    evaluateReading($rule, $monitor, '2026-09-23T10:33:00Z', 9.0, '2026-09-23T10:33:00Z');
    evaluateReading($rule, $monitor, '2026-09-23T10:33:15Z', 7.0, '2026-09-23T10:33:15Z');

    expect($monitor->status)->toBe(AlarmStatus::Alarm)
        ->and($monitor->pending_since->toIso8601String())->toBe('2026-09-23T10:30:00+00:00')
        ->and($monitor->escaped_since)->toBeNull();
});

it('stays in alarm when a reading inside ends an escape from recovery longer than the tolerance', function () {
    $monitor = alarmMonitor([
        'status' => AlarmStatus::Alarm,
        'pending_since' => CarbonImmutable::parse('2026-09-23T10:30:00Z'),
        'escaped_since' => CarbonImmutable::parse('2026-09-23T10:33:00Z'),
    ]);

    evaluateReading(alarmRule(['clear_after' => 600, 'escape_tolerance' => 30]), $monitor, '2026-09-23T13:33:00Z', 7.0, '2026-09-23T13:33:00Z');

    expect($monitor->status)->toBe(AlarmStatus::Alarm)
        ->and($monitor->pending_since->toIso8601String())->toBe('2026-09-23T13:33:00+00:00')
        ->and($monitor->escaped_since)->toBeNull();
});

it('clears both stamps when a reading above finds the escape from recovery too long', function () {
    $monitor = alarmMonitor([
        'status' => AlarmStatus::Alarm,
        'pending_since' => CarbonImmutable::parse('2026-09-23T10:30:00Z'),
        'escaped_since' => CarbonImmutable::parse('2026-09-23T10:33:00Z'),
    ]);

    evaluateReading(alarmRule(['clear_after' => 600, 'escape_tolerance' => 30]), $monitor, '2026-09-23T10:33:31Z', 9.0, '2026-09-23T10:33:31Z');

    expect($monitor->status)->toBe(AlarmStatus::Alarm)
        ->and($monitor->pending_since)->toBeNull()
        ->and($monitor->escaped_since)->toBeNull();
});

it('recovers on the first reading inside when the recovery duration is zero', function () {
    $monitor = alarmMonitor(['status' => AlarmStatus::Alarm]);

    evaluateReading(alarmRule(['clear_after' => 0, 'escape_tolerance' => 30]), $monitor, '2026-09-23T10:00:00Z', 7.0);

    expect($monitor->status)->toBe(AlarmStatus::Ok);
});

it('restarts the count at a reading outside that ends an escape on a rule without tolerance', function () {
    $monitor = alarmMonitor([
        'pending_since' => CarbonImmutable::parse('2026-09-23T10:00:00Z'),
        'escaped_since' => CarbonImmutable::parse('2026-09-23T10:04:00Z'),
    ]);

    evaluateReading(alarmRule(['escape_tolerance' => 0]), $monitor, '2026-09-23T10:04:01Z', 9.0, '2026-09-23T10:04:01Z');

    expect($monitor->pending_since->toIso8601String())->toBe('2026-09-23T10:04:01+00:00')
        ->and($monitor->escaped_since)->toBeNull();
});

it('clears the stamp on any reading inside when there is no tolerance', function () {
    $monitor = alarmMonitor(['pending_since' => CarbonImmutable::parse('2026-09-23T10:00:00Z')]);

    evaluateReading(alarmRule(['escape_tolerance' => 0]), $monitor, '2026-09-23T10:04:00Z', 7.0, '2026-09-23T10:04:00Z');

    expect($monitor->pending_since)->toBeNull()
        ->and($monitor->escaped_since)->toBeNull();
});
