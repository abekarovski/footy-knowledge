<?php

namespace App\Content\Wikidata;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use JsonException;

/**
 * Read-only Wikidata access for the content and catalogue tools (content:sync --check-qids, content:draft-*,
 * catalogue:fetch). Every request sends the User-Agent FootyKnowledge/1.0 (<contact>), the contact being
 * config('content.contact_email') when set, else config('content.contact_url') (Wikimedia User-Agent policy).
 *
 * Requests are at least MIN_INTERVAL_MS apart. An answer with one of the RETRIED_STATUSES (HTTP 429, 502, 503, 504),
 * a maxlag error, a truncated or invalid SPARQL answer and a dropped or timed-out connection are retried up to
 * MAX_ATTEMPTS times in all, after the Retry-After the answer sends, else after BACKOFF_SECONDS; a Retry-After over
 * MAX_RETRY_AFTER_SECONDS fails the request at once. The content tools use those limits. The catalogue fetch, a long
 * run on a developer machine, uses forCatalogueFetch(): a Retry-After up to CATALOGUE_MAX_RETRY_AFTER_SECONDS is
 * waited, and a request is tried CATALOGUE_MAX_ATTEMPTS times.
 * wbgetentities sends maxlag=MAXLAG. Every failure of Wikidata is thrown as a WikidataException; an HTTP error that is
 * not retried keeps the HTTP client's RequestException message, with that exception as previous.
 *
 * Every entity fetched is kept in config('content.cache_path') as <QID>-<lastrevid>.json: the exact revision a draft
 * source permalink (index.php?title=<QID>&oldid=<lastrevid>) points to. A cached entity is served from that file as
 * long as a props=info request shows Wikidata still has that revision; a newer revision is fetched again.
 *
 * A client that records to a RawAnswers (recordingTo(), the catalogue fetch) works from the run's saved answers
 * instead: it neither reads nor writes that cache, saves the body of every SPARQL query and of every wbgetentities
 * request as soon as it has checked it, before the caller reads it, and answers a request it has a saved body for
 * without a call to Wikidata. The requests of one run are the same every time (the same ids in the same batches, the
 * same query texts), so a run started again on a run's answers asks only for what is missing.
 */
class WikidataClient
{
    public const string API_URL = 'https://www.wikidata.org/w/api.php';

    public const string SPARQL_URL = 'https://query.wikidata.org/sparql';

    /** wbgetentities accepts at most 50 ids per request. */
    public const int MAX_IDS = 50;

    /** What entities() asks wbgetentities for; aliases let content:sync --check-qids match English aliases. */
    public const string PROPS = 'labels|aliases|claims|sitelinks|info';

    /**
     * What entities() asks for with CATALOGUE_LANGUAGES: no sitelinks, which the catalogue fetch does not read and which
     * are most of the answer for a famous footballer (2026-12-01: a batch of 50 players of the 2022 World Cup answered
     * 4.7 MB in 30 s with them, and timed out five times).
     */
    public const string CATALOGUE_PROPS = 'labels|aliases|claims|info';

    /** The `languages` of an entities() request: the English labels and aliases. */
    public const string DEFAULT_LANGUAGES = 'en';

    /** The languages the catalogue fetch asks for: English, and `mul` for items that have no English label (Serie A). */
    public const string CATALOGUE_LANGUAGES = 'en|mul';

    /** Seconds per wbgetentities request. */
    public const int API_TIMEOUT = 30;

    /** Seconds per wbgetentities request of the catalogue fetch: 50 footballers with every statement are several MB. */
    public const int CATALOGUE_API_TIMEOUT = 90;

    /** Seconds per SPARQL request: the query service stops a query at 60 s, this waits a little longer for its answer. */
    public const int SPARQL_TIMEOUT = 65;

    /**
     * The HTTP statuses retried: 429 (rate limited), 503 (unavailable) and the gateway errors 502 and 504 (the server
     * behind the gateway failed or did not answer in time). One of them must not abort a fetch of several minutes.
     */
    public const array RETRIED_STATUSES = [429, 502, 503, 504];

    /** Attempts per request, the first included, when Wikidata answers one of the RETRIED_STATUSES or a maxlag error. */
    public const int MAX_ATTEMPTS = 5;

