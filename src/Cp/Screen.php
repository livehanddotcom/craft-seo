<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\Support\Url;
use LiveHand\Seo\Plugin;
use function CraftCms\Cms\currentUserElement;

abstract class Screen
{
    protected function screen(string $key, string $title, ?array $siteMenu = null): CpScreenResponse
    {
        return (new ScreenResponse())->selectedSubnavItem('seo-'.$key)->title($title)
            ->crumbs($siteMenu ? [$siteMenu] : [])->addCrumb(Plugin::getInstance()->productName(), Plugin::NAV_URL);
    }

    protected function requestedSite(): ?Site
    {
        $editable = app(Sites::class)->getEditableSites();
        $handle = Input::text(request()->query('site'));
        if ($handle === '') {
            return $editable->first();
        }

        return $editable->firstWhere('handle', $handle);
    }

    /**
     * The elements of a list, of any type, in a query for each type and site instead of
     * one for each row. False for an element this person may not view, so that its title,
     * address and edit link stay out of the list. One which is gone isn't there.
     *
     * @param list<array{elementId: int, siteId: int, ...}> $rows
     * @return array<string, ElementInterface|false> By "elementId:siteId"
     */
    protected function elements(array $rows): array
    {
        $bySite = [];
        foreach ($rows as $row) {
            $bySite[$row['siteId']][] = $row['elementId'];
        }
        $user = currentUserElement();
        $found = [];
        foreach ($bySite as $siteId => $ids) {
            foreach (app(Elements::class)->getElementTypesByIds($ids) as $type) {
                // It can belong to a plugin which isn't installed any more.
                if (!is_subclass_of($type, ElementInterface::class)) {
                    continue;
                }
                foreach ($type::find()->id($ids)->siteId($siteId)->status(null)->get() as $element) {
                    $found["$element->id:$siteId"] = $user !== null && $element->canView($user) ? $element : false;
                }
            }
        }

        return $found;
    }

    protected function required(string $name): mixed
    {
        abort_unless(request()->has($name), 400);

        return request()->input($name);
    }

    protected function redirect(string $path)
    {
        return redirect(Url::cpUrl($path));
    }

    /** Shown once, on this page or the next. */
    protected function setFailFlash(string $message): void
    {
        Flash::error($message);
    }

    protected function setSuccessFlash(string $message): void
    {
        Flash::success($message);
    }

    protected function asSuccess(string $message, array $data = [])
    {
        if (request()->expectsJson()) {
            return response()->json(['success' => true, 'message' => $message] + $data);
        }

        return back()->with('success', $message);
    }

    protected function asFailure(string $message, array $data = [])
    {
        if (request()->expectsJson()) {
            return response()->json(['success' => false, 'message' => $message] + $data, 422);
        }

        return back()->with('error', $message);
    }
}
