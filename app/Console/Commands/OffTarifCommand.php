<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Models\Subscription;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OffTarifCommand extends Command
{
    protected $signature = 'off:tarif';

    protected $description = 'Deactivate expired subscriptions';

    public function handle(): int
    {
        $expired = Subscription::query()
            ->where('status', Subscription::STATUS_ACTIVE)
            ->where('expires_at', '<=', now());

        $expired->eachById(function (Subscription $candidate) use ($expired) {
            DB::transaction(function () use ($candidate, $expired) {
                $subscription = (clone $expired)->lockForUpdate()->find($candidate->id);

                if ($subscription === null) {
                    return;
                }

                if ($subscription->type === 'pay') {
                    Payment::query()->create([
                        'user_id' => $subscription->user_id,
                        'tariff_id' => $subscription->tariff_id,
                        'amount' => $subscription->tariff->price,
                        'fk_order_id' => Str::random(10),
                        'status' => Subscription::STATUS_NOT_PAYMENT,
                    ]);
                }

                $subscription->update(['status' => Subscription::STATUS_INACTIVE]);
            });
        });

        return self::SUCCESS;
    }
}
