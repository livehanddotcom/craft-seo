<?php

namespace livehand\seo\sources;

use Craft;
use craft\base\Element;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\Gql;
use Carbon\Carbon;
use craft\models\FieldLayout;
use DateTimeInterface;
use livehand\seo\engine\Schema\PageType;
use Solspace\Calendar\Calendar;
use Solspace\Calendar\Elements\Db\EventQuery;
use Solspace\Calendar\Elements\Event;
use Solspace\Calendar\Models\CalendarModel;
use Solspace\Calendar\Services\CalendarsService;
use Throwable;
use yii\base\Event as YiiEvent;

/**
 * Solspace Calendar events, by calendar. Events are described as Events
 * unless their calendar's defaults say otherwise, with the start and end
 * from Calendar: {entry.startDate} and {entry.endDate} in templates.
 *
 * Calendar keeps an event's times as wall-clock times in the site's time
 * zone. They come out with that zone's offset, or as plain dates for
 * all-day events. A repeating event's are those of the occurrence under
 * way or the next one (Google wants an upcoming date, and a series' first
 * one passes), and the page is refreshed when that occurrence ends (see
 * nextChange()); once the series is over, its last occurrence's.
 */
final class CalendarEvents extends PageSource
{
    private const PLUGIN_CLASS = 'Solspace\Calendar\Calendar';
    private const CALENDARS_SERVICE = 'Solspace\Calendar\Services\CalendarsService';

    private ?bool $active = null;

    public function handle(): string
    {
        return 'events';
    }

    public function kind(): string
    {
        return 'calendar';
    }

    public function configKey(): string
    {
        return 'calendars';
    }

    public function cpSegment(): string
    {
        return 'calendars';
    }

    public function elementType(): string
    {
        return Event::class;
    }

    public function isActive(): bool
    {
        return $this->active ??= class_exists(self::PLUGIN_CLASS)
            && Craft::$app->getPlugins()->getPlugin('calendar') !== null;
    }

    public function forget(): void
    {
        $this->active = null;
    }

    public function groupLabel(): string
    {
        return 'Calendar';
    }

    public function groupsLabel(): string
    {
        return 'Calendars';
    }

    public function screenTitle(PageGroup $group): string
    {
        return Craft::t('livehand-seo', 'SEO defaults for “{calendar}” events', ['calendar' => $group->name]);
    }

    public function entryNote(): string
    {
        return Craft::t('livehand-seo', 'Here, {entry} is the event: {start} and {end} are its start and end.', [
            'entry' => '<code>entry</code>',
            'start' => '<code>{entry.startDate}</code>',
            'end' => '<code>{entry.endDate}</code>',
        ]);
    }

    public function jsonLdNote(): string
    {
        return Craft::t('livehand-seo', 'Extra structured data for every event in this calendar.');
    }

    public function groups(): array
    {
        if (!$this->isActive()) {
            return [];
        }
        $calendars = array_values(Calendar::getInstance()->calendars->getAllCalendars());
        usort($calendars, static fn(CalendarModel $a, CalendarModel $b): int => strcasecmp((string)$a->name, (string)$b->name));

        return array_map(fn(CalendarModel $calendar): PageGroup => $this->group($calendar), $calendars);
    }

    public function groupById(int $id): ?PageGroup
    {
        return $this->isActive() ? $this->group(Calendar::getInstance()->calendars->getCalendarById($id)) : null;
    }

    public function groupByUid(string $uid): ?PageGroup
    {
        return $this->isActive() ? $this->group(Calendar::getInstance()->calendars->getCalendarByUid($uid)) : null;
    }

    public function groupByHandle(string $handle): ?PageGroup
    {
        return $this->isActive() ? $this->group(Calendar::getInstance()->calendars->getCalendarByHandle($handle)) : null;
    }

    public function groupOf(Element $element): ?PageGroup
    {
        if (!$element instanceof Event || $element->calendarId === null) {
            return null;
        }

        try {
            return $this->group($element->getCalendar());
        } catch (Throwable) {
            return null; // its calendar was deleted
        }
    }

