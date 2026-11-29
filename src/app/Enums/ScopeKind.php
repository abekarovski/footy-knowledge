<?php

namespace App\Enums;

/** Kind of scope (scopes.kind): which rule over the catalogue gives its entities. */
enum ScopeKind: string
{
    case Competition = 'competition';
    case Nation = 'nation';
    case Club = 'club';
    case Era = 'era';

    /** The entity kind of the scope's anchor (scopes.entity_id); the database derives it as scopes.anchor_kind. */
    public function anchorKind(): EntityKind
    {
        return match ($this) {
            self::Competition, self::Era => EntityKind::Competition,
            self::Nation => EntityKind::Nation,
            self::Club => EntityKind::Club,
        };
    }
}
