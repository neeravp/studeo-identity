<?php

declare(strict_types=1);

namespace Studeo\Identity\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Studeo\Identity\Actions\ApplyEmailChangeAction;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Support\EmailChangeLinks;

final class ApplyEmailChangesCommand extends Command
{
    protected $signature = 'identity:apply-email-changes';

    protected $description = 'Apply the confirmed email changes whose time has come and remove old pending and applied rows.';

    public function handle(ApplyEmailChangeAction $apply, EmailChangeLinks $links): int
    {
        $applied = $this->applyDueChanges($apply);
        $unconfirmed = $this->pruneUnconfirmed($links);
        $history = $this->pruneHistory();

        $this->info("Applied {$applied}, removed {$unconfirmed} unconfirmed and {$history} applied.");

        return Command::SUCCESS;
    }

    private function applyDueChanges(ApplyEmailChangeAction $apply): int
    {
        $applied = 0;

        foreach (PendingEmailChange::query()->due()->pluck('id') as $changeId) {
            $applied += (int) $apply($changeId);
        }

        return $applied;
    }

    private function pruneUnconfirmed(EmailChangeLinks $links): int
    {
        $cutoff = now()->subMinutes($links->confirmWindowMinutes());

        return PendingEmailChange::query()->unconfirmedBefore($cutoff)->delete();
    }

    private function pruneHistory(): int
    {
        return PendingEmailChange::query()->appliedBefore($this->historyCutoff())->delete();
    }

    private function historyCutoff(): Carbon
    {
        return now()->subDays((int) config('identity.email_change.history_days'));
    }
}
