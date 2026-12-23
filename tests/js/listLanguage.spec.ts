import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { config, mount } from '@vue/test-utils';
import type { VNode } from 'vue';
import { createI18n } from 'vue-i18n';
import coreEn from '@/locales/en';
import QuizFeedback from '../../resources/js/components/respond/QuizFeedback.vue';
import moduleLocales from '../../resources/js/locales';
import Results from '../../resources/js/pages/Surveys/Manage/Results.vue';
import type { QuizFeedback as Feedback } from '../../resources/js/types/Respond';
import type { ManageResultsProps } from '../../resources/js/types/Results';

// The chart is not under test and brings its own library
vi.mock('../../resources/js/components/results/QuestionChart.vue', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        default: defineComponent({
            name: 'QuestionChart',
            setup() {
                return (): VNode => h('div');
            },
        }),
    };
});

const quizFeedback: Feedback = {
    points: 0,
    maxPoints: 3,
    questions: [
        {
            id: 'q-1',
            title: '¿Colores?',
            correct: false,
            points: 3,
            correctAnswers: ['Azul', 'Rojo'],
        },
    ],
};

const quizResults: ManageResultsProps = {
    survey: { id: 's-1', title: 'Cuestionario', anonymous: false, closed: false },
    subject: { title: 'Partida de ejemplo' },
    results: {
        visible: true,
        hiddenReason: null,
        responses: 1,
        audienceSize: 1,
        rate: null,
        questions: [
            {
                id: 'q-1',
                title: '¿Colores?',
                type: 'multiple_choice',
                answered: 1,
                belowMinimum: false,
                buckets: [
                    { key: 'a', label: 'Azul', count: 1, voters: [] },
                    { key: 'b', label: 'Rojo', count: 0, voters: [] },
                ],
                grid: null,
                mean: null,
                median: null,
                ranking: null,
                availability: null,
                reached: null,
                chartType: 'bar',
                chartTypes: ['bar'],
                texts: [],
                removed: 0,
                quiz: { correctOptionIds: ['a', 'b'], points: 3, correct: 1, rate: 1 },
                files: [],
            },
        ],
        quiz: null,
    },
    hiddenQuestions: [],
    settingsUrl: '/encuestas/gestionar/s-1/resultados',
    chooseDateUrl: null,
    backUrl: '/encuestas',
    questions: null,
};

describe('the lists of answers on a site in English', () => {
    const inSpanish = config.global.plugins;

    beforeEach(() => {
        config.global.plugins = [
            createI18n({
                legacy: false,
                locale: 'en',
                messages: { en: { ...coreEn, ...moduleLocales.en } },
            }),
        ];
    });

    afterEach(() => {
        config.global.plugins = inSpanish;
    });

    it('joins the right answers in English for whoever takes the quiz', () => {
        const wrapper = mount(QuizFeedback, { props: { quiz: quizFeedback, anonymous: false } });

        expect(wrapper.text()).toContain('Correct answers: Azul and Rojo');
    });

    it('joins them in English in the results too', () => {
        const wrapper = mount(Results, { props: quizResults });

        expect(wrapper.get('[data-testid="correct-answers"]').text()).toContain(
            'Correct answers: Azul and Rojo'
        );
    });
});
