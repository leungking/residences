<?php

namespace Hooey\Residences\Console;

use Carbon\Carbon;
use Hooey\Residences\InviteCode;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class GenerateInvitesCommand extends Command
{
    protected $signature = 'hooey:invite-generate {--type=resident : owner|resident|merchant|official} {--count=10 : how many codes to generate} {--max-uses=1 : max redemptions per code} {--expires= : days from now until expiry, empty = never expires}';

    protected $description = 'Generate invite codes and print them (admin UI intentionally omitted)';

    public function handle(): int
    {
        $type = (string) $this->option('type');

        if (! in_array($type, InviteCode::TYPES, true)) {
            $this->error('Invalid --type. Allowed: '.implode(', ', InviteCode::TYPES));
            return 1;
        }

        $count = max(1, min(1000, (int) $this->option('count')));
        $maxUses = max(1, (int) $this->option('max-uses'));

        $expiresOpt = $this->option('expires');
        $expiresAt = null;

        if ($expiresOpt !== null && $expiresOpt !== '') {
            $expiresAt = Carbon::now()->addDays((int) $expiresOpt);
        }

        $codes = [];

        for ($i = 0; $i < $count; $i++) {
            $code = $this->uniqueCode();
            InviteCode::create([
                'code' => $code,
                'type' => $type,
                'max_uses' => $maxUses,
                'used_count' => 0,
                'expires_at' => $expiresAt,
            ]);
            $codes[] = $code;
        }

        foreach ($codes as $code) {
            $this->line($code);
        }

        $this->info("generated: $count (type=$type, max_uses=$maxUses".($expiresAt ? ', expires_at='.$expiresAt->toDateTimeString() : ', never expires').')');

        return 0;
    }

    private function uniqueCode(): string
    {
        do {
            $code = strtoupper(Str::random(12));
        } while (InviteCode::where('code', $code)->exists());

        return $code;
    }
}
