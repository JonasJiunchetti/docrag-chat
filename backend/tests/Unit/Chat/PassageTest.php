<?php

use App\DataTransferObjects\Passage;

it('turns cosine distance into a 0–1 similarity score', function (float $distance, float $score) {
    expect(Passage::similarityFromDistance($distance))->toEqualWithDelta($score, 1e-9);
})->with([
    'identical' => [0.0, 1.0],
    'close' => [0.2, 0.8],
    'orthogonal' => [1.0, 0.0],
    'opposite is clamped' => [2.0, 0.0],
    'rounding below zero is clamped' => [-1e-7, 1.0],
]);
