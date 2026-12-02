<?php

use Livewire\Component;
use Livewire\Mechanisms\ExtendBlade\ExtendBlade;

it('starts without a component that failed to render in the test before', function () {
    expect(ExtendBlade::isRenderingLivewireComponent())->toBeFalse();
    app(ExtendBlade::class)->startLivewireRendering(new class extends Component {});
    expect(ExtendBlade::isRenderingLivewireComponent())->toBeTrue();
})->repeat(2);
