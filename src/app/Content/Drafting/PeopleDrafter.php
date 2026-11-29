<?php

namespace App\Content\Drafting;

use App\Content\Wikidata\WikidataClient;
use App\Enums\EntityKind;

/**
 * Drafts person entities: footballers with at least N Wikidata sitelinks. Each draft entity is in entities.json
 * format (qid, kind, name, aliases) plus the Wikidata revision it came from (sources) and the facts a reviewer needs
 * to write clues (facts). Only the listed properties and qualifiers are read: no market values, no transfer fees.
 */
class PeopleDrafter
{
    /** occupation (P106) association football player (Q937857). */
    public const string OCCUPATION = 'P106';

    public const string FOOTBALLER = 'Q937857';

    public const string DATE_OF_BIRTH = 'P569';

    public const string CITIZENSHIP = 'P27';

    public const string POSITION = 'P413';

    public const string MEMBER_OF_SPORTS_TEAM = 'P54';

    public const string START_TIME = 'P580';

    public const string END_TIME = 'P582';

    public function __construct(private readonly WikidataClient $wikidata) {}

    public static function query(int $minSitelinks): string
    {
        return 'SELECT ?item WHERE { ?item wdt:'.self::OCCUPATION.' wd:'.self::FOOTBALLER
            .' ; wikibase:sitelinks ?sitelinks . FILTER(?sitelinks >= '.$minSitelinks.') }';
    }

    public function draft(int $minSitelinks): DraftBatch
    {
        $qids = WikidataItems::qids($this->wikidata->sparql(self::query($minSitelinks)), 'item');
        usort($qids, fn (string $a, string $b) => (int) mb_substr($a, 1) <=> (int) mb_substr($b, 1));
        $people = $this->wikidata->entities($qids);

        $referenced = [];
        foreach ($people as $person) {
            foreach ([self::CITIZENSHIP, self::POSITION, self::MEMBER_OF_SPORTS_TEAM] as $property) {
                foreach (WikidataItems::statements($person, $property) as $statement) {
                    if (($qid = WikidataItems::item($statement)) !== null) {
                        $referenced[$qid] = true;
                    }
                }
            }
        }
        $labels = [];
        foreach ($this->wikidata->entities(array_keys($referenced)) as $qid => $entity) {
            $labels[$qid] = WikidataItems::label($entity);
        }

        $items = [];
        $skipped = [];
        foreach ($qids as $qid) {
            $person = $people[$qid] ?? null;
            if ($person === null) {
                $skipped[] = "{$qid}: not returned by wbgetentities";

                continue;
            }
            $name = WikidataItems::label($person);
            if ($name === null) {
                $skipped[] = "{$qid}: no English label";

                continue;
            }
            $revision = WikidataItems::revision($person);
            $items[] = [
                'qid' => $qid,
                'kind' => EntityKind::Person->value,
                'name' => $name,
                'aliases' => [],
                'sources' => [[
                    'url' => WikidataItems::revisionUrl($qid, $revision),
                    'note' => "Wikidata {$qid}, revision {$revision}",
                ]],
                'facts' => $this->facts($person, $labels),
            ];
        }

        return new DraftBatch($items, skipped: $skipped);
    }

    /**
     * @param  array<string, mixed>  $person
     * @param  array<string, string|null>  $labels
     * @return array<string, mixed>
     */
    private function facts(array $person, array $labels): array
    {
        $refs = function (string $property) use ($person, $labels): array {
            $values = [];
            foreach (WikidataItems::statements($person, $property) as $statement) {
                if (($qid = WikidataItems::item($statement)) !== null) {
                    $values[] = ['qid' => $qid, 'label' => $labels[$qid] ?? null];
                }
            }

            return $values;
        };

        $teams = [];
        foreach (WikidataItems::statements($person, self::MEMBER_OF_SPORTS_TEAM) as $statement) {
            if (($qid = WikidataItems::item($statement)) !== null) {
                $teams[] = [
                    'qid' => $qid,
                    'label' => $labels[$qid] ?? null,
                    'start' => WikidataItems::qualifierTime($statement, self::START_TIME),
                    'end' => WikidataItems::qualifierTime($statement, self::END_TIME),
                ];
            }
        }

        return [
            'sitelinks' => count((array) ($person['sitelinks'] ?? [])),
            'date_of_birth' => array_values(array_filter(array_map(
                fn (array $statement) => WikidataItems::time($statement),
                WikidataItems::statements($person, self::DATE_OF_BIRTH),
            ))),
            'citizenship' => $refs(self::CITIZENSHIP),
            'positions' => $refs(self::POSITION),
            'teams' => $teams,
        ];
    }
}
