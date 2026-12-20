import { afterEach, describe, expect, it, vi } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import { router } from '@inertiajs/vue3';
import OrganizedSurveysList from '../../resources/js/components/OrganizedSurveysList.vue';
import ProfilePendingSurveysSection from '../../resources/js/components/profile/ProfilePendingSurveysSection.vue';
import type { OrganizedSurvey } from '../../resources/js/types/Manage';

function survey(overrides: Partial<OrganizedSurvey>): OrganizedSurvey {
    return {
        id: 's-1',
        title: 'Valora la partida',
        subjectTitle: 'Partida de ejemplo',
        status: 'to_send',
        scheduledSendAt: null,
        closesAt: null,
        rejectionReason: null,
        responses: 0,
        audienceSize: 0,
        invited: null,
        respondUrl: null,
        qrUrl: null,
        qrPrintUrl: null,
        sendUrl: '/encuestas/s-1/enviar',
        sendOnEnd: false,
        sendDelayHours: 0,
        dismissUrl: '/encuestas/s-1/descartar',
        editUrl: '/encuestas/s-1/editar',
        resultsUrl: null,
        closeUrl: null,
        duplicateUrl: '/encuestas/s-1/duplicar',
        saveTemplateUrl: null,
        ...overrides,
    };
}

describe('OrganizedSurveysList', () => {
    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    function open(overrides: Partial<OrganizedSurvey> = {}): OrganizedSurvey {
        return survey({
            status: 'open',
            sendUrl: null,
            dismissUrl: null,
            responses: 1,
            audienceSize: 4,
            invited: 4,
            respondUrl: 'https://example.test/encuestas/s-1',
            qrUrl: 'https://example.test/encuestas/s-1/qr',
            qrPrintUrl: 'https://example.test/encuestas/s-1/qr/imprimir/a4',
            ...overrides,
        });
    }

    function stubClipboard(writeText: (text: string) => Promise<void>): void {
        vi.stubGlobal('navigator', { ...navigator, clipboard: { writeText } });
    }

    it('says the invited people were told, without naming a channel', () => {
        const wrapper = mount(OrganizedSurveysList, { props: { surveys: [open()] } });

        const line = wrapper.get('[data-testid="invited"]');
        expect(line.text()).toBe(
            'Se ha avisado a las 4 personas invitadas; cada una lo recibe según sus preferencias de avisos.'
        );
        expect(line.text()).not.toMatch(/correo|campana/i);
    });

    it('speaks of one person when only one was told', () => {
        const wrapper = mount(OrganizedSurveysList, {
            props: { surveys: [open({ invited: 1, audienceSize: 1 })] },
        });

        expect(wrapper.get('[data-testid="invited"]').text()).toBe(
            'Se ha avisado a la persona invitada; lo recibe según sus preferencias de avisos.'
        );
    });

    it('leaves the line out when the number is not certain or nobody was told', () => {
        const wrapper = mount(OrganizedSurveysList, {
            props: {
                surveys: [open({ id: 's-1', invited: null }), open({ id: 's-2', invited: 0 })],
            },
        });

        expect(wrapper.find('[data-testid="invited"]').exists()).toBe(false);
    });

    it('copies the address to answer, says so and explains who it works for', async () => {
        vi.useFakeTimers();
        const writeText = vi.fn((): Promise<void> => Promise.resolve());
        stubClipboard(writeText);
        const wrapper = mount(OrganizedSurveysList, { props: { surveys: [open()] } });

        const button = wrapper.get('[data-testid="copy-link"]');
        expect(button.element.tagName).toBe('BUTTON');
        expect(button.attributes('type')).toBe('button');
        expect(button.text()).toBe('Copiar enlace');
        const hint = wrapper.get(`#${button.attributes('aria-describedby') ?? 'missing'}`);
        expect(hint.text()).toContain('solo sirve a las personas invitadas que tienen cuenta');
        expect(hint.text()).toContain('quien no la tiene responde con el enlace de su correo');

        const status = wrapper.get('[data-testid="copy-status"]');
        expect(status.attributes('role')).toBe('status');
        expect(status.text()).toBe('');

        await button.trigger('click');
        await vi.dynamicImportSettled();

        expect(writeText).toHaveBeenCalledWith('https://example.test/encuestas/s-1');
        expect(button.text()).toBe('Copiado');
        expect(status.text()).toBe('Enlace para responder copiado.');

        await vi.advanceTimersByTimeAsync(4000);
        expect(button.text()).toBe('Copiar enlace');
        expect(status.text()).toBe('');
    });

    it('shows the address when the browser refuses to copy it', async () => {
        stubClipboard(() => Promise.reject(new Error('denied')));
        const wrapper = mount(OrganizedSurveysList, { props: { surveys: [open()] } });

        await wrapper.get('[data-testid="copy-link"]').trigger('click');
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(wrapper.get('[data-testid="copy-status"]').text()).toBe(
            'No se ha podido copiar. Este es el enlace: https://example.test/encuestas/s-1'
        );
        expect(wrapper.get('[data-testid="copy-link"]').text()).toBe('Copiar enlace');
    });

    function mountWithDialog(surveys: OrganizedSurvey[]): VueWrapper {
        // jsdom draws no modal: opening and closing only need to be called
        HTMLDialogElement.prototype.showModal ??= function (this: HTMLDialogElement): void {
            this.open = true;
        };
        HTMLDialogElement.prototype.close ??= function (this: HTMLDialogElement): void {
            this.open = false;
        };

        return mount(OrganizedSurveysList, {
            props: { surveys },
            global: { stubs: { teleport: true } },
        });
    }

    it('draws the QR code of an open survey only once asked', async () => {
        const wrapper = mountWithDialog([open()]);

        expect(wrapper.find('[data-testid="qr-image"]').exists()).toBe(false);

        await wrapper.get('[data-testid="show-qr"]').trigger('click');

        const image = wrapper.get('[data-testid="qr-image"]');
        expect(image.attributes('src')).toBe('https://example.test/encuestas/s-1/qr');
        expect(image.attributes('alt')).toBe(
            'Código QR que lleva a la encuesta «Valora la partida»'
        );
        expect(wrapper.get('[data-testid="qr-download"]').attributes('href')).toBe(
            'https://example.test/encuestas/s-1/qr?formato=png'
        );
        const print = wrapper.get('[data-testid="qr-print"]');
        expect(print.attributes('href')).toBe('https://example.test/encuestas/s-1/qr/imprimir/a4');
        expect(print.attributes('target')).toBe('_blank');
        expect(print.attributes('rel')).toBe('noopener');
        expect(print.text()).toBe('Imprimir');
        expect(wrapper.get('[data-testid="qr-dialog"]').text()).toContain(
            'https://example.test/encuestas/s-1'
        );
    });

    it('stops showing the code once the dialog closes', async () => {
        const wrapper = mountWithDialog([open()]);
        await wrapper.get('[data-testid="show-qr"]').trigger('click');

        await wrapper.get('[data-testid="qr-dialog"]').trigger('close');

        expect(wrapper.find('[data-testid="qr-image"]').exists()).toBe(false);
    });

    it('says so when the code cannot be drawn', async () => {
        const wrapper = mountWithDialog([open()]);
        await wrapper.get('[data-testid="show-qr"]').trigger('click');

        await wrapper.get('[data-testid="qr-image"]').trigger('error');

        expect(wrapper.get('[role="alert"]').text()).toBe(
            'No se ha podido dibujar el código QR. Cierra y vuelve a intentarlo en un momento.'
        );
    });

    it('offers no QR code for a survey that is not open', () => {
        const wrapper = mount(OrganizedSurveysList, { props: { surveys: [survey({})] } });

        expect(wrapper.find('[data-testid="show-qr"]').exists()).toBe(false);
    });

    it('offers no link for a survey that is not open', () => {
        const wrapper = mount(OrganizedSurveysList, {
            props: { surveys: [survey({ status: 'closed', sendUrl: null })] },
        });

        expect(wrapper.find('[data-testid="copy-link"]').exists()).toBe(false);
    });

    it('tells how a prepared survey goes out on the end, without sending it now', () => {
        const wrapper = mount(OrganizedSurveysList, {
            props: {
                surveys: [
                    survey({
                        id: 's-1',
                        status: 'prepared',
                        sendUrl: null,
                        sendOnEnd: true,
                        sendDelayHours: 12,
                    }),
                    survey({
                        id: 's-2',
                        status: 'prepared',
                        sendUrl: null,
                        sendOnEnd: true,
                        sendDelayHours: 0,
                    }),
                    survey({ id: 's-3', status: 'prepared', sendUrl: null, sendOnEnd: false }),
                ],
            },
        });

        expect(wrapper.text()).toContain('Preparada');
        expect(wrapper.text()).toContain('Se enviará sola 12 h después de que termine.');
        expect(wrapper.text()).toContain('Se enviará sola en cuanto termine.');
        expect(wrapper.text()).toContain(
            'Cuando termine te avisaremos para que la envíes con un clic.'
        );
        expect(wrapper.findAll('button').map((button) => button.text())).not.toContain('Enviar');
    });

    it('writes each status in the theme text over its status colour, readable in both themes', () => {
        const wrapper = mount(OrganizedSurveysList, {
            props: {
                surveys: [
                    survey({ id: 's-1', status: 'open', sendUrl: null }),
                    survey({ id: 's-2', status: 'pending_review', sendUrl: null }),
                    survey({ id: 's-3', status: 'rejected' }),
                ],
            },
        });

        const badges = wrapper.findAll('[data-testid="status"]');
        expect(badges).toHaveLength(3);
        for (const badge of badges) {
            expect(badge.classes()).toContain('text-base-primary');
        }
    });

    it('offers to send or not to send a survey waiting for the organizer', async () => {
        const wrapper = mount(OrganizedSurveysList, { props: { surveys: [survey({})] } });

        expect(wrapper.text()).toContain('Pendiente de enviar');
        expect(wrapper.text()).toContain('Partida de ejemplo');

        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Enviar')
            ?.trigger('click');

        expect(router.post).toHaveBeenCalledWith('/encuestas/s-1/enviar', {}, expect.any(Object));
    });

    it('asks before not sending it', async () => {
        vi.mocked(router.post).mockClear();
        const wrapper = mount(OrganizedSurveysList, {
            props: { surveys: [survey({})] },
            attachTo: document.body,
        });

        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'No enviar')
            ?.trigger('click');

        expect(router.post).not.toHaveBeenCalled();
        expect(document.body.textContent).toContain('¿No enviar esta encuesta?');
    });

    it('tells when a scheduled survey goes out and lets it go now', () => {
        const wrapper = mount(OrganizedSurveysList, {
            props: {
                surveys: [
                    survey({ status: 'scheduled', scheduledSendAt: '2030-01-06T08:00:00+00:00' }),
                ],
            },
        });

        expect(wrapper.text()).toContain('Programada');
        expect(wrapper.text()).toContain('Se enviará el');
        expect(wrapper.text()).toContain('Enviar ahora');
    });

    it('shows the response rate of an open survey without sending actions', () => {
        const wrapper = mount(OrganizedSurveysList, {
            props: {
                surveys: [
                    survey({
                        status: 'open',
                        responses: 3,
                        audienceSize: 4,
                        sendUrl: null,
                        dismissUrl: null,
                    }),
                ],
            },
        });

        expect(wrapper.text()).toContain('3 de 4 han respondido');
        expect(wrapper.findAll('button').map((button) => button.text())).toEqual(['Duplicar']);
    });

    it('links to the results once the survey opened', () => {
        const wrapper = mount(OrganizedSurveysList, {
            props: {
                surveys: [
                    survey({
                        status: 'closed',
                        sendUrl: null,
                        dismissUrl: null,
                        editUrl: null,
                        resultsUrl: '/encuestas/gestionar/s-1/resultados',
                    }),
                    survey({ id: 's-2' }),
                ],
            },
        });

        const links = wrapper.findAll('a').filter((link) => link.text() === 'Resultados');
        expect(links).toHaveLength(1);
        expect(links[0]?.attributes('href')).toBe('/encuestas/gestionar/s-1/resultados');
    });

    it('shows why a survey was rejected', () => {
        const wrapper = mount(OrganizedSurveysList, {
            props: {
                surveys: [survey({ status: 'rejected', rejectionReason: 'Falta una pregunta' })],
            },
        });

        expect(wrapper.text()).toContain('Rechazada');
        expect(wrapper.text()).toContain('Motivo del rechazo: Falta una pregunta');
    });

    it('lets the organizer send or discard a draft of their own', async () => {
        vi.mocked(router.post).mockClear();
        const wrapper = mount(OrganizedSurveysList, {
            props: { surveys: [survey({ status: 'draft' })] },
            attachTo: document.body,
        });

        expect(wrapper.text()).toContain('Borrador');
        expect(wrapper.text()).toContain('Aún no la has enviado.');
        expect(wrapper.text()).not.toContain('Puedes enviarla tal cual');

        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Descartar')
            ?.trigger('click');

        expect(router.post).not.toHaveBeenCalled();
        expect(document.body.textContent).toContain('¿Descartar este borrador?');
        wrapper.unmount();
    });

    it('closes an open survey once the organizer confirms', async () => {
        vi.mocked(router.post).mockClear();
        const wrapper = mount(OrganizedSurveysList, {
            props: {
                surveys: [
                    survey({
                        status: 'open',
                        sendUrl: null,
                        dismissUrl: null,
                        closeUrl: '/encuestas/s-1/cerrar',
                    }),
                ],
            },
            attachTo: document.body,
        });

        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Cerrar ahora')
            ?.trigger('click');

        expect(router.post).not.toHaveBeenCalled();
        expect(document.body.textContent).toContain('¿Cerrar esta encuesta?');

        const dialog = wrapper
            .findAllComponents({ name: 'ConfirmDialog' })
            .find((candidate) => candidate.props('title') === '¿Cerrar esta encuesta?');
        dialog?.vm.$emit('confirm');

        expect(router.post).toHaveBeenCalledWith('/encuestas/s-1/cerrar', {}, expect.any(Object));
        wrapper.unmount();
    });

    it('duplicates a survey with one click', async () => {
        vi.mocked(router.post).mockClear();
        const wrapper = mount(OrganizedSurveysList, {
            props: { surveys: [survey({ status: 'closed', sendUrl: null, dismissUrl: null })] },
        });

        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Duplicar')
            ?.trigger('click');

        expect(router.post).toHaveBeenCalledWith('/encuestas/s-1/duplicar', {}, expect.any(Object));
    });

    it('offers to keep a survey as a template only when it may', () => {
        const without = mount(OrganizedSurveysList, { props: { surveys: [survey({})] } });
        expect(without.text()).not.toContain('Guardar como plantilla');

        const allowed = mount(OrganizedSurveysList, {
            props: {
                surveys: [survey({ saveTemplateUrl: '/encuestas/s-1/guardar-como-plantilla' })],
            },
        });
        expect(allowed.text()).toContain('Guardar como plantilla');
    });

    it('keeps a survey as a template once the organizer confirms', async () => {
        vi.mocked(router.post).mockClear();
        const wrapper = mount(OrganizedSurveysList, {
            props: {
                surveys: [survey({ saveTemplateUrl: '/encuestas/s-1/guardar-como-plantilla' })],
            },
            attachTo: document.body,
        });

        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Guardar como plantilla')
            ?.trigger('click');

        expect(router.post).not.toHaveBeenCalled();
        expect(document.body.textContent).toContain('¿Guardar como plantilla?');

        const dialog = wrapper
            .findAllComponents({ name: 'ConfirmDialog' })
            .find((candidate) => candidate.props('title') === '¿Guardar como plantilla?');
        dialog?.vm.$emit('confirm');

        expect(router.post).toHaveBeenCalledWith(
            '/encuestas/s-1/guardar-como-plantilla',
            {},
            expect.any(Object)
        );
        wrapper.unmount();
    });

    it('leaves the subject out on its own page', () => {
        const wrapper = mount(OrganizedSurveysList, {
            props: { surveys: [survey({})], showSubject: false },
        });

        expect(wrapper.text()).not.toContain('Partida de ejemplo');
    });
});

describe('ProfilePendingSurveysSection with organized surveys', () => {
    it('lists what the person organizes above what they have to answer', () => {
        const wrapper = mount(ProfilePendingSurveysSection, {
            props: { profilePendingSurveys: [], profileOrganizedSurveys: [survey({})] },
        });

        const headings = wrapper.findAll('h2').map((heading) => heading.text());
        expect(headings).toEqual(['De lo que organizas', 'Encuestas pendientes']);
    });

    it('shows no organized block to someone who organizes nothing', () => {
        const wrapper = mount(ProfilePendingSurveysSection, {
            props: { profilePendingSurveys: [], profileOrganizedSurveys: [] },
        });

        expect(wrapper.text()).not.toContain('De lo que organizas');
    });
});
