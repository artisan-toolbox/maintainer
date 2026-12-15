<?php

use App\Support\Release\ReleaseWorktreeRollback;
use Tests\Fakes\FakeReleaseGitRepository;

it('rolls back an armed release only once during preparation', function () {
    $git = new FakeReleaseGitRepository;
    $rollback = new ReleaseWorktreeRollback;
    $rollback->arm($git, '/project', 'baseline-head');

    expect($rollback->isArmed())->toBeTrue()
        ->and($rollback->rollback())->toBeTrue()
        ->and($git->rolledBack)->toBeTrue()
        ->and($rollback->rollback())->toBeFalse();
});

it('does not roll back after the prepared release has been saved', function () {
    $git = new FakeReleaseGitRepository;
    $rollback = new ReleaseWorktreeRollback;
    $rollback->arm($git, '/project', 'baseline-head');
    $rollback->disarm();

    expect($rollback->isArmed())->toBeFalse()
        ->and($rollback->rollback())->toBeFalse()
        ->and($git->rolledBack)->toBeFalse();
});
