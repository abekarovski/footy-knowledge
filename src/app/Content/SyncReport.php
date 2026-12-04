<?php

namespace App\Content;

/**
 * What one ContentSync or CatalogueSync run did (or would do, on a dry run): per section, how many rows got each
 * action. The sections default to ContentSync's; CatalogueSync passes its own.
 */
final class SyncReport
{
    public const array SECTIONS = ['entities', 'quickfire', 'connections', 'step_by_step', 'associations', 'words', 'scopes'];

    public const string CREATED = 'created';

    public const string UPDATED = 'updated';

    public const string SUPERSEDED = 'superseded';

    public const string RETIRED = 'retired';

    public const string ENABLED = 'enabled';

    public const string DISABLED = 'disabled';

    public const string DELETED = 'deleted';

    public const string UNCHANGED = 'unchanged';

    /** An item the sync left out, with its stored row as it was: a generated item naming an entity that is not stored. */
    public const string SKIPPED = 'skipped';

    /** Report order of the actions. */
    private const array ACTIONS = [
        self::CREATED, self::UPDATED, self::SUPERSEDED, self::RETIRED, self::ENABLED, self::DISABLED, self::DELETED,
        self::UNCHANGED, self::SKIPPED,
    ];

    /** @var array<string, array<string, int>> */
    private array $counts = [];

    /** @var list<string> */
    private array $notes = [];

    /**
     * @param  list<string>  $sections  the sections lines() reports, in this order
     */
    public function __construct(private readonly array $sections = self::SECTIONS) {}

    public function add(string $section, string $action, int $count = 1): void
    {
        if ($count > 0) {
            $this->counts[$section][$action] = ($this->counts[$section][$action] ?? 0) + $count;
        }
    }

    /** A line the run reports besides the counts (a gap it found, not a change it made). */
    public function note(string $line): void
    {
        $this->notes[] = $line;
    }

    /**
     * @return list<string>
     */
    public function notes(): array
    {
        return $this->notes;
    }

    public function count(string $section, string $action): int
    {
        return $this->counts[$section][$action] ?? 0;
    }

    /** True when any row was (or on a dry run would be) written. */
    public function changed(): bool
    {
        foreach ($this->counts as $actions) {
            foreach ($actions as $action => $count) {
                if ($action !== self::UNCHANGED && $action !== self::SKIPPED && $count > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * One line per section, e.g. "quickfire: 2 created, 1 retired, 7 unchanged".
     *
     * @return list<string>
     */
    public function lines(): array
    {
        $lines = [];
        foreach ($this->sections as $section) {
            $parts = [];
            foreach (self::ACTIONS as $action) {
                if ($this->count($section, $action) > 0) {
                    $parts[] = $this->count($section, $action).' '.$action;
                }
            }
            $lines[] = "$section: ".($parts === [] ? 'nothing' : implode(', ', $parts));
        }

        return $lines;
    }
}
