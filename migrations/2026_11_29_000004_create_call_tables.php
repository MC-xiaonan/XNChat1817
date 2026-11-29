<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema) {
        $schema->create('xn_chat_calls', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('conversation_id')->index('xn_calls_conversation_id_idx');
            $t->unsignedInteger('caller_id')->index('xn_calls_caller_id_idx');
            $t->unsignedInteger('callee_id')->index('xn_calls_callee_id_idx');
            $t->uuid('caller_device_id');
            $t->uuid('callee_device_id')->nullable();
            $t->string('mode', 5);
            $t->string('state', 10)->index('xn_calls_state_idx');
            $t->string('reason', 32)->nullable();
            $t->dateTime('created_at');
            $t->dateTime('accepted_at')->nullable();
            $t->dateTime('ended_at')->nullable()->index('xn_calls_ended_at_idx');
            $t->dateTime('caller_heartbeat_at');
            $t->dateTime('callee_heartbeat_at')->nullable();
            $t->boolean('offer_sent')->default(false);
            $t->boolean('answer_sent')->default(false);
            $t->string('offer_digest', 64)->nullable();
            $t->string('answer_digest', 64)->nullable();
            $t->unsignedBigInteger('offer_signal_id')->nullable();
            $t->unsignedBigInteger('answer_signal_id')->nullable();
            $t->unsignedInteger('signal_count')->default(0);
            $t->unsignedInteger('signal_bytes')->default(0);
        });
        $schema->create('xn_chat_call_signals', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->bigIncrements('id');
            $t->uuid('call_id')->index('xn_call_signals_call_id_idx');
            $t->uuid('sender_device_id');
            $t->string('kind', 6);
            $t->mediumText('payload');
            $t->unsignedInteger('bytes');
            $t->dateTime('expires_at')->index('xn_call_signals_expires_at_idx');
            $t->index(['call_id', 'kind'], 'xn_call_signals_call_kind_idx');
        });
    },
    'down' => function (Builder $schema) {
        $schema->dropIfExists('xn_chat_call_signals');
        $schema->dropIfExists('xn_chat_calls');
    },
];
