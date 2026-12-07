<?php

namespace App\Content\Generation;

use App\Enums\EntityKind;
use App\Models\Entity;
use App\Puzzles\StepByStepSchema;
use App\Support\TextNormalizer;
use JsonException;

/**
 * The generated Step by Step puzzles (config content.generated_path, database/content/step-by-step-generated.json):
 * written by content:generate-step-by-step, synced by StepByStepSync, never read by the content pack. load() reads the
 * file and checks its shape in one pass, so errors() lists every problem at once; checkDatabase() adds what depends on
 * the stored catalogue. Format: one JSON list of items {key, kind, answer, name, extra_aliases, difficulty, tags,
 * first: {match, candidates}, steps: [{type, rank, fact, keys, text, sources: [{url, note}]}]}. A step's type names
 * the kind of information (at most config content.step_by_step.max_per_type steps of one type per item, and never a
 * bare type as step 1), its rank the place in the ladder (1 hardest, never descending along the steps), its fact what
 * it states (no fact twice per item), its keys what it names (`place`, `edition:<QID>`, `entity:<QID>`; no key twice
 * per item), and it has exactly one source. `first` is the predicate of step 1 (`match`: a `rule` of
 * FirstClueCounter::RULES that counts the item's kind, and its QID, text and whole number params) and how many
 * entities of the kind it is true of (`candidates`, 1 to config content.step_by_step.first_clue_max_candidates). None
 * of them is stored in a puzzle: the sync reads the texts, the answer, the difficulty and the tags only.
 */
final class StepByStepFile
{
    public const string FILE = 'step-by-step-generated.json';

    /** A key, <kind>-q<QID number> of the answer. */
    private const string KEY = '/^(?<kind>player|club|nation|stadium|competition)-q(?<number>[1-9][0-9]*)$/D';

    private const string QID = '/^Q[1-9][0-9]*$/D';

    /** A step's key: the location, an edition or an entity it names. */
    private const string STEP_KEY = '/^(place|(edition|entity):Q[1-9][0-9]*)$/D';

    /** The difficulties of a Step by Step puzzle: easy, medium, hard. */
    private const array DIFFICULTIES = [1, 2, 3];

    /** The entity kind of the answer, by the item's kind. */
    private const array ANSWER_KINDS = [
        'player' => EntityKind::Person,
        'club' => EntityKind::Club,
        'nation' => EntityKind::Nation,
        'stadium' => EntityKind::Stadium,
        'competition' => EntityKind::Competition,
    ];

    /** Entities per query of checkDatabase(). */
    private const int QID_CHUNK = 1000;

    /** @var list<string> */
    private array $errors = [];

    /** @var list<array<string, mixed>> */
    private array $items = [];

    /** @var list<string>|null what checkDatabase() found, once it ran */
    private ?array $databaseErrors = null;

    private function __construct() {}

    /** Reads the generated file in the directory $dir. */
    public static function load(string $dir): self
    {
        $file = new self;
        $file->check($file->read(mb_rtrim($dir, '/').'/'.self::FILE));

        return $file;
    }

