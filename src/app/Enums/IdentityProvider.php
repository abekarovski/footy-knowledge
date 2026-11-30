<?php

namespace App\Enums;

/** The sign-in provider of a user_identities row. */
enum IdentityProvider: string
{
    case Google = 'google';
}
