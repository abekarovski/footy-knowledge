<?php

namespace App\Content\Generation;

use App\Enums\Confirmation;
use App\Enums\EntityKind;
use App\Enums\SpellRole;
use App\Enums\Stage;
use App\Models\ClubStadium;
use App\Models\EditionTeam;
use App\Models\Entity;
use App\Models\Honour;
use App\Models\Spell;
use Illuminate\Database\Eloquent\Collection;

/**
 * The clues of the clubs: every club at or above the club threshold, read from the synced catalogue tables. The
 * ladder, hardest first: a little known player, the founding year, up to two finals or semi-finals it did not win,
 * up to two titles, the city, the nation, the home stadium, the best known player. Only players at or above the player
 * threshold are named. The two player clues are of type `player` (ranks 1 and 8, two different people), the stage and
 * honour clues name different editions (a club never reaches the final of an edition it won).
 *
 * A clue's fact: `player:<person QID>`, `founded`, `edition:<edition QID>` (stage and honour), `city`,
 * `nation:<QID>`, `stadium:<stadium QID>`. Sources and picks follow the rules PersonClues holds.
 */
final class ClubClues
{
    private const int CHUNK = 200;

    private const int STAGES = 2;

    private const int HONOURS = 2;

    public function __construct(private readonly StepSources $sources) {}

    /**
     * @param  array<string, int>  $minSitelinks  by kind
     * @param  int|null  $asOfYear  edition clues only for editions whose last year is before it; null: none
     * @return list<StepCandidate> by QID number
     */
    public function candidates(array $minSitelinks, ?int $asOfYear): array
    {
        $candidates = [];

        Entity::query()
            ->where('kind', EntityKind::Club)
            ->whereNotNull('wikidata_qid')
            ->where('sitelinks', '>=', $minSitelinks['club'])
            ->with(['club.nation.entity', 'aliases'])
            ->chunkById(self::CHUNK, function (Collection $clubs) use (&$candidates, $minSitelinks, $asOfYear): void {
                $ids = $clubs->modelKeys();
                $spells = Spell::query()->whereIn('team_id', $ids)->where('team_kind', EntityKind::Club)->where('role', SpellRole::Player)
                    ->whereIn('person_id', Entity::query()->select('id')->where('kind', EntityKind::Person)
                        ->whereNotNull('wikidata_qid')->where('sitelinks', '>=', $minSitelinks['player']))
                    ->with(['person.entity'])->get()->groupBy('team_id');
                $stages = EditionTeam::query()->whereIn('team_id', $ids)->where('team_kind', EntityKind::Club)
                    ->whereIn('stage', [Stage::Final, Stage::SemiFinal])
                    ->with(['edition.entity', 'edition.competition.entity'])->get();
                $honours = Honour::query()->whereIn('winner_id', $ids)->with(['edition.entity', 'edition.competition.entity'])->get();
                $homes = ClubStadium::query()->whereIn('club_id', $ids)->whereNull('to_year')->with(['stadium.entity'])->get()->groupBy('club_id');
                $disputedTitles = Honour::query()->whereIn('edition_id', $honours->pluck('edition_id'))
                    ->where('confirmation', Confirmation::Conflicting)->pluck('edition_id')->all();
                $disputedStages = EditionTeam::query()->whereIn('edition_id', $stages->pluck('edition_id'))
                    ->where('confirmation', Confirmation::Conflicting)->pluck('edition_id')->all();
                $stages = $stages->groupBy('team_id');
                $honours = $honours->groupBy('winner_id');

                foreach ($clubs as $club) {
                    $won = array_values($honours->get($club->id)?->all() ?? []);
                    $wonEditions = array_map(fn (Honour $honour): int => $honour->edition_id, $won);

                    $candidates[] = $this->candidate(
                        $club,
                        array_values($spells->get($club->id)?->all() ?? []),
                        array_values(array_filter(
                            $stages->get($club->id)?->all() ?? [],
                            fn (EditionTeam $row): bool => ! in_array($row->edition_id, [...$wonEditions, ...$disputedStages], true),
                        )),
                        array_values(array_filter($won, fn (Honour $honour): bool => ! in_array($honour->edition_id, $disputedTitles, true))),
                        array_values($homes->get($club->id)?->all() ?? []),
                        $asOfYear,
                    );
                }
            });

        return PersonClues::byQid($candidates);
    }

