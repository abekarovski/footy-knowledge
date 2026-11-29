<?php

namespace App\Content\Drafting;

use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Fetches dataset files at their pinned commit (Datasets), once per run. */
class DatasetFetcher
{
    /** No contact address: GitHub needs none, and none is sent outside Wikimedia. */
    public const string USER_AGENT = 'FootyKnowledge/1.0';

    /** @var array<string, string> */
    private array $files = [];

    /**
     * The file at its pinned commit.
     *
     * @throws DatasetDownloadException on an HTTP error or a failed connection, naming the URL
     */
    public function text(string $repo, string $path): string
    {
        $url = Datasets::rawUrl($repo, $path);

        try {
            return $this->files[$url] ??= Http::withUserAgent(self::USER_AGENT)->timeout(120)->get($url)->throw()->body();
        } catch (HttpClientException $e) {
            throw new DatasetDownloadException("Could not download {$url}: {$e->getMessage()}", previous: $e);
        }
    }

    /**
     * The rows of a CSV file with a header line, each keyed by column name.
     *
     * @return list<array<string, string>>
     */
    public function csv(string $repo, string $path): array
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new RuntimeException('Cannot open a temporary stream.');
        }
        fwrite($handle, $this->text($repo, $path));
        rewind($handle);

        $header = fgetcsv($handle, null, ',', '"', '');
        if (! is_array($header)) {
            throw new RuntimeException("{$repo}/{$path} has no header line.");
        }
        $header = array_map(fn (?string $column) => (string) $column, $header);

        $rows = [];
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if ($row === [null]) {
                continue;
            }
            if (count($row) !== count($header)) {
                throw new RuntimeException("{$repo}/{$path}: a row has ".count($row).' fields, the header '.count($header).'.');
            }
            $rows[] = array_combine($header, array_map(fn (?string $value) => (string) $value, $row));
        }
        fclose($handle);

        return $rows;
    }

    /** @return array<mixed> */
    public function json(string $repo, string $path): array
    {
        return (array) json_decode($this->text($repo, $path), true, flags: JSON_THROW_ON_ERROR);
    }
}
