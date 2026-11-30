<?php

/*
| Versus mode (1v1 battles). Every timer is a whole number of seconds; stored deadlines are whole seconds too.
*/
return [
    // How long an invite stays open.
    'invite_seconds' => 15,
    // The finish deadline after the first player reaches Full Time.
    'finish_seconds' => 120,
    // How long a disconnected player has to come back.
    'reconnect_seconds' => 30,
    // The client's heartbeat interval (sent as heartbeat_ms).
    'heartbeat_seconds' => 3,
    // No heartbeat for this long makes the player away.
    'heartbeat_timeout_seconds' => 10,
    // The wait after a dropped socket before presence is pulled, so a page reload is not a disconnect. The
    // reconnect seconds are still counted from the drop.
    'drop_check_seconds' => 3,
    // The wait after reverb:start before every active battle is checked.
    'restart_check_seconds' => 10,
];
