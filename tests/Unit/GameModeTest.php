<?php

use App\Enums\GameMode;

it('names game modes using the notification labels', function (?int $id, string $name) {
    expect(GameMode::nameFor($id))->toBe($name);
})->with([
    [0, 'Unknown'],
    [1, 'All Pick'],
    [2, 'Captains Mode'],
    [16, 'Captains Draft'],
    [18, 'Ability Draft'],
    [19, 'Event'],
    [22, 'All Pick Ranked'],
    [23, 'Turbo'],
    [null, 'Unknown'],
    [99, 'Unknown'],
]);

it('treats whitelisted game modes as general', function (int $gameMode) {
    expect(GameMode::isGeneral($gameMode, null))->toBeTrue()
        ->and(GameMode::isGeneral($gameMode, 0))->toBeTrue()
        ->and(GameMode::isGeneral($gameMode, 7))->toBeTrue();
})->with([1, 2, 3, 4, 5, 16, 18, 22, 23]);

it('treats other game modes as non-general', function (?int $gameMode) {
    expect(GameMode::isGeneral($gameMode, null))->toBeFalse()
        ->and(GameMode::isGeneral($gameMode, 0))->toBeFalse();
})->with([0, 6, 7, 15, 19, 20, 21, null, 99]);

it('treats non-public, non-ranked lobbies as non-general', function (int $lobbyType) {
    expect(GameMode::isGeneral(22, $lobbyType))->toBeFalse();
})->with([1, 2, 4, 9, 12]);
