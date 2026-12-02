<?php

namespace App\Http\Controllers;

use App\Seo\SitePages;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The Vue app's shell on every page path. A path the router has (SitePages) answers 200, any other 404 with the same
 * shell so the SPA still renders. A page that is not public (and the 404) carries X-Robots-Tag: noindex next to the
 * noindex meta. The view gets only the SeoPage, built from config and constants.
 */
class SpaController extends Controller
{
    public function __invoke(Request $request, SitePages $pages): Response
    {
        $page = $pages->find('/'.$request->decodedPath());

        $response = response()->view('app', ['seo' => $page ?? $pages->notFound()], $page === null ? 404 : 200);

        if ($page === null || ! $page->indexable) {
            $response->header('X-Robots-Tag', 'noindex');
        }

        return $response;
    }
}
