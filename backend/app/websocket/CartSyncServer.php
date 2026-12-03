<?php

declare(strict_types=1);

namespace app\websocket;

use app\common\service\JwtService;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\facade\Log;
use Throwable;
use Workerman\Connection\TcpConnection;
use Workerman\Lib\Timer;
use Workerman\Worker;

/**
 * 并发增强版 WebSocket 实时同步服务 (Workerman)
 * - 支持 H5 切换门店指令 switch_store（先退旧房间、校验授权、再进新房间，杜绝串店推送）
 * - 支持断线重连后客户端发 sync_check 比对 cart_version，服务端实时告知是否需全量拉取
 */
class CartSyncServer
{
    /** @var array<int, array<int, TcpConnection>> store_id => [conn_id => conn] */
    private array $storeRooms = [];

    public function start(): void
    {
        $host = (string) Config::get('websocket.host', '0.0.0.0');
        $port = (int) Config::get('websocket.port', 2346);
        $heartbeat = (int) Config::get('websocket.heartbeat_seconds', 55);

        $worker = new Worker("websocket://{$host}:{$port}");
        $worker->count = (int) Config::get('websocket.worker_count', 2);
        $worker->name = 'b2b-mall-ws';

        $worker->onWebSocketConnect = function (TcpConnection $conn): void {
            $this->handleHandshake($conn);
        };

        $worker->onMessage = function (TcpConnection $conn, string $raw): void {
            $conn->lastMessageTime = time();
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                return;
            }

            $type = (string) ($data['type'] ?? $data['event'] ?? '');
            if ($type === 'ping') {
                $conn->send(json_encode(['type' => 'pong', 'event' => 'pong', 'store_id' => (int) ($conn->storeId ?? 0), 'data' => ['store_id' => (int) ($conn->storeId ?? 0)], 'timestamp' => time()]));
                return;
            }

            // H5 切换门店：安全退旧房、验权、进新房
            if ($type === 'switch_store' && ($conn->terminal ?? '') === 'H5') {
                $newStoreId = (int) ($data['store_id'] ?? 0);
                if ($this->authorizeStoreForAdmin((int) $conn->actorId, (bool) $conn->isSuper, (int) $conn->dataScope, $newStoreId)) {
                    $this->leaveCurrentRoom($conn);
                    $conn->storeId = $newStoreId;
                    $this->storeRooms[$newStoreId][$conn->id] = $conn;
                    $serverVer = (int) Db::name('store_carts')->where('store_id', $newStoreId)->value('cart_version', 1);
                    $conn->send(json_encode([
                        'event'        => 'store_switched',
                        'store_id'     => $newStoreId,
                        'cart_version' => $serverVer,
                        'timestamp'    => time(),
                    ]));
                } else {
                    $conn->send(json_encode(['event' => 'error', 'message' => '无权切换至该门店']));
                }
                return;
            }

            // 断网重连版本比对
            if ($type === 'sync_check') {
                $storeId = (int) ($conn->storeId ?? 0);
                $clientVer = (int) ($data['cart_version'] ?? 0);
                $serverVer = (int) Db::name('store_carts')->where('store_id', $storeId)->value('cart_version', 1);
                $conn->send(json_encode([
                    'event'          => 'sync_check_result',
                    'store_id'       => $storeId,
                    'client_version' => $clientVer,
                    'server_version' => $serverVer,
                    'need_full_sync' => $clientVer !== $serverVer,
                    'timestamp'      => time(),
                ]));
            }
        };

        $worker->onClose = function (TcpConnection $conn): void {
            $this->leaveCurrentRoom($conn);
        };

        $worker->onWorkerStart = function (Worker $w) use ($heartbeat): void {
            Timer::add(15, static function () use ($w, $heartbeat): void {
                $now = time();
                foreach ($w->connections as $conn) {
                    $last = (int) ($conn->lastMessageTime ?? $now);
                    if ($now - $last > $heartbeat * 2) {
                        $conn->close();
                    }
                }
            });

            Timer::add(0.2, function () use ($w): void {
                $this->drainBroadcastQueue((int) $w->id);
            });
        };

