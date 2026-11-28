<?php

namespace App\Enums;

/** What an entity alias is. Every entity has exactly one alias of type name: its canonical name. */
enum AliasType: string
{
    case Name = 'name';
    case Nickname = 'nickname';
    case Short = 'short';
    case Spelling = 'spelling';
    case Former = 'former';
}