    public function fieldLayout(PageGroup $group): ?FieldLayout
    {
        return $group->model instanceof CalendarModel ? $group->model->getFieldLayout() : null;
    }

    public function hasUrls(PageGroup $group, int $siteId): bool
    {
        $settings = $group->model instanceof CalendarModel ? $group->model->getSiteSettingsForSite($siteId) : null;

        return $settings !== null && $settings->hasUrls;
    }

    public function restrictQuery(ElementQueryInterface $query, int $groupId): void
    {
        if ($query instanceof EventQuery) {
            $query->setCalendarId($groupId);
        }
    }

    public function groupTable(): ?array
    {
        return ['{{%calendar_events}}', 'id', 'calendarId'];
    }

    /**
     * As Calendar decides: "View all calendars", narrowed to the calendars
     * the schema lists when it lists any.
     */
    public function canGqlRead(PageGroup $group): bool
    {
        if (!Gql::canSchema('Calendars.all', 'read')) {
            return false;
        }
        $uids = array_diff(Gql::extractAllowedEntitiesFromSchema('read')['Calendars'] ?? [], ['all']);

        return $uids === [] || in_array($group->uid, $uids, true);
    }

    public function gqlInterface(): ?string
    {
        return 'CalendarEventInterface';
    }

    public function defaultPageType(): ?PageType
    {
        return PageType::Event;
    }

    public function defaultPageTypeLabel(): ?string
    {
        return Craft::t('livehand-seo', 'Default (event)');
    }

    public function defaultProperties(PageType $type): array
    {
        return $type === PageType::Event ? ['startDate' => '{entry.startDate}', 'endDate' => '{entry.endDate}'] : [];
    }

    public function filledProperties(): array
    {
        return [PageType::Event->value => [
            'startDate' => Craft::t('livehand-seo', 'the event’s start in Calendar'),
            'endDate' => Craft::t('livehand-seo', 'the event’s end in Calendar'),
        ]];
    }

    public function filledNote(): ?string
    {
        return Craft::t('livehand-seo', 'The start and end come from Calendar. Fill them in here only to use something else.');
    }

    public function mappableAttributes(): array
    {
        return [
            'startDate' => [Craft::t('livehand-seo', 'Event start'), ['date']],
            'endDate' => [Craft::t('livehand-seo', 'Event end'), ['date']],
        ];
    }

    public function value(Element $element, string $path): string|int|float|bool|null
    {
        if (!$element instanceof Event || !in_array($path, ['startDate', 'endDate'], true)) {
            return null;
        }

        $event = self::occurrence($element);

        return self::date($event, $path === 'startDate' ? $event->getStartDateLocalized() : $event->getEndDateLocalized());
    }

    /** A repeating event changes when the occurrence it shows ends. */
    public function nextChange(Element $element): ?DateTimeInterface
    {
        if (!$element instanceof Event || !$this->isActive() || !$element->repeats()) {
            return null;
        }
        $end = self::occurrence($element)->getEndDate();
        if (!$end instanceof DateTimeInterface || $end < self::floatingNow()) {
            return null;
        }

        // Its wall-clock time, in the site's zone: the real moment it ends.
        return new \DateTime($end->format('Y-m-d H:i:s'), new \DateTimeZone(Craft::$app->getTimeZone()));
    }

    /**
     * The occurrence a page describes: a repeating event's occurrence under
     * way or the next one, or its last once the series is over; any other
     * event as it is.
     */
    public static function occurrence(Event $event): Event
    {
        // Asked for the start, the end, the next change and the Markdown of
        // one page: worked out once per event object.
        self::$occurrences ??= new \WeakMap();
        if (isset(self::$occurrences[$event])) {
            return self::$occurrences[$event];
        }

        return self::$occurrences[$event] = self::findOccurrence($event);
    }

    /** @var \WeakMap<Event, Event>|null */
    private static ?\WeakMap $occurrences = null;

