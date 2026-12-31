<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Server extends Model
{
    use HasFactory;
    protected $fillable=['name','type','ip','port','folder','flag','status','imbound','login','password','token','priority','reality_targets'];

    protected $casts = ['reality_targets' => 'array'];

    public function inboundProfile(string $network): array
    {
        $profile = config("xui.profiles.$network");
        $selected = $this->reality_targets[$network] ?? $profile['target'];
        // Presets are stored by name. Custom targets retain their verified SNI on retry.
        if (is_array($selected)) {
            $profile['target'] = $selected['target'];
            $profile['serverNames'] = $selected['serverNames'];
        } else {
            $profile['target'] = $selected;
            $profile['serverNames'] = config('xui.targets')[$selected]
                ?? throw new \RuntimeException('Выбранный Target отсутствует в конфигурации.');
        }
        $profile['remark'] = $this->reality_targets['remarks'][$network] ?? 'VLESS '.strtoupper($network);
        return $profile;
    }


    public function scopeActivate($query)
    {
        return $query->where('status', 'active');
    }

    public function inbounds(): HasMany
    {
        return $this->hasMany(ServerInbound::class,'server_id','id');
    }

    public function serverLink()
    {
        return $this->type.'://'.$this->ip.':'.$this->port.'/'.$this->folder;
    }
}