        Worker::runAll();
    }

    public static function publishToStore(int $storeId, string $event, array $payload): void
    {
        $channel = (string) Config::get('websocket.pubsub_channel', 'b2b_mall:ws:broadcast');
        $normalizedEvent = str_replace('.', '_', $event);
        $message = json_encode([
            'store_id'  => $storeId,
            'type'      => $normalizedEvent,
            'event'     => $normalizedEvent,
            'raw_event' => $event,
            'data'      => $payload,
            'payload'   => $payload,
            'timestamp' => time(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        /** @var \Redis $redis */
        $redis = Cache::store('redis')->handler();
        $workerCount = max(1, (int) Config::get('websocket.worker_count', 2));
        for ($wid = 0; $wid < $workerCount; $wid++) {
            $workerChannel = "{$channel}:w{$wid}";
            $redis->rPush($workerChannel, (string) $message);
            $redis->expire($workerChannel, 300);
        }
    }

    private function handleHandshake(TcpConnection $conn): void
    {
        $token = (string) ($_GET['token'] ?? '');
        $requestedStoreId = (int) ($_GET['store_id'] ?? 0);

        try {
            $claims = (new JwtService())->parse($token);
            $terminal = (string) ($claims['terminal'] ?? '');
            $actorId = (int) ($claims['actor_id'] ?? 0);
            $jwtStoreId = (int) ($claims['store_id'] ?? 0);
            $isSuper = ((int) ($claims['is_super'] ?? 0)) === 1;
            $dataScope = (int) ($claims['data_scope'] ?? 2);

            if ($terminal === 'MINIAPP') {
                if ($jwtStoreId <= 0) {
                    $conn->close();
                    return;
                }
                $storeId = $jwtStoreId;
            } elseif ($terminal === 'H5' || $terminal === 'ADMIN') {
                if ($requestedStoreId <= 0 || !$this->authorizeStoreForAdmin($actorId, $isSuper, $dataScope, $requestedStoreId)) {
                    $conn->close();
                    return;
                }
                $storeId = $requestedStoreId;
            } else {
                $conn->close();
                return;
            }

            $conn->storeId = $storeId;
            $conn->terminal = $terminal;
            $conn->actorId = $actorId;
            $conn->isSuper = $isSuper;
            $conn->dataScope = $dataScope;
            $conn->lastMessageTime = time();
            $this->storeRooms[$storeId][$conn->id] = $conn;

            $serverVer = (int) Db::name('store_carts')->where('store_id', $storeId)->value('cart_version', 1);
            $conn->send(json_encode([
                'event'        => 'connected',
                'store_id'     => $storeId,
                'cart_version' => $serverVer,
                'timestamp'    => time(),
            ]));
        } catch (Throwable $e) {
            Log::channel('websocket')->warning('WsAuthFailed: ' . $e->getMessage());
            $conn->close();
        }
    }

    private function authorizeStoreForAdmin(int $adminId, bool $isSuper, int $dataScope, int $storeId): bool
    {
        if ($storeId <= 0) {
            return false;
        }
        if ($isSuper || $dataScope === 1) {
            return (bool) Db::name('stores')->where('id', $storeId)->where('status', 1)->find();
        }
        return (bool) Db::name('admin_store_scopes')
            ->where('admin_id', $adminId)
            ->where('store_id', $storeId)
            ->where('can_picking', 1)
            ->find();
    }

    private function leaveCurrentRoom(TcpConnection $conn): void
    {
        $storeId = (int) ($conn->storeId ?? 0);
        if ($storeId > 0 && isset($this->storeRooms[$storeId][$conn->id])) {
            unset($this->storeRooms[$storeId][$conn->id]);
            if (empty($this->storeRooms[$storeId])) {
                unset($this->storeRooms[$storeId]);
            }
        }
    }

    private function drainBroadcastQueue(int $workerId = 0): void
    {
        $channel = (string) Config::get('websocket.pubsub_channel', 'b2b_mall:ws:broadcast') . ':w' . $workerId;
        /** @var \Redis $redis */
        $redis = Cache::store('redis')->handler();

        for ($i = 0; $i < 50; $i++) {
            $raw = $redis->lPop($channel);
            if ($raw === false || $raw === null) {
                break;
            }
            $msg = json_decode((string) $raw, true);
            if (!is_array($msg)) {
                continue;
            }
            $storeId = (int) ($msg['store_id'] ?? 0);
            if ($storeId <= 0 || empty($this->storeRooms[$storeId])) {
                continue;
            }
            foreach ($this->storeRooms[$storeId] as $conn) {
                $conn->send((string) $raw);
            }
        }
    }
}
