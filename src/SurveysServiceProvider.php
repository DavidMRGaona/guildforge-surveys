<?php

declare(strict_types=1);

namespace Modules\Surveys;

use App\Application\Activity\Contracts\ActivitySourceInterface;
use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\AnnouncedContent\Contracts\AnnouncedContentSourceInterface;
use App\Application\Calendar\Contracts\CalendarEntrySourceInterface;
use App\Application\Knowledge\Contracts\KnowledgeCapabilityInterface;
use App\Application\Legal\Contracts\PrivacyPolicyPiecesInterface;
use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Contracts\MailSubjectTitleSourceInterface;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Modules\DTOs\ModuleRouteDTO;
use App\Application\Modules\DTOs\NavigationItemDTO;
use App\Application\Modules\DTOs\PagePrefixDTO;
use App\Application\Modules\DTOs\PermissionDTO;
use App\Application\Modules\DTOs\SlotRegistrationDTO;
use App\Application\PeriodTotals\Contracts\PeriodTotalsSourceInterface;
use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\Search\Contracts\IndexedSearchSourceInterface;
use App\Application\Surveys\Contracts\SubjectEndSurveyChoiceInterface;
use App\Application\Surveys\Contracts\SurveySubjectLinksInterface;
use App\Application\Surveys\Contracts\SurveySubjectSourceInterface;
use App\Domain\Events\UserAnonymized;
use App\Domain\Surveys\Events\SurveySubjectCancelled;
use App\Domain\Surveys\Events\SurveySubjectEnded;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Modules\ModuleServiceProvider;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Widgets\Widget;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Modules\Surveys\Application\Analytics\SurveysUsageEvents;
use Modules\Surveys\Application\Contracts\AnswerFileStoreInterface;
use Modules\Surveys\Application\Contracts\AudienceResolverInterface;
use Modules\Surveys\Application\Contracts\ChosenDateNotifierInterface;
use Modules\Surveys\Application\Contracts\ClosingSummaryNotifierInterface;
use Modules\Surveys\Application\Contracts\OrganizedSurveysQueryInterface;
use Modules\Surveys\Application\Contracts\OrganizerNotifierInterface;
use Modules\Surveys\Application\Contracts\PendingSurveysQueryInterface;
use Modules\Surveys\Application\Contracts\ResponseStoreInterface;
use Modules\Surveys\Application\Contracts\ReviewNotifierInterface;
use Modules\Surveys\Application\Contracts\SurveyAnnouncerInterface;
use Modules\Surveys\Application\Contracts\SurveyNotifierInterface;
use Modules\Surveys\Application\Contracts\SurveyRecipientStoreInterface;
use Modules\Surveys\Application\Contracts\SurveyResultsQueryInterface;
use Modules\Surveys\Application\Contracts\SurveySettingsInterface;
use Modules\Surveys\Application\Contracts\TrendsQueryInterface;
use Modules\Surveys\Application\Services\TrendsService;
use Modules\Surveys\Console\Commands\AnonymizeGuestsCommand;
use Modules\Surveys\Console\Commands\CloseDueSurveysCommand;
use Modules\Surveys\Console\Commands\PruneAnswerFilesCommand;
use Modules\Surveys\Console\Commands\SendScheduledSurveysCommand;
use Modules\Surveys\Console\Commands\SendSurveyRemindersCommand;
use Modules\Surveys\Domain\Repositories\PendingSubjectEndRepositoryInterface;
use Modules\Surveys\Domain\Repositories\SubjectEndChoiceRepositoryInterface;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\Repositories\SurveyTemplateRepositoryInterface;
use Modules\Surveys\Filament\Pages\SurveySettingsPage;
use Modules\Surveys\Filament\Pages\SurveyTrendsPage;
use Modules\Surveys\Filament\Widgets\PendingSurveyReviewsWidget;
use Modules\Surveys\Infrastructure\Activity\AnnouncesActivityChanges;
use Modules\Surveys\Infrastructure\Activity\ResponseActivitySource;
use Modules\Surveys\Infrastructure\AnnouncedContent\SurveyAnnouncedContentSource;
use Modules\Surveys\Infrastructure\Files\DeletesAnswerFilesWithSurvey;
use Modules\Surveys\Infrastructure\Files\DiskAnswerFileStore;
use Modules\Surveys\Infrastructure\Files\ForgetsNoticesWithSurvey;
use Modules\Surveys\Infrastructure\Knowledge\HasTrendsCapability;
use Modules\Surveys\Infrastructure\Knowledge\OrganizesSurveysCapability;
use Modules\Surveys\Infrastructure\Legal\SurveysPolicyPieces;
use Modules\Surveys\Infrastructure\Mail\SurveyMailSubjectTitleSource;
use Modules\Surveys\Infrastructure\PeriodTotals\SurveysPeriodTotalsSource;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyResponseModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyTemplateModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Repositories\EloquentOrganizedSurveysQuery;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Repositories\EloquentPendingSubjectEndRepository;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Repositories\EloquentPendingSurveysQuery;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Repositories\EloquentResponseStore;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Repositories\EloquentSubjectEndChoiceRepository;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Repositories\EloquentSurveyRecipientStore;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Repositories\EloquentSurveyRepository;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Repositories\EloquentSurveyResultsQuery;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Repositories\EloquentSurveyTemplateRepository;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Repositories\EloquentTrendsQuery;
use Modules\Surveys\Infrastructure\PersonalData\OrganizationPersonalDataSource;
use Modules\Surveys\Infrastructure\PersonalData\ParticipationPersonalDataSource;
use Modules\Surveys\Infrastructure\Search\RefreshesSurveySearchDocuments;
use Modules\Surveys\Infrastructure\Search\SurveySearchSource;
use Modules\Surveys\Infrastructure\Services\ChannelSurveyAnnouncer;
use Modules\Surveys\Infrastructure\Services\ChosenDateMailer;
use Modules\Surveys\Infrastructure\Services\ClosingSummaryMailer;
use Modules\Surveys\Infrastructure\Services\EloquentAudienceResolver;
use Modules\Surveys\Infrastructure\Services\OrganizerMailer;
use Modules\Surveys\Infrastructure\Services\ReviewMailer;
use Modules\Surveys\Infrastructure\Services\SubjectEndSurveyChoice;
use Modules\Surveys\Infrastructure\Services\SurveyInvitationSender;
use Modules\Surveys\Infrastructure\Services\SurveySettings;
use Modules\Surveys\Infrastructure\Services\SurveySubjectLinks;
use Modules\Surveys\Listeners\OfferSurveyWhenSubjectEnds;
use Modules\Surveys\Listeners\RememberPendingSubjectEnd;
use Modules\Surveys\Listeners\WithdrawSurveysWhenSubjectIsCancelled;
use Modules\Surveys\Notifications\EditableMails\SurveyInvitationEditableMail;
use Modules\Surveys\Notifications\EditableMails\SurveyReminderEditableMail;
use Modules\Surveys\Notifications\SurveyMailCategories;
use Modules\Surveys\Policies\SurveyPolicy;
use Modules\Surveys\Policies\SurveyTemplatePolicy;
use WeakMap;

