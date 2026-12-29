<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PageHeader from '../../Components/PageHeader.vue';
import StatusBadge from '../../Components/StatusBadge.vue';
import Pagination from '../../Components/Pagination.vue';
import InputError from '../../Components/InputError.vue';
import Icon from '../../Components/Icon.vue';
import { locale, t } from '../../Composables/useLang';

const props = defineProps({
    conversations: { type: Object, required: true },
    filters: { type: Object, default: () => ({}) },
    products: { type: Array, default: () => [] },
    operators: { type: Array, default: () => [] },
    mailboxes: { type: Array, default: () => [] },
    statuses: { type: Array, default: () => [] },
    counts: { type: Object, default: () => ({}) },
    compose: { type: Object, default: null },
    spamRetentionDays: { type: Number, default: 30 },
});

const form = ref({ search: '', product: null, status: null, assignee: null, automatic: null, ...props.filters });

/* ---------- Nová správa (compose) ---------- */

const composeOpen = ref(Boolean(props.compose));
const composeForm = useForm({
    product_key: props.compose?.product ?? props.products[0]?.key ?? '',
    mailbox_id: null,
    organization_id: props.compose?.organization_id ?? null,
    to: props.compose?.email ?? '',
    to_name: props.compose?.name ?? '',
    subject: '',
    text: '',
    append_signature: true,
    attachments: [],
});

const composeMailboxes = computed(() => props.mailboxes.filter((m) => m.product_key === composeForm.product_key));
watch(() => composeForm.product_key, () => {
    composeForm.mailbox_id = null;
});

const onComposeFiles = (event) => {
    composeForm.attachments = [...(event.target.files ?? [])];
};

const sendCompose = () => composeForm.post('/inbox', {
    forceFormData: true,
    onSuccess: () => {
        composeOpen.value = false;
        composeForm.reset('to', 'to_name', 'subject', 'text', 'attachments', 'organization_id');
    },
});

// Vlákna len s automatickými mailmi (potvrdenie objednávky, kampaň) sú skryté.
const toggleAutomatic = (event) => {
    form.value.automatic = event.target.checked ? 1 : null;
    submit();
};
let timer = null;

// Hľadanie sa odosiela s oneskorením, filtre hneď.
watch(
    () => form.value.search,
    () => {
        clearTimeout(timer);
        timer = setTimeout(submit, 350);
    },
);

const submit = () => {
    const query = Object.fromEntries(Object.entries(form.value).filter(([, v]) => v !== '' && v != null));
    router.get('/inbox', query, { preserveState: true, preserveScroll: true, replace: true });
};

// Záložky sa správajú ako záložky – klik na aktívnu nič nezruší.
const setStatus = (status) => {
    if (form.value.status === status) return;
    form.value.status = status;
    submit();
};

const clearFilters = () => {
    const hadSearch = form.value.search !== '';
    form.value = { search: '', product: null, status: null, assignee: null, automatic: null };
    // Zmenu hľadania odošle watcher, inak treba odoslať hneď.
    if (!hadSearch) submit();
};

const hasFilters = computed(() => Object.values(form.value).some((v) => v !== '' && v != null));

const tabs = computed(() => [
    { value: null, label: t('messaging.inbox.all') },
    { value: 'mine', label: t('messaging.inbox.mine'), count: props.counts.mine },
    { value: 'active', label: t('messaging.inbox.active') },
    { value: 'unread', label: t('messaging.inbox.unread'), count: props.counts.unread },
    { value: 'unassigned', label: t('messaging.inbox.unassigned'), count: props.counts.unassigned },
    { value: 'spam', label: t('messaging.inbox.spam'), count: props.counts.spam, muted: true },
]);

// Hromadné označenie spamu – len všeobecné (nepriradené) konverzácie.
const inSpam = computed(() => form.value.status === 'spam');
const selected = ref([]);
watch(() => props.conversations, () => {
    selected.value = [];
});

const markSpam = () => router.post('/inbox/spam', { ids: selected.value }, { preserveScroll: true });

