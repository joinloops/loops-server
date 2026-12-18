<?php

namespace App\Jobs\Federation;

use App\Services\AccountDeletionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class PurgeRemoteProfileJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 80;

    public string $profileId;

    public array $context;

    public function __construct(int|string $profileId, array $context = [])
    {
        $this->profileId = (string) $profileId;
        $this->context = array_merge([
            'queued_at' => now()->toISOString(),
            'pass' => 1,
        ], $context);
    }

    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(AccountDeletionService $service): void
    {
        $lock = Cache::lock('loops:remote-profile-purge:lock:'.$this->profileId, $this->timeout + 10);

        if (! $lock->get()) {
            return;
        }

        try {
            $finished = $service->purgeRemote($this->profileId);
        } finally {
            $lock->release();
        }

        if ($finished) {
            return;
        }

        $context = $this->context;
        $context['pass'] = ($context['pass'] ?? 1) + 1;

        self::dispatch($this->profileId, $context)
            ->onQueue($this->queue ?? 'default')
            ->delay(now()->addSeconds(5));
    }

    public function failed(Throwable $exception): void
    {
        Log::critical('Remote profile purge failed permanently', [
            'profile_id' => $this->profileId,
            'error' => $exception->getMessage(),
            'context' => $this->context,
        ]);
    }

    public function tags(): array
    {
        return [
            'remote-profile-purge',
            'profile:'.$this->profileId,
        ];
    }
}
