<?php

namespace App\Content\Wikidata;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Read-only Wikidata access for the content tools (content:sync --check-qids, content:draft-*). Every request sends
 * config('content.user_agent'); none is sent while config('content.contact_email') is empty.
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

    private const string QID = '/^Q[1-9]\d*$/';

    /**
     * The full items, keyed by QID (raw wbgetentities entity arrays, including lastrevid), in the order asked. Ids
     * Wikidata reports as missing are left out. A redirected id (a merged item) is kept and cached under the id
     * asked for, as wbgetentities answers it: with the target's id, title and lastrevid and redirects: {from, to}.
     *
     * @param  list<string>  $qids
     * @return array<string, array<string, mixed>>
     *
     * @throws MissingContactException
     */
    public function entities(array $qids): array
    {
        $this->assertContact();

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
            $current = $this->get($chunk, 'info');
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
        foreach (array_chunk(array_values(array_intersect($qids, $fetch)), self::MAX_IDS) as $chunk) {
            foreach ($this->get($chunk, self::PROPS, ['languages' => 'en']) as $qid => $entity) {
                if (array_key_exists('missing', $entity)) {
                    continue;
                }
                $entities[$qid] = $entity;
                $this->keep($qid, $entity);
            }
        }

        // The order asked; an id answered under another key would come last.
        return array_replace(array_intersect_key(array_fill_keys($qids, []), $entities), $entities);
    }

    /**
     * The result rows of a SPARQL query (results.bindings).
     *
     * @return list<array<string, mixed>>
     *
     * @throws MissingContactException
     */
    public function sparql(string $query): array
    {
        $this->assertContact();

        $response = $this->http(self::SPARQL_TIMEOUT)->accept('application/sparql-results+json')
            ->get(self::SPARQL_URL, ['query' => $query, 'format' => 'json'])->throw();

        /** @var list<array<string, mixed>> $bindings */
        $bindings = array_values((array) $response->json('results.bindings', []));

        return $bindings;
    }

    /** @throws MissingContactException */
    public function assertContact(): void
    {
        if (mb_trim((string) config('content.contact_email')) === '') {
            throw new MissingContactException;
        }
    }

    /**
     * One wbgetentities request for at most MAX_IDS ids; the entities keyed as Wikidata keys them.
     *
     * @param  list<string>  $ids
     * @param  array<string, string>  $extra
     * @return array<string, array<string, mixed>>
     */
    private function get(array $ids, string $props, array $extra = []): array
    {
        $response = $this->http(self::API_TIMEOUT)->get(self::API_URL, [
            'action' => 'wbgetentities',
            'ids' => implode('|', $ids),
            'format' => 'json',
            'props' => $props,
            ...$extra,
        ])->throw();

        if ($response->json('error') !== null) {
            throw new RuntimeException('Wikidata wbgetentities error: '.json_encode($response->json('error')));
        }

        /** @var array<string, array<string, mixed>> $entities */
        $entities = (array) $response->json('entities', []);

        return $entities;
    }

    private function http(int $timeout): PendingRequest
    {
        return Http::withUserAgent((string) config('content.user_agent'))->timeout($timeout);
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
