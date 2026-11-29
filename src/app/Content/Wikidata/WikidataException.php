<?php

namespace App\Content\Wikidata;

use RuntimeException;

/**
 * A failure of Wikidata itself, as WikidataClient reports it: retries used up, a Retry-After over the client's limit,
 * a wbgetentities error body, an answer with none of the ids asked for, an HTTP error that is not retried or a
 * connection that still fails after the retries (the HTTP client's exception as previous). The commands that call
 * Wikidata catch only this and print it as one line; any other exception is a bug and keeps its stack trace.
 * A RuntimeException, so handlers of RuntimeException (catalogue:fetch) still catch it.
 */
class WikidataException extends RuntimeException {}
