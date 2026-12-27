<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\Legal;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * What the privacy policy says about the surveys (surveys#205). In Spanish and written here, as the policy is
 * only put together in Spanish. It has no dependencies: the core also asks for it while the module is off.
 *
 * Whoever changes what is kept, who sees an answer, a period or what an erasure leaves goes over these texts too.
 */
final class SurveysPolicyPieces extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'surveys.answers',
                title: 'Encuestas',
                data: 'Sus respuestas y los archivos que suba, para conocer su opinión y mejorar las actividades de la asociación. También qué encuestas le enviamos, cuándo y si ha respondido, para recordárselas y que responda una sola vez. Si pide el enlace público de una encuesta, también su correo. Si le invitamos a una encuesta sin que tenga cuenta, también el nombre y el correo a los que enviamos la invitación. El correo se borra al cerrar la encuesta. Desde entonces, y hasta que sus datos se anonimicen, puede quedar una huella de su correo, que por sí sola no permite recuperarlo, para poder localizar sus datos si los pide.',
                legalBasis: 'Su consentimiento (art. 6.1.a RGPD), que puede retirar cuando quiera. Las invitaciones por correo a quien no tiene cuenta se envían por el interés legítimo de la asociación en consultar a su comunidad (art. 6.1.f RGPD).',
                legalBases: [PersonalDataLegalBasis::Consent, PersonalDataLegalBasis::LegitimateInterests],
                mandatory: 'No. Si no responde, no pasa nada. En las encuestas anónimas el sitio apunta que ha respondido, sin relacionarlo con sus respuestas.',
                retention: 'La indicada en el apartado {{apartado_plazos}}. Al anonimizar sus datos, en las encuestas con nombre se borran los textos que escribió y los archivos que subió, y lo que eligió sigue contando en los resultados sin su nombre. Si la encuesta no tiene fecha de cierre, se considera terminada para cada persona invitada un año después de su última respuesta o del último correo que se le envió. Si pide el borrado con la encuesta abierta, puede quedar una huella de su correo para que no responda dos veces, hasta que la encuesta se cierra o, si no se cierra, hasta que termina y pasa el plazo. Las respuestas de las encuestas anónimas no se pueden relacionar con nadie, salvo que usted escriba o suba algo que diga quién es. El sitio no sabe de quién es cada una, así que no se incluyen en la copia de sus datos ni se pueden borrar a petición suya. Al eliminar una encuesta, anónima o con nombre, se borran también sus respuestas y sus archivos.',
                order: 10,
            ),
            new PolicyUseDTO(
                key: 'surveys.organization',
                title: 'Gestión de encuestas',
                data: 'Qué encuestas organiza, crea, cambia, envía a revisión o revisa, con el motivo si se rechazan, las plantillas que guarda y la encuesta que elige para el final de una actividad, para saber quién lleva cada encuesta y avisarle de su revisión y de sus resultados.',
                legalBasis: 'Interés legítimo en el control de los cambios (art. 6.1.f RGPD).',
                legalBases: [PersonalDataLegalBasis::LegitimateInterests],
                mandatory: 'No. Solo existe si organiza o gestiona encuestas.',
                retention: 'Mientras exista lo que se gestiona. Al anonimizar la cuenta, deja de llevar su nombre y se borra el motivo del rechazo.',
                order: 20,
            ),
        ];
    }

    public function recipients(): array
    {
        return [
            new PolicyLineDTO('Quienes organizan la actividad, que en las encuestas con nombre pueden ver qué respondió, con su nombre público o, si no tiene cuenta, con el nombre que dio al inscribirse. Quienes gestionan las encuestas de la asociación ven el nombre de su cuenta. En las anónimas, el sitio no guarda quién respondió qué.', order: 1),
            new PolicyLineDTO('Las demás personas a las que va dirigida una encuesta con nombre, que pueden ver, con su nombre público o, si no tiene cuenta, con el nombre que dio al inscribirse, qué votó o qué fechas le van bien, si la encuesta enseña sus resultados.', order: 2),
        ];
    }

    public function listItems(): array
    {
        return [
            new PolicyListItemDTO(PolicyListSlot::Written, 'respuestas a encuestas'),
            new PolicyListItemDTO(PolicyListSlot::GuestOrigins, 'responden a una encuesta'),
            new PolicyListItemDTO(PolicyListSlot::OwnRecords, 'respuestas a encuestas'),
            new PolicyListItemDTO(PolicyListSlot::ManagedThings, 'las encuestas'),
            new PolicyListItemDTO(PolicyListSlot::Announced, 'abre una encuesta general'),
            new PolicyListItemDTO(PolicyListSlot::MandatoryNotices, 'la fecha elegida en una encuesta'),
        ];
    }
}
