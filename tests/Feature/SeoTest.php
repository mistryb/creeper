<?php

use App\Models\User;

it('lists only the public marketing pages in the sitemap', function () {
    config(['marketing.enabled' => true]);

    $response = $this->get('/sitemap.xml')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/xml; charset=UTF-8');

    $sitemap = simplexml_load_string($response->getContent());
    $urls = [];
    foreach ($sitemap->url as $url) {
        $urls[] = (string) $url->loc;
    }

    expect($urls)->toBe([route('home'), route('deploy')]);

    foreach (['login', 'dashboard', 'admin', 'sample-creeps', 'api', 'settings'] as $private) {
        expect($response->getContent())->not->toContain('/'.$private);
    }
});

it('has no sitemap when marketing mode is off', function () {
    $this->get('/sitemap.xml')->assertNotFound();
});

it('points crawlers at the sitemap in marketing mode', function () {
    config(['marketing.enabled' => true]);
    url()->forceRootUrl('https://creeper.software');
    url()->forceScheme('https');

    $this->get('/robots.txt')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
        ->assertSee('Sitemap: https://creeper.software/sitemap.xml', escape: false);
});

it('advertises no sitemap in robots.txt when marketing mode is off', function () {
    $this->get('/robots.txt')
        ->assertOk()
        ->assertSee('User-agent: *')
        ->assertDontSee('Sitemap:');
});

it('serves robots.txt from the app rather than a static file', function () {
    expect(file_exists(public_path('robots.txt')))->toBeFalse();
});

it('gives each public page a canonical url without its query string', function (string $name) {
    config(['marketing.enabled' => true]);

    $this->get(route($name, ['utm_source' => 'newsletter']))
        ->assertOk()
        ->assertSee('<link rel="canonical" href="'.route($name).'">', escape: false)
        ->assertDontSee('rel="canonical" href="'.route($name).'?', escape: false);
})->with(['home', 'deploy']);

it('renders a descriptive title for the homepage on the server', function () {
    config(['marketing.enabled' => true]);

    $this->get(route('home'))
        ->assertSee('<title>Know what your rivals are doing this week - '.config('app.name').'</title>', escape: false);
});

it('keeps the server title in step with the one the page sets', function () {
    $page = file_get_contents(resource_path('js/pages/welcome.tsx'));

    expect($page)->toContain('<Head title="Know what your rivals are doing this week" />');
});

it('gives signed-in pages no canonical tag', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('rel="canonical"', escape: false);
});
