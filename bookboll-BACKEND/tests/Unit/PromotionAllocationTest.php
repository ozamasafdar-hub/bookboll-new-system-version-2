<?php

use App\Support\PromotionAllocation;

it('conserves collected principal for each approved funding policy', function ($owned, $funded, $expected) {
    $q = PromotionAllocation::quote(10000, 1000, 20, $owned, $funded);
    expect([$q['customer_minor'], $q['bookboll_minor'], $q['provider_minor']])->toBe($expected)
        ->and($q['customer_minor'])->toBe($q['bookboll_minor'] + $q['provider_minor']);
})->with([[false, false, [9000, 1800, 7200]], [false, true, [9000, 1000, 8000]], [true, true, [9000, 9000, 0]]]);

it('caps company-funded external promotions without manufacturing provider money', function () {
    $q = PromotionAllocation::quote(10000, 9000, 5, false, true);
    expect($q['discount_minor'])->toBe(500)->and($q['bookboll_minor'])->toBe(0)->and($q['provider_minor'])->toBe(9500);
});

it('allocates exact minor units across unequal and tiny items', function () {
    expect(PromotionAllocation::distribute(1000, [100, 9900]))->toBe([10,990]);
    expect(PromotionAllocation::distribute(5, [1,1,1]))->toBe([1,1,1]);
    foreach ([0,1,5,997,1001] as $amount) {
        $weights=[1,3,17,233,747]; $parts=PromotionAllocation::distribute($amount,$weights);
        expect(array_sum($parts))->toBe(min($amount,array_sum($weights)));
        foreach ($parts as $i=>$value) expect($value)->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual($weights[$i]);
    }
});
