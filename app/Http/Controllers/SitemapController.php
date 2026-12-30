<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * The public pages a search engine should index, and nothing else.
 *
 * Only the marketing pages are public in the sense that matters here: sign-in,
 * the signed-in app, the admin panel, sample creeps and the API are either
 * private or throwaway. An install with no public face has nothing to list,
 * so — like the deploy page — it does not answer at all. The flag is read per
 * request for the reason given in HomeController.
 */
class SitemapController extends Controller
{
    /**
     * The named routes listed in the sitemap.
     *
     * @var list<string>
     */
    public const array ROUTES = ['home', 'deploy'];

    public function __invoke(): Response
    {
        abort_unless(config('marketing.enabled'), 404);

        $urls = array_map(fn (string $name): string => route($name), self::ROUTES);

        return response()
            ->view('sitemap', ['urls' => $urls])
            ->header('Content-Type', 'application/xml; charset=UTF-8');
    }
}
