/**
 * Shapes of the organizers' pages: OrganizedSurveysQueryInterface on the server.
 */
export type OrganizedSurveyStatus =
    | 'draft'
    | 'prepared'
    | 'to_send'
    | 'scheduled'
    | 'pending_review'
    | 'rejected'
    | 'open'
    | 'closed';

export interface OrganizedSurvey {
    id: string;
    title: string;
    subjectTitle: string | null;
    status: OrganizedSurveyStatus;
    scheduledSendAt: string | null;
    closesAt: string | null;
    rejectionReason: string | null;
    responses: number;
    audienceSize: number;
    /**
     * While open, how many of its audience were sent the invitation; null while that is not
     * certain (anybody still waiting for it), so no number is shown rather than a wrong one.
     */
    invited: number | null;
    /** While open, the absolute address to answer; it only works for the people invited. */
    respondUrl: string | null;
    /** While open, that address drawn as a QR code (SVG; `?formato=png` downloads a PNG). */
    qrUrl: string | null;
    /** While open, a sheet to print that code (A4; its toolbar switches to four A6). */
    qrPrintUrl: string | null;
    /** Only while it can still be sent (a draft, offered, scheduled or rejected). */
    sendUrl: string | null;
    /** Prepared before its subject ends: whether it goes out by itself then, and how much later. */
    sendOnEnd: boolean;
    sendDelayHours: number;
    /** Only while it never opened. */
    dismissUrl: string | null;
    /** Until it closes. */
    editUrl: string | null;
    /** Once it opened. */
    resultsUrl: string | null;
    /** Only while it is open. */
    closeUrl: string | null;
    /** A draft copy for the same subject, opened in the editor. */
    duplicateUrl: string;
    /** Only for whoever manages the site's templates. */
    saveTemplateUrl: string | null;
}

export interface ManageSubjectProps {
    subject: {
        title: string;
        typeLabel: string;
        url: string | null;
        status: 'active' | 'ended' | 'cancelled';
    };
    surveys: OrganizedSurvey[];
    /** While the subject's end survey can be prepared ahead. */
    prepareUrl: string | null;
    /** After the end, the templates it can be prepared from (the default one first); null before it. */
    prepareTemplates: EndSurveyChoiceOption[] | null;
    /** New surveys, polls and availability surveys of the organizer's own; null once the subject is cancelled. */
    createUrls: { form: string; poll: string; availability: string } | null;
    /** Which survey goes out when the subject ends; null when there is nothing to choose. */
    endChoice: EndSurveyChoice | null;
    /** The organizer's earlier surveys to copy here; null when there are none or it is cancelled. */
    copy: SurveyCopy | null;
}

export interface SurveyCopy {
    url: string;
    /** Each survey named with its subject. */
    surveys: EndSurveyChoiceOption[];
}

export interface EndSurveyChoiceOption {
    value: string;
    label: string;
}

export interface EndSurveyChoice {
    options: EndSurveyChoiceOption[];
    selected: string;
    /** The option that prepares a survey of the subject's own, from one of baseTemplates. */
    ownValue: string | null;
    baseTemplates: EndSurveyChoiceOption[];
    locked: boolean;
    lockedReason: string | null;
    editUrl: string | null;
    url: string;
}
