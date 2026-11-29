<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema) {
        $schema->create('xn_chat_group_calls', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('conversation_id')->index('xn_group_calls_conversation_id_idx');
            $t->unsignedInteger('creator_id');
            $t->string('mode', 5);
            $t->string('state', 10)->index('xn_group_calls_state_idx');
            $t->string('reason', 32)->nullable();
            $t->unsignedInteger('max_participants');
            $t->dateTime('created_at');
            $t->dateTime('ended_at')->nullable()->index('xn_group_calls_ended_at_idx');
            $t->unsignedInteger('signal_bytes')->default(0);
        });
        $schema->create('xn_chat_group_call_members', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->uuid('call_id');
            $t->unsignedInteger('user_id')->index('xn_group_call_members_user_id_idx');
            $t->uuid('device_id')->nullable();
            $t->string('state', 10)->index('xn_group_call_members_state_idx');
            $t->dateTime('joined_at')->nullable();
            $t->dateTime('heartbeat_at')->nullable();
            $t->primary(['call_id', 'user_id'], 'xn_gc_members_pk');
        });
        $schema->create('xn_chat_group_call_pairs', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->uuid('call_id');
            $t->unsignedInteger('low_id');
            $t->unsignedInteger('high_id');
            $t->primary(['call_id', 'low_id', 'high_id'], 'xn_gc_pairs_pk');
            foreach (['offer', 'answer'] as $kind) {
                $t->string($kind.'_digest', 64)->nullable();
                $t->unsignedBigInteger($kind.'_signal_id')->nullable();
            }
            $t->unsignedInteger('signal_count')->default(0);
            $t->unsignedInteger('signal_bytes')->default(0);
        });
        $schema->create('xn_chat_group_call_signals', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->bigIncrements('id');
            $t->uuid('call_id')->index('xn_group_call_signals_call_id_idx');
            $t->uuid('sender_device_id');
            $t->unsignedInteger('from_user_id');
            $t->unsignedInteger('to_user_id');
            $t->string('kind', 6);
            $t->mediumText('payload');
            $t->unsignedInteger('bytes');
            $t->dateTime('expires_at')->index('xn_group_call_signals_expires_at_idx');
            $t->index(['call_id', 'to_user_id', 'id'], 'xn_gc_signals_target');
        });
    },
    'down' => function (Builder $schema) {
        foreach (['signals', 'pairs', 'members'] as $suffix) $schema->dropIfExists('xn_chat_group_call_'.$suffix);
        $schema->dropIfExists('xn_chat_group_calls');
    },
];
