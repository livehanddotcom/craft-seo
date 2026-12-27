<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use Illuminate\Http\Request;
use Inertia\Inertia;

/** The form is already on screen. Craft supplies only the requested shared props. */
final class FormPage
{
    public function __invoke(Request $request)
    {
        abort_unless($request->header('X-Inertia') === 'true'
            && $request->header('X-Inertia-Partial-Component') === 'cp/Screen'
            && $request->hasHeader('X-Inertia-Partial-Data'), 404);

        return Inertia::render('cp/Screen');
    }
}
