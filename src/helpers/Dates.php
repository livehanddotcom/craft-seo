<?php

namespace livehand\seo\helpers;

use Craft;
use craft\helpers\DateTimeHelper;
use DateTime;
use DateTimeInterface;
use DateTimeZone;

/** Dates ready to show in the control panel. */
final class Dates
{
    /**
     * A stored date (UTC, as the database keeps it, or ATOM) or a date object,
     * in the site's time zone. Craft's `timestamp` filter compares calendar
     * days in the zone the date is in, so a UTC date from last night could
     * read as a time today. Its formatter also only takes a DateTime, not a
     * DateTimeImmutable.
     */
    public static function local(mixed $value): ?DateTime
    {
        if ($value instanceof DateTimeInterface) {
            return DateTime::createFromInterface($value)->setTimezone(new DateTimeZone(Craft::$app->getTimeZone()));
        }

        return is_string($value) && $value !== '' ? (DateTimeHelper::toDateTime($value) ?: null) : null;
    }
}
