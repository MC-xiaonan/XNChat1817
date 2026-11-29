<?php

namespace XN\Chat\Api;

use Flarum\Http\RequestUtil;
use Flarum\Http\UrlGenerator;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use XN\Chat\ChatStore;
use XN\Chat\FriendStore;
use XN\Chat\Validation as V;

final class FriendHandler implements RequestHandlerInterface
{
    public function __construct(private FriendStore $store, private UrlGenerator $url, private LoggerInterface $logger) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $actor = RequestUtil::getActor($request);
            if ($actor->isGuest()) throw new ApiError(401, 'unauthenticated', 'Authentication required.');
            $actor->assertCan('xnChat.use');
            $method = strtoupper($request->getMethod());
            // Code issuance is a GET but consumes the stricter write bucket.
            $this->store->rate((int) $actor->id, $method !== 'GET' || str_ends_with($request->getUri()->getPath(), '/friend-code'));
            if (!preg_match('~/xn-chat/v1(/[^?]*)$~D', $request->getUri()->getPath(), $match)) throw new ApiError(404, 'not_found', 'Route not found.');
            $path = $match[1];
            $body = [];
            if ($method === 'POST') {
                if (!preg_match('~^application/json(?:\s*;|$)~i', $request->getHeaderLine('Content-Type'))) throw new ApiError(415, 'unsupported_media_type', 'Use application/json.');
                $size = $request->getBody()->getSize();
                if (($size !== null && $size > 2048) || (int) $request->getHeaderLine('Content-Length') > 2048) throw new ApiError(413, 'request_too_large', 'Friend request exceeds size limit.');
                $body = $request->getParsedBody();
                if (!is_array($body) || array_is_list($body)) V::fail('Expected a JSON object.');
            }
            $result = $this->store->atomic(function () use ($actor, $method, $path, $body) {
                FriendStore::prune($this->store->db());
                $uid = (int) $actor->id;
                if ($method === 'GET' && preg_match('~^/users/([^/]+)/friend-code$~D', $path, $ids)) {
                    $target = $this->visible($actor, self::userId($ids[1]));
                    $code = $this->store->code((int) $target->id);
                    $payload = json_encode(['type' => 'xn-chat/friend', 'version' => 1, 'server' => $this->url->to('api')->base(), 'token' => $code->token], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                    return ['code' => ['payload' => $payload, 'user' => self::userJson($target), 'expiresAt' => ChatStore::iso($code->expires_at)]];
                }
                if ($method === 'POST' && $path === '/friend-codes/resolve') {
                    self::fields($body, ['token']);
                    $token = $body['token'] ?? null;
                    if (!is_string($token) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $token)) V::fail('Invalid friend token.');
                    $code = $this->store->resolve($token);
                    return ['user' => self::userJson($this->visible($actor, (int) $code->user_id)), 'expiresAt' => ChatStore::iso($code->expires_at)];
                }
                if ($method === 'GET' && $path === '/friends') {
                    $users = $this->visibleUsers($actor, $this->store->friends($uid));
                    return ['friends' => array_values(array_map(self::userJson(...), $users))];
                }
                if ($method === 'GET' && $path === '/friend-requests') {
                    $rows = $this->store->requests($uid);
                    $ids = [$uid];
                    foreach ($rows as $row) { $ids[] = (int) $row->from_id; $ids[] = (int) $row->to_id; }
                    $users = $this->visibleUsers($actor, $ids);
                    $result = ['incoming' => [], 'outgoing' => []];
                    foreach ($rows as $row) {
                        if (!isset($users[(int) $row->from_id], $users[(int) $row->to_id])) continue;
                        $result[(int) $row->to_id === $uid ? 'incoming' : 'outgoing'][] = self::requestJson($row, $users);
                    }
                    return $result;
                }
                if ($method === 'POST' && $path === '/friend-requests') {
                    self::fields($body, ['userId']);
                    $target = $this->visible($actor, self::userId($body['userId'] ?? null));
                    $result = $this->store->create($uid, (int) $target->id);
                    return ['request' => self::requestJson($result['row'], [$uid => $actor, (int) $target->id => $target]), 'status' => $result['status']];
                }
                if ($method === 'POST' && preg_match('~^/friend-requests/([^/]+)/action$~D', $path, $ids)) {
                    self::fields($body, ['action']);
                    $action = $body['action'] ?? null;
                    if (!in_array($action, ['accept', 'reject', 'cancel'], true)) V::fail('Invalid friend request action.');
                    $row = $this->store->request($uid, V::uuid($ids[1]));
                    $this->visible($actor, (int) $row->from_id === $uid ? (int) $row->to_id : (int) $row->from_id);
                    return $this->store->action($uid, $row, $action);
                }
                if ($method === 'DELETE' && preg_match('~^/friends/([^/]+)$~D', $path, $ids)) {
                    $target = $this->visible($actor, self::userId($ids[1]));
                    return $this->store->remove($uid, (int) $target->id);
                }
                throw new ApiError(404, 'not_found', 'Route not found.');
            });
            return new JsonResponse($result, 200, $this->headers());
        } catch (ApiError $e) {
            return $this->error($e->status, $e->errorCode, $e->getMessage());
        } catch (PermissionDeniedException $e) {
            return $this->error(403, 'forbidden', 'XN Chat permission required.');
        } catch (\Throwable $e) {
            // Never log public lookup tokens, payloads or request bodies.
            $this->logger->error('XN Chat friend backend failure: '.get_class($e));
            return $this->error(500, 'internal_error', 'An internal error occurred.');
        }
    }
    private static function userId(mixed $id): int
    {
        if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,9}$/D', $id) || (int) $id > 4294967295) V::fail('Invalid user ID string.');
        return (int) $id;
    }
    private static function fields(array $body, array $allowed): void
    {
        if (array_diff(array_keys($body), $allowed)) V::fail('Unexpected fields.');
    }
    private function visible(User $actor, int $id): User
    {
        $target = User::whereVisibleTo($actor)->where('id', $id)->first();
        if (!$target || !$target->can('xnChat.use')) throw new ApiError(404, 'not_found', 'Resource not found.');
        return $target;
    }
    /** Keyed by ID; never return email, username, permissions or other private fields. */
    private function visibleUsers(User $actor, array $ids): array
    {
        $result = [];
        foreach (User::whereVisibleTo($actor)->whereIn('id', array_unique($ids))->orderBy('id')->get() as $user) {
            if ($user->can('xnChat.use')) $result[(int) $user->id] = $user;
        }
        return $result;
    }
    private static function userJson(User $user): array { return ['id' => (string) $user->id, 'displayName' => $user->display_name, 'avatarUrl' => $user->avatar_url]; }
    private static function requestJson(object $row, array $users): array
    {
        return ['id' => $row->id, 'fromUser' => self::userJson($users[(int) $row->from_id]), 'toUser' => self::userJson($users[(int) $row->to_id]), 'createdAt' => ChatStore::iso($row->created_at)];
    }
    private function headers(): array { return ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']; }
    private function error(int $status, string $code, string $message): ResponseInterface
    {
        $headers = $this->headers();
        if ($status === 429) $headers['Retry-After'] = '60';
        return new JsonResponse(['error' => ['code' => $code, 'message' => $message]], $status, $headers);
    }
}
