<?php

namespace App\Content;

use App\Catalogue\CatalogueSnapshot;
use App\Content\Wikidata\WikidataClient;
use App\Enums\CompetitionType;
use App\Enums\EntityKind;
use App\Enums\Game;
use App\Enums\PuzzleCategory;
use App\Enums\ScopeKind;
use App\Models\Entity;
use App\Puzzles\AssociationsSchema;
use App\Puzzles\PuzzleSchema;
use App\Puzzles\QuickfireSchema;
use App\Support\TextNormalizer;
use Carbon\CarbonImmutable;
use JsonException;

/**
 * The content pack (database/content, format in its README.md): seven JSON files (FILES), the optional generated
 * Quickfire file (GENERATED) and the optional generated Associations file (GENERATED_FILES), each one top-level array.
 * load() reads them and checks everything in one pass, so errors() lists every problem of the pack at once;
 * warnings() are reported but don't stop a sync. drafts/ is never read. checkDatabase() adds the errors that depend on
 * what is stored; content:sync, ContentPackSeeder, GeneratedContentSeeder (through ContentSync) and ContentSync::run()
 * call it before a sync.
 *
 * A generated Associations item differs from a hand-written one: a column needs 1 source (a catalogue ref, not held to
 * content.primary_domains) and carries the name of its answer, and its answers and tags are QIDs of the catalogue, not
 * necessarily of entities.json. It has no context.
 */
final class ContentPack
{
    public const array FILES = ['entities', 'quickfire', 'connections', 'step_by_step', 'associations', 'words', 'scopes'];

    /** The Quickfire file content:generate-quickfire writes; a pack directory without it is valid. */
    public const string GENERATED = 'quickfire-generated';

    /**
     * The generated Associations files a command writes and their game; a pack may lack them. Unlike GENERATED they are
     * synced after the catalogue (ContentSync::runGenerated()), because their answers and tags are catalogue entities.
     */
    public const array GENERATED_FILES = ['associations-generated' => Game::Associations];

    /** Alias types a pack may give; the name alias comes from the entity's name. */
    public const array ALIAS_TYPES = ['nickname', 'short', 'spelling', 'former'];

    /**
     * Wikidata classes an entity of each kind is an instance of (P31, directly or through subclass of, P279), any
     * one of them. Checked against Wikidata on 2026-11-28.
     */
    public const array INSTANCE_OF = [
        'person' => ['Q5' => 'human'],
        'club' => ['Q476028' => 'association football club'],
        'nation' => ['Q6256' => 'country', 'Q6979593' => 'national association football team'],
        'stadium' => ['Q483110' => 'stadium'],
        'competition' => ['Q13406554' => 'sports competition', 'Q618779' => 'award'],
    ];

    private const string KEY = '/^[a-z0-9]+(-[a-z0-9]+)*$/';

    private const string QID = '/^Q[1-9][0-9]*$/';

    /** Every key of the generated Quickfire file starts with it, and no key of quickfire.json does. */
    private const string GENERATED_PREFIX = 'gen-';

    /** Keys of the generated Step by Step puzzles (<kind>-q<QID number>), which no hand-written item may use. */
    private const string GENERATED_KEY = '/^(player|club|nation|stadium|competition)-q[1-9][0-9]*$/';

    /** The difficulty of a Quickfire, Step by Step or Associations item: easy, medium, hard. */
    private const array DIFFICULTIES = [1, 2, 3];

    /** Most sources of a hand-written Quickfire item that cites only English Wikipedia revision permalinks. */
    private const int WIKIPEDIA_ONLY_MAX = 2;

    /** Longest scope slug (scopes.slug). */
    private const int SLUG_MAX = 60;

    /** Range of a scope's from_year and to_year. */
    private const int YEAR_MIN = 1000;

    private const int YEAR_MAX = 9999;

    /**
     * Kinds entities.json refuses, with the reason: their child rows need columns the pack format does not carry.
     * They come from the catalogue snapshot.
     */
    private const array REFUSED_KINDS = [
        'edition' => 'an edition needs a competition and a season, which the pack format does not carry',
        'national_team' => 'national_teams.gender has no value in the pack format',
    ];

    /** Entities per Wikidata query of checkQids(). */
    private const int QID_CHUNK = 50;

    /** @var list<string> */
    private array $errors = [];

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<string, list<mixed>> decoded files by name */
    private array $files = [];

    /** @var array<string, array<string, mixed>> the first entity with each valid qid */
    private array $entities = [];

    /** @var array<string, true> files that are missing or not one top-level array, by name */
    private array $unreadable = [];

    /** @var array<string, string> norm() of an Associations clue A1 => the item that has it, e.g. associations.json "key" */
    private array $firstClues = [];

    private function __construct() {}

