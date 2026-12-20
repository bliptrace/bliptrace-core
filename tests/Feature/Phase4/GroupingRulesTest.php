<?php

declare(strict_types=1);

use Bliptrace\Core\Actions\PreviewGroupingRule;
use Bliptrace\Core\Actions\RecordOccurrence;
use Bliptrace\Core\Actions\ReorderGroupingRules;
use Bliptrace\Core\Actions\SaveGroupingRule;
use Bliptrace\Core\Contracts\Fingerprinter;
use Bliptrace\Core\Grouping\GroupingRuleMatcher;
use Bliptrace\Core\Grouping\SafeRegex;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\GroupingRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->project = Account::create(['name' => 'DevHub'])->projects()->create(['name' => 'P']);
    $this->save = app(SaveGroupingRule::class);
});

function groupingEnvelope(array $overrides = []): array
{
    return array_replace_recursive([
        'event_id' => (string) Str::uuid(),
        'occurred_at' => now()->subMinute()->toIso8601String(),
        'runtime' => ['name' => 'php'],
        'level' => 'error',
        'environment' => 'production',
        'release' => '1.0.0',
        'exception' => [
            'type' => 'Illuminate\\Database\\QueryException',
            'message' => 'SQLSTATE[08006] connection to db-3 failed',
            'frames' => [['file' => '/srv/app/Jobs/SyncOrders.php', 'function' => 'handle', 'in_app' => true]],
        ],
        'tags' => ['tenant' => 'acme'],
    ], $overrides);
}

it('accepts RE2-compatible patterns', function (string $pattern): void {
    expect(SafeRegex::error($pattern))->toBeNull();
})->with([
    'literal' => ['QueryException'],
    'anchored class' => ['^App\\\\Jobs\\\\'],
    'alternation and groups' => ['(?:timeout|refused) on db-\d+'],
    'flags' => ['(?i)connection'],
    'named group' => ['(?P<host>db-\d+)'],
    'bounded repeat' => ['a{1,1000}'],
]);

it('refuses patterns RE2 cannot run or reads differently', function (string $pattern, string $message): void {
    expect(SafeRegex::error($pattern))->toContain($message);
})->with([
    'empty' => ['', 'Enter a pattern'],
    'too long' => [str_repeat('a', 256), 'at most 255'],
    'backreference' => ['(a)\1', 'not supported'],
    'named backreference' => ['(?<x>a)\k<x>', 'not supported'],
    'lookahead' => ['foo(?=bar)', 'Lookahead'],
    'lookbehind' => ['(?<!x)foo', 'Lookahead'],
    'atomic group' => ['(?>a+)b', 'Atomic'],
    'possessive' => ['a++b', 'Possessive'],
    'recursion' => ['a(?R)?b', 'group syntax'],
    'conditional' => ['(?(1)a|b)', 'Conditionals'],
    'pcre-only escape' => ['\h+', 'not supported'],
    'huge repeat' => ['a{2000}', 'at most 1000'],
    'broken' => ['(unclosed', 'not a valid'],
    'extended flag' => ['(?x) a b', 'group syntax'],
]);

it('validates the rule fields', function (array $attributes, string $message): void {
    expect(fn () => ($this->save)($this->project, $attributes))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'no name' => [['name' => ' ', 'match_field' => 'message', 'pattern' => 'x', 'action' => 'ignore'], 'needs a name'],
    'bad field' => [['name' => 'n', 'match_field' => 'nope', 'pattern' => 'x', 'action' => 'ignore'], 'what the rule matches'],
    'tag without name' => [['name' => 'n', 'match_field' => 'tag', 'pattern' => 'x', 'action' => 'ignore'], 'tag name'],
    'group without name' => [['name' => 'n', 'match_field' => 'message', 'pattern' => 'x', 'action' => 'group'], 'Name the group'],
    'bad split' => [['name' => 'n', 'match_field' => 'message', 'pattern' => 'x', 'action' => 'split', 'split_by' => 'user'], 'Split by'],
    'unsafe pattern' => [['name' => 'n', 'match_field' => 'message', 'pattern' => '(a)\1', 'action' => 'ignore'], 'not supported'],
]);

