/**
 * Props of the survey response page (RespondController) and the shapes of a definition,
 * as SurveyDefinition::toArray() sends it.
 */
export type QuestionType =
    | 'short_text'
    | 'paragraph'
    | 'single_choice'
    | 'multiple_choice'
    | 'dropdown'
    | 'linear_scale'
    | 'star_rating'
    | 'date'
    | 'time'
    | 'grid'
    | 'ranking'
    | 'availability'
    | 'file';

/** What a file question takes (FileKind on the server). */
export type FileKind = 'image' | 'pdf';

export const FILE_KINDS: FileKind[] = ['image', 'pdf'];

/** Content types of each kind, as FileKind::contentTypes() on the server. */
export const FILE_CONTENT_TYPES: Record<FileKind, string[]> = {
    image: ['image/jpeg', 'image/png', 'image/webp'],
    pdf: ['application/pdf'],
};

export interface FileSettings {
    accept: FileKind[];
    max_mb: number;
}

export interface SurveyOption {
    id: string;
    label: string;
}

/**
 * A date an availability question proposes: a whole day (`date`) or a time slot (`starts_at`,
 * optional `ends_at`, instants in UTC), as stored; then as the site shows it: its day, start and
 * end (H:i, null for a whole day) and a label. The editor sends back only id, day, start and end.
 */
export interface SurveySlot {
    id: string;
    date: string | null;
    starts_at: string | null;
    ends_at: string | null;
    day: string;
    start: string | null;
    end: string | null;
    label: string;
}

/** What each person says about a slot, as AvailabilityAnswer on the server. */
export type AvailabilityAnswer = 'yes' | 'if_needed' | 'no';

export const AVAILABILITY_ANSWERS: AvailabilityAnswer[] = ['yes', 'if_needed', 'no'];

export interface SurveyQuestion {
    id: string;
    key: string | null;
    type: QuestionType;
    title: string;
    help: string | null;
    required: boolean;
    options: SurveyOption[];
    allow_other: boolean;
    scale: { min: number; max: number; min_label: string | null; max_label: string | null } | null;
    stars: number | null;
    grid: { rows: SurveyOption[]; columns: SurveyOption[] } | null;
    /** Where each option leads after the section: a later section's id or SUBMIT. */
    next_by_option: OptionJump[];
    /** Only on availability questions. */
    slots: SurveySlot[];
    /** In a quiz, the options that score; never sent to whoever answers. */
    correct_option_ids: string[];
    /** What a scored question gives, 1 to 100; null when it scores nothing. */
    points: number | null;
    /** Only on file questions. */
    file: FileSettings | null;
}

export interface OptionJump {
    option_id: string;
    next: string;
}

export interface SurveySection {
    id: string;
    title: string | null;
    description: string | null;
    /** Where to go after the section: null for the following one, a later section's id or SUBMIT. */
    next: string | null;
    questions: SurveyQuestion[];
}

/** A form that is a quiz (QuizSettings on the server). */
export interface QuizSettings {
    /** Whoever answers sees, on sending, what they got right. */
    show_correct_answers: boolean;
}

export interface SurveyDefinition {
    sections: SurveySection[];
    quiz: QuizSettings | null;
}

export type SurveyKind = 'form' | 'poll' | 'availability';

export type RespondState =
    'open' | 'answered' | 'closed' | 'paused' | 'not_invited' | 'verify_email';

export interface RespondSurvey {
    id: string;
    kind: SurveyKind;
    title: string;
    description: string | null;
    anonymous: boolean;
    closesAt: string | null;
}

/** What the survey is about, as it was when it opened. */
export interface RespondSubject {
    /** The kind of subject ("Mesa de juego"), or null once its module is gone. */
    typeLabel: string | null;
    title: string;
    startsAt: string | null;
    url: string | null;
}