    public static function load(string $dir): self
    {
        $pack = new self;
        $dir = mb_rtrim($dir, '/');
        foreach (self::FILES as $name) {
            $pack->files[$name] = $pack->read("$dir/$name.json", $name);
        }
        $generated = "$dir/".self::GENERATED.'.json';
        $pack->files[self::GENERATED] = is_file($generated) ? $pack->read($generated, self::GENERATED) : [];
        foreach (array_keys(self::GENERATED_FILES) as $name) {
            $path = "$dir/$name.json";
            if (is_file($path)) {
                $pack->files[$name] = $pack->read($path, $name);
            }
        }

        $pack->checkEntities();
        $pack->checkQuickfire();
        $pack->checkConnections();
        $pack->checkStepByStep();
        $pack->checkAssociationItems('associations', false);
        foreach (array_keys(self::GENERATED_FILES) as $name) {
            if ($pack->hasGenerated($name)) {
                $pack->checkAssociationItems($name, true);
            }
        }
        $pack->checkWords();
        $pack->checkScopes();
        $pack->checkMinimums();

        return $pack;
    }

    /**
     * True for 1 or 2 sources that are all English Wikipedia revision permalinks
     * (https://en.wikipedia.org/w/index.php?title=<Article>&oldid=<digits>); a plain page does not qualify.
     */
    public static function isWikipediaOnly(mixed $sources): bool
    {
        if (! is_array($sources) || ! array_is_list($sources) || $sources === [] || count($sources) > self::WIKIPEDIA_ONLY_MAX) {
            return false;
        }

        foreach ($sources as $source) {
            $url = is_array($source) ? ($source['url'] ?? null) : null;
            $parts = is_string($url) ? parse_url($url) : false;
            if ($parts === false || ($parts['scheme'] ?? null) !== 'https' || ($parts['host'] ?? null) !== 'en.wikipedia.org'
                || ($parts['path'] ?? null) !== '/w/index.php' || isset($parts['fragment']) || ! isset($parts['query'])) {
                return false;
            }
            parse_str($parts['query'], $query);
            $title = $query['title'] ?? null;
            $oldid = $query['oldid'] ?? null;
            if (! is_string($title) || mb_trim($title) === '' || ! is_string($oldid) || preg_match('/^[1-9][0-9]*$/', $oldid) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    public function errors(): array
    {
        return array_values(array_unique($this->errors));
    }

    /**
     * @return list<string>
     */
    public function warnings(): array
    {
        return array_values(array_unique($this->warnings));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function entities(): array
    {
        return $this->items('entities');
    }

    /**
     * The hand-written questions, then the generated ones.
     *
     * @return list<array<string, mixed>>
     */
    public function quickfire(): array
    {
        return [...$this->items('quickfire'), ...$this->items(self::GENERATED)];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function connections(): array
    {
        return $this->items('connections');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function stepByStep(): array
    {
        return $this->items('step_by_step');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function associations(): array
    {
        return $this->items('associations');
    }

    /** Whether the pack has the generated file $file (a key of GENERATED_FILES). */
    public function hasGenerated(string $file): bool
    {
        return isset(self::GENERATED_FILES[$file], $this->files[$file]);
    }

    /**
     * The items of a generated file, none when the pack lacks it.
     *
     * @return list<array<string, mixed>>
     */
    public function generated(string $file): array
    {
        return $this->hasGenerated($file) ? $this->items($file) : [];
    }

    /**
     * @return list<string>
     */
    public function words(): array
    {
        return array_values(array_filter($this->files['words'], is_string(...)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function scopes(): array
    {
        return $this->items('scopes');
    }

    /**
     * Compares the entities with the ones stored: a QID stored with another kind is an error, because a synced
     * entity keeps its kind (EntityWriter::syncByQid() refuses the change, which would stop the sync half way).
     */
    public function checkDatabase(): void
    {
        if ($this->entities === []) {
            return;
        }

        foreach (Entity::query()->whereIn('wikidata_qid', array_keys($this->entities))->get(['wikidata_qid', 'kind']) as $stored) {
            $qid = (string) $stored->wikidata_qid;
            $kind = EntityKind::tryFrom(is_string($this->entities[$qid]['kind'] ?? null) ? $this->entities[$qid]['kind'] : '');
            if ($kind !== null && $kind !== $stored->kind) {
                $this->error('entities', "\"$qid\" ({$this->nameOf($qid)}) is a {$stored->kind->value} in the database, not a {$kind->value} (a synced entity keeps its kind)");
            }
        }
    }

    /**
     * Compares every entity with Wikidata: its name or one of its aliases must equal the English label or an
     * English Wikidata alias (after norm()), and it must be an instance of a class of its kind (INSTANCE_OF). A
     * difference is a warning, and so is a QID Wikidata redirects to another item (merged items); the redirect
     * target's label and class are the ones compared.
     */
    public function checkQids(WikidataClient $client): void
    {
        if ($this->entities === []) {
            return;
        }

        $found = $client->entities(array_keys($this->entities));
        /** @var array<string, string> $onWikidata the QID Wikidata keeps each pack QID's item under */
        $onWikidata = [];
        foreach ($this->entities as $qid => $entity) {
            $name = $this->nameOf($qid);
            $item = $found[$qid] ?? null;
            if (! is_array($item) || array_key_exists('missing', $item)) {
                $this->warnings[] = "entities.json: \"$qid\" ($name) is not on Wikidata";

                continue;
            }

            // wbgetentities answers a redirected id under the id asked for, with redirects: {from, to}.
            $target = $item['redirects']['to'] ?? null;
            if (is_string($target) && $target !== $qid && preg_match(self::QID, $target) === 1) {
                $this->warnings[] = "entities.json: \"$qid\" ($name) redirects to \"$target\" on Wikidata; use \"$target\"";
                $onWikidata[$qid] = $target;
            } else {
                $onWikidata[$qid] = $qid;
            }

            $label = $item['labels']['en']['value'] ?? null;
            if (! is_string($label)) {
                $this->warnings[] = "entities.json: \"$qid\" ($name) has no English label on Wikidata";
            } elseif (array_intersect($this->wikidataNames($label, $item), $this->acceptedNames($entity)) === []) {
                $this->warnings[] = "entities.json: \"$qid\" ($name) is labelled \"$label\" on Wikidata";
            }
        }

        foreach (array_chunk($onWikidata, self::QID_CHUNK, true) as $qids) {
            $pairs = [];
            foreach ($qids as $qid => $item) {
                foreach (array_keys($this->classesOf($qid)) as $class) {
                    $pairs[] = "(wd:$item wd:$class)";
                }
            }
            if ($pairs === []) {
                continue;
            }

            $matching = [];
            $query = 'SELECT DISTINCT ?item WHERE { VALUES (?item ?class) { '.implode(' ', $pairs).' } ?item wdt:P31/wdt:P279* ?class . }';
            foreach ($client->sparql($query) as $binding) {
                $uri = $binding['item']['value'] ?? null;
                if (is_string($uri)) {
                    $matching[] = mb_substr($uri, (int) mb_strrpos($uri, '/') + 1);
                }
            }

            foreach ($qids as $qid => $item) {
                $classes = $this->classesOf($qid);
                if ($classes !== [] && ! in_array($item, $matching, true)) {
                    $names = implode(' or ', array_map(fn (string $class, string $label) => "$label ($class)", array_keys($classes), $classes));
                    $this->warnings[] = "entities.json: \"$qid\" ({$this->nameOf($qid)}) is not an instance of $names on Wikidata";
                }
            }
        }
    }

    /** A YYYY-MM-DD string as a date, null when it is not one. */
    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $value) ?: null;
    }

    /**
     * @return list<mixed>
     */
    private function read(string $path, string $name): array
    {
        if (! is_file($path)) {
            $this->errors[] = "$name.json: missing";
            $this->unreadable[$name] = true;

            return [];
        }

        try {
            $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->errors[] = "$name.json: not valid JSON ({$e->getMessage()})";
            $this->unreadable[$name] = true;

            return [];
        }
        if (! is_array($data) || ! array_is_list($data)) {
            $this->errors[] = "$name.json: must be one top-level array";
            $this->unreadable[$name] = true;

            return [];
        }

        return $data;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function items(string $name): array
    {
        return array_values(array_filter($this->files[$name], is_array(...)));
    }

    private function checkEntities(): void
    {
        foreach ($this->files['entities'] as $i => $entity) {
            if (! is_array($entity)) {
                $this->error('entities', 'item '.($i + 1).' is not an object');

                continue;
            }

            $qid = $entity['qid'] ?? null;
            if (! is_string($qid) || preg_match(self::QID, $qid) !== 1) {
                $this->error('entities', 'item '.($i + 1).' has an invalid qid '.$this->show($qid));
                $label = 'item '.($i + 1);
            } elseif (isset($this->entities[$qid])) {
                $this->error('entities', "duplicate qid \"$qid\"");
                $label = "\"$qid\"";
            } else {
                $this->entities[$qid] = $entity;
                $label = "\"$qid\"";
            }

            $kind = $entity['kind'] ?? null;
            if (! is_string($kind) || EntityKind::tryFrom($kind) === null) {
                $this->error('entities', "$label has unknown kind ".$this->show($kind));
            } elseif (isset(self::REFUSED_KINDS[$kind])) {
                // Their child rows have NOT NULL columns the pack can't fill; syncing one would fail in the middle.
                $this->error('entities', "$label has kind \"$kind\", which the pack cannot hold (".self::REFUSED_KINDS[$kind].')');
            } else {
                $this->checkCompetitionType($label, $kind, $entity);
            }
            $name = $entity['name'] ?? null;
            if (! $this->isText($name, 150)) {
                $this->error('entities', "$label needs a name of at most 150 characters");
            } else {
                $this->checkNormLength($label, 'name', $name);
            }

            $aliases = $entity['aliases'] ?? [];
            if (! is_array($aliases) || ! array_is_list($aliases)) {
                $this->error('entities', "$label aliases must be a list");

                continue;
            }
            foreach ($aliases as $alias) {
                $text = is_array($alias) ? ($alias['alias'] ?? null) : null;
                if (! $this->isText($text, 150)) {
                    $this->error('entities', "$label has an alias that is not text of at most 150 characters");

                    continue;
                }
                $this->checkNormLength($label, 'alias', $text);
                $type = $alias['type'] ?? null;
                if (! in_array($type, self::ALIAS_TYPES, true)) {
                    $this->error('entities', "$label alias \"$text\" has unknown type ".$this->show($type));
                }
            }
        }
    }

    /**
     * norm() can lengthen a text (ß to ss, æ to ae, љ to lj), and entity_aliases.alias_norm holds
     * CatalogueSnapshot::NAME_NORM_MAX characters: EntityWriter refuses a longer one, so the pack does first.
     */
    private function checkNormLength(string $label, string $field, string $text): void
    {
        $length = mb_strlen(TextNormalizer::norm($text));
        if ($length > CatalogueSnapshot::NAME_NORM_MAX) {
            $this->error('entities', "$label $field \"$text\" is $length characters long after TextNormalizer::norm(), more than ".CatalogueSnapshot::NAME_NORM_MAX.' (entity_aliases.alias_norm)');
        }
    }

    /**
     * The hand-written and the generated questions: one set of keys and of questions across the two files, and a
     * problem is reported on the file of the (later) item.
     */
    private function checkQuickfire(): void
    {
        $keys = [];
        /** @var array<string, string> $questions label of the first item that asks each question, by its norm() */
        $questions = [];
        foreach (['quickfire', self::GENERATED] as $file) {
            foreach ($this->puzzles($file, $keys) as [$label, $item]) {
                $this->checkKeyPrefix($file, $label, $item['key'] ?? null);

                $question = $item['question'] ?? null;
                if (! $this->isText($question, 255)) {
                    $this->error($file, "$label needs a question of at most 255 characters");
                } else {
                    $norm = TextNormalizer::norm($question);
                    if (isset($questions[$norm])) {
                        $this->error($file, "$label asks the same question as {$questions[$norm]}");
                    }
                    $questions[$norm] ??= $label;
                }

                $options = $item['options'] ?? null;
                if (! $this->isTextList($options, QuickfireSchema::OPTIONS)) {
                    $this->error($file, "$label needs exactly ".QuickfireSchema::OPTIONS.' options');
                } elseif (count(array_unique($options)) !== count($options)) {
                    $this->error($file, "$label has the same option twice");
                }

                $answer = $item['answer'] ?? null;
                if (! is_string($answer)) {
                    $this->error($file, "$label needs an answer");
                } elseif (is_array($options)) {
                    $matches = count(array_filter($options, fn (mixed $o) => is_string($o) && TextNormalizer::norm($o) === TextNormalizer::norm($answer)));
                    if ($matches === 0) {
                        $this->error($file, "$label answer \"$answer\" matches no option");
                    } elseif ($matches > 1) {
                        $this->error($file, "$label answer \"$answer\" matches $matches options");
                    }
                }

                $this->checkDifficulty($file, $label, $item['difficulty'] ?? null);
                $this->checkTags($file, $label, $item['tags'] ?? null);
                // Owner decision 2026-12-06: Wikipedia-only items need 1 or 2 revision permalinks, no primary source.
                $wikipediaOnly = $file === 'quickfire' && self::isWikipediaOnly($item['sources'] ?? null);
                $this->checkSources($file, $label, $item['sources'] ?? null, $wikipediaOnly ? 1 : 2, ! $wikipediaOnly);
                $this->checkContext($file, $label, $item);
            }
        }
    }

    private function checkKeyPrefix(string $file, string $label, mixed $key): void
    {
        if (! is_string($key)) {
            return;
        }

        $prefixed = str_starts_with($key, self::GENERATED_PREFIX);
        if ($file === self::GENERATED && ! $prefixed) {
            $this->error($file, "$label needs a key starting with \"".self::GENERATED_PREFIX.'"');
        } elseif ($file !== self::GENERATED && $prefixed) {
            $this->error($file, "$label uses the prefix \"".self::GENERATED_PREFIX.'", kept for '.self::GENERATED.'.json');
        }
    }

    private function checkDifficulty(string $file, string $label, mixed $difficulty): void
    {
        if ($difficulty === null) {
            $this->error($file, "$label needs a difficulty");
        } elseif (! in_array($difficulty, self::DIFFICULTIES, true)) {
            $this->error($file, "$label difficulty must be 1, 2 or 3");
        }
    }

    /**
     * The tags of a Quickfire, Step by Step or Associations item: Wikidata QIDs, checked for their format only. A tag
     * may name an entity of the catalogue snapshot, which is never read here.
     */
    private function checkTags(string $file, string $label, mixed $tags): void
    {
        if (! is_array($tags) || ! array_is_list($tags) || $tags === []) {
            $this->error($file, "$label needs tags");

            return;
        }

        $seen = [];
        foreach ($tags as $tag) {
            if (! is_string($tag) || preg_match(self::QID, $tag) !== 1) {
                $this->error($file, "$label tag ".$this->show($tag).' is not a QID');

                continue;
            }
            if (isset($seen[$tag])) {
                $this->error($file, "$label has the tag \"$tag\" twice");
            }
            $seen[$tag] = true;
        }
    }

    private function checkConnections(): void
    {
        $pairs = (int) config('game.connections.pairs');
        foreach ($this->puzzles('connections') as [$label, $item]) {
            if (! $this->isText($item['title'] ?? null, 150)) {
                $this->error('connections', "$label needs a title of at most 150 characters");
            }

            $category = $item['category'] ?? null;
            if (! is_string($category) || PuzzleCategory::tryFrom($category) === null) {
                $this->error('connections', "$label needs a category: one of ".implode(', ', array_column(PuzzleCategory::cases(), 'value')));
            }

            $list = $item['pairs'] ?? null;
            if (! is_array($list) || ! array_is_list($list) || count($list) !== $pairs) {
                $this->error('connections', "$label needs exactly $pairs pairs");
            }

            $rights = [];
            foreach (is_array($list) ? array_values($list) : [] as $i => $pair) {
                $where = "$label pair ".($i + 1);
                if (! is_array($pair)) {
                    $this->error('connections', "$where is not an object");

                    continue;
                }
                $this->checkQidRef('connections', $label, $pair['left'] ?? null, "$where left");
                $right = $this->checkQidRef('connections', $label, $pair['right'] ?? null, "$where right");
                if ($right !== null) {
                    $norm = TextNormalizer::norm($this->nameOf($right));
                    if (isset($rights[$norm])) {
                        $this->error('connections', "$where right \"{$this->nameOf($right)}\" is the same as pair {$rights[$norm]} after normalising");
                    }
                    $rights[$norm] ??= $i + 1;
                }
                $this->checkSources('connections', $where, $pair['sources'] ?? null);
            }
            $this->checkContext('connections', $label, $item);
        }
    }

    private function checkStepByStep(): void
    {
        $steps = count((array) config('game.points.steps'));
        foreach ($this->puzzles('step_by_step') as [$label, $item]) {
            $key = $item['key'] ?? null;
            if (is_string($key) && preg_match(self::GENERATED_KEY, $key) === 1) {
                $this->error('step_by_step', "$label uses a key reserved for generated puzzles");
            }
            $answer = $this->checkQidRef('step_by_step', $label, $item['answer'] ?? null, "$label answer");
            $this->checkDifficulty('step_by_step', $label, $item['difficulty'] ?? null);
            $this->checkTags('step_by_step', $label, $item['tags'] ?? null);
            if ($answer !== null && is_array($item['tags'] ?? null) && $item['tags'] !== [] && ! in_array($answer, $item['tags'], true)) {
                $this->error('step_by_step', "$label tags must include the answer \"$answer\"");
            }
            $this->checkContext('step_by_step', $label, $item);
            $this->checkTextList('step_by_step', "$label extra_aliases", $item['extra_aliases'] ?? []);

            $list = $item['steps'] ?? null;
            if (! is_array($list) || ! array_is_list($list) || count($list) !== $steps) {
                $this->error('step_by_step', "$label needs exactly $steps steps");
            }
            foreach (is_array($list) ? array_values($list) : [] as $i => $step) {
                $where = "$label step ".($i + 1);
                if (! is_array($step) || ! $this->isText($step['text'] ?? null)) {
                    $this->error('step_by_step', "$where needs a text");

                    continue;
                }
                $this->checkSources('step_by_step', $where, $step['sources'] ?? null);
            }
            $this->checkDistinctSteps($label, is_array($list) ? array_values($list) : []);
        }
    }

    /**
     * No two clues of an item read the same after TextNormalizer::norm(); only the first such pair is named.
     *
     * @param  list<mixed>  $steps
     */
    private function checkDistinctSteps(string $label, array $steps): void
    {
        $seen = [];
        foreach ($steps as $i => $step) {
            $text = is_array($step) ? ($step['text'] ?? null) : null;
            if (! $this->isText($text)) {
                continue;
            }
            $norm = TextNormalizer::norm($text);
            if (isset($seen[$norm])) {
                $this->error('step_by_step', "$label steps {$seen[$norm]} and ".($i + 1).' are the same after normalising');

                return;
            }
            $seen[$norm] = $i + 1;
        }
    }

    /**
     * The items of an Associations file, hand-written or generated: the class comment says how they differ. Clue A1
     * (the first clue of column A) is unique across the files.
     */
    private function checkAssociationItems(string $file, bool $generated): void
    {
        $keys = AssociationsSchema::KEYS;
        $handWritten = $generated ? array_flip(array_filter(array_column($this->items('associations'), 'key'), is_string(...))) : [];
        // The generated facts_as_of is the catalogue's: its age is no reviewer's task.
        $taken = [];
        foreach ($this->puzzles($file, $taken, ! $generated) as [$label, $item]) {
            if (! $generated) {
                $this->checkContext($file, $label, $item);
            } else {
                if (array_key_exists('context', $item)) {
                    $this->error($file, "$label: a generated item has no context");
                }
                if (is_string($item['key'] ?? null) && isset($handWritten[$item['key']])) {
                    $this->error($file, "$label is also a key in associations.json");
                }
            }
            $this->checkDifficulty($file, $label, $item['difficulty'] ?? null);
            $this->checkTags($file, $label, $item['tags'] ?? null);
            if (! $generated && is_array($item['tags'] ?? null)) {
                // A hand-written item names pack entities only; a generated one names any entity of the catalogue.
                foreach (array_values($item['tags']) as $i => $tag) {
                    if (is_string($tag) && preg_match(self::QID, $tag) === 1) {
                        $this->checkQidRef($file, $label, $tag, "$label tag ".($i + 1));
                    }
                }
            }

            $columns = $item['columns'] ?? null;
            if (! is_array($columns) || ! array_is_list($columns) || count($columns) !== count($keys)) {
                $this->error($file, "$label needs exactly ".count($keys).' columns');
            }
            foreach (is_array($columns) ? array_values($columns) : [] as $i => $column) {
                $where = "$label column ".($keys[$i] ?? $i + 1);
                if (! is_array($column)) {
                    $this->error($file, "$where is not an object");

                    continue;
                }
                if (! $this->isTextList($column['clues'] ?? null, AssociationsSchema::CLUES)) {
                    $this->error($file, "$where needs exactly ".AssociationsSchema::CLUES.' clues');
                }
                if ($i === 0) {
                    $this->checkFirstClue($file, $label, $column['clues'][0] ?? null);
                }
                $answer = $column['answer'] ?? null;
                if (! $generated) {
                    $this->checkQidRef($file, $label, $answer, "$where answer");
                } else {
                    if (! $this->isQid($answer)) {
                        $this->error($file, "$where answer ".$this->show($answer).' is not a QID');
                    }
                    if (! $this->isText($column['name'] ?? null, 150)) {
                        $this->error($file, "$where needs a name of at most 150 characters");
                    }
                }
                $this->checkTextList($file, "$where extra_aliases", $column['extra_aliases'] ?? []);
                $this->checkSources($file, $where, $column['sources'] ?? null, $generated ? 1 : 2, ! $generated);
            }

            $final = $item['final'] ?? null;
            if (! is_array($final) || ! $this->isText($final['text'] ?? null, 255)) {
                $this->error($file, "$label needs a final text of at most 255 characters");

                continue;
            }
            $this->checkTextList($file, "$label final accept", $final['accept'] ?? []);
            $groups = $final['keyword_groups'] ?? [];
            if (! is_array($groups) || ! array_is_list($groups)
                || array_filter($groups, fn (mixed $g) => ! is_array($g) || $g === [] || ! $this->isTextList($g)) !== []) {
                $this->error($file, "$label final keyword_groups must be a list of non-empty lists of text");
            }
        }
    }

    private function checkFirstClue(string $file, string $label, mixed $clue): void
    {
        if (! is_string($clue)) {
            return;
        }

        $norm = TextNormalizer::norm($clue);
        if (isset($this->firstClues[$norm])) {
            $this->error($file, "$label clue A1 \"$clue\" is also clue A1 of {$this->firstClues[$norm]}");
        }
        $this->firstClues[$norm] ??= "$file.json $label";
    }

    private function checkWords(): void
    {
        $seen = [];
        foreach ($this->files['words'] as $i => $word) {
            if (! is_string($word)) {
                $this->error('words', 'item '.($i + 1).' is not a word');

                continue;
            }
            if (TextNormalizer::lexiconWord($word) !== $word) {
                $this->error('words', "\"$word\" is not 2 to 12 letters A to Z");
            }
            if (isset($seen[$word])) {
                $this->error('words', "duplicate word \"$word\"");
            }
            $seen[$word] = true;
        }
    }

    /**
     * The scope definitions: slug, name, kind (ScopeKind) and the anchor entity, whose kind is the scope kind's
     * anchorKind(); an era also has from_year and an optional to_year, the other kinds have neither.
     */
    private function checkScopes(): void
    {
        $slugs = [];
        foreach ($this->files['scopes'] as $i => $scope) {
            if (! is_array($scope)) {
                $this->error('scopes', 'item '.($i + 1).' is not an object');

                continue;
            }

            $slug = $scope['slug'] ?? null;
            if (! is_string($slug) || preg_match(self::KEY, $slug) !== 1 || mb_strlen($slug) > self::SLUG_MAX) {
                $this->error('scopes', 'item '.($i + 1).' has an invalid slug '.$this->show($slug).' (lowercase letters, digits and single hyphens, at most '.self::SLUG_MAX.')');
                $label = 'item '.($i + 1);
            } else {
                if (isset($slugs[$slug])) {
                    $this->error('scopes', "duplicate slug \"$slug\"");
                }
                $slugs[$slug] = true;
                $label = "\"$slug\"";
            }

            if (! $this->isText($scope['name'] ?? null, 150)) {
                $this->error('scopes', "$label needs a name of at most 150 characters");
            }

            $kind = ScopeKind::tryFrom(is_string($scope['kind'] ?? null) ? $scope['kind'] : '');
            if ($kind === null) {
                $this->error('scopes', "$label has unknown kind ".$this->show($scope['kind'] ?? null));
            }

            $anchor = $this->checkQidRef('scopes', $label, $scope['entity'] ?? null, "$label entity");
            $anchorKind = $anchor === null ? null : $this->entities[$anchor]['kind'] ?? null;
            if ($kind !== null && $anchor !== null && $anchorKind !== $kind->anchorKind()->value) {
                $this->error('scopes', "$label entity \"$anchor\" is a ".(is_string($anchorKind) ? $anchorKind : $this->show($anchorKind))
                    ."; a scope of kind {$kind->value} is anchored on a {$kind->anchorKind()->value}");
            }

            $hasYears = array_key_exists('from_year', $scope) || array_key_exists('to_year', $scope);
            if ($kind === ScopeKind::Era) {
                $from = $scope['from_year'] ?? null;
                $to = $scope['to_year'] ?? null;
                if (! $this->isYear($from)) {
                    $this->error('scopes', "$label needs a from_year (a year from ".self::YEAR_MIN.' to '.self::YEAR_MAX.')');
                } elseif ($to !== null && (! $this->isYear($to) || $to < $from)) {
                    $this->error('scopes', "$label to_year must be a year from from_year ($from) to ".self::YEAR_MAX);
                }
            } elseif ($kind !== null && $hasYears) {
                $this->error('scopes', "$label takes no from_year or to_year (only an era does)");
            }
        }
    }

    /**
     * Enough content for every round of a game: the sync retires what leaves the pack, so a pack with less would
     * make every new game fail (NoContentException). A file that could not be read has its own error already.
     */
    private function checkMinimums(): void
    {
        $questions = (int) config('game.quickfire.questions');
        $count = count($this->quickfire());
        if (! isset($this->unreadable['quickfire']) && ! isset($this->unreadable[self::GENERATED]) && $count < $questions) {
            $this->error('quickfire', "has $count questions, a Quickfire round needs at least $questions");
        }

        foreach (['connections', 'step_by_step', 'associations'] as $file) {
            if (! isset($this->unreadable[$file]) && $this->items($file) === []) {
                $this->error($file, 'has no puzzles, its round needs at least 1');
            }
        }

        $min = (int) config('game.longest_word.seed_min_length');
        $max = (int) config('game.longest_word.seed_max_length');
        $seeds = array_filter($this->words(), fn (string $word) => TextNormalizer::lexiconWord($word) === $word
            && mb_strlen($word) >= $min && mb_strlen($word) <= $max);
        if (! isset($this->unreadable['words']) && $seeds === []) {
            $this->error('words', "has no word of $min to $max letters, a Longest Word round needs one to draw its letters from");
        }
    }

    /**
     * The puzzle file's objects with a label for messages ("key", or item n when the key is unusable), after
     * checking the key and facts_as_of; with $warnStale an old facts_as_of is a warning.
     *
     * @param  array<string, true>  $keys  the keys already taken, which those of the file are added to
     * @return list<array{string, array<string, mixed>}>
     */
    private function puzzles(string $file, array &$keys = [], bool $warnStale = true): array
    {
        $puzzles = [];
        $staleAfter = (int) config('content.stale_after_days');
        foreach ($this->files[$file] as $i => $item) {
            if (! is_array($item)) {
                $this->error($file, 'item '.($i + 1).' is not an object');

                continue;
            }

            $key = $item['key'] ?? null;
            if (! is_string($key) || preg_match(self::KEY, $key) !== 1 || mb_strlen($key) > 150) {
                $this->error($file, 'item '.($i + 1).' has an invalid key '.$this->show($key).' (lowercase letters, digits and single hyphens, at most 150)');
                $label = 'item '.($i + 1);
            } else {
                if (isset($keys[$key])) {
                    $this->error($file, "duplicate key \"$key\"");
                }
                $keys[$key] = true;
                $label = "\"$key\"";
            }

            $factsAsOf = $item['facts_as_of'] ?? null;
            if ($factsAsOf !== null) {
                $date = self::date($factsAsOf);
                if ($date === null) {
                    $this->error($file, "$label facts_as_of ".$this->show($factsAsOf).' is not a YYYY-MM-DD date');
                } elseif ($warnStale && $date->lt(CarbonImmutable::today()->subDays($staleAfter))) {
                    $this->warnings[] = "$file.json: $label facts_as_of {$date->format('Y-m-d')} is older than $staleAfter days";
                }
            }

            $puzzles[] = [$label, $item];
        }

        return $puzzles;
    }

    /** Checks a QID reference; returns the QID when it is in entities.json. */
    private function checkQidRef(string $file, string $label, mixed $qid, string $where): ?string
    {
        if (! is_string($qid) || $qid === '') {
            $this->error($file, "$where needs a qid");

            return null;
        }
        if (! isset($this->entities[$qid])) {
            $this->error($file, "$label uses unknown qid \"$qid\"");

            return null;
        }

        return $qid;
    }

    /**
     * The optional context of a puzzle: a QID in entities.json of a kind in PuzzleSchema::CONTEXT_KINDS. Null is
     * the same as no context.
     *
     * @param  array<string, mixed>  $item
     */
    private function checkContext(string $file, string $label, array $item): void
    {
        if (($item['context'] ?? null) === null) {
            return;
        }

        $qid = $this->checkQidRef($file, $label, $item['context'], "$label context");
        if ($qid === null) {
            return;
        }
        $kind = $this->entities[$qid]['kind'] ?? null;
        if (! in_array(EntityKind::tryFrom(is_string($kind) ? $kind : ''), PuzzleSchema::CONTEXT_KINDS, true)) {
            $this->error($file, "$label context \"$qid\" is a ".(is_string($kind) ? $kind : $this->show($kind))
                .'; a context is a competition, edition, club or national team');
        }
    }

    /**
     * A competition needs a type (CompetitionType, competitions.type is NOT NULL); no other kind takes one.
     *
     * @param  array<string, mixed>  $entity
     */
    private function checkCompetitionType(string $label, string $kind, array $entity): void
    {
        $values = array_map(fn (CompetitionType $t) => $t->value, CompetitionType::cases());
        $types = implode(', ', array_slice($values, 0, -1)).' or '.end($values);
        $type = $entity['type'] ?? null;
        if ($kind !== EntityKind::Competition->value) {
            if (array_key_exists('type', $entity)) {
                $this->error('entities', "$label has a type, which only a competition takes");
            }
        } elseif ($type === null) {
            $this->error('entities', "$label is a competition and needs a type ($types)");
        } elseif (! is_string($type) || CompetitionType::tryFrom($type) === null) {
            $this->error('entities', "$label has unknown type ".$this->show($type)." ($types)");
        }
    }

    /**
     * @phpstan-assert-if-true string $value
     */
    private function isQid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::QID, $value) === 1;
    }

    /**
     * @phpstan-assert-if-true int $value
     */
    private function isYear(mixed $value): bool
    {
        return is_int($value) && $value >= self::YEAR_MIN && $value <= self::YEAR_MAX;
    }

    /**
     * At least $min sources, each with an https url; with $primary, one of them on a domain of content.primary_domains
     * when that list is not empty (a generated item cites the catalogue's sources, which are not held to it).
     */
    private function checkSources(string $file, string $where, mixed $sources, int $min = 2, bool $primary = true): void
    {
        $sources = is_array($sources) && array_is_list($sources) ? $sources : [];
        if (count($sources) < $min) {
            $this->error($file, "$where needs at least $min ".($min === 1 ? 'source' : 'sources').', has '.count($sources));
        }

        $hosts = [];
        foreach ($sources as $i => $source) {
            $source = is_array($source) ? $source : [];
            $url = $source['url'] ?? null;
            $host = is_string($url) && filter_var($url, FILTER_VALIDATE_URL) !== false && parse_url($url, PHP_URL_SCHEME) === 'https'
                ? parse_url($url, PHP_URL_HOST) : null;
            if (! is_string($host)) {
                $this->error($file, "$where source ".($i + 1).' needs an https url');

                continue;
            }
            if (array_key_exists('note', $source) && ! is_string($source['note'])) {
                $this->error($file, "$where source ".($i + 1).' note must be text');
            }
            $hosts[] = mb_strtolower($host);
        }

        $domains = $primary ? array_map(mb_strtolower(...), (array) config('content.primary_domains')) : [];
        if ($domains === [] || $hosts === []) {
            return;
        }
        foreach ($hosts as $host) {
            foreach ($domains as $domain) {
                if ($host === $domain || str_ends_with($host, ".$domain")) {
                    return;
                }
            }
        }
        $this->error($file, "$where has no source on a primary domain (".implode(', ', $domains).')');
    }

    private function checkTextList(string $file, string $where, mixed $value): void
    {
        if (! $this->isTextList($value)) {
            $this->error($file, "$where must be a list of text");
        }
    }

    private function isText(mixed $value, ?int $max = null): bool
    {
        return is_string($value) && mb_trim($value) !== '' && ($max === null || mb_strlen($value) <= $max);
    }

    /**
     * @phpstan-assert-if-true list<string> $value
     */
    private function isTextList(mixed $value, ?int $size = null): bool
    {
        return is_array($value) && array_is_list($value) && ($size === null || count($value) === $size)
            && array_filter($value, fn (mixed $v) => ! $this->isText($v)) === [];
    }

    private function nameOf(string $qid): string
    {
        $name = $this->entities[$qid]['name'] ?? null;

        return is_string($name) ? $name : '';
    }

    /**
     * The INSTANCE_OF classes for the entity's kind, none when the kind is unknown.
     *
     * @return array<string, string>
     */
    private function classesOf(string $qid): array
    {
        $kind = $this->entities[$qid]['kind'] ?? null;

        return is_string($kind) ? (self::INSTANCE_OF[$kind] ?? []) : [];
    }

    /**
     * The norm() of a Wikidata item's English label and English aliases (aliases are there only when the request
     * asked for them).
     *
     * @param  array<string, mixed>  $item
     * @return list<string>
     */
    private function wikidataNames(string $label, array $item): array
    {
        $names = [TextNormalizer::norm($label)];
        $aliases = $item['aliases']['en'] ?? [];
        foreach (is_array($aliases) ? $aliases : [] as $alias) {
            if (is_array($alias) && is_string($alias['value'] ?? null)) {
                $names[] = TextNormalizer::norm($alias['value']);
            }
        }

        return $names;
    }

    /**
     * The norm() of an entity's name and aliases.
     *
     * @param  array<string, mixed>  $entity
     * @return list<string>
     */
    private function acceptedNames(array $entity): array
    {
        $names = [TextNormalizer::norm(is_string($entity['name'] ?? null) ? $entity['name'] : '')];
        foreach (is_array($entity['aliases'] ?? null) ? $entity['aliases'] : [] as $alias) {
            if (is_array($alias) && is_string($alias['alias'] ?? null)) {
                $names[] = TextNormalizer::norm($alias['alias']);
            }
        }

        return $names;
    }

    private function show(mixed $value): string
    {
        return is_string($value) ? "\"$value\"" : (string) json_encode($value);
    }

    private function error(string $file, string $message): void
    {
        $this->errors[] = "$file.json: $message";
    }
}