final class SurveysServiceProvider extends ModuleServiceProvider
{
    /**
     * Get the module name (kebab-case).
     */
    public function moduleName(): string
    {
        return 'surveys';
    }

    /**
     * Register module services.
     *
     * IMPORTANT: Register model extensions (macros) here, not in boot().
     * This ensures they're available before Filament loads Resources.
     */
    public function register(): void
    {
        parent::register();

        // Register model extensions (macros) early
        // $this->registerModelExtensions();

        // config/module.php is loaded by parent::register() into "modules.surveys"

        $this->app->bind(SurveyRepositoryInterface::class, EloquentSurveyRepository::class);
        $this->app->bind(SurveyTemplateRepositoryInterface::class, EloquentSurveyTemplateRepository::class);
        $this->app->bind(SubjectEndChoiceRepositoryInterface::class, EloquentSubjectEndChoiceRepository::class);
        $this->app->bind(PendingSubjectEndRepositoryInterface::class, EloquentPendingSubjectEndRepository::class);
        $this->app->bind(SurveyRecipientStoreInterface::class, EloquentSurveyRecipientStore::class);
        $this->app->bind(AudienceResolverInterface::class, EloquentAudienceResolver::class);
        $this->app->bind(ResponseStoreInterface::class, EloquentResponseStore::class);
        $this->app->bind(AnswerFileStoreInterface::class, DiskAnswerFileStore::class);
        $this->app->bind(SurveyNotifierInterface::class, SurveyInvitationSender::class);
        $this->app->bind(SurveyAnnouncerInterface::class, ChannelSurveyAnnouncer::class);
        $this->app->bind(PendingSurveysQueryInterface::class, EloquentPendingSurveysQuery::class);
        $this->app->bind(OrganizedSurveysQueryInterface::class, EloquentOrganizedSurveysQuery::class);
        $this->app->bind(SurveyResultsQueryInterface::class, EloquentSurveyResultsQuery::class);
        $this->app->bind(TrendsQueryInterface::class, EloquentTrendsQuery::class);
        $this->app->bind(SurveySettingsInterface::class, SurveySettings::class);
        // Replaces the core's default (no links): subject pages of other modules link to their surveys
        $this->app->bind(SurveySubjectLinksInterface::class, SurveySubjectLinks::class);
        // Replaces the core's default (nothing to choose): subject forms of other modules choose their end survey
        $this->app->bind(SubjectEndSurveyChoiceInterface::class, SubjectEndSurveyChoice::class);
        $this->app->bind(OrganizerNotifierInterface::class, OrganizerMailer::class);
        $this->app->bind(ReviewNotifierInterface::class, ReviewMailer::class);
        $this->app->bind(ClosingSummaryNotifierInterface::class, ClosingSummaryMailer::class);
        $this->app->bind(ChosenDateNotifierInterface::class, ChosenDateMailer::class);
    }

