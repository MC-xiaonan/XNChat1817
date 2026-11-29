<?php

use Flarum\Extend;
use Illuminate\Console\Scheduling\Event;
use XN\Chat\Api\ChatHandler;
use XN\Chat\Api\CallHandler;
use XN\Chat\Api\GroupCallHandler;
use XN\Chat\Api\FriendHandler;
use XN\Chat\Console\CleanupCommand;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->css(__DIR__.'/less/forum.less')
        ->route('/chat', 'xn-chat.page')
        ->route('/chat/friends', 'xn-chat.friends'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/dist/admin.js'),
    (new Extend\Routes('api'))
        ->get('/xn-chat/v1/bootstrap', 'xn-chat.bootstrap', ChatHandler::class)
        ->post('/xn-chat/v1/devices', 'xn-chat.devices.create', ChatHandler::class)
        ->delete('/xn-chat/v1/devices/{id}', 'xn-chat.devices.delete', ChatHandler::class)
        ->get('/xn-chat/v1/users', 'xn-chat.users', ChatHandler::class)
        ->get('/xn-chat/v1/users/{id}/friend-code', 'xn-chat.friend-code', FriendHandler::class)
        ->post('/xn-chat/v1/friend-codes/resolve', 'xn-chat.friend-codes.resolve', FriendHandler::class)
        ->get('/xn-chat/v1/friends', 'xn-chat.friends.index', FriendHandler::class)
        ->delete('/xn-chat/v1/friends/{userId}', 'xn-chat.friends.delete', FriendHandler::class)
        ->get('/xn-chat/v1/friend-requests', 'xn-chat.friend-requests.index', FriendHandler::class)
        ->post('/xn-chat/v1/friend-requests', 'xn-chat.friend-requests.create', FriendHandler::class)
        ->post('/xn-chat/v1/friend-requests/{id}/action', 'xn-chat.friend-requests.action', FriendHandler::class)
        ->get('/xn-chat/v1/conversations', 'xn-chat.conversations.index', ChatHandler::class)
        ->post('/xn-chat/v1/conversations', 'xn-chat.conversations.create', ChatHandler::class)
        ->get('/xn-chat/v1/conversations/{id}/devices', 'xn-chat.conversations.devices', ChatHandler::class)
        ->patch('/xn-chat/v1/conversations/{id}', 'xn-chat.conversations.update', ChatHandler::class)
        ->post('/xn-chat/v1/attachments', 'xn-chat.attachments.create', ChatHandler::class)
        ->get('/xn-chat/v1/attachments/{id}', 'xn-chat.attachments.show', ChatHandler::class)
        ->post('/xn-chat/v1/attachments/{id}/ack', 'xn-chat.attachments.ack', ChatHandler::class)
        ->post('/xn-chat/v1/messages', 'xn-chat.messages.create', ChatHandler::class)
        ->get('/xn-chat/v1/inbox', 'xn-chat.inbox', ChatHandler::class)
        ->post('/xn-chat/v1/ack', 'xn-chat.ack', ChatHandler::class)
        ->post('/xn-chat/v1/calls', 'xn-chat.calls.create', CallHandler::class)
        ->get('/xn-chat/v1/calls', 'xn-chat.calls.index', CallHandler::class)
        ->post('/xn-chat/v1/calls/{id}/action', 'xn-chat.calls.action', CallHandler::class)
        ->get('/xn-chat/v1/calls/{id}/signals', 'xn-chat.calls.signals.index', CallHandler::class)
        ->post('/xn-chat/v1/calls/{id}/signals', 'xn-chat.calls.signals.create', CallHandler::class)
        ->post('/xn-chat/v1/group-calls', 'xn-chat.group-calls.create', GroupCallHandler::class)
        ->get('/xn-chat/v1/group-calls', 'xn-chat.group-calls.index', GroupCallHandler::class)
        ->post('/xn-chat/v1/group-calls/{id}/action', 'xn-chat.group-calls.action', GroupCallHandler::class)
        ->get('/xn-chat/v1/group-calls/{id}/signals', 'xn-chat.group-calls.signals.index', GroupCallHandler::class)
        ->post('/xn-chat/v1/group-calls/{id}/signals', 'xn-chat.group-calls.signals.create', GroupCallHandler::class),
    (new Extend\Console())->command(CleanupCommand::class)
        ->schedule(CleanupCommand::class, function (Event $event) { $event->everyFiveMinutes()->withoutOverlapping(); }),
    new Extend\Locales(__DIR__.'/locale'),
];
