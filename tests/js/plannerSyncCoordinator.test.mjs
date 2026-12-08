import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc';

const tasksSource = readFileSync(new URL('../../resources/js/views/Tasks.vue', import.meta.url), 'utf8');

function extract(startMarker, endMarker) {
    const start = tasksSource.indexOf(startMarker);
    assert.ok(start >= 0, `Missing marker: ${startMarker}`);
    const end = tasksSource.indexOf(endMarker, start);
    assert.ok(end > start, `Missing end marker: ${endMarker}`);
    return tasksSource.slice(start, end);
}

function ref(initial) {
    return { value: initial };
}

function flushMacrotask(ms = 25) {
    return new Promise((resolve) => setTimeout(resolve, ms));
}

function deferred() {
    let resolve;
    let reject;
    const promise = new Promise((res, rej) => {
        resolve = res;
        reject = rej;
    });
    return { promise, resolve, reject };
}

async function mountPlannerRuntime(axiosMock, coordinatorModule = null) {
    const setupPart1Start = tasksSource.includes("        const plannerSync = ")
        ? "        const plannerSync = "
        : "        const loadPlanner = ";
    const setupPart1 = extract(setupPart1Start, "        const onAccountChange = ");
    const setupPart2 = extract("        const activePollTimers = {};", "        const stopTaskNow = ");
    const unmountHook = extract("        onUnmounted(() => {", "</script>");

    const coordinatorPrelude = coordinatorModule
        ? `const { createPlannerSyncCoordinator, mergePlannerTasks } = coordinatorModule;`
        : '';

    const prelude = `
        const tasks = ref([]);
        const accounts = ref([]);
        const taskGroups = ref([]);
        const loadingPlanner = ref(true);
        const executingTasks = ref({});
        let countdownTimer = null;
        let unmountCb = null;
        const onUnmounted = (cb) => { unmountCb = cb; };
        const closeAllDropdowns = () => {};
        const getTaskResultPresentation = () => ({ detail: '', toastKey: 'k', toastType: 'success' });
        const showToast = () => {};
        const t = (k) => k;
        ${coordinatorPrelude}
        ${setupPart1}
        ${setupPart2}
        ${unmountHook.replace('</script>', '')}
        return {
            tasks, accounts, taskGroups, loadingPlanner, executingTasks,
            accountZonesCache, activePollTimers,
            loadPlanner, fetchAccountZone, stopPollingTask, pollTaskExecution,
            schedulePlannerReload: typeof schedulePlannerReload === 'function' ? schedulePlannerReload : loadPlanner,
            triggerUnmount: () => unmountCb && unmountCb(),
        };
    `;

    // Wrap timers so tests control poll ticks deterministically without waiting 15000ms
    const pollCallbacks = [];
    const clearedTimers = new Set();
    let timerId = 1;
    const fakeSetTimeout = (fn, delay) => {
        if (delay === 15000) {
            const id = timerId++;
            pollCallbacks.push({ id, fn });
            return id;
        }
        return setTimeout(fn, delay);
    };
    const fakeClearTimeout = (id) => {
        clearedTimers.add(id);
        clearTimeout(id);
    };

    const factory = new Function(
        'ref', 'axios', 'coordinatorModule', 'document', 'setTimeout', 'clearTimeout', 'setInterval', 'clearInterval',
        prelude
    );

    const fakeDoc = { addEventListener() {}, removeEventListener() {} };
    const runtime = factory(ref, axiosMock, coordinatorModule, fakeDoc, fakeSetTimeout, fakeClearTimeout, () => 1, () => {});

    return {
        ...runtime,
        async runPollTick() {
            const batch = pollCallbacks.splice(0, pollCallbacks.length);
            for (const entry of batch) {
                if (!clearedTimers.has(entry.id)) {
                    await entry.fn();
                }
            }
        },
        pendingPollCount() {
            return pollCallbacks.filter((e) => !clearedTimers.has(e.id)).length;
        },
    };
}

async function loadCoordinatorIfPresent() {
    try {
        return await import('../../resources/js/services/plannerSyncCoordinator.js');
    } catch {
        return null;
    }
}

