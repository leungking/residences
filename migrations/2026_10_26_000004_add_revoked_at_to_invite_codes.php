<?php

use Flarum\Database\Migration;

return Migration::addColumns('hooey_invite_codes', [
    'revoked_at' => ['timestamp', 'nullable' => true],
]);
