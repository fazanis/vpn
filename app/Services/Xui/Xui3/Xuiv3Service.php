<?php

namespace App\Services\Xui\Xui3;

use Illuminate\Support\Facades\Log;
use App\Models\Devise;
use App\Models\Server;
use App\Models\ServerInbound;
use App\Services\Xui\DTO\ServerStatusDTO;
use App\Services\Xui\HttpClient;
use App\Services\Xui\Services\BaseService;
use App\Services\Xui\XuiClient;
use App\Services\Xui\XuiBase;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Psy\Util\Str;

class Xuiv3Service extends XuiBase
{
    protected function deviseEmail($devise)
    {
        return $devise->ui_name;
    }



    public function createClient(Server $server, Devise $devise)
    {

        $inbounds = $this->getInbounds($server);
        if (!$inbounds) {
            return;
        }

        $this->addClientToInbounds($server, $devise, collect($inbounds->json('obj'))->pluck('id')->all());
    }

    private function addClientToInbounds(Server $server, Devise $devise, array $inboundIds): ?Response
    {
        $data = [
            "client" => [
                "email" => $this->deviseEmail($devise),
                "totalGB" => 0,
                "expiryTime" => 0,
                "tgId" => 0,
                "limitIp" => 0,
                "enable" => true,
                "subId"=>$devise->ui_id,
                "auth"=>$devise->ui_id,
                "id"=>$devise->ui_id,
            ]];
        $data['inboundIds'] = $inboundIds;

        return $this->http->request('post', $server, 'panel/api/clients/add', $data);
    }

    public function deleteClient(Server $server, Devise $devise)
    {
        $this->http->request('post', $server, "panel/api/clients/del/" . $this->deviseEmail($devise));
    }

    public function delAllClients(Server $server)
    {
        foreach ($server->inbounds as $inbound) {
            $this->http->request('post', $server, "panel/api/inbounds/{$inbound->inbound}/delAllClients");
        };

    }

    public function getTraffik(Server $server)
    {
        $response = $this->http->request('get',$server,"panel/api/clients/list");
        if (!$response) {
            return [];
        }

        $obj = $response->json('obj') ?? [];
        $result = [];

        foreach ($obj as $inbound) {
            $email = $inbound['uuid'] ?? '';
            $total = ($inbound['traffic']['up'] ?? 0) + ($inbound['traffic']['down'] ?? 0);
            if (!isset($result[$email])) {
                $result[$email] = 0;
            }

            $result[$email]=$total;
        }
        return $result;
    }

