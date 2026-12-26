<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Http;

use Inertia\Testing\AssertableInertia as Assert;
use Modules\Surveys\Application\DTOs\Respondent;
use Modules\Surveys\Application\Services\SubmissionService;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\ResultsSettings;
use Modules\Surveys\Tests\Support\AnswersExampleSurveys;
use Tests\Support\Modules\ModuleTestCase;

final class RespondResultsTest extends ModuleTestCase
{
    use AnswersExampleSurveys;

    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createExamplePeople();
    }

    public function test_a_named_poll_shows_its_results_and_voters_once_voted(): void
    {
        [$id] = $this->openPoll(anonymous: false);

        $this->actingAs($this->people[0])->get(route('surveys.respond', $id->value))
            ->assertInertia(fn (Assert $page) => $page->where('state', 'open')->missing('results'));

        $this->actingAs($this->people[0])->post(route('surveys.respond.store', $id->value), ['answers' => ['q-1' => 'o-1']]);

        $this->actingAs($this->people[0])->get(route('surveys.respond', $id->value))
            ->assertInertia(fn (Assert $page) => $page
                ->where('state', 'answered')
                ->where('results.responses', 1)
                ->where('results.questions.0.id', 'q-1')
                ->where('results.questions.0.buckets.0.label', 'Viernes')
                ->where('results.questions.0.buckets.0.count', 1)
                ->where('results.questions.0.buckets.0.voters', ['Persona A'])
                ->where('results.questions.0.buckets.1.count', 0));
    }

    /**
     * The whole answer, not only what is drawn: the account name is nobody's business (surveys#207)
     */
    public function test_the_others_get_public_names_and_the_account_name_is_nowhere_in_the_page(): void
    {
        [$id, $opened] = $this->openPoll(anonymous: false);
        $submissions = $this->app->make(SubmissionService::class);
        $submissions->submit($id, Respondent::account($this->people[0]->id), ['q-1' => 'o-1']);
        $submissions->submit($id, Respondent::account($this->people[1]->id), ['q-1' => 'o-1']);
        $submissions->submit($id, Respondent::guest($opened->guestTokens['guest-1']), ['q-1' => 'o-1']);
        $submissions->submit($id, Respondent::account($this->people[2]->id), ['q-1' => 'o-2']);
        // Nothing but blanks is no public name either
        $this->people[1]->forceFill(['display_name' => "\u{00A0} "])->saveQuietly();

        $response = $this->actingAs($this->people[2])->get(route('surveys.respond', $id->value));

        $response->assertInertia(fn (Assert $page) => $page
            ->where('results.questions.0.buckets.0.count', 3)
            ->where('results.questions.0.buckets.0.voters', ['Invitada de ejemplo', 'Participante sin nombre público', 'Persona A'])
            ->where('results.questions.0.buckets.1.voters', ['Persona C']));
        $response->assertDontSee('Cuenta A', false)->assertDontSee('Cuenta B', false);
    }

    public function test_an_anonymized_account_keeps_the_name_the_site_gave_it(): void
    {
        [$id] = $this->openPoll(anonymous: false);
        $submissions = $this->app->make(SubmissionService::class);
        $submissions->submit($id, Respondent::account($this->people[0]->id), ['q-1' => 'o-1']);
        $submissions->submit($id, Respondent::account($this->people[2]->id), ['q-1' => 'o-2']);
        $this->people[0]->forceFill(['name' => 'Nadie en particular', 'display_name' => null, 'anonymized_at' => now()])->saveQuietly();

        $this->actingAs($this->people[2])->get(route('surveys.respond', $id->value))
            ->assertInertia(fn (Assert $page) => $page->where('results.questions.0.buckets.0.voters', ['Nadie en particular']));
    }

    public function test_a_survey_of_dates_gives_the_others_public_names_only(): void
    {
        $definition = SurveyDefinition::fromArray(['sections' => [['id' => 's-1', 'questions' => [[
            'id' => 'q-1', 'type' => 'availability', 'title' => '¿Qué días te van bien?', 'required' => true,
            'slots' => [['id' => 'd-1', 'date' => '2030-01-05'], ['id' => 'd-2', 'date' => '2030-01-06']],
        ]]]]]);
        [$id] = $this->openExample(SurveyKind::Availability, $definition, false, ResultsSettings::defaultsFor(SurveyKind::Availability));
        $submissions = $this->app->make(SubmissionService::class);
        $submissions->submit($id, Respondent::account($this->people[0]->id), ['q-1' => ['d-1' => 'yes', 'd-2' => 'if_needed']]);
        $submissions->submit($id, Respondent::account($this->people[1]->id), ['q-1' => ['d-1' => 'yes', 'd-2' => 'no']]);
        $submissions->submit($id, Respondent::account($this->people[2]->id), ['q-1' => ['d-1' => 'no', 'd-2' => 'no']]);
        $this->people[1]->forceFill(['display_name' => null])->saveQuietly();

        $response = $this->actingAs($this->people[2])->get(route('surveys.respond', $id->value));

        $response->assertInertia(fn (Assert $page) => $page
            ->where('results.questions.0.availability.slots.0.yesNames', ['Participante sin nombre público', 'Persona A'])
            ->where('results.questions.0.availability.slots.1.ifNeededNames', ['Persona A'])
            ->where('results.questions.0.availability.slots.1.noNames', ['Participante sin nombre público', 'Persona C']));
        $response->assertDontSee('Cuenta A', false)->assertDontSee('Cuenta B', false);
    }

    public function test_an_anonymous_poll_keeps_its_results_until_the_minimum(): void
    {
        [$id] = $this->openPoll(anonymous: true);
        $this->actingAs($this->people[0])->post(route('surveys.respond.store', $id->value), ['answers' => ['q-1' => 'o-1']]);

        $this->actingAs($this->people[0])->get(route('surveys.respond', $id->value))
            ->assertInertia(fn (Assert $page) => $page->where('state', 'answered')->missing('results'));

        foreach ([1, 2] as $person) {
            $this->actingAs($this->people[$person])->post(route('surveys.respond.store', $id->value), ['answers' => ['q-1' => 'o-2']]);
        }

        $this->actingAs($this->people[0])->get(route('surveys.respond', $id->value))
            ->assertInertia(fn (Assert $page) => $page
                ->where('results.questions.0.buckets.1.count', 2)
                ->where('results.questions.0.buckets.1.voters', []));
    }

    public function test_a_form_that_keeps_its_results_shows_none(): void
    {
        [$id] = $this->openForm(anonymous: false);
        $this->answer($id, 0);

        $this->actingAs($this->people[0])->get(route('surveys.respond', $id->value))
            ->assertInertia(fn (Assert $page) => $page->where('state', 'answered')->missing('results'));
    }

    public function test_the_public_link_shows_the_results_right_after_voting(): void
    {
        [$id, $opened] = $this->openPoll(anonymous: false, publicLink: true);
        $this->assertIsString($opened->publicToken);
        $page = route('surveys.public', [$id->value, $opened->publicToken]);
        $this->app->make(SubmissionService::class)->submit($id, Respondent::account($this->people[0]->id), ['q-1' => 'o-1']);

        $this->get($page)->assertInertia(fn (Assert $inertia) => $inertia->where('state', 'open')->missing('results'));

        $this->post(route('surveys.public.store', [$id->value, $opened->publicToken]), ['answers' => ['q-1' => 'o-2']])->assertRedirect($page);

        // Visitors without an account never get the names of those who voted
        $this->get($page)->assertInertia(fn (Assert $inertia) => $inertia
            ->where('results.questions.0.buckets.1.count', 1)
            ->where('results.questions.0.buckets.0.voters', []));
        $this->get($page)->assertInertia(fn (Assert $inertia) => $inertia->missing('results'));
    }

    public function test_voting_on_one_survey_does_not_open_the_results_of_another(): void
    {
        [$voted, $first] = $this->openPoll(anonymous: false, publicLink: true);
        [$other, $second] = $this->openPoll(anonymous: false, publicLink: true);
        $this->assertIsString($first->publicToken);
        $this->assertIsString($second->publicToken);

        $this->post(route('surveys.public.store', [$voted->value, $first->publicToken]), ['answers' => ['q-1' => 'o-1']]);

        $this->get(route('surveys.public', [$other->value, $second->publicToken]))
            ->assertInertia(fn (Assert $inertia) => $inertia->where('state', 'open')->missing('results'));
    }
}