test('RED->GREEN: 4 tasks finishing on the same tick trigger only ONE full /api/tasks reload with final row states', async () => {
    const coordinatorModule = await loadCoordinatorIfPresent();
    const initialTasks = [
        { id: 1, account_id: 10, status: 'running', last_result: null },
        { id: 2, account_id: 10, status: 'running', last_result: null },
        { id: 3, account_id: 20, status: 'queued', last_result: null },
        { id: 4, account_id: 20, status: 'running', last_result: null },
    ];
    const finishedTasks = [
        { id: 1, account_id: 10, status: 'completed', last_result: 'OK: t1' },
        { id: 2, account_id: 10, status: 'completed', last_result: 'OK: t2' },
        { id: 3, account_id: 20, status: 'failed', last_result: 'ERROR: t3' },
        { id: 4, account_id: 20, status: 'completed', last_result: 'OK: t4' },
    ];

    let plannerReloadCallsAfterInit = 0;
    let inFlightPlanner = 0;
    let maxConcurrentPlanner = 0;
    let phase = 'init';

    const axiosMock = {
        get: async (url) => {
            if (url === '/api/tasks') {
                if (phase === 'post-init') {
                    plannerReloadCallsAfterInit++;
                    inFlightPlanner++;
                    maxConcurrentPlanner = Math.max(maxConcurrentPlanner, inFlightPlanner);
                    await flushMacrotask(10);
                    inFlightPlanner--;
                    return { data: { data: finishedTasks, accounts: [{ id: 10 }, { id: 20 }], groups: [] } };
                }
                return { data: { data: initialTasks, accounts: [{ id: 10 }, { id: 20 }], groups: [] } };
            }
            if (url.startsWith('/api/accounts/')) {
                return { data: { zone_data: { buildings: [], specialists: [], buffs: [] } } };
            }
            const match = url.match(/^\/api\/tasks\/(\d+)\/status$/);
            if (match) {
                const id = Number(match[1]);
                return { data: { task: finishedTasks.find((t) => t.id === id) } };
            }
            throw new Error(`Unexpected GET ${url}`);
        },
    };

    const app = await mountPlannerRuntime(axiosMock, coordinatorModule);
    await app.loadPlanner();
    phase = 'post-init';

    assert.equal(app.tasks.value.filter((t) => t.status === 'running' || t.status === 'queued').length, 4);

    // Simulate all 4 finishing on one polling tick
    await app.runPollTick();
    await flushMacrotask(50);

    assert.equal(plannerReloadCallsAfterInit, 1, `Expected 1 coalesced /api/tasks reload, got ${plannerReloadCallsAfterInit}`);
    assert.equal(maxConcurrentPlanner, 1, 'Two full /api/tasks requests must never run concurrently');
    assert.deepEqual(
        app.tasks.value.map((t) => [t.id, t.status, t.last_result]),
        [
            [1, 'completed', 'OK: t1'],
            [2, 'completed', 'OK: t2'],
            [3, 'failed', 'ERROR: t3'],
            [4, 'completed', 'OK: t4'],
        ]
    );
    app.triggerUnmount();
});

test('delayed /api/tasks response cannot revert a task that finished mid-flight and triggers one sequential follow-up', async () => {
    const coordinatorModule = await loadCoordinatorIfPresent();
    const initialTasks = [
        { id: 1, account_id: 10, status: 'running', last_result: null },
        { id: 2, account_id: 10, status: 'running', last_result: null },
    ];
    const snapshotWithT2StillRunning = [
        { id: 1, account_id: 10, status: 'completed', last_result: 'OK: t1' },
        { id: 2, account_id: 10, status: 'running', last_result: null },
    ];
    const finalSnapshot = [
        { id: 1, account_id: 10, status: 'completed', last_result: 'OK: t1' },
        { id: 2, account_id: 10, status: 'completed', last_result: 'OK: t2' },
    ];

    let plannerGets = 0;
    let inFlight = 0;
    let maxConcurrent = 0;
    const firstReloadDeferred = deferred();
    const secondReloadDeferred = deferred();
    let t2StatusCalls = 0;

    const axiosMock = {
        get: async (url) => {
            if (url === '/api/tasks') {
                plannerGets++;
                inFlight++;
                maxConcurrent = Math.max(maxConcurrent, inFlight);
                if (plannerGets === 1) {
                    inFlight--;
                    return { data: { data: initialTasks, accounts: [{ id: 10 }], groups: [] } };
                }
                if (plannerGets === 2) {
                    const data = await firstReloadDeferred.promise;
                    inFlight--;
                    return data;
                }
                const data = await secondReloadDeferred.promise;
                inFlight--;
                return data;
            }
            if (url.startsWith('/api/accounts/')) {
                return { data: { zone_data: { buildings: [], specialists: [], buffs: [] } } };
            }
            if (url === '/api/tasks/1/status') {
                return { data: { task: { id: 1, account_id: 10, status: 'completed', last_result: 'OK: t1' } } };
            }
            if (url === '/api/tasks/2/status') {
                t2StatusCalls++;
                if (t2StatusCalls === 1) {
                    return { data: { task: { id: 2, account_id: 10, status: 'running', last_result: null } } };
                }
                return { data: { task: { id: 2, account_id: 10, status: 'completed', last_result: 'OK: t2' } } };
            }
            throw new Error(`Unexpected GET ${url}`);
        },
    };

    const app = await mountPlannerRuntime(axiosMock, coordinatorModule);
    await app.loadPlanner();

    // Tick 1: task 1 finishes, task 2 still running -> reload #2 starts and blocks in flight
    await app.runPollTick();
    await flushMacrotask(15);
    assert.equal(plannerGets, 2);

    // Tick 2 while reload #2 is still in flight: task 2 finishes!
    await app.runPollTick();
    await flushMacrotask(15);
    assert.equal(app.tasks.value.find((t) => t.id === 2)?.status, 'completed');
    assert.equal(plannerGets, 2, 'Follow-up reload #3 must wait until reload #2 completes (never parallel)');

    // Delayed reload #2 finally returns with stale T2=running: MUST NOT revert T2 back to running!
    firstReloadDeferred.resolve({ data: { data: snapshotWithT2StillRunning, accounts: [{ id: 10 }], groups: [] } });
    await flushMacrotask(15);

    assert.equal(
        app.tasks.value.find((t) => t.id === 2)?.status,
        'completed',
        'Delayed /api/tasks response must not regress T2 back to running'
    );
    assert.equal(plannerGets, 3, 'One sequential follow-up reload must run after delayed response');
    assert.equal(maxConcurrent, 1);

    secondReloadDeferred.resolve({ data: { data: finalSnapshot, accounts: [{ id: 10 }], groups: [] } });
    await flushMacrotask(15);
    assert.deepEqual(app.tasks.value.map((t) => [t.id, t.status]), [[1, 'completed'], [2, 'completed']]);
    app.triggerUnmount();
});

