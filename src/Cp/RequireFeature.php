<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use Closure;
use Illuminate\Http\Request;
use LiveHand\Seo\Feature;

final class RequireFeature
{
    /** Each middleware entry requires at least one of its listed features. */
    public function handle(Request $request, Closure $next, string ...$features): mixed
    {
        foreach ($features as $feature) {
            if (Feature::from($feature)->enabled()) {
                return $next($request);
            }
        }
        abort(match (Feature::from($features[0])) {
            Feature::NewsSitemap, Feature::LlmsTxt, Feature::SetupWizard,
            Feature::MarkdownEndpoints, Feature::LlmsFullTxt, Feature::SiteFiles,
            Feature::XRobotsTagRules, Feature::CopySiteDefaults => 404,
            default => 403,
        });
    }
}