    /**
     * Seconds to wait before the 2nd, 3rd, ... attempt when the answer has no usable Retry-After: 1, 2, 4, 8 for the
     * 5 attempts of the content tools, then 16, 32 and 64 for the 8 of the catalogue fetch.
     */
    public const array BACKOFF_SECONDS = [1, 2, 4, 8, 16, 32, 64];

    /**
     * The longest Retry-After this client waits, in seconds. An answer asking for more fails the request at once: waiting
     * less than asked would break the server's request, waiting longer would leave a command silent for up to an hour
     * per attempt.
     */
    public const int MAX_RETRY_AFTER_SECONDS = 60;

    /**
     * The longest Retry-After the catalogue fetch waits (forCatalogueFetch()). The query service answered a throttled
     * request with HTTP 429 and Retry-After 120 on 2026-12-01 (the first real fetch, after 10 min 19 s); a developer
     * machine can wait minutes, so the fetch waits up to 10 minutes per attempt, and an answer asking for more still
     * fails the request.
     */
    public const int CATALOGUE_MAX_RETRY_AFTER_SECONDS = 600;

    /**
     * Attempts per request of the catalogue fetch, the first included: the fetch sends hundreds of requests over tens
     * of minutes and loses all of it on one that fails, so it keeps trying a throttled request longer than the 5 of
     * the content tools. A project choice, not a limit Wikidata states.
     */
    public const int CATALOGUE_MAX_ATTEMPTS = 8;

    /** Minimum milliseconds between the start of two requests. */
    public const int MIN_INTERVAL_MS = 200;

    /**
     * maxlag of every wbgetentities request: the value Manual:Maxlag_parameter recommends for automated clients. A
     * lagged API answers HTTP 200 with error.code "maxlag" and a Retry-After header.
     */
    public const int MAXLAG = 5;

    private const string QID = '/^Q[1-9]\d*$/';

    /** When the last request started, in milliseconds (Carbon time, so tests can move it); null before the first. */
    private ?int $lastRequestAt = null;

    /** Attempts per request, the first included. */
    private int $maxAttempts = self::MAX_ATTEMPTS;

    /** The longest Retry-After waited, in seconds. */
    private int $maxRetryAfter = self::MAX_RETRY_AFTER_SECONDS;

    /** Where the answers of this run are saved and looked up first; null: no run, the entity cache applies. */
    private ?RawAnswers $answers = null;

    /**
     * A copy of this client for the catalogue fetch: it waits a Retry-After up to CATALOGUE_MAX_RETRY_AFTER_SECONDS and
     * tries a request CATALOGUE_MAX_ATTEMPTS times. This client keeps its limits (it is shared with the content tools).
     */
    public function forCatalogueFetch(): static
    {
        $client = clone $this;
        $client->maxAttempts = self::CATALOGUE_MAX_ATTEMPTS;
        $client->maxRetryAfter = self::CATALOGUE_MAX_RETRY_AFTER_SECONDS;

        return $client;
    }

    /**
     * A copy of this client that saves every answer to $answers and answers a request from there when it was saved
     * (see the class comment). The client keeps its other limits.
     */
    public function recordingTo(RawAnswers $answers): static
    {
        $client = clone $this;
        $client->answers = $answers;

        return $client;
    }

