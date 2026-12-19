<?php

namespace livehand\seo\gql;

use craft\gql\GqlEntityRegistry;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use livehand\seo\engine\Document\SeoDocument;
use livehand\seo\engine\Document\Verification;
use livehand\seo\engine\Render\HtmlHeadRenderer;
use livehand\seo\Plugin;

/**
 * The GraphQL types for a page's SEO tags. Fields read the engine's
 * document objects (SeoDocument, OpenGraph, …) directly.
 */
final class Types
{
    public const DOCUMENT = 'LiveHandSeo';

    public static function document(): ObjectType
    {
        return GqlEntityRegistry::getOrCreate(self::DOCUMENT, static fn(): ObjectType => new ObjectType([
            'name' => self::DOCUMENT,
            'description' => 'A page’s SEO tags: what LiveHand SEO outputs in its `<head>`, as typed fields and as HTML.',
            'fields' => static fn(): array => [
                'title' => [
                    'type' => Type::string(),
                    'description' => 'The page title (`<title>`).',
                ],
                'description' => [
                    'type' => Type::string(),
                    'description' => 'The meta description.',
                ],
                'canonical' => [
                    'type' => Type::string(),
                    'description' => 'The canonical URL.',
                ],
                'robots' => [
                    'type' => Type::string(),
                    'description' => 'The robots meta tag’s content, e.g. `noindex, follow`; null when the page has no robots tag (it may be indexed and followed).',
                    'resolve' => static fn(SeoDocument $document): ?string => $document->robots->isDefault() ? null : $document->robots->toString(),
                ],
                'noindex' => [
                    'type' => Type::nonNull(Type::boolean()),
                    'description' => 'Whether search engines are asked not to index the page.',
                    'resolve' => static fn(SeoDocument $document): bool => !$document->robots->index,
                ],
                'nofollow' => [
                    'type' => Type::nonNull(Type::boolean()),
                    'description' => 'Whether search engines are asked not to follow the page’s links.',
                    'resolve' => static fn(SeoDocument $document): bool => !$document->robots->follow,
                ],
                'alternates' => [
                    'type' => Type::nonNull(Type::listOf(Type::nonNull(self::alternate()))),
                    'description' => 'The page in other languages (hreflang links), x-default included.',
                ],
                'openGraph' => [
                    'type' => self::openGraph(),
                    'description' => 'Open Graph tags (Facebook, LinkedIn and most link previews).',
                ],
                'twitterCard' => [
                    'type' => self::twitterCard(),
                    'description' => 'X (Twitter) card tags.',
                ],
                'jsonLd' => [
                    'type' => Json::getType(),
                    'description' => 'The structured data: one JSON-LD object with `@context` and `@graph`, as the page outputs it. Null when there is none.',
                    'resolve' => static fn(SeoDocument $document): ?array => $document->jsonLd !== [] ? HtmlHeadRenderer::jsonLdGraph($document->jsonLd) : null,
                ],
                'verification' => [
                    'type' => Type::nonNull(Type::listOf(Type::nonNull(self::verification()))),
                    'description' => 'Site verification codes (Google, Bing, Pinterest, Facebook, Yandex), each a `<meta>` tag: on the site’s home page only, an empty list elsewhere.',
                    'resolve' => static fn(SeoDocument $document): array => self::verificationTags($document),
                ],
                'headHtml' => [
                    'type' => Type::nonNull(Type::string()),
                    'description' => 'All of the tags as HTML, for the page’s `<head>`.',
                    'resolve' => static fn(SeoDocument $document): string => Plugin::getInstance()->getDocuments()->getRenderer()->render($document),
                ],
            ],
        ]));
    }

    /**
     * The document's verification meta tags, by service.
     *
     * @return list<array{service: string, name: string, code: string}>
     */
    private static function verificationTags(SeoDocument $document): array
    {
        $services = array_flip(Verification::SERVICES);
        $tags = [];
        foreach ($document->extraTags as $tag) {
            $name = $tag->attributes['name'] ?? null;
            $code = $tag->attributes['content'] ?? null;
            if ($tag->element === 'meta' && is_string($name) && isset($services[$name]) && is_string($code)) {
                $tags[] = ['service' => $services[$name], 'name' => $name, 'code' => $code];
            }
        }

        return $tags;
    }

    private static function verification(): ObjectType
    {
        return GqlEntityRegistry::getOrCreate(self::DOCUMENT . 'Verification', static fn(): ObjectType => new ObjectType([
            'name' => self::DOCUMENT . 'Verification',
            'description' => 'A site verification code, output as `<meta name="{name}" content="{code}">`.',
            'fields' => static fn(): array => [
                'service' => ['type' => Type::nonNull(Type::string()), 'description' => 'Who it’s for: `google`, `bing`, `pinterest`, `facebook` or `yandex`.'],
                'name' => ['type' => Type::nonNull(Type::string()), 'description' => 'The meta tag’s name, e.g. `google-site-verification`.'],
                'code' => ['type' => Type::nonNull(Type::string()), 'description' => 'The code: the meta tag’s content.'],
            ],
        ]));
    }

