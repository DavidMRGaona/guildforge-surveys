<?php

declare(strict_types=1);

return [
    // Left in place of a guest's name and of a rejection's reason once their data is erased
    'anonymous_guest' => 'Invitado/a',
    'removed_reason' => 'Motivo retirado',

    'none' => 'No consta',
    'yes' => 'Sí',

    'participation' => [
        'label' => 'Encuestas recibidas y respondidas',
        'categories' => [
            'invitations' => 'Encuestas que se envían a la persona, con el nombre y el email de quien no tiene cuenta',
            'invitations_purpose' => 'Enviar la encuesta y los recordatorios, y que cada persona responda una sola vez. El email se borra al cerrar la encuesta',
            'answers' => 'Respuestas a las encuestas con nombre, con los textos y archivos enviados',
            'answers_purpose' => 'Conocer la opinión de quien participa y mejorar las actividades. Las respuestas a encuestas anónimas no se pueden relacionar con nadie',
        ],
        'record' => 'Encuesta ":title"',
        'unnamed_file' => 'Archivo sin nombre',
        'file' => ':name (:type, :size). Puedes pedir el archivo a la asociación',
        'place' => ':place.º :option',
        'fields' => [
            'about' => 'Sobre',
            'name' => 'Nombre',
            'email' => 'Email',
            'email_forgotten' => 'Se borró al cerrar la encuesta',
            'sent_at' => 'Enviada',
            'reminded_at' => 'Recordatorio',
            'answered' => 'Respondida',
            'not_answered' => 'No',
            'answered_same_name' => 'Sí, pero no se puede distinguir tu respuesta de la de otra persona con el mismo nombre',
            'answered_without_name' => 'Sí, pero tu respuesta se guardó sin tu nombre y no se puede saber cuál es',
            'answered_anonymous' => 'El sitio apunta si has respondido, para que nadie responda dos veces. Esta copia no dice si lo has hecho, porque la encuesta es anónima',
            'answers' => 'Tus respuestas',
            'answers_anonymous' => 'Se guardan sin nada que las relacione contigo, así que no se pueden incluir en esta copia ni borrar a petición tuya',
        ],
    ],

    'organization' => [
        'label' => 'Encuestas organizadas o revisadas',
        'categories' => [
            'organization' => 'Encuestas que la persona organiza, crea, cambia o revisa, con el motivo si se rechazan, y sus plantillas',
            'organization_purpose' => 'Saber quién lleva cada encuesta y avisarle de su revisión y de sus resultados',
        ],
        'records' => [
            'survey' => 'Gestión de la encuesta ":title"',
            'template' => 'Plantilla ":name"',
            'end_choice' => 'Encuesta elegida para el final de ":activity"',
            'end_choice_gone' => 'Encuesta elegida para el final de una actividad que ya no está',
        ],
        'fields' => [
            'organized' => 'Organizas la actividad',
            'created' => 'Creada',
            'changed' => 'Hiciste el último cambio',
            'submitted' => 'Enviada a revisión',
            'reviewed' => 'Revisada',
            'rejection_reason' => 'Motivo del rechazo',
            'template' => 'Plantilla',
            'template_gone' => 'Ya no está',
            'no_survey' => 'Ninguna encuesta',
            'chosen_at' => 'Elegida',
        ],
    ],
];