it('appends new rules, caps their number and refuses another project\'s rule', function (): void {
    config()->set('bliptrace.grouping.max_rules', 2);
    $a = ($this->save)($this->project, ['name' => 'A', 'match_field' => 'message', 'pattern' => 'a', 'action' => 'ignore']);
    $b = ($this->save)($this->project, ['name' => 'B', 'match_field' => 'message', 'pattern' => 'b', 'action' => 'ignore']);

    expect([$a->position, $b->position])->toBe([1, 2])
        ->and(fn () => ($this->save)($this->project, ['name' => 'C', 'match_field' => 'message', 'pattern' => 'c', 'action' => 'ignore']))
        ->toThrow(InvalidArgumentException::class, 'at most 2');

    $other = Account::create(['name' => 'X'])->projects()->create(['name' => 'Q']);
    expect(fn () => ($this->save)($other, ['name' => 'A', 'match_field' => 'message', 'pattern' => 'a', 'action' => 'ignore'], $a))
        ->toThrow(InvalidArgumentException::class, 'another project');
});

it('reorders rules and moves one by a place', function (): void {
    $rules = collect(['A', 'B', 'C'])->map(fn ($n) => ($this->save)($this->project, ['name' => $n, 'match_field' => 'message', 'pattern' => $n, 'action' => 'ignore']));
    $reorder = app(ReorderGroupingRules::class);

    $reorder($this->project, [$rules[2]->uuid, 'unknown', $rules[0]->uuid]);
    expect($this->project->groupingRules()->pluck('name')->all())->toBe(['C', 'A', 'B']);

    $reorder->move($rules[1]->refresh(), -1);
    expect($this->project->groupingRules()->pluck('name')->all())->toBe(['C', 'B', 'A']);
});

it('matches each field and lets the first enabled rule win', function (): void {
    $matcher = app(GroupingRuleMatcher::class);
    $make = fn (array $a) => new GroupingRule(array_merge(['enabled' => true, 'action' => 'ignore'], $a));

    expect($matcher->matches($make(['match_field' => 'exception_type', 'pattern' => 'QueryException$']), groupingEnvelope()))->toBeTrue()
        ->and($matcher->matches($make(['match_field' => 'message', 'pattern' => 'db-\d+ failed']), groupingEnvelope()))->toBeTrue()
        ->and($matcher->matches($make(['match_field' => 'path', 'pattern' => '/Jobs/']), groupingEnvelope()))->toBeTrue()
        ->and($matcher->matches($make(['match_field' => 'tag', 'match_tag' => 'tenant', 'pattern' => '^acme$']), groupingEnvelope()))->toBeTrue()
        ->and($matcher->matches($make(['match_field' => 'tag', 'match_tag' => 'region', 'pattern' => '.*']), groupingEnvelope()))->toBeFalse()
        ->and($matcher->matches($make(['match_field' => 'message', 'pattern' => 'timeout']), groupingEnvelope()))->toBeFalse();

    $first = $make(['name' => 'off', 'enabled' => false, 'match_field' => 'message', 'pattern' => '.']);
    $second = $make(['name' => 'on', 'match_field' => 'message', 'pattern' => '.']);
    expect($matcher->firstMatch([$first, $second], groupingEnvelope())?->name)->toBe('on');
});