    /**
     * Bootstrap module services.
     */
    public function boot(): void
    {
        SurveyModel::observe(DeletesAnswerFilesWithSurvey::class);
        SurveyModel::observe(ForgetsNoticesWithSurvey::class);
        SurveyModel::observe(RefreshesSurveySearchDocuments::class);

        parent::boot();

        // Register Livewire components (required for Filament RelationManagers)
        // $this->registerLivewireComponents();

        // Extend core Filament Resources with RelationManagers
        // $this->registerFilamentExtensions();

        $this->registerEventListeners();
        $this->registerActivityPublishing();

        $this->registerCommands();
        $this->registerSchedule();
        $this->registerRateLimiters();
        $this->sharePendingSurveys();
    }

    /**
     * A subject offered by another module ended (send or offer its survey) or will never end
     * (drop its surveys that never opened).
     */
    private function registerEventListeners(): void
    {
        // In this order: the end is marked pending before its notice waits in the queue
        Event::listen(SurveySubjectEnded::class, RememberPendingSubjectEnd::class);
        Event::listen(SurveySubjectEnded::class, OfferSurveyWhenSubjectEnds::class);
        Event::listen(SurveySubjectCancelled::class, WithdrawSurveysWhenSubjectIsCancelled::class);
    }

    /**
     * What changes the responses the activity source reports is published again for the core's
     * contract (core#774). Surveys, responses and accounts are saved from many places (services,
     * panel, plain models), so this listens to the models. A survey's responses go with it through
     * a foreign key without model events, and an account's are left behind: both are asked while
     * the rows exist and published once they are gone.
     */
    private function registerActivityPublishing(): void
    {
        $announcer = fn (): AnnouncesActivityChanges => $this->app->make(AnnouncesActivityChanges::class);

        SurveyResponseModel::created(fn (SurveyResponseModel $response) => $announcer()->responseCreated($response));
        SurveyResponseModel::updated(fn (SurveyResponseModel $response) => $announcer()->responseUpdated($response));
        SurveyResponseModel::deleted(fn (SurveyResponseModel $response) => $announcer()->responseDeleted($response));
        SurveyModel::updated(fn (SurveyModel $survey) => $announcer()->surveyUpdated($survey));

        $ofSurveys = new WeakMap;
        SurveyModel::deleting(function (SurveyModel $survey) use ($ofSurveys, $announcer): void {
            $ofSurveys[$survey] = $announcer()->responsesOfDeletedSurvey($survey);
        });
        SurveyModel::deleted(function (SurveyModel $survey) use ($ofSurveys, $announcer): void {
            $responseIds = $ofSurveys[$survey] ?? [];
            unset($ofSurveys[$survey]);
            $announcer()->surveyRemoved($responseIds);
        });

        $ofAccounts = new WeakMap;
        UserModel::forceDeleting(function (UserModel $user) use ($ofAccounts, $announcer): void {
            $ofAccounts[$user] = $announcer()->responsesOf($user);
        });
        UserModel::forceDeleted(function (UserModel $user) use ($ofAccounts, $announcer): void {
            $responseIds = $ofAccounts[$user] ?? [];
            unset($ofAccounts[$user]);
            $announcer()->accountRemoved($responseIds);
        });

        // Anonymizing keeps the account row: the core's reader is what drops its facts
        Event::listen(UserAnonymized::class, fn (UserAnonymized $event) => $announcer()->accountAnonymized($event->userId));
    }

