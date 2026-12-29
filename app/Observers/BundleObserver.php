<?php

namespace App\Observers;

use App\Models\Bundle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class BundleObserver
{
    /**
     * Handle the Bundle "created" event.
     */
    public function created(Bundle $bundle): void
    {
        $application = $bundle->application;
        $limit = $application?->bundle_limit;
        if ($limit === null || $limit < 1) {
            return;
        }

        $bundles = $application->bundles()->newestFirst()->withExists('devices')->lockForUpdate()->get();
        $excess = $bundles->count() - $limit;
        if ($excess <= 0) {
            return;
        }

        // One current bundle and one rollback per channel use the same order as the OTA API.
        $channelBundleIds = $bundles->whereNotNull('channel_id')->groupBy('channel_id')
            ->flatMap(fn ($channelBundles) => $channelBundles->take(2)->pluck('id'));

        $bundles->reverse()
            ->reject(fn (Bundle $candidate) => $candidate->is($bundle)
                || $candidate->is_pinned
                || $candidate->devices_exists
                || $channelBundleIds->contains($candidate->id))
            ->take($excess)
            ->each(fn (Bundle $candidate) => $candidate->delete());
    }

    /**
     * Handle the Bundle "deleted" event.
     */
    public function deleted(Bundle $bundle): void
    {
        if (! $bundle->file_path) {
            return;
        }

        DB::afterCommit(function () use ($bundle): void {
            try {
                if (! Storage::disk('public')->delete($bundle->file_path)) {
                    throw new RuntimeException("Unable to delete bundle file {$bundle->file_path}.");
                }
            } catch (Throwable $exception) {
                // The database commit already succeeded. A cleanup error must not invite an upload retry.
                report($exception);
            }
        });
    }
}
