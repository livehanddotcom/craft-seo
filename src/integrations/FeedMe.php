<?php

namespace livehand\seo\integrations;

use livehand\seo\integrations\feedme\SeoFieldMapping;
use yii\base\Event;

/**
 * Feed Me, when it's installed: feeds can map their columns onto each part
 * of the LiveHand SEO field (see SeoFieldMapping).
 *
 * The event is attached by class name, so nothing of Feed Me's is loaded
 * unless Feed Me itself raises it.
 */
final class FeedMe
{
    private const FIELDS_SERVICE = 'craft\feedme\services\Fields';
    private const EVENT_REGISTER_FIELDS = 'registerFeedMeFields';

    public static function registerListeners(): void
    {
        Event::on(self::FIELDS_SERVICE, self::EVENT_REGISTER_FIELDS, static function(Event $event): void {
            /** @var \craft\feedme\events\RegisterFeedMeFieldsEvent $event */
            $event->fields[] = SeoFieldMapping::class;
        });
    }
}