    /**
     * The profile's surveys tab: what the person still has to answer and, for organizers, the
     * surveys of what they organize. Only computed on the profile page. The badge counts both
     * what to answer and what waits for the organizer (to send, or rejected).
     */
    private function sharePendingSurveys(): void
    {
        $userId = static function (): ?string {
            $user = auth()->user();

            return request()->route()?->getName() === 'profile.show' && $user !== null ? (string) $user->getAuthIdentifier() : null;
        };
        $pending = static fn (): ?array => ($id = $userId()) === null ? null : app(PendingSurveysQueryInterface::class)->forUser($id, now()->toDateTimeImmutable());
        $organized = static fn (): ?array => ($id = $userId()) === null ? null : app(OrganizedSurveysQueryInterface::class)->forUser($id);

        $trendsUrl = static fn (): ?string => ($id = $userId()) === null || app(TrendsService::class)->templatesFor($id) === [] ? null : route('surveys.manage.trends');

        Inertia::share('profilePendingSurveys', $pending);
        Inertia::share('profileOrganizedSurveys', $organized);
        Inertia::share('profileSurveyTrendsUrl', $trendsUrl);
        Inertia::share('profilePendingSurveysTotal', static function () use ($pending, $organized): ?int {
            $toAnswer = $pending();
            if ($toAnswer === null) {
                return null;
            }

            $waiting = array_filter($organized() ?? [], static fn (array $survey): bool => in_array($survey['status'], ['to_send', 'rejected'], true));

            return count($toAnswer) + count($waiting);
        });
    }

    /**
     * Answering pages are open to guests: limit them per IP address. Asking for a link sends
     * mail, so it is limited tighter (and per address in PublicLinkAccessService).
     */
    private function registerRateLimiters(): void
    {
        RateLimiter::for('surveys-responses', static fn (Request $request): array => [
            Limit::perMinute(20)->by('surveys-responses-minute:'.$request->ip()),
            Limit::perHour(200)->by('surveys-responses-hour:'.$request->ip()),
        ]);

        RateLimiter::for('surveys-access-links', static fn (Request $request): array => [
            Limit::perMinute(5)->by('surveys-access-links-minute:'.$request->ip()),
            Limit::perHour(30)->by('surveys-access-links-hour:'.$request->ip()),
        ]);
    }