    /**
     * The file's content: the items as JSON, indented by one space per level, with a trailing newline.
     *
     * @param  list<array<string, mixed>>  $items
     */
    public static function encode(array $items): string
    {
        $json = json_encode($items, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        // JSON_PRETTY_PRINT indents by 4. Strings never hold a raw newline, so every leading run of spaces is
        // indentation.
        $json = (string) preg_replace_callback('/^( +)/m', fn (array $m) => str_repeat(' ', intdiv(mb_strlen($m[1]), 4)), $json);

        return $json."\n";
    }

    /**
     * @return list<string>
     */
    public function errors(): array
    {
        return array_values(array_unique($this->errors));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function items(): array
    {
        return $this->items;
    }

    /**
     * What the file names that the database does not hold as it says: every answer and tag has to be a stored entity,
     * the answer of the item's kind and with the item's name. Only for a file without errors(). Asks the database once.
     *
     * @return list<string>
     */
    public function checkDatabase(): array
    {
        if ($this->databaseErrors !== null) {
            return $this->databaseErrors;
        }

        $entities = $this->entities();
        $errors = [];
        foreach ($this->items as $item) {
            $label = '"'.$item['key'].'"';
            $answer = $item['answer'];
            $entity = $entities[$answer] ?? null;
            if ($entity === null) {
                $errors[] = $this->message("$label answer \"$answer\" is not in the catalogue");
            } else {
                $expected = self::ANSWER_KINDS[$item['kind']];
                if ($entity->kind !== $expected) {
                    $errors[] = $this->message("$label answer \"$answer\" is a {$entity->kind->value}, not a {$expected->value}");
                }
                if ($entity->name !== $item['name']) {
                    $errors[] = $this->message("$label name \"{$item['name']}\" is not the stored name \"{$entity->name}\" of $answer");
                }
            }
            foreach ($item['tags'] as $tag) {
                if (! isset($entities[$tag])) {
                    $errors[] = $this->message("$label tag \"$tag\" is not in the catalogue");
                }
            }
        }

        return $this->databaseErrors = $errors;
    }

    /**
     * The stored entities the answers and tags name, by QID.
     *
     * @return array<string, Entity>
     */
    private function entities(): array
    {
        $qids = [];
        foreach ($this->items as $item) {
            foreach ([$item['answer'], ...$item['tags']] as $qid) {
                $qids[$qid] = true;
            }
        }

        $entities = [];
        foreach (array_chunk(array_keys($qids), self::QID_CHUNK) as $chunk) {
            foreach (Entity::query()->whereIn('wikidata_qid', $chunk)->get(['id', 'kind', 'name', 'wikidata_qid']) as $entity) {
                $entities[(string) $entity->wikidata_qid] = $entity;
            }
        }

        return $entities;
    }

    /**
     * The decoded list, empty when the file is missing or not one.
     *
     * @return list<mixed>
     */
    private function read(string $path): array
    {
        if (! is_file($path)) {
            $this->error('missing');

            return [];
        }

        $json = (string) file_get_contents($path);
        try {
            // Decoded to arrays, {} and [] look the same: the first character tells them apart.
            $data = str_starts_with(mb_ltrim($json), '[') ? json_decode($json, true, flags: JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            $data = null;
        }
        if (! is_array($data) || ! array_is_list($data)) {
            $this->error('is not a JSON list');

            return [];
        }

        return $data;
    }

    /**
     * @param  list<mixed>  $list
     */
    private function check(array $list): void
    {
        $keys = [];
        foreach ($list as $i => $item) {
            $item = is_array($item) ? $item : null;
            if ($item !== null) {
                $this->items[] = $item;
            }

            $key = $item['key'] ?? null;
            if ($item === null || ! is_string($key) || preg_match(self::KEY, $key, $match) !== 1) {
                $this->error('item '.($i + 1).' key '.json_encode($key).' is not <kind>-q<number>');

                continue;
            }

            $label = "\"$key\"";
            if (isset($keys[$key])) {
                $this->error("$label is listed twice");
            }
            $keys[$key] = true;

            if (($item['kind'] ?? null) !== $match['kind']) {
                $this->error("$label kind ".json_encode($item['kind'] ?? null).' does not match its key');
            }
            $answer = 'Q'.$match['number'];
            if (($item['answer'] ?? null) !== $answer) {
                $this->error("$label answer ".json_encode($item['answer'] ?? null).' does not match its key');
                $answer = null;
            }
            if (! $this->isText($item['name'] ?? null)) {
                $this->error("$label needs a name");
            }
            $aliases = $item['extra_aliases'] ?? null;
            if (! is_array($aliases) || ! array_is_list($aliases) || ! array_all($aliases, fn (mixed $alias) => $this->isText($alias))) {
                $this->error("$label extra_aliases must be a list of texts");
            }
            $this->checkDifficulty($label, $item['difficulty'] ?? null);
            $this->checkTags($label, $item['tags'] ?? null, $answer);

            $this->checkFirst($label, $match['kind'], $item['first'] ?? null);
            $this->checkSteps($label, $item['steps'] ?? null);
        }
    }

    private function checkDifficulty(string $label, mixed $difficulty): void
    {
        if ($difficulty === null) {
            $this->error("$label needs a difficulty");
        } elseif (! in_array($difficulty, self::DIFFICULTIES, true)) {
            $this->error("$label difficulty ".json_encode($difficulty).' is not 1, 2 or 3');
        }
    }

    /**
     * QIDs, each once, the answer among them. $answer is null when the item's answer has its own error.
     */
    private function checkTags(string $label, mixed $tags, ?string $answer): void
    {
        if (! is_array($tags) || ! array_is_list($tags) || $tags === []) {
            $this->error("$label needs tags");

            return;
        }

        $seen = [];
        foreach ($tags as $i => $tag) {
            if (! is_string($tag) || preg_match(self::QID, $tag) !== 1) {
                $this->error("$label tag ".($i + 1).' is not a QID');

                continue;
            }
            if (isset($seen[$tag])) {
                $this->error("$label lists tag \"$tag\" twice");
            }
            $seen[$tag] = true;
        }
        if ($answer !== null && ! isset($seen[$answer])) {
            $this->error("$label tags must include the answer \"$answer\"");
        }
    }

    /**
     * The predicate of the first clue and the number of entities it is true of.
     */
    private function checkFirst(string $label, string $kind, mixed $first): void
    {
        if (! is_array($first) || array_is_list($first)) {
            $this->error("$label needs first");

            return;
        }

        $match = $first['match'] ?? null;
        $rule = is_array($match) ? ($match['rule'] ?? null) : null;
        if (! is_array($match) || array_is_list($match) || ! is_string($rule)) {
            $this->error("$label first.match must be an object with a rule");
        } elseif (! isset(FirstClueCounter::RULES[$rule])) {
            $this->error("$label first.match rule ".json_encode($rule).' is not a rule of FirstClueCounter');
        } elseif (! in_array($kind, FirstClueCounter::RULES[$rule], true)) {
            $this->error("$label first.match rule ".json_encode($rule)." does not count a $kind");
        } elseif (! array_all($match, fn (mixed $param): bool => is_int($param) || is_string($param))) {
            $this->error("$label first.match holds only QIDs, texts and whole numbers");
        }

        $max = (int) config('content.step_by_step.first_clue_max_candidates');
        $candidates = $first['candidates'] ?? null;
        if (! is_int($candidates) || $candidates < 1 || $candidates > $max) {
            $this->error("$label first.candidates must be a whole number from 1 to $max");
        }
    }

    /**
     * Seven steps, each with a type, a rank, a fact, keys, a text and one source, no two alike after
     * TextNormalizer::norm() (only the first such pair is named), ranks that never descend, at most max_per_type steps
     * of one type, no fact and no key twice, and no bare type as step 1. Two puzzles may open alike, and the file has
     * no access to the pack's hand-written first steps: the generator skips an item that opens like one of them.
     */
    private function checkSteps(string $label, mixed $steps): void
    {
        $steps = is_array($steps) && array_is_list($steps) ? $steps : [];
        if (count($steps) !== StepByStepSchema::STEPS) {
            $this->error("$label needs exactly ".StepByStepSchema::STEPS.' steps');
        }

        $norms = [];
        $types = [];
        $facts = [];
        /** @var array<int|string, int> $keys the step number that named each key */
        $keys = [];
        $previousRank = null;
        foreach ($steps as $i => $step) {
            $where = "$label step ".($i + 1);
            $text = is_array($step) ? ($step['text'] ?? null) : null;
            if ($this->isText($text)) {
                $norms[$i] = TextNormalizer::norm($text);
            } else {
                $this->error("$where needs a text");
            }
            $step = is_array($step) ? $step : [];

            $type = $step['type'] ?? null;
            if ($this->isText($type)) {
                $types[$type] = ($types[$type] ?? 0) + 1;
                if ($i === 0 && in_array($type, StepPuzzles::BARE_TYPES, true)) {
                    $this->error("$where is of type ".json_encode($type).', which is never a first clue');
                }
            } else {
                $this->error("$where needs a type");
            }

            $fact = $step['fact'] ?? null;
            if (! $this->isText($fact)) {
                $this->error("$where needs a fact");
            } elseif (isset($facts[$fact])) {
                $this->error("$label steps {$facts[$fact]} and ".($i + 1).' state the same fact '.json_encode($fact, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            } else {
                $facts[$fact] = $i + 1;
            }

            $rank = $step['rank'] ?? null;
            if (! is_int($rank) || $rank < 1) {
                $this->error("$where needs a rank of 1 or more");
            } else {
                if ($previousRank !== null && $rank < $previousRank) {
                    $this->error("$where has rank $rank after rank $previousRank");
                }
                $previousRank = $rank;
            }

            $this->checkKeys($label, $where, $i + 1, $step['keys'] ?? null, $keys);

            if ($step !== []) {
                $this->checkSources($where, $step['sources'] ?? null);
            }
        }

        $max = (int) config('content.step_by_step.max_per_type');
        foreach ($types as $type => $count) {
            if ($count > $max) {
                $this->error("$label has $count steps of type ".json_encode((string) $type).", at most $max");
            }
        }

        $seen = [];
        foreach ($norms as $i => $norm) {
            if (isset($seen[$norm])) {
                $this->error("$label steps {$seen[$norm]} and ".($i + 1).' are the same after normalising');

                break;
            }
            $seen[$norm] = $i + 1;
        }
    }

    /**
     * A step's keys: a list of `place`, `edition:<QID>` and `entity:<QID>`, none twice in the step or in an earlier one.
     *
     * @param  array<int|string, int>  $seen  the step number that named each key so far
     */
    private function checkKeys(string $label, string $where, int $number, mixed $keys, array &$seen): void
    {
        if (! is_array($keys) || ! array_is_list($keys)
            || ! array_all($keys, fn (mixed $key): bool => is_string($key) && preg_match(self::STEP_KEY, $key) === 1)) {
            $this->error("$where keys must be a list of place, edition:<QID> or entity:<QID>");

            return;
        }

        foreach ($keys as $key) {
            $shown = json_encode($key);
            if (! isset($seen[$key])) {
                $seen[$key] = $number;
            } elseif ($seen[$key] === $number) {
                $this->error("$where lists the key $shown twice");
            } else {
                $this->error("$label steps {$seen[$key]} and $number share the key $shown");
            }
        }
    }

    /** Exactly one source: an https url with a note. */
    private function checkSources(string $where, mixed $sources): void
    {
        if (! is_array($sources) || ! array_is_list($sources) || count($sources) !== 1) {
            $this->error("$where needs exactly one source");

            return;
        }

        $source = $sources[0];
        $url = is_array($source) ? ($source['url'] ?? null) : null;
        if (! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || ! $this->isText($source['note'] ?? null)) {
            $this->error("$where source 1 needs an https url and a note");
        }
    }

    private function isText(mixed $value): bool
    {
        return is_string($value) && mb_trim($value) !== '';
    }

    private function error(string $message): void
    {
        $this->errors[] = $this->message($message);
    }

    private function message(string $message): string
    {
        return self::FILE.": $message";
    }
}
