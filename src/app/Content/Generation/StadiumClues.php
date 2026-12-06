<?php

namespace App\Content\Generation;

use App\Enums\Confederation;
use App\Enums\Confirmation;
use App\Enums\EntityKind;
use App\Models\Club;
use App\Models\ClubStadium;
use App\Models\Entity;
use App\Models\Stadium;
use Illuminate\Database\Eloquent\Collection;

/**
 * The Step by Step candidates of the stadiums that reach the popularity threshold, with every clue the synced
 * catalogue gives: the stadium's own columns, its nation and the clubs that have it as a home stadium. No clue comes
 * from a conflicting home stadium row. With `content.step_by_step.stadium.rate_by_home_club` a stadium is rated by the
 * lower of its own sitelink count and the count of its best known home club, so a ground that is known only through
 * a small club is not easy.
 */
final class StadiumClues
{
    private const int CHUNK = 200;

    public function __construct(private readonly StepSources $sources) {}

    /**
     * @param  array<string, int>  $minSitelinks  by kind; `stadium` is read
     * @param  int|null  $asOfYear  not read: no stadium clue names an edition
     * @return list<StepCandidate> by QID number
     */
    public function candidates(array $minSitelinks, ?int $asOfYear): array
    {
        $candidates = [];

        Entity::query()
            ->where('kind', EntityKind::Stadium)
            ->where('sitelinks', '>=', $minSitelinks['stadium'])
            ->whereNotNull('wikidata_qid')
            ->with(['aliases', 'stadium.nation.entity'])
            ->chunkById(self::CHUNK, function (Collection $entities) use (&$candidates): void {
                $rows = ClubStadium::query()->whereIn('stadium_id', $entities->modelKeys())
                    ->with(['club.entity', 'club.nation.entity'])->get()->groupBy('stadium_id');

                foreach ($entities as $entity) {
                    $stadium = $entity->stadium;

                    // The snapshot holds cities as stadiums (Moscow, Amsterdam): without a capacity or an opened year none
                    // is an answer.
                    if ($stadium !== null && ($stadium->capacity > 0 || $stadium->opened_year !== null)) {
                        $qid = (string) $entity->wikidata_qid;
                        $homes = $this->homes($rows->get($entity->id, new Collection));
                        $candidates[] = new StepCandidate(
                            'stadium', $qid, $entity->name, $entity->sitelinks, NationClues::aliases($entity), null, [],
                            $this->clues($qid, $stadium, $homes), $this->rating($entity->sitelinks, $homes),
                        );
                    }
                }
            });

        usort($candidates, fn (StepCandidate $a, StepCandidate $b): int => NationClues::number($a->qid) <=> NationClues::number($b->qid));

        return $candidates;
    }

    /**
     * The clubs of one stadium, each once, by QID number, with the sources that say it is their home stadium. A club
     * with a conflicting row for the stadium is left out. A row without a reference is cited by the club's page.
     *
     * @param  Collection<int, ClubStadium>  $rows
     * @return list<array{club: Club, qid: string, sources: list<array{url: string, note: string}>}>
     */
    private function homes(Collection $rows): array
    {
        $homes = [];

        foreach ($rows->groupBy('club_id') as $own) {
            $row = $own->sortBy(fn (ClubStadium $row): array => [$row->from_year, $row->to_year, $row->source_ref])->first();

            if ($row === null || $own->contains(fn (ClubStadium $row): bool => $row->confirmation === Confirmation::Conflicting)) {
                continue;
            }

            $qid = $row->club->entity->wikidata_qid;

            if ($qid !== null) {
                $homes[] = [
                    'club' => $row->club,
                    'qid' => $qid,
                    'sources' => NationClues::rowSources($row, 'P115', 'home stadium') ?: [$this->sources->forColumn($qid, 'P115')],
                ];
            }
        }

        usort($homes, fn (array $a, array $b): int => NationClues::number($a['qid']) <=> NationClues::number($b['qid']));

        return $homes;
    }

