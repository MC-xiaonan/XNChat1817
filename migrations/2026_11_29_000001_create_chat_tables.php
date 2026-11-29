<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema) {
        $schema->create('xn_chat_locks', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->string('id', 64)->primary();
        });
        $schema->getConnection()->table('xn_chat_locks')->insert(['id' => 'global']);
        $schema->create('xn_chat_devices', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->uuid('id')->primary();
            $t->unsignedInteger('user_id')->index();
            $t->string('label', 100);
            $t->text('public_key');
            $t->dateTime('created_at');
            $t->dateTime('revoked_at')->nullable();
        });
        $schema->create('xn_chat_conversations', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->bigIncrements('id');
            $t->string('type', 10);
            $t->string('title', 200)->nullable();
            $t->unsignedInteger('owner_id')->index();
            $t->dateTime('created_at');
        });
        $schema->create('xn_chat_members', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->unsignedBigInteger('conversation_id');
            $t->unsignedInteger('user_id')->index();
            $t->primary(['conversation_id', 'user_id']);
        });
        // Bounded TTL + 24h retry tombstones: ciphertext is ONLY in deliveries.
        $schema->create('xn_chat_messages', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->uuid('id')->primary();
            $t->unsignedInteger('sender_id')->index();
            $t->unsignedBigInteger('conversation_id')->index();
            $t->string('digest', 64);
            $t->dateTime('created_at');
            $t->dateTime('expires_at')->index();
        });
        $schema->create('xn_chat_deliveries', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->bigIncrements('id');
            $t->uuid('message_id')->index();
            $t->unsignedBigInteger('conversation_id')->index();
            $t->unsignedInteger('sender_id')->index();
            $t->uuid('sender_device_id');
            $t->text('sender_public_key');
            $t->uuid('device_id')->index();
            $t->unsignedInteger('recipient_id')->index();
            $t->string('iv', 24);
            $t->mediumText('ciphertext');
            $t->unsignedInteger('bytes');
            $t->dateTime('created_at');
            $t->dateTime('expires_at')->index();
            $t->unique(['message_id', 'device_id']);
        });
        $schema->create('xn_chat_rates', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->string('id', 100)->primary();
            $t->unsignedBigInteger('window');
            $t->unsignedInteger('hits');
        });
    },
    'down' => function (Builder $schema) {
        foreach (['xn_chat_rates', 'xn_chat_deliveries', 'xn_chat_messages', 'xn_chat_members', 'xn_chat_conversations', 'xn_chat_devices', 'xn_chat_locks'] as $table) {
            $schema->dropIfExists($table);
        }
    },
];
