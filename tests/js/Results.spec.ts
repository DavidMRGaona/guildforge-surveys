import { describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import type { VNode } from 'vue';
import { router } from '@inertiajs/vue3';
import Results from '../../resources/js/pages/Surveys/Manage/Results.vue';
import type { ManageResultsProps, OrganizerQuestionResult } from '../../resources/js/types/Results';

vi.mock('../../resources/js/components/results/QuestionChart.vue', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        default: defineComponent({
            name: 'QuestionChart',
            props: {
                question: { type: Object, required: true },
                chartType: { type: String, required: true },
            },
            setup(props) {
                return (): VNode => h('div', { 'data-chart': props.chartType });
            },
        }),
    };
});

function question(
    id: string,
    overrides: Partial<OrganizerQuestionResult> = {}
): OrganizerQuestionResult {
    return {
        id,
        title: `Pregunta ${id}`,
        type: 'single_choice',
        answered: 2,
        belowMinimum: false,
        buckets: [],
        grid: null,
        mean: null,
        median: null,
        ranking: null,
        availability: null,
        reached: null,
        chartType: 'bar',
        chartTypes: ['bar', 'pie'],
        texts: [],
        removed: 0,
        quiz: null,
        files: [],
        ...overrides,
    };
}

function props(overrides: Partial<ManageResultsProps> = {}): ManageResultsProps {
    return {
        survey: { id: 's-1', title: 'Valora la partida', anonymous: false, closed: false },
        subject: { title: 'Partida de ejemplo' },
        results: {
            visible: true,
            hiddenReason: null,
            responses: 3,
            audienceSize: 4,
            rate: 0.75,
            questions: [
                question('q-1'),
                question('q-2', { type: 'paragraph', chartType: 'list', chartTypes: ['list'] }),
            ],
            quiz: null,
        },
        hiddenQuestions: [{ id: 'q-3', title: 'Comentarios privados' }],
        settingsUrl: '/encuestas/gestionar/s-1/resultados',
        chooseDateUrl: null,
        backUrl: '/encuestas/de/thing/thing-1',
        questions: null,
        ...overrides,
    };
}

const availability = {
    chosenSlotId: null,
    slots: [
        {
            id: 'd-1',
            label: 'sábado, 12 de enero de 2030',
            shortLabel: 'sáb 12 ene',
            yes: 2,
            ifNeeded: 1,
            no: 0,
            best: true,
            yesNames: ['Persona A', 'Persona B'],
            ifNeededNames: ['Persona C'],
            noNames: [],
        },
        {
            id: 'd-2',
            label: 'domingo, 13 de enero de 2030, de 10:00 a 14:00',
            shortLabel: 'dom 13 ene · 10:00–14:00',
            yes: 1,
            ifNeeded: 0,
            no: 2,
            best: false,
            yesNames: [],
            ifNeededNames: [],
            noNames: [],
        },
    ],
};

