/**
 * Single-flight / coalescing coordinator for Tasks planner full reloads.
 *
 * - Bursts of simultaneous task completions coalesce onto one full fetch.
 * - At most one full reload runs at a time; events arriving mid-flight queue
 *   one sequential follow-up without launching parallel requests.
 * - Per-row sequence numbers ensure a delayed full list response cannot revert
 *   a task row whose newer terminal/updated state already arrived via status polling.
 */
export function createPlannerSyncCoordinator({ fetchPlanner, onUpdated, onError }) {
    let seq = 0;
    let disposed = false;
    let scheduledTimer = null;
    let inFlightPromise = null;
    let queuedAfterFlight = false;
    const queuedWaiters = [];
    const scheduledWaiters = [];
    /** @type {Map<number, { seq: number, task: any, deleted: boolean }>} */
    const localRows = new Map();

    function resolveWaiters(waiters, value) {
        for (const waiter of waiters.splice(0, waiters.length)) {
            waiter.resolve(value);
        }
    }

    function markTaskUpdated(task) {
        if (disposed || !task || task.id == null) {
            return;
        }
        seq++;
        localRows.set(Number(task.id), { seq, task: { ...task }, deleted: false });
    }

    function markTaskDeleted(taskId) {
        if (disposed || taskId == null) {
            return;
        }
        seq++;
        localRows.set(Number(taskId), { seq, task: null, deleted: true });
    }

    function mergeTasks(serverTasks, fetchSeq) {
        const merged = [];

        for (const serverTask of serverTasks) {
            const id = serverTask?.id != null ? Number(serverTask.id) : null;
            const local = id !== null ? localRows.get(id) : null;

            if (!local || fetchSeq >= local.seq) {
                if (id !== null && local && fetchSeq >= local.seq) {
                    localRows.delete(id);
                }
                merged.push(serverTask);
                continue;
            }

            if (local.deleted) {
                continue;
            }

            merged.push({
                ...serverTask,
                ...local.task,
                account: local.task.account || serverTask.account,
            });
        }

        return merged;
    }

    async function executeLoop() {
        while (!disposed) {
            const fetchSeq = ++seq;
            let result = null;

            try {
                result = await fetchPlanner();
                if (!disposed && result) {
                    const serverTasks = result.data?.data || result.data?.tasks || [];
                    onUpdated({
                        tasks: mergeTasks(serverTasks, fetchSeq),
                        accounts: result.data?.accounts || [],
                        groups: result.data?.groups || [],
                    });
                }
            } catch (e) {
                if (!disposed) {
                    onError(e);
                }
            }

            if (!queuedAfterFlight || disposed) {
                inFlightPromise = null;
                queuedAfterFlight = false;
                resolveWaiters(queuedWaiters, result);
                return result;
            }

            queuedAfterFlight = false;
        }

        inFlightPromise = null;
        return null;
    }

    function startOrQueueFlight() {
        if (disposed) {
            return Promise.resolve(null);
        }

        if (inFlightPromise) {
            queuedAfterFlight = true;
            return new Promise((resolve) => {
                queuedWaiters.push({ resolve });
            });
        }

        inFlightPromise = executeLoop();
        return inFlightPromise;
    }

    function scheduleReload() {
        if (disposed) {
            return Promise.resolve(null);
        }

        if (inFlightPromise) {
            queuedAfterFlight = true;
            return new Promise((resolve) => {
                queuedWaiters.push({ resolve });
            });
        }

        return new Promise((resolve) => {
            scheduledWaiters.push({ resolve });
            if (scheduledTimer !== null) {
                return;
            }

            scheduledTimer = setTimeout(async () => {
                scheduledTimer = null;
                const waiters = scheduledWaiters.splice(0, scheduledWaiters.length);
                const res = await startOrQueueFlight();
                resolveWaiters(waiters, res);
            }, 0);
        });
    }

    function reloadNow() {
        if (disposed) {
            return Promise.resolve(null);
        }

        if (scheduledTimer !== null) {
            clearTimeout(scheduledTimer);
            scheduledTimer = null;
        }

        const waiters = scheduledWaiters.splice(0, scheduledWaiters.length);
        const promise = startOrQueueFlight();
        promise.then((res) => resolveWaiters(waiters, res));
        return promise;
    }

    function isDisposed() {
        return disposed;
    }

    function dispose() {
        disposed = true;
        queuedAfterFlight = false;
        if (scheduledTimer !== null) {
            clearTimeout(scheduledTimer);
            scheduledTimer = null;
        }
        resolveWaiters(scheduledWaiters, null);
        resolveWaiters(queuedWaiters, null);
    }

    return {
        scheduleReload,
        reloadNow,
        markTaskUpdated,
        markTaskDeleted,
        isDisposed,
        dispose,
    };
}