    /**
     * @param  list<Spell>  $spells  every player spell at the club of a person at or above the player threshold
     * @param  list<EditionTeam>  $stages  finals and semi-finals of editions the club did not win
     * @param  list<Honour>  $honours  titles of editions whose winner is not disputed
     * @param  list<ClubStadium>  $homes  home stadiums without an end
     */
    private function candidate(Entity $club, array $spells, array $stages, array $honours, array $homes, ?int $asOfYear): StepCandidate
    {
        $qid = (string) $club->wikidata_qid;
        $players = $this->playerClues(array_values(array_filter(
            PersonClues::usableSpells($spells),
            fn (Spell $spell): bool => PersonClues::startsAfterBirth($spell, $spell->person?->born_year),
        )));
        $founded = $club->club?->founded_year;

        // The founding year of a refounded club can be later than what the club did before: it is not given then.
        if (array_any([...$stages, ...$honours], fn (EditionTeam|Honour $row): bool => $row->edition !== null && $row->edition->last_year < $founded)) {
            $founded = null;
        }
        $city = (string) $club->club?->city;
        $nation = $club->club?->nation?->entity;

        $clues = [
            $players['first_player'],
            $founded === null ? null : new Clue('founded', 2, "Founded in $founded", 0, [$this->sources::forColumn($qid, 'P571')], [], 'founded'),
            ...$this->stageClues($stages, $asOfYear),
            ...$this->honourClues($honours, $asOfYear),
            $city === '' ? null : new Clue('city', 5, "Based in $city", 0, [$this->sources::forColumn($qid, 'P159')], [], 'city'),
            // The fetch takes a club's nation from its headquarters (P159) up the places they are located in (P131),
            // else from its country (P17).
            $nation?->wikidata_qid === null ? null : new Clue(
                'nation', 6, "A club from {$nation->name}", $nation->sitelinks ?? 0,
                [$this->sources::forColumn($qid, 'P159/P131/P17')], [$nation->wikidata_qid], "nation:{$nation->wikidata_qid}",
            ),
            $this->stadiumClue($qid, $homes),
            $players['top_player'],
        ];

        return new StepCandidate('club', $qid, $club->name, $club->sitelinks, PersonClues::aliases($club), null, [], array_values(array_filter($clues)));
    }

    /**
     * The ended spells of the least and of the most known player, two different people.
     *
     * @param  list<Spell>  $spells  usable spells
     * @return array{first_player: Clue|null, top_player: Clue|null}
     */
    private function playerClues(array $spells): array
    {
        $closed = array_values(array_filter($spells, fn (Spell $spell): bool => $spell->started_year !== null
            && $spell->ended_year !== null
            && PersonClues::rowSources($this->sources, $spell, 'P54', 'spell') !== []));
        $named = fn (Spell $spell): array => [$spell->person?->entity, $spell->started_year, $spell->source_ref];
        $first = PersonClues::ordered($closed, $named)[0] ?? null;
        $others = array_values(array_filter($closed, fn (Spell $spell): bool => $spell->person_id !== $first?->person_id));
        $top = PersonClues::ordered($others, $named, most: true)[0] ?? null;

        return [
            'first_player' => $first === null ? null : $this->playerClue(1, $first),
            'top_player' => $top === null ? null : $this->playerClue(8, $top),
        ];
    }

    private function playerClue(int $rank, Spell $spell): Clue
    {
        return new Clue(
            'player',
            $rank,
            "{$spell->person?->entity?->name} played for them ".PersonClues::years($spell),
            $spell->person?->entity->sitelinks ?? 0,
            PersonClues::rowSources($this->sources, $spell, 'P54', 'spell'),
            [],
            "player:{$spell->person?->entity?->wikidata_qid}",
        );
    }

