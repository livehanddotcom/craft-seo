<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use Closure;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\RequestGuard;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Auth;

/** Stands in for Laravel's while nobody may be logged in. What still holds on to it afterwards gets the real user again. */
final class LoggedOut extends AuthManager
{
    private bool $isOver = false;

    private function __construct(Application $app, private readonly AuthManager $auth)
    {
        parent::__construct($app);
    }

    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public static function run(Closure $work): mixed
    {
        $auth = app('auth');
        $stand = new self(app(), $auth);
        Auth::swap($stand);
        try {
            return $work();
        } finally {
            Auth::swap($auth);
            $stand->isOver = true;
        }
    }

    public function guard($name = null)
    {
        return $this->isOver ? $this->auth->guard($name)
            : new RequestGuard(fn () => $this->isOver ? $this->auth->guard($name)->user() : null, app('request'));
    }
}
