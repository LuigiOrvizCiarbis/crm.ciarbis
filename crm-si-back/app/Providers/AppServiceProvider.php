<?php

namespace App\Providers;

use App\Ai\Agents\WorkspaceAssistant;
use App\Automation\AutomationRegistry;
use App\Automation\Handlers\DateTriggerHandler;
use App\Automation\Handlers\EventTriggerHandler;
use App\Automation\Handlers\InstagramCommentKeywordTriggerHandler;
use App\Automation\Handlers\InstagramPrivateReplyActionHandler;
use App\Automation\Handlers\WhatsAppFlowActionHandler;
use App\Automation\Handlers\WhatsAppFlowResponseTriggerHandler;
use App\Automation\Handlers\WhatsAppTemplateActionHandler;
use App\Models\Branch;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Invitation;
use App\Models\Message;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ScheduledMessage;
use App\Models\Tag;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppFlow;
use App\Models\WhatsAppGroup;
use App\Models\WhatsAppTemplate;
use App\Observers\ContactAutomationObserver;
use App\Observers\ConversationAutomationObserver;
use App\Observers\MercadoLibreCatalogObserver;
use App\Observers\MessageObserver;
use App\Observers\OpportunityAiOutcomeObserver;
use App\Observers\OpportunityConversionObserver;
use App\Observers\PlatformTenantObserver;
use App\Policies\BranchPolicy;
use App\Policies\ChannelPolicy;
use App\Policies\ContactPolicy;
use App\Policies\ConversationPolicy;
use App\Policies\InvitationPolicy;
use App\Policies\MessagePolicy;
use App\Policies\OpportunityPolicy;
use App\Policies\PipelinePolicy;
use App\Policies\PipelineStagePolicy;
use App\Policies\RolePolicy;
use App\Policies\ScheduledMessagePolicy;
use App\Policies\TagPolicy;
use App\Policies\TaskPolicy;
use App\Policies\UserPolicy;
use App\Policies\WhatsAppFlowPolicy;
use App\Policies\WhatsAppGroupPolicy;
use App\Policies\WhatsAppTemplatePolicy;
use App\Services\Ai\Assistant\AssistantUsageMeter;
use App\Services\Observability\Langfuse\AgentTracing;
use App\Services\Observability\Langfuse\LangfuseTracer;
use App\Support\CurrentWorkspace;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Events\StepCompleted;
use Sentry\Laravel\Integration;
use Sentry\State\Scope;
use Spatie\Permission\Models\Role;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(CurrentWorkspace::class, fn () => new CurrentWorkspace);
        $this->app->singleton(LangfuseTracer::class, fn () => LangfuseTracer::fromConfig(config('langfuse')));
        $this->app->singleton(AgentTracing::class);
        $this->app->singleton(AutomationRegistry::class, fn ($app) => new AutomationRegistry(
            triggers: [
                new EventTriggerHandler('contact.created', 'Contacto creado', 'contact'),
                new EventTriggerHandler('contact.field_changed', 'Campo de contacto modificado', 'contact', true),
                new EventTriggerHandler('conversation.created', 'Conversación creada', 'conversation'),
                new EventTriggerHandler('conversation.stage_changed', 'Etapa de conversación modificada', 'conversation'),
                new EventTriggerHandler('conversation.status_changed', 'Estado de conversación modificado', 'conversation'),
                new InstagramCommentKeywordTriggerHandler,
                new DateTriggerHandler,
                new WhatsAppFlowResponseTriggerHandler,
            ],
            actions: [
                $app->make(WhatsAppTemplateActionHandler::class),
                $app->make(InstagramPrivateReplyActionHandler::class),
                $app->make(WhatsAppFlowActionHandler::class),
            ],
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        DB::prohibitDestructiveCommands(
            (bool) env('DB_PROHIBIT_DESTRUCTIVE_COMMANDS', false)
                && ! $this->app->environment('testing')
        );

        \App\Support\StagingFakeExternal::register();

        Message::observe(MessageObserver::class);
        Contact::observe(ContactAutomationObserver::class);
        Tenant::observe(PlatformTenantObserver::class);
        Conversation::observe(ConversationAutomationObserver::class);
        Opportunity::observe(OpportunityConversionObserver::class);
        Opportunity::observe(OpportunityAiOutcomeObserver::class);
        Product::observe(MercadoLibreCatalogObserver::class);
        ProductVariant::observe(MercadoLibreCatalogObserver::class);

        // Rate limit del endpoint público de webhooks entrantes: por api key
        // (varios tenants pueden compartir IP), con fallback a IP si no vino la key.
        RateLimiter::for('incoming-webhooks', fn (Request $request) => Limit::perMinute(60)
            ->by($request->header('X-Api-Key') ?: $request->ip()));

        // Reintento manual de preview de link: dispara un fetch síncrono a una
        // URL externa por request, así que se limita por usuario para no
        // habilitar un uso como proxy de fetch arbitrario.
        RateLimiter::for('link-preview', fn (Request $request) => Limit::perMinute(20)
            ->by($request->user()?->id ?: $request->ip()));

        // Borradores del calificador (contexto y criterios): cada uno es una
        // llamada paga con la key del cliente.
        RateLimiter::for('ai-drafts', fn (Request $request) => Limit::perMinute(10)
            ->by($request->user()?->id ?: $request->ip()));

        // Cada turno del asistente interno es una llamada paga (o CPU de
        // Ollama): se limita por usuario.
        RateLimiter::for('ai-assistant', fn (Request $request) => Limit::perMinute((int) config('services.ai.assistant.per_minute_per_user', 10))
            ->by($request->user()?->id ?: $request->ip()));

        // Dictado por voz: límite propio, para que transcribir no le quite
        // turnos al chat (cada dictado suele ir seguido de un mensaje).
        RateLimiter::for('ai-assistant-transcription', fn (Request $request) => Limit::perMinute((int) config('services.ai.assistant.per_minute_per_user', 10))
            ->by($request->user()?->id ?: $request->ip()));

        // Uso del asistente por paso completado, no al final del turno: así se
        // registra también lo consumido cuando el stream falla o el usuario lo
        // corta a mitad de camino.
        Event::listen(function (StepCompleted $event): void {
            if ($event->agent instanceof WorkspaceAssistant) {
                app(AssistantUsageMeter::class)->record((int) $event->agent->user->tenant_id, $event->response->usage);
            }
        });

        // Traces de IA a Langfuse: los agentes de laravel/ai se trazan por
        // eventos, y lo acumulado se envía recién al terminar cada job o
        // request, después de responderle al cliente.
        Event::subscribe(AgentTracing::class);
        Queue::after(fn () => app(LangfuseTracer::class)->flush());
        // Un intento que lanza y se reintenta no pasa por after ni failing.
        Queue::exceptionOccurred(fn () => app(LangfuseTracer::class)->flush());
        Queue::failing(fn () => app(LangfuseTracer::class)->flush());
        $this->app->terminating(fn () => app(LangfuseTracer::class)->flush());

        Gate::policy(Branch::class, BranchPolicy::class);
        Gate::policy(Channel::class, ChannelPolicy::class);
        Gate::policy(Contact::class, ContactPolicy::class);
        Gate::policy(Conversation::class, ConversationPolicy::class);
        Gate::policy(Invitation::class, InvitationPolicy::class);
        Gate::policy(Message::class, MessagePolicy::class);
        Gate::policy(Opportunity::class, OpportunityPolicy::class);
        Gate::policy(PipelineStage::class, PipelineStagePolicy::class);
        Gate::policy(Pipeline::class, PipelinePolicy::class);
        Gate::policy(Role::class, RolePolicy::class);
        Gate::policy(ScheduledMessage::class, ScheduledMessagePolicy::class);
        Gate::policy(Tag::class, TagPolicy::class);
        Gate::policy(Task::class, TaskPolicy::class);
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(WhatsAppGroup::class, WhatsAppGroupPolicy::class);
        Gate::policy(WhatsAppTemplate::class, WhatsAppTemplatePolicy::class);
        Gate::policy(WhatsAppFlow::class, WhatsAppFlowPolicy::class);

        // Owner bypasses every gate within their tenant.
        //
        // The bypass is keyed by tenants.owner_role_id, not by role name. This
        // lets workspaces rename the seeded "Owner" role (e.g. "Dueño") without
        // losing the bypass. We must keep the bypass scoped to the owner's
        // tenant; otherwise an Owner could touch tenant-scoped resources (e.g.
        // Spatie roles, which are not covered by the BelongsToTenant global
        // scope) that belong to other tenants simply by guessing their primary
        // key.
        Gate::before(function (?User $user, string $ability, array $arguments = []) {
            if ($user === null) {
                return null;
            }

            if (! $user->isTenantOwner()) {
                return null;
            }

            $ownerRoleId = $user->tenant?->owner_role_id;

            foreach ($arguments as $argument) {
                if (is_object($argument) && property_exists($argument, 'tenant_id') === false && ! isset($argument->tenant_id)) {
                    continue;
                }

                if (is_object($argument) && isset($argument->tenant_id) && (int) $argument->tenant_id !== (int) $user->tenant_id) {
                    return null;
                }
            }

            // Hard guard: even an Owner cannot rename or delete the Owner role
            // itself. Returning false here short-circuits the gate; without it,
            // the bypass above would let the action through.
            if (in_array($ability, ['update', 'delete', 'syncPermissions'], true)) {
                foreach ($arguments as $argument) {
                    if ($argument instanceof Role && (int) $argument->id === (int) $ownerRoleId) {
                        return false;
                    }
                }
            }

            return true;
        });

        Gate::define('viewPulse', function (?User $user) {
            if (app()->environment('local')) {
                return true;
            }

            $key = config('app.pulse_key');

            if ($key && request()->query('key') === $key) {
                session()->put('pulse_authorized', true);
            }

            return session()->get('pulse_authorized', false);
        });

        $this->configureSentryUserContext();
    }

    /**
     * Adjunta el usuario autenticado y su tenant a cada evento de Sentry.
     * Esto es lo que permite, ante un error reportado, saber qué cliente
     * (tenant) y qué usuario lo sufrió — clave para soporte. No envía PII
     * extra: solo id, email y name del propio usuario logueado.
     */
    private function configureSentryUserContext(): void
    {
        if (! app()->bound('sentry')) {
            return;
        }

        Event::listen(function (Authenticated $event): void {
            $user = $event->user;

            Integration::configureScope(static function (Scope $scope) use ($user): void {
                $scope->setUser([
                    'id' => $user->id,
                    'email' => $user->email ?? null,
                    'name' => $user->name ?? null,
                ]);

                if (isset($user->tenant_id)) {
                    $scope->setTag('tenant_id', (string) $user->tenant_id);
                }
            });
        });
    }
}
