<script setup lang="ts">
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { FormCheckbox, FormSelect } from '@/components/form';
import BaseButton from '@/components/ui/BaseButton.vue';
import PageHeader from '../../../components/PageHeader.vue';
import AvailabilityResults from '../../../components/results/AvailabilityResults.vue';
import FileResults from '../../../components/results/FileResults.vue';
import QuestionChart from '../../../components/results/QuestionChart.vue';
import QuizResults from '../../../components/results/QuizResults.vue';
import { BADGE_CLASS, CARD_CLASS } from '../../../components/styles';
import type {
    ChartType,
    ManageResultsProps,
    OrganizerQuestionResult,
    SentQuestion,
} from '../../../types/Results';

const props = defineProps<ManageResultsProps>();

const { t, locale } = useI18n();

const chartTypes = ref<Record<string, ChartType>>(
    Object.fromEntries(props.results.questions.map((question) => [question.id, question.chartType]))
);
const hidden = ref<string[]>(props.hiddenQuestions.map((question) => question.id));
const saving = ref(false);

// The date of a closed availability survey: its slots, the best first chosen
const availability = computed(
    () => props.results.questions.find((question) => question.availability)?.availability ?? null
);
const slotOptions = computed(() =>
    (availability.value?.slots ?? []).map((slot) => ({
        value: slot.id,
        label: slot.label.charAt(0).toUpperCase() + slot.label.slice(1),
    }))
);
const chosenSlot = ref<string>(availability.value?.slots.find((slot) => slot.best)?.id ?? '');
const dateConfirmed = ref(false);
const choosingDate = ref(false);
const dateErrors = ref<Record<string, string>>({});

function chooseDate(): void {
    if (props.chooseDateUrl === null) {
        return;
    }
    router.post(
        props.chooseDateUrl,
        { slot_id: chosenSlot.value, confirmed: dateConfirmed.value },
        {
            preserveScroll: true,
            onStart: () => {
                choosingDate.value = true;
                dateErrors.value = {};
            },
            onError: (received: Record<string, string>) => {
                dateErrors.value = received;
            },
            onFinish: () => {
                choosingDate.value = false;
            },
        }
    );
}

const rate = computed(() =>
    props.results.rate === null
        ? null
        : new Intl.NumberFormat(locale.value, {
              style: 'percent',
              maximumFractionDigits: 0,
          }).format(props.results.rate)
);

const hiddenNotice = computed(() => {
    if (props.results.visible) {
        return null;
    }

    return props.results.hiddenReason === 'below_minimum'
        ? t('surveys.manage.results_below_minimum')
        : t('surveys.manage.results_not_closed');
});

function number(value: number | null): string {
    return value === null
        ? ''
        : new Intl.NumberFormat(locale.value, { maximumFractionDigits: 2 }).format(value);
}

function percent(value: number): string {
    return new Intl.NumberFormat(locale.value, {
        style: 'percent',
        maximumFractionDigits: 0,
    }).format(value);
}

const answers = computed(
    () => new Intl.ListFormat(locale.value, { style: 'long', type: 'conjunction' })
);

/** The labels of a scored question's correct options, in the order of its options. */
function correctAnswers(question: OrganizerQuestionResult): string[] {
    const ids = question.quiz?.correctOptionIds ?? [];

    return question.buckets
        .filter((bucket) => ids.includes(bucket.key))
        .map((bucket) => bucket.label ?? '');
}

/** The range a scale question asks for, each end with its label when it has one. */
function scaleText(scale: NonNullable<SentQuestion['scale']>): string {
    const end = (value: number, label: string | null): string =>
        label ? t('surveys.manage.sent_questions_scale_end', { value, label }) : String(value);

    return t('surveys.manage.sent_questions_scale', {
        min: end(scale.min, scale.minLabel),
        max: end(scale.max, scale.maxLabel),
    });
}

/** What a sent question offers to choose from, "Other" last when it takes one. */
function sentOptions(question: SentQuestion): string[] {
    return question.allowOther
        ? [...question.options, t('surveys.respond.other')]
        : question.options;
}

function isHidden(id: string): boolean {
    return hidden.value.includes(id);
}

