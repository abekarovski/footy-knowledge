<?php

namespace App\Enums;

/** Why a visitor's or guest's Google callback signs nobody in; the value is the error code /login shows. */
enum GoogleSignInRefusal: string
{
    // The sub is unknown and Google has not verified the email.
    case Unverified = 'google_unverified';
    // The sub is unknown and the email belongs to an account: Google is linked only from /account.
    case EmailTaken = 'google_email_taken';
    // The rows clashed with another callback twice.
    case Failed = 'google_failed';
}
