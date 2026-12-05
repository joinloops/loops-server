<template>
    <Teleport to="body">
        <div
            v-if="show"
            class="ban-modal"
            :style="viewportStyle"
            @pointerdown="onOverlayPointerDown"
            @pointercancel="backdropPointerDown = false"
            @click.self="onBackdropClick"
        >
            <section
                ref="dialog"
                role="dialog"
                aria-modal="true"
                :aria-label="title"
                tabindex="-1"
                class="ban-modal__panel rounded-2xl border border-gray-200 bg-white text-gray-900 shadow-2xl outline-none dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100"
                @keydown="onDialogKeydown"
            >
                <header
                    class="ban-modal__header flex items-center justify-between gap-3 border-b border-gray-200 px-4 py-3 sm:px-6 sm:py-4 dark:border-gray-700"
                >
                    <h2
                        class="min-w-0 text-lg font-semibold leading-6 text-gray-900 dark:text-white"
                    >
                        {{ title }}
                    </h2>
                    <button
                        type="button"
                        aria-label="Close modal"
                        :disabled="working"
                        class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-gray-500 transition hover:bg-gray-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-rose-500 disabled:cursor-not-allowed disabled:opacity-40 dark:text-gray-400 dark:hover:bg-gray-800"
                        @click="requestClose"
                    >
                        <XMarkIcon class="h-5 w-5" aria-hidden="true" />
                    </button>
                </header>

                <div
                    ref="scrollBody"
                    role="region"
                    aria-label="Account deletion options"
                    :aria-busy="loading || working"
                    tabindex="0"
                    class="ban-modal__body px-4 py-4 outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-rose-500 sm:px-6 sm:py-5"
                >
                    <p
                        v-if="submitError"
                        ref="errorMessage"
                        role="alert"
                        tabindex="-1"
                        class="mb-4 break-words rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700 outline-none dark:bg-rose-900/20 dark:text-rose-300"
                    >
                        {{ submitError }}
                    </p>

                    <div
                        v-if="loading"
                        role="status"
                        class="flex items-center justify-center gap-2 py-16 text-gray-500"
                    >
                        <ArrowPathIcon class="h-5 w-5 animate-spin" />
                        Loading account details
                    </div>

                    <div
                        v-else-if="loadError"
                        role="alert"
                        class="py-10 text-center text-sm text-rose-600"
                    >
                        {{ loadError }}
                    </div>

                    <div v-else-if="!accounts.length" class="space-y-2 py-10 text-center">
                        <p class="text-sm font-medium text-gray-700 dark:text-gray-300">
                            None of the selected accounts can be deleted.
                        </p>
                        <p
                            v-for="item in skipped"
                            :key="item.profile_id"
                            class="text-xs text-gray-500"
                        >
                            @{{ item.username || item.profile_id }}: {{ item.reason }}
                        </p>
                    </div>

                    <fieldset v-else :disabled="working" class="min-w-0 space-y-5 border-0 p-0">
                        <div
                            v-if="isSingle"
                            class="flex items-center gap-3 rounded-xl border border-gray-200 bg-gray-50 px-3.5 py-3 dark:border-gray-700 dark:bg-gray-800/60"
                        >
                            <img
                                :src="single.avatar"
                                :alt="single.username"
                                class="h-11 w-11 flex-shrink-0 rounded-full object-cover"
                            />
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span
                                        class="break-all text-[15px] font-semibold text-gray-900 dark:text-white"
                                    >
                                        @{{ single.username }}
                                    </span>
                                    <span :class="statusClass(single.status)">{{
                                        single.status
                                    }}</span>
                                </div>
                                <p class="truncate text-sm text-gray-500 dark:text-gray-400">
                                    {{ single.email }} ·
                                    {{ formatNumber(single.video_count) }} videos ·
                                    {{ formatNumber(single.comment_count) }} comments ·
                                    {{ formatNumber(single.followers) }} followers
                                </p>
                            </div>
                        </div>

                        <div
                            v-else
                            class="rounded-lg border border-gray-200 sm:max-h-48 sm:overflow-y-auto dark:border-gray-700"
                        >
                            <div
                                v-for="account in accounts"
                                :key="account.profile_id"
                                class="flex items-center gap-3 border-b border-gray-100 px-3.5 py-2.5 last:border-b-0 dark:border-gray-800"
                            >
                                <img
                                    :src="account.avatar"
                                    :alt="account.username"
                                    class="h-8 w-8 flex-shrink-0 rounded-full object-cover"
                                />
                                <div class="min-w-0 flex-1">
                                    <p
                                        class="break-all text-sm font-semibold text-gray-900 dark:text-white"
                                    >
                                        @{{ account.username }}
                                    </p>
                                    <p class="truncate text-xs text-gray-500 dark:text-gray-400">
                                        {{ account.email }}
                                    </p>
                                </div>
                                <p
                                    class="hidden font-mono text-xs text-gray-600 sm:block dark:text-gray-400"
                                >
                                    {{ account.register_ip || 'no IP recorded' }}
                                </p>
                            </div>
                        </div>

                        <div
                            v-if="skipped.length"
                            class="rounded-lg bg-gray-50 px-3 py-2 text-xs text-gray-600 dark:bg-gray-800/60 dark:text-gray-400"
                        >
                            Skipping {{ skipped.length }}:
                            {{
                                skipped
                                    .slice(0, 5)
                                    .map(
                                        (item) =>
                                            `@${item.username || item.profile_id} (${item.reason})`
                                    )
                                    .join(', ')
                            }}
                        </div>

                        <section class="space-y-2">
                            <h3
                                class="text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400"
                            >
                                1. Ban IP addresses
                            </h3>
                            <template v-if="isSingle">
                                <label
                                    v-for="row in singleIpRows"
                                    :key="row.key"
                                    :class="[
                                        'flex min-w-0 flex-col items-start gap-2 rounded-lg border border-gray-200 px-3 py-2.5 sm:flex-row sm:items-center sm:justify-between sm:gap-3 dark:border-gray-700',
                                        row.disabled ? 'opacity-60' : ''
                                    ]"
                                >
                                    <span class="flex min-w-0 items-start gap-2.5">
                                        <input
                                            :checked="options[row.key]"
                                            @change="setIpOption(row.key, $event.target.checked)"
                                            type="checkbox"
                                            class="mt-0.5 h-4 w-4 shrink-0 rounded border-gray-300"
                                            :disabled="row.disabled"
                                        />
                                        <span
                                            class="min-w-0 break-all font-mono text-sm text-gray-900 dark:text-white"
                                            >{{ row.ip || 'Not recorded' }}</span
                                        >
                                    </span>
                                    <span class="text-xs text-gray-500 dark:text-gray-400">{{
                                        row.label
                                    }}</span>
                                </label>
                            </template>
                            <div v-else class="grid gap-2 sm:grid-cols-2">
                                <label
                                    class="flex items-center gap-2.5 rounded-lg border border-gray-200 px-3 py-2.5 text-sm dark:border-gray-700"
                                >
                                    <input
                                        v-model="options.register_ip"
                                        type="checkbox"
                                        class="mt-0.5 h-4 w-4 shrink-0 rounded border-gray-300"
                                    />
                                    Register IPs
                                </label>
                                <label
                                    class="flex items-center gap-2.5 rounded-lg border border-gray-200 px-3 py-2.5 text-sm dark:border-gray-700"
                                >
                                    <input
                                        v-model="options.last_ip"
                                        type="checkbox"
                                        class="mt-0.5 h-4 w-4 shrink-0 rounded border-gray-300"
                                    />
                                    Last IPs
                                </label>
                            </div>
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                Blocks sign in and sign up. Addresses already covered by a rule are
                                skipped, and sign in is never blocked for an address an admin uses.
                            </p>
                        </section>

                        <section class="space-y-2">
                            <h3
                                class="text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400"
                            >
                                2. Ban email
                            </h3>
                            <div
                                class="grid gap-2 sm:grid-cols-3"
                                role="radiogroup"
                                aria-label="Email ban"
                            >
                                <label
                                    v-for="choice in emailChoices"
                                    :key="choice.value"
                                    :class="[
                                        'flex cursor-pointer flex-col gap-1 rounded-lg px-3 py-2.5',
                                        options.email === choice.value
                                            ? 'border-2 border-rose-500 bg-rose-50 dark:border-rose-400 dark:bg-rose-900/20'
                                            : 'border border-gray-200 dark:border-gray-700',
                                        choice.disabled ? 'cursor-not-allowed opacity-60' : ''
                                    ]"
                                >
                                    <span class="flex items-center gap-2">
                                        <input
                                            v-model="options.email"
                                            type="radio"
                                            name="ban-email"
                                            :value="choice.value"
                                            :disabled="choice.disabled"
                                        />
                                        <span
                                            class="text-sm font-semibold text-gray-900 dark:text-white"
                                        >
                                            {{ choice.label }}
                                        </span>
                                    </span>
                                    <span :class="['break-all text-xs', choice.tone]">{{
                                        choice.hint
                                    }}</span>
                                </label>
                            </div>
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                Whole domain is not available for common providers like gmail.com,
                                outlook.com and proton.me{{
                                    isSingle ? '' : ', those accounts get an exact address ban'
                                }}.
                            </p>
                        </section>

                        <section class="space-y-2">
                            <h3
                                class="text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400"
                            >
                                3. Ban username
                            </h3>
                            <label
                                :class="[
                                    'flex min-w-0 flex-col items-start gap-2 rounded-lg border border-gray-200 px-3 py-2.5 sm:flex-row sm:items-center sm:justify-between sm:gap-3 dark:border-gray-700',
                                    usernameDisabled ? 'opacity-60' : ''
                                ]"
                            >
                                <span class="flex min-w-0 items-start gap-2.5">
                                    <input
                                        v-model="options.username"
                                        type="checkbox"
                                        class="mt-0.5 h-4 w-4 shrink-0 rounded border-gray-300"
                                        :disabled="usernameDisabled"
                                    />
                                    <span
                                        class="min-w-0 break-all font-mono text-sm text-gray-900 dark:text-white"
                                    >
                                        {{ isSingle ? single.username : 'Their usernames' }}
                                    </span>
                                </span>
                                <span class="text-xs text-gray-500 dark:text-gray-400">{{
                                    usernameHint
                                }}</span>
                            </label>
                        </section>

                        <section
                            class="space-y-3 rounded-xl border border-rose-200 bg-rose-50 p-3.5 dark:border-rose-800 dark:bg-rose-900/20"
                        >
                            <h3
                                class="text-[11px] font-semibold uppercase tracking-wider text-rose-800 dark:text-rose-300"
                            >
                                4. Delete permanently
                            </h3>
                            <ul class="space-y-1.5">
                                <li
                                    v-for="line in deleteLines"
                                    :key="line"
                                    class="flex items-start gap-2 text-sm text-rose-900 dark:text-rose-200"
                                >
                                    <CheckIcon class="mt-0.5 h-4 w-4 flex-shrink-0" />
                                    <span class="min-w-0 break-words">{{ line }}</span>
                                </li>
                            </ul>
                            <div>
                                <label
                                    for="ban-note"
                                    class="mb-1 block text-xs font-semibold text-rose-900 dark:text-rose-200"
                                >
                                    Note on the rules <span class="font-normal">(optional)</span>
                                </label>
                                <input
                                    id="ban-note"
                                    v-model="options.note"
                                    type="text"
                                    maxlength="500"
                                    :placeholder="
                                        isSingle
                                            ? `Banned with @${single.username}`
                                            : 'Banned with @username'
                                    "
                                    class="w-full min-w-0 rounded-md border border-rose-300 bg-white px-3 py-2 text-base sm:text-sm dark:border-rose-700 dark:bg-gray-900 dark:text-white"
                                />
                            </div>
                            <div>
                                <label
                                    for="ban-confirm"
                                    class="mb-1 block text-xs font-semibold text-rose-900 dark:text-rose-200"
                                >
                                    Type DELETE to confirm
                                </label>
                                <input
                                    id="ban-confirm"
                                    v-model="confirmText"
                                    type="text"
                                    placeholder="DELETE"
                                    autocomplete="off"
                                    autocapitalize="characters"
                                    :spellcheck="false"
                                    class="w-full min-w-0 rounded-md border border-rose-300 bg-white px-3 py-2 font-mono text-base sm:text-sm dark:border-rose-700 dark:bg-gray-900 dark:text-white"
                                />
                            </div>
                        </section>
                    </fieldset>
                </div>

                <footer
                    class="ban-modal__footer space-y-3 border-t border-gray-200 px-4 py-3 sm:px-6 sm:py-4 dark:border-gray-700"
                >
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div
                            class="min-w-0 text-xs text-gray-500 dark:text-gray-400"
                            role="status"
                            aria-live="polite"
                        >
                            <span v-if="progress">{{ progress }}</span>
                            <span v-else-if="accounts.length">
                                Creates up to {{ ruleEstimate }}
                                {{ ruleEstimate === 1 ? 'rule' : 'rules' }} · deletes
                                {{ accounts.length }}
                                {{ accounts.length === 1 ? 'account' : 'accounts' }}
                            </span>
                        </div>
                        <div class="flex w-full shrink-0 gap-2 sm:w-auto">
                            <button
                                type="button"
                                :disabled="working"
                                class="inline-flex h-10 flex-1 items-center justify-center rounded-full border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gray-500 disabled:cursor-not-allowed disabled:opacity-50 sm:flex-none dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                                @click="requestClose"
                            >
                                Cancel
                            </button>
                            <button
                                type="button"
                                :disabled="!canSubmit"
                                class="inline-flex h-10 flex-1 items-center justify-center gap-2 whitespace-nowrap rounded-full bg-rose-600 px-4 text-sm font-semibold text-white transition hover:bg-rose-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-rose-500 disabled:cursor-not-allowed disabled:bg-rose-300 sm:flex-none sm:px-5 dark:disabled:bg-rose-900"
                                @click="submit"
                            >
                                <ArrowPathIcon
                                    v-if="working"
                                    class="h-4 w-4 shrink-0 animate-spin"
                                    aria-hidden="true"
                                />
                                <NoSymbolIcon v-else class="h-4 w-4 shrink-0" aria-hidden="true" />
                                Ban &amp; delete
                            </button>
                        </div>
                    </div>
                </footer>
            </section>
        </div>
    </Teleport>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { ArrowPathIcon, CheckIcon, NoSymbolIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import { accessRulesApi, accessRuleErrorMessage } from '@/services/adminApi'
import { useUtils } from '@/composables/useUtils'
import { useAlertModal } from '@/composables/useAlertModal.js'

const props = defineProps({
    modelValue: Boolean,
    profileIds: { type: Array, default: () => [] }
})

const emit = defineEmits(['update:modelValue', 'completed'])
const { formatNumber } = useUtils()
const { alertModal } = useAlertModal()

const CHUNK = 100
const FOCUSABLE = 'a[href], button, input:not([type="hidden"]), select, textarea, [tabindex]'

const defaultOptions = () => ({
    register_ip: true,
    last_ip: true,
    email: 'exact',
    username: true,
    note: ''
})

const dialog = ref(null)
const scrollBody = ref(null)
const errorMessage = ref(null)
const viewportStyle = ref({})
const backdropPointerDown = ref(false)
const loading = ref(false)
const loadError = ref('')
const submitError = ref('')
const accounts = ref([])
const skipped = ref([])
const options = ref(defaultOptions())
const confirmText = ref('')
const working = ref(false)
const progress = ref('')

let disposed = false
let previewRequest = 0
let previousFocus = null
let scrollLock = null
let viewportFrame = null
let viewport = null
let modalActive = false

const show = computed(() => props.modelValue)
const isSingle = computed(() => accounts.value.length === 1)
const single = computed(() => accounts.value[0] || {})
const title = computed(() =>
    isSingle.value ? 'Ban & delete account' : `Ban & delete ${accounts.value.length} accounts`
)

const toCount = (value) => {
    const count = Number(value)
    return Number.isFinite(count) && count > 0 ? count : 0
}

const singleIpRows = computed(() => {
    const account = single.value
    const sameIp = account.register_ip && account.register_ip === account.last_ip
    const rows = [
        {
            key: 'register_ip',
            ip: account.register_ip,
            blocked: account.register_ip_blocked,
            label: sameIp ? 'Register and last IP' : 'Register IP'
        }
    ]
    if (!sameIp) {
        rows.push({
            key: 'last_ip',
            ip: account.last_ip,
            blocked: account.last_ip_blocked,
            label: 'Last IP'
        })
    }
    return rows.map((row) => ({
        ...row,
        disabled: !row.ip || row.blocked,
        label: row.blocked ? `${row.label}, already blocked` : row.label
    }))
})

const emailChoices = computed(() => {
    if (!isSingle.value) {
        return [
            {
                value: 'exact',
                label: 'Exact addresses',
                hint: 'One rule per account',
                tone: 'text-gray-500'
            },
            {
                value: 'domain',
                label: 'Whole domains',
                hint: 'Blocks each email domain',
                tone: 'text-amber-700 dark:text-amber-400'
            },
            { value: 'none', label: "Don't ban", hint: 'Emails stay usable', tone: 'text-gray-500' }
        ]
    }

    const account = single.value
    let domainHint = account.email_domain || 'No email'
    let domainTone = 'text-gray-500'
    let domainDisabled = !account.email_domain

    if (account.domain_protected) {
        domainHint = `${account.email_domain} is a common provider`
        domainDisabled = true
    } else if (account.domain_blocked) {
        domainHint = `${account.email_domain} is already blocked`
        domainDisabled = true
    } else if (account.domain_accounts) {
        domainHint = `${account.email_domain} · ${account.domain_accounts} other ${account.domain_accounts === 1 ? 'account uses' : 'accounts use'} it`
        domainTone = 'text-amber-700 dark:text-amber-400'
    }

    return [
        {
            value: 'exact',
            label: 'Exact address',
            hint: account.email_blocked
                ? `${account.email}, already blocked`
                : account.email || 'No email',
            tone: 'text-gray-500',
            disabled: !account.email
        },
        {
            value: 'domain',
            label: 'Whole domain',
            hint: domainHint,
            tone: domainTone,
            disabled: domainDisabled
        },
        { value: 'none', label: "Don't ban", hint: 'Email stays usable', tone: 'text-gray-500' }
    ]
})

const usernameDisabled = computed(
    () => isSingle.value && (!single.value.username_bannable || single.value.username_blocked)
)

const usernameHint = computed(() => {
    if (!isSingle.value) return 'Saved before the names are released'
    if (!single.value.username_bannable) return 'Already released'
    if (single.value.username_blocked) return 'Already blocked'
    return 'Saved before the name is released'
})

const totals = computed(() =>
    accounts.value.reduce(
        (sum, account) => ({
            videos: sum.videos + toCount(account.video_count),
            comments: sum.comments + toCount(account.comment_count)
        }),
        { videos: 0, comments: 0 }
    )
)

const deleteLines = computed(() => [
    `Purges ${formatNumber(totals.value.videos)} ${totals.value.videos === 1 ? 'video' : 'videos'} and their media, only inside each account's own storage folder`,
    `Removes ${formatNumber(totals.value.comments)} ${totals.value.comments === 1 ? 'comment' : 'comments'}, keeping tombstones where others replied`,
    'Sends Delete(Person) to every known server inbox',
    'Writes an audit log entry listing every rule created'
])

const ruleEstimate = computed(() =>
    accounts.value.reduce((count, account) => {
        const ips = new Set()
        if (options.value.register_ip && account.register_ip && !account.register_ip_blocked) {
            ips.add(account.register_ip)
        }
        if (options.value.last_ip && account.last_ip && !account.last_ip_blocked) {
            ips.add(account.last_ip)
        }
        let total = count + ips.size
        if (account.email && options.value.email === 'exact' && !account.email_blocked) total++
        if (account.email && options.value.email === 'domain') {
            if (account.domain_protected) total += account.email_blocked ? 0 : 1
            else if (!account.domain_blocked) total++
        }
        if (options.value.username && account.username_bannable && !account.username_blocked)
            total++
        return total
    }, 0)
)

const canSubmit = computed(
    () =>
        show.value &&
        !loading.value &&
        !loadError.value &&
        !working.value &&
        accounts.value.length > 0 &&
        confirmText.value === 'DELETE'
)

const statusClass = (status) => [
    'rounded-full px-2 py-0.5 text-[11px] font-bold uppercase',
    status === 'suspended'
        ? 'bg-red-100 text-red-800 dark:bg-red-900/30 dark:text-red-300'
        : status === 'active'
          ? 'bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-300'
          : 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-300'
]

const escapeHtml = (value) =>
    String(value ?? '').replace(
        /[&<>"']/g,
        (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]
    )

const setIpOption = (key, checked) => {
    options.value[key] = checked

    if (
        isSingle.value &&
        single.value.register_ip &&
        single.value.register_ip === single.value.last_ip
    ) {
        options.value.register_ip = checked
        options.value.last_ip = checked
    }
}

const requestClose = () => {
    if (!working.value) emit('update:modelValue', false)
}

const onOverlayPointerDown = (event) => {
    backdropPointerDown.value = event.target === event.currentTarget
}

const onBackdropClick = () => {
    if (backdropPointerDown.value) requestClose()
    backdropPointerDown.value = false
}

const onDialogKeydown = (event) => {
    if (event.defaultPrevented || event.isComposing) return

    if (event.key === 'Escape') {
        event.preventDefault()
        event.stopPropagation()
        requestClose()
        return
    }

    if (event.key !== 'Tab' || !dialog.value) return

    const elements = [...dialog.value.querySelectorAll(FOCUSABLE)].filter(
        (element) =>
            element.tabIndex >= 0 &&
            !element.matches(':disabled') &&
            !element.closest('[inert]') &&
            element.getClientRects().length > 0 &&
            window.getComputedStyle(element).visibility !== 'hidden'
    )
    const first = elements[0]
    const last = elements[elements.length - 1]
    const active = document.activeElement

    if (!first) {
        event.preventDefault()
        dialog.value.focus({ preventScroll: true })
        return
    }

    if (event.shiftKey && (active === first || !elements.includes(active))) {
        event.preventDefault()
        last.focus()
    } else if (!event.shiftKey && (active === last || !elements.includes(active))) {
        event.preventDefault()
        first.focus()
    }
}

const saveStyles = (element, properties) =>
    properties.map((property) => ({
        property,
        value: element.style.getPropertyValue(property),
        priority: element.style.getPropertyPriority(property)
    }))

const restoreStyles = (element, styles) => {
    for (const { property, value, priority } of styles) {
        if (value) element.style.setProperty(property, value, priority)
        else element.style.removeProperty(property)
    }
}

const lockPageScroll = () => {
    if (scrollLock || window.getComputedStyle(document.body).position === 'fixed') return

    const body = document.body
    const root = document.documentElement
    const scrollbar = Math.max(0, window.innerWidth - root.clientWidth)
    const padding = parseFloat(window.getComputedStyle(body).paddingRight) || 0

    scrollLock = {
        x: window.scrollX,
        y: window.scrollY,
        body: saveStyles(body, [
            'position',
            'top',
            'left',
            'width',
            'overflow-x',
            'overflow-y',
            'padding-right'
        ]),
        root: saveStyles(root, ['overflow-x', 'overflow-y', 'scroll-behavior'])
    }

    body.style.setProperty('position', 'fixed')
    body.style.setProperty('top', `${-scrollLock.y}px`)
    body.style.setProperty('left', `${-scrollLock.x}px`)
    body.style.setProperty('width', '100%')
    body.style.setProperty('overflow-x', 'hidden')
    body.style.setProperty('overflow-y', 'hidden')
    root.style.setProperty('overflow-x', 'hidden')
    root.style.setProperty('overflow-y', 'hidden')

    if (scrollbar) body.style.setProperty('padding-right', `${padding + scrollbar}px`)
}

const unlockPageScroll = () => {
    if (!scrollLock) return

    const saved = scrollLock
    scrollLock = null
    restoreStyles(document.body, saved.body)
    restoreStyles(document.documentElement, saved.root)
    document.documentElement.style.setProperty('scroll-behavior', 'auto', 'important')
    window.scrollTo(saved.x, saved.y)
    restoreStyles(
        document.documentElement,
        saved.root.filter(({ property }) => property === 'scroll-behavior')
    )
}

const updateViewport = () => {
    if (!modalActive || (viewport && viewport.scale > 1.01)) return

    viewportStyle.value = {
        '--modal-viewport-height': `${viewport?.height || window.innerHeight}px`,
        '--modal-viewport-top': `${viewport?.offsetTop || 0}px`
    }
}

const scheduleViewportUpdate = () => {
    if (viewportFrame !== null) return

    viewportFrame = window.requestAnimationFrame(() => {
        viewportFrame = null
        updateViewport()
    })
}

const activateModal = async () => {
    if (modalActive || disposed) return

    modalActive = true
    previousFocus = document.activeElement
    lockPageScroll()
    viewport = window.visualViewport
    updateViewport()
    window.addEventListener('resize', scheduleViewportUpdate, { passive: true })
    viewport?.addEventListener('resize', scheduleViewportUpdate, { passive: true })
    viewport?.addEventListener('scroll', scheduleViewportUpdate, { passive: true })

    await nextTick()

    if (!disposed && show.value && modalActive) {
        dialog.value?.focus({ preventScroll: true })
        if (scrollBody.value) scrollBody.value.scrollTop = 0
    }
}

const deactivateModal = () => {
    if (!modalActive) return

    modalActive = false
    const active = document.activeElement
    const restoreFocus = active === document.body || dialog.value?.contains(active)

    window.removeEventListener('resize', scheduleViewportUpdate)
    viewport?.removeEventListener('resize', scheduleViewportUpdate)
    viewport?.removeEventListener('scroll', scheduleViewportUpdate)
    viewport = null

    if (viewportFrame !== null) {
        window.cancelAnimationFrame(viewportFrame)
        viewportFrame = null
    }

    unlockPageScroll()
    viewportStyle.value = {}
    backdropPointerDown.value = false

    if (restoreFocus && previousFocus?.isConnected) {
        previousFocus.focus?.({ preventScroll: true })
    }

    previousFocus = null
}

const resetForm = () => {
    accounts.value = []
    skipped.value = []
    options.value = defaultOptions()
    confirmText.value = ''
    loadError.value = ''
    submitError.value = ''
    progress.value = ''
    if (scrollBody.value) scrollBody.value.scrollTop = 0
}

const load = async (profileIds) => {
    const request = ++previewRequest
    loading.value = true
    loadError.value = ''

    try {
        if (!profileIds.length) return

        const response = await accessRulesApi.banPreview(profileIds.slice(0, CHUNK))
        if (disposed || request !== previewRequest || !show.value) return

        accounts.value = response.data || []
        skipped.value = response.skipped || []

        if (isSingle.value) {
            const account = single.value
            options.value.register_ip = Boolean(account.register_ip && !account.register_ip_blocked)
            options.value.last_ip = Boolean(account.last_ip && !account.last_ip_blocked)
            options.value.email = account.email ? 'exact' : 'none'
            options.value.username = Boolean(account.username_bannable && !account.username_blocked)

            if (account.register_ip && account.register_ip === account.last_ip) {
                options.value.last_ip = options.value.register_ip
            }
        }
    } catch (error) {
        if (!disposed && request === previewRequest && show.value) {
            loadError.value = accessRuleErrorMessage(error)
        }
    } finally {
        if (request === previewRequest) loading.value = false
    }
}

const submit = async () => {
    if (!canSubmit.value) return

    dialog.value?.focus({ preventScroll: true })
    working.value = true
    submitError.value = ''

    const ids = accounts.value.map((account) => account.profile_id)
    const payload = {
        register_ip: options.value.register_ip,
        last_ip: options.value.last_ip,
        email: options.value.email,
        username: options.value.username,
        note: options.value.note.trim() || null,
        confirm: confirmText.value
    }
    const result = { deleted: [], skipped: [], rules_created: 0 }

    try {
        for (let i = 0; i < ids.length; i += CHUNK) {
            const chunk = ids.slice(i, i + CHUNK)
            progress.value = `Working on ${Math.min(i + chunk.length, ids.length)} of ${ids.length}`
            const response = await accessRulesApi.banAndDelete({ profile_ids: chunk, ...payload })
            result.deleted.push(...(response.deleted || []))
            result.skipped.push(...(response.skipped || []))
            result.rules_created += toCount(response.rules_created)
        }
    } catch (error) {
        if (!disposed) {
            submitError.value = accessRuleErrorMessage(error)
            confirmText.value = ''
            if (result.deleted.length) emit('completed', result)
            nextTick(() => {
                if (disposed || !show.value) return
                if (scrollBody.value) scrollBody.value.scrollTop = 0
                errorMessage.value?.focus({ preventScroll: true })
            })
        }
        return
    } finally {
        working.value = false
        progress.value = ''
    }

    if (disposed) return

    emit('completed', result)
    emit('update:modelValue', false)
    await nextTick()

    const skippedText = result.skipped.length
        ? `<br/><br/>Skipped ${result.skipped.length}: ${result.skipped
              .slice(0, 5)
              .map(
                  (item) =>
                      `@${escapeHtml(item.username || item.profile_id)} (${escapeHtml(item.reason)})`
              )
              .join(', ')}`
        : ''

    alertModal(
        'Banned and deleted',
        `Deleted ${result.deleted.length} ${result.deleted.length === 1 ? 'account' : 'accounts'} and added ${result.rules_created} ${result.rules_created === 1 ? 'rule' : 'rules'}. Purging and federation continue in the background.${skippedText}`
    )
}

watch(
    [() => props.modelValue, () => props.profileIds.slice()],
    ([open, ids], [wasOpen, previousIds] = []) => {
        if (!open) {
            previewRequest++
            loading.value = false
            return
        }

        if (working.value) return

        const changed =
            !previousIds ||
            ids.length !== previousIds.length ||
            ids.some((id, index) => id !== previousIds[index])

        if (!wasOpen || changed) {
            resetForm()
            load(ids)
        }
    },
    { immediate: true }
)

onMounted(() => {
    watch(
        () => props.modelValue,
        (open) => {
            if (open) activateModal()
            else deactivateModal()
        },
        { immediate: true, flush: 'post' }
    )
})

onBeforeUnmount(() => {
    disposed = true
    previewRequest++
    deactivateModal()
})
</script>

<style scoped>
.ban-modal {
    --modal-viewport-height: 100vh;
    position: fixed;
    z-index: 50;
    top: var(--modal-viewport-top, 0px);
    right: 0;
    left: 0;
    display: flex;
    box-sizing: border-box;
    align-items: center;
    justify-content: center;
    height: var(--modal-viewport-height);
    overflow: hidden;
    padding-top: max(0.75rem, env(safe-area-inset-top, 0px));
    padding-right: max(0.75rem, env(safe-area-inset-right, 0px));
    padding-bottom: max(0.75rem, env(safe-area-inset-bottom, 0px));
    padding-left: max(0.75rem, env(safe-area-inset-left, 0px));
    background: rgb(0 0 0 / 0.6);
}

.ban-modal__panel {
    display: flex;
    min-width: 0;
    min-height: 0;
    width: 100%;
    max-width: 42rem;
    max-height: 100%;
    flex-direction: column;
    overflow: hidden;
}

.ban-modal__header,
.ban-modal__footer {
    flex: 0 0 auto;
}

.ban-modal__body {
    min-width: 0;
    min-height: 0;
    flex: 1 1 auto;
    overflow-x: hidden;
    overflow-y: auto;
    overscroll-behavior-y: contain;
    scroll-padding-block: 1rem;
    touch-action: pan-y pinch-zoom;
    -webkit-overflow-scrolling: touch;
}

@supports (height: 100dvh) {
    .ban-modal {
        --modal-viewport-height: 100dvh;
    }
}

@media (min-width: 640px) {
    .ban-modal {
        padding-top: max(1.5rem, env(safe-area-inset-top, 0px));
        padding-right: max(1.5rem, env(safe-area-inset-right, 0px));
        padding-bottom: max(1.5rem, env(safe-area-inset-bottom, 0px));
        padding-left: max(1.5rem, env(safe-area-inset-left, 0px));
    }
}
</style>
