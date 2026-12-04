<?php

namespace App\Http\Controllers;

use App\Models\Devise;
use App\Models\HappRouting;
use App\Models\Payment;
use App\Models\Server;
use App\Models\ServerInbound;
use App\Models\Subscription;
use App\Models\Tariff;
use App\Models\User;
use App\Services\Paument\FreeKassa;
use App\Services\Xui\XuiFactory;
use App\Services\XuiServices;
use Carbon\Carbon;
use DragonCode\Support\Facades\Helpers\Str;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

use function morphos\English\pluralize;

class SubscriptPageController extends Controller
{
    public function index(Request $request,$token,XuiFactory $factory)
    {

        $devise = Devise::query()->with('user')->where('ui_id',$token)->firstOrFail();


        $servers = Server::query()->activate()->orderBy('priority')
            ->get();
        $array=[];

        foreach ($servers as $server) {
            $xui= $factory->make($server);
            $array[] =$xui->subLink($server,$devise);
        }


        $subLink='';
        $text='';

        if(Carbon::now()->startOfDay()->diffInDays($devise->user?->subscription?->latest()->first()->expires_at?->startOfDay())<=1 && $devise->user->is_admin!=1  && !$devise->user->isAdminReferral()){
            $subLink.='vless://00000000-0000-0000-0000-000000000000@127.0.0.1:1'
                .'?type=tcp'
                ."&encryption=none#Подписка скоро истечет \n";
            $text = 'Подписка скоро истечет';
        }
        foreach ($array as $sub) {
            foreach ($sub as $item){
                $subLink.= $item."\n";
            }
        }


        $routing = HappRouting::query()->where('is_active',1)->latest()->first();

        if($routing){
            $route= 'happ://routing/onadd/'.base64_encode($routing->rout);
        }else{
            $route= 'happ://routing/off';
        }
        $subscription=$devise->user?->subscription?->latest()->first();


        $expire=$subscription ? Carbon::parse($subscription?->expires_at)->timestamp : Carbon::now()->addDay(30)->timestamp;

        if($subscription?->status!=1 && $devise->user->is_admin!=1 && !$devise->user->isAdminReferral()){
            $template = 'vless://00000000-0000-0000-0000-000000000000@127.0.0.1:1'
                .'?type=tcp'
                .'&encryption=none#';
            $subLink=$template
                ."⏰ Подписка закончилась \n";
            $subLink.=$template
                .'💳 Продлите на сайте'."\n";
            $subLink.=$template.'🌐 '.env('APP_URL');
        }
//        dd($subLink);
        $userAgent = $request->header('User-Agent');
            if (str_contains($userAgent, 'Happ')  ||
                str_contains($userAgent, 'V2Ray') ||
                str_contains($userAgent, 'v2ray')
                ) {
                return response($route."\n".$subLink)
                    ->header('Content-Type', 'text/plain')
                    ->header('Cache-Control', 'no-store')
                    ->header('Profile-Title', env('APP_NAME'))
                    ->header('Subscription-userinfo', 0)
                    ->header('support-url', 'https://t.me/'.env('TELEGRAM_BOT_NAME').'?start='.$devise->user->ui_id)
                    ->header('announce', 'Если не работает нажмите 🔄'.$text)
                    ->header('profile-web-page-url', env('APP_URL').'/sub/'.$token)
                    ->header('Profile-Update-Interval', '1')
                    ->header('subscription-userinfo','upload=0; download='.$devise->trafik.'; total=0; expire='.$expire);
                    // ->header('subscription-userinfo','upload=0; download=20000; total=0; expire='. Carbon::parse($user->subscription->expires_at)->timestamp);

            }


            $userAgent = request()->header('User-Agent');

            if (str_contains($userAgent, 'Android')) {
                $platform = 'Android';
            } elseif (str_contains($userAgent, 'iPhone') || str_contains($userAgent, 'iPad')) {
                $platform = 'iOS';
            } elseif (str_contains($userAgent, 'Windows')) {
                $platform = 'Windows';
            } else {
                $platform = 'Other';
            }



            $url=env('APP_URL').'/sub/'.$token;

            $happLink ='happ://add/' . env('APP_URL').'/sub/'.$token;
            $v2Link =env('APP_URL').'/sub/'.$token;
            $tg_bot = 'https://t.me/'.env('TELEGRAM_BOT_NAME').'?start='.$devise->user->ui_id;

            return view('vpn.connect', [
                'devise'=>$devise,
                'url' => $url,
                'happLink' => $happLink,
                'v2Link' => $v2Link,
                'platform'=>$platform,
                'tg_bot'=>$tg_bot
            ]);


    }

