<?php

namespace App\Content\Drafting;

/**
 * Reads raw wbgetentities entity arrays. Deprecated-rank statements are never returned; dates keep their precision.
 */
final class WikidataItems
{
    /** Wikidata time precisions: 9 year, 10 month, 11 day. */
    public const int PRECISION_DAY = 11;

    public const int PRECISION_MONTH = 10;

    /** point in time (P585), the qualifier that dates a quantity statement. */
    public const string POINT_IN_TIME = 'P585';

    /**
     * The QIDs in one variable of SPARQL result rows, in result order, without duplicates.
     *
     * @param  list<array<string, mixed>>  $bindings
     * @return list<string>
     */
    public static function qids(array $bindings, string $variable): array
    {
        $qids = [];
        foreach ($bindings as $row) {
            $value = $row[$variable]['value'] ?? null;
            if (is_string($value) && preg_match('#^http://www\.wikidata\.org/entity/(Q[1-9]\d*)$#', $value, $m) === 1) {
                $qids[$m[1]] = true;
            }
        }

        return array_keys($qids);
    }

    /** @param  array<string, mixed>  $entity */
    public static function label(array $entity): ?string
    {
        $label = $entity['labels']['en']['value'] ?? null;

        return is_string($label) && mb_trim($label) !== '' ? $label : null;
    }

    /** @param  array<string, mixed>  $entity */
    public static function revision(array $entity): int
    {
        return (int) ($entity['lastrevid'] ?? 0);
    }

    /** The permalink of the revision the draft was built from. */
    public static function revisionUrl(string $qid, int $revision): string
    {
        return "https://www.wikidata.org/w/index.php?title={$qid}&oldid={$revision}";
    }

    /**
     * The value statements of a property, without deprecated ones.
     *
     * @param  array<string, mixed>  $entity
     * @return list<array<string, mixed>>
     */
    public static function statements(array $entity, string $property): array
    {
        $statements = [];
        foreach ((array) ($entity['claims'][$property] ?? []) as $statement) {
            if (is_array($statement) && ($statement['rank'] ?? null) !== 'deprecated'
                && ($statement['mainsnak']['snaktype'] ?? null) === 'value') {
                $statements[] = $statement;
            }
        }

        return $statements;
    }

    /**
     * The best statements of a property: the preferred ones when there are any, else the normal ones.
     *
     * @param  array<string, mixed>  $entity
     * @return list<array<string, mixed>>
     */
    public static function best(array $entity, string $property): array
    {
        $statements = self::statements($entity, $property);
        $preferred = array_values(array_filter($statements, fn (array $s) => ($s['rank'] ?? null) === 'preferred'));

        return $preferred !== [] ? $preferred : $statements;
    }

    /**
     * The item id a statement or snak points to.
     *
     * @param  array<string, mixed>  $statementOrSnak
     */
    public static function item(array $statementOrSnak): ?string
    {
        $snak = $statementOrSnak['mainsnak'] ?? $statementOrSnak;
        $id = $snak['datavalue']['value']['id'] ?? null;

        return is_string($id) && preg_match('/^Q[1-9]\d*$/', $id) === 1 ? $id : null;
    }

    /**
     * A time statement or snak as a date cut to its precision ("1987-06-24", "1987-06", "1987") with the precision.
     *
     * @param  array<string, mixed>  $statementOrSnak
     * @return array{date: string, precision: int}|null
     */
    public static function time(array $statementOrSnak): ?array
    {
        $snak = $statementOrSnak['mainsnak'] ?? $statementOrSnak;
        $value = $snak['datavalue']['value'] ?? null;
        if (! is_array($value) || ! is_string($value['time'] ?? null)
            || preg_match('/^([+-])(\d{4,})-(\d{2})-(\d{2})T/', $value['time'], $m) !== 1) {
            return null;
        }
        $precision = (int) ($value['precision'] ?? 0);
        $date = ($m[1] === '-' ? '-' : '').$m[2];
        if ($precision >= self::PRECISION_MONTH) {
            $date .= '-'.$m[3];
        }
        if ($precision >= self::PRECISION_DAY) {
            $date .= '-'.$m[4];
        }

        return ['date' => $date, 'precision' => $precision];
    }

    /**
     * The whole-number value of a quantity property: of several best statements the one with the latest point in
     * time (P585), else the first. Null when there is none or its amount is not a whole number.
     *
     * @param  array<string, mixed>  $entity
     */
    public static function quantity(array $entity, string $property): ?int
    {
        $chosen = null;
        $latest = null;
        foreach (self::best($entity, $property) as $statement) {
            $chosen ??= $statement;
            $at = self::qualifierTime($statement, self::POINT_IN_TIME);
            if ($at !== null && ($latest === null || self::compareDates($at['date'], $latest) > 0)) {
                $latest = $at['date'];
                $chosen = $statement;
            }
        }
        $amount = $chosen['mainsnak']['datavalue']['value']['amount'] ?? null;

        return is_string($amount) && preg_match('/^[+-]?\d+$/', $amount) === 1 ? (int) $amount : null;
    }

    /** The year of a date as time() cuts it ("1987-06-24", "1987", "-0500"), null for null. */
    public static function year(?string $date): ?int
    {
        return $date !== null && preg_match('/^(-?\d+)/', $date, $m) === 1 ? (int) $m[1] : null;
    }

    /**
     * Compares two dates as time() cuts them: by year, then month, then day; a date without the part sorts first.
     */
    public static function compareDates(string $a, string $b): int
    {
        $parts = function (string $date): array {
            $numbers = array_map(intval(...), explode('-', mb_ltrim($date, '-')));
            $numbers[0] *= str_starts_with($date, '-') ? -1 : 1;

            return $numbers;
        };
        $pa = $parts($a);
        $pb = $parts($b);
        for ($i = 0; $i < 3; $i++) {
            $cmp = ($pa[$i] ?? -1) <=> ($pb[$i] ?? -1);
            if ($cmp !== 0) {
                return $cmp;
            }
        }

        return 0;
    }

    /**
     * The first time qualifier of a property on a statement.
     *
     * @param  array<string, mixed>  $statement
     * @return array{date: string, precision: int}|null
     */
    public static function qualifierTime(array $statement, string $property): ?array
    {
        foreach ((array) ($statement['qualifiers'][$property] ?? []) as $snak) {
            if (is_array($snak) && ($snak['snaktype'] ?? null) === 'value' && ($time = self::time($snak)) !== null) {
                return $time;
            }
        }

        return null;
    }
}
