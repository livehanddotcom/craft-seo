<?php

namespace livehand\seo\web\assets\findings;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;

/**
 * SEO check findings in the control panel: the list and its badges (SEO
 * field, entry sidebar, SEO issues screen), and the sidebar box's script.
 */
class FindingsAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';
        $this->depends = [CpAsset::class];
        $this->css = ['findings.css'];
        $this->js = ['findings.js'];

        parent::init();
    }
}
