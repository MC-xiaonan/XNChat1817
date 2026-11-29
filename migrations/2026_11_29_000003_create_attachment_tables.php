<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema) {
        // One encrypted blob, independent of recipient fan-out. All references are
        // enforced under ChatStore's global lock, including explicit grant cleanup.
        $schema->create('xn_chat_attachments', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('conversation_id')->index();
            $t->unsignedInteger('sender_id')->index();
            $t->uuid('sender_device_id')->index();
            $t->string('variant', 8);
            $t->string('iv', 24);
            $t->mediumText('ciphertext');
            $t->unsignedInteger('bytes');
            $t->uuid('message_id')->nullable()->index();
            $t->dateTime('created_at');
            $t->dateTime('expires_at')->index();
        });
        $schema->create('xn_chat_attachment_grants', function (Blueprint $t) {
            $t->engine = 'InnoDB';
            $t->uuid('attachment_id');
            $t->uuid('device_id')->index();
            $t->unsignedInteger('recipient_id')->index();
            $t->unsignedBigInteger('conversation_id')->index();
            $t->primary(['attachment_id', 'device_id']);
        });
    },
    'down' => function (Builder $schema) {
        $schema->dropIfExists('xn_chat_attachment_grants');
        $schema->dropIfExists('xn_chat_attachments');
    },
];