    /**
     * The full items, keyed by QID (raw wbgetentities entity arrays, including lastrevid), in the order asked. Ids
     * Wikidata reports as missing are left out. A redirected id (a merged item) is kept and cached under the id
     * asked for, as wbgetentities answers it: with the target's id, title and lastrevid and redirects: {from, to}.
     * An entity answered under another key counts for the id asked for that its redirects.from or id names
     * (answered()). Ids an answer leaves out (neither returned nor reported missing) are asked for again in a later
     * request.
     *
     * $languages is the `languages` of the request ("en", or "en|mul" for the competitions of the catalogue: Serie A has
     * only a `mul` label). Entities of another language set than DEFAULT_LANGUAGES are cached in a folder of their own
     * (cacheDir()), so an item cached with English labels only never stands in for one asked for with more.
     *
     * @param  list<string>  $qids
     * @return array<string, array<string, mixed>>
     *
     * @throws WikidataException when an answer holds none of the ids asked for (it is empty, or no entity in it
     *                           matches one of them), and every failure send() and get() report
     */
    public function entities(array $qids, string $languages = self::DEFAULT_LANGUAGES): array
    {
        $qids = array_values(array_unique($qids));
        $cached = [];
        foreach ($this->answers === null ? $qids : [] as $qid) {
            $entity = $this->cached($qid, $languages);
            if ($entity !== null) {
                $cached[$qid] = $entity;
            }
        }

        $entities = [];
        $stale = [];
        foreach (array_chunk(array_keys($cached), self::MAX_IDS) as $chunk) {
            $current = $this->answered($chunk, $this->get($chunk, 'info'));
            foreach ($chunk as $qid) {
                $info = $current[$qid] ?? null;
                if (is_array($info) && array_key_exists('missing', $info)) {
                    continue;
                }
                if (is_array($info) && ($info['lastrevid'] ?? null) === $cached[$qid]['lastrevid']) {
                    $entities[$qid] = $cached[$qid];
                } else {
                    $stale[] = $qid;
                }
            }
        }

        $fetch = [...array_values(array_diff($qids, array_keys($cached))), ...$stale];
        $queue = array_chunk(array_values(array_intersect($qids, $fetch)), self::MAX_IDS);
        while (($chunk = array_shift($queue)) !== null) {
            $catalogue = $languages === self::CATALOGUE_LANGUAGES;
            $answer = $this->answered($chunk, $this->get(
                $chunk,
                $catalogue ? self::CATALOGUE_PROPS : self::PROPS,
                ['languages' => $languages],
                $catalogue ? self::CATALOGUE_API_TIMEOUT : self::API_TIMEOUT,
            ));
            foreach ($answer as $qid => $entity) {
                if (array_key_exists('missing', $entity)) {
                    continue;
                }
                $entities[$qid] = $entity;
                if ($this->answers === null) {
                    $this->keep($qid, $entity, $languages);
                }
            }
            // A large answer can leave ids out without a word (2026-11-29: 41 of 50 countries): ask for them again.
            $unanswered = array_values(array_diff($chunk, array_map(strval(...), array_keys($answer))));
            if (count($unanswered) === count($chunk)) {
                throw new WikidataException('Wikidata answered none of '.implode('|', $chunk));
            }
            if ($unanswered !== []) {
                $queue[] = $unanswered;
            }
        }

        // The order asked.
        return array_replace(array_intersect_key(array_fill_keys($qids, []), $entities), $entities);
    }

    /**
     * The result rows of a SPARQL query (results.bindings). A query that runs into the service's 60 s limit is
     * answered with HTTP 200 and a body cut off by a Java stack trace; such a body, or one without a results.bindings
     * array, is retried like a 503 (the service may answer from its cache the next time).
     *
     * @return list<array<string, mixed>>
     *
     * @throws WikidataException when the last attempt is still truncated or invalid, and every failure send() and
     *                           successful() report
     */
    public function sparql(string $query): array
    {
        $key = RawAnswers::key('sparql', $query);
        if (($saved = $this->answers?->get($key)) !== null && ($rows = self::bindings($saved)) !== null) {
            return $rows;
        }

        $bindings = null;
        $this->successful($this->send(
            fn () => $this->http(self::SPARQL_TIMEOUT)->accept('application/sparql-results+json')
                ->get(self::SPARQL_URL, ['query' => $query, 'format' => 'json']),
            function (Response $response) use (&$bindings, $key): ?string {
                if (! $response->successful()) {
                    return null;
                }
                $bindings = self::bindings($response->body());
                if ($bindings === null) {
                    return 'SPARQL answer truncated or invalid: '.mb_substr($response->body(), 0, 200);
                }
                // Saved before anyone reads the rows: what a failure later in the run keeps.
                $this->answers?->put($key, $response->body());

                return null;
            },
        ));

        return (array) $bindings;
    }

