<?php

namespace App\Http\Controllers\Cabinet;

use App\Http\Controllers\Controller;
use App\Http\Controllers\SubscriptPageController;
use App\Models\Tariff;
use Illuminate\Http\RedirectResponse;

class GetTrialController extends Controller
{
    public function __invoke(SubscriptPageController $subscriptions): RedirectResponse
    {
        $tariff = Tariff::query()->where('is_trial', true)->orderBy('id')->firstOrFail();

        return $subscriptions->trialActivate($tariff);
    }
}