    /**
     * The count the stadium's difficulty is read from: its own, or, with `rate_by_home_club`, the lower of its own and
     * the highest of the clubs that call it home (a club without a count is not counted).
     *
     * @param  list<array{club: Club, qid: string, sources: list<array{url: string, note: string}>}>  $homes
     */
    private function rating(?int $sitelinks, array $homes): ?int
    {
        if ($sitelinks === null || ! config('content.step_by_step.stadium.rate_by_home_club')) {
            return $sitelinks;
        }

        $clubs = array_values(array_filter(
            array_map(fn (array $home): ?int => $home['club']->entity->sitelinks, $homes),
            fn (?int $count): bool => $count !== null,
        ));

        return $clubs === [] ? $sitelinks : min($sitelinks, max($clubs));
    }

    /**
     * @param  list<array{club: Club, qid: string, sources: list<array{url: string, note: string}>}>  $homes
     * @return list<Clue> in ladder order
     */
    private function clues(string $qid, Stadium $stadium, array $homes): array
    {
        $clues = [];

        if ($stadium->capacity !== null && $stadium->capacity > 0) {
            $text = 'Holds '.number_format($stadium->capacity).' spectators';
            $clues[] = new Clue('capacity', 1, $text, 0, [$this->sources->forColumn($qid, 'P1083')], [], 'capacity');
        }

        if ($stadium->opened_year !== null) {
            $clues[] = new Clue('opened', 2, "Opened in {$stadium->opened_year}", 0, [$this->sources->forColumn($qid, 'P1619')], [], 'opened');
        }

        $founded = [];
        $clubs = [];

        foreach ($homes as $home) {
            $club = $home['club']->entity;
            $sitelinks = $club->sitelinks ?? 0;
            $year = $home['club']->founded_year;

            if ($year !== null) {
                $sources = [...$home['sources'], $this->sources->forColumn($home['qid'], 'P571')];
                $clue = new Clue('club_founded', 3, "Home of a club founded in $year", $sitelinks, $sources, [$home['qid']], "club_founded:{$home['qid']}");
                $founded[] = ['clue' => $clue, 'qid' => $home['qid'], 'year' => $year];
            }

            $clue = new Clue('club', 7, "Home of {$club->name}", $sitelinks, $home['sources'], [$home['qid']], "club:{$home['qid']}");
            $clubs[] = ['clue' => $clue, 'qid' => $home['qid'], 'year' => $year ?? 0];
        }

        return [
            ...$clues,
            ...NationClues::pick($founded, 2),
            ...$this->placeClues($qid, $stadium, $homes),
            ...NationClues::pick($clubs, 2, most: true),
        ];
    }

    /**
     * Where the stadium is: the confederation and name of its nation, then its city. The nation is the stored one,
     * else the one all its clubs share.
     *
     * @param  list<array{club: Club, qid: string, sources: list<array{url: string, note: string}>}>  $homes
     * @return list<Clue>
     */
    private function placeClues(string $qid, Stadium $stadium, array $homes): array
    {
        $nation = $stadium->nation;
        $sources = [$this->sources->forColumn($qid, 'P131, P17')];

        if ($nation === null && $homes !== []
            && count(array_unique(array_map(fn (array $home): ?int => $home['club']->nation_id, $homes))) === 1) {
            $nation = $homes[0]['club']->nation;
            $sources = [...$homes[0]['sources'], $this->sources->forColumn($homes[0]['qid'], 'P159, P131, P17')];
        }

        $clues = [];

        if ($nation !== null && $nation->entity->wikidata_qid !== null) {
            $nationQid = $nation->entity->wikidata_qid;

            if ($nation->confederation !== null) {
                // AFC and OFC are said with a vowel first.
                $article = in_array($nation->confederation, [Confederation::Afc, Confederation::Ofc], true) ? 'an' : 'a';
                $text = "Located in $article {$nation->confederation->value} country";
                $clues[] = new Clue('confederation', 4, $text, 0, [...$sources, $this->sources->forColumn($nationQid, 'P463')], [], 'confederation');
            }

            $clues[] = new Clue('nation', 5, "Located in {$nation->entity->name}", $nation->entity->sitelinks ?? 0, $sources, [$nationQid], "nation:$nationQid");
        }

        if (mb_trim((string) $stadium->city) !== '') {
            $clues[] = new Clue('city', 6, "Located in {$stadium->city}", 0, [$this->sources->forColumn($qid, 'P131')], [], 'city');
        }

        return $clues;
    }
}
