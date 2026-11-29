<?php

namespace XN\Chat\Api;

use Flarum\Http\RequestUtil;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use XN\Chat\ChatStore;
use XN\Chat\Validation as V;

final class ChatHandler implements RequestHandlerInterface
{
    public function __construct(private ChatStore $store, private LoggerInterface $logger) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $actor = RequestUtil::getActor($request);
            if ($actor->isGuest()) throw new ApiError(401, 'unauthenticated', 'Authentication required.');
            $actor->assertCan('xnChat.use');
            $method = strtoupper($request->getMethod());
            $this->store->rate((int) $actor->id, $method !== 'GET');
            if (!preg_match('~/xn-chat/v1(/[^?]*)$~D', $request->getUri()->getPath(), $match)) throw new ApiError(404, 'not_found', 'Route not found.');
            $path = $match[1];
            if ($method !== 'GET' && $method !== 'DELETE') {
                if (!preg_match('~^application/json(?:\\s*;|$)~i', $request->getHeaderLine('Content-Type'))) throw new ApiError(415, 'unsupported_media_type', 'Use application/json.');
                $size = $request->getBody()->getSize();
                if (($size !== null && $size > 48000000) || (int) $request->getHeaderLine('Content-Length') > 48000000) throw new ApiError(413, 'request_too_large', 'Request exceeds 48 MB.');
            }
            $body = $request->getParsedBody();
            if ($method !== 'GET' && $method !== 'DELETE' && (!is_array($body) || array_is_list($body))) V::fail('Expected a JSON object.');
            $body = is_array($body) ? $body : [];
            $query = $request->getQueryParams();
            $uid = (int) $actor->id;
            $result = match (true) {
                $method === 'GET' && $path === '/bootstrap' => $this->bootstrap($uid),
                $method === 'POST' && $path === '/devices' => $this->registerDevice($uid, $body),
                $method === 'DELETE' && preg_match('~^/devices/([^/]+)$~D', $path, $ids) === 1 => $this->revokeDevice($uid, $ids[1]),
                $method === 'GET' && $path === '/users' => $this->users($actor, $query['q'] ?? ''),
                $method === 'GET' && $path === '/conversations' => $this->conversations($uid),
                $method === 'POST' && $path === '/conversations' => $this->createConversation($uid, $body),
                $method === 'GET' && preg_match('~^/conversations/([1-9][0-9]*)/devices$~D', $path, $ids) === 1 => $this->conversationDevices($uid, $ids[1]),
                $method === 'PATCH' && preg_match('~^/conversations/([1-9][0-9]*)$~D', $path, $ids) === 1 => $this->updateConversation($uid, $ids[1], $body),
                $method === 'POST' && $path === '/attachments' => $this->uploadAttachment($uid, $body),
                $method === 'GET' && preg_match('~^/attachments/([^/]+)$~D', $path, $ids) === 1 => $this->getAttachment($uid, $ids[1], $query['deviceId'] ?? null),
                $method === 'POST' && preg_match('~^/attachments/([^/]+)/ack$~D', $path, $ids) === 1 => $this->ackAttachment($uid, $ids[1], $body),
                $method === 'POST' && $path === '/messages' => $this->send($uid, $body),
                $method === 'GET' && $path === '/inbox' => $this->inbox($uid, $query['deviceId'] ?? null),
                $method === 'POST' && $path === '/ack' => $this->ack($uid, $body),
                default => throw new ApiError(404, 'not_found', 'Route not found.'),
            };
            return new JsonResponse($result, 200, ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
        } catch (ApiError $e) {
            return $this->error($e->status, $e->errorCode, $e->getMessage());
        } catch (PermissionDeniedException $e) {
            return $this->error(403, 'forbidden', 'XN Chat permission required.');
        } catch (\Throwable $e) {
            // Do not log request bodies, ciphertext, keys or query parameters.
            $this->logger->error('XN Chat backend failure: '.get_class($e));
            return $this->error(500, 'internal_error', 'An internal error occurred.');
        }
    }

    private function error(int $status, string $code, string $message): ResponseInterface
    {
        $headers = ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'];
        if ($status === 429) $headers['Retry-After'] = '60';
        return new JsonResponse(['error' => ['code' => $code, 'message' => $message]], $status, $headers);
    }

    private function db() { return $this->store->db; }
    private function missing(): never { throw new ApiError(404, 'not_found', 'Resource not found.'); }
    private function conflict(string $message): never { throw new ApiError(409, 'conflict', $message); }

    private function deviceJson(object $device): array
    {
        return ['id' => $device->id, 'userId' => (string) $device->user_id, 'publicKey' => json_decode($device->public_key, true, 512, JSON_THROW_ON_ERROR), 'label' => $device->label];
    }

    private function bootstrap(int $uid): array
    {
        return ['userId' => (string) $uid, 'limits' => ['messageTtlHours' => ChatStore::TTL_HOURS, 'maxMessageBytes' => ChatStore::MAX_MESSAGE_BYTES, 'maxGroupMembers' => ChatStore::MAX_GROUP_MEMBERS, 'maxPreviewBytes' => ChatStore::MAX_PREVIEW_BYTES, 'maxOriginalBytes' => ChatStore::MAX_ORIGINAL_BYTES, 'attachmentTtlHours' => ChatStore::ATTACHMENT_TTL_HOURS],
            'devices' => $this->db()->table('xn_chat_devices')->where('user_id', $uid)->whereNull('revoked_at')->orderBy('id')->get()->map(fn ($d) => $this->deviceJson($d))->all()];
    }

    private function activeDevice(int $uid, mixed $id): object
    {
        $device = $this->db()->table('xn_chat_devices')->where('id', V::uuid($id))->where('user_id', $uid)->whereNull('revoked_at')->first();
        if (!$device) $this->missing();
        return $device;
    }

    private function registerDevice(int $uid, array $body): array
    {
        $id = V::uuid($body['id'] ?? null);
        $label = V::text($body['label'] ?? null, 100);
        $key = json_encode(V::publicKey($body['publicKey'] ?? null), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        return $this->store->atomic(function () use ($uid, $id, $label, $key) {
            $existing = $this->db()->table('xn_chat_devices')->where('id', $id)->first();
            if ($existing) {
                if ((int) $existing->user_id !== $uid || $existing->revoked_at !== null || $existing->public_key !== $key) $this->conflict('Device UUID is unavailable; register a fresh UUID for a new key.');
                $this->db()->table('xn_chat_devices')->where('id', $id)->update(['label' => $label]);
            } else {
                if ($this->db()->table('xn_chat_devices')->where('user_id', $uid)->count() >= ChatStore::MAX_DEVICE_RECORDS) throw new ApiError(422, 'device_record_limit', 'Device registration record limit reached.');
                if ($this->db()->table('xn_chat_devices')->where('user_id', $uid)->whereNull('revoked_at')->count() >= ChatStore::MAX_DEVICES) throw new ApiError(422, 'device_limit', 'Too many active devices.');
                $this->db()->table('xn_chat_devices')->insert(['id' => $id, 'user_id' => $uid, 'label' => $label, 'public_key' => $key, 'created_at' => ChatStore::now()]);
            }
            return $this->deviceJson($this->activeDevice($uid, $id));
        });
    }

    private function revokeDevice(int $uid, string $id): array
    {
        return $this->store->atomic(function () use ($uid, $id) {
            $id = V::uuid($id);
            $device = $this->db()->table('xn_chat_devices')->where('id', $id)->where('user_id', $uid)->first();
            if (!$device) $this->missing();
            $this->db()->table('xn_chat_devices')->where('id', $id)->update(['revoked_at' => ChatStore::now()]);
            \XN\Chat\GroupCallStore::prune($this->db());
            $this->db()->table('xn_chat_deliveries')->where('device_id', $id)->delete();
            $this->db()->table('xn_chat_attachment_grants')->where('device_id', $id)->delete();
            $this->store->collectAttachments();
            return ['ok' => true];
        });
    }

    private function userJson(User $user): array
    {
        return ['id' => (string) $user->id, 'displayName' => $user->display_name, 'avatarUrl' => $user->avatar_url];
    }

    private function users(User $actor, mixed $q): array
    {
        (new \XN\Chat\FriendStore($this->store))->rate((int) $actor->id, false);
        $q = V::text($q, 100, true);
        if ($q === '') return ['users' => []];
        // Search is xnChat.use-gated, not public. Respect extension visibility scopes.
        $users = User::whereVisibleTo($actor)->whereRaw("username LIKE ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%'])->orderBy('id')->limit(20)->get();
        return ['users' => $users->filter(fn ($u) => $u->can('xnChat.use'))->values()->map(fn ($u) => $this->userJson($u))->all()];
    }

    private function memberIds(string|int $cid): array
    {
        return $this->db()->table('xn_chat_members')->where('conversation_id', $cid)->orderBy('user_id')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    private function conversation(int $uid, string|int $id): object
    {
        $row = $this->db()->table('xn_chat_conversations')->where('id', $id)->first();
        if (!$row || !$this->db()->table('xn_chat_members')->where('conversation_id', $id)->where('user_id', $uid)->exists()) $this->missing();
        return $row;
    }

    private function conversationJson(object $row): array
    {
        $users = User::whereIn('id', $this->memberIds($row->id))->orderBy('id')->get();
        return ['id' => (string) $row->id, 'type' => $row->type, 'title' => $row->title, 'ownerId' => (string) $row->owner_id, 'members' => $users->map(fn ($u) => $this->userJson($u))->all()];
    }

    private function conversations(int $uid): array
    {
        return $this->store->atomic(function () use ($uid) {
            $ids = $this->db()->table('xn_chat_members')->where('user_id', $uid)->pluck('conversation_id');
            return ['conversations' => $this->db()->table('xn_chat_conversations')->whereIn('id', $ids)->orderByDesc('id')->get()->map(fn ($row) => $this->conversationJson($row))->all()];
        });
    }

    private function validateMembers(array $ids): void
    {
        $users = User::whereIn('id', $ids)->get();
        if (count($ids) !== $users->count()) V::fail('One or more users are unavailable.');
        foreach ($users as $user) {
            if (!$user->can('xnChat.use')) V::fail('One or more users are unavailable.');
        }
    }

    private function capacity(array $ids): void
    {
        foreach ($ids as $id) {
            if ($this->db()->table('xn_chat_members')->where('user_id', $id)->count() >= ChatStore::MAX_CONVERSATIONS) throw new ApiError(422, 'conversation_limit', 'A member has reached the conversation limit.');
        }
    }

    private function createConversation(int $uid, array $body): array
    {
        $type = $body['type'] ?? null;
        if (!in_array($type, ['direct', 'group'], true)) V::fail('Invalid conversation type.');
        $title = V::text($body['title'] ?? '', 200, true);
        $ids = array_values(array_unique(array_merge([$uid], V::ids($body['memberIds'] ?? []))));
        sort($ids, SORT_NUMERIC);
        if (($type === 'direct' && count($ids) !== 2) || count($ids) < 2 || count($ids) > ChatStore::MAX_GROUP_MEMBERS) V::fail('Invalid conversation member count.');
        return $this->store->atomic(function () use ($uid, $type, $title, $ids) {
            $this->validateMembers($ids);
            if ($type === 'direct') {
                $candidates = $this->db()->table('xn_chat_conversations')->where('type', 'direct')->whereIn('id', $this->db()->table('xn_chat_members')->where('user_id', $uid)->pluck('conversation_id'))->get();
                foreach ($candidates as $row) if ($this->memberIds($row->id) === $ids) return ['conversation' => $this->conversationJson($row)];
            }
            $this->capacity($ids);
            $id = $this->db()->table('xn_chat_conversations')->insertGetId(['type' => $type, 'title' => $title, 'owner_id' => $uid, 'created_at' => ChatStore::now()]);
            foreach ($ids as $member) $this->db()->table('xn_chat_members')->insert(['conversation_id' => $id, 'user_id' => $member]);
            return ['conversation' => $this->conversationJson($this->conversation($uid, $id))];
        });
    }

    private function conversationDevices(int $uid, string $cid): array
    {
        return $this->store->atomic(function () use ($uid, $cid) {
            $this->conversation($uid, $cid);
            $members = $this->memberIds($cid);
            $this->validateMembers($members);
            return ['devices' => $this->db()->table('xn_chat_devices')->whereIn('user_id', $members)->whereNull('revoked_at')->orderBy('id')->get()->map(fn ($d) => $this->deviceJson($d))->all()];
        });
    }

    private function updateConversation(int $uid, string $cid, array $body): array
    {
        $add = V::ids($body['addMemberIds'] ?? []);
        $remove = V::ids($body['removeMemberIds'] ?? []);
        if (array_intersect($add, $remove)) V::fail('A member cannot be added and removed together.');
        $title = array_key_exists('title', $body) ? V::text($body['title'], 200, true) : null;
        return $this->store->atomic(function () use ($uid, $cid, $add, $remove, $title) {
            $row = $this->conversation($uid, $cid);
            if ((int) $row->owner_id !== $uid) throw new ApiError(403, 'forbidden', 'Only the conversation owner may edit it.');
            if ($row->type !== 'group') V::fail('Direct conversations cannot be edited.');
            if (in_array($uid, $remove, true)) V::fail('The owner cannot be removed.');
            $old = $this->memberIds($cid);
            $members = array_values(array_unique(array_merge(array_diff($old, $remove), $add)));
            if (count($members) < 2 || count($members) > ChatStore::MAX_GROUP_MEMBERS) V::fail('Invalid group size.');
            $this->validateMembers(array_values(array_diff($members, $old)));
            $this->capacity(array_values(array_diff($members, $old)));
            if ($title !== null) $this->db()->table('xn_chat_conversations')->where('id', $cid)->update(['title' => $title]);
            foreach (array_diff($old, $members) as $id) {
                $this->db()->table('xn_chat_members')->where('conversation_id', $cid)->where('user_id', $id)->delete();
                // Removed members cannot retrieve still-pending conversation ciphertext.
                $this->db()->table('xn_chat_deliveries')->where('conversation_id', $cid)->where('recipient_id', $id)->delete();
                $this->db()->table('xn_chat_attachment_grants')->where('conversation_id', $cid)->where('recipient_id', $id)->delete();
            }
            $this->store->collectAttachments();
            foreach (array_diff($members, $old) as $id) $this->db()->table('xn_chat_members')->insert(['conversation_id' => $cid, 'user_id' => $id]);
            \XN\Chat\GroupCallStore::prune($this->db());
            return ['conversation' => $this->conversationJson($this->conversation($uid, $cid))];
        });
    }

    private function attachmentJson(object $row, bool $includeCiphertext = true): array
    {
        $attachment = ['id' => $row->id, 'variant' => $row->variant, 'expiresAt' => ChatStore::iso($row->expires_at)];
        if ($includeCiphertext) $attachment += ['iv' => $row->iv, 'ciphertext' => $row->ciphertext];
        return ['attachment' => $attachment];
    }

    private function uploadAttachment(int $uid, array $body): array
    {
        if (array_diff(array_keys($body), ['id', 'conversationId', 'senderDeviceId', 'variant', 'iv', 'ciphertext'])) V::fail('Only encrypted attachment fields are accepted.');
        $id = V::uuid($body['id'] ?? null);
        $cid = V::conversationId($body['conversationId'] ?? null);
        $senderDeviceId = V::uuid($body['senderDeviceId'] ?? null);
        $variant = $body['variant'] ?? null;
        if (!in_array($variant, ['preview', 'original'], true)) V::fail('Invalid attachment variant.');
        V::base64($body['iv'] ?? null, 12, 12);
        $bytes = strlen(V::base64($body['ciphertext'] ?? null, 16, ($variant === 'preview' ? ChatStore::MAX_PREVIEW_BYTES : ChatStore::MAX_ORIGINAL_BYTES) + 16));
        return $this->store->atomic(function () use ($uid, $body, $id, $cid, $senderDeviceId, $variant, $bytes) {
            $this->store->prune();
            $this->conversation($uid, $cid);
            $this->activeDevice($uid, $senderDeviceId);
            $existing = $this->db()->table('xn_chat_attachments')->where('id', $id)->first();
            if ($existing) {
                if ((int) $existing->sender_id !== $uid || $existing->sender_device_id !== $senderDeviceId || (string) $existing->conversation_id !== $cid || $existing->variant !== $variant || $existing->iv !== $body['iv'] || $existing->ciphertext !== $body['ciphertext']) $this->conflict('Attachment UUID already used with a different payload.');
                return $this->attachmentJson($existing, false);
            }
            // Separate quota, counting decoded ciphertext once (tag included), not each grant.
            $live = $this->db()->table('xn_chat_attachments')->where('expires_at', '>', ChatStore::now());
            if ((int) (clone $live)->sum('bytes') + $bytes > ChatStore::ATTACHMENT_GLOBAL_BYTES || (int) (clone $live)->where('sender_id', $uid)->sum('bytes') + $bytes > ChatStore::ATTACHMENT_SENDER_BYTES) throw new ApiError(429, 'attachment_quota', 'Encrypted attachment byte quota exceeded.');
            $row = ['id' => $id, 'conversation_id' => $cid, 'sender_id' => $uid, 'sender_device_id' => $senderDeviceId, 'variant' => $variant, 'iv' => $body['iv'], 'ciphertext' => $body['ciphertext'], 'bytes' => $bytes, 'message_id' => null, 'created_at' => ChatStore::now(), 'expires_at' => gmdate('Y-m-d H:i:s', time() + ChatStore::ATTACHMENT_ORPHAN_HOURS * 3600)];
            $this->db()->table('xn_chat_attachments')->insert($row);
            return $this->attachmentJson((object) $row, false);
        });
    }

    /** Must run under the shared lock. Uploader access is limited to the actual sending device. */
    private function authorizedAttachment(int $uid, string $id, object $device): object
    {
        $row = $this->db()->table('xn_chat_attachments')->where('id', V::uuid($id))->where('expires_at', '>', ChatStore::now())->first();
        if (!$row) $this->missing();
        $this->conversation($uid, $row->conversation_id);
        if ((int) $row->sender_id === $uid && $row->sender_device_id === $device->id) return $row;
        if ($row->message_id === null || !$this->db()->table('xn_chat_attachment_grants')->where('attachment_id', $row->id)->where('device_id', $device->id)->where('recipient_id', $uid)->exists()) $this->missing();
        return $row;
    }

    private function getAttachment(int $uid, string $id, mixed $deviceId): array
    {
        return $this->store->atomic(function () use ($uid, $id, $deviceId) {
            return $this->attachmentJson($this->authorizedAttachment($uid, $id, $this->activeDevice($uid, $deviceId)));
        });
    }

    private function ackAttachment(int $uid, string $id, array $body): array
    {
        if (array_diff(array_keys($body), ['deviceId'])) V::fail('Only deviceId is accepted.');
        $id = V::uuid($id);
        return $this->store->atomic(function () use ($uid, $id, $body) {
            $device = $this->activeDevice($uid, $body['deviceId'] ?? null);
            // Idempotent, including after the final grant deletes the asset. Never
            // creates a grant or treats a message ACK as an attachment ACK.
            $row = $this->db()->table('xn_chat_attachments')->where('id', $id)->whereNotNull('message_id')->where('expires_at', '>', ChatStore::now())->first();
            $deleted = 0;
            if ($row && $this->db()->table('xn_chat_members')->where('conversation_id', $row->conversation_id)->where('user_id', $uid)->exists()) {
                $deleted = $this->db()->table('xn_chat_attachment_grants')->where('attachment_id', $id)->where('device_id', $device->id)->where('recipient_id', $uid)->delete();
            }
            $this->store->collectAttachments();
            return ['ok' => true, 'deleted' => $deleted];
        });
    }

    /** Under atomic(), before the message/grant inserts. */
    private function messageAttachments(int $uid, string $id, string $cid, string $senderDeviceId, array $attachmentIds, bool $sendOriginal): \Illuminate\Support\Collection
    {
        $assets = $this->db()->table('xn_chat_attachments')->whereIn('id', $attachmentIds)->where('expires_at', '>', ChatStore::now())->get();
        if ($assets->count() !== count($attachmentIds)) $this->missing();
        $variants = [];
        foreach ($assets as $asset) {
            if ((int) $asset->sender_id !== $uid || $asset->sender_device_id !== $senderDeviceId || (string) $asset->conversation_id !== $cid) $this->missing();
            if ($asset->message_id !== null && $asset->message_id !== $id) $this->conflict('Attachment is already bound to another message.');
            $variants[] = $asset->variant;
        }
        sort($variants, SORT_STRING);
        if ($attachmentIds && $variants !== ($sendOriginal ? ['original', 'preview'] : ['preview'])) V::fail('Images require one preview and an original only when sendOriginal is true.');
        return $assets;
    }

    private function send(int $uid, array $body): array
    {
        if (array_diff(array_keys($body), ['id', 'conversationId', 'senderDeviceId', 'envelopes', 'attachmentIds', 'sendOriginal'])) V::fail('Only encrypted envelope and attachment reference fields are accepted.');
        $attachmentIds = V::attachmentIds(array_key_exists('attachmentIds', $body) ? $body['attachmentIds'] : []);
        $sendOriginal = array_key_exists('sendOriginal', $body) ? $body['sendOriginal'] : false;
        if (!is_bool($sendOriginal) || ($sendOriginal && count($attachmentIds) !== 2) || (!$sendOriginal && count($attachmentIds) > 1)) V::fail('Invalid original attachment selection.');
        $id = V::uuid($body['id'] ?? null);
        $senderDeviceId = V::uuid($body['senderDeviceId'] ?? null);
        $cid = $body['conversationId'] ?? null;
        if ((!is_int($cid) && !is_string($cid)) || !preg_match('/^[1-9][0-9]{0,18}$/D', (string) $cid)) V::fail('Invalid conversation identifier.');
        $cid = (string) $cid;
        $envelopes = $body['envelopes'] ?? null;
        if (!is_array($envelopes) || !array_is_list($envelopes) || count($envelopes) > ChatStore::MAX_GROUP_MEMBERS * ChatStore::MAX_DEVICES - 1) V::fail('Invalid envelope list.');
        $byDevice = [];
        $total = 0;
        foreach ($envelopes as $env) {
            if (!is_array($env) || array_diff(array_keys($env), ['deviceId', 'iv', 'ciphertext'])) V::fail('Invalid envelope.');
            $deviceId = V::uuid($env['deviceId'] ?? null);
            if (isset($byDevice[$deviceId])) V::fail('Duplicate recipient device.');
            V::base64($env['iv'] ?? null, 12, 12);
            $bytes = strlen(V::base64($env['ciphertext'] ?? null, 16, ChatStore::MAX_MESSAGE_BYTES));
            $total += $bytes + 12;
            $byDevice[$deviceId] = ['iv' => $env['iv'], 'ciphertext' => $env['ciphertext'], 'bytes' => $bytes + 12];
        }
        if ($total > ChatStore::SENDER_BYTES) throw new ApiError(413, 'message_too_large', 'Envelope batch exceeds sender quota.');
        ksort($byDevice, SORT_STRING);
        $digest = hash('sha256', json_encode([$cid, $senderDeviceId, $byDevice, $attachmentIds, $sendOriginal], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        // Preserve pre-attachment text-message retry tombstones across upgrades.
        // Never accept a legacy digest for a request carrying attachment semantics.
        $legacyDigest = !$attachmentIds && !$sendOriginal ? hash('sha256', json_encode([$cid, $senderDeviceId, $byDevice], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) : null;
        return $this->store->atomic(function () use ($uid, $id, $cid, $senderDeviceId, $byDevice, $total, $digest, $legacyDigest, $attachmentIds, $sendOriginal) {
            $this->store->prune();
            $existing = $this->db()->table('xn_chat_messages')->where('id', $id)->first();
            if ($existing) {
                if ((int) $existing->sender_id !== $uid || (!hash_equals($existing->digest, $digest) && ($legacyDigest === null || !hash_equals($existing->digest, $legacyDigest)))) $this->conflict('Message UUID already used with a different payload.');
                return ['messageId' => $id, 'accepted' => true];
            }
            $this->conversation($uid, $cid);
            $sender = $this->activeDevice($uid, $senderDeviceId);
            $members = $this->memberIds($cid);
            $this->validateMembers($members);
            $targets = $this->db()->table('xn_chat_devices')->whereIn('user_id', $members)->whereNull('revoked_at')->where('id', '!=', $senderDeviceId)->orderBy('id')->get();
            $recipientUsers = $targets->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->all();
            if (array_diff($members, [$uid], $recipientUsers)) throw new ApiError(409, 'recipient_unavailable', 'Every other conversation member must register an active device before sending.');
            $required = $targets->pluck('id')->all();
            sort($required, SORT_STRING);
            if ($required !== array_keys($byDevice)) throw new ApiError(409, 'device_set_changed', 'Envelope devices must exactly match all active conversation devices except the sender; refresh device list and re-encrypt.');
            $assets = $this->messageAttachments($uid, $id, $cid, $senderDeviceId, $attachmentIds, $sendOriginal);
            $now = ChatStore::now();
            // Quotas count decoded ciphertext + IV, not DB/index/base64 overhead.
            $live = $this->db()->table('xn_chat_deliveries')->where('expires_at', '>', $now);
            $globalBytes = (int) (clone $live)->sum('bytes');
            $senderBytes = (int) (clone $live)->where('sender_id', $uid)->sum('bytes');
            if ($globalBytes + $total > ChatStore::GLOBAL_BYTES || $senderBytes + $total > ChatStore::SENDER_BYTES) throw new ApiError(429, 'queue_quota', 'Encrypted queue byte quota exceeded.');
            $expires = gmdate('Y-m-d H:i:s', time() + ChatStore::TTL_HOURS * 3600);
            $this->db()->table('xn_chat_messages')->insert(['id' => $id, 'sender_id' => $uid, 'conversation_id' => $cid, 'digest' => $digest, 'created_at' => $now, 'expires_at' => $expires]);
            $assetExpires = gmdate('Y-m-d H:i:s', time() + ChatStore::ATTACHMENT_TTL_HOURS * 3600);
            foreach ($assets as $asset) {
                $this->db()->table('xn_chat_attachments')->where('id', $asset->id)->update(['message_id' => $id, 'expires_at' => $assetExpires]);
                foreach ($targets as $target) $this->db()->table('xn_chat_attachment_grants')->insert(['attachment_id' => $asset->id, 'device_id' => $target->id, 'recipient_id' => $target->user_id, 'conversation_id' => $cid]);
            }
            foreach ($targets as $target) {
                $env = $byDevice[$target->id];
                $this->db()->table('xn_chat_deliveries')->insert(['message_id' => $id, 'conversation_id' => $cid, 'sender_id' => $uid, 'sender_device_id' => $senderDeviceId, 'sender_public_key' => $sender->public_key, 'device_id' => $target->id, 'recipient_id' => $target->user_id, 'iv' => $env['iv'], 'ciphertext' => $env['ciphertext'], 'bytes' => $env['bytes'], 'created_at' => $now, 'expires_at' => $expires]);
            }
            return ['messageId' => $id, 'accepted' => true];
        });
    }

    private function inbox(int $uid, mixed $deviceId): array
    {
        return $this->store->atomic(function () use ($uid, $deviceId) {
            $device = $this->activeDevice($uid, $deviceId);
            $rows = $this->db()->table('xn_chat_deliveries')->where('device_id', $device->id)->where('recipient_id', $uid)->where('expires_at', '>', ChatStore::now())->whereIn('conversation_id', $this->db()->table('xn_chat_members')->where('user_id', $uid)->pluck('conversation_id'))->orderBy('id')->limit(100)->get();
            return ['messages' => $rows->map(fn ($r) => ['id' => (string) $r->id, 'messageId' => $r->message_id, 'conversationId' => (string) $r->conversation_id, 'senderId' => (string) $r->sender_id, 'senderDeviceId' => $r->sender_device_id, 'senderPublicKey' => json_decode($r->sender_public_key, true, 512, JSON_THROW_ON_ERROR), 'iv' => $r->iv, 'ciphertext' => $r->ciphertext, 'createdAt' => ChatStore::iso($r->created_at), 'expiresAt' => ChatStore::iso($r->expires_at)])->all()];
        });
    }

    private function ack(int $uid, array $body): array
    {
        $ids = $body['deliveryIds'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > 500) V::fail('Invalid delivery identifier list.');
        foreach ($ids as $id) if ((!is_string($id) && !is_int($id)) || !preg_match('/^[1-9][0-9]{0,18}$/D', (string) $id)) V::fail('Invalid delivery identifier.');
        return $this->store->atomic(function () use ($uid, $body, $ids) {
            $device = $this->activeDevice($uid, $body['deviceId'] ?? null);
            $deleted = $this->db()->table('xn_chat_deliveries')->where('device_id', $device->id)->where('recipient_id', $uid)->whereIn('id', $ids)->delete();
            return ['ok' => true, 'deleted' => $deleted];
        });
    }
}
