<?php

namespace App\Catalogue\Fetch;

use App\Content\Wikidata\RawAnswers;

/**
 * The entities a run saved in any of its wbgetentities answers, found by QID. WikidataClient names an answer after
 * the exact ids it asked for, so a run that asks for another set of ids than before (a person a committed file
 * references since, a nation more) finds none of its saved answers although it holds every item it needs: this reads
 * them from the answers they are in instead, so a resumed run asks Wikidata for the items that no saved answer holds
 * and for nothing else.
 *
 * The first find() reads every saved entities answer once to learn which QIDs it holds (a pattern on the text, no
 * JSON decoding: 2026-12-02, 5,915 answers of 1.3 GB): the keys of an answer's `entities` object are the only
 * `"Q<number>":{` in it (statements name properties and values hold ids as strings). Later calls decode only the
 * answers that hold a wanted QID. An item that Wikidata answered under another QID (a redirect) or as missing is never
 * found here; it goes to Wikidata.
 */
final class SavedItems
{
    /** @var array<string, int>|null the position in the list of files of the first file that holds each QID */
    private ?array $index = null;

    /** @var list<string> */
    private array $files = [];

    public function __construct(private readonly RawAnswers $answers) {}

    /**
     * Hands each saved entity of the QIDs that a saved answer holds, as Wikidata sent it (untrimmed), to $take, one
     * answer at a time, so no more than one answer's entities are in memory at once.
     *
     * @param  list<string>  $qids
     * @param  callable(string, array<string, mixed>): void  $take
     * @return int how many entities were handed over
     */
    public function each(array $qids, callable $take): int
    {
        $this->index();
        $wanted = [];
        foreach ($qids as $qid) {
            if (isset($this->index[$qid])) {
                $wanted[$this->index[$qid]][] = $qid;
            }
        }
        ksort($wanted);

        $taken = 0;
        foreach ($wanted as $file => $held) {
            $entities = self::entitiesOf($this->files[$file]);
            foreach ($held as $qid) {
                if (isset($entities[$qid]) && is_array($entities[$qid]) && ! array_key_exists('missing', $entities[$qid])) {
                    $take($qid, $entities[$qid]);
                    $taken++;
                }
            }
            unset($entities);
        }

        return $taken;
    }

    private static function bodyOf(string $file): ?string
    {
        $packed = @file_get_contents($file);
        $body = $packed === false ? false : @gzdecode($packed);

        return is_string($body) ? $body : null;
    }

    /** @return array<string, mixed> */
    private static function entitiesOf(string $file): array
    {
        $body = self::bodyOf($file);
        $decoded = $body === null ? null : json_decode($body, true);
        $entities = is_array($decoded) ? ($decoded['entities'] ?? null) : null;

        return is_array($entities) ? $entities : [];
    }

    private function index(): void
    {
        if ($this->index !== null) {
            return;
        }
        $this->index = [];
        $files = glob($this->answers->dir.'/'.RawAnswers::FOLDER.'/entities-*.json.gz') ?: [];
        sort($files);
        $this->files = $files;
        foreach ($this->files as $i => $file) {
            $body = self::bodyOf($file);
            if ($body !== null && preg_match_all('/"(Q[1-9]\d*)":\{(?!"id":"Q[1-9]\d*","missing")/', $body, $matches) > 0) {
                foreach ($matches[1] as $qid) {
                    $this->index[$qid] ??= $i;
                }
            }
        }
    }
}
