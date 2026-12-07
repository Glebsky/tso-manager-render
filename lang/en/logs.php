<?php

declare(strict_types=1);

/*
 * Activity log messages (BotLog / MarketSyncLog).
 *
 * These strings are shown to users on the "Activity Logs" screen and in the
 * Market Analytics sync log, so keep them short, human-readable and free of
 * internal jargon.
 */

return [
    'account' => [
        'sync_success' => 'Account synced: :buildings buildings, :resources resources, :specialists specialists, :buffs buffs.',
        'sync_failed' => 'Account sync failed: :error',
        'sync_job_failed' => 'Background account sync failed after all retry attempts: :error',
        'action_success' => 'Action ":type" completed successfully.',
        'action_failed' => 'Action ":type" failed: :error',
        'session_updated' => 'Session tokens updated manually.',
    ],
    'task' => [
        'scheduled' => 'Task #:id ":type" created and scheduled (schedule: :schedule).',
        'updated' => 'Task #:id ":type" updated.',
        'enabled' => 'Task #:id ":type" enabled.',
        'disabled' => 'Task #:id ":type" disabled.',
        'deleted' => 'Task #:id ":type" deleted.',
        'completed' => 'Task ":type" completed successfully. Result: :result',
        'completed_with_errors' => 'Task ":type" finished with errors. Result: :result',
        'failed' => 'Task ":type" failed: :error',
        'step_completed' => 'Task ":name": step :step (:type) completed successfully.',
        'step_failed' => 'Task ":name": step :step (:type) failed: :error',
        'step_skipped_buff' => 'Task ":name": step :step (:type) skipped (buff :buff is not available in star menu).',
        'step_skipped_reason' => 'Task ":name": step :step (:type) skipped (:reason).',
        'stopped_by_user' => 'Task #:id was stopped by user at step :step of :total.',
        'stale_recovered' => 'Task ":name": run stopped responding (no heartbeat) and was recovered to ":status".',
        'missed_slot' => 'Task ":name": slot :slot was missed (scheduler was not running) and skipped. Next run: :next.',
        'single_action_completed' => 'Task ":name": single action :step (:type) completed successfully.',
        'single_action_skipped' => 'Task ":name": single action :step (:type) skipped (:reason).',
        'single_action_failed' => 'Task ":name": single action :step (:type) failed: :error',
        'job_failed' => 'Task #:id ":type" failed after all retry attempts: :error',
    ],
    'market' => [
        'sync_started' => 'Market sync started for server [:server].',
        'fetch_attempt' => 'Fetching market offers (attempt :attempt of :max)...',
        'zone_loading_retry' => 'Game server is still loading the zone (error 1012). Retrying in :delay s...',
        'session_expired_retry' => 'Game session expired (error :code). Re-authenticating and retrying...',
        'session_recovery_retry' => 'Session check or fetch failed (:error). Creating a new session and retrying...',
        'attempt_failed' => 'Attempt :attempt of :max failed: :error',
        'sync_success' => 'Market sync finished: :count offers received.',
        'sync_failed' => 'Market sync failed: :error',
        'sync_job_failed' => 'Background market sync failed after all retry attempts: :error',
    ],
];
