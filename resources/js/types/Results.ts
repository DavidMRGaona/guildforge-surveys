import type { QuestionResult, QuestionType } from './Respond';

/** How a question's results draw: ChartType on the server. */
export type ChartType = 'bar' | 'pie' | 'stacked_bar' | 'list';

/** Why an anonymous survey's results are not shown yet: SurveyResultsDTO on the server. */
export type ResultsHiddenReason = 'not_closed' | 'below_minimum' | 'not_shared';

export interface OrganizerQuestionResult extends QuestionResult {
    chartType: ChartType;
    /** The charts this question can draw, the default first. */
    chartTypes: ChartType[];
    /** Free text and "Other" answers. */
    texts: string[];
    /** Texts or files erased with the data of whoever sent them; their answers still count. */
    removed: number;
    /** A scored question of a quiz. */
    quiz: QuestionQuizResult | null;
    /** Files sent to a file question; empty below the minimum. */
    files: OrganizerAnswerFile[];
}

/** A file sent as an answer, behind signed links that expire (ResultsPayload on the server). */
export interface OrganizerAnswerFile {
    id: string;
    name: string;
    contentType: string;
    size: number;
    /** Downloads it. */
    url: string;
    /** Opens an image in the browser; null for anything else. */
    previewUrl: string | null;
}

/** How a scored question went (QuizQuestionResultDTO on the server). */
export interface QuestionQuizResult {
    correctOptionIds: string[];
    points: number;
    /** Responses that got it right. */
    correct: number;
    /** Correct over answered, 0 to 1; null while nobody answered. */
    rate: number | null;
}

/** A quiz's scores (QuizResultDTO on the server). */
export interface QuizResults {
    maxPoints: number;
    mean: number | null;
    /** How many responses got each score, lowest first. */
    distribution: { points: number; responses: number }[];
    /** Only on named surveys, highest first; people on the same score share their place. */
    leaderboard: { name: string; points: number; rank: number }[] | null;
    /** An anonymous quiz with a scored question below the minimum shows no score. */
    belowMinimum: boolean;
}

export interface OrganizerResults {
    visible: boolean;
    hiddenReason: ResultsHiddenReason | null;
    responses: number;
    audienceSize: number;
    /** Responses over audience, 0 to 1; null without audience. */
    rate: number | null;
    questions: OrganizerQuestionResult[];
    quiz: QuizResults | null;
}

/**
 * A question as sent, for its organizer to read while the results are hidden (QuestionsPayload
 * on the server): built from the survey alone, it carries no answer and no count.
 */
export interface SentQuestion {
    id: string;
    title: string;
    help: string | null;
    type: QuestionType;
    required: boolean;
    /** The options to pick or order, or the dates an availability question proposes. */
    options: string[];
    allowOther: boolean;
    /** A grid's rows and columns; empty for any other question. */
    rows: string[];
    columns: string[];
    scale: { min: number; max: number; minLabel: string | null; maxLabel: string | null } | null;
    stars: number | null;
}

export interface ManageResultsProps {
    survey: {
        id: string;
        title: string;
        anonymous: boolean;
        closed: boolean;
    };
    subject: { title: string };
    results: OrganizerResults;
    /** Questions left out of the results, so they can be shown again. */
    hiddenQuestions: { id: string; title: string }[];
    settingsUrl: string;
    /** Only while a closed availability survey has no date: where it is fixed. */
    chooseDateUrl: string | null;
    backUrl: string;
    /** Only while the results are hidden: the questions sent, so what was asked stays at hand. */
    questions: SentQuestion[] | null;
}
