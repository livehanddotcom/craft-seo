<?php

// Analysis-only declarations for Feed Me's optional Craft 6 adapter API.
namespace craft\feedme\base;

abstract class Field
{
    public mixed $fieldInfo;
    public mixed $feedData;
    public mixed $feed;
    public mixed $field;
    public mixed $element;
    public ?string $fieldHandle;
}

interface FieldInterface
{
    public function getMappingTemplate(): string;
    public function parseField(): mixed;
}

namespace craft\feedme\helpers;

class DataHelper
{
    public static function fetchSimpleValue(mixed $data, mixed $info): mixed {}
}

namespace craft\feedme;

class Plugin
{
    public static function info(string $message, array $params): void {}
}

namespace craft\feedme\services;

class Fields {}

namespace yii\base;

class Event
{
    public static function on(string $class, string $event, callable $handler): void {}
}
