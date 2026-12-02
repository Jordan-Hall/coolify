<?php

use Livewire\Component;
use Tests\Support\ParityInventory;

/**
 * Every screen action, API route, MCP tool and application setting needs an answer in
 * kubernetes/parity.json, so a function upstream adds cannot be missed.
 */
function parityLedger(): array
{
    return json_decode(file_get_contents(base_path('kubernetes/parity.json')), true, flags: JSON_THROW_ON_ERROR);
}

trait ParityTraitFixture
{
    public function fromTrait() {}

    public function mountParityTraitFixture() {}
}

it('answers every function of Coolify', function () {
    expect(array_values(array_diff(ParityInventory::items(), array_keys(parityLedger()['items']))))->toBe([]);
});

it('answers no function that no longer exists', function () {
    expect(array_values(array_diff(array_keys(parityLedger()['items']), ParityInventory::items())))->toBe([]);
});

it('uses only complete answers, and every answer it has', function () {
    $ledger = parityLedger();

    foreach ($ledger['answers'] as $id => $answer) {
        expect(array_keys($answer))->toBe(['for', 'phase', 'text'], $id)
            ->and($answer['for'])->toBeIn(['pods', 'shared', 'docker'], $id)
            ->and($answer['phase'])->toBeIn(['0', '0b', '1', '2', '3', '3b', '4', '5', '5b', '6', '6b', '7', '7b', '8', '8a', '8b', '8c', '8d', '8e', '8f'], $id)
            ->and(trim($answer['text']))->not->toBe('', $id);
    }
    expect(array_values(array_unique($ledger['items'])))->toEqualCanonicalizing(array_keys($ledger['answers']));
});

it('names tests only for functions it answers', function () {
    $ledger = parityLedger();

    expect(array_diff(array_keys($ledger['tests']), array_keys($ledger['items'])))->toBe([]);
});

it('finds each kind of function once', function () {
    $items = ParityInventory::items();

    expect($items)->toContain('Screen Upgrade::upgrade', 'API POST api/v1/applications/public', 'MCP Deploy', 'App setting is_spa')
        ->toBe(array_values(array_unique($items)));
});

it('lists actions from traits and leaves out framework hooks', function () {
    $methods = ParityInventory::methods(new class extends Component
    {
        use ParityTraitFixture;

        public function mount() {}

        public function updatedName() {}

        public static function helper() {}

        protected function hidden() {}

        public function act() {}
    });

    expect($methods)->toBe(['act', 'fromTrait']);
});