test('regression: 404 deleted task, single task, and unmount safety', async () => {
    const coordinatorModule = await loadCoordinatorIfPresent();
    let plannerGets = 0;
    const zoneCallsByAccount = {};
    const initialTasks = [
        { id: 1, account_id: 10, status: 'running', last_result: null },
        { id: 2, account_id: 10, status: 'running', last_result: null },
        { id: 3, account_id: 20, status: 'running', last_result: null },
    ];

    const axiosMock = {
        get: async (url) => {
            if (url === '/api/tasks') {
                plannerGets++;
                if (plannerGets === 1) {
                    return { data: { data: initialTasks, accounts: [{ id: 10 }, { id: 20 }], groups: [] } };
                }
                return {
                    data: {
                        data: [
                            { id: 1, account_id: 10, status: 'completed', last_result: 'OK: t1' },
                            { id: 3, account_id: 20, status: 'completed', last_result: 'OK: t3' },
                        ],
                        accounts: [{ id: 10 }, { id: 20 }],
                        groups: [],
                    },
                };
            }
            if (url.startsWith('/api/accounts/')) {
                const accId = url.split('/')[3];
                zoneCallsByAccount[accId] = (zoneCallsByAccount[accId] || 0) + 1;
                return { data: { zone_data: { buildings: [], specialists: [], buffs: [] } } };
            }
            if (url === '/api/tasks/1/status') {
                return { data: { task: { id: 1, account_id: 10, status: 'completed', last_result: 'OK: t1' } } };
            }
            if (url === '/api/tasks/2/status') {
                const err = new Error('Not Found');
                err.response = { status: 404 };
                throw err;
            }
            if (url === '/api/tasks/3/status') {
                return { data: { task: { id: 3, account_id: 20, status: 'completed', last_result: 'OK: t3' } } };
            }
            throw new Error(`Unexpected GET ${url}`);
        },
    };

    const app = await mountPlannerRuntime(axiosMock, coordinatorModule);
    await app.loadPlanner();
    await app.runPollTick();
    await flushMacrotask(30);

    assert.equal(plannerGets, 2, '1 initial load + 1 coalesced reload for completed & 404 tasks');
    assert.deepEqual(zoneCallsByAccount, { 10: 1, 20: 1 });
    assert.deepEqual(app.tasks.value.map((t) => t.id), [1, 3]);

    // Unmount prevents late poll or reload work
    app.triggerUnmount();
    app.pollTaskExecution(99);
    await app.runPollTick();
    await flushMacrotask(25);
    assert.equal(plannerGets, 2, 'No reloads may run after unmount');
});

test('Tasks.vue compiles cleanly with @vue/compiler-sfc', () => {
    const { descriptor, errors } = parse(tasksSource, { filename: 'Tasks.vue' });
    assert.deepEqual(errors, []);
    assert.ok(compileScript(descriptor, { id: 'tasks-sync-test' }).content);
    assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: 'Tasks.vue', id: 'tasks-sync-test' }).errors, []);
});
