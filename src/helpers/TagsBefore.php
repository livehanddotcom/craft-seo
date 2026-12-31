<?php

namespace livehand\seo\helpers;

use Craft;
use yii\caching\TagDependency;

/**
 * Cache tags as they were before what's cached was read. Yii looks at tags
 * when it stores a value: if one was dropped while that value was made, the
 * old value would count as a new one until it expires.
 */
final class TagsBefore extends TagDependency
{
    /** @param list<string> $tags */
    public static function of(array $tags): self
    {
        $dependency = new self(['tags' => $tags]);
        $dependency->evaluateDependency(Craft::$app->getCache());

        return $dependency;
    }

    public function evaluateDependency($cache): void
    {
        if ($this->data === null) {
            parent::evaluateDependency($cache);
        }
    }
}
