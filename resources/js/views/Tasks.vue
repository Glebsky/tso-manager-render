<template>
    <div>
        <!-- Заголовок страницы -->
        <div class="flex items-center justify-between mb-5 sm:mb-8">
            <div>
                <h1 class="text-xl sm:text-3xl font-bold text-white">{{ t('tasks.title') }}</h1>
                <p class="text-xs sm:text-sm text-white/40 mt-0.5 sm:mt-1">{{ t('tasks.subtitle') }}</p>
            </div>
        </div>

        <!-- Форма добавления/редактирования задачи -->
        <div id="task-form-card" class="glass-card p-4 sm:p-6 mb-6 sm:mb-8 transition-all duration-300" :class="{ 'border-amber-500/30 bg-amber-500/[0.02]': editingTaskId }">
            <div class="flex items-center justify-between mb-4 sm:mb-5 flex-wrap gap-2">
                <div class="flex items-center gap-2.5 sm:gap-3">
                    <div class="w-8 h-8 rounded-lg bg-gradient-to-br flex items-center justify-center transition-all duration-300 shrink-0"
                         :class="editingTaskId ? 'from-amber-500 to-orange-600 shadow-lg shadow-amber-500/20' : 'from-emerald-500 to-teal-600 shadow-lg shadow-emerald-500/20'">
                        <svg class="w-4 h-4 text-white" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path v-if="editingTaskId" stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L10.582 16.07a4.5 4.5 0 0 1-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 0 1 1.13-1.897l8.932-8.931Zm0 0L19.5 7.125M18 14v4.75A2.25 2.25 0 0 1 15.75 21H5.25A2.25 2.25 0 0 1 3 18.75V8.25A2.25 2.25 0 0 1 5.25 6H10" />
                            <path v-else stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-base sm:text-lg font-semibold text-white">
                            {{ editingTaskId ? t('tasks.editing_task', { id: editingTaskId }) : t('tasks.schedule_new') }}
                        </h2>
                        <p v-if="editingTaskId" class="text-[11px] sm:text-xs text-amber-400 font-medium">{{ t('tasks.editing_hint') }}</p>
                    </div>
                </div>

                <button v-if="editingTaskId" type="button" @click="cancelEdit" class="btn-secondary btn-sm text-xs text-white/70 hover:text-white flex items-center gap-1 border-white/10 hover:border-white/20">
                    ✕ {{ t('tasks.cancel_editing') }}
                </button>
            </div>

            <form @submit.prevent="scheduleTask">
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5 sm:gap-4 mb-4">
                    <!-- Название серии -->
                    <div>
                        <label for="task-series-name" class="block text-xs font-medium text-white/40 mb-1.5 sm:mb-2 uppercase tracking-wider">{{ t('tasks.series_name') }}</label>
                        <input id="task-series-name" type="text" v-model="taskName" :placeholder="t('tasks.series_name_placeholder')" :aria-label="t('tasks.series_name')" class="glass-input w-full text-left py-2 sm:py-2.5 text-xs sm:text-sm">
                    </div>

                    <!-- Группа задач -->
                    <div>
                        <div class="flex items-center justify-between mb-1.5 sm:mb-2">
                            <label for="task-group-name" class="block text-xs font-medium text-white/40 uppercase tracking-wider">{{ t('tasks.group_name') }}</label>
                            <button v-if="selectedAccountId" type="button" @click="openCreateGroupModal(selectedAccountId)" class="text-[10px] text-emerald-400 hover:text-emerald-300 transition-colors font-medium">
                                + {{ t('tasks.create_group') }}
                            </button>
                        </div>
                        <select id="task-group-name" v-model="taskGroupName" class="glass-select w-full text-left py-2 sm:py-2.5 text-xs sm:text-sm">
                            <option value="">{{ t('tasks.no_group') }}</option>
                            <option v-for="group in taskGroupOptions" :key="group.name" :value="group.name">{{ group.name }}</option>
                        </select>
                    </div>

                    <!-- Выбор аккаунта -->
                    <div>
                        <label class="block text-xs font-medium text-white/40 mb-1.5 sm:mb-2 uppercase tracking-wider">{{ t('tasks.game_account') }}</label>
                        <div class="relative">
                            <button type="button" @click.stop="activeDropdown = activeDropdown === 'account' ? null : 'account'" class="glass-select w-full flex items-center justify-between text-left text-xs sm:text-sm py-2 sm:py-2.5">
                                <span class="truncate">{{ selectedAccountLabel }}</span>
                                <svg class="w-4 h-4 text-white/30 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                </svg>
                            </button>
                            <div v-if="activeDropdown === 'account'" class="absolute z-50 mt-1.5 w-full bg-dark-900 border border-white/15 shadow-2xl rounded-xl py-1.5 max-h-60 overflow-y-auto backdrop-blur-xl">
                                <button v-for="acc in accounts" :key="acc.id" type="button" @click="selectedAccountId = acc.id; onAccountChange(); activeDropdown = null" class="w-full px-4 py-2 text-left text-xs text-white/90 hover:bg-emerald-500/20 hover:text-white transition-colors">
                                    {{ acc.nickname || acc.username }} ({{ (acc.region || '').toUpperCase() }})
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Режим запуска (Тип планирования) -->
                    <div>
                        <label class="block text-xs font-medium text-white/40 mb-1.5 sm:mb-2 uppercase tracking-wider">{{ t('tasks.planning_type') }}</label>
                        <div class="grid grid-cols-3 gap-1.5 sm:gap-2">
                            <button type="button" @click="scheduleType = 'daily'"
                                    class="px-2 sm:px-3 py-2 rounded-lg text-xs font-semibold border transition-all duration-300 text-center"
                                    :class="scheduleType === 'daily' ? 'bg-emerald-500/20 text-emerald-400 border-emerald-500/30' : 'bg-white/5 text-white/40 border-transparent hover:bg-white/10'">
                                {{ t('tasks.daily') }}
                            </button>
                            <button type="button" @click="scheduleType = 'once'"
                                    class="px-2 sm:px-3 py-2 rounded-lg text-xs font-semibold border transition-all duration-300 text-center"
                                    :class="scheduleType === 'once' ? 'bg-emerald-500/20 text-emerald-400 border-emerald-500/30' : 'bg-white/5 text-white/40 border-transparent hover:bg-white/10'">
                                {{ t('tasks.once') }}
                            </button>
                            <button type="button" @click="scheduleType = 'interval'"
                                    class="px-2 sm:px-3 py-2 rounded-lg text-xs font-semibold border transition-all duration-300 text-center"
                                    :class="scheduleType === 'interval' ? 'bg-emerald-500/20 text-emerald-400 border-emerald-500/30' : 'bg-white/5 text-white/40 border-transparent hover:bg-white/10'">
                                {{ t('tasks.interval') }}
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Блок времени планирования в зависимости от типа -->
                <SchedulePicker v-model:runAtTime="runAtTime"
                                v-model:runAtDatetime="runAtDatetime"
                                v-model:intervalHours="intervalHours"
                                v-model:intervalMinutes="intervalMinutes"
                                :scheduleType="scheduleType" />

                <!-- Панель конструктора серии действий -->
                <div class="border-t border-white/5 pt-4 sm:pt-5 mb-4 sm:mb-5">
                    <!-- Текущие шаги серии -->
                    <div class="flex items-center justify-between mb-3 flex-wrap gap-2">
                        <h3 class="text-xs sm:text-sm font-semibold text-white flex items-center gap-2">
                            <svg class="w-4 h-4 text-emerald-400" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M13.19 8.688a4.5 4.5 0 0 1 1.242 7.244l-4.5 4.5a4.5 4.5 0 0 1-6.364-6.364l1.757-1.757m13.35-.622 1.757-1.757a4.5 4.5 0 0 0-6.364-6.364l-4.5 4.5a4.5 4.5 0 0 0 1.242 7.244" />
                            </svg>
                            {{ t('tasks.sequence_builder') }}
                        </h3>
                        <div class="flex items-center gap-3">
                            <button v-if="sequenceActions.length > 1"
                                    type="button"
                                    @click="removeDuplicateActions"
                                    class="text-xs text-amber-400/80 hover:text-amber-300 transition-colors flex items-center gap-1 font-medium"
                                    :title="t('tasks.remove_duplicates')">
                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 17.25v3.375c0 .621-.504 1.125-1.125 1.125h-9.75a1.125 1.125 0 0 1-1.125-1.125V7.875c0-.621.504-1.125 1.125-1.125H6.75a9.06 9.06 0 0 1 1.5.124m7.5 10.376h3.375c.621 0 1.125-.504 1.125-1.125V11.25c0-4.46-3.243-8.161-7.5-8.876a9.06 9.06 0 0 0-1.5-.124H9.375c-.621 0-1.125.504-1.125 1.125v3.5m7.5 10.375H9.375a1.125 1.125 0 0 1-1.125-1.125v-9.25m12 6.625v-1.875a3.375 3.375 0 0 0-3.375-3.375h-1.5a1.125 1.125 0 0 1-1.125-1.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H9.75" />
                                </svg>
                                {{ t('tasks.remove_duplicates') }}
                            </button>
                            <button v-if="sequenceActions.length > 0"
                                    type="button"
                                    @click="clearSequence"
                                    class="text-xs text-red-400/70 hover:text-red-400 transition-colors flex items-center gap-1 font-medium">
                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                </svg>
                                {{ t('tasks.clear_series') }}
                            </button>
                        </div>
                    </div>

                    <div v-if="sequenceActions.length > 0" class="space-y-2 mb-4 max-h-72 sm:max-h-60 overflow-y-auto pr-1 sm:pr-2">
                        <div v-for="(act, idx) in sequenceActions" :key="idx" class="glass-card p-2.5 sm:p-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2 sm:gap-4 border border-white/5 hover:border-white/20 hover:bg-white/[0.04] transition-all duration-200">
                            <div class="flex items-start gap-2.5 sm:gap-3 min-w-0 w-full">
                                <span class="w-5 h-5 rounded-full bg-emerald-500/10 text-emerald-400 flex items-center justify-center text-[10px] font-bold font-mono flex-shrink-0">{{ idx + 1 }}</span>
                                <span class="text-lg flex-shrink-0">{{ typeIcons[act.task_type] }}</span>
                                <div class="text-xs min-w-0 flex-1">
                                    <p class="font-semibold text-white/90 wrap-anywhere leading-snug">{{ typeLabels[act.task_type] }}</p>
                                    <p class="text-white/40 text-[10px] mt-1 wrap-anywhere leading-relaxed">
                                        <span v-if="['stop_production', 'start_production', 'collect_building'].includes(act.task_type)" class="inline-flex items-center gap-1.5 flex-wrap">
                                            <span class="inline-flex items-center gap-1 text-emerald-400 font-semibold">
                                                <img v-if="getBuildingInfo(null, act).icon"
                                                     :src="getBuildingInfo(null, act).icon"
                                                     class="w-4 h-4 object-contain rounded flex-shrink-0"
                                                     @error="handleBuildingIconError($event, getBuildingInfo(null, act).raw || act.meta?.building)" />
                                                <span v-else class="text-xs flex-shrink-0">🏭</span>
                                                <span>{{ t('tasks.building') }}: {{ getBuildingInfo(null, act).name || t('tasks.building') }}</span>
                                            </span>
                                            <span class="font-mono text-white/50 bg-white/5 px-1.5 py-0.5 rounded text-[9px]">
                                                {{ t('tasks.grid_number', { id: act.payload.grid }) }}
                                            </span>
                                        </span>
                                        <span v-if="act.task_type === 'apply_buff'" class="inline-flex items-center gap-1.5 flex-wrap">
                                            <span class="inline-flex items-center gap-1 text-amber-300 font-medium">
                                                <img v-if="getBuffInfo(null, act).icon"
                                                     :src="getBuffInfo(null, act).icon"
                                                     class="w-4 h-4 object-contain rounded flex-shrink-0"
                                                     @error="handleBuffIconError($event, getBuffInfo(null, act).raw || act.meta?.buff)" />
                                                <span v-else class="text-xs flex-shrink-0">✨</span>
                                                <span>{{ t('tasks.buff') }}: <strong>{{ getBuffInfo(null, act).name }}</strong></span>
                                            </span>
                                            <span class="text-white/60">
                                                • {{ t('tasks.qty_short') }}: <strong>{{ act.payload.amount || 1 }}</strong>
                                            </span>
                                            <span v-if="(act.payload.target_scope || 'self') === 'friend'" class="text-amber-400 font-medium">
                                                • 👤 {{ t('tasks.friend') }}: <strong>{{ act.payload.target_player_name || t('tasks.unknown_friend') }}</strong>
                                            </span>
                                            <span v-else class="text-white/50">
                                                • 🏡 {{ t('tasks.my_zone') }}
                                            </span>
                                            <span class="inline-flex items-center gap-1 text-emerald-400 font-semibold">
                                                • <img v-if="getBuildingInfo(null, act).icon"
                                                     :src="getBuildingInfo(null, act).icon"
                                                     class="w-4 h-4 object-contain rounded flex-shrink-0"
                                                     @error="handleBuildingIconError($event, getBuildingInfo(null, act).raw || act.meta?.building)" />
                                                <span v-else class="text-xs flex-shrink-0">🏭</span>
                                                <span>{{ getBuildingInfo(null, act).name || t('tasks.building') }}</span>
                                            </span>
                                            <span class="font-mono text-white/50 bg-white/5 px-1.5 py-0.5 rounded text-[9px]">
                                                {{ t('tasks.grid_number', { id: act.payload.grid }) }}
                                            </span>
                                        </span>
                                        <span v-if="['send_geologist', 'send_explorer'].includes(act.task_type)" class="inline-flex items-center gap-1.5 flex-wrap">
                                            <span class="inline-flex items-center gap-1 text-emerald-300 font-medium">
                                                <img v-if="getSpecialistInfo(null, act).icon"
                                                     :src="getSpecialistInfo(null, act).icon"
                                                     class="w-4 h-4 object-contain rounded flex-shrink-0"
                                                     @error="handleSpecialistIconError($event)" />
                                                <span v-else class="text-xs flex-shrink-0">🎖️</span>
                                                <span>{{ getSpecialistInfo(null, act).name }}</span>
                                            </span>
                                            <span v-if="getSpecialistInfo(null, act).subTaskLabel" class="badge badge-neutral text-[9px]">
                                                🧭 {{ getSpecialistInfo(null, act).subTaskLabel }}
                                            </span>
                                        </span>
                                        <span v-if="act.task_type === 'collect_pickups'" class="inline-flex items-center gap-1.5 flex-wrap">
                                            <span class="badge badge-neutral text-[9px]">
                                                🧺 {{ act.payload?.pickup_type === 'event' ? t('tasks.event_pickups') : t('tasks.all_pickups') }}
                                            </span>
                                        </span>
                                        <span v-if="act.task_type === 'build_mine'" class="inline-flex items-center gap-1.5 flex-wrap">
                                            <span class="inline-flex items-center gap-1 text-emerald-400 font-semibold">
                                                <img v-if="getBuildingInfo(null, act).icon"
                                                     :src="getBuildingInfo(null, act).icon"
                                                     class="w-4 h-4 object-contain rounded flex-shrink-0"
                                                     @error="handleBuildingIconError($event, getBuildingInfo(null, act).raw || act.payload?.mine_name)" />
                                                <span v-else class="text-xs flex-shrink-0">⛏️</span>
                                                <span>{{ t('tasks.action.build_mine') }}: {{ getBuildingInfo(null, act).name || act.payload.mine_name || act.payload.deposit_name }}</span>
                                            </span>
                                            <span class="font-mono text-white/50 bg-white/5 px-1.5 py-0.5 rounded text-[9px]">
                                                {{ t('tasks.grid_number', { id: act.payload.grid }) }}
                                            </span>
                                        </span>
                                        <span v-if="act.task_type === 'upgrade_mine'" class="inline-flex items-center gap-1.5 flex-wrap">
                                            <span class="inline-flex items-center gap-1 text-emerald-400 font-semibold">
                                                <img v-if="getBuildingInfo(null, act).icon"
                                                     :src="getBuildingInfo(null, act).icon"
                                                     class="w-4 h-4 object-contain rounded flex-shrink-0"
                                                     @error="handleBuildingIconError($event, getBuildingInfo(null, act).raw || act.payload?.building_name)" />
                                                <span v-else class="text-xs flex-shrink-0">🏭</span>
                                                <span>{{ t('tasks.action.upgrade_mine') }}: {{ getBuildingInfo(null, act).name || act.payload.building_name }}</span>
                                            </span>
                                            <span class="font-mono text-white/50 bg-white/5 px-1.5 py-0.5 rounded text-[9px]">
                                                {{ t('tasks.grid_number', { id: act.payload.grid }) }}
                                            </span>
                                            <span v-if="act.payload.max_level" class="badge badge-emerald text-[9px]">
                                                {{ t('tasks.level_short') }} ≤ {{ act.payload.max_level }}
                                            </span>
                                        </span>
                                        <span v-if="act.task_type === 'produce_buff'" class="inline-flex items-center gap-1.5 flex-wrap">
                                            <span class="inline-flex items-center gap-1 text-emerald-400 font-semibold">
                                                <img v-if="getBuffInfo(null, act).icon"
                                                     :src="getBuffInfo(null, act).icon"
                                                     class="w-4 h-4 object-contain rounded flex-shrink-0"
                                                     @error="handleBuffIconError($event, act.payload?.recipe_name)" />
                                                <span v-else class="text-xs flex-shrink-0">🧪</span>
                                                <span>{{ t('tasks.action.produce_buff') }}: {{ getBuffInfo(null, act).name }} (x{{ act.payload.amount || 1 }})</span>
                                            </span>
                                            <span v-if="act.payload.stacks && act.payload.stacks > 1" class="text-white/60 text-[10px]">
                                                • {{ act.payload.stacks }} {{ t('tasks.produce_stacks').toLowerCase() }}
                                            </span>
                                            <span class="inline-flex items-center gap-1 text-white/60">
                                                • 🏭 {{ getBuildingName(act.payload.building_name || act.meta?.building?.building_name) }}
                                            </span>
                                            <span class="font-mono text-white/50 bg-white/5 px-1.5 py-0.5 rounded text-[9px]">
                                                {{ t('tasks.grid_number', { id: act.payload.grid }) }}
                                            </span>
                                        </span>
                                    </p>
                                </div>
                            </div>
                            <div class="flex items-center flex-wrap justify-end gap-1.5 sm:gap-2 flex-shrink-0 w-full sm:w-auto border-t sm:border-t-0 border-white/5 pt-2 sm:pt-0">
                                <!-- Move Up -->
                                <button type="button" :disabled="idx === 0" @click="moveActionUp(idx)" class="text-white/30 hover:text-emerald-400 disabled:opacity-20 transition-colors p-1" :title="t('tasks.move_up')">
                                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M4.5 15.75l7.5-7.5 7.5 7.5" />
                                    </svg>
                                </button>
                                <!-- Move Down -->
                                <button type="button" :disabled="idx === sequenceActions.length - 1" @click="moveActionDown(idx)" class="text-white/30 hover:text-emerald-400 disabled:opacity-20 transition-colors p-1" :title="t('tasks.move_down')">
                                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" />
                                    </svg>
                                </button>
                                <span class="text-[10px] text-amber-400 bg-amber-400/10 px-2 py-0.5 rounded-full border border-amber-400/20 font-mono ml-1 whitespace-nowrap order-first sm:order-none mr-auto sm:mr-0">
                                    {{ t('tasks.delay') }}: {{ act.delay_seconds }} {{ t('tasks.seconds_unit') }}.
                                </span>
                                <button type="button" @click="removeAction(idx)" class="text-white/30 hover:text-red-400 transition-colors p-1" :title="t('tasks.remove_step')">
                                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                    </svg>
                                </button>
                            </div>
                        </div>
                    </div>
                    <div v-else class="text-xs text-white/30 py-4 text-center border border-dashed border-white/10 rounded-lg mb-4">
                        {{ t('tasks.empty_series') }}
                    </div>

                    <!-- Форма добавления нового шага -->
                    <div class="bg-white/[0.02] border border-white/5 rounded-xl p-4">
                        <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-4">
                            <!-- Выбор типа действия для нового шага -->
                            <div>
                                <label class="block text-[10px] font-medium text-white/40 mb-1.5 uppercase">{{ t('tasks.step_action_type') }}</label>
                                <div class="relative">
                                    <button type="button" :disabled="!selectedAccountId"
                                            @click.stop="toggleStepActionDropdown"
                                            class="glass-select w-full flex items-center justify-between text-left text-xs py-2 disabled:opacity-50 disabled:cursor-not-allowed transition-all duration-300"
                                            :class="{ 'border-amber-500/40 bg-amber-500/5 text-amber-400/80': !selectedAccountId }">
                                        <span>{{ selectedAccountId ? stepActionTypeLabel : t('tasks.toast.select_account_first') }}</span>
                                        <svg class="w-3.5 h-3.5 text-white/30" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                        </svg>
                                    </button>
                                    <div v-if="selectedAccountId && activeDropdown === 'stepActionType'" class="absolute z-50 mt-1.5 w-full bg-dark-900 border border-white/15 shadow-2xl rounded-xl py-1.5 max-h-60 overflow-y-auto backdrop-blur-xl divide-y divide-white/5">
                                        <button type="button" @click="stepActionType = 'stop_production'; onStepActionTypeChange(); activeDropdown = null" class="w-full px-3 py-2 text-left text-xs text-white/90 hover:bg-emerald-500/20 hover:text-white transition-colors flex items-center gap-2">🛑 {{ t('tasks.action.stop_production') }}</button>
                                        <button type="button" @click="stepActionType = 'start_production'; onStepActionTypeChange(); activeDropdown = null" class="w-full px-3 py-2 text-left text-xs text-white/90 hover:bg-emerald-500/20 hover:text-white transition-colors flex items-center gap-2">▶️ {{ t('tasks.action.start_production') }}</button>
                                        <button type="button" @click="stepActionType = 'collect_building'; onStepActionTypeChange(); activeDropdown = null" class="w-full px-3 py-2 text-left text-xs text-white/90 hover:bg-emerald-500/20 hover:text-white transition-colors flex items-center gap-2">🎁 {{ t('tasks.action.collect_building') }}</button>
                                        <button type="button" @click="stepActionType = 'build_mine'; onStepActionTypeChange(); activeDropdown = null" class="w-full px-3 py-2 text-left text-xs text-white/90 hover:bg-emerald-500/20 hover:text-white transition-colors flex items-center gap-2">🏗️ {{ t('tasks.action.build_mine') }}</button>
                                        <button type="button" @click="stepActionType = 'upgrade_mine'; onStepActionTypeChange(); activeDropdown = null" class="w-full px-3 py-2 text-left text-xs text-white/90 hover:bg-emerald-500/20 hover:text-white transition-colors flex items-center gap-2">⬆️ {{ t('tasks.action.upgrade_mine') }}</button>
                                        <button type="button" @click="stepActionType = 'produce_buff'; onStepActionTypeChange(); activeDropdown = null" class="w-full px-3 py-2 text-left text-xs text-white/90 hover:bg-emerald-500/20 hover:text-white transition-colors flex items-center gap-2">🧪 {{ t('tasks.action.produce_buff') }}</button>
                                        <button type="button" @click="stepActionType = 'apply_buff'; onStepActionTypeChange(); activeDropdown = null" class="w-full px-3 py-2 text-left text-xs text-white/90 hover:bg-emerald-500/20 hover:text-white transition-colors flex items-center gap-2">⚡ {{ t('tasks.action.apply_buff') }}</button>
                                        <button type="button" @click="stepActionType = 'send_geologist'; onStepActionTypeChange(); activeDropdown = null" class="w-full px-3 py-2 text-left text-xs text-white/90 hover:bg-emerald-500/20 hover:text-white transition-colors flex items-center gap-2">⛏️ {{ t('tasks.action.send_geologist') }}</button>
                                        <button type="button" @click="stepActionType = 'send_explorer'; onStepActionTypeChange(); activeDropdown = null" class="w-full px-3 py-2 text-left text-xs text-white/90 hover:bg-emerald-500/20 hover:text-white transition-colors flex items-center gap-2">🧭 {{ t('tasks.action.send_explorer') }}</button>
                                        <button type="button" @click="stepActionType = 'collect_pickups'; onStepActionTypeChange(); activeDropdown = null" class="w-full px-3 py-2 text-left text-xs text-white/90 hover:bg-emerald-500/20 hover:text-white transition-colors flex items-center gap-2">🧺 {{ t('tasks.action.collect_pickups') }}</button>
                                        <button type="button" @click="stepActionType = 'collect_daily_login_reward'; onStepActionTypeChange(); activeDropdown = null" class="w-full px-3 py-2 text-left text-xs text-white/90 hover:bg-emerald-500/20 hover:text-white transition-colors flex items-center gap-2">🎁 {{ t('tasks.action.collect_daily_login_reward') }}</button>
                                    </div>
                                </div>
                            </div>

                            <!-- Кастомный выбор в зависимости от типа шага -->
                            <div class="md:col-span-2">
                                <label class="block text-[10px] font-medium text-white/40 mb-1.5 uppercase">{{ t('tasks.step_params') }}</label>
                                <p v-if="stepActionType === 'collect_daily_login_reward'" class="text-xs text-white/60 mb-3">
                                    🎁 {{ t('tasks.daily_login_hint') }}
                                </p>
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                    <!-- Селекторы целевой зоны и зданий/друзей -->
                                    <div class="col-span-2">
                                        <!-- 1. ЗОНА (для apply_buff выбирается ПЕРВОЙ) -->
                                        <div v-if="stepActionType === 'apply_buff'" class="mb-3">
                                            <label class="block text-[10px] font-medium text-white/40 mb-1.5 uppercase">{{ t('tasks.where_apply') }}</label>
                                            <div class="grid grid-cols-1 xs:grid-cols-2 gap-2">
                                                <button type="button" @click="stepTargetScope = 'self'; onTargetScopeChange()"
                                                        class="px-3 py-1.5 rounded-lg text-xs font-semibold border transition-all duration-300"
                                                        :class="stepTargetScope === 'self' ? 'bg-emerald-500/20 text-emerald-400 border-emerald-500/30' : 'bg-white/5 text-white/40 border-transparent hover:bg-white/10'">
                                                    🏡 {{ t('tasks.my_zone') }}
                                                </button>
                                                <button type="button" @click="stepTargetScope = 'friend'; onTargetScopeChange()"
                                                        class="px-3 py-1.5 rounded-lg text-xs font-semibold border transition-all duration-300"
                                                        :class="stepTargetScope === 'friend' ? 'bg-amber-500/20 text-amber-400 border-amber-500/30' : 'bg-white/5 text-white/40 border-transparent hover:bg-white/10'">
                                                    👤 {{ t('tasks.friend_zone') }}
                                                </button>
                                            </div>
                                        </div>

                                        <!-- 2. ВЫБОР ДРУГА (если выбрана Зона друга) -->
                                        <div v-if="stepActionType === 'apply_buff' && stepTargetScope === 'friend'" class="mb-3">
                                            <div class="flex items-center justify-between mb-1.5">
                                                <label class="block text-[10px] font-medium text-white/40 uppercase">{{ t('tasks.friend') }}</label>
                                                <button v-if="selectedFriend" type="button" @click="fetchFriendZoneBuildings(true)" :disabled="loadingFriendZone"
                                                        class="text-[10px] text-amber-400 hover:text-amber-300 transition-colors flex items-center gap-1 disabled:opacity-50">
                                                    <svg class="w-3 h-3" :class="{ 'animate-spin': loadingFriendZone }" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0 3.181 3.183a8.25 8.25 0 0 0 13.803-3.7M4.031 9.865a8.25 8.25 0 0 1 13.803-3.7l3.181 3.182m0-4.991v4.99" />
                                                    </svg>
                                                    <span>{{ t('tasks.refresh_friend_zone') }}</span>
                                                </button>
                                            </div>
                                            <div class="relative">
                                                <button type="button" @click.stop="activeDropdown = activeDropdown === 'friendList' ? null : 'friendList'"
                                                        class="glass-select w-full flex items-center justify-between text-left text-xs py-2 bg-dark-900/40 transition-all duration-300"
                                                        :class="{ 'border-amber-500/40 bg-amber-500/5': !selectedFriend }">
                                                    <span v-if="selectedFriend" class="flex items-center gap-2">
                                                        <span>👤 {{ selectedFriend.nickname || selectedFriend.username }} ({{ t('tasks.level') }} {{ selectedFriend.playerLevel }})</span>
                                                    </span>
                                                    <span v-else class="text-amber-400/80 font-medium">{{ t('tasks.select_friend') }}</span>
                                                    <svg class="w-3.5 h-3.5 text-white/30" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                                    </svg>
                                                </button>
                                                <div v-if="activeDropdown === 'friendList'" class="absolute z-50 mt-1.5 w-full bg-dark-900 border border-white/15 shadow-2xl rounded-xl py-1.5 max-h-60 overflow-y-auto backdrop-blur-xl divide-y divide-white/5">
                                                    <button v-for="friend in friendsList" :key="friend.id" type="button" @click="selectFriend(friend); activeDropdown = null" class="w-full px-3 py-2 text-left text-xs text-white/90 hover:bg-emerald-500/20 hover:text-white transition-colors flex justify-between items-center">
                                                        <span>👤 {{ friend.nickname || friend.username }} ({{ t('tasks.level') }} {{ friend.playerLevel }})</span>
                                                    </button>
                                                    <div v-if="friendsList.length === 0" class="px-3 py-2 text-xs text-white/40">
                                                        {{ t('tasks.friends_empty') }}
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- 3. БАФФ (для домашней зоны — сразу; для друга — после выбора друга) -->
                                        <div v-if="stepActionType === 'apply_buff' && (stepTargetScope === 'self' || (stepTargetScope === 'friend' && selectedFriend))" class="mb-3">
                                            <label class="block text-[10px] font-medium text-white/40 mb-1.5 uppercase">{{ t('tasks.buff') }}</label>
                                            <button type="button" @click="openBuffModal"
                                                    class="glass-select w-full flex items-center justify-between text-left text-xs py-2 bg-dark-900/40 transition-all duration-300"
                                                    :class="{ 'border-amber-500/40 bg-amber-500/5': !selectedBuff }">
                                                <span v-if="selectedBuff" class="flex items-center gap-2 min-w-0">
                                                    <img alt="" v-if="getBuffIcon(selectedBuff)" :src="getBuffIcon(selectedBuff)" class="w-5 h-5 object-contain flex-shrink-0" @error="handleBuffIconError($event, selectedBuff)" />
                                                    <span class="truncate">{{ getStarBuffName(selectedBuff) }} ({{ selectedBuff.amount }})</span>
                                                    <span v-if="buffDurationLabel(selectedBuff)" class="badge badge-emerald text-[9px] flex-shrink-0">⏱ {{ buffDurationLabel(selectedBuff) }}</span>
                                                </span>
                                                <span v-else class="text-amber-400/80 font-medium">{{ t('tasks.select_buff') }} ({{ totalBuffsCount }} {{ t('tasks.avail_short') }})</span>
                                                <svg class="w-3.5 h-3.5 text-white/30 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                                </svg>
                                            </button>
                                            <p v-if="!selectedBuff" class="text-[10px] text-white/30 mt-1.5">{{ t('tasks.buff_first_hint') }}</p>
                                        </div>

                                        <!-- 4. ЗДАНИЯ (для остановки/запуска/сбора — сразу; для баффа — после выбора баффа) -->
                                        <div v-if="['stop_production', 'start_production', 'collect_building'].includes(stepActionType) || (stepActionType === 'apply_buff' && selectedBuff)" class="mb-3">
                                            <div class="flex items-center justify-between mb-1.5">
                                                <label class="block text-[10px] font-medium text-white/40 uppercase">
                                                    {{ t('tasks.selected_targets', { count: selectedBuildings.length }) }}
                                                </label>
                                                <button v-if="selectedBuildings.length > 0" type="button" @click="clearSelectedBuildings" class="text-[10px] text-red-400/80 hover:text-red-400 transition-colors">
                                                    {{ t('tasks.modal.clear_selection') }}
                                                </button>
                                            </div>

                                            <!-- Список выбранных чипов зданий -->
                                            <div v-if="selectedBuildings.length > 0" class="flex flex-wrap gap-2 mb-2 max-h-40 overflow-y-auto p-2 bg-dark-900/40 rounded-xl border border-white/5">
                                                <div v-for="(bTarget, bIdx) in selectedBuildings" :key="bTarget.id"
                                                     class="glass-card px-2.5 py-1.5 flex items-center gap-2 text-xs border border-emerald-500/30 bg-emerald-500/10 rounded-lg max-w-full">
                                                    <span class="text-[9px] px-1.5 py-0.5 rounded font-medium flex-shrink-0"
                                                          :class="bTarget.scope === 'friend' ? 'bg-amber-500/20 text-amber-300' : 'bg-emerald-500/20 text-emerald-300'">
                                                        {{ bTarget.scope === 'friend' ? ('👤 ' + (bTarget.friend?.nickname || bTarget.friend?.username || t('tasks.friend'))) : '🏡 ' + t('tasks.my_city') }}
                                                    </span>
                                                    <img alt="" v-if="getBuildingIcon(bTarget.building)" :src="getBuildingIcon(bTarget.building)" class="w-4 h-4 object-contain flex-shrink-0" @error="handleBuildingIconError($event, bTarget.building)" />
                                                    <span class="text-white/90 font-medium truncate text-xs">{{ getBuildingName(bTarget.building) }} (Grid #{{ bTarget.buildingGrid }})</span>
                                                    <button type="button" @click="removeSelectedBuilding(bIdx)" class="text-white/40 hover:text-red-400 transition-colors ml-1 font-bold flex-shrink-0">✕</button>
                                                </div>
                                            </div>

                                            <!-- Кнопка вызова модального окна выбора зданий -->
                                            <div>
                                                <button v-if="stepTargetScope === 'self'" type="button" @click="openBuildingModal('self')"
                                                        class="glass-select w-full flex items-center justify-between text-left text-xs py-2 bg-dark-900/40 transition-all duration-300"
                                                        :class="{ 'border-amber-500/40 bg-amber-500/5': selectedBuildings.length === 0 }">
                                                    <span class="flex items-center gap-2 truncate">
                                                        <span>🏭 {{ t('tasks.select_buildings') }}</span>
                                                        <span v-if="selectedBuildings.length > 0" class="badge badge-emerald text-[10px]">{{ selectedBuildings.length }}</span>
                                                    </span>
                                                    <svg class="w-3.5 h-3.5 text-white/30 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                                    </svg>
                                                </button>
                                                <button v-else type="button" @click="openBuildingModal('friend')" :disabled="!selectedFriend"
                                                        class="glass-select w-full flex items-center justify-between text-left text-xs py-2 bg-dark-900/40 disabled:opacity-50 transition-all duration-300"
                                                        :class="{ 'border-amber-500/40 bg-amber-500/5': !selectedFriend }">
                                                    <span class="flex items-center gap-2 truncate">
                                                        <span>👤 {{ t('tasks.modal.select_friend_building') }}</span>
                                                        <span v-if="selectedBuildings.filter(b => b.scope === 'friend').length > 0" class="badge badge-emerald text-[10px]">{{ selectedBuildings.filter(b => b.scope === 'friend').length }}</span>
                                                        <span v-else-if="selectedFriend && friendBuildings.length > 0" class="text-[10px] text-white/40 font-mono">({{ friendBuildings.length }} {{ t('tasks.buildings_short') }})</span>
                                                        <span v-else-if="selectedFriend && loadingFriendZone" class="text-[10px] text-amber-400">({{ t('tasks.loading_zone') }}...)</span>
                                                        <span v-else-if="selectedFriend && friendZoneError" class="text-[10px] text-red-400">({{ t('tasks.friend_zone_error') }})</span>
                                                    </span>
                                                    <svg class="w-3.5 h-3.5 text-white/30 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                                    </svg>
                                                </button>
                                            </div>
                                        </div>

                                        <!-- СПЕЦИАЛИСТЫ (для отправки геологов / разведчиков) -->
                                        <div v-if="['send_geologist', 'send_explorer'].includes(stepActionType)" class="mb-3">
                                            <div class="flex items-center justify-between mb-1.5">
                                                <label class="block text-[10px] font-medium text-white/40 uppercase">
                                                    {{ t('tasks.selected_specialists', { count: selectedSpecialists.length }) }}
                                                </label>
                                                <button v-if="selectedSpecialists.length > 0" type="button" @click="clearSelectedSpecialists" class="text-[10px] text-red-400/80 hover:text-red-400 transition-colors">
                                                    {{ t('tasks.modal.clear_selection') }}
                                                </button>
                                            </div>

                                            <!-- Список выбранных чипов специалистов -->
                                            <div v-if="selectedSpecialists.length > 0" class="flex flex-wrap gap-2 mb-2 max-h-40 overflow-y-auto p-2 bg-dark-900/40 rounded-xl border border-white/5">
                                                <div v-for="(spec, sIdx) in selectedSpecialists" :key="getSpecialistId(spec)"
                                                     class="glass-card px-2.5 py-1.5 flex items-center gap-2 text-xs border border-emerald-500/30 bg-emerald-500/10 rounded-lg max-w-full">
                                                    <img alt="" v-if="getSpecialistIcon(spec.type)" :src="getSpecialistIcon(spec.type)" class="w-5 h-5 object-contain flex-shrink-0" @error="handleSpecialistIconError($event, spec.type)" />
                                                    <span class="text-white/90 font-medium truncate text-xs">{{ spec.name || getSpecialistTypeName(spec.type) }}</span>
                                                    <button type="button" @click="removeSelectedSpecialist(sIdx)" class="text-white/40 hover:text-red-400 transition-colors ml-1 font-bold flex-shrink-0">✕</button>
                                                </div>
                                            </div>

                                            <button type="button" @click="openSpecialistModal"
                                                    class="glass-select w-full flex items-center justify-between text-left text-xs py-2 bg-dark-900/40 transition-all duration-300"
                                                    :class="{ 'border-amber-500/40 bg-amber-500/5': selectedSpecialists.length === 0 }">
                                                <span class="flex items-center gap-2 truncate">
                                                    <span>🎖️ {{ t('tasks.select_specialists') }}</span>
                                                    <span v-if="selectedSpecialists.length > 0" class="badge badge-emerald text-[10px]">{{ selectedSpecialists.length }}</span>
                                                </span>
                                                <svg class="w-3.5 h-3.5 text-white/30 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                                </svg>
                                            </button>
                                        </div>

                                        <!-- ЗАЛЕЖИ (для постройки шахт) -->
                                        <div v-if="stepActionType === 'build_mine'" class="mb-3">
                                            <div class="flex items-center justify-between mb-1.5">
                                                <label class="block text-[10px] font-medium text-white/40 uppercase">
                                                    {{ t('tasks.selected_targets', { count: selectedDeposits.length }) }}
                                                </label>
                                                <button v-if="selectedDeposits.length > 0" type="button" @click="clearSelectedDeposits" class="text-[10px] text-red-400/80 hover:text-red-400 transition-colors">
                                                    {{ t('tasks.modal.clear_selection') }}
                                                </button>
                                            </div>

                                            <!-- Список выбранных чипов залежей -->
                                            <div v-if="selectedDeposits.length > 0" class="flex flex-wrap gap-2 mb-2 max-h-40 overflow-y-auto p-2 bg-dark-900/40 rounded-xl border border-white/5">
                                                <div v-for="(dep, dIdx) in selectedDeposits" :key="dep.grid"
                                                     class="glass-card px-2.5 py-1.5 flex items-center gap-2 text-xs border border-emerald-500/30 bg-emerald-500/10 rounded-lg max-w-full">
                                                    <img alt="" v-if="getBuildingIcon(dep.mine_name)" :src="getBuildingIcon(dep.mine_name)" class="w-4 h-4 object-contain flex-shrink-0" @error="handleBuildingIconError($event, dep.mine_name)" />
                                                    <span v-else class="text-xs">⛏️</span>
                                                    <span class="text-white/90 font-medium truncate text-xs">{{ getBuildingName(dep.mine_name) }} (Grid #{{ dep.grid }})</span>
                                                    <button type="button" @click="removeSelectedDeposit(dIdx)" class="text-white/40 hover:text-red-400 transition-colors ml-1 font-bold flex-shrink-0">✕</button>
                                                </div>
                                            </div>

                                            <button type="button" @click="openDepositModal"
                                                    class="glass-select w-full flex items-center justify-between text-left text-xs py-2 bg-dark-900/40 transition-all duration-300"
                                                    :class="{ 'border-amber-500/40 bg-amber-500/5': selectedDeposits.length === 0 }">
                                                <span class="flex items-center gap-2 truncate">
                                                    <span>⛏️ {{ t('tasks.select_deposits') }}</span>
                                                    <span v-if="selectedDeposits.length > 0" class="badge badge-emerald text-[10px]">{{ selectedDeposits.length }}</span>
                                                </span>
                                                <svg class="w-3.5 h-3.5 text-white/30 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                                </svg>
                                            </button>
                                        </div>

                                        <!-- ШАХТЫ (для улучшения шахт) -->
                                        <div v-if="stepActionType === 'upgrade_mine'" class="mb-3">
                                            <div class="flex items-center justify-between mb-1.5">
                                                <label class="block text-[10px] font-medium text-white/40 uppercase">
                                                    {{ t('tasks.selected_targets', { count: selectedMines.length }) }}
                                                </label>
                                                <button v-if="selectedMines.length > 0" type="button" @click="clearSelectedMines" class="text-[10px] text-red-400/80 hover:text-red-400 transition-colors">
                                                    {{ t('tasks.modal.clear_selection') }}
                                                </button>
                                            </div>

                                            <!-- Список выбранных чипов шахт -->
                                            <div v-if="selectedMines.length > 0" class="flex flex-wrap gap-2 mb-2 max-h-40 overflow-y-auto p-2 bg-dark-900/40 rounded-xl border border-white/5">
                                                <div v-for="(mine, mIdx) in selectedMines" :key="mine.grid"
                                                     class="glass-card px-2.5 py-1.5 flex items-center gap-2 text-xs border border-emerald-500/30 bg-emerald-500/10 rounded-lg max-w-full">
                                                    <img alt="" v-if="getBuildingIcon(mine.building_name)" :src="getBuildingIcon(mine.building_name)" class="w-4 h-4 object-contain flex-shrink-0" @error="handleBuildingIconError($event, mine.building_name)" />
                                                    <span v-else class="text-xs">🏭</span>
                                                    <span class="text-white/90 font-medium truncate text-xs">{{ getBuildingName(mine.building_name) }} (Grid #{{ mine.grid }})</span>
                                                    <button type="button" @click="removeSelectedMine(mIdx)" class="text-white/40 hover:text-red-400 transition-colors ml-1 font-bold flex-shrink-0">✕</button>
                                                </div>
                                            </div>

                                            <button type="button" @click="openMineModal"
                                                    class="glass-select w-full flex items-center justify-between text-left text-xs py-2 bg-dark-900/40 transition-all duration-300"
                                                    :class="{ 'border-amber-500/40 bg-amber-500/5': selectedMines.length === 0 }">
                                                <span class="flex items-center gap-2 truncate">
                                                    <span>🏭 {{ t('tasks.select_mines') }}</span>
                                                    <span v-if="selectedMines.length > 0" class="badge badge-emerald text-[10px]">{{ selectedMines.length }}</span>
                                                </span>
                                                <svg class="w-3.5 h-3.5 text-white/30 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                                </svg>
                                            </button>
                                        </div>

                                        <!-- МАСТЕРСКИЕ И РЕЦЕПТЫ (для производства баффов) -->
                                        <div v-if="stepActionType === 'produce_buff'" class="mb-3 space-y-3">
                                            <!-- Выбор мастерской -->
                                            <div>
                                                <label class="block text-[10px] font-medium text-white/40 mb-1.5 uppercase">
                                                    {{ t('tasks.select_producer') }}
                                                </label>
                                                <div v-if="selectedProducer" class="flex items-center justify-between p-2.5 bg-dark-900/40 rounded-xl border border-emerald-500/30 bg-emerald-500/10 mb-2">
                                                    <div class="flex items-center gap-2.5 min-w-0">
                                                        <img v-if="getBuildingIcon(selectedProducer.building_name)"
                                                             :src="getBuildingIcon(selectedProducer.building_name)"
                                                             class="w-6 h-6 object-contain flex-shrink-0"
                                                             @error="handleBuildingIconError($event, selectedProducer.building_name)" />
                                                        <span v-else class="text-sm">🏭</span>
                                                        <div class="truncate text-xs">
                                                            <p class="text-white/90 font-semibold truncate">{{ getBuildingName(selectedProducer.building_name) }}</p>
                                                            <p class="text-[10px] text-white/40 font-mono">{{ t('tasks.grid_number', { id: selectedProducer.grid }) }} • Lvl {{ selectedProducer.upgrade_level }}</p>
                                                        </div>
                                                    </div>
                                                    <button type="button" @click="openProducerModal" class="btn-secondary btn-sm text-[10px] py-1 px-2">
                                                        {{ t('common.change') || 'Change' }}
                                                    </button>
                                                </div>
                                                <button v-else type="button" @click="openProducerModal"
                                                        class="glass-select w-full flex items-center justify-between text-left text-xs py-2 bg-dark-900/40 border-amber-500/40 bg-amber-500/5">
                                                    <span class="flex items-center gap-2 truncate text-amber-400/90">
                                                        <span>🏭 {{ t('tasks.select_producer') }}</span>
                                                    </span>
                                                    <svg class="w-3.5 h-3.5 text-white/30 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                                    </svg>
                                                </button>
                                            </div>

                                            <!-- Выбор рецепта (если мастерская выбрана) -->
                                            <div v-if="selectedProducer">
                                                <label class="block text-[10px] font-medium text-white/40 mb-1.5 uppercase">
                                                    {{ t('tasks.select_recipe') }}
                                                </label>
                                                <div v-if="selectedRecipe" class="p-2.5 bg-dark-900/40 rounded-xl border border-emerald-500/30 bg-emerald-500/10 mb-2 space-y-2">
                                                    <div class="flex items-center justify-between">
                                                        <div class="flex items-center gap-2.5 min-w-0">
                                                            <img v-if="getBuffIcon(selectedRecipe.name)"
                                                                 :src="getBuffIcon(selectedRecipe.name)"
                                                                 class="w-6 h-6 object-contain flex-shrink-0"
                                                                 @error="handleBuffIconError($event, selectedRecipe.name)" />
                                                            <span v-else class="text-sm">🧪</span>
                                                            <div class="truncate text-xs">
                                                                <p class="text-white/90 font-semibold truncate">{{ getRecipeName(selectedRecipe.name) }}</p>
                                                                <p class="text-[10px] text-white/40">⏱️ {{ formatSeconds(selectedRecipe.duration_seconds) }}</p>
                                                            </div>
                                                        </div>
                                                        <button type="button" @click="openProducerModal" class="btn-secondary btn-sm text-[10px] py-1 px-2">
                                                            {{ t('common.change') || 'Change' }}
                                                        </button>
                                                    </div>
                                                </div>
                                                <button v-else type="button" @click="openProducerModal"
                                                        class="glass-select w-full flex items-center justify-between text-left text-xs py-2 bg-dark-900/40 border-amber-500/40 bg-amber-500/5">
                                                    <span class="flex items-center gap-2 truncate text-amber-400/90">
                                                        <span>🧪 {{ t('tasks.select_recipe') }}</span>
                                                    </span>
                                                    <svg class="w-3.5 h-3.5 text-white/30 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                                    </svg>
                                                </button>
                                            </div>

                                            <!-- Количество и стеки (если рецепт выбран) -->
                                            <div v-if="selectedProducer && selectedRecipe" class="space-y-3 pt-2 border-t border-white/5">
                                                <div v-if="selectedRecipe.max_amount_per_order === 1 && selectedRecipe.stacks_supported === false" class="text-[11px] text-amber-300/90 py-1 flex items-center gap-1.5">
                                                    <span>ℹ️</span>
                                                    <span>{{ t('tasks.production.single_item_only') }}</span>
                                                </div>
                                                <div v-else class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                                    <div v-if="selectedRecipe.max_amount_per_order !== 1">
                                                        <div class="flex items-center justify-between mb-1">
                                                            <label class="block text-[10px] font-medium text-white/40 uppercase">
                                                                {{ t('tasks.produce_amount') }} (1..{{ selectedRecipe.max_amount_per_order || 25 }})
                                                            </label>
                                                            <span class="text-xs font-mono font-bold text-emerald-400">{{ produceAmount }}</span>
                                                        </div>
                                                        <input type="range" min="1" :max="selectedRecipe.max_amount_per_order || 25" v-model.number="produceAmount" class="w-full accent-emerald-500 cursor-pointer">
                                                    </div>

                                                    <div v-if="selectedRecipe.stacks_supported !== false">
                                                        <label class="block text-[10px] font-medium text-white/40 mb-1 uppercase">
                                                            {{ t('tasks.produce_stacks') }} (1..{{ selectedRecipe.max_stacks_per_order || 200 }})
                                                        </label>
                                                        <input type="number" min="1" :max="selectedRecipe.max_stacks_per_order || 200" v-model.number="produceStacks" class="glass-input w-full text-xs py-1.5 font-mono">
                                                    </div>
                                                </div>

                                                <!-- Сводка стоимости и времени -->
                                                <div class="p-2.5 bg-white/[0.02] border border-white/5 rounded-xl text-xs space-y-1.5">
                                                    <div class="flex items-center justify-between text-[11px] text-white/50">
                                                        <span>⏱️ {{ t('tasks.production_duration') }}:</span>
                                                        <span class="font-mono text-white/90 font-semibold">{{ formatSeconds(totalProduceDuration) }}</span>
                                                    </div>
                                                    <div v-if="totalProduceResources.length > 0" class="pt-1.5 border-t border-white/5">
                                                        <p class="text-[10px] text-white/40 mb-1 uppercase font-medium flex items-center gap-1">
                                                            <span>{{ t('tasks.cost_summary') }}:</span>
                                                            <span v-if="selectedRecipe.cost_is_lower_bound" class="text-amber-400" :title="t('tasks.production.progressive_cost_hint')">
                                                                (≥ {{ t('tasks.production.from_price') }})
                                                            </span>
                                                        </p>
                                                        <div class="flex flex-wrap gap-1.5">
                                                            <span v-for="c in totalProduceResources" :key="c.resource"
                                                                  class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[11px]"
                                                                  :class="c.is_population ? 'bg-blue-500/10 text-blue-300 border border-blue-500/20' : 'bg-white/5 text-white/80'">
                                                                <span>{{ c.is_population ? '👥 ' + formatResourceName(c.resource) : formatResourceName(c.resource) }}:</span>
                                                                <strong class="font-mono" :class="c.is_population ? 'text-blue-400' : 'text-emerald-400'">{{ Number(c.count).toLocaleString() }}</strong>
                                                            </span>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>


                                    <!-- Тип поиска (для специалистов) -->
                                    <div v-if="['send_geologist', 'send_explorer'].includes(stepActionType)">
                                        <div class="relative">
                                            <button type="button" @click.stop="activeDropdown = activeDropdown === 'searchType' ? null : 'searchType'" class="glass-select w-full flex items-center justify-between text-left text-xs py-2 bg-dark-900/40">
                                                <span>{{ specialistSearchTypeLabel }}</span>
                                                <svg class="w-3.5 h-3.5 text-white/30" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                                </svg>
                                            </button>
                                            <div v-if="activeDropdown === 'searchType'" class="absolute z-50 mt-1.5 w-full bg-dark-900 border border-white/15 shadow-2xl rounded-xl py-1.5 max-h-60 overflow-y-auto backdrop-blur-xl divide-y divide-white/5">
                                                <button v-if="stepActionType === 'send_geologist'" type="button" @click="payload.task_type = 0; onSearchTypeChange(); activeDropdown = null" class="w-full px-3 py-2 text-left text-xs text-white/90 hover:bg-emerald-500/20 hover:text-white transition-colors">{{ t('tasks.search_deposits') }}</button>
                                                <template v-if="stepActionType === 'send_explorer'">
                                                    <button type="button" @click="payload.task_type = 1; onSearchTypeChange(); activeDropdown = null" class="w-full px-3 py-2 text-left text-xs text-white/90 hover:bg-emerald-500/20 hover:text-white transition-colors">{{ t('tasks.search_treasure') }}</button>
                                                    <button type="button" @click="payload.task_type = 2; onSearchTypeChange(); activeDropdown = null" class="w-full px-3 py-2 text-left text-xs text-white/90 hover:bg-emerald-500/20 hover:text-white transition-colors">{{ t('tasks.search_adventure') }}</button>
                                                </template>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Цель поиска / Длительность (для специалистов) -->
                                    <div v-if="['send_geologist', 'send_explorer'].includes(stepActionType)">
                                        <div class="relative">
                                            <button type="button" @click.stop="activeDropdown = activeDropdown === 'subTask' ? null : 'subTask'" class="glass-select w-full flex items-center justify-between text-left text-xs py-2 bg-dark-900/40">
                                                <span>{{ specialistSubTaskLabel }}</span>
                                                <svg class="w-3.5 h-3.5 text-white/30" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                                </svg>
                                            </button>
                                            <div v-if="activeDropdown === 'subTask'" class="absolute z-50 mt-1.5 w-full bg-dark-900 border border-white/15 shadow-2xl rounded-xl py-1.5 max-h-60 overflow-y-auto backdrop-blur-xl divide-y divide-white/5">
                                                <button v-for="st in availableSubTasks" :key="st.id" type="button" @click="payload.sub_task_id = st.id; activeDropdown = null" class="w-full px-3 py-2 text-left text-xs text-white/90 hover:bg-emerald-500/20 hover:text-white transition-colors">
                                                    {{ st.name }}
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Задержка после шага -->
                            <div>
                                <label for="task-step-delay" class="block text-[10px] font-medium text-white/40 mb-1.5 uppercase">{{ t('tasks.step_delay') }}</label>
                                <div class="flex items-center gap-2">
                                    <input id="task-step-delay" type="number" min="0" required v-model.number="stepDelay" :aria-label="t('tasks.step_delay')" class="glass-input w-full text-xs py-1.5">
                                    <label for="task-step-delay" class="text-[10px] text-white/40 font-semibold uppercase cursor-pointer">{{ t('tasks.seconds_unit') }}</label>
                                </div>
                            </div>
                        </div>

                        <div class="flex justify-end">
                            <button type="button" @click="addStepToSequence" class="w-full sm:w-auto justify-center px-4 py-2 rounded-lg text-xs font-semibold bg-emerald-500/20 text-emerald-400 border border-emerald-500/30 hover:bg-emerald-500/30 transition-all duration-300 flex items-center gap-1.5">
                                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                                </svg>
                                {{ t('tasks.add_step') }}
                            </button>
                        </div>
                    </div>
                </div>

                <button type="submit" :disabled="scheduling" class="btn-primary flex items-center justify-center gap-2 disabled:opacity-50 w-full sm:w-auto px-5 sm:px-6 py-2.5 sm:py-3 text-xs sm:text-sm"
                        :class="{ 'bg-gradient-to-r from-amber-500 to-orange-600 border-amber-500/30': editingTaskId }">
                    <Spinner v-if="scheduling" size="sm" class="text-white" />
                    <svg v-else class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                    </svg>
                    {{ scheduling ? t('tasks.saving') : (editingTaskId ? t('tasks.save_changes') : t('tasks.schedule_series')) }}
                </button>
            </form>
        </div>

        <!-- Список запланированных задач -->
        <div>
            <h2 class="text-base sm:text-lg font-semibold text-white flex items-center gap-2 mb-4 sm:mb-5">
                <svg class="w-5 h-5 text-emerald-400" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                </svg>
                <span>{{ t('tasks.scheduled_tasks') }}</span>
                <span class="badge badge-neutral text-[10px]">{{ tasks.length }}</span>
            </h2>

            <!-- Skeleton while tasks are loading -->
            <div v-if="loadingPlanner && tasks.length === 0" class="space-y-6">
                <div class="glass-card overflow-hidden">
                    <div class="px-5 py-3 border-b border-white/5 bg-white/[0.02]">
                        <div class="w-40 h-4 rounded skeleton"></div>
                    </div>
                    <div class="divide-y divide-white/5">
                        <div v-for="i in 3" :key="'task-skeleton-' + i" class="p-5 flex items-center gap-3">
                            <div class="w-10 h-10 rounded-xl skeleton flex-shrink-0"></div>
                            <div class="flex-1 min-w-0">
                                <div class="w-48 h-4 rounded skeleton mb-2"></div>
                                <div class="w-32 h-3 rounded skeleton"></div>
                            </div>
                            <div class="w-24 h-8 rounded-lg skeleton hidden sm:block"></div>
                            <div class="w-16 h-8 rounded-lg skeleton"></div>
                        </div>
                    </div>
                </div>
            </div>
            <TaskList v-else
                      :tasks="tasks"
                      :filteredTasks="filteredTasks"
                      :accounts="accounts"
                      v-model:searchQuery="taskSearchQuery"
                      v-model:accountFilter="taskAccountFilter"
                      v-model:statusFilter="taskStatusFilter">
                <div v-for="(accountGroup, accountName) in groupedTasks" :key="accountName" class="glass-card overflow-hidden">
                    <div class="px-3.5 sm:px-5 py-2.5 sm:py-3 border-b border-white/5 bg-white/[0.02] flex items-center justify-between gap-2">
                        <h3 class="font-medium text-white/60 flex items-center gap-2 text-xs sm:text-sm truncate">
                            <svg class="w-4 h-4 text-emerald-400/60 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 1 1-7.5 0 3.75 3.75 0 0 1 7.5 0ZM4.501 20.118a7.5 7.5 0 0 1 14.998 0A17.933 17.933 0 0 1 12 21.75c-2.676 0-5.216-.584-7.499-1.632Z" />
                            </svg>
                            <span class="truncate">{{ accountName }}</span>
                            <span class="badge badge-neutral text-[10px] flex-shrink-0">{{ accountGroup.taskCount }} {{ t('tasks.tasks_word') }}</span>
                        </h3>
                        <button v-if="accountGroup.accountId"
                                type="button"
                                @click="openCreateGroupModal(accountGroup.accountId)"
                                class="btn-secondary btn-sm text-[11px] py-1 px-2.5 flex items-center gap-1.5 flex-shrink-0">
                            <span>+</span>
                            <span>{{ t('tasks.create_group') }}</span>
                        </button>
                    </div>

                    <template v-for="taskGroup in accountGroup.groups" :key="taskGroup.key">
                        <div class="border-b border-white/5 last:border-b-0 transition-colors"
                             :class="{
                                 'bg-emerald-500/10 border-emerald-500/30': isGroupDropTarget(taskGroup.key, accountName),
                                 'opacity-50': Boolean(draggedGroupId && taskGroup.id && draggedGroupId === taskGroup.id)
                             }">
                            <div class="w-full px-3.5 sm:px-5 py-2.5 flex items-center justify-between gap-2 hover:bg-white/[0.03] transition-colors select-none"
                                 :draggable="taskGroup.key !== '__ungrouped__'"
                                 @dragstart="onGroupDragStart($event, taskGroup, accountName)"
                                 @dragover="onGroupHeaderDragOver($event, taskGroup, accountName)"
                                 @dragleave="onGroupHeaderDragLeave($event, taskGroup)"
                                 @drop="onGroupHeaderDrop($event, taskGroup, accountName)"
                                 @dragend="onGroupDragEnd">

                                <div class="flex items-center gap-2 min-w-0 flex-1 cursor-pointer"
                                     @click="toggleTaskGroup(accountName, taskGroup.key)">
                                    <span v-if="taskGroup.key !== '__ungrouped__'"
                                          class="cursor-grab active:cursor-grabbing text-white/30 hover:text-white/70 p-0.5 flex-shrink-0"
                                          :title="t('tasks.move_up')">
                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5" />
                                        </svg>
                                    </span>
                                    <svg class="w-4 h-4 text-white/40 transition-transform flex-shrink-0"
                                         :class="{ 'rotate-180': !isTaskGroupCollapsed(accountName, taskGroup.key) }"
                                         fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                    </svg>
                                    <span class="text-sm font-medium text-white/90 truncate">{{ taskGroup.name || t('tasks.ungrouped') }}</span>
                                    <span class="badge badge-neutral text-[10px]">{{ taskGroup.tasks.length }} {{ t('tasks.tasks_word') }}</span>
                                </div>

                                <div v-if="taskGroup.key !== '__ungrouped__'" class="flex items-center gap-1 flex-shrink-0" @click.stop>
                                    <button type="button" @click="openRenameGroupModal(taskGroup)" class="p-1 text-white/40 hover:text-white transition-colors rounded" :title="t('tasks.rename_group')">
                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L10.582 16.07a4.5 4.5 0 0 1-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 0 1 1.13-1.897l8.932-8.931Zm0 0L19.5 7.125M18 14v4.75A2.25 2.25 0 0 1 15.75 21H5.25A2.25 2.25 0 0 1 3 18.75V8.25A2.25 2.25 0 0 1 5.25 6H10" />
                                        </svg>
                                    </button>
                                    <button type="button" @click="handleDeleteGroup(taskGroup)" :disabled="Boolean(deletingGroups[taskGroup.id])" class="p-1 text-white/40 hover:text-red-400 transition-colors rounded disabled:opacity-40 flex items-center justify-center" :title="t('tasks.delete_group')">
                                        <Spinner v-if="deletingGroups[taskGroup.id]" size="xs" class="text-red-400" />
                                        <svg v-else class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                        </svg>
                                    </button>
                                </div>
                            </div>

                            <div v-show="!isTaskGroupCollapsed(accountName, taskGroup.key)"
                                 class="p-2.5 sm:p-5 space-y-3 sm:space-y-4"
                                 @dragover.prevent="onGroupDropzoneDragOver($event, taskGroup, accountName)"
                                 @dragleave="onGroupDropzoneDragLeave($event, taskGroup)"
                                 @drop="onDropGroup($event, accountName, taskGroup.tasks, taskGroup.key)">
                                <TaskCard v-for="task in taskGroup.tasks" :key="task.id"
                                  :task="task"
                                  :isDragging="draggedTaskId === task.id"
                                  :isDragOver="dropTargetTaskId === task.id"
                                  :dropPosition="dropTargetTaskId === task.id ? dropPosition : null"
                                  :typeIcons="typeIcons"
                                  :typeLabels="typeLabels"
                                  :isExpanded="expandedTasks[task.id]"
                                  :isExecuting="executingTasks[task.id]"
                                  :isStarting="Boolean(startingTasks[task.id])"
                                  :isStopping="stoppingTasks[task.id]"
                                  :isToggling="Boolean(togglingTasks[task.id])"
                                  :isDuplicating="duplicatingTaskId === task.id"
                                  :isDeleting="Boolean(deletingTasks[task.id])"
                                  :executingActions="executingActions"
                                  :getTaskActionsList="getTaskActionsList"
                                  :getSubTaskLabel="getSubTaskLabel"
                                  :getTaskNextRunText="getTaskNextRunText"
                                  :formatDateTime="formatDateTime"
                                  :formatInterval="formatInterval"
                                  :utcTimeToLocal="utcTimeToLocal"
                                  :getTaskLastResultBadge="getTaskLastResultBadge"
                                  :getActionStepStatus="getActionStepStatus"
                                  :getActionStepError="getActionStepError"
                                  :getBuildingInfo="getBuildingInfo"
                                  :getBuffInfo="getBuffInfo"
                                  :getSpecialistInfo="getSpecialistInfo"
                                  :handleBuildingIconError="handleBuildingIconError"
                                  :handleBuffIconError="handleBuffIconError"
                                  :handleSpecialistIconError="handleSpecialistIconError"
                                  @toggle-expand="toggleTaskExpanded"
                                  @toggle-active="toggleTask"
                                  @execute="runTaskNow"
                                  @stop="stopTaskNow"
                                  @execute-action="runSingleActionNow"
                                  @edit="editTask"
                                  @duplicate="handleDuplicateTask"
                                  @delete="deleteTask"
                                  @dragstart="onTaskDragStart($event, task, accountName, taskGroup.key)"
                                  @dragover="onTaskDragOver($event, task, accountName, taskGroup.key)"
                                  @dragleave="onTaskDragLeave($event, task)"
                                  @dragend="onTaskDragEnd" />

                                <div v-if="taskGroup.tasks.length === 0"
                                     class="border-2 border-dashed border-white/10 rounded-xl p-6 text-center text-white/30 text-xs transition-colors hover:border-emerald-500/40 hover:bg-emerald-500/5">
                                    {{ t('tasks.empty_group_dropzone') }}
                                </div>
                            </div>
                        </div>
                    </template>
                </div>
            </TaskList>
        </div>

        <!-- МОДАЛЬНЫЕ ОКНА ВЫБОРА -->
        <BuildingPicker :showModal="showBuildingModal"
                        v-model:tab="buildingModalTab"
                        v-model:buildingSearch="buildingSearch"
                        v-model:friendBuildingSearch="friendBuildingSearch"
                        v-model:onlyAvailable="onlyAvailableBuildingFilter"
                        :isCollectBuildingAction="stepActionType === 'collect_building'"
                        :getClickableInfo="getClickableInfo"
                        :selectedBuildings="selectedBuildings"
                        :filteredBuildings="filteredBuildings"
                        :searchedFriendBuildings="searchedFriendBuildings"
                        :selectedFriend="selectedFriend"
                        :loadingFriendZone="loadingFriendZone"
                        :friendZoneError="friendZoneError"
                        :zone="zone"
                        :isSelectedBuilding="isSelectedBuilding"
                        :getBuildingIcon="getBuildingIcon"
                        :getBuildingName="getBuildingName"
                        :handleBuildingIconError="handleBuildingIconError"
                        @close="closeBuildingModal"
                        @select-all="selectAllFilteredBuildings"
                        @clear="clearSelectedBuildings"
                        @toggle-building="toggleBuildingSelection"
                        @refresh-friend-zone="() => fetchFriendZoneBuildings(true)" />

        <SpecialistPicker :showModal="showSpecialistModal"
                          v-model:specialistSearch="specialistSearch"
                          :selectedSpecialists="selectedSpecialists"
                          :filteredSpecialistsModal="filteredSpecialistsModal"
                          :getSpecialistId="getSpecialistId"
                          :isSelectedSpecialist="isSelectedSpecialist"
                          :getSpecialistIcon="getSpecialistIcon"
                          :getSpecialistTypeName="getSpecialistTypeName"
                          :handleSpecialistIconError="handleSpecialistIconError"
                          @close="closeSpecialistModal"
                          @select-all="selectAllFilteredSpecialists"
                          @clear="clearSelectedSpecialists"
                          @toggle-specialist="toggleSpecialistSelection" />

        <BuffPicker :showModal="showBuffModal"
                    v-model:buffSearch="buffSearch"
                    :selectedBuffId="payload.unique_id1"
                    :filteredBuffsModal="filteredBuffsModal"
                    :getStarBuffName="getStarBuffName"
                    :buffDurationLabel="buffDurationLabel"
                    :getBuffIcon="getBuffIcon"
                    :handleBuffIconError="handleBuffIconError"
                    @close="closeBuffModal"
                    @select-buff="selectBuff" />

        <DepositPicker :showModal="showDepositModal"
                       v-model:depositSearch="depositSearch"
                       :selectedDeposits="selectedDeposits"
                       :deposits="buildableDeposits"
                       :loading="loadingDeposits"
                       :isSelectedDeposit="isSelectedDeposit"
                       :getBuildingIcon="getBuildingIcon"
                       :getBuildingName="getBuildingName"
                       :getDepositName="getDepositName"
                       :handleBuildingIconError="handleBuildingIconError"
                       @close="closeDepositModal"
                       @select-all="selectAllDeposits"
                       @clear="clearSelectedDeposits"
                       @toggle-deposit="toggleDepositSelection"
                       @refresh="fetchBuildableDeposits(selectedAccountId, true)" />

        <MinePicker :showModal="showMineModal"
                    v-model:mineSearch="mineSearch"
                    v-model:maxLevel="upgradeMaxLevel"
                    :selectedMines="selectedMines"
                    :mines="upgradableMines"
                    :loading="loadingMines"
                    :isSelectedMine="isSelectedMine"
                    :getBuildingIcon="getBuildingIcon"
                    :getBuildingName="getBuildingName"
                    :handleBuildingIconError="handleBuildingIconError"
                    @close="closeMineModal"
                    @select-all="selectAllMines"
                    @clear="clearSelectedMines"
                    @toggle-mine="toggleMineSelection"
                    @refresh="fetchUpgradableMines(selectedAccountId, true)" />

        <ProducerPicker :showModal="showProducerModal"
                        v-model:producerSearch="producerSearch"
                        :selectedProducer="selectedProducer"
                        :selectedRecipeName="selectedRecipe?.name"
                        :producers="buffProducers"
                        :warehouseResources="zone?.resources || []"
                        :loading="loadingProducers"
                        :getBuildingIcon="getBuildingIcon"
                        :getBuildingName="getBuildingName"
                        :getBuffIcon="getBuffIcon"
                        :handleBuildingIconError="handleBuildingIconError"
                        :handleBuffIconError="handleBuffIconError"
                        @close="closeProducerModal"
                        @select-producer="selectProducer"
                        @select-recipe="selectRecipe"
                        @clear-producer="clearSelectedProducer" />

        <!-- МОДАЛЬНОЕ ОКНО СОЗДАНИЯ / ПЕРЕИМЕНОВАНИЯ ГРУППЫ -->
        <div v-if="showGroupModal" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/70 backdrop-blur-sm" @click.self="closeGroupModal">
            <div class="glass-card w-full max-w-md p-5 sm:p-6 space-y-4 border border-white/10 shadow-2xl rounded-2xl bg-dark-900/95">
                <div class="flex items-center justify-between pb-3 border-b border-white/10">
                    <h3 class="text-sm sm:text-base font-semibold text-white">
                        {{ groupModalMode === 'create' ? t('tasks.create_group') : t('tasks.rename_group') }}
                    </h3>
                    <button type="button" @click="closeGroupModal" class="text-white/40 hover:text-white transition-colors">
                        ✕
                    </button>
                </div>

                <form @submit.prevent="submitGroupModal" class="space-y-4">
                    <div v-if="groupModalMode === 'create' && accounts.length > 1 && !groupFormAccountId">
                        <label class="block text-xs font-medium text-white/40 mb-1.5 uppercase">{{ t('tasks.game_account') }}</label>
                        <select v-model="groupFormAccountId" class="glass-select w-full text-xs sm:text-sm py-2" required>
                            <option v-for="acc in accounts" :key="acc.id" :value="acc.id">
                                {{ acc.nickname || acc.username }}
                            </option>
                        </select>
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-white/40 mb-1.5 uppercase">{{ t('tasks.new_group_name') }}</label>
                        <input type="text" v-model="groupFormName" maxlength="120" required autofocus
                               :placeholder="t('tasks.group_name_placeholder')"
                               class="glass-input w-full text-xs sm:text-sm py-2 px-3">
                    </div>

                    <div class="flex items-center justify-end gap-2 pt-2 border-t border-white/10">
                        <button type="button" @click="closeGroupModal" class="btn-secondary text-xs px-4 py-2">
                            {{ t('common.cancel') || 'Cancel' }}
                        </button>
                        <button type="submit" :disabled="savingGroup || !groupFormName.trim()" class="btn-primary text-xs px-4 py-2 flex items-center justify-center gap-1.5 disabled:opacity-50">
                            <Spinner v-if="savingGroup" size="xs" class="text-white" />
                            <span>{{ savingGroup ? (t('common.saving') || 'Saving...') : (t('common.save') || 'Save') }}</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';
import axios from 'axios';
import { tasksApi } from '../services/api/tasks';
import { accountsApi } from '../services/api/accounts';
import { showToast } from '../toast';
import { t, gameAny, gameAnyLookup, intlLocale } from '../lang';
import { humanizeGameId, resourceName, buildingName, isBuffableBuilding, getBuildingCategory } from '../lang/gameNames';
import { canBuffTarget, isBuildingBuff, isFriendZoneBuff, getBuffDurations, formatBuffDuration } from '../lang/buffTargets';
import { getGameImageUrl, handleGameImageError } from '../services/gameImageService';
import { deduplicateSequenceActions } from '../services/taskDeduplication';
import { getTaskResultPresentation, getStepResultPresentation } from '../services/taskResultPresentation';
import { getTaskActionsList, isInvalidTaskSequence } from '../services/taskActionList';
import { createPlannerSyncCoordinator } from '../services/plannerSyncCoordinator';

import Spinner from '../components/Spinner.vue';
import SchedulePicker from '../components/tasks/SchedulePicker.vue';
import BuildingPicker from '../components/tasks/BuildingPicker.vue';
import SpecialistPicker from '../components/tasks/SpecialistPicker.vue';
import BuffPicker from '../components/tasks/BuffPicker.vue';
import DepositPicker from '../components/tasks/DepositPicker.vue';
import MinePicker from '../components/tasks/MinePicker.vue';
import ProducerPicker from '../components/tasks/ProducerPicker.vue';
import TaskCard from '../components/tasks/TaskCard.vue';
import TaskList from '../components/tasks/TaskList.vue';
        const tasks = ref([]);
        const accounts = ref([]);
        const taskGroups = ref([]);
        const loadingPlanner = ref(true);
        const scheduling = ref(false);
        const executingTasks = ref({});
        const startingTasks = ref({});
        const stoppingTasks = ref({});
        const togglingTasks = ref({});
        const deletingTasks = ref({});
        const deletingGroups = ref({});
        const executingActions = ref({});

        const taskSearchQuery = ref('');
        const taskAccountFilter = ref('');
        const taskStatusFilter = ref('');

        const selectedAccountId = ref('');
        const taskName = ref('');
        const taskGroupName = ref('');
        const activeDropdown = ref(null);
        const taskType = ref('sequence');
        const runAtTime = ref('');

        // Task Group Modal State
        const showGroupModal = ref(false);
        const groupModalMode = ref('create'); // 'create' | 'rename'
        const groupFormAccountId = ref('');
        const groupFormName = ref('');
        const groupFormTargetId = ref(null);
        const savingGroup = ref(false);

        const openCreateGroupModal = (accountId = null) => {
            groupModalMode.value = 'create';
            groupFormAccountId.value = accountId || selectedAccountId.value || (accounts.value[0]?.id ?? '');
            groupFormName.value = '';
            groupFormTargetId.value = null;
            showGroupModal.value = true;
        };

        const openRenameGroupModal = (taskGroup) => {
            groupModalMode.value = 'rename';
            groupFormAccountId.value = taskGroup.accountId || '';
            groupFormName.value = taskGroup.name;
            groupFormTargetId.value = taskGroup.id;
            showGroupModal.value = true;
        };

        const closeGroupModal = () => {
            showGroupModal.value = false;
            groupFormName.value = '';
            groupFormTargetId.value = null;
            savingGroup.value = false;
        };

        const submitGroupModal = async () => {
            const name = groupFormName.value.trim();
            if (!name) return;

            savingGroup.value = true;
            try {
                if (groupModalMode.value === 'create') {
                    const accId = Number(groupFormAccountId.value);
                    const res = await tasksApi.createTaskGroup({ account_id: accId, name });
                    const created = res.group || res;
                    taskGroups.value.push(created);
                    showToast(t('tasks.toast.group_created'));
                } else {
                    const gId = groupFormTargetId.value;
                    const res = await tasksApi.updateTaskGroup(gId, { name });
                    const updated = res.group || res;
                    const idx = taskGroups.value.findIndex(g => g.id === gId);
                    if (idx !== -1) {
                        const oldName = taskGroups.value[idx].name;
                        taskGroups.value[idx] = updated;
                        // Update local tasks with oldName to newName
                        tasks.value.forEach(t => {
                            if (t.group_name === oldName) {
                                t.group_name = name;
                            }
                        });
                    }
                    showToast(t('tasks.toast.group_updated'));
                }
                closeGroupModal();
            } catch (err) {
                const msg = err.response?.data?.message || err.message;
                showToast(msg, 'error');
            } finally {
                savingGroup.value = false;
            }
        };

        const handleDeleteGroup = async (taskGroup) => {
            if (!taskGroup.id) return;
            if (deletingGroups.value[taskGroup.id]) return;
            const confirmMsg = t('tasks.delete_group_confirm', { name: taskGroup.name });
            if (!window.confirm(confirmMsg)) return;

            deletingGroups.value[taskGroup.id] = true;
            try {
                await tasksApi.deleteTaskGroup(taskGroup.id);
                taskGroups.value = taskGroups.value.filter(g => g.id !== taskGroup.id);
                // Unlink tasks in memory
                tasks.value.forEach(t => {
                    if (t.group_name === taskGroup.name) {
                        t.group_name = null;
                    }
                });
                showToast(t('tasks.toast.group_deleted'));
            } catch (err) {
                showToast(err.response?.data?.message || err.message, 'error');
            } finally {
                deletingGroups.value[taskGroup.id] = false;
            }
        };

        // New scheduling fields
        const scheduleType = ref('daily');
        const runAtDatetime = ref('');
        const intervalHours = ref(0);
        const intervalMinutes = ref(0);

        // Action series
        const sequenceActions = ref([]);
        const stepActionType = ref('stop_production');
        const stepDelay = ref(5);

        const selectedAccount = computed(() => {
            return accounts.value.find(a => Number(a.id) === Number(selectedAccountId.value));
        });

        const selectedAccountLabel = computed(() => {
            const acc = selectedAccount.value;
            if (!acc) return t('tasks.select_account');
            return `${acc.nickname || acc.username} (${(acc.region || '').toUpperCase()})`;
        });

        const taskGroupOptions = computed(() => {
            const accountId = Number(selectedAccountId.value);
            if (!accountId) return [];

            const list = taskGroups.value
                .filter(g => Number(g.account_id) === accountId)
                .map(g => ({ id: g.id, name: g.name }));

            const names = new Set(list.map(g => g.name));
            tasks.value
                .filter(task => Number(task.account_id) === accountId && task.group_name)
                .forEach(task => {
                    const name = String(task.group_name).trim();
                    if (name && !names.has(name)) {
                        names.add(name);
                        list.push({ id: null, name });
                    }
                });

            return list.sort((a, b) => a.name.localeCompare(b.name));
        });

        const stepActionTypeLabel = computed(() => {
            const labels = {
                stop_production: '🛑 ' + t('tasks.action.stop_production'),
                start_production: '▶️ ' + t('tasks.action.start_production'),
                collect_building: '🎁 ' + t('tasks.action.collect_building'),
                build_mine: '🏗️ ' + t('tasks.action.build_mine'),
                upgrade_mine: '⬆️ ' + t('tasks.action.upgrade_mine'),
                produce_buff: '🧪 ' + t('tasks.action.produce_buff'),
                apply_buff: '⚡ ' + t('tasks.action.apply_buff'),
                send_geologist: '⛏️ ' + t('tasks.action.send_geologist'),
                send_explorer: '🧭 ' + t('tasks.action.send_explorer'),
                collect_pickups: '🧺 ' + t('tasks.action.collect_pickups'),
                collect_daily_login_reward: '🎁 ' + t('tasks.action.collect_daily_login_reward')
            };
            return labels[stepActionType.value] || t('tasks.select_action');
        });

        const specialistSearchTypeLabel = computed(() => {
            if (stepActionType.value === 'send_geologist') {
                return t('tasks.search_deposits');
            }
            if (stepActionType.value === 'send_explorer') {
                return payload.value.task_type === 2 ? t('tasks.search_adventure') : t('tasks.search_treasure');
            }
            return t('tasks.select_search_type');
        });

        const specialistSubTaskLabel = computed(() => {
            const st = availableSubTasks.value.find(s => s.id === payload.value.sub_task_id);
            return st ? st.name : t('tasks.select_target');
        });

        const zone = ref({ buildings: [], specialists: [], buffs: [] });
        const payload = ref({});

        // Modal state
        const showBuildingModal = ref(false);
        const showSpecialistModal = ref(false);
        const showBuffModal = ref(false);
        const showDepositModal = ref(false);
        const showMineModal = ref(false);
        const showProducerModal = ref(false);

        const buildingCategories = ['All', 'Basic', 'Improved', 'Advanced', 'Elite'];
        const buildingSearch = ref('');
        const buildingFilter = ref('All');
        const friendBuildingFilter = ref('All');

        const specialistSearch = ref('');
        const buffSearch = ref('');
        const depositSearch = ref('');
        const mineSearch = ref('');
        const producerSearch = ref('');
        const upgradeMaxLevel = ref(7);

        const buildableDeposits = ref([]);
        const upgradableMines = ref([]);
        const buffProducers = ref([]);
        const loadingDeposits = ref(false);
        const loadingMines = ref(false);
        const loadingProducers = ref(false);

        const selectedBuildings = ref([]);
        const selectedSpecialists = ref([]);
        const selectedBuff = ref(null);
        const selectedDeposits = ref([]);
        const selectedMines = ref([]);
        const selectedProducer = ref(null);
        const selectedRecipe = ref(null);
        const produceAmount = ref(25);
        const produceStacks = ref(1);
        const buildingModalTab = ref('self');

        const stepTargetScope = ref('self');
        const selectedFriend = ref(null);
        const selectedFriendBuilding = ref(null);
        const friendBuildings = ref([]);
        const friendZonesCache = ref({});
        const loadingFriendZone = ref(false);
        const friendZoneError = ref(false);
        const stepAmount = ref(1);
        const showFriendBuildingModal = ref(false);
        const friendBuildingSearch = ref('');

        const clickableBuildings = ref([]);
        const onlyAvailableBuildingFilter = ref(false);
        const loadingClickableBuildings = ref(false);

        const fetchClickableBuildings = async (accountId) => {
            if (!accountId) return;
            loadingClickableBuildings.value = true;
            try {
                const res = await axios.get(`/api/game/clickable-buildings?account_id=${accountId}`);
                clickableBuildings.value = res.data?.data || [];
            } catch (err) {
                clickableBuildings.value = [];
            } finally {
                loadingClickableBuildings.value = false;
            }
        };

        const getClickableInfo = (b) => {
            if (!b) return null;
            const grid = Number(b.buildingGrid || b.grid);
            return clickableBuildings.value.find(item => Number(item.grid) === grid) || null;
        };

        const fetchBuildableDeposits = async (accountId, forceRefresh = false) => {
            if (!accountId) return;
            loadingDeposits.value = true;
            try {
                const res = await axios.get(`/api/game/buildable-deposits?account_id=${accountId}${forceRefresh ? '&refresh=1' : ''}`);
                buildableDeposits.value = res.data?.data || [];
            } catch (err) {
                buildableDeposits.value = [];
            } finally {
                loadingDeposits.value = false;
            }
        };

        const fetchUpgradableMines = async (accountId, forceRefresh = false) => {
            if (!accountId) return;
            loadingMines.value = true;
            try {
                const maxLvl = Number(upgradeMaxLevel.value || 7);
                const res = await axios.get(`/api/game/upgradable-mines?account_id=${accountId}&max_level=${maxLvl}${forceRefresh ? '&refresh=1' : ''}`);
                upgradableMines.value = res.data?.data || [];
            } catch (err) {
                upgradableMines.value = [];
            } finally {
                loadingMines.value = false;
            }
        };

        watch(upgradeMaxLevel, () => {
            if (showMineModal.value && selectedAccountId.value) {
                fetchUpgradableMines(selectedAccountId.value);
            }
        });

        const openDepositModal = async () => {
            if (!selectedAccountId.value) return;
            showDepositModal.value = true;
            await fetchBuildableDeposits(selectedAccountId.value);
        };

        const closeDepositModal = () => {
            showDepositModal.value = false;
        };

        const openMineModal = async () => {
            if (!selectedAccountId.value) return;
            showMineModal.value = true;
            await fetchUpgradableMines(selectedAccountId.value);
        };

        const closeMineModal = () => {
            showMineModal.value = false;
        };

        const fetchBuffProducers = async (accountId, forceRefresh = false) => {
            if (!accountId) return;
            loadingProducers.value = true;
            try {
                const res = await axios.get(`/api/game/buff-producers?account_id=${accountId}${forceRefresh ? '&refresh=1' : ''}`);
                buffProducers.value = res.data?.data || [];
            } catch (err) {
                buffProducers.value = [];
            } finally {
                loadingProducers.value = false;
            }
        };

        const openProducerModal = async () => {
            if (!selectedAccountId.value) return;
            producerSearch.value = '';
            showProducerModal.value = true;
            await fetchBuffProducers(selectedAccountId.value);
        };

        const closeProducerModal = () => {
            showProducerModal.value = false;
        };

        const selectProducer = (producer) => {
            selectedProducer.value = producer;
            selectedRecipe.value = null;
        };

        const selectRecipe = (recipe) => {
            selectedRecipe.value = recipe;
            if (recipe.max_amount_per_order === 1) {
                produceAmount.value = 1;
            }
            if (recipe.stacks_supported === false) {
                produceStacks.value = 1;
            }
            showProducerModal.value = false;
        };

        const clearSelectedProducer = () => {
            selectedProducer.value = null;
            selectedRecipe.value = null;
        };

        const totalProduceResources = computed(() => {
            if (!selectedRecipe.value || !selectedRecipe.value.costs) return [];
            const amt = Number(produceAmount.value || 1);
            const stk = Number(produceStacks.value || 1);
            return selectedRecipe.value.costs.map(c => ({
                resource: c.resource,
                count: Number(c.count) * amt * stk,
                is_population: Boolean(c.is_population || c.resource === 'Population'),
            }));
        });

        const totalProduceDuration = computed(() => {
            if (!selectedRecipe.value) return 0;
            const amt = Number(produceAmount.value || 1);
            const stk = Number(produceStacks.value || 1);
            return Number(selectedRecipe.value.duration_seconds || 0) * amt * stk;
        });

        const getRecipeName = (name) => {
            if (!name) return '';
            return resourceName(name) || humanizeGameId(name);
        };

        const formatSeconds = (seconds) => {
            const s = Number(seconds || 0);
            if (s <= 0) return '0s';
            const hours = Math.floor(s / 3600);
            const mins = Math.floor((s % 3600) / 60);
            const secs = s % 60;
            const parts = [];
            if (hours > 0) parts.push(`${hours}${t('tasks.unit.h')}`);
            if (mins > 0) parts.push(`${mins}${t('tasks.unit.m')}`);
            if (secs > 0 && hours === 0) parts.push(`${secs}${t('tasks.unit.s')}`);
            return parts.join(' ');
        };

        const isSelectedDeposit = (grid) => {
            return selectedDeposits.value.some(d => Number(d.grid) === Number(grid));
        };

        const toggleDepositSelection = (deposit) => {
            if (!deposit.allowed) return;
            const idx = selectedDeposits.value.findIndex(d => Number(d.grid) === Number(deposit.grid));
            if (idx >= 0) {
                selectedDeposits.value.splice(idx, 1);
            } else {
                selectedDeposits.value.push({ ...deposit });
            }
        };

        const selectAllDeposits = () => {
            const available = buildableDeposits.value.filter(d => d.allowed);
            selectedDeposits.value = [...available];
        };

        const clearSelectedDeposits = () => {
            selectedDeposits.value = [];
        };

        const removeSelectedDeposit = (index) => {
            selectedDeposits.value.splice(index, 1);
        };

        const isSelectedMine = (grid) => {
            return selectedMines.value.some(m => Number(m.grid) === Number(grid));
        };

        const toggleMineSelection = (mine) => {
            const maxLvl = Number(upgradeMaxLevel.value || 7);
            if (!mine.allowed || mine.level >= maxLvl) return;
            const idx = selectedMines.value.findIndex(m => Number(m.grid) === Number(mine.grid));
            if (idx >= 0) {
                selectedMines.value.splice(idx, 1);
            } else {
                selectedMines.value.push({ ...mine });
            }
        };

        const selectAllMines = () => {
            const maxLvl = Number(upgradeMaxLevel.value || 7);
            const available = upgradableMines.value.filter(m => m.allowed && m.level < maxLvl);
            selectedMines.value = [...available];
        };

        const clearSelectedMines = () => {
            selectedMines.value = [];
        };

        const removeSelectedMine = (index) => {
            selectedMines.value.splice(index, 1);
        };

        const getDepositName = (name) => {
            if (!name) return '';
            return resourceName(name) || humanizeGameId(name);
        };

        // Multi-select building helpers
        const getBuildingTargetId = (buildingGrid, scope = 'self', friendId = null) => {
            return scope === 'friend' ? `friend:${friendId}:${buildingGrid}` : `self:${buildingGrid}`;
        };

        const isSelectedBuilding = (buildingGrid, scope = 'self', friendId = null) => {
            const id = getBuildingTargetId(buildingGrid, scope, friendId);
            return selectedBuildings.value.some(b => b.id === id);
        };

        const toggleBuildingSelection = (building, scope = 'self', friend = null) => {
            const friendId = scope === 'friend' ? friend?.id : null;
            const id = getBuildingTargetId(building.buildingGrid, scope, friendId);
            const index = selectedBuildings.value.findIndex(b => b.id === id);
            if (index >= 0) {
                selectedBuildings.value.splice(index, 1);
            } else {
                selectedBuildings.value.push({
                    id,
                    scope,
                    buildingGrid: building.buildingGrid,
                    building: { ...building },
                    friend: friend ? { ...friend } : null
                });
            }
        };

        const removeSelectedBuilding = (index) => {
            selectedBuildings.value.splice(index, 1);
        };

        const clearSelectedBuildings = () => {
            selectedBuildings.value = [];
        };

        const selectAllFilteredBuildings = () => {
            if (buildingModalTab.value === 'self') {
                filteredBuildings.value.forEach(b => {
                    if (!isSelectedBuilding(b.buildingGrid, 'self')) {
                        toggleBuildingSelection(b, 'self');
                    }
                });
            } else if (buildingModalTab.value === 'friend' && selectedFriend.value) {
                searchedFriendBuildings.value.forEach(b => {
                    if (!isSelectedBuilding(b.buildingGrid, 'friend', selectedFriend.value.id)) {
                        toggleBuildingSelection(b, 'friend', selectedFriend.value);
                    }
                });
            }
        };

        // Multi-select specialist helpers
        const getSpecialistId = (s) => {
            const u2 = s.uniqueID2 || s.uniqueId2 || 0;
            return `${s.uniqueId1}_${u2}`;
        };

        const isSelectedSpecialist = (s) => {
            const id = getSpecialistId(s);
            return selectedSpecialists.value.some(sp => getSpecialistId(sp) === id);
        };

        const toggleSpecialistSelection = (s) => {
            const id = getSpecialistId(s);
            const index = selectedSpecialists.value.findIndex(sp => getSpecialistId(sp) === id);
            if (index >= 0) {
                selectedSpecialists.value.splice(index, 1);
            } else {
                selectedSpecialists.value.push({ ...s });
            }
        };

        const removeSelectedSpecialist = (index) => {
            selectedSpecialists.value.splice(index, 1);
        };

        const clearSelectedSpecialists = () => {
            selectedSpecialists.value = [];
        };

        const selectAllFilteredSpecialists = () => {
            filteredSpecialistsModal.value.forEach(s => {
                if (!isSelectedSpecialist(s)) {
                    toggleSpecialistSelection(s);
                }
            });
        };

        const friendsList = computed(() => {
            return zone.value?.friends || [];
        });

        const filteredFriendBuildings = computed(() => {
            let list = friendBuildings.value;
            if (['stop_production', 'start_production'].includes(stepActionType.value)) {
                list = list.filter(b => isBuffableBuilding(b));
            } else if (stepActionType.value === 'apply_buff') {
                if (selectedBuff.value?.buffName_string) {
                    const buffKey = selectedBuff.value.buffName_string;
                    list = list.filter(b => canBuffTarget(buffKey, b.buildingName_string || b.buildingName || ''));
                }
            }
            return list;
        });

        const searchedFriendBuildings = computed(() => {
            let list = filteredFriendBuildings.value;

            if (friendBuildingFilter.value && friendBuildingFilter.value !== 'All') {
                list = list.filter(b => getBuildingCategory(b) === friendBuildingFilter.value);
            }

            if (friendBuildingSearch.value) {
                const q = friendBuildingSearch.value.toLowerCase();
                list = list.filter(b => getBuildingName(b).toLowerCase().includes(q) || String(b.buildingGrid).includes(q));
            }
            return list;
        });

        const selectFriend = (friend) => {
            selectedFriend.value = friend;
            selectedFriendBuilding.value = null;
            payload.value.grid = '';

            if (friend) {
                if (!friend.id) {
                    showToast(t('tasks.toast.friend_no_id'), 'error');
                    return;
                }
                const cacheKey = `${selectedAccountId.value}:${friend.id}`;
                if (friendZonesCache.value[cacheKey]) {
                    friendBuildings.value = friendZonesCache.value[cacheKey];
                    friendZoneError.value = false;
                } else {
                    friendBuildings.value = [];
                }
                fetchFriendZoneBuildings();
            } else {
                friendBuildings.value = [];
            }
        };

        const fetchFriendZoneBuildings = async (force = false) => {
            if (!selectedAccountId.value || !selectedFriend.value) return;
            const friendId = selectedFriend.value.id;
            const cacheKey = `${selectedAccountId.value}:${friendId}`;

            if (force) {
                delete friendZonesCache.value[cacheKey];
            }

            if (force || !friendZonesCache.value[cacheKey] || friendZonesCache.value[cacheKey].length === 0) {
                loadingFriendZone.value = true;
            }
            friendZoneError.value = false;
            try {
                const url = `/api/accounts/${selectedAccountId.value}/friends/${friendId}/zone` + (force ? '?refresh=1' : '');
                const res = await axios.get(url);
                if (res.data.success && Array.isArray(res.data.buildings)) {
                    friendBuildings.value = res.data.buildings;
                    friendZonesCache.value[cacheKey] = res.data.buildings;
                    if (force) {
                        showToast(t('tasks.toast.friend_zone_refreshed'), 'success');
                    }
                } else if (!friendZonesCache.value[cacheKey]) {
                    friendZoneError.value = true;
                }
            } catch (e) {
                if (!friendZonesCache.value[cacheKey] || force) {
                    friendZoneError.value = true;
                }
                const msg = e.response?.data?.message || t('tasks.toast.friend_zone_error');
                showToast(msg, 'error');
            } finally {
                loadingFriendZone.value = false;
            }
        };

        const openFriendBuildingModal = () => {
            if (!selectedFriend.value) {
                showToast(t('tasks.toast.select_friend_first'), 'warning');
                return;
            }
            friendBuildingSearch.value = '';
            friendBuildingFilter.value = 'All';
            showFriendBuildingModal.value = true;
        };
        const closeFriendBuildingModal = () => { showFriendBuildingModal.value = false; };
        const selectFriendBuilding = (b) => {
            selectedFriendBuilding.value = b;
            payload.value.grid = b.buildingGrid;
            closeFriendBuildingModal();
        };

        const onTargetScopeChange = () => {
            selectedFriend.value = null;
            selectedFriendBuilding.value = null;
            selectedBuildings.value = [];
            payload.value.grid = '';
            friendBuildings.value = [];
            friendZoneError.value = false;
            // Buff-first flow: available buffs depend on zone scope (self/friend) - reset buff selection.
            if (stepActionType.value === 'apply_buff') {
                selectedBuff.value = null;
                delete payload.value.unique_id1;
                delete payload.value.unique_id2;
            }
        };

        const typeIcons = {
            stop_production: '🛑',
            start_production: '▶️',
            collect_building: '🎁',
            build_mine: '🏗️',
            upgrade_mine: '⬆️',
            produce_buff: '🧪',
            apply_buff: '⚡',
            send_geologist: '⛏️',
            send_explorer: '🧭',
            collect_pickups: '🧺',
            collect_daily_login_reward: '🎁'
        };

        const typeLabels = {
            stop_production: t('tasks.type_label.stop_production'),
            start_production: t('tasks.type_label.start_production'),
            collect_building: t('tasks.type_label.collect_building'),
            build_mine: t('tasks.type_label.build_mine'),
            upgrade_mine: t('tasks.type_label.upgrade_mine'),
            produce_buff: t('tasks.type_label.produce_buff'),
            apply_buff: t('tasks.type_label.apply_buff'),
            send_geologist: t('tasks.type_label.send_geologist'),
            send_explorer: t('tasks.type_label.send_explorer'),
            collect_pickups: t('tasks.type_label.collect_pickups'),
            collect_daily_login_reward: t('tasks.type_label.collect_daily_login_reward')
        };

        const SPECIALIST_TYPES = {
            0: 'General', 1: 'Explorer', 2: 'Geologist', 3: 'MasterGeneral',
            4: 'MasterExplorer', 5: 'MasterGeologist', 6: 'TmpArmyTransporter',
            7: 'HalloweenGeneral', 8: 'RetailBoxGeneral', 9: 'EasterGeneral',
            10: 'EasterExplorer', 11: 'RetailBox2General', 12: 'TransporterGeneral',
            13: 'MajorGeneral', 14: 'StarGeneral1', 15: 'StarGeneral2', 16: 'StarGeneral3',
            17: 'FastLuckyExplorer', 18: 'Admiral', 19: 'TransporterAdmiral', 20: 'ExpertAdmiral',
            21: 'ExpertTransporterAdmiral', 22: 'AdditionalAdmiralShop', 23: 'Easter2015TransporterAdmiral',
            24: 'BlackMarshal', 25: 'HalloweenGeneralDracul', 26: 'ConscientiousGeologist',
            27: 'SantaGeneral', 28: 'IntrepidExplorer', 29: 'GeneralVargus', 30: 'GeneralAnslem',
            31: 'GeneralNusala', 32: 'CorageousExplorer', 33: 'GeneralMary', 34: 'IronWilledGeologist',
            35: 'StoneColdGeologist', 36: 'MedicGeneral', 37: 'MadScientistGeneral', 38: 'VersedGeologist',
            39: 'CandidExplorer', 40: 'LovelyGeologist', 41: 'LovelyExplorer', 42: 'GoldheartedGeologist',
            43: 'BorisGeneral', 44: 'PrincessZoeExplorer', 45: 'ArcheologistGeologist', 46: 'Soccer2019Explorer',
            47: 'Anniversary2019General', 48: 'EmphaticExplorer', 49: 'ThoroughGeologist',
            50: 'Halloween2019General', 51: 'BewitchingExplorer', 52: 'Xmas2019General', 53: 'HumbleExplorer',
            54: 'ValentinesTransporterGeneral', 55: 'KeenerExplorer', 56: 'AssassinGeneral', 57: 'SylvanaGeneral',
            58: 'BoldExplorer', 59: 'DiligentGeologist', 60: 'GeneralTrembleBeard', 61: 'ScaredExplorer',
            62: 'ChummyGeologist', 63: 'GhostGeneral', 64: 'FrostyGeneral', 65: 'SnowyExplorer',
            66: 'RomanticExplorer', 67: 'LonerGeneral', 68: 'MotherlyExplorer', 69: 'BenevolentExplorer',
            70: 'RoyalExplorer', 71: 'SophisticatedGeologist', 72: 'GeneralLoudmouth', 73: 'MummifiedGeologist',
            74: 'PirateExplorer', 75: 'NutcrackerGeneral', 76: 'GingerbreadGeologist', 77: 'MiraculousGeneral',
            78: 'FluffyButteExplorer', 79: 'ResoluteGeneral', 80: 'GeologistOnVacation', 81: 'RinaTheExplorer',
            82: 'TransporterGeneralBjoern', 83: 'SootyGeologist', 84: 'LoveStruckExplorer', 85: 'GeneralJuan',
            86: 'BalancedGeologist', 87: 'BlacktreeExplorer', 88: 'Brohmann', 89: 'MarathonGeologist',
            90: 'ChummyExplorer', 91: 'VesyGeologist', 92: 'MercenaryExplorer', 93: 'TheSmuggler',
            94: 'GhostExplorer', 95: 'StargazingGeologist', 96: 'NarcissisticGeneral', 97: 'GloryExploriExplorer',
            98: 'TitanicGeologist'
        };

        const plannerSync = createPlannerSyncCoordinator({
            fetchPlanner: () => axios.get('/api/tasks'),
            onUpdated: ({ tasks: syncedTasks, accounts: syncedAccounts, groups: syncedGroups }) => {
                tasks.value = syncedTasks;
                accounts.value = syncedAccounts;
                taskGroups.value = syncedGroups;

                const distinctAccountIds = [...new Set(tasks.value.map(t => Number(t.account_id)).filter(Boolean))];
                distinctAccountIds.forEach(id => {
                    fetchAccountZone(id);
                });

                // Auto-resume live polling for running or queued tasks upon page load or refresh
                tasks.value.forEach(t => {
                    if ((t.status === 'running' || t.status === 'queued') && !activePollTimers[t.id]) {
                        pollTaskExecution(t.id);
                    }
                });
            },
            onError: () => {
                showToast(t('tasks.toast.load_failed'), 'error');
            },
        });

        const loadPlanner = async () => {
            if (tasks.value.length === 0 && accounts.value.length === 0) loadingPlanner.value = true;
            try {
                await plannerSync.reloadNow();
            } finally {
                loadingPlanner.value = false;
            }
        };

        const schedulePlannerReload = () => plannerSync.scheduleReload();

        const accountZonesCache = ref({});
        const inFlightZoneRequests = new Map();

        const fetchAccountZone = async (accountId) => {
            if (!accountId || plannerSync.isDisposed()) return { buildings: [], specialists: [], buffs: [] };
            const numId = Number(accountId);
            if (accountZonesCache.value[numId]) {
                return accountZonesCache.value[numId];
            }
            if (inFlightZoneRequests.has(numId)) {
                return inFlightZoneRequests.get(numId);
            }
            const request = (async () => {
                try {
                    const res = await axios.get(`/api/accounts/${numId}/zone`);
                    if (plannerSync.isDisposed()) return { buildings: [], specialists: [], buffs: [] };
                    const zd = res.data.zone_data;
                    const parsed = typeof zd === 'string' ? JSON.parse(zd) : (zd || { buildings: [], specialists: [], buffs: [] });
                    accountZonesCache.value[numId] = parsed;
                    return parsed;
                } catch (e) {
                    console.error('Failed to fetch account zone data:', e);
                    return { buildings: [], specialists: [], buffs: [] };
                } finally {
                    inFlightZoneRequests.delete(numId);
                }
            })();
            inFlightZoneRequests.set(numId, request);
            return request;
        };

        const onAccountChange = async () => {
            selectedBuildings.value = [];
            selectedSpecialists.value = [];
            selectedBuff.value = null;
            selectedDeposits.value = [];
            selectedMines.value = [];
            buildableDeposits.value = [];
            upgradableMines.value = [];
            selectedFriend.value = null;
            selectedFriendBuilding.value = null;
            stepTargetScope.value = 'self';
            stepAmount.value = 1;
            friendBuildings.value = [];
            friendZoneError.value = false;

            if (selectedAccountId.value) {
                zone.value = await fetchAccountZone(selectedAccountId.value);
            } else {
                zone.value = { buildings: [], specialists: [], buffs: [] };
            }
            resetPayload(stepActionType.value);
        };

        const resetPayload = (type) => {
            payload.value = {};
            selectedBuildings.value = [];
            selectedSpecialists.value = [];
            selectedBuff.value = null;
            selectedDeposits.value = [];
            selectedMines.value = [];
            selectedProducer.value = null;
            selectedRecipe.value = null;
            produceAmount.value = 25;
            produceStacks.value = 1;

            if (['stop_production', 'start_production', 'collect_building'].includes(type)) {
                payload.value = { grid: '' };
            } else if (type === 'build_mine') {
                payload.value = { grid: '' };
            } else if (type === 'upgrade_mine') {
                payload.value = { grid: '', max_level: 7 };
            } else if (type === 'produce_buff') {
                payload.value = { grid: '', production_type: 1, recipe_name: '', amount: 25, stacks: 1 };
            } else if (type === 'apply_buff') {
                payload.value = { grid: '', unique_id1: '', unique_id2: '' };
            } else if (['send_geologist', 'send_explorer'].includes(type)) {
                payload.value = {
                    unique_id1: '',
                    unique_id2: '',
                    task_type: type === 'send_geologist' ? 0 : 1,
                    sub_task_id: 0
                };
            } else if (type === 'collect_daily_login_reward') {
                payload.value = { scope: 'self' };
            } else if (type === 'collect_pickups') {
                // Не привязано к зданию: только фильтр и пауза между кликами
                payload.value = { pickup_type: 'all', delay_ms: 250 };
            }
        };

        const onStepActionTypeChange = () => {
            resetPayload(stepActionType.value);
            stepTargetScope.value = 'self';
            selectedFriend.value = null;
            selectedFriendBuilding.value = null;
            friendBuildings.value = [];
            stepAmount.value = 1;
            friendZoneError.value = false;
        };

        const onSearchTypeChange = () => {
            payload.value.sub_task_id = 0;
        };

        const toggleStepActionDropdown = () => {
            if (selectedAccountId.value) {
                activeDropdown.value = activeDropdown.value === 'stepActionType' ? null : 'stepActionType';
            }
        };

        const addStepToSequence = () => {
            if (['stop_production', 'start_production', 'collect_building', 'apply_buff'].includes(stepActionType.value)) {
                if (selectedBuildings.value.length === 0) {
                    showToast(t('tasks.toast.select_building_first'), 'warning');
                    return;
                }
                if (stepActionType.value === 'apply_buff' && !selectedBuff.value) {
                    showToast(t('tasks.toast.select_buff_first'), 'warning');
                    return;
                }

                let addedCount = 0;
                for (const bTarget of selectedBuildings.value) {
                    const bName = bTarget.buildingName || bTarget.name || (bTarget.building ? getBuildingName(bTarget.building) : null);
                    const bRaw = bTarget.building?.buildingName_string || bTarget.building?.buildingName || '';
                    const actionPayload = {
                        grid: bTarget.buildingGrid,
                        building_name: bName,
                        building_raw_name: bRaw,
                        name: bName,
                        target_scope: bTarget.scope,
                        target_player_id: bTarget.scope === 'friend' ? bTarget.friend?.id : null,
                        target_player_name: bTarget.scope === 'friend' ? (bTarget.friend?.nickname || bTarget.friend?.username) : null,
                        amount: stepActionType.value === 'apply_buff' ? stepAmount.value : 1
                    };

                    if (stepActionType.value === 'collect_building') {
                        actionPayload.mode = 'auto';
                    }

                    if (stepActionType.value === 'apply_buff') {
                        const sb = selectedBuff.value || {};
                        const u1 = sb.uniqueId1 ?? sb.uniqueID1 ?? sb.uniqueID?.uniqueID1 ?? sb.uniqueID?.uniqueId1 ?? sb.uniqueId?.uniqueId1 ?? 0;
                        const u2 = sb.uniqueId2 ?? sb.uniqueID2 ?? sb.uniqueID?.uniqueID2 ?? sb.uniqueID?.uniqueId2 ?? sb.uniqueId?.uniqueId2 ?? 0;
                        actionPayload.unique_id1 = u1;
                        actionPayload.unique_id2 = u2;
                        actionPayload.buff_name = getStarBuffName(sb);
                        actionPayload.buff_raw_name = sb.buffName_string || '';
                        actionPayload.buff_resource_name = sb.resourceName_string || '';
                    }

                    const meta = {
                        building: { ...bTarget.building },
                        buff: selectedBuff.value ? { ...selectedBuff.value } : null,
                        friend: bTarget.friend ? { ...bTarget.friend } : null,
                    };

                    sequenceActions.value.push({
                        task_type: stepActionType.value,
                        payload: actionPayload,
                        delay_seconds: Number(stepDelay.value || 0),
                        meta: meta
                    });
                    addedCount++;
                }

                selectedBuildings.value = [];
                showToast(`${t('tasks.toast.action_added')} (${addedCount})`);
                return;
            }

            if (['send_geologist', 'send_explorer'].includes(stepActionType.value)) {
                if (selectedSpecialists.value.length === 0) {
                    showToast(t('tasks.toast.select_specialist_first'), 'warning');
                    return;
                }

                let addedCount = 0;
                for (const spec of selectedSpecialists.value) {
                    const specTypeName = getSpecialistTypeName(spec.type);
                    const specName = spec.name || specTypeName;
                    const subTaskLabel = getSubTaskLabel(stepActionType.value, payload.value.task_type, payload.value.sub_task_id);
                    const actionPayload = {
                        unique_id1: spec.uniqueId1,
                        unique_id2: spec.uniqueID2 || spec.uniqueId2 || 0,
                        type: spec.type,
                        specialist_name: specName,
                        specialist_type_name: specTypeName,
                        sub_task_label: subTaskLabel,
                        task_type: stepActionType.value === 'send_geologist' ? 0 : payload.value.task_type,
                        sub_task_id: payload.value.sub_task_id || 0
                    };

                    const meta = {
                        specialist: { ...spec },
                        subTaskLabel: subTaskLabel
                    };

                    sequenceActions.value.push({
                        task_type: stepActionType.value,
                        payload: actionPayload,
                        delay_seconds: Number(stepDelay.value || 0),
                        meta: meta
                    });
                    addedCount++;
                }

                selectedSpecialists.value = [];
                showToast(`${t('tasks.toast.action_added')} (${addedCount})`);
                return;
            }

            if (stepActionType.value === 'build_mine') {
                if (selectedDeposits.value.length === 0) {
                    showToast(t('tasks.toast.select_deposit_first'), 'warning');
                    return;
                }
                let addedCount = 0;
                for (const dep of selectedDeposits.value) {
                    const actionPayload = {
                        grid: Number(dep.grid),
                        deposit_name: dep.deposit_name,
                        mine_name: dep.mine_name
                    };
                    sequenceActions.value.push({
                        task_type: 'build_mine',
                        payload: actionPayload,
                        delay_seconds: Number(stepDelay.value || 0),
                        meta: {
                            deposit: { ...dep }
                        }
                    });
                    addedCount++;
                }
                selectedDeposits.value = [];
                showToast(`${t('tasks.toast.action_added')} (${addedCount})`);
                return;
            }

            if (stepActionType.value === 'upgrade_mine') {
                if (selectedMines.value.length === 0) {
                    showToast(t('tasks.toast.select_mine_first'), 'warning');
                    return;
                }
                let addedCount = 0;
                for (const m of selectedMines.value) {
                    const actionPayload = {
                        grid: Number(m.grid),
                        building_name: m.building_name,
                        max_level: Number(upgradeMaxLevel.value || 7)
                    };
                    sequenceActions.value.push({
                        task_type: 'upgrade_mine',
                        payload: actionPayload,
                        delay_seconds: Number(stepDelay.value || 0),
                        meta: {
                            mine: { ...m },
                            max_level: Number(upgradeMaxLevel.value || 7)
                        }
                    });
                    addedCount++;
                }
                selectedMines.value = [];
                showToast(`${t('tasks.toast.action_added')} (${addedCount})`);
                return;
            }

            if (stepActionType.value === 'produce_buff') {
                if (!selectedProducer.value) {
                    showToast(t('tasks.toast.select_producer_first'), 'warning');
                    return;
                }
                if (!selectedRecipe.value) {
                    showToast(t('tasks.toast.select_recipe_first'), 'warning');
                    return;
                }
                const amt = Math.max(1, Math.min(25, Number(produceAmount.value || 1)));
                const stk = Math.max(1, Math.min(200, Number(produceStacks.value || 1)));
                sequenceActions.value.push({
                    task_type: 'produce_buff',
                    payload: {
                        grid: Number(selectedProducer.value.grid),
                        production_type: Number(selectedProducer.value.production_type),
                        recipe_name: selectedRecipe.value.name,
                        amount: amt,
                        stacks: stk,
                        building_name: selectedProducer.value.building_name,
                    },
                    delay_seconds: Number(stepDelay.value || 0),
                    meta: {
                        building: { ...selectedProducer.value },
                        recipe: { ...selectedRecipe.value },
                    }
                });
                showToast(t('tasks.toast.action_added'));
                return;
            }

            if (stepActionType.value === 'collect_daily_login_reward') {
                sequenceActions.value.push({
                    task_type: 'collect_daily_login_reward',
                    payload: { scope: 'self' },
                    delay_seconds: Number(stepDelay.value || 0),
                    meta: {}
                });
                showToast(t('tasks.toast.action_added'));
                return;
            }

            if (stepActionType.value === 'collect_pickups') {
                sequenceActions.value.push({
                    task_type: 'collect_pickups',
                    payload: {
                        pickup_type: payload.value.pickup_type || 'all',
                        delay_ms: Number(payload.value.delay_ms ?? 250)
                    },
                    delay_seconds: Number(stepDelay.value || 0),
                    meta: {}
                });
                showToast(t('tasks.toast.action_added'));
            }
        };

        const moveActionUp = (idx) => {
            if (idx <= 0) return;
            const temp = sequenceActions.value[idx];
            sequenceActions.value[idx] = sequenceActions.value[idx - 1];
            sequenceActions.value[idx - 1] = temp;
        };

        const moveActionDown = (idx) => {
            if (idx >= sequenceActions.value.length - 1) return;
            const temp = sequenceActions.value[idx];
            sequenceActions.value[idx] = sequenceActions.value[idx + 1];
            sequenceActions.value[idx + 1] = temp;
        };

        const clearSequence = () => {
            if (sequenceActions.value.length === 0) return;
            if (confirm(t('tasks.confirm.clear_series'))) {
                sequenceActions.value = [];
                showToast(t('tasks.toast.series_cleared'));
            }
        };

        const removeDuplicateActions = () => {
            if (sequenceActions.value.length <= 1) return;
            const { uniqueActions, removedCount } = deduplicateSequenceActions(sequenceActions.value);
            if (removedCount === 0) {
                showToast(t('tasks.toast.no_duplicates_found'), 'info');
                return;
            }
            sequenceActions.value = uniqueActions;
            showToast(t('tasks.toast.duplicates_removed', { count: removedCount }), 'success');
        };

        const removeAction = (idx) => {
            sequenceActions.value.splice(idx, 1);
            showToast(t('tasks.toast.action_removed'));
        };

        resetPayload('stop_production');

        const isStoppable = (b) => isBuffableBuilding(b);

        const getBuildingName = (b) => {
            if (!b) return '';
            if (typeof b === 'string') return buildingName(b);
            return buildingName(b.buildingName_string || b.buildingName || b.name || b.building_raw_name || b.building_name || 'Building');
        };

        const getBuildingImageName = (building) => {
            const name = typeof building === 'string'
                ? building
                : (building?.buildingName_string || building?.buildingName || building?.name || building?.building_raw_name || building?.building_name || '');
            let imageName = name.replace(/_lvl_\d+/i, '').replace(/decoration_/g, '').trim().toLowerCase();
            const aliases = {
                realwoodsawmill: 'sawmill_real_planks', exoticwoodsawmill: 'sawmill_exotic_planks',
                mahoganysawmill: 'mahogany_sawmill', exoticwoodtreeschool: 'exoticwood_treeschool',
                stonecutter: 'stonemason', marblecutter: 'marblemason', granitecutter: 'granitemason',
                efficientcrossbowsmith: 'crossbowsmith',
            };
            return aliases[imageName] || imageName;
        };

        const getBuildingIcon = (building) => getGameImageUrl('building', getBuildingImageName(building));
        const handleBuildingIconError = (event, building) =>
            handleGameImageError(event, 'building', getBuildingImageName(building));

        const totalBuildingsCount = computed(() => {
            if (!zone.value || !zone.value.buildings) return 0;
            if (['stop_production', 'start_production'].includes(stepActionType.value)) {
                return zone.value.buildings.filter(b => isBuffableBuilding(b)).length;
            }
            if (stepActionType.value === 'apply_buff' && selectedBuff.value?.buffName_string) {
                const buffKey = selectedBuff.value.buffName_string;
                return zone.value.buildings.filter(b => canBuffTarget(buffKey, b.buildingName_string || b.buildingName || '')).length;
            }
            return zone.value.buildings.length;
        });
        const totalSpecialistsCount = computed(() => zone.value?.specialists?.length || 0);
        const totalBuffsCount = computed(() => zone.value?.availableBuffs?.length || 0);

        const filteredBuildings = computed(() => {
            if (!zone.value || !zone.value.buildings) return [];
            let list = zone.value.buildings;

            if (['stop_production', 'start_production'].includes(stepActionType.value)) {
                list = list.filter(b => isBuffableBuilding(b));
            } else if (stepActionType.value === 'apply_buff') {
                if (selectedBuff.value?.buffName_string) {
                    const buffKey = selectedBuff.value.buffName_string;
                    list = list.filter(b => canBuffTarget(buffKey, b.buildingName_string || b.buildingName || ''));
                } else {
                    list = list.filter(b => isBuffableBuilding(b) || ['Mayorhouse', 'Barracks', 'EliteBarracks', 'Bookbinder', 'Tavern'].includes(b.buildingName_string || b.buildingName || ''));
                }
            }

            // Optional "only available" filter for collect_building
            if (onlyAvailableBuildingFilter.value && stepActionType.value === 'collect_building') {
                list = list.filter(b => {
                    const info = getClickableInfo(b);
                    return info && (info.available === true || info.kind === 'collectible');
                });
            }

            if (buildingFilter.value && buildingFilter.value !== 'All') {
                list = list.filter(b => getBuildingCategory(b) === buildingFilter.value);
            }

            if (buildingSearch.value) {
                const query = buildingSearch.value.toLowerCase().trim();
                list = list.filter(b => {
                    const rawName = String(b.buildingName_string || b.buildingName || b.name || '').toLowerCase();
                    const locName = getBuildingName(b).toLowerCase();
                    const gridStr = String(b.buildingGrid || b.grid || '');
                    return locName.includes(query) || rawName.includes(query) || gridStr.includes(query);
                });
            }

            return list;
        });

        // Specialist logic
        const getSpecialistCategory = (type) => {
            const rawName = SPECIALIST_TYPES[type];
            if (!rawName) return 'Other';
            const lower = rawName.toLowerCase();
            if (lower.includes('explorer') || lower.includes('scout')) return 'Explorer';
            if (lower.includes('geologist')) return 'Geologist';
            return 'General';
        };

        const getSpecialistTypeName = (type) => {
            const raw = SPECIALIST_TYPES[type];
            if (!raw) return `Specialist #${type}`;
            return gameAnyLookup(raw) || humanizeGameId(raw);
        };

        const getSpecialistIcon = (type) => {
            return `/images/specialists/${type}.webp`;
        };

        const handleSpecialistIconError = (event) => {
            const img = event.target;
            if (img) {
                img.dataset.failed = 'true';
                img.style.display = 'none';
            }
        };

        const filteredSpecialistsModal = computed(() => {
            const specialists = zone.value?.specialists;

            if (!Array.isArray(specialists)) {
                return [];
            }

            let list = specialists.filter(sp => {
                const category = getSpecialistCategory(
                    Number(sp.type)
                );

                if (stepActionType.value === 'send_geologist') {
                    return category === 'Geologist';
                }

                if (stepActionType.value === 'send_explorer') {
                    return category === 'Explorer';
                }

                return false;
            });

            const query = specialistSearch.value
                .trim()
                .toLowerCase();

            if (query) {
                list = list.filter(sp => {
                    const name = String(sp.name || '')
                        .toLowerCase();

                    const typeName = getSpecialistTypeName(
                        Number(sp.type)
                    ).toLowerCase();

                    return name.includes(query)
                        || typeName.includes(query);
                });
            }

            return list;
        });

        const formatResourceName = (res) => {
            if (res === 'Population') {
                return t('tasks.production.population') || 'Population';
            }
            return resourceName(res) || humanizeGameId(res);
        };

        // Central game-catalog lookup with legacy prettifier fallback.
        const resourceDisplayName = resourceName;

        const starBuffNameCache = new Map();

        const getStarBuffName = (b) => {
            if (!b) return t('tasks.unknown_buff');
            const name = typeof b === 'string'
                ? b
                : (b.buffName_string || b.buff_raw_name || b.name || b.buff_name);
            if (!name) return t('tasks.unknown_buff');

            const resName = typeof b === 'object' ? (b.resourceName_string || b.buff_resource_name || '') : '';
            const cacheKey = `${name}:${resName}`;
            if (starBuffNameCache.has(cacheKey)) {
                return starBuffNameCache.get(cacheKey);
            }

            let result;
            const template = gameAnyLookup(name);
            if (template) {
                let tpl = template;
                if (tpl.includes('{0}')) {
                    tpl = tpl.replace('{0}', resourceDisplayName(resName));
                }
                tpl = tpl.replace(/\{1,\w+\}/g, '').replace(/[:\s]+$/, '').replace(/\s+/g, ' ').trim();
                result = tpl;
            } else if (name === 'AddResource') {
                result = `${t('tasks.buff_add_resource')}: ${resourceDisplayName(resName)}`;
            } else if (name === 'BuildBuilding') {
                result = `${t('tasks.buff_build_license')}: ${resourceDisplayName(resName)}`;
            } else if (name === 'Adventure') {
                result = `${t('tasks.buff_adventure')}: ${resourceDisplayName(resName)}`;
            } else {
                result = humanizeGameId(name);
            }

            starBuffNameCache.set(cacheKey, result);
            return result;
        };

        const getBuffImageName = (buff) => {
            const name = typeof buff === 'string'
                ? buff
                : (buff?.buffName_string || buff?.buff_raw_name || buff?.name || buff?.buff_name || '');
            let imageName = name.trim().toLowerCase().replace(/\s+/g, '_').replace(/[\'"]/g, '');
            const aliases = {
                aunt_irmas_basket: 'aunt_irma_basket', aunt_irmas_feast_basket: 'aunt_irma_feast_basket',
                secretsanta: 'buff_secretsanta', buff_secretsanta: 'buff_secretsanta',
            };
            return aliases[imageName] || imageName;
        };

        const getBuffIcon = (buff) => getGameImageUrl('buff', getBuffImageName(buff));
        const handleBuffIconError = (event, buff) =>
            handleGameImageError(event, 'buff', getBuffImageName(buff));

        const filteredBuffsModal = computed(() => {
            if (!zone.value || !zone.value.availableBuffs) return [];
            let list = zone.value.availableBuffs;

            // Only genuine building buffs (exclude AddResource, FillDeposit, Adventure, etc.).
            list = list.filter(bf => isBuildingBuff(bf.buffName_string));

            // On friend zone, only friend-compatible buffs are available.
            if (stepTargetScope.value === 'friend') {
                list = list.filter(bf => isFriendZoneBuff(bf.buffName_string));
            }

            if (buffSearch.value) {
                const query = buffSearch.value.toLowerCase();
                list = list.filter(bf => getStarBuffName(bf).toLowerCase().includes(query));
            }
            return list;
        });

        // Modal window management
        const openBuildingModal = (tab = 'self') => {
            if (!selectedAccountId.value) {
                showToast(t('tasks.toast.select_account_first'), 'warning');
                return;
            }
            buildingSearch.value = '';
            buildingFilter.value = 'All';
            friendBuildingFilter.value = 'All';
            friendBuildingSearch.value = '';
            onlyAvailableBuildingFilter.value = false;
            buildingModalTab.value = tab;
            showBuildingModal.value = true;

            if (tab === 'friend' && selectedFriend.value && friendBuildings.value.length === 0 && !loadingFriendZone.value) {
                fetchFriendZoneBuildings();
            }

            if (stepActionType.value === 'collect_building' && selectedAccountId.value) {
                fetchClickableBuildings(selectedAccountId.value);
            }
        };
        const closeBuildingModal = () => { showBuildingModal.value = false; };

        const openSpecialistModal = () => {
            if (!selectedAccountId.value) {
                showToast(t('tasks.toast.select_account_first'), 'warning');
                return;
            }
            specialistSearch.value = '';
            showSpecialistModal.value = true;
        };
        const closeSpecialistModal = () => { showSpecialistModal.value = false; };

        const openBuffModal = () => {
            if (!selectedAccountId.value) {
                showToast(t('tasks.toast.select_account_first'), 'warning');
                return;
            }
            if (stepTargetScope.value === 'friend' && !selectedFriend.value) {
                showToast(t('tasks.toast.select_friend_first'), 'warning');
                return;
            }
            buffSearch.value = '';
            showBuffModal.value = true;
        };
        const closeBuffModal = () => { showBuffModal.value = false; };
        const selectBuff = (bf) => {
            selectedBuff.value = bf;
            const u1 = bf.uniqueId1 ?? bf.uniqueID1 ?? bf.uniqueID?.uniqueID1 ?? bf.uniqueID?.uniqueId1 ?? bf.uniqueId?.uniqueId1 ?? 0;
            const u2 = bf.uniqueId2 ?? bf.uniqueID2 ?? bf.uniqueID?.uniqueID2 ?? bf.uniqueID?.uniqueId2 ?? bf.uniqueId?.uniqueId2 ?? 0;
            payload.value.unique_id1 = u1;
            payload.value.unique_id2 = u2;
            // Buff-first flow: remove selected buildings that cannot accept this buff.
            const buffKey = bf.buffName_string;
            if (buffKey) {
                selectedBuildings.value = selectedBuildings.value.filter(bt =>
                    canBuffTarget(buffKey, bt.building?.buildingName_string || bt.building?.buildingName || ''));
            }
            closeBuffModal();
        };

        // Buff duration label e.g. "2h 30m" (friend duration for friend zone).
        const buffDurationLabel = (bf) => {
            const d = getBuffDurations(bf?.buffName_string);
            if (!d) return '';
            const seconds = stepTargetScope.value === 'friend' ? (d.Friend ?? d.Player) : (d.Player ?? d.Friend);
            return formatBuffDuration(seconds);
        };

        const availableSubTasks = computed(() => {
            if (stepActionType.value === 'send_geologist') {
                return [
                    { id: 0, name: t('tasks.deposit.stone') },
                    { id: 1, name: t('tasks.deposit.copper_ore') },
                    { id: 2, name: t('tasks.deposit.marble') },
                    { id: 3, name: t('tasks.deposit.iron_ore') },
                    { id: 4, name: t('tasks.deposit.gold_ore') },
                    { id: 5, name: t('tasks.deposit.coal') },
                    { id: 6, name: t('tasks.deposit.granite') },
                    { id: 7, name: t('tasks.deposit.titanium_ore') },
                    { id: 8, name: t('tasks.deposit.saltpeter') }
                ];
            }

            if (stepActionType.value === 'send_explorer') {
                if (payload.value.task_type === 1) {
                    // Treasure search
                    return [
                        {
                            id: 0,
                            name: t('tasks.treasure.short')
                        },
                        {
                            id: 1,
                            name: t('tasks.treasure.medium')
                        },
                        {
                            id: 2,
                            name: t('tasks.treasure.long')
                        },
                        {
                            id: 3,
                            name: t('tasks.treasure.very_long')
                        },
                        {
                            id: 6,
                            name: t('tasks.treasure.extra_long')
                        }
                    ];
                }

                if (payload.value.task_type === 2) {
                    // Adventure search
                    return [
                        {
                            id: 0,
                            name: t('tasks.adventure.short')
                        },
                        {
                            id: 1,
                            name: t('tasks.adventure.medium')
                        },
                        {
                            id: 2,
                            name: t('tasks.adventure.long')
                        },
                        {
                            id: 3,
                            name: t('tasks.adventure.very_long')
                        }
                    ];
                }
            }

            return [];
        });

        const filteredTasks = computed(() => {
            return tasks.value.filter(task => {
                // Account filter
                if (taskAccountFilter.value !== '' && taskAccountFilter.value !== null && taskAccountFilter.value !== undefined) {
                    const accId = Number(taskAccountFilter.value);
                    const taskAccId = task.account_id ? Number(task.account_id) : (task.account?.id ? Number(task.account.id) : null);
                    if (taskAccId !== accId) {
                        return false;
                    }
                }

                // Status filter ('active' or 'paused')
                if (taskStatusFilter.value === 'active' && !task.is_active) {
                    return false;
                }
                if (taskStatusFilter.value === 'paused' && task.is_active) {
                    return false;
                }

                // Search query filter
                if (taskSearchQuery.value && taskSearchQuery.value.trim() !== '') {
                    const q = taskSearchQuery.value.toLowerCase().trim();

                    // Match task name
                    if (task.name && task.name.toLowerCase().includes(q)) return true;

                    // Match task group
                    if (task.group_name && task.group_name.toLowerCase().includes(q)) return true;

                    // Match account nickname / username
                    const nickname = task.account?.nickname || '';
                    const username = task.account?.username || '';
                    if (nickname.toLowerCase().includes(q) || username.toLowerCase().includes(q)) return true;

                    // Match task type label
                    const typeLabel = typeLabels.value ? typeLabels.value[task.task_type] : (task.task_type || '');
                    if (typeLabel && String(typeLabel).toLowerCase().includes(q)) return true;

                    // Match grid number
                    if (task.payload?.grid && String(task.payload.grid).includes(q)) return true;

                    // Match actions inside sequence or single payload
                    const actionsList = getTaskActionsList(task);
                    const stepMatch = actionsList.some(act => {
                        const actTypeLabel = typeLabels.value ? typeLabels.value[act.task_type] : (act.task_type || '');
                        if (actTypeLabel && String(actTypeLabel).toLowerCase().includes(q)) return true;

                        if (act.meta?.building) {
                            const bName = act.meta.building.buildingName_string || act.meta.building.buildingName || '';
                            if (bName.toLowerCase().includes(q)) return true;
                        }

                        if (act.meta?.buff) {
                            const buffName = getStarBuffName(act.meta.buff);
                            if (buffName && buffName.toLowerCase().includes(q)) return true;
                        }

                        if (act.payload?.grid && String(act.payload.grid).includes(q)) return true;

                        return false;
                    });

                    if (stepMatch) return true;

                    return false;
                }

                return true;
            });
        });

        const collapsedTaskGroups = ref({});

        const getTaskGroupKey = (accountName, groupKey) => `${accountName}::${groupKey}`;

        const toggleTaskGroup = (accountName, groupKey) => {
            const key = getTaskGroupKey(accountName, groupKey);
            collapsedTaskGroups.value[key] = !collapsedTaskGroups.value[key];
        };

        const isTaskGroupCollapsed = (accountName, groupKey) => {
            return Boolean(collapsedTaskGroups.value[getTaskGroupKey(accountName, groupKey)]);
        };

        const groupedTasks = computed(() => {
            const groups = {};
            const sortedTasks = [...filteredTasks.value].sort((a, b) => {
                const orderA = a.sort_order ?? 0;
                const orderB = b.sort_order ?? 0;
                if (orderA !== orderB) return orderA - orderB;
                return (Number(a.id) || 0) - (Number(b.id) || 0);
            });

            // 1. Initialize for all known accounts
            accounts.value.forEach(acc => {
                const accountName = acc.nickname || acc.username;
                if (!groups[accountName]) {
                    groups[accountName] = { accountId: acc.id, groups: [], taskCount: 0 };
                }

                // Pre-populate defined groups for this account, sorted by sort_order
                const accTaskGroups = taskGroups.value
                    .filter(g => Number(g.account_id) === Number(acc.id))
                    .sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0));

                accTaskGroups.forEach(g => {
                    groups[accountName].groups.push({
                        key: g.name,
                        id: g.id,
                        name: g.name,
                        sort_order: g.sort_order ?? 0,
                        accountId: acc.id,
                        tasks: []
                    });
                });
            });

            // 2. Distribute sorted tasks
            sortedTasks.forEach(taskItem => {
                const accountName = taskItem.account ? (taskItem.account.nickname || taskItem.account.username) : t('tasks.unknown_account');
                const groupName = taskItem.group_name ? String(taskItem.group_name).trim() : '';
                const groupKey = groupName || '__ungrouped__';

                if (!groups[accountName]) {
                    groups[accountName] = { accountId: taskItem.account_id, groups: [], taskCount: 0 };
                }

                let taskGroup = groups[accountName].groups.find(group => group.key === groupKey);
                if (!taskGroup) {
                    taskGroup = {
                        key: groupKey,
                        id: null,
                        name: groupName,
                        sort_order: groupKey === '__ungrouped__' ? 999999 : 0,
                        accountId: taskItem.account_id,
                        tasks: []
                    };
                    groups[accountName].groups.push(taskGroup);
                }

                taskGroup.tasks.push(taskItem);
                groups[accountName].taskCount += 1;
            });

            // 3. Sort groups within each account by sort_order
            Object.values(groups).forEach(accGroup => {
                accGroup.groups.sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0));
            });

            // 4. If account filter is active, only show selected account
            if (taskAccountFilter.value) {
                const targetAcc = accounts.value.find(a => String(a.id) === String(taskAccountFilter.value));
                const targetName = targetAcc ? (targetAcc.nickname || targetAcc.username) : '';
                const filteredGroups = {};
                if (groups[targetName] && groups[targetName].taskCount > 0) {
                    if (taskSearchQuery.value || taskStatusFilter.value) {
                        const activeGroups = groups[targetName].groups.filter(g => g.tasks.length > 0);
                        filteredGroups[targetName] = { ...groups[targetName], groups: activeGroups };
                    } else {
                        filteredGroups[targetName] = groups[targetName];
                    }
                }
                return filteredGroups;
            }

            // 5. Hide accounts that have no tasks at all (and hide empty groups when search/status filters are active)
            const filteredGroups = {};
            Object.entries(groups).forEach(([name, accGroup]) => {
                if (accGroup.taskCount > 0) {
                    if (taskSearchQuery.value || taskStatusFilter.value) {
                        const activeGroups = accGroup.groups.filter(g => g.tasks.length > 0);
                        filteredGroups[name] = { ...accGroup, groups: activeGroups };
                    } else {
                        filteredGroups[name] = accGroup;
                    }
                }
            });

            return filteredGroups;
        });

        const getSubTaskLabel = (
            coreTaskType,
            category,
            subId
        ) => {
            const stNames = {
                // Geologist
                0: {
                    0: t('tasks.deposit_short.stone'),
                    1: t('tasks.deposit_short.copper'),
                    2: t('tasks.deposit_short.marble'),
                    3: t('tasks.deposit_short.iron'),
                    4: t('tasks.deposit_short.gold'),
                    5: t('tasks.deposit_short.coal'),
                    6: t('tasks.deposit_short.granite'),
                    7: t('tasks.deposit_short.titanium_ore'),
                    8: t('tasks.deposit_short.saltpeter')
                },

                // Explorer: treasure
                1: {
                    0: t('tasks.treasure_short.short'),
                    1: t('tasks.treasure_short.medium'),
                    2: t('tasks.treasure_short.long'),
                    3: t('tasks.treasure_short.very_long'),
                    4: t('tasks.treasure_short.erudite'),
                    5: t('tasks.treasure_short.bean_collada'),
                    6: t('tasks.treasure_short.extra_long')
                },

                // Explorer: adventure
                2: {
                    0: t('tasks.adventure_short.short'),
                    1: t('tasks.adventure_short.medium'),
                    2: t('tasks.adventure_short.long'),
                    3: t('tasks.adventure_short.very_long')
                }
            };

            const cat = category !== undefined
                ? Number(category)
                : coreTaskType === 'send_geologist'
                    ? 0
                    : 1;

            return stNames[cat]?.[Number(subId)]
                || t('tasks.task_number', { id: subId });
        };

        // ===== Timezone Handling =====
        // Server stores and returns timestamps in UTC.
        // Browser converts UTC -> local timezone when displaying
        // and local timezone -> UTC when sending to server.

        const pad2 = (n) => String(n).padStart(2, '0');

        // Parse server date string. Timestamps without explicit timezone are treated as UTC.
        const parseServerDate = (dtStr) => {
            if (!dtStr) return null;
            let s = String(dtStr).trim();
            if (!s.includes('T')) s = s.replace(' ', 'T');
            if (!/(Z|[+-]\d{2}:?\d{2})$/.test(s)) s += 'Z';
            const d = new Date(s);
            return isNaN(d.getTime()) ? null : d;
        };

        // 'HH:mm' (UTC, from server) -> 'HH:mm' in user local timezone
        const utcTimeToLocal = (hhmm) => {
            if (!hhmm) return hhmm;
            const [h, m] = hhmm.split(':').map(Number);
            const d = new Date();
            d.setUTCHours(h, m, 0, 0);
            return `${pad2(d.getHours())}:${pad2(d.getMinutes())}`;
        };

        // 'HH:mm' (local, from input[type=time]) -> 'HH:mm' in UTC for server
        const localTimeToUtc = (hhmm) => {
            if (!hhmm) return hhmm;
            const [h, m] = hhmm.split(':').map(Number);
            const d = new Date();
            d.setHours(h, m, 0, 0);
            return `${pad2(d.getUTCHours())}:${pad2(d.getUTCMinutes())}`;
        };

        // Value of input[type=datetime-local] (local) -> ISO string in UTC for server
        const localDatetimeToUtcIso = (val) => {
            if (!val) return val;
            const d = new Date(val); // datetime-local parsed by browser as local time
            return isNaN(d.getTime()) ? val : d.toISOString();
        };

        // UTC date from server -> value for input[type=datetime-local] (local)
        const utcToDatetimeLocalInput = (dtStr) => {
            const d = parseServerDate(dtStr);
            if (!d) return '';
            return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}T${pad2(d.getHours())}:${pad2(d.getMinutes())}`;
        };

        const formatDateTime = (dtStr) => {
            if (!dtStr) return '—';
            const d = parseServerDate(dtStr);
            if (!d) return dtStr;
            return d.toLocaleString(intlLocale, {
                day: '2-digit',
                month: '2-digit',
                year: 'numeric',
                hour: '2-digit',
                minute: '2-digit',
            });
        };

        const formatInterval = (hours, minutes) => {
            const parts = [];
            if (hours) parts.push(`${hours} ${t('tasks.hours_short')}`);
            if (minutes) parts.push(`${minutes} ${t('tasks.minutes_short')}`);
            return parts.join(' ') || `0 ${t('tasks.minutes_short')}`;
        };

        const editingTaskId = ref(null);

        const cancelEdit = async () => {
            editingTaskId.value = null;
            taskName.value = '';
            taskGroupName.value = '';
            sequenceActions.value = [];
            selectedBuildings.value = [];
            selectedSpecialists.value = [];
            selectedBuff.value = null;
            selectedDeposits.value = [];
            selectedMines.value = [];
            buildableDeposits.value = [];
            upgradableMines.value = [];
            selectedFriend.value = null;
            selectedFriendBuilding.value = null;
            stepTargetScope.value = 'self';
            stepAmount.value = 1;
            friendBuildings.value = [];
            friendZoneError.value = false;
            resetPayload(stepActionType.value);

            runAtTime.value = '';
            runAtDatetime.value = '';
            intervalHours.value = 0;
            intervalMinutes.value = 0;
            scheduleType.value = 'daily';

            if (selectedAccountId.value) {
                zone.value = await fetchAccountZone(selectedAccountId.value);
            } else {
                zone.value = { buildings: [], specialists: [], buffs: [] };
            }
        };

        const editTask = async (task) => {
            if (task?.task_type === 'sequence' && isInvalidTaskSequence(task)) {
                showToast(t('tasks.invalid_sequence'), 'warning');
                return;
            }
            editingTaskId.value = task.id;
            taskName.value = task.name || '';
            taskGroupName.value = task.group_name || '';
            selectedAccountId.value = task.account_id;
            await onAccountChange();

            scheduleType.value = task.schedule_type || 'daily';
            runAtTime.value = task.run_at_time ? utcTimeToLocal(task.run_at_time.substring(0, 5)) : '';
            runAtDatetime.value = utcToDatetimeLocalInput(task.run_at_datetime);
            intervalHours.value = task.interval_hours || 0;
            intervalMinutes.value = task.interval_minutes || 0;

            if (task.task_type === 'sequence' && task.payload && task.payload.actions) {
                const zoneData = await fetchAccountZone(task.account_id);

                const buildingsByGrid = new Map();
                if (zoneData && Array.isArray(zoneData.buildings)) {
                    for (const b of zoneData.buildings) {
                        if (b.buildingGrid !== undefined && b.buildingGrid !== null) {
                            buildingsByGrid.set(Number(b.buildingGrid), b);
                        }
                    }
                }

                const specialistsById = new Map();
                if (zoneData && Array.isArray(zoneData.specialists)) {
                    for (const s of zoneData.specialists) {
                        const sid = s.uniqueId1 ?? s.uniqueID1 ?? s.uniqueId;
                        if (sid !== undefined && sid !== null) {
                            specialistsById.set(Number(sid), s);
                        }
                    }
                }

                const buffs = (zoneData && (zoneData.availableBuffs || zoneData.buffs)) || [];
                const buffsByUniqueId = new Map();
                const buffsByRawName = new Map();
                const buffsByStarName = new Map();

                for (const b of buffs) {
                    const u1 = b.uniqueId1 ?? b.uniqueID1 ?? b.uniqueId;
                    const u2 = b.uniqueId2 ?? b.uniqueID2 ?? 0;
                    if (u1 !== undefined && u1 !== null) {
                        buffsByUniqueId.set(`${u1}:${u2}`, b);
                        if (!buffsByUniqueId.has(`${u1}`)) {
                            buffsByUniqueId.set(`${u1}`, b);
                        }
                    }
                    if (b.buffName_string && !buffsByRawName.has(b.buffName_string)) {
                        buffsByRawName.set(b.buffName_string, b);
                    }
                    if (b.name_string && !buffsByRawName.has(b.name_string)) {
                        buffsByRawName.set(b.name_string, b);
                    }
                    const starName = getStarBuffName(b);
                    if (starName && !buffsByStarName.has(starName)) {
                        buffsByStarName.set(starName, b);
                    }
                }

                const friendZonesMap = new Map();
                for (const act of task.payload.actions) {
                    const friendId = act.payload?.target_player_id;
                    if (friendId && !friendZonesMap.has(friendId)) {
                        const cacheKey = `${task.account_id}:${friendId}`;
                        const fz = friendZonesCache.value[cacheKey];
                        if (Array.isArray(fz)) {
                            const gridMap = new Map();
                            for (const fb of fz) {
                                if (fb.buildingGrid !== undefined && fb.buildingGrid !== null) {
                                    gridMap.set(Number(fb.buildingGrid), fb);
                                }
                            }
                            friendZonesMap.set(friendId, gridMap);
                        }
                    }
                }

                sequenceActions.value = task.payload.actions.map(act => {
                    const meta = act.meta && typeof act.meta === 'object' ? { ...act.meta } : { building: null, buff: null, specialist: null };
                    const currentPayload = { ...act.payload };

                    const isFriendBuff = act.task_type === 'apply_buff' && (act.payload?.target_scope === 'friend' || Boolean(act.payload?.target_player_id));
                    const grid = Number(act.payload?.grid);

                    if (['stop_production', 'start_production', 'collect_building', 'apply_buff'].includes(act.task_type) && !meta.building && !isNaN(grid)) {
                        if (!isFriendBuff) {
                            meta.building = buildingsByGrid.get(grid) || null;
                        } else {
                            const friendId = act.payload?.target_player_id;
                            if (friendId && friendZonesMap.has(friendId)) {
                                meta.building = friendZonesMap.get(friendId)?.get(grid) || null;
                            }
                        }
                    }

                    if (act.task_type === 'apply_buff') {
                        let foundBuff = null;
                        const u1 = currentPayload.unique_id1;
                        const u2 = currentPayload.unique_id2 ?? 0;
                        if (u1 !== undefined && u1 !== null) {
                            foundBuff = buffsByUniqueId.get(`${u1}:${u2}`) || buffsByUniqueId.get(`${u1}`);
                        }

                        if (!foundBuff && (currentPayload.buff_raw_name || currentPayload.buff_name)) {
                            if (currentPayload.buff_raw_name) {
                                foundBuff = buffsByRawName.get(currentPayload.buff_raw_name);
                            }
                            if (!foundBuff && currentPayload.buff_name) {
                                foundBuff = buffsByRawName.get(currentPayload.buff_name) || buffsByStarName.get(currentPayload.buff_name);
                            }
                            if (foundBuff) {
                                currentPayload.unique_id1 = foundBuff.uniqueId1 || foundBuff.uniqueID1 || 0;
                                currentPayload.unique_id2 = foundBuff.uniqueId2 || foundBuff.uniqueID2 || 0;
                            }
                        }

                        if (!meta.buff && foundBuff) {
                            meta.buff = foundBuff;
                        }
                    }

                    if (['send_geologist', 'send_explorer'].includes(act.task_type) && !meta.specialist) {
                        const sid = Number(act.payload?.unique_id1);
                        if (!isNaN(sid)) {
                            meta.specialist = specialistsById.get(sid) || null;
                        }
                    }

                    return {
                        task_type: act.task_type,
                        payload: currentPayload,
                        delay_seconds: act.delay_seconds || 0,
                        meta
                    };
                });
            }

            const formCard = document.getElementById('task-form-card');
            if (formCard) {
                formCard.scrollIntoView({ behavior: 'smooth' });
            }
        };

        const scheduleTask = async () => {
            if (editingTaskId.value && isInvalidTaskSequence(tasks.value.find(task => task.id === editingTaskId.value))) {
                showToast(t('tasks.invalid_sequence'), 'warning');
                return;
            }
            if (!selectedAccountId.value) {
                showToast(t('tasks.toast.select_game_account'), 'warning');
                return;
            }

            if (sequenceActions.value.length === 0) {
                showToast(t('tasks.toast.add_action_first'), 'warning');
                return;
            }

            scheduling.value = true;
            try {
                const postData = {
                    name: taskName.value || null,
                    group_name: taskGroupName.value.trim() || null,
                    account_id: selectedAccountId.value,
                    task_type: 'sequence',
                    payload: {
                        actions: sequenceActions.value.map(a => ({
                            task_type: a.task_type,
                            payload: a.payload,
                            delay_seconds: a.delay_seconds,
                            meta: a.meta || {}
                        }))
                    },
                    schedule_type: scheduleType.value
                };

                if (scheduleType.value === 'daily') {
                    postData.run_at_time = localTimeToUtc(runAtTime.value);
                } else if (scheduleType.value === 'once') {
                    postData.run_at_datetime = localDatetimeToUtcIso(runAtDatetime.value);
                } else if (scheduleType.value === 'interval') {
                    postData.interval_hours = intervalHours.value;
                    postData.interval_minutes = intervalMinutes.value;
                }

                let res;
                if (editingTaskId.value) {
                    res = await axios.put(`/api/tasks/${editingTaskId.value}`, postData);
                } else {
                    res = await axios.post('/api/tasks', postData);
                }

                if (res.status === 201 || res.status === 200 || res.data.data || res.data.success) {
                    showToast(editingTaskId.value ? t('tasks.toast.task_updated') : t('tasks.toast.series_scheduled'));
                    await cancelEdit();
                    loadPlanner();
                }
            } catch (e) {
                const errorMsg = e.response?.data?.errors
                    ? Object.values(e.response.data.errors).flat().join(', ')
                    : (e.response?.data?.message || e.message || t('tasks.toast.save_failed'));
                showToast(errorMsg, 'error');
            } finally {
                scheduling.value = false;
            }
        };

        const toggleTask = async (taskOrId) => {
            const taskId = typeof taskOrId === 'object' && taskOrId !== null ? taskOrId.id : taskOrId;
            if (!taskId || taskId === 'undefined') return;
            if (togglingTasks.value[taskId]) return;
            togglingTasks.value[taskId] = true;
            const task = typeof taskOrId === 'object' && taskOrId !== null ? taskOrId : tasks.value.find(t => t.id === taskId);
            try {
                const res = await axios.post(`/api/tasks/${taskId}/toggle`);
                const updated = res.data.data || res.data.task || res.data;
                if (updated && updated.is_active !== undefined) {
                    if (task) task.is_active = updated.is_active;
                    showToast(updated.is_active ? t('tasks.toast.task_activated') : t('tasks.toast.task_paused'));
                }
            } catch (e) {
                showToast(t('tasks.toast.toggle_failed'), 'error');
            } finally {
                togglingTasks.value[taskId] = false;
            }
        };

        const deleteTask = async (idOrTask) => {
            const id = typeof idOrTask === 'object' && idOrTask !== null ? idOrTask.id : idOrTask;
            if (!id || id === 'undefined') return;
            if (deletingTasks.value[id]) return;
            if (!confirm(t('tasks.confirm.delete_task'))) return;
            deletingTasks.value[id] = true;
            try {
                const res = await axios.delete(`/api/tasks/${id}`);
                if (res.status === 204 || res.data.success) {
                    showToast(t('tasks.toast.task_deleted'));
                    loadPlanner();
                }
            } catch (e) {
                showToast(t('tasks.toast.delete_failed'), 'error');
            } finally {
                deletingTasks.value[id] = false;
            }
        };

        const duplicatingTaskId = ref(null);

        const handleDuplicateTask = async (task) => {
            const id = typeof task === 'object' && task !== null ? task.id : task;
            if (!id || id === 'undefined') return;
            duplicatingTaskId.value = id;
            try {
                const res = await axios.post(`/api/tasks/${id}/duplicate`);
                if (res.status === 201 || res.data?.success || res.data?.data) {
                    showToast(t('tasks.toast.task_duplicated'));
                    await loadPlanner();
                }
            } catch (e) {
                const errorMsg = e.response?.data?.message || e.message || t('tasks.toast.save_failed');
                showToast(errorMsg, 'error');
            } finally {
                duplicatingTaskId.value = null;
            }
        };

        // Group reordering state
        const reorderingGroups = ref(false);
        const draggedGroupId = ref(null);
        const draggedGroupAccountName = ref(null);
        const dropTargetGroupId = ref(null);

        const onGroupDragStart = (e, taskGroup, accountName) => {
            if (taskGroup.key === '__ungrouped__' || reorderingGroups.value) return;
            draggedGroupId.value = taskGroup.id;
            draggedGroupAccountName.value = accountName;
            dropTargetGroupId.value = null;

            if (e.dataTransfer) {
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', String(taskGroup.id));
            }
        };

        const onGroupHeaderDragOver = (e, taskGroup, accountName) => {
            if (!draggedGroupId.value || draggedGroupId.value === taskGroup.id) return;
            if (draggedGroupAccountName.value !== accountName) return;
            if (taskGroup.key === '__ungrouped__') return;

            e.preventDefault();
            if (e.dataTransfer) {
                e.dataTransfer.dropEffect = 'move';
            }
            dropTargetGroupId.value = taskGroup.id;
        };

        const onGroupHeaderDragLeave = (e, taskGroup) => {
            if (dropTargetGroupId.value === taskGroup.id) {
                const related = e.relatedTarget;
                if (!related || !e.currentTarget.contains(related)) {
                    dropTargetGroupId.value = null;
                }
            }
        };

        const onGroupDragEnd = () => {
            draggedGroupId.value = null;
            draggedGroupAccountName.value = null;
            dropTargetGroupId.value = null;
        };

        const onGroupHeaderDrop = async (e, targetGroup, accountName) => {
            e.preventDefault();
            const fromGroupId = draggedGroupId.value;
            const toGroupId = targetGroup?.id;
            const accName = draggedGroupAccountName.value;

            onGroupDragEnd();

            if (!fromGroupId || !toGroupId || fromGroupId === toGroupId || accName !== accountName) return;
            if (targetGroup.key === '__ungrouped__' || reorderingGroups.value) return;

            const targetAccountId = targetGroup.accountId;
            const accountGroups = taskGroups.value.filter(g => Number(g.account_id) === Number(targetAccountId));
            const fromIdx = accountGroups.findIndex(g => g.id === fromGroupId);
            const toIdx = accountGroups.findIndex(g => g.id === toGroupId);
            if (fromIdx === -1 || toIdx === -1) return;

            // Optimistically reorder in taskGroups
            const [movedGroup] = accountGroups.splice(fromIdx, 1);
            accountGroups.splice(toIdx, 0, movedGroup);

            accountGroups.forEach((g, idx) => {
                g.sort_order = idx + 1;
            });

            const otherGroups = taskGroups.value.filter(g => Number(g.account_id) !== Number(targetAccountId));
            taskGroups.value = [...otherGroups, ...accountGroups];

            reorderingGroups.value = true;
            try {
                const groupIds = accountGroups.map(g => g.id);
                await tasksApi.reorderTaskGroups(groupIds);
                showToast(t('tasks.toast.order_updated'));
            } catch (err) {
                showToast(t('tasks.toast.reorder_failed'), 'error');
                await loadPlanner();
            } finally {
                reorderingGroups.value = false;
            }
        };

        // Task drag and drop state
        const reorderingTasks = ref(false);
        const draggedTaskId = ref(null);
        const draggedAccountName = ref(null);
        const draggedGroupKey = ref(null);
        const dropTargetTaskId = ref(null);
        const dropPosition = ref(null); // 'top' | 'bottom'
        const groupDropTargetKey = ref(null);
        const groupDropTargetAccount = ref(null);

        const isGroupDropTarget = (groupKey, accountName) => {
            return Boolean(draggedTaskId.value && groupDropTargetKey.value === groupKey && groupDropTargetAccount.value === accountName);
        };

        const onGroupDropzoneDragOver = (e, taskGroup, accountName) => {
            if (!draggedTaskId.value) return;
            if (draggedAccountName.value !== accountName) return;

            e.preventDefault();
            if (e.dataTransfer) {
                e.dataTransfer.dropEffect = 'move';
            }
            groupDropTargetKey.value = taskGroup.key;
            groupDropTargetAccount.value = accountName;
        };

        const onGroupDropzoneDragLeave = (e, taskGroup) => {
            if (groupDropTargetKey.value === taskGroup.key) {
                const related = e.relatedTarget;
                if (!related || !e.currentTarget.contains(related)) {
                    groupDropTargetKey.value = null;
                    groupDropTargetAccount.value = null;
                }
            }
        };

        const onTaskDragStart = (e, task, accountName, groupKey) => {
            if (reorderingTasks.value) return;
            draggedTaskId.value = task.id;
            draggedAccountName.value = accountName;
            draggedGroupKey.value = groupKey;
            dropTargetTaskId.value = null;
            dropPosition.value = null;
            groupDropTargetKey.value = groupKey;
            groupDropTargetAccount.value = accountName;

            if (e.dataTransfer) {
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', String(task.id));
            }
        };

        const onTaskDragOver = (e, targetTask, accountName, groupKey) => {
            if (!draggedTaskId.value || draggedTaskId.value === targetTask.id) return;
            if (draggedAccountName.value !== accountName) return;

            e.preventDefault();
            if (e.dataTransfer) {
                e.dataTransfer.dropEffect = 'move';
            }

            const targetElement = e.currentTarget;
            if (targetElement) {
                const rect = targetElement.getBoundingClientRect();
                const offsetY = e.clientY - rect.top;
                dropPosition.value = offsetY < rect.height / 2 ? 'top' : 'bottom';
            } else {
                dropPosition.value = 'bottom';
            }

            dropTargetTaskId.value = targetTask.id;
            groupDropTargetKey.value = groupKey;
            groupDropTargetAccount.value = accountName;
        };

        const onTaskDragLeave = (e, task) => {
            if (dropTargetTaskId.value === task.id) {
                const related = e.relatedTarget;
                if (!related || !e.currentTarget.contains(related)) {
                    dropTargetTaskId.value = null;
                    dropPosition.value = null;
                }
            }
        };

        const onTaskDragEnd = () => {
            draggedTaskId.value = null;
            draggedAccountName.value = null;
            draggedGroupKey.value = null;
            dropTargetTaskId.value = null;
            dropPosition.value = null;
            groupDropTargetKey.value = null;
            groupDropTargetAccount.value = null;
        };

        const onDropGroup = async (e, accountName, groupTasks, taskGroupKey) => {
            e.preventDefault();
            if (!draggedTaskId.value || draggedAccountName.value !== accountName) return;
            if (reorderingTasks.value) return;

            const fromId = draggedTaskId.value;
            const toId = dropTargetTaskId.value;
            const position = dropPosition.value;
            const originalGroupKey = draggedGroupKey.value;
            const targetGroupKey = taskGroupKey;
            const targetGroupName = targetGroupKey === '__ungrouped__' ? null : targetGroupKey;

            onTaskDragEnd();

            const movedTask = tasks.value.find(t => t.id === fromId);
            if (!movedTask) return;

            const isGroupChange = originalGroupKey !== targetGroupKey;

            // If dropped onto self in the same group without position change
            if (!isGroupChange && (!toId || fromId === toId)) return;

            // Case 1: Reordering within the SAME group
            if (!isGroupChange && toId && toId !== fromId) {
                const fromIdx = groupTasks.findIndex(t => t.id === fromId);
                const toIdx = groupTasks.findIndex(t => t.id === toId);
                if (fromIdx === -1 || toIdx === -1) return;

                const newGroupList = [...groupTasks];
                const [movedItem] = newGroupList.splice(fromIdx, 1);

                let insertIdx = newGroupList.findIndex(t => t.id === toId);
                if (position === 'bottom') {
                    insertIdx += 1;
                }
                newGroupList.splice(insertIdx, 0, movedItem);

                const groupTaskIds = new Set(newGroupList.map(t => t.id));
                const reorderedGlobalTasks = [];
                let groupIdx = 0;

                for (const t of tasks.value) {
                    if (groupTaskIds.has(t.id)) {
                        reorderedGlobalTasks.push(newGroupList[groupIdx++]);
                    } else {
                        reorderedGlobalTasks.push(t);
                    }
                }

                tasks.value = reorderedGlobalTasks;
                tasks.value.forEach((task, idx) => {
                    task.sort_order = idx;
                });

                reorderingTasks.value = true;
                try {
                    const taskIds = tasks.value.map(t => t.id);
                    await tasksApi.reorderTasks(taskIds);
                    showToast(t('tasks.toast.order_updated'));
                } catch (err) {
                    showToast(t('tasks.toast.reorder_failed'), 'error');
                    await loadPlanner();
                } finally {
                    reorderingTasks.value = false;
                }
                return;
            }

            // Case 2: Moving across groups (or adding to empty group / group dropzone)
            if (isGroupChange) {
                movedTask.group_name = targetGroupName;

                const oldGlobalIdx = tasks.value.findIndex(t => t.id === fromId);
                if (oldGlobalIdx !== -1) {
                    tasks.value.splice(oldGlobalIdx, 1);
                }

                if (toId && toId !== fromId) {
                    let insertIdx = tasks.value.findIndex(t => t.id === toId);
                    if (insertIdx !== -1) {
                        if (position === 'bottom') {
                            insertIdx += 1;
                        }
                        tasks.value.splice(insertIdx, 0, movedTask);
                    } else {
                        tasks.value.push(movedTask);
                    }
                } else {
                    const lastGroupTask = groupTasks.length > 0 ? groupTasks[groupTasks.length - 1] : null;
                    if (lastGroupTask) {
                        const lastIdx = tasks.value.findIndex(t => t.id === lastGroupTask.id);
                        tasks.value.splice(lastIdx + 1, 0, movedTask);
                    } else {
                        const accTaskIdx = tasks.value.findIndex(t => Number(t.account_id) === Number(movedTask.account_id));
                        if (accTaskIdx !== -1) {
                            tasks.value.splice(accTaskIdx, 0, movedTask);
                        } else {
                            tasks.value.push(movedTask);
                        }
                    }
                }

                tasks.value.forEach((task, idx) => {
                    task.sort_order = idx;
                });

                reorderingTasks.value = true;
                try {
                    await tasksApi.updateTask(fromId, { group_name: targetGroupName });
                    const taskIds = tasks.value.map(t => t.id);
                    await tasksApi.reorderTasks(taskIds);
                    showToast(t('tasks.toast.order_updated'));
                } catch (err) {
                    showToast(t('tasks.toast.reorder_failed'), 'error');
                    await loadPlanner();
                } finally {
                    reorderingTasks.value = false;
                }
            }
        };

        const activePollTimers = {};

        const stopPollingTask = (taskId) => {
            if (activePollTimers[taskId]) {
                clearTimeout(activePollTimers[taskId]);
                delete activePollTimers[taskId];
            }
            executingTasks.value[taskId] = false;
        };

        const showTaskExecutionResult = (task, fallback = '') => {
            const result = getTaskResultPresentation(task);
            const detail = result.detail || fallback;
            showToast(t(result.toastKey) + (detail ? ': ' + detail : ''), result.toastType);
        };

        const pollTaskExecution = (taskId) => {
            if (!taskId || taskId === 'undefined' || plannerSync.isDisposed()) return;
            stopPollingTask(taskId);

            let attempts = 0;
            const maxAttempts = 150; // polling up to 5 minutes max

            const doPoll = async () => {
                if (plannerSync.isDisposed()) return;
                attempts++;
                try {
                    // Lightweight endpoint: only this task's state, not the full planner payload
                    const res = await axios.get(`/api/tasks/${taskId}/status`);
                    if (plannerSync.isDisposed()) return;
                    const updatedTask = res.data?.task;

                    // Refresh the affected row in place without reloading the whole list
                    const idx = tasks.value.findIndex(t => t.id === taskId);
                    if (idx !== -1 && updatedTask) {
                        const oldAccount = tasks.value[idx].account;
                        const mergedRow = {
                            ...tasks.value[idx],
                            ...updatedTask,
                            account: updatedTask.account || oldAccount
                        };
                        tasks.value[idx] = mergedRow;
                        plannerSync.markTaskUpdated(mergedRow);
                    } else if (updatedTask) {
                        plannerSync.markTaskUpdated(updatedTask);
                    }

                    const isFinished = !updatedTask || (updatedTask.status !== 'queued' && updatedTask.status !== 'running');

                    if (isFinished || attempts >= maxAttempts) {
                        stopPollingTask(taskId);

                        if (updatedTask && isFinished) {
                            showTaskExecutionResult(updatedTask);
                        }

                        // Coalesce simultaneous completions into one planner refresh
                        schedulePlannerReload();
                        return;
                    }
                } catch (e) {
                    if (plannerSync.isDisposed()) return;
                    // Task was deleted while polling: stop and resync
                    if (e.response?.status === 404) {
                        stopPollingTask(taskId);
                        plannerSync.markTaskDeleted(taskId);
                        tasks.value = tasks.value.filter(t => t.id !== taskId);
                        schedulePlannerReload();
                        return;
                    }
                    if (attempts >= maxAttempts) {
                        stopPollingTask(taskId);
                        schedulePlannerReload();
                        return;
                    }
                }

                if (!plannerSync.isDisposed() && executingTasks.value[taskId]) {
                    activePollTimers[taskId] = setTimeout(doPoll, 15000);
                }
            };

            executingTasks.value[taskId] = true;
            activePollTimers[taskId] = setTimeout(doPoll, 15000);
        };

        const stopTaskNow = async (target) => {
            const taskId = typeof target === 'object' && target !== null ? target.id : target;
            if (!taskId || taskId === 'undefined') return;

            if (stoppingTasks.value[taskId]) return;
            stoppingTasks.value[taskId] = true;

            try {
                const res = await axios.post(`/api/tasks/${taskId}/stop`);
                stopPollingTask(taskId);

                const updatedTask = res.data?.task;
                const idx = tasks.value.findIndex(t => t.id === taskId);
                if (idx !== -1 && updatedTask) {
                    const oldAccount = tasks.value[idx].account;
                    const mergedRow = {
                        ...tasks.value[idx],
                        ...updatedTask,
                        account: updatedTask.account || oldAccount,
                    };
                    tasks.value[idx] = mergedRow;
                    plannerSync.markTaskUpdated(mergedRow);
                } else if (updatedTask) {
                    plannerSync.markTaskUpdated(updatedTask);
                }

                showToast(t('tasks.toast.stopped_success'));
            } catch (e) {
                showToast(e.response?.data?.message || t('tasks.toast.stop_failed'), 'error');
            } finally {
                stoppingTasks.value[taskId] = false;
            }
        };

        const runSingleActionNow = async ({ task, actionIndex }) => {
            if (task?.task_type === 'sequence' && isInvalidTaskSequence(task)) {
                showToast(t('tasks.invalid_sequence'), 'warning');
                return;
            }
            const taskId = task.id;
            const actionKey = `${taskId}_${actionIndex}`;
            if (!taskId || actionIndex === undefined || actionIndex === null) return;

            if (executingActions.value[actionKey]) return;
            executingActions.value[actionKey] = true;

            try {
                const res = await axios.post(`/api/tasks/${taskId}/actions/${actionIndex}/execute`);
                const updatedTask = res.data?.task;
                const idx = tasks.value.findIndex(t => t.id === taskId);
                if (idx !== -1 && updatedTask) {
                    const oldAccount = tasks.value[idx].account;
                    tasks.value[idx] = {
                        ...tasks.value[idx],
                        ...updatedTask,
                        account: updatedTask.account || oldAccount,
                    };
                }

                const stepResult = res.data?.step_result ?? updatedTask?.payload?.step_results?.[actionIndex];
                const result = getStepResultPresentation(stepResult, res.data?.message);
                showToast(t(result.toastKey) + (result.detail ? ': ' + result.detail : ''), result.toastType);
            } catch (e) {
                showToast(e.response?.data?.message || t('tasks.toast.action_failed'), 'error');
            } finally {
                executingActions.value[actionKey] = false;
            }
        };

        const runTaskNow = async (target) => {
            const taskId = typeof target === 'object' && target !== null ? target.id : target;
            const taskObj = typeof target === 'object' && target !== null ? target : tasks.value.find(t => t.id === taskId);
            if (!taskId || taskId === 'undefined') return;
            if (isInvalidTaskSequence(taskObj)) {
                showToast(t('tasks.invalid_sequence'), 'warning');
                return;
            }

            if (executingTasks.value[taskId] || startingTasks.value[taskId]) return;
            startingTasks.value[taskId] = true;

            // Immediately reset local task state so UI doesn't show stale step_results/completed_steps
            const idx = tasks.value.findIndex(t => t.id === taskId);
            if (idx !== -1) {
                const oldAccount = tasks.value[idx].account;
                const cleanPayload = { ...tasks.value[idx].payload };
                delete cleanPayload.step_results;
                tasks.value[idx] = {
                    ...tasks.value[idx],
                    status: 'queued',
                    completed_steps: 0,
                    last_result: null,
                    payload: cleanPayload,
                    account: oldAccount
                };
            }

            try {
                const res = await axios.post(`/api/tasks/${taskId}/execute`);
                const currentTask = res.data.task || taskObj;

                // Update tasks list in state
                if (idx !== -1 && res.data.task) {
                    const oldAccount = tasks.value[idx].account;
                    const mergedRow = {
                        ...tasks.value[idx],
                        ...res.data.task,
                        account: res.data.task.account || oldAccount
                    };
                    tasks.value[idx] = mergedRow;
                    plannerSync.markTaskUpdated(mergedRow);
                } else if (res.data.task) {
                    plannerSync.markTaskUpdated(res.data.task);
                }

                if (currentTask && currentTask.status !== 'queued' && currentTask.status !== 'running') {
                    if (res.data.success) {
                        showTaskExecutionResult(currentTask, res.data.message);
                    } else {
                        const err = getActionStepError(currentTask, 0) || currentTask.last_result || res.data.message || t('tasks.toast.unknown');
                        showToast(t('tasks.toast.run_error') + ': ' + err, 'error');
                    }
                    executingTasks.value[taskId] = false;
                    schedulePlannerReload();
                    return;
                }

                executingTasks.value[taskId] = true;
                // Poll status periodically until execution finishes
                pollTaskExecution(taskId);
            } catch (e) {
                showToast(e.response?.data?.message || t('tasks.toast.run_failed'), 'error');
                executingTasks.value[taskId] = false;
            } finally {
                startingTasks.value[taskId] = false;
            }
        };

        const currentTimeMs = ref(Date.now());
        const expandedTasks = ref({});
        let countdownTimer = null;

        const toggleTaskExpanded = (taskId) => {
            expandedTasks.value[taskId] = !expandedTasks.value[taskId];
        };

        const getStepResult = (task, aIdx) => {
            const stepResults = task?.payload?.step_results;
            if (!stepResults || typeof stepResults !== 'object') return null;
            if (Array.isArray(stepResults)) {
                return stepResults[aIdx] ?? null;
            }
            return stepResults[aIdx] ?? stepResults[String(aIdx)] ?? null;
        };

        const getActionStepStatus = (task, aIdx) => {
            if (!task) return 'pending';

            if (task.status === 'queued') {
                return 'pending';
            }

            const step = getStepResult(task, aIdx);
            if (step && step.status) {
                return step.status;
            }

            const isFailed = task.status === 'failed' || (task.last_result && task.last_result.startsWith('ERROR:'));
            const isCompleted = task.status === 'completed';
            const isRunning = task.status === 'running';
            const completedSteps = task.completed_steps ?? 0;

            if (isCompleted) {
                return 'completed';
            }
            if (isFailed) {
                if (aIdx < completedSteps) {
                    return 'completed';
                } else if (aIdx === completedSteps) {
                    return 'failed';
                } else {
                    return 'skipped';
                }
            }
            if (isRunning) {
                if (aIdx < completedSteps) {
                    return 'completed';
                } else if (aIdx === completedSteps) {
                    return 'running';
                } else {
                    return 'pending';
                }
            }
            return 'pending';
        };

        const getActionStepError = (task, aIdx) => {
            if (!task) return null;

            let rawMsg = '';
            const step = getStepResult(task, aIdx);
            if (step) {
                if (step.status === 'failed') {
                    rawMsg = step.error || '';
                } else if (step.status === 'skipped') {
                    rawMsg = step.reason || '';
                }
            } else if (getActionStepStatus(task, aIdx) === 'failed') {
                rawMsg = task.last_result || '';
            } else {
                return null;
            }

            let msg = rawMsg;
            if (msg.startsWith('ERROR: ')) {
                msg = msg.substring(7);
            } else if (msg.startsWith('ERROR:')) {
                msg = msg.substring(6);
            }

            if (msg.startsWith('{') && msg.endsWith('}')) {
                try {
                    const parsed = JSON.parse(msg);
                    if (parsed && parsed.key) {
                        return t(parsed.key, parsed.params || {});
                    }
                } catch (e) {
                    // Not valid JSON, fallback to standard parsing
                }
            }

            const match = msg.match(/(?:ошибки|error|код|code)\D*(\d+)/i);
            if (match) {
                const code = parseInt(match[1], 10);
                const translationKey = `game_error.${code}`;
                const translatedMsg = t(translationKey);
                if (translatedMsg && translatedMsg !== translationKey) {
                    msg = msg.replace(/Неизвестная ошибка (?:сервера )?\(код \d+\)/gi, translatedMsg);
                    msg = msg.replace(/Unknown game error \(code \d+\)/gi, translatedMsg);
                    msg = msg.replace(/Неизвестная ошибка (?:сервера|игры)/gi, translatedMsg);
                    msg = msg.replace(/Unknown game error/gi, translatedMsg);
                }
            }
            return msg;
        };

        const getTaskLastResultBadge = (task) => {
            const steps = task?.payload?.step_results;
            const hasStepResults = steps && typeof steps === 'object' && Object.keys(steps).length > 0;
            if (!task || (!task.last_result && !hasStepResults)) return null;
            const result = getTaskResultPresentation(task);
            return { label: t(result.badgeKey), class: result.badgeClass };
        };

        const getNextRunDate = (task) => {
            if (!task) return null;

            if (task.schedule_type === 'once') {
                if (!task.run_at_datetime) return null;
                return parseServerDate(task.run_at_datetime);
            }

            if (task.schedule_type === 'daily') {
                if (!task.run_at_time) return null;
                const parts = task.run_at_time.split(':');
                if (parts.length < 2) return null;
                const hours = parseInt(parts[0], 10);
                const minutes = parseInt(parts[1], 10);

                const now = new Date(currentTimeMs.value);
                const targetToday = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), now.getUTCDate(), hours, minutes, 0, 0));

                const lastRun = parseServerDate(task.last_run_at);
                if (lastRun && lastRun.getTime() >= targetToday.getTime()) {
                    targetToday.setUTCDate(targetToday.getUTCDate() + 1);
                }
                return targetToday;
            }

            if (task.schedule_type === 'interval') {
                const h = Number(task.interval_hours || 0);
                const m = Number(task.interval_minutes || 0);
                const intervalMs = (h * 3600 + m * 60) * 1000;
                if (intervalMs <= 0) return null;

                const baseStr = task.last_run_at || task.created_at;
                if (!baseStr) return null;
                const base = parseServerDate(baseStr);
                if (!base) return null;

                let nextMs = base.getTime() + intervalMs;
                const nowMs = currentTimeMs.value;
                if (nextMs < nowMs) {
                    const passed = Math.ceil((nowMs - base.getTime()) / intervalMs);
                    nextMs = base.getTime() + (passed * intervalMs);
                }
                return new Date(nextMs);
            }

            return null;
        };

        const getTaskNextRunText = (task) => {
            if (!task.is_active) {
                return { status: 'paused', label: t('tasks.status.paused'), detail: '' };
            }

            if (task.schedule_type === 'once' && task.last_run_at) {
                return { status: 'completed', label: t('tasks.status.completed'), detail: '' };
            }

            const nextDate = getNextRunDate(task);
            if (!nextDate) {
                return { status: 'none', label: '—', detail: '' };
            }

            const diffMs = nextDate.getTime() - currentTimeMs.value;

            if (diffMs <= 0) {
                return { status: 'due', label: t('tasks.status.launching'), detail: t('tasks.status.running_detail') };
            }

            const totalSec = Math.floor(diffMs / 1000);
            const days = Math.floor(totalSec / 86400);
            const hours = Math.floor((totalSec % 86400) / 3600);
            const mins = Math.floor((totalSec % 3600) / 60);
            const secs = totalSec % 60;

            let parts = [];
            if (days > 0) parts.push(`${days}${t('tasks.unit.d')}`);
            if (hours > 0 || days > 0) parts.push(`${hours}${t('tasks.unit.h')}`);
            if (mins > 0 || hours > 0 || days > 0) parts.push(`${mins}${t('tasks.unit.m')}`);
            parts.push(`${secs}${t('tasks.unit.s')}`);

            return {
                status: 'active',
                label: t('tasks.in_time', { time: parts.join(' ') }),
                nextRunTime: nextDate.toLocaleTimeString(intlLocale, { hour: '2-digit', minute: '2-digit' })
            };
        };

        const getBuildingInfo = (taskObj, action) => {
            if (action && typeof action === 'object' && action._bInfo) {
                return action._bInfo;
            }

            const grid = action?.payload?.grid || action?.meta?.building?.buildingGrid;
            let buildingObj = action?.meta?.building;

            if (!buildingObj && grid) {
                const accId = Number(taskObj?.account_id || selectedAccountId.value);
                const isFriend = action?.payload?.target_scope === 'friend' || Boolean(action?.payload?.target_player_id);
                const friendId = action?.payload?.target_player_id;
                if (isFriend && friendId) {
                    const friendKey = `${accId}:${friendId}`;
                    const fz = friendZonesCache.value[friendKey];
                    if (Array.isArray(fz)) {
                        buildingObj = fz.find(b => Number(b.buildingGrid) === Number(grid));
                    }
                } else {
                    const zd = accountZonesCache.value[accId];
                    if (zd && zd.buildings) {
                        buildingObj = zd.buildings.find(b => Number(b.buildingGrid) === Number(grid));
                    }
                }
                if (action?.meta && buildingObj) {
                    action.meta.building = buildingObj;
                }
            }

            let name = '';
            if (buildingObj) {
                name = getBuildingName(buildingObj);
            } else if (action?.payload?.building_name || action?.payload?.name) {
                name = action.payload.building_name || action.payload.name;
            } else if (action?.payload?.mine_name) {
                name = buildingName(action.payload.mine_name);
            } else if (action?.payload?.building_raw_name) {
                name = buildingName(action.payload.building_raw_name);
            }

            let icon = null;
            if (buildingObj) {
                icon = getBuildingIcon(buildingObj);
            } else if (action?.payload?.building_raw_name) {
                icon = getBuildingIcon(action.payload.building_raw_name);
            } else if (action?.payload?.mine_name) {
                icon = getBuildingIcon(action.payload.mine_name);
            } else if (action?.payload?.building_name) {
                icon = getBuildingIcon(action.payload.building_name);
            }

            const result = {
                name: name || '',
                grid: grid || null,
                icon: icon,
                level: buildingObj?.upgradeLevel || null,
                raw: buildingObj || action?.meta?.building || null
            };
            if (action && typeof action === 'object') {
                action._bInfo = result;
            }
            return result;
        };

        const getBuffInfo = (taskObj, action) => {
            if (action && typeof action === 'object' && action._buffInfo) {
                return action._buffInfo;
            }

            if (action?.task_type === 'produce_buff') {
                const rName = action?.payload?.recipe_name || action?.meta?.recipe?.name;
                const recipeTranslated = rName ? (resourceName(rName) || humanizeGameId(rName)) : t('tasks.action.produce_buff');
                const result = {
                    name: recipeTranslated,
                    icon: rName ? getBuffIcon({ buffName_string: rName }) : null,
                    amount: action?.payload?.amount || 1,
                    stacks: action?.payload?.stacks || 1,
                    raw: action?.meta?.recipe || null,
                };
                if (action && typeof action === 'object') {
                    action._buffInfo = result;
                }
                return result;
            }

            let buffObj = action?.meta?.buff;

            if (!buffObj && action?.payload?.unique_id1) {
                const accId = Number(taskObj?.account_id || selectedAccountId.value);
                const zd = accountZonesCache.value[accId];
                if (zd) {
                    const buffs = zd.availableBuffs || zd.buffs || [];
                    buffObj = buffs.find(b => (b.uniqueId1 || b.uniqueID1 || b.uniqueId) == action.payload.unique_id1);
                    if (action?.meta && buffObj) {
                        action.meta.buff = buffObj;
                    }
                }
            }

            let name = '';
            if (buffObj) {
                name = getStarBuffName(buffObj);
            } else if (action?.payload?.buff_name) {
                name = action.payload.buff_name;
            } else if (action?.payload?.buff_raw_name) {
                name = getStarBuffName({ buffName_string: action.payload.buff_raw_name, resourceName_string: action.payload.buff_resource_name });
            } else if (action?.payload?.unique_id1) {
                name = t('tasks.buff_number', { id: action.payload.unique_id1 });
            } else {
                name = t('tasks.buff_from_menu');
            }

            let icon = null;
            if (buffObj) {
                icon = getBuffIcon(buffObj);
            } else if (action?.payload?.buff_raw_name) {
                icon = getBuffIcon({ buffName_string: action.payload.buff_raw_name });
            }

            const result = {
                name: name || t('tasks.buff'),
                icon: icon,
                amount: action?.payload?.amount || 1,
                raw: buffObj || action?.meta?.buff || null
            };
            if (action && typeof action === 'object') {
                action._buffInfo = result;
            }
            return result;
        };

        const getSpecialistInfo = (taskObj, action) => {
            if (action && typeof action === 'object' && action._specInfo) {
                return action._specInfo;
            }

            const u1 = action?.payload?.unique_id1;
            let specObj = action?.meta?.specialist;

            if (!specObj && u1) {
                const accId = Number(taskObj?.account_id || selectedAccountId.value);
                const zd = accountZonesCache.value[accId];
                if (zd && zd.specialists) {
                    specObj = zd.specialists.find(s => (s.uniqueId1 || s.uniqueID1 || s.uniqueId) == u1);
                    if (action?.meta && specObj) {
                        action.meta.specialist = specObj;
                    }
                }
            }

            const type = specObj?.type ?? action?.payload?.type ?? (action?.task_type === 'send_geologist' ? 2 : 1);
            const typeName = getSpecialistTypeName(type);
            const name = specObj?.name || action?.payload?.specialist_name || (specObj ? typeName : (action?.payload?.specialist_type_name || typeName));
            const icon = type !== undefined ? getSpecialistIcon(type) : null;
            const subTaskLabel = action?.meta?.subTaskLabel || action?.payload?.sub_task_label || getSubTaskLabel(action?.task_type, action?.payload?.task_type, action?.payload?.sub_task_id);

            const result = {
                name: name || typeName,
                typeName: typeName,
                icon: icon,
                subTaskLabel: subTaskLabel,
                raw: specObj || action?.meta?.specialist || null
            };
            if (action && typeof action === 'object') {
                action._specInfo = result;
            }
            return result;
        };

        const getBuildingDisplayName = (taskObj, action) => {
            const info = getBuildingInfo(taskObj, action);
            if (info.name && info.grid) {
                return `${info.name} (${t('tasks.grid_number', { id: info.grid })})`;
            }
            if (info.name) return info.name;
            if (info.grid) return t('tasks.grid_number', { id: info.grid });
            return t('tasks.building_not_set');
        };

        const getBuffDisplayName = (taskObj, action) => {
            return getBuffInfo(taskObj, action).name;
        };

        const closeAllDropdowns = (e) => {
            if (!e.target.closest('.relative')) {
                activeDropdown.value = null;
            }
        };

        onMounted(() => {
            loadPlanner();
            document.addEventListener('click', closeAllDropdowns);
            countdownTimer = setInterval(() => {
                currentTimeMs.value = Date.now();
            }, 1000);
        });

        onUnmounted(() => {
            plannerSync.dispose();
            inFlightZoneRequests.clear();
            document.removeEventListener('click', closeAllDropdowns);
            if (countdownTimer) clearInterval(countdownTimer);
            Object.keys(activePollTimers).forEach(id => {
                stopPollingTask(id);
            });
        });
</script>
