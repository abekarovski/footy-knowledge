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
 * steps: [{text, sources: [{url, note}]}]}.
 */
final class StepByStepFile
{
    public const string FILE = 'step-by-step-generated.json';

    /** A key, <kind>-q<QID number> of the answer. */
    private const string KEY = '/^(?<kind>player|club|nation|stadium|competition)-q(?<number>[1-9][0-9]*)$/D';

    private const string QID = '/^Q[1-9][0-9]*$/D';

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
        $firstSteps = [];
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

            $first = $this->checkSteps($label, $item['steps'] ?? null);
            if ($first !== null) {
                if (isset($firstSteps[$first])) {
                    $this->error("$label first step is also the first step of {$firstSteps[$first]}");
                }
                $firstSteps[$first] ??= $label;
            }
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
     * Seven steps, each with a text and a source, no two alike after TextNormalizer::norm() (only the first such pair
     * is named). Returns the first step's text as norm() gives it, null when it has none.
     */
    private function checkSteps(string $label, mixed $steps): ?string
    {
        $steps = is_array($steps) && array_is_list($steps) ? $steps : [];
        if (count($steps) !== StepByStepSchema::STEPS) {
            $this->error("$label needs exactly ".StepByStepSchema::STEPS.' steps');
        }

        $norms = [];
        foreach ($steps as $i => $step) {
            $where = "$label step ".($i + 1);
            $text = is_array($step) ? ($step['text'] ?? null) : null;
            if ($this->isText($text)) {
                $norms[$i] = TextNormalizer::norm($text);
            } else {
                $this->error("$where needs a text");
            }
            if (is_array($step)) {
                $this->checkSources($where, $step['sources'] ?? null);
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

        return $norms[0] ?? null;
    }

    /** At least one source, each an https url with a note. */
    private function checkSources(string $where, mixed $sources): void
    {
        if (! is_array($sources) || ! array_is_list($sources) || $sources === []) {
            $this->error("$where needs a source");

            return;
        }

        foreach ($sources as $i => $source) {
            $url = is_array($source) ? ($source['url'] ?? null) : null;
            if (! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false || parse_url($url, PHP_URL_SCHEME) !== 'https'
                || ! $this->isText($source['note'] ?? null)) {
                $this->error("$where source ".($i + 1).' needs an https url and a note');
            }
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