    private static function findOccurrence(Event $event): Event
    {
        try {
            if (!$event->repeats()) {
                return $event;
            }
            $start = $event->getStartDate();
            $end = $event->getEndDate();
            $now = self::floatingNow();
            if (!$start instanceof Carbon || !$end instanceof DateTimeInterface || $end >= $now) {
                return $event; // the first hasn't ended yet
            }
            // From the start of the day an occurrence still under way began.
            $from = $now->copy()->subSeconds(max(0, $end->getTimestamp() - $start->getTimestamp()))->startOfDay();
            foreach ($event->getOccurrences(['rangeStart' => $from, 'rangeEnd' => $now->copy()->addYears(2), 'limit' => 10]) as $occurrence) {
                $occurrenceEnd = $occurrence->getEndDate();
                if ($occurrenceEnd instanceof DateTimeInterface && $occurrenceEnd >= $now) {
                    return $occurrence;
                }
            }
            // Over: its last occurrence (looking back two years at most).
            $past = $event->getOccurrences(['rangeStart' => max($start->copy(), $now->copy()->subYears(2)), 'rangeEnd' => $now]);
            $last = end($past);

            return $last instanceof Event ? $last : $event;
        } catch (Throwable $e) {
            Craft::warning("Couldn’t find the next occurrence of event {$event->id}: {$e->getMessage()}", __METHOD__);

            return $event;
        }
    }

    /** Now as Calendar stores times: the site's wall-clock time, in a UTC object. */
    private static function floatingNow(): Carbon
    {
        $local = new \DateTime('now', new \DateTimeZone(Craft::$app->getTimeZone()));

        return new Carbon($local->format('Y-m-d H:i:s'), 'UTC');
    }

    public function postDate(Element $element): ?DateTimeInterface
    {
        return $element instanceof Event && $element->postDate instanceof DateTimeInterface ? $element->postDate : null;
    }

    public function factsLabel(): ?string
    {
        return Craft::t('livehand-seo', 'Start, end and how it repeats');
    }

    public function facts(Element $element, string $language): array
    {
        if (!$element instanceof Event) {
            return [];
        }
        $facts = [];
        $occurrence = self::occurrence($element);
        $start = self::date($occurrence, $occurrence->getStartDateLocalized());
        $end = self::date($occurrence, $occurrence->getEndDateLocalized());
        if ($start !== null) {
            $facts[Craft::t('livehand-seo', 'Starts', [], $language)] = $start;
        }
        if ($end !== null && $end !== $start) {
            $facts[Craft::t('livehand-seo', 'Ends', [], $language)] = $end;
        }
        try {
            $repeats = $element->getHumanReadableRepeatsString();
        } catch (Throwable) {
            $repeats = null;
        }
        if (is_string($repeats) && $repeats !== '') {
            $facts[Craft::t('livehand-seo', 'Repeats', [], $language)] = $repeats;
        }

        return $facts;
    }

    public function registerListeners(callable $structureChanged): void
    {
        if (!class_exists(self::PLUGIN_CLASS)) {
            return;
        }
        // A calendar's handle names its sitemap file.
        YiiEvent::on(self::CALENDARS_SERVICE, CalendarsService::EVENT_AFTER_SAVE, static fn() => $structureChanged());
        YiiEvent::on(self::CALENDARS_SERVICE, CalendarsService::EVENT_AFTER_DELETE, static fn() => $structureChanged());
    }

    /**
     * An event time as structured data wants it: the wall-clock time with
     * the site's offset, or the date alone for an all-day event.
     */
    private static function date(Event $event, mixed $localized): ?string
    {
        if (!$localized instanceof DateTimeInterface) {
            return null;
        }
        if ($event->isAllDay()) {
            return $localized->format('Y-m-d');
        }
        // Calendar's localized times carry the wall-clock time; give them the
        // site's zone so the offset is right (daylight saving included).
        $zone = new \DateTimeZone(Craft::$app->getTimeZone());

        return (new \DateTimeImmutable($localized->format('Y-m-d H:i:s'), $zone))->format(DateTimeInterface::ATOM);
    }

    private function group(?CalendarModel $calendar): ?PageGroup
    {
        return $calendar !== null && $calendar->id !== null
            ? new PageGroup($this, (int)$calendar->id, (string)$calendar->uid, (string)$calendar->handle, (string)$calendar->name, $calendar)
            : null;
    }
}
