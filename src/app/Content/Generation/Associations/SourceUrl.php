<?php

namespace App\Content\Generation\Associations;

use App\Content\Drafting\Datasets;
use RuntimeException;

/**
 * The `sources` entry of a generated column, built from where the catalogue read a fact: a Wikidata statement
 * (`q615$2E11…`), a file of a GitHub dataset at its pinned commit (`repo@sha:path`, with `#L<line>`,
 * `#/<json pointer>` or no fragment: a league title is read from a whole season file), or, for a column of an entity
 * that carries no ref, the entity's Wikidata item. Pure: nothing is fetched.
 *
 * @phpstan-type Source array{url: string, note: string}
 */
final class SourceUrl
{
    private const string WIKIDATA = 'https://www.wikidata.org/wiki/';

    /**
     * @param  string  $ref  a fact row's source_ref
     * @param  string  $table  the fact table the row is in
     * @param  string|null  $retrieved  the row's retrieved_at, as Y-m-d
     * @return Source
     *
     * @throws RuntimeException for a ref in none of these forms, and for a GitHub ref of an unknown repository or of
     *                          another commit than the one pinned in Datasets::SHAS
     */
    public static function ofRef(string $ref, string $table, ?string $retrieved): array
    {
        $note = "catalogue {$table} {$ref}".($retrieved === null ? '' : " retrieved {$retrieved}");

        return ['url' => self::url($ref), 'note' => $note];
    }

    /**
     * @param  string  $field  `<table>.<column>`
     * @return Source
     */
    public static function ofEntity(string $qid, string $field): array
    {
        return ['url' => self::WIKIDATA.$qid, 'note' => "catalogue {$field}"];
    }

    private static function url(string $ref): string
    {
        if (preg_match('~^([^@\s]+)@([0-9a-f]{40}):([^#\s]+)(?:#(L[1-9]\d*|/.*))?$~', $ref, $m) === 1) {
            [, $repo, $sha, $path] = $m;
            if ((Datasets::SHAS[$repo] ?? null) !== $sha) {
                throw new RuntimeException("The ref \"{$ref}\" is not at the pinned commit of {$repo} (Datasets::SHAS).");
            }
            $fragment = $m[4] ?? '';

            // A JSON pointer is no anchor of the file's page: it stays in the note only.
            return Datasets::permalink($repo, $path).(str_starts_with($fragment, 'L') ? "#{$fragment}" : '');
        }

        if (preg_match('/^([Qq][1-9]\d*)\$/', $ref, $m) === 1) {
            return self::WIKIDATA.mb_strtoupper($m[1])."#{$ref}";
        }

        throw new RuntimeException("Unknown source ref \"{$ref}\".");
    }
}