it('computes the same fingerprints as the Go ingest API', function (): void {
    $matcher = app(GroupingRuleMatcher::class);
    $group = new GroupingRule(['action' => 'group', 'group_as' => 'db outages']);
    $split = new GroupingRule(['action' => 'split', 'split_by' => 'tag:tenant']);

    // Vectors shared with bliptrace-api internal/grouping/grouping_test.go.
    expect($matcher->fingerprint($group, 42, 'default', groupingEnvelope()))->toBe(hash('sha256', "42\x1frule\x1fdb outages"))
        ->and($matcher->fingerprint($split, 42, 'abc', groupingEnvelope()))->toBe(hash('sha256', "abc\x1fsplit\x1facme"))
        ->and($matcher->fingerprint(new GroupingRule(['action' => 'ignore']), 42, 'abc', groupingEnvelope()))->toBeNull()
        ->and($matcher->fingerprint($group, 42, 'default', groupingEnvelope()))->toBe('17da0103de9d653754982f379a2803adbf1c275588d1f975394f3c78bf839320')
        ->and($matcher->fingerprint($split, 42, 'abc', groupingEnvelope()))->toBe('e7c23112b680ea883898bbf799617b337b171078bfee43323b497b1e49d85d01');
});

it('groups, splits and ignores in RecordOccurrence', function (): void {
    $record = app(RecordOccurrence::class);

    ($this->save)($this->project, ['name' => 'Noise', 'match_field' => 'message', 'pattern' => '^healthcheck', 'action' => 'ignore']);
    ($this->save)($this->project, ['name' => 'DB', 'match_field' => 'message', 'pattern' => 'db-\d+', 'action' => 'group', 'group_as' => 'Database outage']);
    ($this->save)($this->project, ['name' => 'Per env', 'match_field' => 'exception_type', 'pattern' => 'Runtime', 'action' => 'split', 'split_by' => 'environment']);

    expect($record($this->project->id, groupingEnvelope(['exception' => ['message' => 'healthcheck ping']])))->toBeNull();

    $a = $record($this->project->id, groupingEnvelope(['exception' => ['message' => 'connection to db-1 failed']]));
    $b = $record($this->project->id, groupingEnvelope(['exception' => ['type' => 'Other', 'message' => 'db-9 down', 'frames' => [['file' => 'x.php', 'function' => 'y', 'in_app' => true]]]]));
    expect($a->uuid)->toBe($b->uuid);

    $prod = $record($this->project->id, groupingEnvelope(['exception' => ['type' => 'RuntimeException', 'message' => 'x']]));
    $staging = $record($this->project->id, groupingEnvelope(['environment' => 'staging', 'exception' => ['type' => 'RuntimeException', 'message' => 'x']]));
    $default = app(Fingerprinter::class)->fingerprint($this->project->id, groupingEnvelope(['exception' => ['type' => 'RuntimeException', 'message' => 'x']]));
    expect($prod->uuid)->not->toBe($staging->uuid)
        ->and($prod->fingerprint)->toBe(hash('sha256', $default."\x1fsplit\x1fproduction"));
});

it('previews which recent occurrences a rule would match', function (): void {
    $record = app(RecordOccurrence::class);
    $db = $record($this->project->id, groupingEnvelope());
    $record($this->project->id, groupingEnvelope());
    $record($this->project->id, groupingEnvelope(['exception' => ['type' => 'TypeError', 'message' => 'null given', 'frames' => [['file' => 'a.php', 'function' => 'b', 'in_app' => true]]]]));

    $preview = app(PreviewGroupingRule::class)($this->project, ['match_field' => 'message', 'pattern' => 'db-\d', 'action' => 'ignore']);

    expect($preview['scanned'])->toBe(3)
        ->and($preview['matched'])->toBe(2)
        ->and($preview['issues'])->toHaveCount(1)
        ->and($preview['issues'][0]['uuid'])->toBe($db->uuid)
        ->and($preview['issues'][0]['matched'])->toBe(2);

    expect(fn () => app(PreviewGroupingRule::class)($this->project, ['match_field' => 'message', 'pattern' => '(?=x)', 'action' => 'ignore']))
        ->toThrow(InvalidArgumentException::class);
});
