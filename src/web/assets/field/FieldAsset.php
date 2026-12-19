<?php

namespace livehand\seo\web\assets\field;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;
use livehand\seo\web\assets\findings\FindingsAsset;

/**
 * Live preview, length meters and helpers for the SEO field. Plain JS and
 * CSS with no build step; nothing here loads on the front end.
 */
class FieldAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';
        $this->depends = [CpAsset::class, FindingsAsset::class];
        $this->js = ['field.js'];
        $this->css = ['field.css'];

        parent::init();
    }
}
