<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import { t } from '../../Composables/useLang';

/**
 * Sem pristáva majiteľ firmy z e-mailu o žiadosti o prístup. Nie je
 * prihlásený; rozhodne až tlačidlom, nie samotným otvorením odkazu.
 */
const props = defineProps({
    organization: { type: String, required: true },
    ico: { type: String, default: null },
    product: { type: String, required: true },
    requester_name: { type: String, default: null },
    requester_email: { type: String, default: null },
    status: { type: String, required: true },
    action: { type: String, required: true },
});

const form = useForm({ decision: '' });

const decide = (decision) => {
    form.decision = decision;
    form.post(props.action);
};
</script>

<template>
    <Head :title="t('ui.link_request.title')" />

    <div class="flex min-h-screen items-center justify-center bg-slate-100 p-4">
        <div class="card w-full max-w-md p-8 text-center">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">{{ t('ui.link_request.title') }}</h1>

            <p class="mt-3 text-sm leading-relaxed text-slate-600">
                <strong class="text-slate-900">{{ organization }}</strong><template v-if="ico"> · {{ ico }}</template><br>
                {{ t('ui.link_request.product', { product }) }}<br>
                {{ t('ui.link_request.requester') }}
                <strong class="text-slate-900">{{ requester_name || requester_email || '—' }}</strong>
                <template v-if="requester_name && requester_email"> ({{ requester_email }})</template>
            </p>

            <template v-if="status === 'pending'">
                <p class="mt-4 text-sm text-slate-500">{{ t('ui.link_request.warning') }}</p>
                <div class="mt-6 flex justify-center gap-3">
                    <button type="button" class="btn-primary" :disabled="form.processing" @click="decide('approve')">
                        {{ t('ui.link_request.approve') }}
                    </button>
                    <button type="button" class="btn-secondary" :disabled="form.processing" @click="decide('reject')">
                        {{ t('ui.link_request.reject') }}
                    </button>
                </div>
            </template>

            <p v-else class="mt-6 text-sm font-medium text-slate-900" role="status">
                {{ t(`ui.link_request.${status}`) }}
            </p>
        </div>
    </div>
</template>