function setHidden(id: string, value: boolean): void {
    hidden.value = value
        ? [...hidden.value.filter((other) => other !== id), id]
        : hidden.value.filter((other) => other !== id);
}

function save(): void {
    router.put(
        props.settingsUrl,
        { chart_types: chartTypes.value, hidden_question_ids: hidden.value },
        {
            preserveScroll: true,
            onStart: () => {
                saving.value = true;
            },
            onFinish: () => {
                saving.value = false;
            },
        }
    );
}
</script>

<template>
    <div class="mx-auto max-w-3xl space-y-6 px-4 py-8 sm:py-12">
        <PageHeader
            :title="t('surveys.manage.results_heading', { title: props.survey.title })"
            :eyebrow="props.subject.title"
            :back-url="props.backUrl"
            :back-label="t('surveys.manage.back_to_surveys')"
            guide="surveys.organizer-results"
        />

        <section
            :class="[CARD_CLASS, 'grid grid-cols-2 gap-4 p-4 sm:p-6']"
            :aria-label="t('surveys.manage.results_participation')"
        >
            <div>
                <p class="text-sm text-base-secondary">
                    {{ t('surveys.manage.results_responses') }}
                </p>
                <p
                    class="text-2xl font-semibold tabular-nums text-base-primary"
                    data-testid="responses"
                >
                    {{
                        t('surveys.manage.results_of_audience', {
                            responses: props.results.responses,
                            audience: props.results.audienceSize,
                        })
                    }}
                </p>
            </div>
            <div>
                <p class="text-sm text-base-secondary">{{ t('surveys.manage.results_rate') }}</p>
                <p class="text-2xl font-semibold tabular-nums text-base-primary" data-testid="rate">
                    {{ rate ?? '—' }}
                </p>
            </div>
            <p class="col-span-2 text-sm text-base-secondary">
                {{
                    props.survey.anonymous
                        ? t('surveys.manage.results_anonymous')
                        : t('surveys.manage.results_named')
                }}
            </p>
        </section>

        <section
            v-if="props.chooseDateUrl && availability"
            :class="[CARD_CLASS, 'space-y-4 p-4 sm:p-6']"
            aria-labelledby="choose-date-title"
            data-testid="choose-date"
        >
            <div class="space-y-1">
                <h2 id="choose-date-title" class="text-lg font-semibold text-base-primary">
                    {{ t('surveys.manage.choose_date_title') }}
                </h2>
                <p class="text-sm text-base-secondary">
                    {{ t('surveys.manage.choose_date_description') }}
                </p>
            </div>
            <div>
                <label for="choose-date-slot" class="block text-sm font-medium text-base-primary">
                    {{ t('surveys.manage.choose_date_slot') }}
                </label>
                <FormSelect
                    id="choose-date-slot"
                    v-model="chosenSlot"
                    class="mt-1"
                    :options="slotOptions"
                    :placeholder="t('surveys.manage.choose_date_placeholder')"
                    :error="dateErrors.slot_id ?? ''"
                />
            </div>
            <div>
                <FormCheckbox
                    id="choose-date-confirm"
                    v-model="dateConfirmed"
                    :label="t('surveys.manage.choose_date_confirm')"
                />
                <p v-if="dateErrors.confirmed" class="mt-1 text-sm text-error">
                    {{ dateErrors.confirmed }}
                </p>
            </div>
            <div class="flex justify-end">
                <BaseButton
                    class="w-full sm:w-auto"
                    :loading="choosingDate"
                    :disabled="!dateConfirmed || chosenSlot === '' || choosingDate"
                    @click="chooseDate"
                >
                    {{ t('surveys.manage.choose_date_submit') }}
                </BaseButton>
            </div>
        </section>

        <p
            v-if="hiddenNotice"
            class="rounded-lg bg-info-bg p-4 text-sm text-base-primary"
            data-testid="hidden-notice"
        >
            {{ hiddenNotice }}
        </p>

        <section
            v-if="props.questions"
            :class="[CARD_CLASS, 'space-y-4 p-4 sm:p-6']"
            aria-labelledby="sent-questions-title"
            data-testid="sent-questions"
        >
            <div class="space-y-1">
                <h2 id="sent-questions-title" class="text-lg font-semibold text-base-primary">
                    {{ t('surveys.manage.sent_questions_title') }}
                </h2>
                <p class="text-sm text-base-secondary">
                    {{ t('surveys.manage.sent_questions_hint') }}
                </p>
            </div>
            <ol class="divide-y divide-(--color-border)">
                <li
                    v-for="question in props.questions"
                    :key="question.id"
                    class="space-y-2 py-4 first:pt-0 last:pb-0"
                    :data-question="question.id"
                >
                    <h3 class="font-semibold break-words text-base-primary">
                        {{ question.title }}
                    </h3>
                    <p class="flex flex-wrap gap-2 text-sm text-base-secondary">
                        <span>{{ t(`surveys.editor.types.${question.type}`) }}</span>
                        <span
                            v-if="question.required"
                            :class="[BADGE_CLASS, 'bg-muted text-base-primary']"
                        >
                            {{ t('surveys.respond.required') }}
                        </span>
                    </p>
                    <p v-if="question.help" class="text-sm break-words text-base-secondary">
                        {{ question.help }}
                    </p>
                    <ul
                        v-if="sentOptions(question).length > 0"
                        class="list-disc space-y-1 ps-5 text-sm break-words text-base-primary"
                    >
                        <li v-for="(option, index) in sentOptions(question)" :key="index">
                            {{ option }}
                        </li>
                    </ul>
                    <dl
                        v-if="question.rows.length > 0"
                        class="grid gap-2 text-sm text-base-primary sm:grid-cols-2"
                    >
                        <div>
                            <dt class="font-medium text-base-secondary">
                                {{ t('surveys.editor.grid_rows') }}
                            </dt>
                            <dd class="break-words">{{ question.rows.join(' · ') }}</dd>
                        </div>
                        <div>
                            <dt class="font-medium text-base-secondary">
                                {{ t('surveys.editor.grid_columns') }}
                            </dt>
                            <dd class="break-words">{{ question.columns.join(' · ') }}</dd>
                        </div>
                    </dl>
                    <p v-if="question.scale" class="text-sm break-words text-base-primary">
                        {{ scaleText(question.scale) }}
                    </p>
                    <p v-if="question.stars" class="text-sm text-base-primary">
                        {{ t('surveys.manage.sent_questions_stars', { stars: question.stars }) }}
                    </p>
                </li>
            </ol>
        </section>

        <QuizResults
            v-if="props.results.visible && props.results.quiz"
            :quiz="props.results.quiz"
        />

        <article
            v-for="question in props.results.questions"
            :key="question.id"
            :class="[
                CARD_CLASS,
                'space-y-4 p-4 sm:p-6',
                { 'border-dashed': isHidden(question.id) },
            ]"
            :data-question="question.id"
        >
            <div>
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <h2 class="text-lg font-semibold break-words text-base-primary">
                        {{ question.title }}
                    </h2>
                    <span
                        v-if="isHidden(question.id)"
                        :class="[BADGE_CLASS, 'shrink-0 bg-muted text-base-primary']"
                        data-testid="left-out"
                    >
                        {{ t('surveys.manage.results_left_out') }}
                    </span>
                </div>
                <p class="mt-1 text-sm text-base-secondary">
                    {{
                        t(
                            'surveys.results.answered',
                            { count: question.answered },
                            question.answered
                        )
                    }}
                    <template v-if="question.reached !== null">
                        ·
                        {{
                            t('surveys.results.reached', {
                                reached: question.reached,
                                responses: results.responses,
                            })
                        }}
                    </template>
                    <template v-if="question.quiz && !question.belowMinimum">
                        ·
                        {{
                            t(
                                'surveys.results.quiz.question_points',
                                { points: question.quiz.points },
                                question.quiz.points
                            )
                        }}
                        <template v-if="question.quiz.rate !== null">
                            ·
                            {{
                                t('surveys.results.quiz.correct_rate', {
                                    rate: percent(question.quiz.rate),
                                    correct: question.quiz.correct,
                                    answered: question.answered,
                                })
                            }}
                        </template>
                    </template>
                    <template v-if="question.mean !== null && !question.belowMinimum">
                        ·
                        {{
                            t('surveys.results.mean_median', {
                                mean: number(question.mean),
                                median: number(question.median),
                            })
                        }}
                    </template>
                </p>
            </div>

            <!-- Files are never shown to whoever answers, so there is nothing to leave out -->
            <FileResults v-if="question.type === 'file'" :question="question" />
            <AvailabilityResults
                v-else-if="!isHidden(question.id) && question.availability"
                :availability="question.availability"
                :answered="question.answered"
            />
            <QuestionChart
                v-else-if="!isHidden(question.id)"
                :question="question"
                :chart-type="chartTypes[question.id] ?? question.chartType"
            />
            <p v-else class="text-sm text-base-secondary">
                {{ t('surveys.manage.results_will_hide') }}
            </p>
            <p
                v-if="question.quiz && !question.belowMinimum"
                class="text-sm font-medium text-base-primary"
                data-testid="correct-answers"
            >
                {{
                    t(
                        'surveys.results.quiz.correct_answer',
                        { answers: answers.format(correctAnswers(question)) },
                        question.quiz.correctOptionIds.length
                    )
                }}
            </p>

            <div
                v-if="question.type !== 'file'"
                class="flex flex-col max-sm:gap-3 border-t border-default pt-3 sm:flex-row sm:flex-wrap sm:items-center sm:gap-x-6 sm:gap-y-2"
            >
                <fieldset
                    v-if="question.chartTypes.length > 1"
                    class="flex flex-wrap items-center gap-x-3 gap-y-2"
                >
                    <legend class="sr-only">{{ t('surveys.manage.results_chart') }}</legend>
                    <span class="text-sm text-base-secondary" aria-hidden="true">
                        {{ t('surveys.manage.results_chart') }}
                    </span>
                    <div class="inline-flex rounded-lg bg-muted p-1">
                        <label v-for="type in question.chartTypes" :key="type" class="flex">
                            <input
                                v-model="chartTypes[question.id]"
                                type="radio"
                                :name="`chart-${question.id}`"
                                :value="type"
                                class="peer sr-only"
                            />
                            <span
                                class="inline-flex min-h-11 cursor-pointer items-center rounded-md px-3 text-sm font-medium text-(--color-text-secondary) transition-colors peer-checked:bg-base-primary peer-checked:text-base-inverted peer-focus-visible:ring-2 peer-focus-visible:ring-primary-500 peer-focus-visible:ring-offset-2 peer-focus-visible:ring-offset-muted hover:text-base-primary peer-checked:hover:text-base-inverted sm:min-h-9"
                            >
                                {{ t(`surveys.manage.chart_types.${type}`) }}
                            </span>
                        </label>
                    </div>
                </fieldset>
                <FormCheckbox
                    :id="`hide-${question.id}`"
                    :model-value="isHidden(question.id)"
                    :label="t('surveys.manage.results_hide')"
                    @update:model-value="setHidden(question.id, $event)"
                />
            </div>
        </article>

        <section
            v-if="props.hiddenQuestions.length > 0"
            :class="[CARD_CLASS, 'space-y-3 p-4 sm:p-6']"
        >
            <h2 class="text-lg font-semibold text-base-primary">
                {{ t('surveys.manage.results_hidden_title') }}
            </h2>
            <p class="text-sm text-base-secondary">{{ t('surveys.manage.results_hidden_hint') }}</p>
            <ul class="space-y-2">
                <li v-for="question in props.hiddenQuestions" :key="question.id">
                    <FormCheckbox
                        :id="`hidden-${question.id}`"
                        :model-value="isHidden(question.id)"
                        :label="question.title"
                        @update:model-value="setHidden(question.id, $event)"
                    />
                </li>
            </ul>
        </section>

        <div class="flex justify-end">
            <BaseButton class="w-full sm:w-auto" :loading="saving" :disabled="saving" @click="save">
                {{ t('surveys.manage.results_save') }}
            </BaseButton>
        </div>
    </div>
</template>
