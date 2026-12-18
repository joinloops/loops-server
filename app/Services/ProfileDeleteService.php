<?php

namespace App\Services;

use App\Jobs\Federation\PurgeRemoteProfileJob;
use App\Models\Profile;

class ProfileDeleteService
{
    public function __construct(protected AccountDeletionService $deletion) {}

    public function handleRemoteProfileDelete(Profile $profile, array $context = []): bool
    {
        if ($profile->local || $profile->isPurged()) {
            return false;
        }

        $this->deletion->markRemoteDeleted($profile);

        PurgeRemoteProfileJob::dispatch($profile->id, $context)
            ->onQueue('default')
            ->afterCommit();

        return true;
    }
}
