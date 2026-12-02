<?php

namespace App\Http\Controllers;

use App\Seo\SitePages;
use Illuminate\Http\Response;
use XMLWriter;

/**
 * /robots.txt and /sitemap.xml, which vary by environment (there is no static robots.txt in public/: nginx would serve
 * it before Laravel). Production allows everything and lists the public pages; every other environment disallows
 * everything and has no sitemap.
 */
class CrawlerController extends Controller
{
    public function robots(SitePages $pages): Response
    {
        $body = app()->environment('production')
            ? "User-agent: *\nDisallow:\n\nSitemap: ".$pages->url('/sitemap.xml')."\n"
            : "User-agent: *\nDisallow: /\n";

        return response($body, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function sitemap(SitePages $pages): Response
    {
        abort_unless(app()->environment('production'), 404);

        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('urlset');
        $xml->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        foreach ($pages->indexable() as $path) {
            $xml->startElement('url');
            $xml->writeElement('loc', $pages->url($path));
            $xml->endElement();
        }
        $xml->endElement();
        $xml->endDocument();

        return response($xml->outputMemory(), 200, ['Content-Type' => 'application/xml']);
    }
}
