<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseButton from '@/components/ui/BaseButton.vue';
import { LINK_ACTION_CLASS } from './styles';

/**
 * A survey's QR code, to show on the phone at the end of a game (surveys#175). The image is
 * asked for only while the dialog is open, so the list never loads one per open survey.
 */
const props = defineProps<{
    modelValue: boolean;
    title: string;
    /** The SVG of the code; `?formato=png` downloads it as PNG. */
    qrUrl: string;
    /** The address it carries, shown under it for whoever cannot scan. */
    respondUrl: string;
    /** A sheet to print the code, opened in a new tab. */
    printUrl: string;
}>();

const emit = defineEmits<{
    'update:modelValue': [value: boolean];
}>();

const { t } = useI18n();

const dialogRef = ref<HTMLDialogElement | null>(null);
const failed = ref(false);
const headingId = useId();

const pngUrl = computed(() => {
    const url = new URL(props.qrUrl, window.location.origin);
    url.searchParams.set('formato', 'png');

    return url.toString();
});

watch(
    () => props.modelValue,
    (isOpen) => {
        if (isOpen) {
            failed.value = false;
            dialogRef.value?.showModal();
        } else {
            dialogRef.value?.close();
        }
    }
);

function close(): void {
    emit('update:modelValue', false);
}

// Escape closes the native dialog by itself: follow it, so it opens again next time
function onClose(): void {
    if (props.modelValue) {
        close();
    }
}

function onBackdropClick(event: MouseEvent): void {
    if (event.target === dialogRef.value) {
        close();
    }
}
</script>

<template>
    <Teleport to="body">
        <dialog
            ref="dialogRef"
            :aria-labelledby="headingId"
            class="fixed inset-0 m-auto w-[calc(100%-2rem)] max-w-sm rounded-lg border-0 bg-transparent p-0 backdrop:bg-black/60"
            data-testid="qr-dialog"
            @close="onClose"
            @click="onBackdropClick"
        >
            <div class="rounded-lg bg-surface p-6 shadow-xl">
                <h3 :id="headingId" class="text-lg font-semibold text-base-primary">
                    {{ t('surveys.manage.qr_title') }}
                </h3>
                <p class="mt-1 text-sm break-words text-base-secondary">{{ props.title }}</p>
                <!-- Drawn dark on white with its own quiet zone, so phones read it in either theme -->
                <img
                    v-if="props.modelValue && !failed"
                    :src="props.qrUrl"
                    :alt="t('surveys.manage.qr_alt', { title: props.title })"
                    width="288"
                    height="288"
                    class="mx-auto mt-4 block aspect-square h-auto w-full max-w-72 rounded-md"
                    data-testid="qr-image"
                    @error="failed = true"
                />
                <p v-if="failed" role="alert" class="mt-4 text-sm text-error">
                    {{ t('surveys.manage.qr_error') }}
                </p>
                <p class="mt-4 text-sm text-base-secondary">{{ t('surveys.manage.qr_hint') }}</p>
                <p class="mt-1 text-sm break-all text-base-primary">{{ props.respondUrl }}</p>
                <div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <a
                        :href="props.printUrl"
                        target="_blank"
                        rel="noopener"
                        :class="LINK_ACTION_CLASS"
                        data-testid="qr-print"
                    >
                        {{ t('surveys.manage.qr_print') }}
                    </a>
                    <a :href="pngUrl" download :class="LINK_ACTION_CLASS" data-testid="qr-download">
                        {{ t('surveys.manage.qr_download') }}
                    </a>
                    <BaseButton size="sm" class="w-full sm:w-auto" @click="close">
                        {{ t('surveys.manage.qr_close') }}
                    </BaseButton>
                </div>
            </div>
        </dialog>
    </Teleport>
</template>
