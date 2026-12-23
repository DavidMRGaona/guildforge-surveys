<?php

declare(strict_types=1);

/*
 * Texts of the recommended templates. They are copied into the database when the templates are
 * seeded, so changing them here only reaches new installations.
 */
return [
    'shared' => [
        'pacing' => [
            'too_slow' => 'Too slow',
            'bit_slow' => 'A bit slow',
            'right' => 'Just right',
            'bit_fast' => 'A bit fast',
            'too_fast' => 'Too fast',
        ],
        'repeat' => [
            'yes' => 'Yes, definitely',
            'maybe' => 'Maybe',
            'no' => 'No',
        ],
        'aspects' => [
            'improvable' => 'Could be better',
            'good' => 'Good',
            'very_good' => 'Very good',
        ],
        'comments' => 'Comments',
    ],

    'game_table' => [
        'name' => 'Role-playing game session',
        'description' => 'For one-off tables: how the game, the game master and the table were.',
        'sections' => ['main' => 'The game'],
        'questions' => [
            'overall' => ['title' => 'How was the game?'],
            'game_master' => ['title' => 'The game master', 'min' => 'Could be better', 'max' => 'Excellent'],
            'pacing' => ['title' => 'The pace of the game'],
            'aspects' => [
                'title' => 'Rate these aspects',
                'rows' => [
                    'story' => 'Story',
                    'setting' => 'Atmosphere',
                    'roleplay' => 'Roleplay',
                    'combat' => 'Combat',
                    'exploration' => 'Exploration',
                ],
            ],
            'safety_tools' => [
                'title' => 'The safety tools (lines and veils, X-card…)',
                'options' => [
                    'worked' => 'They were used and worked well',
                    'improvable' => 'They were used, but could be better',
                    'not_needed' => 'They were not used and were not needed',
                    'missed' => 'They were not used, but were needed',
                    'unknown' => 'I don\'t know what they are',
                ],
            ],
            'would_repeat' => ['title' => 'Would you play at this table again?'],
            'comments' => ['title' => 'Anything you want to tell the game master or the association?'],
        ],
    ],

    'campaign_session' => [
        'name' => 'Campaign session',
        'description' => 'Short, to answer after each session without it becoming a chore.',
        'sections' => ['main' => 'The session'],
        'questions' => [
            'overall' => ['title' => 'How was the session?'],
            'spotlight' => ['title' => 'Did your character have their moment?', 'min' => 'Not at all', 'max' => 'Very much'],
            'pacing' => ['title' => 'The pace of the session'],
            'next_session' => ['title' => 'What would you like for the next session?'],
        ],
    ],

    'campaign' => [
        'name' => 'Full campaign',
        'description' => 'When a campaign ends: its arc, the ending and what comes next.',
        'sections' => ['main' => 'The campaign', 'next' => 'What comes next'],
        'questions' => [
            'overall' => ['title' => 'The campaign as a whole'],
            'story_arc' => ['title' => 'The story and its arc', 'min' => 'Weak', 'max' => 'Memorable'],
            'ending' => [
                'title' => 'The ending',
                'help' => 'If the campaign was left unfinished, leave it blank.',
                'min' => 'Disappointing',
                'max' => 'Perfect',
            ],
            'game_master' => ['title' => 'The game master', 'min' => 'Could be better', 'max' => 'Excellent'],
            'aspects' => [
                'title' => 'Rate these aspects',
                'rows' => [
                    'characters' => 'Characters',
                    'setting' => 'Atmosphere',
                    'intrigue' => 'Intrigue',
                    'combat' => 'Combat',
                    'exploration' => 'Exploration',
                ],
            ],
            'sequel' => ['title' => 'Would you join a sequel?'],
            'next_tone' => [
                'title' => 'What tone would you like for the next one?',
                'options' => [
                    'epic' => 'Epic',
                    'dark' => 'Dark',
                    'horror' => 'Horror',
                    'mystery' => 'Mystery and investigation',
                    'humour' => 'Humor',
                    'science_fiction' => 'Science fiction',
                    'adventure' => 'Adventure and exploration',
                ],
            ],
            'next_focus' => [
                'title' => 'Rank what you would like most in the next one',
                'help' => 'Put what you would like most first.',
                'options' => [
                    'story' => 'Story and plot',
                    'roleplay' => 'Roleplaying the characters',
                    'combat' => 'Combat',
                    'exploration' => 'Exploration',
                    'intrigue' => 'Intrigue and mystery',
                ],
            ],
            'next_system' => ['title' => 'Which system would you like to play?'],
        ],
    ],

    'association_event' => [
        'name' => 'Association event',
        'description' => 'Conventions, open days and other events.',
        'sections' => ['main' => 'The event'],
        'questions' => [
            'overall' => ['title' => 'How was the event?'],
            'activities_joined' => [
                'title' => 'What did you take part in?',
                'options' => [
                    'roleplaying' => 'Role-playing games',
                    'wargames' => 'Wargames',
                    'board_games' => 'Board games',
                    'tournament' => 'Tournament',
                    'painting' => 'Miniature painting',
                    'talks' => 'Workshops or talks',
                ],
            ],
            'activities' => ['title' => 'The activities', 'min' => 'Few or weak', 'max' => 'Very varied'],
            'schedule' => ['title' => 'The schedule', 'min' => 'Very inconvenient', 'max' => 'Very convenient'],
            'venue' => ['title' => 'The venue', 'min' => 'Could be better', 'max' => 'Excellent'],
            'prior_info' => [
                'title' => 'The information beforehand',
                'options' => [
                    'complete' => 'Complete and on time',
                    'enough' => 'Enough',
                    'scarce' => 'Too little or too late',
                ],
            ],
            'recommend' => ['title' => 'Would you bring someone next time?', 'min' => 'Definitely not', 'max' => 'Definitely yes'],
            'how_heard' => [
                'title' => 'How did you hear about it?',
                'options' => [
                    'website' => 'The association\'s website',
                    'social' => 'Social media',
                    'friend' => 'From a friend',
                    'poster' => 'Poster or flyer',
                ],
            ],
        ],
    ],

    'tournament' => [
        'name' => 'Wargame tournament',
        'description' => 'For tournaments of any wargame. The variants for each game add a section of their own.',
        'sections' => ['main' => 'The tournament'],
        'questions' => [
            'overall' => ['title' => 'How was the tournament?'],
            'organization' => ['title' => 'The organization', 'min' => 'Could be better', 'max' => 'Excellent'],
            'schedule' => [
                'title' => 'The schedule',
                'options' => [
                    'very_tight' => 'Very tight',
                    'bit_tight' => 'A bit tight',
                    'right' => 'Just right',
                    'too_much_waiting' => 'Too much waiting',
                ],
            ],
            'aspects' => [
                'title' => 'Rate these aspects',
                'rows' => [
                    'missions' => 'Missions',
                    'terrain' => 'Terrain',
                    'venue' => 'Venue',
                ],
            ],
            'sportsmanship' => ['title' => 'The sportsmanship of your opponents', 'min' => 'Poor', 'max' => 'Excellent'],
            'price' => [
                'title' => 'The registration fee',
                'options' => [
                    'cheap' => 'Cheap',
                    'fair' => 'Fair',
                    'expensive' => 'Expensive',
                ],
            ],
            'would_return' => ['title' => 'Would you come back?'],
            'format' => [
                'title' => 'Which format do you prefer?',
                'options' => [
                    'one_day' => 'One day',
                    'two_days' => 'Two days',
                    'league' => 'A league over several weeks',
                ],
            ],
        ],
    ],

    // Questions shared by the variants of 40K, Age of Sigmar and Kill Team
    'wargame' => [
        'questions' => [
            'preferred_points' => [
                'title' => 'The game size you prefer',
                'options' => [
                    'points_1000' => '1000 points',
                    'points_1500' => '1500 points',
                    'points_2000' => '2000 points',
                    'any' => 'I don\'t mind',
                ],
            ],
            'round_time' => [
                'title' => 'The time per round',
                'options' => [
                    'short' => 'Too short',
                    'right' => 'Just enough',
                    'plenty' => 'More than enough',
                ],
            ],
            'chess_clock' => [
                'title' => 'The chess clock',
                'options' => [
                    'required' => 'Mandatory',
                    'optional' => 'Optional',
                    'none' => 'No clock',
                ],
            ],
            'painting_rule' => [
                'title' => 'Painting requirement',
                'options' => [
                    'fully_painted' => 'Fully painted',
                    'three_colours' => 'At least three colors',
                    'none' => 'No requirement',
                ],
            ],
            'terrain_density' => [
                'title' => 'The terrain on the tables',
                'options' => [
                    'sparse' => 'Too little',
                    'right' => 'Just right',
                    'excessive' => 'Too much',
                ],
            ],
        ],
    ],

    'tournament_40k' => [
        'name' => 'Warhammer 40,000 tournament',
        'description' => 'The wargame tournament with a section of its own for Warhammer 40,000.',
        'sections' => ['game' => 'Warhammer 40,000'],
        'questions' => [],
    ],

    'tournament_aos' => [
        'name' => 'Age of Sigmar tournament',
        'description' => 'The wargame tournament with a section of its own for Age of Sigmar.',
        'sections' => ['game' => 'Age of Sigmar'],
        'questions' => [
            'battleplans' => ['title' => 'The choice of battleplans', 'min' => 'Not very varied', 'max' => 'Very well chosen'],
        ],
    ],

    'tournament_kill_team' => [
        'name' => 'Kill Team tournament',
        'description' => 'The wargame tournament with a section of its own for Kill Team.',
        'sections' => ['game' => 'Kill Team'],
        'questions' => [
            'killzones' => ['title' => 'The killzones and their terrain', 'min' => 'Could be better', 'max' => 'Excellent'],
            'rounds' => [
                'title' => 'The number of rounds you prefer',
                'options' => [
                    'three' => '3',
                    'four' => '4',
                    'five' => '5',
                ],
            ],
            'team_balance' => ['title' => 'The balance between teams', 'min' => 'Very unbalanced', 'max' => 'Very balanced'],
        ],
    ],

    'tournament_blood_bowl' => [
        'name' => 'Blood Bowl tournament',
        'description' => 'The wargame tournament with a section of its own for Blood Bowl.',
        'sections' => ['game' => 'Blood Bowl'],
        'questions' => [
            'team_rules' => ['title' => 'The team creation rules', 'min' => 'Could be better', 'max' => 'Very well chosen'],
            'team_tiers' => ['title' => 'The balance between races', 'min' => 'Very unbalanced', 'max' => 'Very balanced'],
            'inducements' => [
                'title' => 'The inducements',
                'options' => [
                    'scarce' => 'Too few',
                    'balanced' => 'Balanced',
                    'too_generous' => 'Too generous',
                ],
            ],
            'match_length' => [
                'title' => 'The length of the matches',
                'options' => [
                    'short' => 'Too short',
                    'right' => 'Just right',
                    'long' => 'Too long',
                ],
            ],
        ],
    ],

    'member_satisfaction' => [
        'name' => 'Association member satisfaction',
        'description' => 'To send every year or every season and see how it changes.',
        'sections' => ['main' => 'The association'],
        'questions' => [
            'satisfaction' => ['title' => 'Your satisfaction with the association'],
            'recommend' => ['title' => 'Would you recommend the association to someone?', 'min' => 'Definitely not', 'max' => 'Definitely yes'],
            'areas' => [
                'title' => 'Rate these aspects',
                'rows' => [
                    'activities' => 'Activities',
                    'venue' => 'Venue',
                    'communication' => 'Communication',
                    'fee' => 'Membership fee',
                    'atmosphere' => 'Atmosphere',
                ],
            ],
            'attendance' => [
                'title' => 'How often do you come?',
                'options' => [
                    'weekly' => 'Every week',
                    'twice_monthly' => 'Two or three times a month',
                    'monthly' => 'Once a month',
                    'less' => 'Less often',
                ],
            ],
            'help_out' => [
                'title' => 'Would you like to lend a hand?',
                'options' => [
                    'yes' => 'Yes, count me in',
                    'sometimes' => 'Now and then',
                    'not_now' => 'Not now',
                ],
            ],
            'improve' => ['title' => 'What would you improve?'],
        ],
    ],

    'activity_interest' => [
        'name' => 'Interest in activities and systems',
        'description' => 'To decide what to organize next season.',
        'sections' => ['main' => 'What interests you'],
        'questions' => [
            'activities' => [
                'title' => 'What would you like us to have?',
                'options' => [
                    'introductory' => 'Introductory games',
                    'one_shots' => 'One-off tables',
                    'campaigns' => 'Long campaigns',
                    'tournaments' => 'Tournaments',
                    'leagues' => 'Leagues',
                    'board_games' => 'Board games',
                    'painting' => 'Painting workshops',
                    'talks' => 'Talks',
                ],
            ],
            'rpg_systems' => [
                'title' => 'Role-playing games you would like to play',
                'options' => [
                    'dnd' => 'Dungeons & Dragons',
                    'pathfinder' => 'Pathfinder',
                    'cthulhu' => 'Call of Cthulhu',
                    'vampire' => 'Vampire: The Masquerade',
                    'warhammer_fantasy' => 'Warhammer Fantasy',
                    'narrative' => 'Narrative games (PbtA, Forged in the Dark)',
                ],
            ],
            'wargames' => [
                'title' => 'Wargames you would like to play',
                'options' => [
                    'warhammer_40k' => 'Warhammer 40,000',
                    'age_of_sigmar' => 'Age of Sigmar',
                    'kill_team' => 'Kill Team',
                    'blood_bowl' => 'Blood Bowl',
                    'necromunda' => 'Necromunda',
                    'old_world' => 'The Old World',
                ],
            ],
            'run_games' => [
                'title' => 'Would you like to run or organize something?',
                'options' => [
                    'yes' => 'Yes',
                    'with_help' => 'With some help',
                    'no' => 'No',
                ],
            ],
            'comments' => ['title' => 'Anything else you would like to see?'],
        ],
    ],

    'availability' => [
        'name' => 'Available days and times',
        'description' => 'To find out which days and times of the week usually suit people. Better not anonymous: that way you know who can make it each day. To choose between specific dates, use an availability poll.',
        'sections' => ['main' => 'Your availability'],
        'questions' => [
            'days' => [
                'title' => 'Which days can you usually come?',
                'rows' => [
                    'monday' => 'Monday',
                    'tuesday' => 'Tuesday',
                    'wednesday' => 'Wednesday',
                    'thursday' => 'Thursday',
                    'friday' => 'Friday',
                    'saturday' => 'Saturday',
                    'sunday' => 'Sunday',
                ],
                'columns' => [
                    'rarely' => 'Rarely or never',
                    'sometimes' => 'Sometimes',
                    'usually' => 'Almost always',
                ],
            ],
            'time_slots' => [
                'title' => 'At what times of day?',
                'options' => [
                    'morning' => 'Morning',
                    'midday' => 'Midday',
                    'afternoon' => 'Afternoon',
                    'night' => 'Evening',
                ],
            ],
            'start_time' => ['title' => 'What time suits you to start?'],
            'proposed_date' => ['title' => 'If you had to propose a date for the next get-together'],
        ],
    ],
];
