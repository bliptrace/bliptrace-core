<?php

declare(strict_types=1);

use Bliptrace\Core\Enums\EndpointType;
use Bliptrace\Core\Enums\Environment;
use Bliptrace\Core\Enums\HeartbeatStatus;
use Bliptrace\Core\Enums\IssueStatus;
use Bliptrace\Core\Enums\Level;
use Bliptrace\Core\Enums\ProjectRole;
use Bliptrace\Core\Enums\ReportType;
use Bliptrace\Core\Enums\SourceFileKind;
use Bliptrace\Core\Enums\StatusIncidentStatus;
use Bliptrace\Core\Enums\StatusLevel;
use Bliptrace\Core\Enums\SupportStatus;
use CleaniqueCoders\Traitify\Contracts\Enum;

dataset('enums', [
    [IssueStatus::class],
    [Level::class],
    [Environment::class],
    [ProjectRole::class],
    [EndpointType::class],
    [ReportType::class],
    [SupportStatus::class],
    [HeartbeatStatus::class],
    [SourceFileKind::class],
    [StatusLevel::class],
    [StatusIncidentStatus::class],
]);

it('exposes label() and color() on every case', function (string $enum): void {
    foreach ($enum::cases() as $case) {
        expect($case->label())->toBeString()->not->toBeEmpty()
            ->and($case->color())->toBeString()->not->toBeEmpty();
    }
})->with('enums');

it('has the expected issue lifecycle states', function (): void {
    expect(IssueStatus::cases())->toHaveCount(4)
        ->and(IssueStatus::Open->color())->toBe('red')
        ->and(ProjectRole::Owner->label())->toBe('Owner');
});

it('implements the traitify Enum contract (values/labels/options)', function (string $enum): void {
    expect(is_a($enum, Enum::class, true))->toBeTrue()
        ->and($enum::values())->toBeArray()->not->toBeEmpty()
        ->and($enum::labels())->toBeArray()->not->toBeEmpty()
        ->and($enum::options())->toBeArray()->not->toBeEmpty();
})->with('enums');
