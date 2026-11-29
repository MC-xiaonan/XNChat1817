<?php

use Flarum\Database\Migration;
use Flarum\Group\Group;

return Migration::addPermissions(['xnChat.use' => Group::MEMBER_ID]);
