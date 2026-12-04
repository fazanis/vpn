<?php

use App\Models\Subscription;
use Illuminate\Support\Carbon;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-15 12:00:00'));
});

it('succeeds when there are no expired active subscriptions', function () {
    $this->artisan('off:tarif')->assertSuccessful();

    $this->assertDatabaseCount('payments', 0);
});

it('deactivates all expired trial subscriptions in one run', function () {
    $subscriptions = Subscription::factory()->count(2)->create([
        'type' => 'trial',
        'status' => Subscription::STATUS_ACTIVE,
        'expires_at' => now()->subDay(),
    ]);

    $this->artisan('off:tarif')->assertSuccessful();

    foreach ($subscriptions as $subscription) {
        $this->assertDatabaseHas('subscriptions', [
            'id' => $subscription->id,
            'status' => Subscription::STATUS_INACTIVE,
        ]);
    }

    $this->assertDatabaseCount('payments', 0);
});

it('keeps a trial subscription active until its exact expiry time', function () {
    $subscription = Subscription::factory()->create([
        'type' => 'trial',
        'status' => Subscription::STATUS_ACTIVE,
        'expires_at' => now()->addHour(),
    ]);

    $this->artisan('off:tarif')->assertSuccessful();

    $this->assertDatabaseHas('subscriptions', [
        'id' => $subscription->id,
        'status' => Subscription::STATUS_ACTIVE,
    ]);
});

it('deactivates a trial subscription at its expiry time', function () {
    $subscription = Subscription::factory()->create([
        'type' => 'trial',
        'status' => Subscription::STATUS_ACTIVE,
        'expires_at' => now(),
    ]);

    $this->artisan('off:tarif')->assertSuccessful();

    $this->assertDatabaseHas('subscriptions', [
        'id' => $subscription->id,
        'status' => Subscription::STATUS_INACTIVE,
    ]);
    $this->assertDatabaseCount('payments', 0);
});
