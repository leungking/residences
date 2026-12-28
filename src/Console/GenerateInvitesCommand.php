<?php

namespace Hooey\Residences\Console;

use Carbon\Carbon;
use Hooey\Residences\Audit;
use Hooey\Residences\InviteCode;
use Hooey\Residences\Residence;
use Illuminate\Console\Command;

/**
 * Generate invite codes from the CLI. Only resident codes require
 * --residence=<id> (bound to that house); owner/merchant/official
 * codes never bind a house. Plaintext is printed once;
 * only hashes are stored.
 */
class GenerateInvitesCommand extends Command
{
    protected $signature = 'hooey:invite-generate
        {--type=resident : owner|resident|merchant|official}
        {--count=10 : how many codes to generate}
        {--max-uses=1 : max redemptions per code}
        {--expires= : days from now until expiry, empty = never expires}
        {--residence= : residence id to bind resident codes to (required for resident only)}
        {--batch= : batch label recorded on the codes}';

    protected $description = 'Generate invite links (only resident links bind a residence)';

    public function handle(): int
    {
        $type = (string) $this->option('type');

        if (! in_array($type, InviteCode::TYPES, true)) {
            $this->error('Invalid --type. Allowed: '.implode(', ', InviteCode::TYPES));
            return 1;
        }

        $residenceId = $this->option('residence');
        $residenceId = $residenceId !== null && $residenceId !== ''
            ? (int) $residenceId : null;
        $residence = null;

        if ($type !== 'resident') {
            $residenceId = null;
        }
        if ($type === 'resident' && $residenceId === null) {
            $this->error('resident links must be bound: pass --residence=<id>.');
            return 1;
        }
        if ($residenceId !== null) {
            $residence = Residence::find($residenceId);
            if (! $residence) {
                $this->error("Residence $residenceId not found.");
                return 1;
            }
        }

        $count = max(1, min(1000, (int) $this->option('count')));
        $maxUses = max(1, (int) $this->option('max-uses'));
        $batch = trim((string) ($this->option('batch') ?? ''));

        $expiresOpt = $this->option('expires');
        $expiresAt = null;
        if ($expiresOpt !== null && $expiresOpt !== '') {
            $expiresAt = Carbon::now()->addDays((int) $expiresOpt);
        }

        for ($i = 0; $i < $count; $i++) {
            [$code, $plaintext] = InviteCode::generate([
                'type' => $type,
                'max_uses' => $maxUses,
                'expires_at' => $expiresAt,
                'assigned_residence_id' => $residenceId,
                'created_by' => null,
                'batch_label' => $batch !== '' ? $batch : null,
            ]);
            Audit::log(null, 'invite_generate', null, $residenceId,
                (int) $code->id, ['type' => $type, 'via' => 'console',
                    'batch_label' => $batch ?: null]);
            $this->line($plaintext);
        }

        $this->info("generated: $count (type=$type, max_uses=$maxUses"
            .($residence ? ', residence='.$residence->label().' (#'.$residence->id.')' : '')
            .($expiresAt ? ', expires_at='.$expiresAt->toDateTimeString() : ', never expires')
            .') — plaintext shown once, only hashes are stored.');

        return 0;
    }
}
