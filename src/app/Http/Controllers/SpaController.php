<?php

namespace App\Http\Controllers;

use App\Seo\SitePages;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The Vue app's shell on every page path. A path the router has (SitePages) answers 200, any other 404 with the same
 * shell so the SPA still renders. A page that is not public (and the 404) carries X-Robots-Tag: noindex next to the
 * noindex meta. A visitor (no session) at / or at a game's page also gets that page's text, rendered inside the app
 * element (resources/views/public/); a guest and an account get the empty shell. The view gets only the SeoPage, built
 * from config and constants, and for a public page the static game texts (App\Game\GameTexts).
 */
class SpaController extends Controller
{
    public function __invoke(Request $request, SitePages $pages): Response
    {
        $path = '/'.$request->decodedPath();
        $page = $pages->find($path);
        $public = $page !== null && $request->user() === null ? $this->publicView($path, $pages) : [];

        $response = response()->view('app', ['seo' => $page ?? $pages->notFound(), ...$public], $page === null ? 404 : 200);

        if ($page === null || ! $page->indexable) {
            $response->header('X-Robots-Tag', 'noindex');
        }

        return $response;
    }

    /**
     * The view data of the public page at this path, empty when it has none.
     *
     * @return array<string, mixed>
     */
    private function publicView(string $path, SitePages $pages): array
    {
        $games = $pages->games();

        if (mb_trim($path, '/') === '') {
            return ['public' => 'public.home', 'games' => $games];
        }

        $key = $pages->gameKey($path);

        return $key === null ? [] : ['public' => 'public.game', 'games' => $games, 'key' => $key, 'game' => $games[$key]];
    }
}