const emptySpam = () => {
    if (!confirm(t('messaging.inbox.empty_spam_confirm'))) return;
    router.delete('/inbox/spam', { preserveScroll: true });
};

// Dnes len čas, tento rok bez roka, staršie s celým rokom.
const when = (iso) => {
    if (!iso) return '';
    const date = new Date(iso);
    const now = new Date();
    const today = now.toDateString() === date.toDateString();
    const thisYear = now.getFullYear() === date.getFullYear();

    return new Intl.DateTimeFormat(locale(), today
        ? { hour: '2-digit', minute: '2-digit' }
        : { day: 'numeric', month: 'numeric', ...(thisYear ? {} : { year: 'numeric' }), hour: '2-digit', minute: '2-digit' }).format(date);
};

// Predmet „Re: Objednávka …“ len zopakuje názov veci – vtedy ho netreba.
const normalize = (text) => (text ?? '').replace(/^\s*((re|fw|fwd|aw|wg|odp|tr)\s*:\s*)+/i, '').trim().toLowerCase();
const showSubject = (c) => c.subject && (!c.assigned || !normalize(c.ref_label).includes(normalize(c.subject)));
</script>

<template>
    <Head :title="t('messaging.inbox.title')" />

    <PageHeader :title="t('messaging.inbox.title')" :subtitle="t('messaging.inbox.subtitle')">
        <template #action>
            <button type="button" class="btn-primary" @click="composeOpen = !composeOpen">
                <Icon name="plus" :size="16" />
                {{ t('messaging.inbox.compose') }}
            </button>
            <Link href="/inbox/templates" class="btn-secondary">
                <Icon name="bolt" :size="16" />
                {{ t('messaging.templates.nav') }}
            </Link>
            <Link href="/inbox/mailboxes" class="btn-secondary">
                <Icon name="mail" :size="16" />
                {{ t('messaging.inbox.mailboxes') }}
            </Link>
        </template>
    </PageHeader>

    <form v-if="composeOpen" class="card mb-5 space-y-4 p-5" @submit.prevent="sendCompose">
        <div class="flex items-center justify-between gap-3">
            <h2 class="font-semibold text-slate-900">{{ t('messaging.inbox.compose_title') }}</h2>
            <button type="button" class="text-slate-400 hover:text-slate-700" @click="composeOpen = false">
                <Icon name="close" :size="18" />
            </button>
        </div>
        <div class="grid gap-3 md:grid-cols-2">
            <div>
                <label for="cmp_product">{{ t('messaging.inbox.product') }}</label>
                <select id="cmp_product" v-model="composeForm.product_key" required>
                    <option v-for="p in products" :key="p.key" :value="p.key">{{ p.name }}</option>
                </select>
                <InputError :message="composeForm.errors.product_key" />
            </div>
            <div>
                <label for="cmp_mailbox">{{ t('messaging.inbox.mailbox') }}</label>
                <select id="cmp_mailbox" v-model="composeForm.mailbox_id">
                    <option :value="null">{{ t('messaging.mailboxes.default_badge') }}</option>
                    <option v-for="m in composeMailboxes" :key="m.id" :value="m.id">{{ m.label }}</option>
                </select>
                <InputError :message="composeForm.errors.mailbox_id" />
            </div>
            <div>
                <label for="cmp_to">{{ t('messaging.inbox.compose_to') }}</label>
                <input id="cmp_to" v-model="composeForm.to" type="email" required />
                <InputError :message="composeForm.errors.to" />
            </div>
            <div>
                <label for="cmp_to_name">{{ t('messaging.inbox.compose_to_name') }}</label>
                <input id="cmp_to_name" v-model="composeForm.to_name" type="text" />
            </div>
        </div>
        <div>
            <label for="cmp_subject">{{ t('messaging.inbox.reply_subject') }}</label>
            <input id="cmp_subject" v-model="composeForm.subject" type="text" required />
            <InputError :message="composeForm.errors.subject" />
        </div>
        <div>
            <label for="cmp_text">{{ t('messaging.inbox.reply_text') }}</label>
            <textarea id="cmp_text" v-model="composeForm.text" rows="5" required></textarea>
            <InputError :message="composeForm.errors.text" />
        </div>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-4 text-sm">
                <label class="mb-0 flex cursor-pointer items-center gap-1.5 font-normal text-slate-600 hover:text-slate-900">
                    <Icon name="paperclip" :size="15" />
                    {{ t('messaging.inbox.reply_attachments') }}
                    <input type="file" multiple class="hidden" @change="onComposeFiles" />
                </label>
                <span v-if="composeForm.attachments.length" class="text-xs text-slate-500">{{ composeForm.attachments.length }}×</span>
                <label class="mb-0 flex items-center gap-2 font-normal text-slate-600">
                    <input v-model="composeForm.append_signature" type="checkbox" />
                    {{ t('messaging.inbox.reply_append_signature') }}
                </label>
            </div>
            <button type="submit" class="btn-primary" :disabled="composeForm.processing">
                <Icon name="send" :size="16" />
                {{ t('messaging.inbox.compose_send') }}
            </button>
        </div>
    </form>

    <div class="card mb-5 p-4">
        <div class="mb-3 flex flex-wrap gap-2">
            <button
                v-for="tab in tabs"
                :key="tab.label"
                type="button"
                class="btn btn-sm"
                :class="form.status === tab.value
                    ? 'bg-brand-600 text-white'
                    : 'border border-slate-200 text-slate-700 hover:bg-slate-50'"
                :aria-pressed="form.status === tab.value"
                @click="setStatus(tab.value)"
            >
                {{ tab.label }}
                <span
                    v-if="tab.count"
                    class="rounded-full px-1.5 text-xs font-semibold"
                    :class="form.status === tab.value ? 'bg-white/25' : (tab.muted ? 'bg-slate-100 text-slate-600' : 'bg-amber-100 text-amber-800')"
                >{{ tab.count }}</span>
            </button>
        </div>

        <div class="grid gap-3 md:grid-cols-4">
            <div class="md:col-span-2">
                <input v-model="form.search" type="search" :placeholder="t('messaging.inbox.search_placeholder')" :aria-label="t('messaging.inbox.search_placeholder')" />
            </div>
            <select v-model="form.product" :aria-label="t('messaging.inbox.product')" @change="submit">
                <option :value="null">{{ t('messaging.inbox.all_products') }}</option>
                <option v-for="p in products" :key="p.key" :value="p.key">{{ p.name }}</option>
            </select>
            <select v-model="form.assignee" :aria-label="t('messaging.inbox.assignee')" @change="submit">
                <option :value="null">{{ t('messaging.inbox.assignee_all') }}</option>
                <option value="mine">{{ t('messaging.inbox.mine') }}</option>
                <option value="unassigned">{{ t('messaging.inbox.assignee_none') }}</option>
                <option v-for="op in operators" :key="op.id" :value="String(op.id)">{{ op.name }}</option>
            </select>
        </div>

        <label class="mt-3 flex items-center gap-2 text-sm text-slate-600">
            <input type="checkbox" :checked="!!form.automatic" @change="toggleAutomatic" />
            <span>{{ t('messaging.inbox.show_automatic') }}</span>
        </label>

        <p v-if="hasFilters" class="mt-3 flex items-center gap-3 text-sm text-slate-500">
            {{ t('messaging.inbox.found', { count: conversations.total }) }}
            <button type="button" class="link" @click="clearFilters">{{ t('messaging.inbox.clear_filters') }}</button>
        </p>
    </div>

    <div v-if="inSpam" class="mb-3 flex flex-wrap items-center justify-between gap-3 text-sm text-slate-500">
        <span>{{ t('messaging.inbox.spam_retention', { days: spamRetentionDays }) }}</span>
        <button v-if="conversations.data.length" type="button" class="btn-secondary btn-sm text-rose-700" @click="emptySpam">
            <Icon name="trash" :size="15" />
            {{ t('messaging.inbox.empty_spam') }}
        </button>
    </div>

    <div v-else-if="selected.length" class="mb-3 flex flex-wrap items-center gap-3">
        <button type="button" class="btn-primary btn-sm" @click="markSpam">
            <Icon name="ban" :size="15" />
            {{ t('messaging.inbox.spam_selected', { count: selected.length }) }}
        </button>
        <button type="button" class="link text-sm" @click="selected = []">{{ t('messaging.inbox.spam_cancel_selection') }}</button>
    </div>

    <div class="card overflow-hidden">
        <ul class="divide-y divide-slate-100">
            <li v-for="c in conversations.data" :key="c.id" class="flex items-stretch" :class="c.unread ? 'bg-amber-50/40' : ''">
                <label v-if="!inSpam" class="flex shrink-0 cursor-pointer items-start py-3.5 pl-4" :class="c.assigned ? 'invisible' : ''">
                    <input
                        v-model="selected"
                        type="checkbox"
                        :value="c.id"
                        :disabled="c.assigned"
                        class="mt-1"
                        :aria-label="t('messaging.inbox.spam_select')"
                    />
                </label>
                <Link
                    :href="`/inbox/${c.id}`"
                    class="flex min-w-0 flex-1 items-start gap-4 px-4 py-3.5 transition hover:bg-slate-50/70"
                >
                    <span
                        class="mt-1.5 h-2 w-2 shrink-0 rounded-full"
                        :class="c.unread ? 'bg-amber-500' : 'bg-transparent'"
                    ><span v-if="c.unread" class="sr-only">{{ t('messaging.inbox.unread') }}</span></span>

                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-baseline gap-x-2">
                            <span class="truncate text-sm text-slate-900" :class="c.unread ? 'font-semibold' : 'font-medium'">
                                {{ c.contact_name || c.contact_email }}
                            </span>
                            <span v-if="c.contact_name" class="truncate text-xs text-slate-400">{{ c.contact_email }}</span>
                        </div>
                        <div class="mt-0.5 truncate text-sm text-slate-600">
                            <span v-if="c.assigned" class="font-medium text-slate-700">{{ c.ref_label || `${c.ref_type}:${c.ref_id}` }}</span>
                            <span v-else class="rounded bg-rose-50 px-1.5 py-0.5 text-xs font-medium text-rose-700">
                                {{ t('messaging.inbox.unassigned_badge') }}
                            </span>
                            <span v-if="showSubject(c)" class="text-slate-500"> · {{ c.subject }}</span>
                        </div>
                        <div v-if="c.organization" class="mt-0.5 truncate text-xs text-slate-400">{{ c.organization }}</div>
                    </div>

                    <div class="flex shrink-0 flex-col items-end gap-1.5">
                        <time :datetime="c.last_message_at" class="text-xs text-slate-500">{{ when(c.last_message_at) }}</time>
                        <div class="flex items-center gap-1.5">
                            <span v-if="c.assigned_user" class="rounded-md bg-brand-50 px-1.5 py-0.5 text-xs font-medium text-brand-700">{{ c.assigned_user }}</span>
                            <span class="rounded-md bg-slate-100 px-1.5 py-0.5 text-xs font-medium text-slate-600">{{ c.product }}</span>
                            <StatusBadge :status="c.status" :label="c.status_label" :tone="c.status_tone" />
                        </div>
                    </div>
                </Link>
            </li>
            <li v-if="conversations.data.length === 0" class="px-4 py-12 text-center text-sm text-slate-500">
                <span class="chip mx-auto mb-3 h-11 w-11 bg-slate-100 text-slate-400"><Icon name="inbox" :size="20" /></span>
                {{ hasFilters ? t('messaging.inbox.empty_filtered') : t('messaging.inbox.empty') }}
                <div v-if="hasFilters" class="mt-3">
                    <button type="button" class="btn-secondary btn-sm" @click="clearFilters">{{ t('messaging.inbox.clear_filters') }}</button>
                </div>
            </li>
        </ul>

        <Pagination :meta="conversations" :label="t('messaging.inbox.records')" />
    </div>
</template>
