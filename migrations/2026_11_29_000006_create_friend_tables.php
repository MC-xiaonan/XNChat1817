<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema) {
        $schema->create('xn_chat_friend_codes', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->unsignedInteger('user_id')->primary();
            // Public discovery token, never an authentication/session credential.
            $t->string('token', 43)->unique();
            $t->dateTime('expires_at')->index();
        });
        $schema->create('xn_chat_friend_relations', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->uuid('id')->primary();
            $t->unsignedInteger('low_id')->index();
            $t->unsignedInteger('high_id')->index();
            $t->unsignedInteger('from_id')->index();
            $t->unsignedInteger('to_id')->index();
            $t->string('state', 10)->index();
            $t->dateTime('created_at');
            $t->dateTime('expires_at')->nullable()->index();
            $t->unique(['low_id', 'high_id'], 'xn_friend_pair_unique');
        });
    },
    'down' => function (Builder $schema) {
        $schema->dropIfExists('xn_chat_friend_relations');
        $schema->dropIfExists('xn_chat_friend_codes');
    },
];
