<?php

namespace App\Content\Wikidata;

use RuntimeException;

/**
 * Wikimedia asks automated clients for a contact in the User-Agent. Thrown before any Wikidata request when
 * content.contact_email (CONTENT_CONTACT_EMAIL) is empty.
 */
class MissingContactException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('CONTENT_CONTACT_EMAIL is empty: set it in docker/env/artisan.env before calling Wikidata (Wikimedia User-Agent policy).');
    }
}
