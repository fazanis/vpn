<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TelegramProxy extends Model
{
    public const SCHEMES = ['http' => 'HTTP', 'https' => 'HTTPS', 'socks5h' => 'SOCKS5'];

    protected $fillable = ['scheme', 'host', 'port', 'username', 'password'];

    protected $hidden = ['password'];

    protected $casts = ['password' => 'encrypted'];

    public function httpOptions(): array
    {
//        $host = str_contains($this->host, ':') ? "[{$this->host}]" : $this->host;
//        $options = [
//            'proxy' => "{$this->scheme}://{$host}:{$this->port}",
//            'curl' => [CURLOPT_NOPROXY => ''],
//        ];
//
//        if ($this->username !== null) {
//            $options['curl'][CURLOPT_PROXYUSERNAME] = $this->username;
//            $options['curl'][CURLOPT_PROXYPASSWORD] = $this->password ?? '';
//        }


        return [$this->scheme.'://'.$this->username.':'.$this->password.'@'.$this->host.':'.$this->port];
    }
}
