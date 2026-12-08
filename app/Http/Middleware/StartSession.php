<?php

namespace App\Http\Middleware;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\Middleware\StartSession as BaseStartSession;
use Illuminate\Session\SessionManager;

/**
 * The web group's session middleware, except that a GET of a profile picture is never recorded
 * as the session's "previous URL" (7.1, NFR-6; task 10a).
 *
 * The navigation shows the signed-in user's picture with <img src="profile-pictures/{user}">. That
 * request is a GET in the web group, so the framework's StartSession stores the picture URL as
 * `_previous.url` after every page load. A form that fails validation, and that the browser sent
 * without a Referer header, is redirected to url()->previous(): the picture, not the form with
 * its errors. Pictures are not pages, so they never become the previous URL; every other request
 * is handled exactly as the framework does.
 *
 * Swapped into the web group in bootstrap/app.php. The middleware priority list still names the
 * framework class; SortedMiddleware::middlewareNames() also matches parent classes, so this class
 * keeps the framework's place: after the cookie middleware, before ShareErrorsFromSession, auth,
 * throttle and the bindings.
 */
class StartSession extends BaseStartSession
{
    /** Routes that answer with a file rather than a page, so never a place to go "back" to. */
    public const NOT_A_PAGE = ['profile-pictures.show'];

    /**
     * SessionServiceProvider binds only the framework class, with a cache factory resolver for
     * session blocking (Route::block()). The container builds this subclass itself and cannot
     * supply a callable, so the same resolver is created here.
     */
    public function __construct(SessionManager $manager, Container $container)
    {
        parent::__construct($manager, static fn (): CacheFactory => $container->make(CacheFactory::class));
    }

    /**
     * Store the current URL as the previous URL, unless the route is not a page.
     *
     * @param  Session  $session
     * @return void
     */
    protected function storeCurrentUrl(Request $request, $session)
    {
        $route = $request->route();

        if ($route instanceof Route && in_array($route->getName(), self::NOT_A_PAGE, true)) {
            return;
        }

        parent::storeCurrentUrl($request, $session);
    }
}
