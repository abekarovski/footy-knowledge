<?php

use App\Enums\NotificationType;

it('renders the test notification text', function () {
    expect(NotificationType::Test->text([]))->toBe('Test notification: the live connection works.')
        ->and(NotificationType::from('test'))->toBe(NotificationType::Test);
});

it('names no user in the test notification and ignores names', function () {
    expect(NotificationType::Test->userIds([]))->toBe([])
        ->and(NotificationType::Test->userIds(['user_id' => 5]))->toBe([])
        ->and(NotificationType::Test->text([], [5 => 'Sam']))->toBe('Test notification: the live connection works.');
});

it('names the challenger of an invite', function () {
    expect(NotificationType::from('invite'))->toBe(NotificationType::Invite)
        ->and(NotificationType::Invite->userIds(['invite_id' => 3, 'challenger_id' => 7, 'outcome' => null]))->toBe([7])
        ->and(NotificationType::Invite->userIds(['invite_id' => 3, 'challenger_id' => '7']))->toBe([7]);
});

it('renders the invite text with the name at read time and the outcome once known', function (?string $outcome, string $text) {
    $data = ['invite_id' => 3, 'challenger_id' => 7, 'outcome' => $outcome];

    expect(NotificationType::Invite->text($data, [7 => 'Sam Keeper']))->toBe("Sam Keeper challenged you.{$text}");
})->with([
    [null, ''],
    ['accepted', ' Accepted.'],
    ['declined', ' Declined.'],
    ['expired', ' Expired.'],
    ['withdrawn', ' Withdrawn.'],
]);

it('shows a missing name of an invite as Deleted player', function () {
    $data = ['invite_id' => 3, 'challenger_id' => 7, 'outcome' => null];

    expect(NotificationType::Invite->text($data))->toBe('Deleted player challenged you.')
        ->and(NotificationType::Invite->text($data, [8 => 'Other']))->toBe('Deleted player challenged you.')
        ->and(NotificationType::Invite->text([...$data, 'outcome' => 'accepted'], []))->toBe('Deleted player challenged you. Accepted.');
});

it('ignores an outcome it does not know', function () {
    expect(NotificationType::Invite->text(['challenger_id' => 7, 'outcome' => 'weird'], [7 => 'Sam']))->toBe('Sam challenged you.');
});
