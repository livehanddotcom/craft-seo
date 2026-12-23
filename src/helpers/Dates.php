<?php

namespace livehand\seo\helpers;

use Craft;
use craft\helpers\DateTimeHelper;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/** Dates ready to show in the control panel, or to publish. */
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

    /**
     * A date to publish, in the site's time zone. Craft gives the dates of
     * elements the time zone of whoever loads them (newer versions let people
     * choose one for the control panel), and a queue job can run there.
     *
     * @return ($date is null ? null : DateTimeImmutable)
     */
    public static function system(?DateTimeInterface $date): ?DateTimeImmutable
    {
        return $date !== null ? DateTimeImmutable::createFromInterface($date)->setTimezone(new DateTimeZone(Visitor::systemTimeZone())) : null;
    }
}
