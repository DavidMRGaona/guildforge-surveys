<?php

declare(strict_types=1);

return [
    'categories' => [
        'section' => 'Surveys',

        'invitations' => [
            'label' => 'Invitations and reminders',
            'description' => 'When a survey opens for you and the reminder before it closes.',
        ],
        'results' => [
            'label' => 'Results on closing',
            'description' => 'The summary of the results when a survey you organize or can see closes.',
        ],
        'chosen_date' => [
            'label' => 'Agreed dates',
            'description' => 'The date chosen in an availability poll you received or answered.',
            'reason' => 'It changes your plans: we tell you the date chosen in a poll you took part in.',
        ],
        'organizer_actions' => [
            'label' => 'Surveys I organize: pending actions',
            'description' => 'When you have to send the survey for an activity or correct one that was rejected.',
            'reason' => 'It asks you to do something: send the survey or correct it after a review.',
        ],
        'organizer_notices' => [
            'label' => 'Surveys I organize: notices',
            'description' => 'When the survey for your activity is scheduled, approved or withdrawn.',
        ],
        'moderation' => [
            'label' => 'Surveys pending review',
            'description' => 'When a survey is waiting for someone to review it.',
        ],
        'access_link' => [
            'label' => 'Link to answer',
            'description' => 'The personal link you ask for to answer a survey.',
            'reason' => 'You asked for it.',
        ],
    ],

    'subjects' => [
        'survey' => 'Survey',
    ],
];
