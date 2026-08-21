<?php
// backend/lib/datetime.php
// Conversions between the MySQL DATETIME format and the value format required
// by <input type="datetime-local">.
//
// The browser silently discards a datetime-local value it cannot parse, which
// is why the admin form used to render empty date fields and wipe the schedule
// on every save.

/**
 * MySQL DATETIME ("2026-08-19 10:00:00") -> input value ("2026-08-19T10:00").
 */
function toDatetimeLocal($value) {
    if ($value === null || $value === '' || $value === '0000-00-00 00:00:00') {
        return '';
    }

    $ts = strtotime((string)$value);
    if ($ts === false) {
        return '';
    }

    return date('Y-m-d\TH:i', $ts);
}

/**
 * Input value ("2026-08-19T10:00", with or without seconds) -> MySQL DATETIME.
 * Returns null for an empty value so the column is stored as NULL.
 */
function fromDatetimeLocal($value) {
    if ($value === null) {
        return null;
    }

    $value = trim((string)$value);
    if ($value === '') {
        return null;
    }

    $ts = strtotime(str_replace('T', ' ', $value));
    if ($ts === false) {
        return null;
    }

    return date('Y-m-d H:i:s', $ts);
}
