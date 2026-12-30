<?php

// Analysis-only declarations for CKEditor's field, which a site may not have.
namespace CraftCms\HtmlField;

abstract class HtmlField extends \CraftCms\Cms\Field\Field {}

class HtmlFieldData extends \Twig\Markup
{
    public function getRawContent(): string {}
}
