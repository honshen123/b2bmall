<?php

declare(strict_types=1);

namespace app\service\notify;

use app\integration\wechat\WechatMiniappClient;
use app\service\system\SystemConfigService;
use GuzzleHttp\Client;
use think\facade\Db;
use Throwable;

/**
 * 微信小程序服务通知推送与留痕服务
 */
final class WechatSubscribeService
{
    public function sendToStoreManager(int $storeId, string $sceneCode, string $bizNo, array $templateData, string $page = ''): void
    {
        $templateId = (new SystemConfigService())->getString("wx_tpl_{$sceneCode}", '');
        if ($templateId === '') {
            return;
        }

        $bind = Db::name('users')
            ->alias('u')
            ->join('user_wechat_binds wb', 'wb.user_id = u.id AND wb.app_type = "MINIAPP"')
            ->where('u.store_id', $storeId)
            ->where('u.role_type', 1)
            ->where('u.status', 1)
            ->field('u.id AS user_id, wb.openid')
            ->find();

        if (!$bind) {
            return;
        }

        $payload = [
            'touser'      => (string) $bind['openid'],
            'template_id' => $templateId,
            'page'        => $page,
            'data'        => $templateData,
        ];

        $sendStatus = 1;
        $errMsg = '';
        try {
            $accessToken = (new WechatMiniappClient())->getAccessToken();
            $http = new Client(['base_uri' => 'https://api.weixin.qq.com', 'timeout' => 10]);
            $resp = $http->post('/cgi-bin/message/subscribe/send', [
                'query' => ['access_token' => $accessToken],
                'json'  => $payload,
            ]);
            $res = json_decode((string) $resp->getBody(), true) ?: [];
            if ((int) ($res['errcode'] ?? -1) !== 0) {
                $sendStatus = 2;
                $errMsg = (string) ($res['errmsg'] ?? 'send_failed');
            }
        } catch (Throwable $e) {
            $sendStatus = 2;
            $errMsg = $e->getMessage();
        }

        Db::name('wechat_subscribe_logs')->insert([
            'store_id'    => $storeId,
            'user_id'     => (int) $bind['user_id'],
            'openid'      => (string) $bind['openid'],
            'scene_code'  => $sceneCode,
            'template_id' => $templateId,
            'biz_no'      => $bizNo,
            'payload_json'=> json_encode($payload, JSON_UNESCAPED_UNICODE),
            'send_status' => $sendStatus,
            'error_msg'   => mb_substr($errMsg, 0, 255),
            'created_at'  => date('Y-m-d H:i:s'),
        ]);
    }
}