    private function registerCommands(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                CloseDueSurveysCommand::class,
                SendSurveyRemindersCommand::class,
                SendScheduledSurveysCommand::class,
                PruneAnswerFilesCommand::class,
                AnonymizeGuestsCommand::class,
            ]);
        }
    }

    private function registerSchedule(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Closes surveys whose date has passed and forgets their guests' email addresses
            $schedule->command('surveys:close-due')
                ->everyFiveMinutes()
                ->withoutOverlapping(10);

            // Sends the subject surveys whose scheduled time has come
            $schedule->command('surveys:send-scheduled')
                ->everyFiveMinutes()
                ->withoutOverlapping(10);

            // Reminds who has not answered, once per survey, when its reminder time comes
            $schedule->command('surveys:send-reminders')
                ->hourly()
                ->withoutOverlapping(30);

            // Removes answer files left behind by responses that failed after storing them
            $schedule->command('surveys:prune-files')
                ->daily()
                ->withoutOverlapping(60);

            // Guests lose their data once the period chosen in the core's «Privacidad» page has passed
            $schedule->command('surveys:anonymize-guests')
                ->dailyAt('04:50')
                ->withoutOverlapping(60);
        });
    }

    // ============================================================
    // EXTENDING CORE FUNCTIONALITY (uncomment and adapt as needed)
    // ============================================================

    /**
     * Register dynamic relationships on core models.
     * Uses resolveRelationUsing() - the correct Laravel way to add relationships dynamically.
     * Called in register() to ensure relationships are available before Filament loads.
     *
     * Example: Add an 'items' relationship to a core model:
     *
     *     private function registerModelExtensions(): void
     *     {
     *         // resolveRelationUsing is idempotent - calling multiple times is safe
     *         CoreModel::resolveRelationUsing('items', function (CoreModel $model) {
     *             return $model->hasMany(ItemModel::class, 'core_id', 'id');
     *         });
     *     }
     *
     * Note: Don't use Model::macro() for relationships - it forwards to Query Builder.
     */

    /**
     * Register Livewire components from the module.
     * Required for Filament RelationManagers to work properly.
     *
     * Example:
     *
     *     private function registerLivewireComponents(): void
     *     {
     *         if (! class_exists(\Livewire\Livewire::class)) {
     *             return;
     *         }
     *
     *         \Livewire\Livewire::component(
     *             'modules.surveys.filament.relation-managers.items-relation-manager',
     *             ItemsRelationManager::class
     *         );
     *     }
     */

    /**
     * Extend core Filament Resources with this module's RelationManagers.
     * Uses the HasExtendableRelations trait on core Resources.
     *
     * Example:
     *
     *     private function registerFilamentExtensions(): void
     *     {
     *         if (class_exists(\App\Filament\Resources\EventResource::class)) {
     *             \App\Filament\Resources\EventResource::extendRelations([
     *                 ItemsRelationManager::class,
     *             ]);
     *         }
     *     }
     */

    /**
     * Register policies provided by this module.
     *
     * Policies created by module:make-filament-resource stay inactive until listed here:
     *
     *     return [ItemModel::class => ItemPolicy::class];
     *
     * @return array<class-string, class-string> Map of model class to policy class
     */
    public function registerPolicies(): array
    {
        return [
            SurveyModel::class => SurveyPolicy::class,
            SurveyTemplateModel::class => SurveyTemplatePolicy::class,
        ];
    }

    /**
     * Register permissions provided by this module.
     *
     * They are stored as "{module}:{name}", the key the generated policies check
     * ("surveys:items.view_any" for the example below):
     *
     *     return [
     *         new PermissionDTO(
     *             name: 'items.view_any',
     *             label: __('surveys::messages.permissions.items.view_any'),
     *             group: __('surveys::messages.title'),
     *             module: 'surveys',
     *             roles: ['editor'],
     *         ),
     *     ];
     *
     * @return array<PermissionDTO>
     */
    public function registerPermissions(): array
    {
        // Never granted or suggested to any role: each association decides who gets them
        return array_map(
            fn (string $action): PermissionDTO => new PermissionDTO(
                name: "surveys.{$action}",
                label: __("surveys::messages.permissions.{$action}"),
                group: __('surveys::messages.title'),
                description: __("surveys::messages.permissions.{$action}_description"),
                module: $this->moduleName(),
            ),
            ['manage', 'view_results', 'moderate'],
        );
    }

    /**
     * The categories of the module's mail, shown in each person's account settings (Avisos tab).
     *
     * @return list<MailCategoryDTO>
     */
    public function registerMailCategories(): array
    {
        return SurveyMailCategories::all();
    }

    /**
     * The mails the association may adapt from the panel (surveys#174): the invitation and the
     * reminder. The module's other mails go to organizers and reviewers and stay as they are.
     *
     * @return list<class-string<EditableMailInterface>>
     */
    public function registerEditableMails(): array
    {
        return [SurveyInvitationEditableMail::class, SurveyReminderEditableMail::class];
    }

    /**
     * Register navigation items provided by this module.
     *
     * @return array<NavigationItemDTO>
     */
    public function registerNavigation(): array
    {
        return [];
    }

    /**
     * Register slot components provided by this module.
     * Slots allow modules to inject Vue components into layout positions.
     *
     * @return array<SlotRegistrationDTO>
     */
    public function registerSlots(): array
    {
        return [
            new SlotRegistrationDTO(
                slot: 'profile-sections',
                component: 'components/profile/ProfilePendingSurveysSection.vue',
                module: $this->moduleName(),
                order: 40,
                dataKeys: ['profilePendingSurveys', 'profileOrganizedSurveys', 'profileSurveyTrendsUrl'],
                profileTab: [
                    'tabId' => 'surveys',
                    'icon' => 'pencil-square',
                    'labelKey' => 'surveys.profile.tab_label',
                    'badgeKey' => 'profilePendingSurveysTotal',
                ],
            ),
        ];
    }

    /**
     * Register public routes for menu item configuration.
     * Allows module routes to appear in the menu item dropdown.
     *
     * @return array<ModuleRouteDTO>
     */
    public function registerRoutes(): array
    {
        return [];
    }

    /**
     * What the module reports to the usage analytics (core >= 3.105, core#943).
     *
     * @return list<UsageEventDefinitionDTO>
     */
    public function registerUsageEvents(): array
    {
        return SurveysUsageEvents::definitions();
    }

    /**
     * Register page prefixes provided by this module.
     * Allows module Vue pages to be resolved by Inertia: module:make-vue-page writes
     * pages to resources/js/pages/Surveys/, rendered as "Surveys/<Page>".
     * With usesCoreLayout the core renders its layout around them: pages never wrap their own.
     *
     * @return array<PagePrefixDTO>
     */
    public function registerPagePrefixes(): array
    {
        return [
            new PagePrefixDTO(prefix: 'Surveys', module: $this->moduleName(), usesCoreLayout: true),
        ];
    }

    /**
     * Register Filament widgets this module adds to the dashboard.
     * Widgets created by module:make-widget only appear once listed here;
     * admins can then toggle and order them on the dashboard settings page.
     *
     * @return array<class-string<Widget>>
     */
    public function registerFilamentWidgets(): array
    {
        return [PendingSurveyReviewsWidget::class];
    }

    /**
     * Register Filament pages provided by this module (resources are discovered
     * from src/Filament/Resources).
     *
     * @return array<class-string<Page>>
     */
    public function registerFilamentPages(): array
    {
        return [SurveySettingsPage::class, SurveyTrendsPage::class];
    }

    /**
     * Register knowledge capabilities provided by this module.
     * The site guides for organizers use them, with the same rules as the profile's surveys tab.
     *
     * @return array<class-string<KnowledgeCapabilityInterface>>
     */
    public function registerKnowledgeCapabilities(): array
    {
        return [OrganizesSurveysCapability::class, HasTrendsCapability::class];
    }

    /**
     * Register calendar sources provided by this module.
     * Allows module entries to appear in the public calendars.
     *
     * @return array<class-string<CalendarEntrySourceInterface>>
     */
    public function registerCalendarSources(): array
    {
        return [];
    }

    /**
     * Whether what the module announces to the channels can still be announced when the message goes
     * out (core#1169): the general surveys.
     *
     * @return list<class-string<AnnouncedContentSourceInterface>>
     */
    public function registerAnnouncedContentSources(): array
    {
        return [SurveyAnnouncedContentSource::class];
    }

    /**
     * What other modules may learn from the surveys people answered (core#774): only responses to
     * named surveys sent to every account, as totals nobody can trace back to a restricted audience.
     *
     * @return list<class-string<ActivitySourceInterface>>
     */
    public function registerActivitySources(): array
    {
        return [ResponseActivitySource::class];
    }

    /**
     * How many surveys were answered in a period and how many responses came in, for reports
     * (core >= 3.131, core#1333): only figures, so everything that was sent and answered counts.
     *
     * @return list<class-string<PeriodTotalsSourceInterface>>
     */
    public function registerPeriodTotalsSources(): array
    {
        return [SurveysPeriodTotalsSource::class];
    }

    /**
     * What the surveys somebody muted are called now (core#1229). An older core never asks for it.
     *
     * @return list<class-string<MailSubjectTitleSourceInterface>>
     */
    public function registerMailSubjectTitleSources(): array
    {
        return [SurveyMailSubjectTitleSource::class];
    }

    /**
     * What the module keeps of people (core#1055): the surveys they were sent and answered, and
     * the ones they run.
     *
     * @return list<class-string<PersonalDataSourceInterface>>
     */
    public function registerPersonalDataSources(): array
    {
        return [ParticipationPersonalDataSource::class, OrganizationPersonalDataSource::class];
    }

    /**
     * What the privacy policy says about the module (core >= 3.128, core#1278).
     *
     * @return array<class-string<PrivacyPolicyPiecesInterface>>
     */
    public function registerPrivacyPolicyPieces(): array
    {
        return [SurveysPolicyPieces::class];
    }

    /**
     * The site search finds the open general surveys (every account or association members) whoever
     * searches may answer with their account.
     *
     * @return array<class-string<IndexedSearchSourceInterface>>
     */
    public function registerSearchSources(): array
    {
        return [SurveySearchSource::class];
    }

    /**
     * Register survey subject sources provided by this module.
     * Allows module records to be surveyed when the surveys module is installed.
     *
     * @return array<class-string<SurveySubjectSourceInterface>>
     */
    public function registerSurveySubjectSources(): array
    {
        return [];
    }

    /**
     * Get the Filament form schema for module settings.
     * Override to provide configurable settings that appear in the admin panel.
     *
     * @return array<Component>
     */
    public function getSettingsSchema(): array
    {
        // The settings live on SurveySettingsPage, open to surveys.manage instead of modules.configure
        return [];
    }
}
