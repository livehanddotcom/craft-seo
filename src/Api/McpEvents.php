<?php

declare(strict_types=1);

namespace LiveHand\Seo\Api;

use CraftCms\Cms\Mcp\Events\CollectingAdminInstructions;
use CraftCms\Cms\Mcp\Events\DiscoveringCapability;
use LiveHand\Seo\Feature;

final class McpEvents
{
    public function handle(CollectingAdminInstructions|DiscoveringCapability $event): void
    {
        $isEnabled = Feature::McpTools->enabled();
        if ($event instanceof CollectingAdminInstructions) {
            if ($isEnabled) {
                $event->instructions[] = SeoTools::INSTRUCTIONS;
            }
            return;
        }
        $handler = $event->reference->handler;
        // These tools are for the people who work on the site, never for the public server.
        if (is_array($handler) && $handler[0] === SeoTools::class && (!$isEnabled || !$event->user)) {
            $event->allowed = false;
        }
    }
}
