<?php

use App\Models\Subscription;
use App\Models\Tariff;
use App\Models\User;

it('recognizes the type of the current subscription independently of other subscriptions', function () {
    $trial = Subscription::factory()->create(['type' => 'trial']);
    $paid = Subscription::factory()->create(['type' => 'pay']);

    expect($paid->isNotTrial())->toBeTrue()
        ->and($trial->isNotTrial())->toBeFalse();
});

it('accepts only trial tariffs for trial activation', function () {
    $user = User::factory()->create();
    $tariff = Tariff::factory()->create(['is_trial' => false]);

    $this->actingAs($user)
        ->get(route('cabinet.subscription.trial.activate', $tariff))
        ->assertNotFound();

    $this->assertDatabaseCount('subscriptions', 0);
});

it('uses the same trial activation rules from the legacy cabinet route', function () {
    $user = User::factory()->create();
    $tariff = Tariff::query()->where('is_trial', true)->firstOrFail();

    $this->actingAs($user)->get(route('cabinet.get_trial'))->assertRedirect();
    $this->get(route('cabinet.subscription.trial.activate', $tariff))->assertRedirect();

    $this->assertDatabaseHas('subscriptions', [
        'user_id' => $user->id,
        'tariff_id' => $tariff->id,
        'type' => 'trial',
        'status' => Subscription::STATUS_ACTIVE,
    ]);
    $this->assertDatabaseCount('subscriptions', 1);
});