    /**
     * The finals and semi-finals of the least known editions.
     *
     * @param  list<EditionTeam>  $stages
     * @return list<Clue>
     */
    private function stageClues(array $stages, ?int $asOfYear): array
    {
        $reached = array_values(array_filter($stages, fn (EditionTeam $row): bool => $row->edition?->entity?->wikidata_qid !== null
            && $row->edition->competition?->entity?->wikidata_qid !== null
            && PersonClues::ended($row->edition, $asOfYear)
            && PersonClues::rowSources($this->sources, $row, 'P1923', 'team') !== []));
        $reached = PersonClues::ordered($reached, fn (EditionTeam $row): array => [$row->edition?->entity, $row->edition?->first_year, $row->source_ref]);
        $clues = [];

        foreach (array_slice($reached, 0, self::STAGES) as $row) {
            if ($row->edition !== null) {
                $stage = $row->stage === Stage::Final ? 'final' : 'semi-finals';
                $clues[] = new Clue(
                    'stage',
                    3,
                    "Reached the $stage of the ".PersonClues::editionName($row->edition),
                    $row->edition->entity->sitelinks ?? 0,
                    PersonClues::rowSources($this->sources, $row, 'P1923', 'team'),
                    [(string) $row->edition->competition?->entity?->wikidata_qid],
                    "edition:{$row->edition->entity->wikidata_qid}",
                );
            }
        }

        return $clues;
    }

    /**
     * The titles of the least known editions.
     *
     * @param  list<Honour>  $honours
     * @return list<Clue>
     */
    private function honourClues(array $honours, ?int $asOfYear): array
    {
        $titles = array_values(array_filter($honours, fn (Honour $honour): bool => $honour->edition?->entity?->wikidata_qid !== null
            && $honour->edition->competition?->entity?->wikidata_qid !== null
            && PersonClues::ended($honour->edition, $asOfYear)
            && PersonClues::rowSources($this->sources, $honour, 'P1346', 'winner') !== []));
        $titles = PersonClues::ordered($titles, fn (Honour $honour): array => [$honour->edition?->entity, $honour->edition?->first_year, $honour->source_ref]);
        $clues = [];

        foreach (array_slice($titles, 0, self::HONOURS) as $honour) {
            if ($honour->edition !== null) {
                $clues[] = new Clue(
                    'honour',
                    4,
                    'Won the '.PersonClues::editionName($honour->edition),
                    $honour->edition->entity->sitelinks ?? 0,
                    PersonClues::rowSources($this->sources, $honour, 'P1346', 'winner'),
                    [(string) $honour->edition->competition?->entity?->wikidata_qid],
                    "edition:{$honour->edition->entity->wikidata_qid}",
                );
            }
        }

        return $clues;
    }

    /**
     * The best known current home stadium. The catalogue sync stores no reference with a club's stadiums: such a row
     * is cited with the club's page, whose home venues (P115) it comes from.
     *
     * @param  list<ClubStadium>  $homes  without an end
     */
    private function stadiumClue(string $club, array $homes): ?Clue
    {
        $disputed = array_map(
            fn (ClubStadium $home): int => $home->stadium_id,
            array_filter($homes, fn (ClubStadium $home): bool => $home->confirmation === Confirmation::Conflicting),
        );
        $sources = fn (ClubStadium $home): array => $home->source === null
            ? [$this->sources::forColumn($club, 'P115')]
            : PersonClues::rowSources($this->sources, $home, 'P115', 'stadium');
        $current = array_values(array_filter($homes, fn (ClubStadium $home): bool => ! in_array($home->stadium_id, $disputed, true)
            && $home->stadium?->entity?->wikidata_qid !== null
            && $sources($home) !== []));
        $home = PersonClues::ordered(
            $current,
            fn (ClubStadium $home): array => [$home->stadium?->entity, $home->from_year, $home->source_ref],
            most: true,
        )[0] ?? null;
        $stadium = $home?->stadium?->entity;

        if ($home === null || $stadium === null) {
            return null;
        }

        return new Clue(
            'stadium', 7, "Plays its home games at {$stadium->name}", $stadium->sitelinks ?? 0, $sources($home), [(string) $stadium->wikidata_qid],
            "stadium:{$stadium->wikidata_qid}",
        );
    }
}
