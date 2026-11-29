<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema) {
        $schema->create('xn_chat_friend_codes', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->unsignedInteger('user_id')->primary();
            // Public discovery token, never an authentication/session credential.
            $t->string('token', 43)->unique('xn_friend_codes_token_uq');
            $t->dateTime('expires_at')->index('xn_friend_codes_expires_at_idx');
        });
        $schema->create('xn_chat_friend_relations', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->uuid('id')->primary();
            $t->unsignedInteger('low_id')->index('xn_friend_relations_low_id_idx');
            $t->unsignedInteger('high_id')->index('xn_friend_relations_high_id_idx');
            $t->unsignedInteger('from_id')->index('xn_friend_relations_from_id_idx');
            $t->unsignedInteger('to_id')->index('xn_friend_relations_to_id_idx');
            $t->string('state', 10)->index('xn_friend_relations_state_idx');
            $t->dateTime('created_at');
            $t->dateTime('expires_at')->nullable()->index('xn_friend_relations_expires_at_idx');
            $t->unique(['low_id', 'high_id'], 'xn_friend_pair_unique');
        });
    },
    'down' => function (Builder $schema) {
        $schema->dropIfExists('xn_chat_friend_relations');
        $schema->dropIfExists('xn_chat_friend_codes');
    },
];
