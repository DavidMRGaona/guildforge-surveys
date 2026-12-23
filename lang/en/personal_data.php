<?php

declare(strict_types=1);

return [
    // Left in place of a guest's name and of a rejection's reason once their data is erased
    'anonymous_guest' => 'Guest',
    'removed_reason' => 'Reason removed',

    'none' => 'Not recorded',
    'yes' => 'Yes',

    'participation' => [
        'label' => 'Surveys received and answered',
        'categories' => [
            'invitations' => 'Surveys sent to the person, with the name and email of whoever has no account',
            'invitations_purpose' => 'Sending the survey and the reminders, and making sure each person answers only once. The email is deleted when the survey closes',
            'answers' => 'Answers to surveys that are not anonymous, with the texts and files sent',
            'answers_purpose' => 'Knowing what participants think and improving the activities. The answers to anonymous surveys cannot be linked to anybody',
        ],
        'record' => 'Survey ":title"',
        'unnamed_file' => 'Unnamed file',
        'file' => ':name (:type, :size). You can ask the association for the file',
        'place' => 'Place :place: :option',
        'fields' => [
            'about' => 'About',
            'name' => 'Name',
            'email' => 'Email',
            'email_forgotten' => 'Deleted when the survey closed',
            'sent_at' => 'Sent',
            'reminded_at' => 'Reminder',
            'answered' => 'Answered',
            'not_answered' => 'No',
            'answered_same_name' => 'Yes, but your response cannot be told apart from that of another person with the same name',
            'answered_without_name' => 'Yes, but your response was saved without your name and there is no way to know which one it is',
            'answered_anonymous' => 'The site notes whether you have answered, so that nobody answers twice. This copy does not say whether you did, because the survey is anonymous',
            'answers' => 'Your answers',
            'answers_anonymous' => 'They are saved with nothing that links them to you, so they cannot be included in this copy or deleted at your request',
        ],
    ],

    'organization' => [
        'label' => 'Surveys organized or reviewed',
        'categories' => [
            'organization' => 'Surveys the person organizes, creates, changes or reviews, with the reason if they are rejected, and their templates',
            'organization_purpose' => 'Knowing who runs each survey and telling them about its review and its results',
        ],
        'records' => [
            'survey' => 'Management of the survey ":title"',
            'template' => 'Template ":name"',
            'end_choice' => 'Survey chosen for the end of ":activity"',
            'end_choice_gone' => 'Survey chosen for the end of an activity that no longer exists',
        ],
        'fields' => [
            'organized' => 'You organize the activity',
            'created' => 'Created',
            'changed' => 'You made the last change',
            'submitted' => 'Sent for review',
            'reviewed' => 'Reviewed',
            'rejection_reason' => 'Reason for the rejection',
            'template' => 'Template',
            'template_gone' => 'No longer exists',
            'no_survey' => 'No survey',
            'chosen_at' => 'Chosen',
        ],
    ],
];
