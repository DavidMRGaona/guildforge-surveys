<?php

declare(strict_types=1);

return [
    'greeting' => 'Hello!',
    'answer' => 'Answer the survey',
    'closes_at' => 'You can answer until :date.',
    'anonymous' => 'The survey is anonymous: your answers are not saved with your name.',
    'named' => 'The survey is not anonymous: your answers are saved with your name.',

    'editable' => [
        'invitation' => [
            'label' => 'Invitation to a survey',
            'description' => 'Sent to whoever can answer a survey when it opens, with an account or with just their address.',
        ],
        'reminder' => [
            'label' => 'Survey reminder',
            'description' => 'Sent before a survey closes to whoever has not answered it yet.',
        ],
        'placeholders' => [
            'name' => 'Name of the person (empty if the survey is anonymous or they have no account)',
            'site' => 'Name of the site',
            'title' => 'Title of the survey',
            'closes_at' => 'Closing date (empty if the survey has none)',
        ],
        'variants' => [
            'named_account' => 'With names, to an account',
            'named_address' => 'With names, to an address only',
            'anonymous_account' => 'Anonymous, to an account',
            'anonymous_address' => 'Anonymous, to an address only',
        ],
        'sample_name' => 'Anna Smith',
        'sample_title' => 'End of season survey',
    ],

    'invitation' => [
        'subject' => 'New survey: :title',
        'intro' => ':site invites you to answer the survey ":title".',
    ],

    'access_link' => [
        'subject' => 'Your link to answer: :title',
        'intro' => 'You asked to answer the survey ":title" from :site.',
        'personal' => 'The link is personal and works for one response only: do not share it.',
        'not_you' => 'If you did not ask for it, ignore this email.',
    ],

    'reminder' => [
        'subject' => 'Reminder: :title',
        'intro' => 'You have not answered the survey ":title" from :site yet. It closes soon.',
    ],

    'ready_to_send' => [
        'subject' => 'Do you want to send the survey for :title?',
        'intro' => '":title" has ended. Its survey from :site is ready to be sent to whoever took part.',
        'edit' => 'You can send it as it is with one click, change it first or not send it.',
        'action' => 'See the survey',
    ],

    'scheduled' => [
        'subject' => 'The survey for :title will be sent soon',
        'intro' => '":title" has ended. Its survey from :site will be sent automatically on :date to whoever took part.',
        'edit' => 'Until then you can review it, send it now or not send it.',
        'action' => 'See the survey',
    ],

    'withdrawn_with_subject' => [
        'subject' => 'The survey for :title will not be sent',
        'intro' => '":title" was canceled before it ended, so the survey ":survey" from :site will not be sent.',
        'kept' => 'The survey is kept unsent in case you need it later.',
    ],

    'closing_summary' => [
        'subject' => 'Results of the survey ":title"',
        'intro' => 'The survey ":title" from :site has closed.',
        'intro_subject' => 'The survey ":title" from :site, about ":subject", has closed.',
        'below_minimum' => 'It is anonymous and did not reach the minimum number of responses, so no data is shown: with so few, it would be possible to tell what each person answered.',
        'no_responses' => 'Nobody answered.',
        'responses' => 'It got :count response.|It got :count responses.',
        'rate' => ':responses of :audience person answered (:rate%).|:responses of :audience people answered (:rate%).',
        'question_top' => '**:title**: the most voted is :options (:count of :answered).|**:title**: the most voted are :options (:count of :answered each).',
        'question_mean' => '**:title**: average of :mean, from :min to :max (:answered answer).|**:title**: average of :mean, from :min to :max (:answered answers).',
        'question_best_slot' => '**:title**: the date that suits the most people is :options (:yes yes and :if_needed if needed, out of :answered).|**:title**: the dates that suit the most people are :options (:yes yes and :if_needed if needed each, out of :answered).',
        'question_no_slot' => '**:title**: nobody can make any of the dates.',
        'question_unanswered' => '**:title**: no answers.',
        'question_below_minimum' => '**:title**: it has too few answers to be shown.',
        'quiz_mean' => 'Average score: :mean of :max points.',
        'other_questions' => 'There is :count more question in the full results.|There are :count more questions in the full results.',
        'other' => 'Other',
        'and' => 'and',
        'action' => 'See the results',
    ],

    'date_chosen' => [
        'subject' => 'Date chosen: ":title"',
        'intro' => 'There is now a date for ":title" from :site.',
        'intro_subject' => 'There is now a date for ":title" from :site, about ":subject".',
        'date' => '**:date**',
        'action' => 'See ":subject"',
    ],

    'submitted_for_review' => [
        'subject' => 'Survey pending review: :title',
        'intro' => 'The survey ":title" from :site was changed outside the admin panel and is waiting for your review before it is sent.',
        'subject_line' => 'It is the survey for ":subject".',
        'action' => 'Review the survey',
    ],

    'review_approved' => [
        'subject' => 'Survey approved: :title',
        'intro' => 'Your survey ":title" from :site was approved and has been sent.',
        'action' => 'See the survey',
    ],

    'review_rejected' => [
        'subject' => 'Survey rejected: :title',
        'intro' => 'Your survey ":title" from :site was rejected. You can correct it and send it again.',
        'reason' => 'Reason: :reason',
        'action' => 'Correct the survey',
    ],
];