    /** A redirect's answer for an address: where it leads and how. */
    public static function redirect(): ObjectType
    {
        return GqlEntityRegistry::getOrCreate(self::DOCUMENT . 'Redirect', static fn(): ObjectType => new ObjectType([
            'name' => self::DOCUMENT . 'Redirect',
            'description' => 'What a LiveHand SEO redirect answers at an address.',
            'fields' => static fn(): array => [
                'statusCode' => ['type' => Type::nonNull(Type::int()), 'description' => 'The HTTP status to answer with: 301, 302, 307, 308, or 410 for a removed page.'],
                'destination' => ['type' => Type::string(), 'description' => 'The absolute URL to send the visitor to, with the address’s query string; null for 410.'],
                'gone' => ['type' => Type::nonNull(Type::boolean()), 'description' => 'Whether the page was removed (410): answer “Gone”, not a redirect.'],
            ],
        ]));
    }

    private static function alternate(): ObjectType
    {
        return GqlEntityRegistry::getOrCreate(self::DOCUMENT . 'Alternate', static fn(): ObjectType => new ObjectType([
            'name' => self::DOCUMENT . 'Alternate',
            'description' => 'A version of the page in another language.',
            'fields' => static fn(): array => [
                'hreflang' => ['type' => Type::nonNull(Type::string()), 'description' => 'Its language, e.g. `de-CH`, or `x-default`.'],
                'url' => ['type' => Type::nonNull(Type::string()), 'description' => 'Its URL.'],
            ],
        ]));
    }

    private static function openGraph(): ObjectType
    {
        return GqlEntityRegistry::getOrCreate(self::DOCUMENT . 'OpenGraph', static fn(): ObjectType => new ObjectType([
            'name' => self::DOCUMENT . 'OpenGraph',
            'description' => 'Open Graph tags.',
            'fields' => static fn(): array => [
                'type' => ['type' => Type::nonNull(Type::string()), 'description' => '`og:type`, e.g. `website` or `article`.'],
                'title' => ['type' => Type::string(), 'description' => '`og:title`.'],
                'description' => ['type' => Type::string(), 'description' => '`og:description`.'],
                'url' => ['type' => Type::string(), 'description' => '`og:url`.'],
                'siteName' => ['type' => Type::string(), 'description' => '`og:site_name`.'],
                'locale' => ['type' => Type::string(), 'description' => '`og:locale`, e.g. `en_US`.'],
                'localeAlternates' => ['type' => Type::nonNull(Type::listOf(Type::nonNull(Type::string()))), 'description' => '`og:locale:alternate`: the locales of the page’s other languages.'],
                'image' => ['type' => self::image(), 'description' => '`og:image`, with its size and alt text.'],
            ],
        ]));
    }

    private static function twitterCard(): ObjectType
    {
        return GqlEntityRegistry::getOrCreate(self::DOCUMENT . 'TwitterCard', static fn(): ObjectType => new ObjectType([
            'name' => self::DOCUMENT . 'TwitterCard',
            'description' => 'X (Twitter) card tags.',
            'fields' => static fn(): array => [
                'card' => ['type' => Type::nonNull(Type::string()), 'description' => '`twitter:card`, e.g. `summary_large_image`.'],
                'title' => ['type' => Type::string(), 'description' => '`twitter:title`.'],
                'description' => ['type' => Type::string(), 'description' => '`twitter:description`.'],
                'image' => ['type' => self::image(), 'description' => '`twitter:image`, with its alt text.'],
                'site' => ['type' => Type::string(), 'description' => '`twitter:site`: the site’s account.'],
                'creator' => ['type' => Type::string(), 'description' => '`twitter:creator`: the author’s account.'],
            ],
        ]));
    }

    private static function image(): ObjectType
    {
        return GqlEntityRegistry::getOrCreate(self::DOCUMENT . 'Image', static fn(): ObjectType => new ObjectType([
            'name' => self::DOCUMENT . 'Image',
            'description' => 'An image for link previews.',
            'fields' => static fn(): array => [
                'url' => ['type' => Type::nonNull(Type::string()), 'description' => 'Its absolute URL.'],
                'width' => ['type' => Type::int(), 'description' => 'Its width in pixels, when known.'],
                'height' => ['type' => Type::int(), 'description' => 'Its height in pixels, when known.'],
                'alt' => ['type' => Type::string(), 'description' => 'Its alt text.'],
                'mimeType' => ['type' => Type::string(), 'description' => 'Its MIME type, e.g. `image/jpeg`.'],
            ],
        ]));
    }
}
