<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * robots.txt, served by the app rather than from public/ so the sitemap line
 * carries this install's own URL, and appears only where there is a sitemap to
 * point at (marketing mode). A self-hosted copy must not send crawlers to
 * creeper.software's sitemap.
 */
class RobotsController extends Controller
{
    public function __invoke(): Response
    {
        $lines = ['User-agent: *', 'Disallow:'];

        if (config('marketing.enabled')) {
            $lines[] = '';
            $lines[] = 'Sitemap: '.route('sitemap');
        }

        return response(implode("\n", $lines)."\n")
            ->header('Content-Type', 'text/plain; charset=UTF-8');
    }
}
