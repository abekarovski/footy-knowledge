<?php

namespace App\Enums;

/** Review state of a player's "Report a problem". */
enum ReportStatus: string
{
    case Pending = 'pending';
    case Fixed = 'fixed';
    case Rejected = 'rejected';
}
