<?php

use App\Http\Controllers\Admin\ConnectionController;
use App\Http\Controllers\Admin\TelegramProxyController;
use App\Http\Controllers\Admin\DevisController as AdminDevisController;
use App\Http\Controllers\Admin\ServerInboundController;
use App\Http\Controllers\Admin\UpdateGeoController;
use App\Http\Controllers\Cabinet\Auth\LoginController;
use App\Http\Controllers\Cabinet\DashboardController;
use App\Http\Controllers\Cabinet\DevisController;
use App\Http\Controllers\Cabinet\GetTrialController;
use App\Http\Controllers\Cabinet\Auth\SocialController;
use App\Http\Controllers\Cabinet\SubscriptionController;
use App\Http\Controllers\SubscriptPageController;
use App\Http\Controllers\WebhookController;
use App\Models\Devise;
use App\Models\Server;
use App\Models\ServerInbound;
use App\Models\Subscription;
use App\Models\TelegramProxy;
use App\Models\User;
use App\Services\Paument\FreeKassa;
use App\Services\Xui\XuiFactory;
use App\Services\XuiServices;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;



Route::prefix('/admin')->middleware('admin')->name('admin.')->group(function (){
    Route::get('/test', function () {
      $freekassa = new FreeKassa();
      dd($freekassa->paumentLink('100',12312312312));
    });
    Route::get('/testmail',function (){
        $to_name = 'Иван';
        $to_email = 'kravchuk001@gmail.com';
        $data = array('name'=>"Sam Jose", "body" => "Test mail");

        $r = Mail::send('emails.emails', $data, function($message) use ($to_name, $to_email) {
            $message->to($to_email, $to_name)->subject('Artisans Web Testing Mail');
            $message->from('admin@family-nett.ru','Artisans Web');
        });
        dd($r);
        return 'ok';
    })->name('test.mail');
    Route::get('/webhook-data',function(){
        dd(Cache::get('webhook'));
    });
    Route::get('/install-webhook',function (){
        $proxy = TelegramProxy::inRandomOrder()->first();
        $client = Http::withOptions($proxy?->httpOptions() ?? []);

        $r=$client->post("https://api.telegram.org/bot".env('TELEGRAM_BOT_TOKEN')."/setWebhook",[
        'url'=>env('APP_URL').'/api/webhook'

        ]);
        dd($r->json());
    })->name('install.webhook');
    Route::get('/update/geo',[UpdateGeoController::class,'index'])->name('update.geo');
    Route::get('/',\App\Http\Controllers\Admin\DashboardController::class)->name('dashboard');

    Route::resource('telegram-proxies', TelegramProxyController::class)->except(['create', 'show']);

    Route::get('/connections', [ConnectionController::class, 'index'])->name('connections.index');
    Route::patch('/connections/order', [ConnectionController::class, 'update'])->name('connections.update');

    Route::get('/servers/list',[\App\Http\Controllers\Admin\ServerController::class,'list'])->name('servers.list');
    Route::get('/server/deactivated/{server}',[\App\Http\Controllers\Admin\ServerController::class,'deactivated'])->name('server.deactivated');
    Route::get('/server/resetTraffik',[\App\Http\Controllers\Admin\ServerController::class,'resetTraffik'])->name('reset.traffik');
    Route::get('/server/updateconnect/{server}',[\App\Http\Controllers\Admin\ServerController::class,'updateconnect'])->name('server.updateconnect');
    Route::get('/server/{server}/resyncuser',[\App\Http\Controllers\Admin\ServerController::class,'resyncuser'])->name('servers.resyncuser');
    Route::post('/server/{server}/provision',[\App\Http\Controllers\Admin\ServerController::class,'addInbound'])->name('servers.addInbound');
    Route::post('/servers/reality-targets', [\App\Http\Controllers\Admin\ServerController::class, 'targets'])
        ->middleware('throttle:10,1')->name('servers.targets');
    Route::resource('/servers',\App\Http\Controllers\Admin\ServerController::class);
    Route::prefix('servers/{server}')->group(function () {
        Route::resource('server_inbounds', ServerInboundController::class);
    });
    Route::get('users/delete_not_devise', [\App\Http\Controllers\Admin\UserController::class, 'delete_not_devise'])
        ->name('delete_not_devise');
    Route::get('/users/list',[\App\Http\Controllers\Admin\UserController::class,'list'])->name('users.list');
    Route::resource('/users',\App\Http\Controllers\Admin\UserController::class);
    // Route::resource('/users/devises',AdminDevisController::class);
    Route::get('users/{user}/devices', [AdminDevisController::class, 'index'])
        ->name('devises.index');
    Route::get('users/{user}/devices/edit', [AdminDevisController::class, 'edit'])
        ->name('devises.edit');
    Route::get('users/{user}/devices/{device}', [AdminDevisController::class, 'create'])
        ->name('devises.show');
    Route::get('users/{user}/devices/create', [AdminDevisController::class, 'create'])
        ->name('devises.create');
    Route::post('users/{user}/devices/store', [AdminDevisController::class, 'store'])
        ->name('devises.store');
    Route::delete('users/devices/{device}/destroy', [AdminDevisController::class, 'destroy'])
        ->name('devises.destroy');

    Route::get('devices', [AdminDevisController::class, 'allDevise'])->name('all.devises');
    Route::resource('/tarrifs',\App\Http\Controllers\Admin\TarrifController::class);
});


Route::get('/cabinet/login', [LoginController::class,'index'])->name('login');
Route::post('/cabinet/register',[LoginController::class,'register'])->name('register');
Route::post('/cabinet/login/singin', [LoginController::class,'singin'])->name('login.singin');

Route::get('/email/verify/{id}/{hash}', function (Request $request) {

    $user = User::findOrFail($request->route('id'));



    if (! hash_equals(
        (string) $request->route('hash'),
        sha1($user->getEmailForVerification())
    )) {
        abort(403, 'Invalid verification link');
    }

    if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));
        }

    auth()->login($user);
    return redirect('/cabinet')->with('success','Email успешно активирован');
})
// ->middleware(['auth'])
->name('verification.verify');

Route::post('/verification/resend',function(Request $request){

    $user = User::where('email',$request->email)->first();


    event(new Registered($user));
    return redirect()->route('login')
            ->with(['success'=>"Проверьте email {$user->email} для подтверждения аккаунта"]);
})->name('verification.resend');
Route::get('/resend/password',function(){
    return view('cabinet.resend');
})->name('resend.password');
Route::post('/resend/password',function(Request $request){
    $user = User::where('email',$request->email)->first();
    dd($user);
})->name('resend.repassword');
Route::get('/auth/{provider}/redirect',[SocialController::class,'redirect'])->name('google.redirect');
Route::get('/auth/{provider}/callback',[SocialController::class,'callback']);


Route::prefix('/cabinet')->name('cabinet.')
->middleware('cabinet')
->group(function (){

    Route::get('/', [DashboardController::class,'index'])->name('dashboard');
    Route::get('/get_trial', GetTrialController::class)->name('get_trial');
    Route::get('/subscription', [SubscriptionController::class,'devises'])->name('subscription.devises');
    Route::resource('/devises', DevisController::class);

     Route::post('/logout',function(){
       auth()->logout();
       return redirect()->to('/cabinet');
    })->name('logout');

});

//require __DIR__.'/auth.php';
