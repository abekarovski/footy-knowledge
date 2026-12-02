<?php

namespace App\Catalogue\Fetch;

use ArrayAccess;
use Generator;
use IteratorAggregate;
use LogicException;

/**
 * The trimmed Wikidata items of a catalogue fetch, by QID, each kept as its compressed JSON and decoded when read.
 *
 * A trimmed footballer is a PHP array of about 25 to 60 KB (2026-12-02: the 647 recorded items are 1.1 MB as JSON,
 * 15.4 MB as arrays, 0.4 MB compressed) and a fetch reads over a hundred thousand of them, so keeping them as arrays
 * ran the first real fetch out of its 3 GB after 70 minutes. Compressed they are about 40 times smaller; a read
 * decodes one item (the last one read is kept, so reading its parts one after another decodes it once).
 *
 * An item the fetch asked for and Wikidata did not return is stored as null: has() is true, get() null.
 *
 * @implements ArrayAccess<string, array<string, mixed>|null>
 * @implements IteratorAggregate<string, array<string, mixed>|null>
 */
final class ItemStore implements ArrayAccess, IteratorAggregate
{
    /** @var array<string, string|null> the deflated JSON of each item, null for an item Wikidata did not return */
    private array $packed = [];

    private ?string $lastQid = null;

    /** @var array<string, mixed>|null */
    private ?array $last = null;

    /** @param  array<string, mixed>|null  $entity */
    public function set(string $qid, ?array $entity): void
    {
        $this->lastQid = null;
        $this->last = null;
        $this->packed[$qid] = $entity === null ? null : (string) gzdeflate(json_encode($entity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 1);
    }

    /** Whether the item was asked for (also when Wikidata did not return it). */
    public function has(string $qid): bool
    {
        return array_key_exists($qid, $this->packed);
    }

    /** @return array<string, mixed>|null */
    public function get(string $qid): ?array
    {
        $packed = $this->packed[$qid] ?? null;
        if ($packed === null) {
            return null;
        }
        if ($this->lastQid === $qid) {
            return $this->last;
        }
        $entity = json_decode((string) gzinflate($packed), true, flags: JSON_THROW_ON_ERROR);
        $this->lastQid = $qid;
        $this->last = is_array($entity) ? $entity : null;

        return $this->last;
    }

    public function count(): int
    {
        return count($this->packed);
    }

    /**
     * The QIDs asked for, in the order they were stored.
     *
     * @return list<string>
     */
    public function qids(): array
    {
        return array_map(strval(...), array_keys($this->packed));
    }

    /**
     * The revision of every item (null for one Wikidata did not return) in the order stored.
     *
     * @return array<string, int|null>
     */
    public function revisions(): array
    {
        $revisions = [];
        foreach ($this->qids() as $qid) {
            $revision = $this->get($qid)['lastrevid'] ?? null;
            $revisions[$qid] = is_int($revision) ? $revision : null;
        }

        return $revisions;
    }

    /** @return Generator<string, array<string, mixed>|null> */
    public function getIterator(): Generator
    {
        foreach ($this->qids() as $qid) {
            yield $qid => $this->get($qid);
        }
    }

    /** @param  string  $offset */
    public function offsetExists(mixed $offset): bool
    {
        return ($this->packed[$offset] ?? null) !== null;
    }

    /**
     * @param  string  $offset
     * @return array<string, mixed>|null
     */
    public function offsetGet(mixed $offset): ?array
    {
        return $this->get($offset);
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new LogicException('Items are stored with set().');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new LogicException('Items are never removed.');
    }
}