    public function happConnect(Request $request,$token)
    {
        $servers = Server::where('status','active')->orderBy('priority')->get();
        $user = User::where('ui_id',$token)->first();
        $hasTrial = Subscription::where('user_id', $user->id)->where('type', 'trial')->first();

        $xuiServices = new XuiServices();
        $result=[];

        foreach($servers as $server){
            if(!$xuiServices->clientExists($server,$user)){
                $xuiServices->addClient($server,$user);
            }
            $result[]= $xuiServices->getConnect($server,$user).'#'.$server->name.''.$server->flag;
            $traff=+$xuiServices->clientTraffikById($server,$user)['obj'][0]['allTime'];
        }
      $result = implode("\n", $result);

      return response(base64_encode($result))
            ->header('Content-Type', 'text/plain')
            ->header('Cache-Control', 'no-store')
            ->header('Profile-Title', 'FamiliVpn')
            ->header('Subscription-userinfo', 0)
            ->header('announce', 'Если не работает нажмите 🔄')
            ->header('profile-web-page-url', env('APP_URL').'/sub/'.$token)
            ->header('support-url', 'https://t.me/True2VpnBot')
            ->header('Profile-Update-Interval', '1')
            ->header('subscription-userinfo','upload=0; download='.$traff.'; total=0; expire='. Carbon::parse($user->subscription->expires_at)->timestamp);

    }

    public function trialActivate(Tariff $tarif): RedirectResponse
    {
        abort_unless($tarif->is_trial, 404);

        return DB::transaction(function () use ($tarif) {
            $user = User::query()->lockForUpdate()->findOrFail(auth()->id());

            $hasTrial = Subscription::query()
                ->where('type', 'trial')
                ->where('user_id', $user->id)
                ->exists();

            if ($hasTrial) {
                return back()->with('error', 'Пробный периуд уже был ативирован, подберите другой тариф');
            }

            Subscription::query()->create([
                'type' => 'trial',
                'tariff_id' => $tarif->id,
                'max_devices' => $tarif->max_devices,
                'days' => $tarif->duration_days,
                'user_id' => $user->id,
                'key' => '',
                'status' => Subscription::STATUS_ACTIVE,
                'expires_at' => now()->addDays($tarif->duration_days),
            ]);

            return back()->with('success', 'Пробный периуд ативирован.');
        });
    }

    public function buy(Request $request, Tariff $tariff, User $user, FreeKassa $kassa): RedirectResponse
    {
        abort_unless($user->is($request->user()), 403);
        abort_if($tariff->is_trial, 404);

        return DB::transaction(function () use ($tariff, $user, $kassa) {
            User::query()->lockForUpdate()->findOrFail($user->id);
            $subscription = $user->notTrialSubscription()->lockForUpdate()->first();

            if ($subscription?->expires_at > now()) {
                return redirect()->route('cabinet.dashboard')
                    ->with('warning', 'У вас еще действует активная подписка. Сменить тариф можно будет после того как она истечет');
            }

            $subscription ??= new Subscription([
                'type' => 'pay',
                'user_id' => $user->id,
                'key' => '',
            ]);
            $subscription->fill([
                'tariff_id' => $tariff->id,
                'status' => Subscription::STATUS_NOT_PAYMENT,
                'max_devices' => $tariff->max_devices,
                'days' => $tariff->duration_days,
                'expires_at' => null,
            ])->save();

            $payment = Payment::query()->create([
                'user_id' => $user->id,
                'tariff_id' => $tariff->id,
                'fk_order_id' => Str::random(16),
                'amount' => $tariff->price,
                'status' => Subscription::STATUS_NOT_PAYMENT,
                'paid_at' => null,
            ]);

            return redirect()->away($kassa->paumentLink($payment->amount, $payment->id));
        });
    }

    public function success(Request $request)
    {
        $payment = \App\Models\Payment::query()->where('id',$request->MERCHANT_ORDER_ID)->firstOrFail();
        return view('cabinet.paymnet.success',compact('payment'));
    }
    public function status(Payment $payment)
    {
        abort_unless(
            $payment->user_id === auth()->id(),
            403
        );

        return response()->json([
            'status' => match (true) {
                $payment->paid_at !== null => 'paid',
                $payment->status === -1 => 'failed',
                default => 'pending',
            },
        ]);
    }

