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
 * MAX_RETRY_AFTER_SECONDS fails the request at once.
 * wbgetentities sends maxlag=MAXLAG. Every failure of Wikidata is thrown as a WikidataException; an HTTP error that is
 * not retried keeps the HTTP client's RequestException message, with that exception as previous.
 *
 * Every entity fetched is kept in config('content.cache_path') as <QID>-<lastrevid>.json: the exact revision a draft
 * source permalink (index.php?title=<QID>&oldid=<lastrevid>) points to. A cached entity is served from that file as
 * long as a props=info request shows Wikidata still has that revision; a newer revision is fetched again.
 */
class WikidataClient
{
    public const string API_URL = 'https://www.wikidata.org/w/api.php';

    public const string SPARQL_URL = 'https://query.wikidata.org/sparql';

    /** wbgetentities accepts at most 50 ids per request. */
    public const int MAX_IDS = 50;

    /** What entities() asks wbgetentities for; aliases let content:sync --check-qids match English aliases. */
    public const string PROPS = 'labels|aliases|claims|sitelinks|info';

    /** Seconds per wbgetentities request. */
    public const int API_TIMEOUT = 30;

    /** Seconds per SPARQL request: the query service stops a query at 60 s, this waits a little longer for its answer. */
    public const int SPARQL_TIMEOUT = 65;

    /**
     * The HTTP statuses retried: 429 (rate limited), 503 (unavailable) and the gateway errors 502 and 504 (the server
     * behind the gateway failed or did not answer in time). One of them must not abort a fetch of several minutes.
     */
    public const array RETRIED_STATUSES = [429, 502, 503, 504];

    /** Attempts per request, the first included, when Wikidata answers one of the RETRIED_STATUSES or a maxlag error. */
    public const int MAX_ATTEMPTS = 5;

    /** Seconds to wait before the 2nd, 3rd, 4th and 5th attempt when the answer has no usable Retry-After. */
    public const array BACKOFF_SECONDS = [1, 2, 4, 8];

    /**
     * The longest Retry-After this client waits, in seconds. An answer asking for more fails the request at once: waiting
     * less than asked would break the server's request, waiting longer would leave a command silent for up to an hour
     * per attempt.
     */
    public const int MAX_RETRY_AFTER_SECONDS = 60;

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

    /**
     * The full items, keyed by QID (raw wbgetentities entity arrays, including lastrevid), in the order asked. Ids
     * Wikidata reports as missing are left out. A redirected id (a merged item) is kept and cached under the id
     * asked for, as wbgetentities answers it: with the target's id, title and lastrevid and redirects: {from, to}.
     * An entity answered under another key counts for the id asked for that its redirects.from or id names
     * (answered()). Ids an answer leaves out (neither returned nor reported missing) are asked for again in a later
     * request.
     *
     * @param  list<string>  $qids
     * @return array<string, array<string, mixed>>
     *
     * @throws WikidataException when an answer holds none of the ids asked for (it is empty, or no entity in it
     *                           matches one of them), and every failure send() and get() report
     */
    public function entities(array $qids): array
    {
        $qids = array_values(array_unique($qids));
        $cached = [];
        foreach ($qids as $qid) {
            $entity = $this->cached($qid);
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
            $answer = $this->answered($chunk, $this->get($chunk, self::PROPS, ['languages' => 'en']));
            foreach ($answer as $qid => $entity) {
                if (array_key_exists('missing', $entity)) {
                    continue;
                }
                $entities[$qid] = $entity;
                $this->keep($qid, $entity);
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
        $bindings = null;
        $this->successful($this->send(
            fn () => $this->http(self::SPARQL_TIMEOUT)->accept('application/sparql-results+json')
                ->get(self::SPARQL_URL, ['query' => $query, 'format' => 'json']),
            function (Response $response) use (&$bindings): ?string {
                if (! $response->successful()) {
                    return null;
                }
                try {
                    $decoded = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    $decoded = null;
                }
                if (! is_array($decoded) || ! is_array($decoded['results']['bindings'] ?? null)) {
                    return 'SPARQL answer truncated or invalid: '.mb_substr($response->body(), 0, 200);
                }
                $bindings = $decoded['results']['bindings'];

                return null;
            },
        ));

        /** @var list<array<string, mixed>> $rows */
        $rows = array_values((array) $bindings);

        return $rows;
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
    private function get(array $ids, string $props, array $extra = []): array
    {
        $response = $this->successful($this->send(fn () => $this->http(self::API_TIMEOUT)->get(self::API_URL, [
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

        /** @var array<string, array<string, mixed>> $entities */
        $entities = (array) $response->json('entities', []);

        return $entities;
    }

    /**
     * Sends $request, at least MIN_INTERVAL_MS after the previous one, and retries it while Wikidata answers one of
     * the RETRIED_STATUSES (HTTP 429, 502, 503, 504), a maxlag error or an answer $invalid names a reason for, or the
     * connection fails, MAX_ATTEMPTS times in all. Any other answer is returned as it is.
     *
     * @param  callable(): Response  $request
     * @param  (callable(Response): ?string)|null  $invalid  why an answer is unusable, null when it is usable
     *
     * @throws WikidataException when the last attempt is still answered with one of the RETRIED_STATUSES, a maxlag
     *                           error or an unusable answer (the message names it, e.g. "HTTP 504"), or its
     *                           connection still fails (the ConnectionException as previous), and at once when a
     *                           retried answer asks for a Retry-After over MAX_RETRY_AFTER_SECONDS
     */
    private function send(callable $request, ?callable $invalid = null): Response
    {
        for ($attempt = 1; ; $attempt++) {
            $this->pace();
            try {
                $response = $request();
            } catch (ConnectionException $e) {
                // A dropped or timed-out connection (cURL error 18 on a long SPARQL answer): retried like a 503.
                if ($attempt === self::MAX_ATTEMPTS) {
                    throw new WikidataException('Wikidata request failed after '.self::MAX_ATTEMPTS." attempts: {$e->getMessage()}", previous: $e);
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
            if ($attempt === self::MAX_ATTEMPTS) {
                throw new WikidataException('Wikidata request failed after '.self::MAX_ATTEMPTS." attempts: {$reason}");
            }

            $retryAfter = $this->retryAfter($response);
            if ($retryAfter !== null && $retryAfter > self::MAX_RETRY_AFTER_SECONDS) {
                throw new WikidataException("Wikidata asked to wait {$retryAfter} s before the next attempt ({$reason}), more than the "
                    .self::MAX_RETRY_AFTER_SECONDS.' s this client waits: try again later');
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
    private function cached(string $qid): ?array
    {
        if (preg_match(self::QID, $qid) !== 1) {
            return null;
        }

        $newest = null;
        foreach (File::glob((string) config('content.cache_path')."/{$qid}-*.json") as $file) {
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

    /** @param  array<string, mixed>  $entity */
    private function keep(string $qid, array $entity): void
    {
        $revision = $entity['lastrevid'] ?? null;
        if (! is_int($revision) || preg_match(self::QID, $qid) !== 1) {
            return;
        }

        $dir = (string) config('content.cache_path');
        $file = "{$dir}/{$qid}-{$revision}.json";
        File::ensureDirectoryExists($dir);
        File::put($file, json_encode($entity, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
