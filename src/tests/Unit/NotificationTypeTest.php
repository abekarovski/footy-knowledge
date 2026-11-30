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