describe('Results', () => {
    it('fixes the date of a closed availability survey once the consequence is ticked', async () => {
        vi.mocked(router.post).mockClear();
        const wrapper = mount(Results, {
            props: props({
                survey: { id: 's-1', title: '¿Qué día?', anonymous: false, closed: true },
                results: {
                    visible: true,
                    hiddenReason: null,
                    responses: 3,
                    audienceSize: 4,
                    rate: 0.75,
                    questions: [
                        question('q-1', {
                            type: 'availability',
                            availability,
                            chartType: 'stacked_bar',
                            chartTypes: ['stacked_bar'],
                        }),
                    ],
                    quiz: null,
                },
                chooseDateUrl: '/encuestas/gestionar/s-1/fecha',
            }),
        });

        // The slots instead of a chart
        expect(wrapper.findAll('[data-chart]')).toHaveLength(0);
        expect(wrapper.find('[data-slot="d-1"]').exists()).toBe(true);
        const card = wrapper.get('[data-testid="choose-date"]');
        const button = card.findAll('button').find((found) => found.text() === 'Fijar y avisar');
        expect(button?.attributes('disabled')).toBeDefined();

        await card.get('#choose-date-confirm').setValue(true);
        await button?.trigger('click');

        // The best date comes chosen
        expect(router.post).toHaveBeenCalledWith(
            '/encuestas/gestionar/s-1/fecha',
            { slot_id: 'd-1', confirmed: true },
            expect.any(Object)
        );
    });

    it('offers no date to fix without the address to fix it', () => {
        const wrapper = mount(Results, { props: props() });

        expect(wrapper.find('[data-testid="choose-date"]').exists()).toBe(false);
    });

    it('shows the participation and a chart per question', () => {
        const wrapper = mount(Results, { props: props() });

        expect(wrapper.get('[data-testid="responses"]').text()).toBe('3 de 4');
        expect(wrapper.get('[data-testid="rate"]').text()).toContain('75');
        expect(wrapper.findAll('[data-chart]')).toHaveLength(2);
        // Only questions with more than one chart offer the choice
        expect(wrapper.findAll('input[type="radio"]')).toHaveLength(2);
    });

    it('says how many reached a question some sections skipped', () => {
        const wrapper = mount(Results, {
            props: props({
                results: {
                    ...props().results,
                    questions: [question('q-1'), question('q-2', { reached: 2 })],
                    quiz: null,
                },
            }),
        });

        expect(wrapper.text()).toContain('La vieron 2 de 3');
        expect(wrapper.text().match(/La vieron/g)).toHaveLength(1);
    });

    it('offers the chart types as one segmented choice, still radio buttons underneath', () => {
        const wrapper = mount(Results, { props: props() });

        const group = wrapper.get('[data-question="q-1"] fieldset');
        const radios = group.findAll('input[type="radio"]');
        expect(radios).toHaveLength(2);
        for (const radio of radios) {
            expect(radio.classes()).toContain('sr-only');
            // The chosen segment inverts the theme colours: a lighter grey would not tell it apart
            expect(
                radio.element.nextElementSibling?.classList.contains('peer-checked:bg-base-primary')
            ).toBe(true);
        }
    });

    it('marks a question to leave out without fading its text', async () => {
        const wrapper = mount(Results, { props: props() });

        await wrapper.get('#hide-q-1').setValue(true);

        const article = wrapper.get('[data-question="q-1"]');
        expect(article.classes()).not.toContain('opacity-60');
        expect(article.get('[data-testid="left-out"]').text()).not.toBe('');
    });

    it('leads with the way back to the surveys, the subject and the title', () => {
        const wrapper = mount(Results, { props: props() });

        const header = wrapper.get('header');
        expect(header.find('a').attributes('href')).toBe('/encuestas/de/thing/thing-1');
        expect(header.text()).toContain('Partida de ejemplo');
        expect(header.get('h1').text()).toContain('Valora la partida');
    });

    it('saves the chosen charts and the questions left out', async () => {
        const wrapper = mount(Results, { props: props() });

        await wrapper.get('input[name="chart-q-1"][value="pie"]').setValue(true);
        expect(wrapper.get('[data-question="q-1"] [data-chart]').attributes('data-chart')).toBe(
            'pie'
        );

        await wrapper.get('#hide-q-2').trigger('change');
        await wrapper.get('#hidden-q-3').trigger('change');
        await wrapper
            .findAll('button')
            .find((button) => button.text().startsWith('Guardar'))
            ?.trigger('click');

        expect(router.put).toHaveBeenCalledWith(
            '/encuestas/gestionar/s-1/resultados',
            { chart_types: { 'q-1': 'pie', 'q-2': 'list' }, hidden_question_ids: ['q-2'] },
            expect.any(Object)
        );
    });

    it('explains why an anonymous survey shows nothing yet', () => {
        const wrapper = mount(Results, {
            props: props({
                survey: { id: 's-1', title: 'Valora la partida', anonymous: true, closed: false },
                results: {
                    visible: false,
                    hiddenReason: 'not_closed',
                    responses: 3,
                    audienceSize: 4,
                    rate: 0.75,
                    questions: [],
                    quiz: null,
                },
            }),
        });

        expect(wrapper.get('[data-testid="hidden-notice"]').text()).toContain('cuando cierre');
        expect(wrapper.find('[data-chart]').exists()).toBe(false);
    });

    it('shows the questions sent, read only, while the results wait', () => {
        const wrapper = mount(Results, {
            props: props({
                survey: { id: 's-1', title: 'Valora la partida', anonymous: true, closed: false },
                results: {
                    visible: false,
                    hiddenReason: 'not_closed',
                    responses: 3,
                    audienceSize: 4,
                    rate: 0.75,
                    questions: [],
                    quiz: null,
                },
                hiddenQuestions: [],
                questions: [
                    {
                        id: 'q-1',
                        title: '¿Repetirías?',
                        help: 'Piensa en la partida entera',
                        type: 'single_choice',
                        required: true,
                        options: ['Sí', 'No'],
                        allowOther: true,
                        rows: [],
                        columns: [],
                        scale: null,
                        stars: null,
                    },
                    {
                        id: 'q-2',
                        title: '¿Qué tal cada parte?',
                        help: null,
                        type: 'grid',
                        required: false,
                        options: [],
                        allowOther: false,
                        rows: ['Ambiente', 'Ritmo'],
                        columns: ['Mal', 'Bien'],
                        scale: null,
                        stars: null,
                    },
                    {
                        id: 'q-3',
                        title: '¿Cuánto te divertiste?',
                        help: null,
                        type: 'linear_scale',
                        required: true,
                        options: [],
                        allowOther: false,
                        rows: [],
                        columns: [],
                        scale: { min: 1, max: 5, minLabel: 'Nada', maxLabel: 'Mucho' },
                        stars: null,
                    },
                    {
                        id: 'q-4',
                        title: '¿Cuánto repetirías?',
                        help: null,
                        type: 'linear_scale',
                        required: false,
                        options: [],
                        allowOther: false,
                        rows: [],
                        columns: [],
                        scale: { min: 0, max: 10, minLabel: null, maxLabel: 'Seguro' },
                        stars: null,
                    },
                    {
                        id: 'q-5',
                        title: 'Del 1 al 3',
                        help: null,
                        type: 'linear_scale',
                        required: false,
                        options: [],
                        allowOther: false,
                        rows: [],
                        columns: [],
                        scale: { min: 1, max: 3, minLabel: null, maxLabel: null },
                        stars: null,
                    },
                ],
            }),
        });

        const sent = wrapper.get('[data-testid="sent-questions"]');
        expect(sent.get('h2').text()).toBe('Preguntas enviadas');
        const items = sent.findAll('li[data-question]');
        expect(items).toHaveLength(5);
        expect(items[0]?.get('h3').text()).toBe('¿Repetirías?');
        expect(items[0]?.text()).toContain('Opción única');
        expect(items[0]?.text()).toContain('Obligatoria');
        expect(items[0]?.text()).toContain('Piensa en la partida entera');
        expect(items[0]?.findAll('ul li').map((item) => item.text())).toEqual(['Sí', 'No', 'Otra']);
        expect(items[1]?.text()).toContain('Ambiente');
        expect(items[1]?.text()).toContain('Bien');
        expect(items[2]?.text()).toContain('De 1 (Nada) a 5 (Mucho)');
        // A single end label still shows, next to its own end
        expect(items[3]?.text()).toContain('De 0 a 10 (Seguro)');
        expect(items[4]?.text()).toContain('De 1 a 3');
        // Read only: nothing to answer and no setting of the results
        expect(sent.find('input').exists()).toBe(false);
        expect(sent.find('button').exists()).toBe(false);
        expect(wrapper.find('[data-chart]').exists()).toBe(false);
    });

    it('shows no separate questions while the results are on show', () => {
        const wrapper = mount(Results, { props: props() });

        expect(wrapper.find('[data-testid="sent-questions"]').exists()).toBe(false);
    });

    it('lists the files sent, images with a preview, and never offers to leave them out', () => {
        const photo = {
            id: 'f-1',
            name: 'miniatura.jpg',
            contentType: 'image/jpeg',
            size: 2_400_000,
            url: '/encuestas/archivos/f-1?signature=a',
            previewUrl: '/encuestas/archivos/f-1?inline=1&signature=b',
        };
        const list = {
            id: 'f-2',
            name: 'lista.pdf',
            contentType: 'application/pdf',
            size: 300,
            url: '/encuestas/archivos/f-2?signature=c',
            previewUrl: null,
        };
        const wrapper = mount(Results, {
            props: props({
                results: {
                    ...props().results,
                    questions: [
                        question('q-file', {
                            type: 'file',
                            chartType: 'list',
                            chartTypes: ['list'],
                            files: [photo, list],
                        }),
                    ],
                },
            }),
        });
        const article = wrapper.get('[data-question="q-file"]');
        const files = article.findAll('[data-testid="answer-file"]');

        expect(article.find('[data-chart]').exists()).toBe(false);
        expect(article.find('#hide-q-file').exists()).toBe(false);
        expect(article.text()).toContain('Nunca se muestran a quien responde');
        expect(files).toHaveLength(2);
        expect(files[0]?.get('img').attributes('src')).toBe(photo.previewUrl);
        expect(files[0]?.get('a[download]').attributes('href')).toBe(photo.url);
        expect(files[0]?.text()).toContain('miniatura.jpg');
        expect(files[0]?.text()).toContain('2,3 MB');
        expect(files[1]?.find('img').exists()).toBe(false);
        expect(files[1]?.text()).toContain('1 KB');
    });

    it('says when a file question has nothing to show yet', () => {
        const fileQuestion = (
            overrides: Partial<OrganizerQuestionResult>
        ): OrganizerQuestionResult =>
            question('q-file', {
                type: 'file',
                chartType: 'list',
                chartTypes: ['list'],
                ...overrides,
            });
        const shown = (asked: OrganizerQuestionResult): string =>
            mount(Results, {
                props: props({ results: { ...props().results, questions: [asked] } }),
            })
                .get('[data-question="q-file"]')
                .text();

        expect(shown(fileQuestion({ answered: 0 }))).toContain(
            'Nadie ha enviado archivos todavía.'
        );
        expect(shown(fileQuestion({ belowMinimum: true }))).toContain(
            'Aún no hay respuestas suficientes'
        );
        const erased = shown(fileQuestion({ removed: 2 }));
        expect(erased).toContain('Se han borrado 2 archivos');
        expect(erased).not.toContain('Nadie ha enviado archivos todavía.');
    });

    it('shows a quiz with its mean, spread, leaderboard and how each question went', () => {
        const capital = question('q-1', {
            title: '¿Capital de Francia?',
            answered: 3,
            buckets: [
                { key: 'o-a', label: 'Lyon', count: 1, voters: [] },
                { key: 'o-b', label: 'París', count: 2, voters: [] },
            ],
            quiz: { correctOptionIds: ['o-b'], points: 2, correct: 2, rate: 0.6667 },
        });
        const wrapper = mount(Results, {
            props: props({
                results: {
                    visible: true,
                    hiddenReason: null,
                    responses: 3,
                    audienceSize: 3,
                    rate: 1,
                    questions: [capital, question('q-2')],
                    quiz: {
                        maxPoints: 5,
                        mean: 2.33,
                        belowMinimum: false,
                        distribution: [
                            { points: 0, responses: 1 },
                            { points: 2, responses: 1 },
                            { points: 5, responses: 1 },
                        ],
                        leaderboard: [
                            { name: 'Persona A', points: 5, rank: 1 },
                            { name: 'Persona B', points: 2, rank: 2 },
                            { name: 'Persona C', points: 0, rank: 3 },
                        ],
                    },
                },
            }),
        });

        const quiz = wrapper.get('[data-testid="quiz-results"]');
        expect(quiz.text()).toContain('Nota media: 2,33 de 5 puntos');
        expect(quiz.findAll('li')).toHaveLength(3);
        expect(quiz.findAll('tbody tr').map((row) => row.text())).toEqual([
            '1.ºPersona A5 puntos',
            '2.ºPersona B2 puntos',
            '3.ºPersona C0 puntos',
        ]);
        const first = wrapper.get('[data-question="q-1"]');
        expect(first.text().replace(/\s+/g, ' ')).toContain('2 puntos · Acierto: 67 % (2 de 3)');
        expect(first.get('[data-testid="correct-answers"]').text()).toBe(
            'Respuesta correcta: París'
        );
        expect(
            wrapper.get('[data-question="q-2"]').find('[data-testid="correct-answers"]').exists()
        ).toBe(false);
    });

    it('shows no score of an anonymous quiz while a scored question is below the minimum', () => {
        const wrapper = mount(Results, {
            props: props({
                survey: { id: 's-1', title: 'Cuestionario', anonymous: true, closed: true },
                results: {
                    visible: true,
                    hiddenReason: null,
                    responses: 3,
                    audienceSize: 3,
                    rate: 1,
                    questions: [question('q-1')],
                    quiz: {
                        maxPoints: 5,
                        mean: null,
                        belowMinimum: true,
                        distribution: [],
                        leaderboard: null,
                    },
                },
            }),
        });

        const quiz = wrapper.get('[data-testid="quiz-results"]');
        expect(quiz.text()).toContain('pocas respuestas');
        expect(quiz.text()).not.toContain('Nota media');
        expect(quiz.find('table').exists()).toBe(false);
    });
});
