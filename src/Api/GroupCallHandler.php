<?php

namespace XN\Chat\Api;

use Flarum\Http\RequestUtil;
use Flarum\User\Exception\PermissionDeniedException;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use XN\Chat\GroupCallStore;
use XN\Chat\CallValidation as C;
use XN\Chat\Validation as V;

final class GroupCallHandler implements RequestHandlerInterface
{
    public function __construct(private GroupCallStore $store, private LoggerInterface $logger) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $actor = RequestUtil::getActor($request);
            if ($actor->isGuest()) throw new ApiError(401, 'unauthenticated', 'Authentication required.');
            $actor->assertCan('xnChat.use');
            $uid = (int) $actor->id;
            $method = strtoupper($request->getMethod());
            $this->store->rate($uid, $method !== 'GET');
            if (!preg_match('~/xn-chat/v1/group-calls(?<tail>/[^?]*)?$~D', $request->getUri()->getPath(), $match)) throw new ApiError(404, 'not_found', 'Route not found.');
            $path = $match['tail'] ?? '';
            if ($method === 'POST') {
                if (!preg_match('~^application/json(?:\s*;|$)~i', $request->getHeaderLine('Content-Type'))) throw new ApiError(415, 'unsupported_media_type', 'Use application/json.');
                $size = $request->getBody()->getSize();
                if (($size !== null && $size > 400000) || (int) $request->getHeaderLine('Content-Length') > 400000) throw new ApiError(413, 'request_too_large', 'Group call request exceeds size limit.');
                $body = $request->getParsedBody();
                if (!is_array($body) || array_is_list($body)) V::fail('Expected a JSON object.');
                $device = V::uuid($body['deviceId'] ?? null);
                if ($path === '') {
                    C::fields($body, ['id', 'conversationId', 'deviceId', 'mode', 'inviteeIds']);
                    if (!is_string($body['mode'] ?? null) || !is_array($body['inviteeIds'] ?? null)) V::fail('Invalid group call invitation.');
                    $result = $this->store->create($uid, V::uuid($body['id'] ?? null), V::conversationId($body['conversationId'] ?? null), $device, $body['mode'], $body['inviteeIds']);
                } elseif (preg_match('~^/([^/]+)/action$~D', $path, $ids)) {
                    C::fields($body, ['deviceId', 'action']);
                    if (!in_array($body['action'] ?? null, ['accept', 'reject', 'leave', 'heartbeat'], true)) V::fail('Invalid group call action.');
                    $result = $this->store->action($uid, V::uuid($ids[1]), $device, $body['action']);
                } elseif (preg_match('~^/([^/]+)/signals$~D', $path, $ids)) {
                    C::fields($body, ['deviceId', 'toUserId', 'kind', 'payload']);
                    if (!is_string($body['toUserId'] ?? null) || !preg_match('/^[1-9][0-9]{0,9}$/D', $body['toUserId']) || (int) $body['toUserId'] > 4294967295) V::fail('Invalid target user ID string.');
                    if (!is_string($body['kind'] ?? null) || !is_array($body['payload'] ?? null) || array_is_list($body['payload'])) V::fail('Invalid signal object.');
                    $result = $this->store->sendSignal($uid, V::uuid($ids[1]), $device, (int) $body['toUserId'], $body['kind'], $body['payload']);
                } else throw new ApiError(404, 'not_found', 'Route not found.');
            } elseif ($method === 'GET') {
                $query = $request->getQueryParams();
                $device = V::uuid($query['deviceId'] ?? null);
                if ($path === '') {
                    C::fields($query, ['deviceId']);
                    $result = $this->store->listing($uid, $device);
                } elseif (preg_match('~^/([^/]+)/signals$~D', $path, $ids)) {
                    // Core RouteHandlerFactory merges the matched {id} into query params.
                    C::fields($query, ['deviceId', 'after', 'id']);
                    $after = $query['after'] ?? '0';
                    if ((!is_string($after) && !is_int($after)) || !preg_match('/^(0|[1-9][0-9]{0,18})$/D', (string) $after) || (strlen((string) $after) === 19 && strcmp((string) $after, '9223372036854775807') > 0)) V::fail('Invalid signal cursor.');
                    $result = $this->store->signals($uid, V::uuid($ids[1]), $device, (string) $after);
                } else throw new ApiError(404, 'not_found', 'Route not found.');
            } else throw new ApiError(404, 'not_found', 'Route not found.');
            return new JsonResponse($result, 200, $this->headers());
        } catch (ApiError $e) {
            return $this->error($e->status, $e->errorCode, $e->getMessage());
        } catch (PermissionDeniedException $e) {
            return $this->error(403, 'forbidden', 'XN Chat permission required.');
        } catch (\Throwable $e) {
            $this->logger->error('XN Chat group call backend failure: '.get_class($e));
            return $this->error(500, 'internal_error', 'An internal error occurred.');
        }
    }
    private function headers(): array { return ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']; }
    private function error(int $status, string $code, string $message): ResponseInterface
    {
        $headers = $this->headers();
        if ($status === 429) $headers['Retry-After'] = '60';
        return new JsonResponse(['error' => ['code' => $code, 'message' => $message]], $status, $headers);
    }
}
