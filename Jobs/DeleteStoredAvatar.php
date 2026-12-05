<?php

declare(strict_types=1);

namespace Studeo\Identity\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Studeo\Identity\Contracts\AvatarStorage;

/**
 * Removes the files of an avatar that is no longer used. It carries only the string that the
 * store gave and is repeated when the disk fails. An Action dispatches it only after its own
 * transaction has committed, so a rolled-back change deletes nothing; `afterCommit` covers a
 * caller that has a transaction of its own around the Action.
 */
final class DeleteStoredAvatar implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public readonly string $avatar)
    {
        $this->afterCommit();
    }

    public function handle(AvatarStorage $storage): void
    {
        $storage->delete($this->avatar);
    }

    /**
     * Queues the removal when the value is an uploaded picture; an https address has no file.
     */
    public static function releasing(?string $avatar, AvatarStorage $storage): void
    {
        if ($avatar === null) {
            return;
        }

        if ($storage->isStored($avatar)) {
            self::dispatch($avatar);
        }
    }
}
