<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ServerInbound extends Model
{
    use HasFactory;
    protected $fillable = [
        'inbound',
        'server_id',
        'sub_template',
        'panel_inbound_id',
        'panel_remark',
        'protocol',
        'port',
        'type',
        'encryption',
        'security',
        'pbk',
        'fp',
        'sni',
        'sid',
        'spx',
        'pqv',
        'path',
        'host',
        'mode',
    ];

    public function scopeInSubscriptionOrder(Builder $query): Builder
    {
        return $query->select('server_inbounds.*')
            ->join('servers', 'servers.id', '=', 'server_inbounds.server_id')
            ->orderByRaw('CASE WHEN server_inbounds.position IS NULL THEN 1 ELSE 0 END')
            ->orderBy('server_inbounds.position')
            ->orderBy('servers.priority')
            ->orderBy('servers.id')
            ->orderBy('server_inbounds.id');
    }

    public function subscriptionLink(Devise $devise): string
    {
        $remark = $this->panel_remark;
        $name = $remark !== null ? rawurlencode($remark) : $this->server->flag.$this->server->name;
//        $hasFlag = $remark !== null
//            && preg_match('/[\x{1F1E6}-\x{1F1FF}]{2}|[🏁🚩🎌🏴🏳]/u', $remark) === 1;
//        $flag = $hasFlag ? '' : $this->server->flag;
        $template = $this->sub_template.'#'.$name;

        return str_replace('{uiid}', $devise->ui_id, $template);
    }

    public function server()
    {
        return $this->belongsTo(Server::class,'server_id','id');
    }
}
