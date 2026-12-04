<?php
namespace App\Services\Paument;

class FreeKassa
{
    public function paumentLink(int $summa, int $orderId, $currency = 'RUB')
    {
        $shopId = config('services.freekassa.shop_id');
        $secret_key = config('services.freekassa.secret_key');
        $link="https://pay.fk.money/?".http_build_query([
            'm'=>$shopId,
            'oa'=>$summa,
            'AMOUNT'=>$summa,
            'currency'=>$currency,
            'o'=>$orderId,
            'em'=>'fazanis@mail.ru',
            'us_user'=>1,
            'us_tarif'=>6,
            's'=>md5("$shopId:$summa:$secret_key:$currency:$orderId")
        ]);

        return $link;
    }

    public function hasValidNotificationSignature(array $notification): bool
    {
        $shopId = (string) config('services.freekassa.shop_id');
        $secret = (string) config('services.freekassa.notification_secret');

        if ($shopId === '' || $secret === '' || $notification['MERCHANT_ID'] !== $shopId) {
            return false;
        }

        $expected = md5(implode(':', [
            $shopId,
            $notification['AMOUNT'],
            $secret,
            $notification['MERCHANT_ORDER_ID'],
        ]));

        return hash_equals($expected, strtolower($notification['SIGN']));
    }
}
