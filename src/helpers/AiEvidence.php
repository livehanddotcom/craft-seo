<?php

namespace livehand\seo\helpers;

use Craft;

/**
 * How well each AI feature is backed by what AI companies and search
 * engines have said or what's been measured, shown as a badge on its
 * screen. The one place these labels live: when the evidence changes, a
 * feature moves between levels here (or is removed from the plugin).
 *
 * Documented: the companies say they use it. Emerging: some tools use it,
 * the big AI products haven't said so. Experimental: proposed, little or no
 * sign it's used yet; cheap to offer, kept while that may change.
 */
final class AiEvidence
{
    public const DOCUMENTED = 'documented';
    public const EMERGING = 'emerging';
    public const EXPERIMENTAL = 'experimental';

    /** When the levels below were last checked against published sources. */
    public const REVIEWED = '2026-12-23';

    /**
     * The feature's level, its label and a one-line reason; null for a
     * feature without one.
     *
     * @return array{level: string, label: string, reason: string, reviewed: string}|null
     */
    public static function of(string $feature): ?array
    {
        $levels = self::levels();
        if (!isset($levels[$feature])) {
            return null;
        }
        [$level, $reason] = $levels[$feature];

        return ['level' => $level, 'label' => self::label($level), 'reason' => $reason, 'reviewed' => self::REVIEWED];
    }

    /** @return array<string, array{level: string, label: string, reason: string, reviewed: string}> */
    public static function all(): array
    {
        $all = [];
        foreach (array_keys(self::levels()) as $feature) {
            $all[$feature] = self::of($feature);
        }

        return array_filter($all);
    }

    public static function label(string $level): string
    {
        return match ($level) {
            self::DOCUMENTED => Craft::t('livehand-seo', 'Documented'),
            self::EMERGING => Craft::t('livehand-seo', 'Emerging'),
            default => Craft::t('livehand-seo', 'Experimental'),
        };
    }

    /** @return array<string, array{0: string, 1: string}> */
    private static function levels(): array
    {
        return [
            'crawlerRules' => [self::DOCUMENTED, Craft::t('livehand-seo', 'AI companies publish their crawlers’ names and say they follow robots.txt.')],
            'trainingLine' => [self::DOCUMENTED, Craft::t('livehand-seo', 'Anthropic follows the shared line against AI training. Microsoft starts on 1 February 2027, and Google and OpenAI have said they will follow it too.')],
            'verifiedCrawlers' => [self::DOCUMENTED, Craft::t('livehand-seo', 'Google, Bing and Apple document checking their crawlers by reverse DNS.')],
            'markdown' => [self::EMERGING, Craft::t('livehand-seo', 'Some AI coding agents ask for Markdown versions of pages; AI search and assistants haven’t said they use them.')],
            'llmsTxt' => [self::EXPERIMENTAL, Craft::t('livehand-seo', 'A proposed standard. No major AI product has said it reads llms.txt, and most sites see few or no requests for it.')],
            'contentSignal' => [self::EXPERIMENTAL, Craft::t('livehand-seo', 'A proposed robots.txt line. Following it is voluntary, and no major AI company has said it does.')],
        ];
    }
}
