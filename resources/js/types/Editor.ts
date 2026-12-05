import type { SurveyDefinition, SurveyKind } from './Respond';

/** Props of the organizer's editor (OrganizerSurveyEditorController::edit() and create()). */
export interface EditSurveyProps {
    survey: {
        /** Null while a new survey is written: nothing is saved until the first save. */
        id: string | null;
        kind: SurveyKind;
        title: string;
        description: string | null;
        anonymous: boolean;
        durationDays: number | null;
        /** Wall time in the display zone, as a datetime-local input takes it. */
        closesAt: string | null;
        reminderHoursBefore: number | null;
        liveResults: boolean;
        visibleToRespondents: boolean;
        /** Closing mails its organizers a summary of the results. */
        closingSummary: boolean;
        opened: boolean;
        pendingReview: boolean;
        rejectionReason: string | null;
        sendable: boolean;
    };
    definition: SurveyDefinition;
    subject: { title: string };
    /** Someone answered: only help texts and the closing date may change. */
    locked: boolean;
    /** Only while it is prepared for its subject's end: how it goes out then. */
    endSending: { sendOnEnd: boolean; sendDelayHours: number } | null;
    submitUrl: string;
    submitMethod: 'post' | 'put';
    backUrl: string;
    /** The saved survey as whoever answers will see it; null until a new one is first saved. */
    previewUrl: string | null;
}

/** How much of the content the editor lets change. */
export interface EditorLocks {
    /** Questions, options and sections stay as they are. */
    structure: boolean;
    /** Help texts too (while the survey waits for review). */
    help: boolean;
    /** One question, no sections or jumps: a poll or an availability survey. */
    poll: boolean;
    /** One availability question: its type and whether it is required are fixed. */
    availability: boolean;
}