export interface RespondProps {
    /** The survey as whoever answers will see it: nothing sent is kept. */
    preview?: boolean;
    state: RespondState;
    result: 'submitted' | 'link_sent' | null;
    survey?: RespondSurvey;
    /** Missing for a survey about nothing in particular. */
    subject?: RespondSubject;
    /** Only for whoever answers with an account: their pending surveys. */
    profileUrl?: string;
    definition?: SurveyDefinition;
    submitUrl?: string;
    /** While it can be answered: an opaque name for whoever answers, which keys their draft. */
    draftScope?: string;
    /** Only on the verified public link: where the address is sent to get a single-use link. */
    requestUrl?: string;
    /** Only when the survey shares its results with the people who answer, and they may be seen. */
    results?: RespondResults;
    /** Only right after sending a quiz: the score (QuizFeedbackPayload on the server). */
    quiz?: QuizFeedback;
}

/** What whoever sent a quiz sees once: their score and, if the quiz shows it, what they got right. */
export interface QuizFeedback {
    points: number;
    maxPoints: number;
    questions: QuizFeedbackQuestion[] | null;
}

export interface QuizFeedbackQuestion {
    id: string;
    title: string;
    correct: boolean;
    points: number;
    correctAnswers: string[];
}

/** One bar: an option (label null for "Other"), a scale value, a day or an hour. */
export interface ResultBucket {
    key: string;
    label: string | null;
    count: number;
    /** Names, only on named polls. */
    voters: string[];
}

export interface QuestionResult {
    id: string;
    title: string;
    type: QuestionType;
    answered: number;
    belowMinimum: boolean;
    /** Responses that reached it when sections were skipped, else null (see ResultsService). */
    reached: number | null;
    buckets: ResultBucket[];
    grid: {
        rows: SurveyOption[];
        columns: SurveyOption[];
        counts: Record<string, Record<string, number>>;
    } | null;
    mean: number | null;
    median: number | null;
    /** Only on rankings. */
    ranking: RankingResult | null;
    /** Only on availability questions. */
    availability: AvailabilityResult | null;
}

/** An availability question's results, the slots in the survey's order (see AvailabilityResultDTO). */
export interface AvailabilityResult {
    /** The date fixed once the survey closed, if any. */
    chosenSlotId: string | null;
    slots: AvailabilitySlotResult[];
}

export interface AvailabilitySlotResult {
    id: string;
    label: string;
    shortLabel: string;
    yes: number;
    ifNeeded: number;
    no: number;
    /** Among the most "yes" and, of those, the most "if needed". */
    best: boolean;
    /** Names, only on named surveys. */
    yesNames: string[];
    ifNeededNames: string[];
    noNames: string[];
}

/** A ranking's results, best option first (see RankingResultDTO). */
export interface RankingResult {
    /** Places to fill, one per option. */
    positions: number;
    options: {
        id: string;
        label: string;
        /** Borda points: as many as places for each first place, one fewer for each place below. */
        points: number;
        meanPosition: number | null;
        /** How often it got each place, the first place first. */
        places: number[];
    }[];
}

export interface RespondResults {
    responses: number;
    questions: QuestionResult[];
}

/** What one question holds while it is being answered. */
export interface AnswerDraft {
    text: string;
    choice: string;
    /** Ticked checkboxes, or the placed options of a ranking, best first. */
    choices: string[];
    other: string;
    number: number | null;
    /** A grid's column by row id, or an availability answer by slot id. */
    cells: Record<string, string>;
    /** The file chosen for a file question: never kept in the saved draft. */
    file: File | null;
}

/** Option id that stands for "Other", as Submission::OTHER on the server. */
export const OTHER = '__other__';

/** Jump target that ends the survey, as Section::SUBMIT on the server. */
export const SUBMIT = '__submit__';

/** A survey still to answer, as the profile's pending surveys tab gets it. */
export interface PendingSurvey {
    id: string;
    title: string;
    /** The kind of thing it is about ("Mesa"), null for general surveys. */
    subjectType: string | null;
    subjectTitle: string | null;
    closesAt: string | null;
    url: string;
}
