<?php

namespace Hooey\Residences\Console;

use Hooey\Residences\RoleService;
use Illuminate\Console\Command;

/**
 * Daily: expire 临时受邀 access (remove group) and drop additional
 * roles whose holder is no longer a certified resident.
 *   php flarum residences:cleanup-roles
 */
class RoleCleanupCommand extends Command
{
    protected $signature = 'residences:cleanup-roles';
    protected $description = 'Publish expired role elections, expire temporary-guest access and drop roles without resident certification';

    public function __construct(private RoleService $roles)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        [$expired, $dropped, $published] = $this->roles->cleanup();
        $this->info("guests expired: {$expired}, roles dropped: {$dropped}, elections published: {$published}");

        return 0;
    }
}