    /**
     * The rows of a SPARQL answer body, null when it is not JSON or has no results.bindings array (a query cut off by
     * the service's limit is answered with a body that ends in a stack trace).
     *
     * @return list<array<string, mixed>>|null
     */
    private static function bindings(string $body): ?array
    {
        try {
            $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (! is_array($decoded) || ! is_array($decoded['results']['bindings'] ?? null)) {
            return null;
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = array_values($decoded['results']['bindings']);

        return $rows;
    }

    /**
     * The entities of a saved wbgetentities body, null when it is not JSON, holds an error or has no entities.
     *
     * @return array<string, array<string, mixed>>|null
     */
    private static function entitiesOf(string $body): ?array
    {
        try {
            $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (! is_array($decoded) || isset($decoded['error'])) {
            return null;
        }

        /** @var array<string, array<string, mixed>> $entities */
        $entities = (array) ($decoded['entities'] ?? []);

        return $entities;
    }

    /**
     * The entities of a wbgetentities answer keyed by the id asked for. Wikidata keys every entity, a redirected or a
     * missing one too, by the id asked for (checked on 2026-11-29: Q105569833, merged into Q19185717, comes back
     * under Q105569833 with id Q19185717 and redirects {from: Q105569833, to: Q19185717}). An entity under any other
     * key counts for the id asked for that its redirects.from, else its id, names, unless that id has its own entry;
     * an entity that matches no id asked for is left out.
     *
     * @param  list<string>  $asked
     * @param  array<string, array<string, mixed>>  $answer
     * @return array<string, array<string, mixed>>
     */
    private function answered(array $asked, array $answer): array
    {
        $byId = array_intersect_key($answer, array_flip($asked));
        foreach (array_diff_key($answer, $byId) as $entity) {
            $redirects = $entity['redirects'] ?? null;
            foreach ([is_array($redirects) ? ($redirects['from'] ?? null) : null, $entity['id'] ?? null] as $id) {
                if (is_string($id) && in_array($id, $asked, true) && ! array_key_exists($id, $byId)) {
                    $byId[$id] = $entity;

                    break;
                }
            }
        }

        return $byId;
    }

    /**
     * One wbgetentities request for at most MAX_IDS ids; the entities keyed as Wikidata keys them.
     *
     * @param  list<string>  $ids
     * @param  array<string, string>  $extra
     * @return array<string, array<string, mixed>>
     *
     * @throws WikidataException on an error body, and every failure send() and successful() report
     */
    private function get(array $ids, string $props, array $extra = [], int $timeout = self::API_TIMEOUT): array
    {
        $key = $this->answers === null ? null : RawAnswers::key('entities', implode('|', $ids), $props, (string) ($extra['languages'] ?? ''));
        // A saved answer that answers none of its ids (an empty entities, or entities that are none of them) is
        // discarded and the chunk asked for again, once: entities() would throw on it at every resume.
        if ($key !== null && ($saved = $this->answers->get($key)) !== null && ($entities = self::entitiesOf($saved)) !== null && $this->answered($ids, $entities) !== []) {
            return $entities;
        }

        $response = $this->successful($this->send(fn () => $this->http($timeout)->get(self::API_URL, [
            'action' => 'wbgetentities',
            'ids' => implode('|', $ids),
            'format' => 'json',
            'props' => $props,
            'maxlag' => self::MAXLAG,
            ...$extra,
        ])));

        if ($response->json('error') !== null) {
            throw new WikidataException('Wikidata wbgetentities error: '.json_encode($response->json('error')));
        }
        if ($key !== null) {
            // Saved before anyone reads the entities: what a failure later in the run keeps.
            $this->answers->put($key, $response->body());
        }

        /** @var array<string, array<string, mixed>> $entities */
        $entities = (array) $response->json('entities', []);

        return $entities;
    }

    /**
     * Sends $request, at least MIN_INTERVAL_MS after the previous one, and retries it while Wikidata answers one of
     * the RETRIED_STATUSES (HTTP 429, 502, 503, 504), a maxlag error or an answer $invalid names a reason for, or the
     * connection fails, $maxAttempts times in all. Any other answer is returned as it is.
     *
     * @param  callable(): Response  $request
     * @param  (callable(Response): ?string)|null  $invalid  why an answer is unusable, null when it is usable
     *
     * @throws WikidataException when the last attempt is still answered with one of the RETRIED_STATUSES, a maxlag
     *                           error or an unusable answer (the message names it, e.g. "HTTP 504"), or its
     *                           connection still fails (the ConnectionException as previous), and at once when a
     *                           retried answer asks for a Retry-After over $maxRetryAfter
     */
    private function send(callable $request, ?callable $invalid = null): Response
    {
        for ($attempt = 1; ; $attempt++) {
            $this->pace();
            try {
                $response = $request();
            } catch (ConnectionException $e) {
                // A dropped or timed-out connection (cURL error 18 on a long SPARQL answer): retried like a 503.
                if ($attempt === $this->maxAttempts) {
                    throw new WikidataException("Wikidata request failed after {$this->maxAttempts} attempts: {$e->getMessage()}", previous: $e);
                }
                Sleep::for(self::BACKOFF_SECONDS[$attempt - 1])->seconds();

                continue;
            }

            $reason = match (true) {
                in_array($response->status(), self::RETRIED_STATUSES, true) => 'HTTP '.$response->status(),
                $response->json('error.code') === 'maxlag' => 'maxlag',
                $invalid !== null => $invalid($response),
                default => null,
            };
            if ($reason === null) {
                return $response;
            }
            if ($attempt === $this->maxAttempts) {
                throw new WikidataException("Wikidata request failed after {$this->maxAttempts} attempts: {$reason}");
            }

            $retryAfter = $this->retryAfter($response);
            if ($retryAfter !== null && $retryAfter > $this->maxRetryAfter) {
                throw new WikidataException("Wikidata asked to wait {$retryAfter} s before the next attempt ({$reason}), more than the "
                    ."{$this->maxRetryAfter} s this client waits: try again later");
            }

            Sleep::for($retryAfter ?? self::BACKOFF_SECONDS[$attempt - 1])->seconds();
        }
    }

    /**
     * $response when it is not an HTTP error. An HTTP error send() does not retry (e.g. 400, 404, 500) is thrown as a
     * WikidataException with the RequestException's message ("HTTP request returned status code 500: <body>") and
     * the RequestException as previous.
     *
     * @throws WikidataException on an HTTP client or server error
     */
    private function successful(Response $response): Response
    {
        try {
            return $response->throw();
        } catch (RequestException $e) {
            throw new WikidataException($e->getMessage(), $e->getCode(), $e);
        }
    }

    /** Waits until MIN_INTERVAL_MS have passed since the previous request started, then marks this one as started. */
    private function pace(): void
    {
        if ($this->lastRequestAt !== null) {
            $wait = self::MIN_INTERVAL_MS - (Carbon::now()->getTimestampMs() - $this->lastRequestAt);
            if ($wait > 0) {
                Sleep::for($wait)->milliseconds();
            }
        }
        $this->lastRequestAt = Carbon::now()->getTimestampMs();
    }

    /** The seconds the Retry-After header asks for (delay-seconds or an HTTP date), null when absent or unreadable. */
    private function retryAfter(Response $response): ?int
    {
        $value = mb_trim($response->header('Retry-After'));
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return (int) $value;
        }

        $at = strtotime($value);

        return $at === false ? null : max(0, $at - Carbon::now()->getTimestamp());
    }

    private function http(int $timeout): PendingRequest
    {
        $email = mb_trim((string) config('content.contact_email'));
        $contact = $email !== '' ? $email : (string) config('content.contact_url');

        return Http::withUserAgent("FootyKnowledge/1.0 ({$contact})")->timeout($timeout);
    }

    /**
     * The cached entity of the newest revision kept for $qid, null when none is kept or its file is unreadable.
     *
     * @return array<string, mixed>|null
     */
    private function cached(string $qid, string $languages): ?array
    {
        if (preg_match(self::QID, $qid) !== 1) {
            return null;
        }

        $newest = null;
        foreach (File::glob($this->cacheDir($languages)."/{$qid}-*.json") as $file) {
            if (preg_match('/-(\d+)\.json$/', $file, $m) === 1 && ($newest === null || (int) $m[1] > $newest[0])) {
                $newest = [(int) $m[1], $file];
            }
        }
        if ($newest === null) {
            return null;
        }

        $entity = json_decode((string) File::get($newest[1]), true);

        return is_array($entity) && ($entity['lastrevid'] ?? null) === $newest[0] ? $entity : null;
    }

    /** config('content.cache_path') for the default languages, a folder of it named after any other language set. */
    private function cacheDir(string $languages): string
    {
        $dir = (string) config('content.cache_path');

        return $languages === self::DEFAULT_LANGUAGES ? $dir : $dir.'/'.str_replace('|', '-', $languages);
    }

    /** @param  array<string, mixed>  $entity */
    private function keep(string $qid, array $entity, string $languages): void
    {
        $revision = $entity['lastrevid'] ?? null;
        if (! is_int($revision) || preg_match(self::QID, $qid) !== 1) {
            return;
        }

        $dir = $this->cacheDir($languages);
        $file = "{$dir}/{$qid}-{$revision}.json";
        File::ensureDirectoryExists($dir);
        File::put($file, json_encode($entity, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