    public function events(Request $request, FreeKassa $kassa): Response
    {
        $notification = validator($request->all(), [
            'MERCHANT_ID' => ['required', 'string'],
            'MERCHANT_ORDER_ID' => ['required', 'integer', 'min:1'],
            'AMOUNT' => ['required', 'regex:/^\d+(?:\.\d{1,2})?$/D'],
            'intid' => ['required', 'integer', 'min:1'],
            'SIGN' => ['required', 'regex:/^[a-f0-9]{32}$/iD'],
        ]);

        if ($notification->fails() || !$kassa->hasValidNotificationSignature($notification->validated())) {
            return response('false', 403);
        }

        $data = $notification->validated();

        return DB::transaction(function () use ($data) {
            $order = Payment::query()->lockForUpdate()->find($data['MERCHANT_ORDER_ID']);

            if ($order === null || $order->amount != $data['AMOUNT']) {
                return response('false', 400);
            }

            if ($order->paid_at !== null && (string) $order->intid === (string) $data['intid']) {
                return response('YES');
            }

            if ($order->paid_at !== null || (int) $order->status !== Subscription::STATUS_NOT_PAYMENT) {
                return response('false', 409);
            }

            $subscription = Subscription::query()
                ->where('user_id', $order->user_id)
                ->where('tariff_id', $order->tariff_id)
                ->where('type', 'pay')
                ->where('status', Subscription::STATUS_NOT_PAYMENT)
                ->lockForUpdate()
                ->first();

            if ($subscription === null) {
                return response('false', 409);
            }

            $paidAt = now();
            $remainingDays = 0;
            foreach ($order->user->activeSubscriptions()->where('status', Subscription::STATUS_ACTIVE)->get() as $active) {
                $remainingDays += $paidAt->copy()->startOfDay()->diffInDays($active->expires_at->copy()->startOfDay());
            }

            $subscription->update([
                'status' => Subscription::STATUS_ACTIVE,
                'expires_at' => $paidAt->copy()->addDays($subscription->days + $remainingDays),
            ]);
            $order->update([
                'intid' => $data['intid'],
                'status' => Subscription::STATUS_ACTIVE,
                'paid_at' => $paidAt,
            ]);

            return response('YES');
        }, 3);
    }

    public function extend(Request $request, Tariff $tariff, User $user, FreeKassa $kassa)
    {
        abort_unless($user->is($request->user()), 403);
        abort_if($tariff->is_trial, 404);

        $payment = DB::transaction(function () use ($user, $tariff) {
            $subscription = $user->notTrialSubscription()->lockForUpdate()->firstOrFail();
            abort_if(
                $subscription->status == Subscription::STATUS_ACTIVE && $subscription->expires_at > now(),
                409
            );

            $subscription->update([
                'tariff_id' => $tariff->id,
                'days' => $tariff->duration_days,
                'max_devices' => $tariff->max_devices,
                'status' => Subscription::STATUS_NOT_PAYMENT,
            ]);

            return Payment::query()->create([
                'user_id' => $user->id,
                'tariff_id' => $tariff->id,
                'fk_order_id' => Str::random(16),
                'amount' => $tariff->price,
                'status' => Subscription::STATUS_NOT_PAYMENT,
                'paid_at' => null,
            ]);
        });

        return redirect()->away($kassa->paumentLink($payment->amount, $payment->id));
    }
    public function pay(Request $request, Payment $payment, FreeKassa $kassa)
    {
        $user = $request->user();
        abort_unless((int) $payment->user_id === $user->id, 403);

        DB::transaction(function () use ($user, $payment) {
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            abort_unless(
                $payment->paid_at === null && (int) $payment->status === Subscription::STATUS_NOT_PAYMENT,
                409
            );

            $subscription = $user->notTrialSubscription()
                ->where('tariff_id', $payment->tariff_id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_if(
                $subscription->status == Subscription::STATUS_ACTIVE && $subscription->expires_at > now(),
                409
            );

            $subscription->update(['status' => Subscription::STATUS_NOT_PAYMENT]);
        });

        return redirect()->away($kassa->paumentLink($payment->amount, $payment->id));
    }
}
