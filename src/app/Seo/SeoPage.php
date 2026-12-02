<?php

namespace App\Seo;

/**
 * The head of one page of the SPA shell (partials/seo.blade.php). Built by SitePages from config and constants only:
 * no model or database value reaches it.
 */
final readonly class SeoPage
{
    /**
     * @param  string  $url  the absolute URL of the page: the canonical and og:url of an indexable page
     * @param  bool  $indexable  true for the public pages (canonical, Open Graph, Twitter card, in the sitemap); false
     *                           for the private pages and the 404 (noindex meta and header)
     * @param  array<string, string>|null  $jsonLd  the JSON-LD object of the page, null for none
     */
    public function __construct(
        public string $title,
        public string $description,
        public string $url,
        public string $image,
        public bool $indexable,
        public ?array $jsonLd = null,
    ) {}
}
