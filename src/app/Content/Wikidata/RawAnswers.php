<?php

namespace App\Content\Wikidata;

use RuntimeException;

/**
 * The answers of one Wikidata fetch run, one gzip file per request under <dir>/answers/, named after the request
 * (key()): the body as Wikidata sent it. WikidataClient writes an answer here as soon as it has checked that the body
 * is usable and before anything reads it, and answers a request from here when the same request was saved before:
 * a run that dies after an hour keeps everything it fetched, and a resumed run (catalogue:fetch --resume) asks Wikidata
 * only for the requests that are missing. A file is written under a temporary name and renamed, so a crash never
 * leaves half an answer; an unreadable file counts as missing.
 */
final class RawAnswers
{
    /** The folder under the run directory. */
    public const string FOLDER = 'answers';

    public function __construct(public readonly string $dir) {}

    /**
     * The name of a request's answer: its kind and the SHA-1 of what identifies it ("sparql" and the query text,
     * "entities" and the ids, props and languages), so the same request always finds the same file.
     */
    public static function key(string $kind, string ...$parts): string
    {
        return $kind.'-'.sha1(implode("\0", $parts));
    }

    /** The saved body of a request, null when there is none or the file is unreadable. */
    public function get(string $key): ?string
    {
        $path = $this->path($key);
        if (! is_file($path)) {
            return null;
        }
        $packed = file_get_contents($path);
        $body = $packed === false ? false : @gzdecode($packed);

        return is_string($body) ? $body : null;
    }

    /** Saves the body of a request. */
    public function put(string $key, string $body): void
    {
        $path = $this->path($key);
        if (! is_dir(dirname($path)) && ! mkdir(dirname($path), 0775, true) && ! is_dir(dirname($path))) {
            throw new RuntimeException("Could not create {$this->dir}/".self::FOLDER);
        }
        $temporary = $path.'.tmp-'.bin2hex(random_bytes(4));
        $packed = gzencode($body, 3);
        if ($packed === false || file_put_contents($temporary, $packed) === false || ! rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException("Could not write {$path}");
        }
    }

    /** How many answers are saved. */
    public function count(): int
    {
        return count(glob($this->dir.'/'.self::FOLDER.'/*.json.gz') ?: []);
    }

    private function path(string $key): string
    {
        return $this->dir.'/'.self::FOLDER.'/'.$key.'.json.gz';
    }
}