    public function subLink(Server $server,Devise $devise)
    {
        $links=[];
        foreach ($server->load('inbounds')->inbounds as $inbound) {
            if ($inbound->sub_template){
                $links[] = $inbound->setRelation('server', $server)->subscriptionLink($devise);
            }
        }

        return $links;
    }
    public function connectionTemplates(Server $server, array $inbounds): ?array
    {
        $templates = [];
        $seenIds = [];

        foreach ($inbounds as $inbound) {
            if (!is_array($inbound)) {
                return null;
            }
            $id = filter_var($inbound['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || isset($seenIds[$id])) {
                return null;
            }
            $seenIds[$id] = true;
            if (($inbound['enable'] ?? true) === false) {
                continue;
            }

            $links = $this->linksForInbound($server, $id);
            if ($links === null) {
                return null;
            }

            $remark = is_string($inbound['remark'] ?? null) ? trim($inbound['remark']) : '';
            foreach ($links as $link) {
                $templates[] = [
                    'panel_inbound_id' => $id,
                    'panel_remark' => $remark === '' ? null : $remark,
                    'sub_template' => $link,
                ];
            }
        }

        return $templates;
    }

    private function linksForInbound(Server $server, int $inboundId): ?array
    {
        $uuid = str()->uuid()->toString();
        $device = new Devise(['ui_id' => $uuid, 'ui_name' => 'settings-'.$uuid]);

        try {
            $created = $this->addClientToInbounds($server, $device, [$inboundId]);
            if (!$created?->successful() || $created->json('success') !== true) {
                return null;
            }

            $response = $this->http->request('get', $server, "panel/api/clients/subLinks/{$uuid}");
            $links = $response?->json('obj');
            if (!$response?->successful() || $response->json('success') !== true || !is_array($links) || !$links) {
                return null;
            }

            $templates = [];
            foreach ($links as $link) {
                if (!is_string($link)) {
                    return null;
                }
                $link = explode('#', $link, 2)[0];
                if (!str_contains($link, $uuid)) {
                    return null;
                }
                $templates[] = str_replace($uuid, '{uiid}', $link);
            }

            return array_values(array_unique($templates));
        } finally {
            $this->deleteClient($server, $device);
        }
    }

    public function online(Server $server){
        $response= $this->http->request(
            'post',
            $server,
            'panel/api/clients/onlines',
        );
        if ($response==null) {
            return [
                'sertverIp'=>$server->ip.' '.$server->name,
                'users'=>[],
                'count'=>0
            ];
        }

        return [
            'sertverIp'=>$server->ip.' '.$server->name,
            'users'=>$response->json('obj'),
            'count'=>count($response->json('obj') ?? [])
        ];
    }
    public function resetAllTraffics(Server $server)
    {
        $this->http->request('post', $server,'panel/api/clients/resetAllTraffics');
    }
    private function keyPair(Server $server, string $operation, array $fields): array
    {
        $context = ['server_id' => $server->id, 'operation' => $operation];
        Log::debug('Requesting REALITY keys', $context);
        $response = $this->http->request('get', $server, "panel/api/server/$operation");
        $keys = $response?->json('obj');
        if (!$response?->successful() || $response->json('success') !== true || !is_array($keys)
            || !collect($fields)->every(fn ($key) => is_string($keys[$key] ?? null) && trim($keys[$key]) !== '')) {
            Log::error('Invalid panel key response', $context);
            throw new \RuntimeException("Не удалось получить ключи $operation.");
        }
        Log::debug('Received REALITY keys', $context);
        return $keys;
    }

    public function createInbound(Server $server, string $network, int $port): ?Response
    {
        $profile = $server->inboundProfile($network);
        Log::debug('Building inbound', ['profile' => $network]);
        $x = $this->keyPair($server, 'getNewX25519Cert', ['privateKey', 'publicKey']);
        $ml = $this->keyPair($server, 'getNewmldsa65', ['seed', 'verify']);
        $transport = $profile['transport'];
        if ($network === 'xhttp') {
            $transport['headers'] = (object) $transport['headers'];
        }
        $stream = [
            'network' => $network,
            $network.'Settings' => $transport,
            'security' => 'reality',
            'realitySettings' => [
                'show' => false, 'xver' => 0, 'maxTimediff' => 0,
                'minClientVer' => '', 'maxClientVer' => '',
                'target' => $profile['target'], 'serverNames' => $profile['serverNames'],
                'shortIds' => array_map(fn ($size) => bin2hex(random_bytes($size)), range(1, 8)),
                'privateKey' => $x['privateKey'], 'mldsa65Seed' => $ml['seed'],
                'settings' => [
                    'publicKey' => $x['publicKey'], 'mldsa65Verify' => $ml['verify'],
                    'fingerprint' => 'firefox', 'serverName' => '', 'spiderX' => $profile['spiderX'],
                ],
            ],
        ];
        $settings = ['clients' => [], 'decryption' => 'none', 'encryption' => 'none'] + ($profile['settings'] ?? []);
        $context = ['server_id' => $server->id, 'port' => $port];
        Log::debug('Posting inbound', $context);
        $response = $this->http->request('post', $server, 'panel/api/inbounds/add', [
            'remark' => $profile['remark'], 'enable' => true,
            'protocol' => 'vless', 'listen' => '', 'port' => $port, 'tag' => "in-$port-tcp",
            'settings' => json_encode($settings, JSON_THROW_ON_ERROR),
            'streamSettings' => json_encode($stream, JSON_THROW_ON_ERROR),
            'sniffing' => '{"enabled":false}',
        ]);
        if (!$response?->successful() || $response->json('success') !== true) {
            Log::error('Panel did not confirm inbound', $context);
        } else {
            Log::debug('Panel accepted inbound', $context);
        }
        return $response;
    }

    public function getSubLinksFromImbaund($serverInbound)
    {
        dd($serverInbound);
    }
    private function parseSubTeplate(string $rawLink): string
    {
        $parts = parse_url($rawLink);

        $uuid = $parts['user'] ?? null;   // то, что между // и @
        $tag  = isset($parts['fragment']) ? rawurldecode($parts['fragment']) : null;

        $template = $rawLink;

        // Заменяем именно найденную строку, а не по regex —
        // parse_url уже сказал нам точное значение, так что str_replace безопасен
        if ($uuid !== null) {
            $template = str_replace('//' . $uuid . '@', '//{uuid}@', $template);
        }

        if (isset($parts['fragment'])) {
            $template = str_replace('#' . $parts['fragment'], '#{tag}', $template);
        }

        return $template;
    }

    public function allLink($server)
    {
        $response = $this->http->request('get', $server, 'panel/api/inbounds/allLinks');
        dd($response->json());
    }
}
