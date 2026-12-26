<?php

use App\Http\Controllers\Api\ActivityController;
use App\Http\Controllers\Api\AiConfigController;
use App\Http\Controllers\Api\AiPromptOptimizationController;
use App\Http\Controllers\Api\AiSchedulingConfigController;
use App\Http\Controllers\Api\AiWebsiteContextController;
use App\Http\Controllers\Api\AssistantChatController;
use App\Http\Controllers\Api\AssistantConversationController;
use App\Http\Controllers\Api\AssistantFeedbackController;
use App\Http\Controllers\Api\AssistantTranscriptionController;
use App\Http\Controllers\Api\AutomationController;
use App\Http\Controllers\Api\AutomationRunController;
use App\Http\Controllers\Api\BillingConfigController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\BroadcastCampaignController;
use App\Http\Controllers\Api\ChannelController;
use App\Http\Controllers\Api\ChannelPermissionController;
use App\Http\Controllers\Api\ChatAppearanceController;
use App\Http\Controllers\Api\ContactAvatarController;
use App\Http\Controllers\Api\ContactBlockController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\ContactFieldController;
use App\Http\Controllers\Api\ContactHistoryController;
use App\Http\Controllers\Api\ContactImportController;
use App\Http\Controllers\Api\ContactOriginController;
use App\Http\Controllers\Api\ContactPriorityController;
use App\Http\Controllers\Api\ContactTableLayoutController;
use App\Http\Controllers\Api\ContactTimelineController;
use App\Http\Controllers\Api\ConversationAdController;
use App\Http\Controllers\Api\ConversationBulkController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\ConversationTranslationController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DocumentExtractionController;
use App\Http\Controllers\Api\GoogleCalendarAvailabilityBlockController;
use App\Http\Controllers\Api\GoogleCalendarConnectionController;
use App\Http\Controllers\Api\GoogleCalendarEventController;
use App\Http\Controllers\Api\IncomingWebhookController;
use App\Http\Controllers\Api\InstagramCommentController;
use App\Http\Controllers\Api\InvitationController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\InvoiceRecurrenceController;
use App\Http\Controllers\Api\LeadQualificationController;
use App\Http\Controllers\Api\LinkPreviewController;
use App\Http\Controllers\Api\LocalityController;
use App\Http\Controllers\Api\MailIntakeController;
use App\Http\Controllers\Api\ManualAiDraftController;
use App\Http\Controllers\Api\MediaAssetController;
use App\Http\Controllers\Api\MediaAssetDownloadController;
use App\Http\Controllers\Api\MercadoLibreCatalogController;
use App\Http\Controllers\Api\MercadoLibreConnectionController;
use App\Http\Controllers\Api\MercadoPagoConfigController;
use App\Http\Controllers\Api\MercadoPagoWebhookController;
use App\Http\Controllers\Api\MessageAiFeedbackController;
use App\Http\Controllers\Api\MessageCostController;
use App\Http\Controllers\Api\MessageAiInterventionReasonController;
use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\Api\MessageForwardController;
use App\Http\Controllers\Api\MessageHotkeyController;
use App\Http\Controllers\Api\MessageMediaController;
use App\Http\Controllers\Api\MessageReactionController;
use App\Http\Controllers\Api\MessageTranslationController;
use App\Http\Controllers\Api\MyDayController;
use App\Http\Controllers\Api\NavigationLabelController;
use App\Http\Controllers\Api\NoteController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OpportunityController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\PipelineAiQualifierController;
use App\Http\Controllers\Api\PipelineController;
use App\Http\Controllers\Api\PipelineStageController;
use App\Http\Controllers\Api\PlanController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProductFieldController;
use App\Http\Controllers\Api\ProductImportController;
use App\Http\Controllers\Api\ProductMercadoLibreController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\OutsideWindowController;
use App\Http\Controllers\Api\ConversationSummaryController;
use App\Http\Controllers\Api\GifController;
use App\Http\Controllers\Api\StickerController;
use App\Http\Controllers\Api\ScheduledMessageController;
use App\Http\Controllers\Api\SidebarPreferenceController;
use App\Http\Controllers\Api\SuggestedContactFieldController;
use App\Http\Controllers\Api\TagController;
use App\Http\Controllers\Api\TaskAiBookingController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\WebhookEndpointController;
use App\Http\Controllers\Api\WhatsAppCheckoutController;
use App\Http\Controllers\Api\WhatsAppCheckoutInstallController;
use App\Http\Controllers\Api\WhatsAppFlowController;
use App\Http\Controllers\Api\WhatsAppGroupController;
use App\Http\Controllers\Api\WhatsAppGroupInvitationController;
use App\Http\Controllers\Api\WhatsAppTemplateController;
use App\Http\Controllers\Api\WooCommerceConfigController;
use App\Http\Controllers\Api\WooCommerceWebhookController;
use App\Http\Controllers\Api\WorkspaceController;
use App\Http\Controllers\Api\ZonaPropConfigController;
use App\Http\Controllers\FacebookDataDeletionController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\InstagramController;
use App\Http\Controllers\MailController;
use App\Http\Controllers\MessengerController;
use App\Http\Controllers\WhatsAppController;
use App\Http\Controllers\WhatsAppFlowEndpointController;
use App\Http\Resources\UserResource;
use App\Models\Invitation;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\ConversationBulk\ConversationBulkActions;
use App\Support\ProductFieldProvisioner;
use App\Support\RolePayload;
use App\Support\RoleProvisioner;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;

// Health check profundo (DB + Redis). 200 = ok, 503 = degraded.
// En el grupo `api` (sin StartSession): no depende de la sesión Redis, así que
// responde rápido incluso con Redis caído y puede reportar el 503 correctamente.
// Lo consumen el healthcheck de Docker y el uptime externo (Better Stack).
Route::get('health', HealthController::class);

Route::post('login', function (Request $request): JsonResponse {
    $request->validate([
        'email' => 'required|email',
        'password' => 'required',
    ]);

    $user = User::where('email', $request->email)->first();

    if (! $user || ! Hash::check($request->password, $user->password)) {
        return response()->json(['message' => 'Credenciales inválidas'], 401);
    }

    app(PermissionRegistrar::class)->setPermissionsTeamId($user->tenant_id);
    $role = $user->roles()->where('roles.tenant_id', $user->tenant_id)->first();

    // El nombre del token queda como identificador legible en la lista de
    // sesiones del perfil (GET /api/profile/sessions); IP/UA se guardan aparte
    // porque Sanctum no los trackea de fábrica.
    $userAgent = (string) $request->userAgent();
    $newAccessToken = $user->createToken(
        $userAgent !== '' ? Str::limit($userAgent, 255, '') : 'api-token'
    );
    $newAccessToken->accessToken->forceFill([
        'ip_address' => $request->ip(),
        'user_agent' => $userAgent,
    ])->save();
    $token = $newAccessToken->plainTextToken;

    return response()->json([
        'token' => $token,
        'user' => new UserResource($user->load(['tenant:id,name,owner_role_id,plan_id,trial_ends_at,navigation_labels,sidebar_width,chat_list_extra_field,timezone', 'tenant.plan:id,key,name'])),
        'role' => RolePayload::transform($role, $user->tenant),
        'permissions' => $user->getAllPermissions()->pluck('name')->values(),
        'email_verified' => $user->hasVerifiedEmail(),
    ]);
});

Route::post('register', function (Request $request): JsonResponse {
    $request->validate([
        'name' => 'required|string|max:255',
        'email' => 'required|email|unique:users,email',
        'password' => ['required', 'confirmed', PasswordRule::min(8)],
        'invitation_token' => ['nullable', 'string', 'size:64'],
    ]);

    $invitation = null;
    $tenant = null;
    $roleName = 'Owner';
    $isNewTenant = true;

    // If invitation token provided, join existing tenant
    if ($request->invitation_token) {
        $invitation = Invitation::withoutGlobalScope(TenantScope::class)
            ->with('tenant')
            ->where('token', $request->invitation_token)
            ->first();

        if (! $invitation || $invitation->isAccepted() || $invitation->isExpired()) {
            return response()->json(['message' => 'La invitación no es válida o ha expirado.'], 422);
        }

        if ($invitation->email !== $request->email) {
            return response()->json(['message' => 'El email no coincide con la invitación.'], 422);
        }

        $tenant = $invitation->tenant;
        $roleName = $invitation->role_name ?? 'Admin';
        $isNewTenant = false;
    }

    // Tenant creation, user creation, provisioning and role syncing must all
    // succeed together — otherwise a mid-flow failure would leave a
    // partially-provisioned tenant/user persisted. Wrap them in a transaction so
    // any failure rolls the whole registration back.
    [$tenant, $user] = DB::transaction(function () use ($request, $tenant, $isNewTenant, $roleName): array {
        if ($isNewTenant) {
            $tenant = Tenant::create([
                'name' => $request->name."'s Workspace",
                'trial_ends_at' => now()->addDays(14),
            ]);
        }

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'tenant_id' => $tenant->id,
        ]);

        TenantMembership::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'joined_at' => now(),
        ]);

        if ($isNewTenant) {
            app(RoleProvisioner::class)->provisionDefaultRoles($tenant);
            app(ProductFieldProvisioner::class)->seedDefaults($tenant);
        }

        app(PermissionRegistrar::class)->setPermissionsTeamId($tenant->id);
        $user->syncRoles([$roleName]);

        return [$tenant, $user];
    });

    // El registro no debe fallar si el proveedor de email está caído.
    try {
        $user->sendEmailVerificationNotification();
    } catch (Throwable $e) {
        Log::error('register-verification-email-failed', [
            'user_id' => $user->id,
            'email' => $user->email,
            'error' => $e->getMessage(),
        ]);
    }
    // Mark invitation as accepted
    if ($invitation) {
        $invitation->update(['accepted_at' => now()]);
    }

    $role = $user->roles()->where('roles.tenant_id', $tenant->id)->first();
    $userAgent = (string) $request->userAgent();
    $newAccessToken = $user->createToken(
        $userAgent !== '' ? Str::limit($userAgent, 255, '') : 'api-token'
    );
    $newAccessToken->accessToken->forceFill([
        'ip_address' => $request->ip(),
        'user_agent' => $userAgent,
    ])->save();
    $token = $newAccessToken->plainTextToken;

    return response()->json([
        'token' => $token,
        'user' => new UserResource($user->load(['tenant:id,name,owner_role_id,plan_id,trial_ends_at,navigation_labels,sidebar_width,chat_list_extra_field,timezone', 'tenant.plan:id,key,name'])),
        'role' => RolePayload::transform($role, $tenant->fresh()),
        'permissions' => $user->getAllPermissions()->pluck('name')->values(),
        'email_verified' => false,
        'message' => 'Cuenta creada. Por favor verifica tu email.',
    ], 201);
});

// Verificar email con link firmado
Route::get('email/verify/{id}/{hash}', function (Request $request, $id, $hash): JsonResponse|RedirectResponse {
    $user = User::findOrFail($id);

    // Verificar que el hash coincide
    if (! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
        if ($request->wantsJson() || $request->is('api/*')) {
            return response()->json(['message' => 'Link de verificación inválido'], 400);
        }
        $frontendUrl = config('app.frontend_url', 'http://localhost:3000');

        return redirect($frontendUrl.'/verify-email/confirm?error=invalid');
    }

    // Verificar la firma y expiración
    $expires = $request->query('expires');
    $signature = $request->query('signature');
    $appKey = config('app.key');

    $expectedSignature = hash_hmac('sha256', "{$id}/{$hash}?expires={$expires}", $appKey);

    if (! hash_equals($expectedSignature, $signature) || now()->timestamp > (int) $expires) {
        if ($request->wantsJson() || $request->is('api/*')) {
            return response()->json(['message' => 'El link de verificación ha expirado o es inválido'], 400);
        }
        $frontendUrl = config('app.frontend_url', 'http://localhost:3000');

        return redirect($frontendUrl.'/verify-email/confirm?error=expired');
    }

    if ($user->hasVerifiedEmail()) {
        if ($request->wantsJson() || $request->is('api/*')) {
            return response()->json(['message' => 'Email ya verificado', 'already' => true]);
        }
        $frontendUrl = config('app.frontend_url', 'http://localhost:3000');

        return redirect($frontendUrl.'/verify-email/confirm?already=true');
    }

    $user->markEmailAsVerified();
    event(new Verified($user));

    if ($request->wantsJson() || $request->is('api/*')) {
        return response()->json(['message' => 'Email verificado exitosamente', 'success' => true]);
    }

    $frontendUrl = config('app.frontend_url', 'http://localhost:3000');

    return redirect($frontendUrl.'/verify-email/confirm?success=true');
})->name('verification.verify');

// Reenviar email de verificación
Route::post('email/resend', function (Request $request) {
    $request->validate([
        'email' => 'required|email|exists:users,email',
    ]);

    $user = User::where('email', $request->email)->first();

    if ($user->hasVerifiedEmail()) {
        return response()->json(['message' => 'El email ya está verificado'], 400);
    }

    $user->sendEmailVerificationNotification();

    return response()->json([
        'message' => 'Email de verificación reenviado',
    ]);
});

// Cambiar email (si se equivocó al registrarse)
Route::middleware('auth:sanctum')->post('email/change', function (Request $request): JsonResponse {
    $request->validate([
        'email' => 'required|email|unique:users,email',
        'password' => 'required',
    ]);

    $user = $request->user();

    // Verificar contraseña
    if (! Hash::check($request->password, $user->password)) {
        return response()->json(['message' => 'Contraseña incorrecta'], 401);
    }

    // Cambiar email y marcar como no verificado
    $user->email = $request->email;
    $user->email_verified_at = null;
    $user->save();

    // Enviar nuevo email de verificación
    $user->sendEmailVerificationNotification();

    return response()->json([
        'user' => $user,
        'message' => 'Email actualizado. Por favor verifica el nuevo email.',
    ]);
});

Route::post('forgot-password', function (Request $request): JsonResponse {
    $request->validate([
        'email' => 'required|email|exists:users,email',
    ]);

    $status = Password::sendResetLink(
        $request->only('email')
    );

    if ($status === Password::RESET_LINK_SENT) {
        return response()->json([
            'message' => 'Te hemos enviado un correo con instrucciones para restablecer tu contraseña',
        ]);
    }

    return response()->json([
        'message' => 'No pudimos enviar el correo. Intenta de nuevo.',
    ], 400);
});

Route::post('reset-password', function (Request $request) {
    $request->validate([
        'token' => 'required',
        'email' => 'required|email',
        'password' => ['required', 'confirmed', PasswordRule::min(8)],
    ]);

    $status = Password::reset(
        $request->only('email', 'password', 'password_confirmation', 'token'),
        function ($user, $password) {
            $user->forceFill([
                'password' => Hash::make($password),
            ])->save();
        }
    );

    if ($status === Password::PASSWORD_RESET) {
        return response()->json([
            'message' => 'Contraseña restablecida exitosamente',
        ]);
    }

    return response()->json([
        'message' => 'No se pudo restablecer la contraseña. El enlace puede haber expirado.',
    ], 400);
});

Route::middleware('auth:sanctum')->group(function () {

    Route::get('workspaces', [WorkspaceController::class, 'index']);
    Route::post('workspaces', [WorkspaceController::class, 'store']);
    Route::patch('workspaces/{workspace}', [WorkspaceController::class, 'update']);
    Route::delete('workspaces/{workspace}', [WorkspaceController::class, 'destroy']);
    Route::post('workspaces/{workspace}/restore', [WorkspaceController::class, 'restore']);
    Route::post('workspaces/{workspace}/leave', [WorkspaceController::class, 'leave']);
    Route::get('workspaces/{workspace}/audit', [WorkspaceController::class, 'audit']);
    Route::delete('workspaces/{workspace}/members/{user}', [WorkspaceController::class, 'removeMember']);

    Route::get('broadcasts', [BroadcastCampaignController::class, 'index']);
    Route::get('broadcasts/{id}/results', [BroadcastCampaignController::class, 'results']);
    Route::get('broadcasts/{id}/recipients', [BroadcastCampaignController::class, 'recipients']);
    Route::get('broadcasts/{id}/recipients/contact-ids', [BroadcastCampaignController::class, 'recipientContactIds']);
    Route::get('broadcasts/{id}/recipients/{recipientId}', [BroadcastCampaignController::class, 'recipient']);
    Route::post('broadcasts/estimate', [BroadcastCampaignController::class, 'estimate']);
    Route::post('broadcasts', [BroadcastCampaignController::class, 'store']);

    Route::get('user', function (Request $request): JsonResponse {
        $user = $request->user()->load(['tenant:id,name,owner_role_id,plan_id,trial_ends_at,navigation_labels,sidebar_width,chat_list_extra_field,timezone', 'tenant.plan:id,key,name']);
        $role = $user->roles()->where('roles.tenant_id', $user->tenant_id)->first();
        $workspaceRoles = DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_id', $user->id)->where('model_has_roles.model_type', User::class)
            ->pluck('roles.name', 'model_has_roles.tenant_id');
        $workspaces = $user->activeMemberships()->with('tenant.plan')->get()->map(fn ($membership) => [
            'id' => $membership->tenant_id,
            'name' => $membership->tenant->name,
            'role' => $workspaceRoles->get($membership->tenant_id),
            'branch_id' => $membership->branch_id,
            'trial_ends_at' => $membership->tenant->trial_ends_at,
            'plan' => $membership->tenant->plan ? [
                'key' => $membership->tenant->plan->key,
                'name' => $membership->tenant->plan->name,
            ] : null,
        ])->values();

        return response()->json([
            'user' => new UserResource($user),
            'role' => RolePayload::transform($role, $user->tenant),
            'permissions' => $user->getAllPermissions()->pluck('name')->values(),
            'workspaces' => $workspaces,
        ]);
    });

    Route::post('logout', function (Request $request): JsonResponse {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Sesión cerrada']);
    });

    Route::put('navigation-labels', [NavigationLabelController::class, 'update']);
    Route::put('workspace/sidebar-width', [SidebarPreferenceController::class, 'updateTenant']);
    Route::put('workspace/chat-list-extra-field', [SidebarPreferenceController::class, 'updateTenantChatListExtraField']);

    Route::get('dashboard/metrics', [DashboardController::class, 'metrics']);
    Route::get('dashboard/goals', [DashboardController::class, 'goals']);
    Route::put('dashboard/goals', [DashboardController::class, 'updateGoals']);
    Route::get('dashboard/branches', [DashboardController::class, 'branches']);
    Route::get('dashboard/sellers', [DashboardController::class, 'sellers']);
    Route::get('dashboard/broadcasts', [DashboardController::class, 'broadcasts']);
    Route::get('dashboard/message-costs', [MessageCostController::class, 'index']);
    Route::get('message-rates', [MessageCostController::class, 'rates']);
    Route::put('message-rates', [MessageCostController::class, 'updateRates']);

    // Prioridades del cliente (pestaña Prioritarios) y minutos de Demorados.
    Route::get('contact-priorities', [ContactPriorityController::class, 'index']);
    Route::post('contact-priorities', [ContactPriorityController::class, 'store']);
    Route::put('contact-priorities/{contactPriority}', [ContactPriorityController::class, 'update']);
    Route::delete('contact-priorities/{contactPriority}', [ContactPriorityController::class, 'destroy']);
    Route::put('chat-settings/delay', [ContactPriorityController::class, 'updateDelay']);

    // Apariencia de los chats (globos y fondo) por chat, canal, vista o general; capa de la empresa y propia.
    Route::get('chat-appearance', [ChatAppearanceController::class, 'index']);
    Route::put('chat-appearance', [ChatAppearanceController::class, 'upsert']);
    Route::post('chat-appearance/reset', [ChatAppearanceController::class, 'reset']);
    Route::post('chat-appearance/images', [ChatAppearanceController::class, 'uploadImage'])->middleware('throttle:20,1');

    Route::get('tags/{tag}/usage', [TagController::class, 'usage']);
    Route::apiResource('tags', TagController::class);
    Route::post('products/import', [ProductController::class, 'import']);
    Route::post('products/import/preview', [ProductImportController::class, 'preview']);
    Route::post('products/import/queue', [ProductImportController::class, 'queue']);
    Route::get('products/import/{productImport}', [ProductImportController::class, 'show']);
    Route::post('products/import/{productImport}/cancel', [ProductImportController::class, 'cancel']);
    Route::get('products/import/{productImport}/errors', [ProductImportController::class, 'errors']);
    Route::get('product-fields', [ProductFieldController::class, 'index']);
    Route::post('product-fields/reorder', [ProductFieldController::class, 'reorder']);
    Route::post('product-fields', [ProductFieldController::class, 'store']);
    Route::put('product-fields/{product_field}', [ProductFieldController::class, 'update']);
    Route::delete('product-fields/{product_field}', [ProductFieldController::class, 'destroy']);
    Route::get('products/{product}/mercadolibre', [ProductMercadoLibreController::class, 'show']);
    Route::put('products/{product}/mercadolibre', [ProductMercadoLibreController::class, 'update']);
    Route::apiResource('products', ProductController::class);

    Route::apiResource('branches', BranchController::class);
    Route::get('branches/{branch}/stats', [BranchController::class, 'stats']);

    Route::get('users', [UserController::class, 'index']);
    Route::get('users/{user}', [UserController::class, 'show']);
    Route::patch('users/{user}/role', [UserController::class, 'assignRole']);
    Route::patch('users/{user}/branch', [UserController::class, 'assignBranch']);

    Route::put('profile', [ProfileController::class, 'update']);
    Route::put('profile/password', [ProfileController::class, 'updatePassword']);
    Route::put('profile/preferences', [ProfileController::class, 'updatePreferences']);
    Route::put('profile/notification-preferences', [ProfileController::class, 'updateNotificationPreferences']);
    Route::put('profile/dashboard-order', [ProfileController::class, 'updateDashboardOrder']);
    Route::put('profile/chats-channels', [ProfileController::class, 'updateChatsChannels']);
    Route::put('profile/sidebar', [SidebarPreferenceController::class, 'updateUser']);
    Route::put('profile/task-view-preferences', [ProfileController::class, 'updateTaskViewPreferences']);

    Route::get('my-day', MyDayController::class);
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::post('notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('notifications/read-group', [NotificationController::class, 'markGroupRead']);
    Route::post('notifications/{id}/read', [NotificationController::class, 'markRead'])->whereNumber('id');
    Route::post('profile/avatar', [ProfileController::class, 'uploadAvatar']);
    Route::delete('profile/avatar', [ProfileController::class, 'deleteAvatar']);
    Route::get('profile/sessions', [ProfileController::class, 'sessions']);
    Route::delete('profile/sessions/{tokenId}', [ProfileController::class, 'revokeSession']);
    Route::delete('profile/sessions', [ProfileController::class, 'revokeOtherSessions']);

    Route::get('roles', [RoleController::class, 'index']);
    Route::post('roles', [RoleController::class, 'store']);
    Route::get('roles/{role}', [RoleController::class, 'show']);
    Route::patch('roles/{role}', [RoleController::class, 'update']);
    Route::delete('roles/{role}', [RoleController::class, 'destroy']);
    Route::post('roles/{role}/permissions', [RoleController::class, 'syncPermissions']);

    Route::get('permissions', [PermissionController::class, 'index']);

    Route::get('automations/metadata', [AutomationController::class, 'metadata']);
    Route::get('automations', [AutomationController::class, 'index']);
    Route::post('automations', [AutomationController::class, 'store']);
    Route::get('automations/{automation}', [AutomationController::class, 'show']);
    Route::put('automations/{automation}', [AutomationController::class, 'update']);
    Route::delete('automations/{automation}', [AutomationController::class, 'destroy']);
    Route::post('automations/{automation}/activate', [AutomationController::class, 'activate']);
    Route::post('automations/{automation}/pause', [AutomationController::class, 'pause']);
    Route::post('automations/{automation}/preview', [AutomationController::class, 'preview']);
    Route::get('automations/{automation}/runs', [AutomationController::class, 'runs']);
    Route::get('automation-runs/{run}', [AutomationRunController::class, 'show']);
    Route::post('automation-runs/{run}/retry', [AutomationRunController::class, 'retry']);

    // Lectura autenticada de un archivo del espacio. Se declara antes que las
    // rutas genéricas de media-assets porque no comparte su permiso: un adjunto
    // de contacto se autoriza como el contacto, no con automations.manage.
    Route::get('media-assets/{mediaAsset}/meta', [MediaAssetDownloadController::class, 'meta']);
    Route::get('media-assets/{mediaAsset}/download', [MediaAssetDownloadController::class, 'download']);

    Route::get('media-assets', [MediaAssetController::class, 'index']);
    Route::post('media-assets', [MediaAssetController::class, 'store']);
    Route::delete('media-assets/{mediaAsset}', [MediaAssetController::class, 'destroy']);

    Route::get('contacts', [ContactController::class, 'index']);
    Route::get('contacts/summary', [ContactController::class, 'summary']);
    Route::get('contacts/stage-counts', [ContactController::class, 'stageCounts']);
    Route::get('contacts/origin-counts', [ContactController::class, 'originCounts']);
    Route::get('contacts/locate', [ContactController::class, 'locate']);
    Route::get('contacts/table-layout', [ContactTableLayoutController::class, 'show']);
    Route::put('contacts/table-layout', [ContactTableLayoutController::class, 'update']);
    Route::delete('contacts/table-layout', [ContactTableLayoutController::class, 'destroy']);
    Route::put('contacts/table-layout/default', [ContactTableLayoutController::class, 'updateDefault']);
    Route::put('contacts/list-state', [ContactTableLayoutController::class, 'updateListState']);
    Route::get('contact-origins', [ContactOriginController::class, 'index']);
    Route::post('contact-origins', [ContactOriginController::class, 'store']);
    Route::put('contact-origins/{contactOrigin}', [ContactOriginController::class, 'update']);
    Route::delete('contact-origins/{contactOrigin}', [ContactOriginController::class, 'destroy']);
    Route::post('contacts', [ContactController::class, 'store']);
    Route::post('contacts/import', [ContactController::class, 'import']);
    Route::post('contacts/import/preview', [ContactImportController::class, 'preview']);
    Route::post('contacts/import/queue', [ContactImportController::class, 'queue']);
    Route::get('contacts/import/{productImport}', [ContactImportController::class, 'show']);
    Route::post('contacts/import/{productImport}/cancel', [ContactImportController::class, 'cancel']);
    Route::get('contacts/import/{productImport}/errors', [ContactImportController::class, 'errors']);
    Route::post('contacts/bulk-tags', [ContactController::class, 'bulkTags']);
    Route::post('contacts/bulk-fields', [ContactController::class, 'bulkFields']);
    Route::post('contacts/bulk-type', [ContactController::class, 'bulkType']);
    Route::post('contacts/bulk-stage', [ContactController::class, 'bulkStage']);
    Route::get('contacts/{contact}', [ContactController::class, 'show']);
    Route::put('contacts/{contact}', [ContactController::class, 'update']);
    Route::delete('contacts/{contact}', [ContactController::class, 'destroy']);
    Route::post('contacts/{contact}/avatar', [ContactAvatarController::class, 'store']);
    Route::delete('contacts/{contact}/avatar', [ContactAvatarController::class, 'destroy']);
    Route::put('contacts/{contact}/priority', [ContactPriorityController::class, 'setContactPriority']);
    Route::post('contacts/{contact}/block', [ContactBlockController::class, 'store']);
    Route::delete('contacts/{contact}/block', [ContactBlockController::class, 'destroy']);
    // Extracción de datos desde documentos. El upload es propio del contacto:
    // el genérico /media-assets exige automations.manage, que el rol operativo
    // no tiene, y abrirlo permitiría subir archivos sin vínculo con un contacto.
    Route::post('contacts/{contact}/documents', [DocumentExtractionController::class, 'upload']);
    Route::post('contacts/{contact}/extractions', [DocumentExtractionController::class, 'store']);
    Route::get('contacts/{contact}/extractions/{extraction}', [DocumentExtractionController::class, 'show']);
    Route::post('contacts/{contact}/extractions/{extraction}/confirm', [DocumentExtractionController::class, 'confirm']);
    Route::get('contacts/{contact}/history', [ContactHistoryController::class, 'show']);
    Route::get('contacts/{contact}/timeline', [ContactTimelineController::class, 'show']);
    Route::post('contacts/{contact}/tags', [TagController::class, 'attachToContact']);
    Route::delete('contacts/{contact}/tags/{tag}', [TagController::class, 'detachFromContact']);

    Route::get('contact-fields', [ContactFieldController::class, 'index']);
    Route::post('contact-fields', [ContactFieldController::class, 'store']);
    Route::put('contact-fields/{contact_field}', [ContactFieldController::class, 'update']);
    Route::delete('contact-fields/{contact_field}', [ContactFieldController::class, 'destroy']);
    Route::post('contact-fields/reorder', [ContactFieldController::class, 'reorder']);
    Route::post('contact-fields/apply-preset', [ContactFieldController::class, 'applyPreset']);
    // Campos sugeridos por rubro (Ajustes › Campos › Sugeridos).
    Route::get('contact-fields/suggested', [SuggestedContactFieldController::class, 'index']);
    Route::post('contact-fields/suggested/{suggestedContactField}/apply', [SuggestedContactFieldController::class, 'apply']);
    // Ciudades y barrios de referencia (selector de zona, campo "ciudad").
    Route::get('localities', [LocalityController::class, 'index']);
    Route::get('localities/{locality}/neighborhoods', [LocalityController::class, 'neighborhoods']);
    // Barrios favoritos y barrios propios de la empresa (selector de zona).
    Route::post('localities/{locality}/neighborhoods', [\App\Http\Controllers\Api\NeighborhoodFavoriteController::class, 'storeNeighborhood']);
    Route::get('localities/{locality}/favorites', [\App\Http\Controllers\Api\NeighborhoodFavoriteController::class, 'index']);
    Route::put('localities/{locality}/favorites', [\App\Http\Controllers\Api\NeighborhoodFavoriteController::class, 'update']);
    Route::get('neighborhood-favorites/owners', [\App\Http\Controllers\Api\NeighborhoodFavoriteController::class, 'owners']);
    Route::put('neighborhood-favorites/owners/{user}', [\App\Http\Controllers\Api\NeighborhoodFavoriteController::class, 'updateOwner']);

    // Config de IA por tenant (proveedor + API key BYOK).
    Route::get('ai-config', [AiConfigController::class, 'show']);
    Route::get('ai-config/models', [AiConfigController::class, 'models']);
    Route::post('ai-config/test', [AiConfigController::class, 'test']);
    Route::put('ai-config', [AiConfigController::class, 'update']);
    // Borrador de "información del sitio" generado desde la URL del tenant.
    Route::post('ai-config/website-context', AiWebsiteContextController::class);
    // "Optimizar prompt": sugerencias al prompt del tenant a partir de las señales de Langfuse.
    Route::get('ai-config/prompt-optimization', [AiPromptOptimizationController::class, 'show']);
    Route::post('ai-config/prompt-optimization', [AiPromptOptimizationController::class, 'store']);
    Route::post('ai-config/prompt-optimization/{run}/apply', [AiPromptOptimizationController::class, 'apply']);
    // Agenda de turnos de la IA (horarios, modo de aprobación, calendario por defecto).
    Route::get('ai-config/scheduling', [AiSchedulingConfigController::class, 'show']);
    Route::put('ai-config/scheduling', [AiSchedulingConfigController::class, 'update']);

    // Asistente interno del CRM (consultas del equipo sobre el workspace activo).
    Route::get('assistant/conversations', [AssistantConversationController::class, 'index']);
    Route::post('assistant/conversations', [AssistantConversationController::class, 'store']);
    Route::get('assistant/conversations/{conversation}/messages', [AssistantConversationController::class, 'messages']);
    Route::post('assistant/chat', AssistantChatController::class)->middleware('throttle:ai-assistant');
    Route::put('assistant/messages/{message}/feedback', AssistantFeedbackController::class);
    Route::post('assistant/transcriptions', AssistantTranscriptionController::class)->middleware('throttle:ai-assistant-transcription');

    // Config de WooCommerce por tenant (credenciales REST API + sync de productos).
    Route::get('woocommerce-config', [WooCommerceConfigController::class, 'show']);
    Route::put('woocommerce-config', [WooCommerceConfigController::class, 'update']);
    Route::post('woocommerce-config/test', [WooCommerceConfigController::class, 'test']);
    Route::post('woocommerce-config/sync', [WooCommerceConfigController::class, 'sync']);
    Route::get('woocommerce-config/shipping', [WooCommerceConfigController::class, 'shipping']);
    Route::post('woocommerce-config/whatsapp-checkout/install', WhatsAppCheckoutInstallController::class);
    Route::post('woocommerce-config/webhooks', [WooCommerceConfigController::class, 'webhooks']);

    // Perfil de ZonaProp por tenant (importa sus avisos al catálogo vía Apify).
    Route::get('zonaprop-config', [ZonaPropConfigController::class, 'show']);
    Route::put('zonaprop-config', [ZonaPropConfigController::class, 'update']);
    Route::post('zonaprop-config/sync', [ZonaPropConfigController::class, 'sync']);
    Route::post('zonaprop-config/confirm', [ZonaPropConfigController::class, 'confirm']);
    Route::post('zonaprop-config/reject', [ZonaPropConfigController::class, 'reject']);

    // Config de Mercado Pago por tenant (cobro de la compra por WhatsApp).
    Route::get('mercadopago-config', [MercadoPagoConfigController::class, 'show']);
    Route::put('mercadopago-config', [MercadoPagoConfigController::class, 'update']);
    Route::post('mercadopago-config/test', [MercadoPagoConfigController::class, 'test']);

    // Cuenta de Mercado Libre por tenant (OAuth) y publicación del catálogo.
    Route::get('mercadolibre/connection', [MercadoLibreConnectionController::class, 'show']);
    Route::put('mercadolibre/connection', [MercadoLibreConnectionController::class, 'update']);
    Route::delete('mercadolibre/connection', [MercadoLibreConnectionController::class, 'destroy']);
    Route::post('mercadolibre/authorization-url', [MercadoLibreConnectionController::class, 'authorizationUrl']);
    Route::post('mercadolibre/sync', [MercadoLibreConnectionController::class, 'sync']);
    Route::get('mercadolibre/listings', [MercadoLibreCatalogController::class, 'listings']);
    Route::get('mercadolibre/categories', [MercadoLibreCatalogController::class, 'categories']);
    Route::get('mercadolibre/categories/{categoryId}/attributes', [MercadoLibreCatalogController::class, 'attributes']);

    // Config del módulo de cobranzas por tenant (qué campo custom es el
    // vencimiento/estado/contador de mora, ver Fase 3 del plan SI-27).
    Route::get('billing-config', [BillingConfigController::class, 'show']);
    // Antes de la ruta con parámetro no hay conflicto acá, pero se mantiene el
    // orden específico-antes-que-genérico por consistencia con el resto.
    Route::get('billing-config/template-drafts', [BillingConfigController::class, 'templateDrafts']);
    Route::put('billing-config', [BillingConfigController::class, 'update']);

    Route::get('invoices', [InvoiceController::class, 'index']);
    Route::post('invoices', [InvoiceController::class, 'store']);
    Route::get('invoices/settings', [InvoiceController::class, 'settings']);
    Route::put('invoices/settings', [InvoiceController::class, 'updateSettings']);
    Route::post('invoices/templates/provision', [InvoiceController::class, 'provisionTemplates']);
    Route::get('invoices/{invoice}', [InvoiceController::class, 'show']);
    Route::put('invoices/{invoice}', [InvoiceController::class, 'update']);
    Route::post('invoices/{invoice}/issue', [InvoiceController::class, 'issue']);
    Route::post('invoices/{invoice}/resend', [InvoiceController::class, 'resend']);
    Route::get('invoices/{invoice}/pdf', [InvoiceController::class, 'pdf']);
    Route::post('invoices/{invoice}/payments', [InvoiceController::class, 'pay']);
    Route::put('invoices/{invoice}/collection-status', [InvoiceController::class, 'setCollectionStatus']);
    Route::post('invoices/{invoice}/payments/{payment}/reverse', [InvoiceController::class, 'reversePayment']);
    Route::post('invoices/{invoice}/void', [InvoiceController::class, 'void']);
    Route::get('invoice-recurrences', [InvoiceRecurrenceController::class, 'index']);
    Route::post('invoice-recurrences', [InvoiceRecurrenceController::class, 'store']);
    Route::put('invoice-recurrences/{recurrence}', [InvoiceRecurrenceController::class, 'update']);
    Route::post('invoice-recurrences/{recurrence}/activate', [InvoiceRecurrenceController::class, 'activate']);
    Route::post('invoice-recurrences/{recurrence}/{action}', [InvoiceRecurrenceController::class, 'action']);

    // Config de webhooks entrantes por tenant (el endpoint público de recepción
    // está fuera de este grupo, al final del archivo).
    Route::get('webhook-endpoints', [WebhookEndpointController::class, 'index']);
    Route::get('webhook-endpoints/schema', [WebhookEndpointController::class, 'schema']);
    Route::post('webhook-endpoints', [WebhookEndpointController::class, 'store']);
    Route::put('webhook-endpoints/{id}', [WebhookEndpointController::class, 'update']);
    Route::delete('webhook-endpoints/{id}', [WebhookEndpointController::class, 'destroy']);
    Route::post('webhook-endpoints/{id}/rotate-key', [WebhookEndpointController::class, 'rotateKey']);
    Route::get('webhook-endpoints/{id}/deliveries', [WebhookEndpointController::class, 'deliveries']);
    Route::get('webhook-endpoints/{id}/deliveries/{deliveryId}', [WebhookEndpointController::class, 'deliveryShow']);

    Route::get('conversations', [ConversationController::class, 'index']);
    Route::get('conversations/counts', [ConversationController::class, 'counts']);
    Route::get('conversations/bulk-operations/active', [ConversationBulkController::class, 'active']);
    Route::get('conversations/bulk-operations/{operation}', [ConversationBulkController::class, 'show'])->whereNumber('operation');
    Route::get('conversations/ads', ConversationAdController::class);
    Route::get('mail-intakes', [MailIntakeController::class, 'index']);
    Route::get('mail-intakes/count', [MailIntakeController::class, 'count']);
    Route::get('mail-intakes/{mailIntake}', [MailIntakeController::class, 'show']);
    Route::post('mail-intakes/{mailIntake}/approve', [MailIntakeController::class, 'approve']);
    Route::post('mail-intakes/{mailIntake}/reject', [MailIntakeController::class, 'reject']);
    Route::post('mail-intakes/{mailIntake}/restore', [MailIntakeController::class, 'restore']);
    Route::post('mail-intakes/{mailIntake}/approve-and-allow', [MailIntakeController::class, 'approveAndAllow']);
    Route::post('mail-intakes/{mailIntake}/reject-and-block', [MailIntakeController::class, 'rejectAndBlock']);
    foreach (ConversationBulkActions::names() as $bulkAction) {
        Route::post("conversations/bulk-{$bulkAction}", [ConversationBulkController::class, 'store'])->defaults('action', $bulkAction);
    }
    Route::get('conversations/{conversation}', [ConversationController::class, 'show']);
    Route::get('conversations/{conversation}/ai-draft', [ManualAiDraftController::class, 'show']);
    Route::post('conversations/{conversation}/ai-draft', [ManualAiDraftController::class, 'store']);
    Route::delete('conversations/{conversation}/ai-draft', [ManualAiDraftController::class, 'destroy']);
    Route::post('conversations/{conversation}/tags', [TagController::class, 'attachToConversation']);
    Route::delete('conversations/{conversation}/tags/{tag}', [TagController::class, 'detachFromConversation']);

    Route::get('messages', [MessageController::class, 'index']);
    Route::post('messages', [MessageController::class, 'store']);
    Route::post('messages/{message}/contacts/{index}/save', [MessageController::class, 'saveSharedContact']);
    Route::put('messages/{message}', [MessageController::class, 'update']);
    Route::delete('messages/{message}', [MessageController::class, 'destroy']);
    Route::post('messages/{message}/translation', [MessageTranslationController::class, 'store']);
    Route::post('messages/{message}/reaction', [MessageReactionController::class, 'store']);
    Route::post('messages/{message}/forward/check', [MessageForwardController::class, 'check']);
    Route::post('messages/{message}/forward', [MessageForwardController::class, 'store'])->middleware('throttle:30,1');
    Route::put('messages/{message}/ai-feedback', MessageAiFeedbackController::class);
    Route::put('messages/{message}/ai-intervention-reason', MessageAiInterventionReasonController::class);
    Route::get('messages/{message}/media', [MessageMediaController::class, 'show']);
    Route::post('messages/{message}/link-preview', [LinkPreviewController::class, 'store'])->middleware('throttle:link-preview');

    Route::middleware('section:instagram_comments')->group(function (): void {
        Route::get('instagram-comments', [InstagramCommentController::class, 'index']);
        Route::get('instagram-comments/{instagramComment}', [InstagramCommentController::class, 'show']);
        Route::patch('instagram-comments/{instagramComment}', [InstagramCommentController::class, 'assign']);
        Route::post('instagram-comments/{instagramComment}/reply', [InstagramCommentController::class, 'publicReply']);
        Route::post('instagram-comments/{instagramComment}/private-reply', [InstagramCommentController::class, 'privateReply']);
        Route::post('instagram-comments/{instagramComment}/hide', [InstagramCommentController::class, 'hide']);
        Route::post('instagram-comments/{instagramComment}/unhide', [InstagramCommentController::class, 'unhide']);
        Route::delete('instagram-comments/{instagramComment}', [InstagramCommentController::class, 'destroy']);
    });

    Route::apiResource('message-hotkeys', MessageHotkeyController::class)->except(['show']);

    Route::get('channels', [ChannelController::class, 'index']);
    Route::get('channel-permissions', [ChannelPermissionController::class, 'index']);
    Route::put('channel-permissions', [ChannelPermissionController::class, 'update']);
    Route::get('channels/{channel}/mail-rules', [MailIntakeController::class, 'rules']);
    Route::post('channels/{channel}/mail-rules', [MailIntakeController::class, 'storeRule']);
    Route::delete('channels/{channel}/mail-rules/{mailChannelRule}', [MailIntakeController::class, 'destroyRule']);
    Route::patch('channels/{id}', [ChannelController::class, 'update']);
    Route::patch('channels/{id}/branch', [ChannelController::class, 'assignBranch']);
    Route::post('channels/{id}/disconnect', [ChannelController::class, 'disconnect']);
    Route::get('channels/{channel}/groups-eligibility', [WhatsAppGroupController::class, 'eligibility']);

    Route::get('whatsapp-groups', [WhatsAppGroupController::class, 'index']);
    Route::post('whatsapp-groups', [WhatsAppGroupController::class, 'store']);
    Route::get('whatsapp-groups/{group}', [WhatsAppGroupController::class, 'show']);
    Route::patch('whatsapp-groups/{group}', [WhatsAppGroupController::class, 'update']);
    Route::delete('whatsapp-groups/{group}', [WhatsAppGroupController::class, 'destroy']);
    Route::post('whatsapp-groups/{group}/sync', [WhatsAppGroupController::class, 'sync']);
    Route::get('whatsapp-groups/{group}/invite-templates', [WhatsAppGroupInvitationController::class, 'templates']);
    Route::post('whatsapp-groups/{group}/invitations', [WhatsAppGroupInvitationController::class, 'store']);
    Route::get('whatsapp-groups/{group}/invite-link', [WhatsAppGroupController::class, 'inviteLink']);
    Route::post('whatsapp-groups/{group}/invite-link', [WhatsAppGroupController::class, 'resetInviteLink']);
    Route::get('whatsapp-groups/{group}/join-requests', [WhatsAppGroupController::class, 'joinRequests']);
    Route::post('whatsapp-groups/{group}/join-requests/approve', [WhatsAppGroupController::class, 'approveJoinRequests']);
    Route::post('whatsapp-groups/{group}/join-requests/reject', [WhatsAppGroupController::class, 'rejectJoinRequests']);
    Route::post('whatsapp-groups/{group}/participants/remove', [WhatsAppGroupController::class, 'removeParticipants']);

    Route::post('admin/channels/whatsapp-auth', [WhatsAppController::class, 'handleAuth']);
    Route::post('admin/channels/instagram-auth', [InstagramController::class, 'handleAuth']);
    Route::post('admin/channels/messenger-auth', [MessengerController::class, 'handleAuth']);
    Route::post('admin/channels/mail-auth', [MailController::class, 'handleAuth']);
    Route::post('admin/channels/{id}/mail-sync', [MailController::class, 'sync']);
    Route::get('admin/channels/{id}/business-verification', [WhatsAppController::class, 'businessVerification']);
    Route::get('business-verification', [WhatsAppController::class, 'workspaceBusinessVerification']);
    Route::get('admin/channels/{id}/contact-sync', [WhatsAppController::class, 'contactSyncStatus']);
    Route::post('admin/channels/{id}/contact-sync/retry', [WhatsAppController::class, 'retryContactSync']);
    Route::post('admin/channels/{id}/contact-sync/retry-history', [WhatsAppController::class, 'retryHistorySync']);

    Route::get('/conversations/{id}/messages', [ConversationController::class, 'fetchMessages']);

    Route::apiResource('pipelines', PipelineController::class)->except(['show']);
    Route::post('pipeline-stages/reorder', [PipelineStageController::class, 'reorder']);
    Route::get('pipelines/{id}/ai-qualifier/stats', [PipelineAiQualifierController::class, 'stats']);
    Route::get('pipelines/{id}/ai-qualifier/backfill', [PipelineAiQualifierController::class, 'backfillEstimate']);
    Route::post('pipelines/{id}/ai-qualifier/backfill', [PipelineAiQualifierController::class, 'backfill']);
    // Cada borrador es una llamada paga con la key del cliente: límite por usuario.
    Route::post('pipelines/{id}/ai-qualifier/context-draft', [PipelineAiQualifierController::class, 'contextDraft'])->middleware('throttle:ai-drafts');
    Route::post('pipeline-stages/{id}/ai-criteria-draft', [PipelineAiQualifierController::class, 'criteriaDraft'])->middleware('throttle:ai-drafts');
    Route::get('lead-qualifications', [LeadQualificationController::class, 'index']);
    Route::post('lead-qualifications/{id}/accept', [LeadQualificationController::class, 'accept'])->whereNumber('id');
    Route::post('lead-qualifications/{id}/reject', [LeadQualificationController::class, 'reject'])->whereNumber('id');
    Route::apiResource('pipeline-stages', PipelineStageController::class);
    Route::get('opportunities/summary', [OpportunityController::class, 'summary']);
    Route::get('opportunities/board', [OpportunityController::class, 'board']);
    Route::get('opportunities/board/column', [OpportunityController::class, 'boardColumn']);
    Route::apiResource('opportunities', OpportunityController::class);
    Route::patch('opportunities/{id}/stage', [OpportunityController::class, 'updateStage']);
    Route::patch('conversations/{id}/stage', [ConversationController::class, 'updateStage']);
    Route::patch('conversations/{id}/archive', [ConversationController::class, 'archive']);
    Route::patch('conversations/{id}/ai-autoreply', [ConversationController::class, 'aiAutoreply']);
    Route::post('conversations/{id}/human-handoff/acknowledge', [ConversationController::class, 'acknowledgeHumanHandoff']);
    Route::post('conversations/{conversation}/translate-draft', [ConversationTranslationController::class, 'translateDraft']);
    Route::patch('conversations/{conversation}/translation-language', [ConversationTranslationController::class, 'updateLanguage']);
    Route::post('conversations/{id}/read', [ConversationController::class, 'markAsRead']);
    Route::post('conversations/{id}/unread', [ConversationController::class, 'markAsUnread']);

    Route::apiResource('tasks', TaskController::class);
    Route::post('tasks/{task}/google-calendar/retry', [TaskController::class, 'retryCalendarSync']);
    Route::post('tasks/{task}/ai-booking/approve', [TaskAiBookingController::class, 'approve']);
    Route::post('tasks/{task}/ai-booking/reject', [TaskAiBookingController::class, 'reject']);
    Route::post('tasks/{task}/ai-booking/reschedule/approve', [TaskAiBookingController::class, 'approveReschedule']);
    Route::post('tasks/{task}/ai-booking/reschedule/reject', [TaskAiBookingController::class, 'rejectReschedule']);
    Route::apiResource('notes', NoteController::class)->only(['index', 'store', 'destroy']);
    // Llamadas, reuniones y videollamadas (aparte de las notas) y su resumen para Métricas.
    Route::get('activities/summary', [ActivityController::class, 'summary']);
    Route::apiResource('activities', ActivityController::class)->only(['index', 'store', 'destroy']);

    Route::get('google-calendar/connection', [GoogleCalendarConnectionController::class, 'show']);
    Route::post('google-calendar/authorization-url', [GoogleCalendarConnectionController::class, 'authorizationUrl']);
    Route::delete('google-calendar/connection', [GoogleCalendarConnectionController::class, 'destroy']);
    Route::get('google-calendar/blocks', [GoogleCalendarAvailabilityBlockController::class, 'index']);
    Route::post('google-calendar/blocks', [GoogleCalendarAvailabilityBlockController::class, 'store']);
    Route::delete('google-calendar/blocks/{eventId}', [GoogleCalendarAvailabilityBlockController::class, 'destroy']);
    Route::get('google-calendar/events', [GoogleCalendarEventController::class, 'index']);
    Route::delete('google-calendar/events/{eventId}', [GoogleCalendarEventController::class, 'destroy']);

    Route::post('conversations/{id}/users', [ConversationController::class, 'assignUsers']);
    Route::post('conversations/{id}/users/add', [ConversationController::class, 'addUser']);
    Route::delete('conversations/{id}/users/{userId}', [ConversationController::class, 'removeUser']);

    Route::get('channels/{channel}/templates', [WhatsAppTemplateController::class, 'index']);
    Route::post('channels/{channel}/templates', [WhatsAppTemplateController::class, 'create']);
    Route::put('channels/{channel}/templates/{template}', [WhatsAppTemplateController::class, 'update']);
    Route::delete('channels/{channel}/templates/{template}', [WhatsAppTemplateController::class, 'destroy']);
    Route::post('channels/{channel}/templates/sync', [WhatsAppTemplateController::class, 'sync']);
    Route::post('channels/{channel}/templates/media', [WhatsAppTemplateController::class, 'uploadTemplateMedia']);
    Route::post('channels/{channel}/media', [WhatsAppTemplateController::class, 'uploadMedia']);
    Route::post('conversations/{conversation}/send-template', [WhatsAppTemplateController::class, 'send']);
    Route::get('channels/{channel}/flows', [WhatsAppFlowController::class, 'index']);
    Route::post('channels/{channel}/flows', [WhatsAppFlowController::class, 'store']);
    Route::post('channels/{channel}/flows/sync', [WhatsAppFlowController::class, 'sync']);
    Route::get('channels/{channel}/flows/encryption', [WhatsAppFlowController::class, 'encryptionStatus']);
    Route::post('channels/{channel}/flows/encryption', [WhatsAppFlowController::class, 'setupEncryption']);
    Route::get('whatsapp-flows/{whatsappFlow}', [WhatsAppFlowController::class, 'show']);
    Route::put('whatsapp-flows/{whatsappFlow}', [WhatsAppFlowController::class, 'update']);
    Route::delete('whatsapp-flows/{whatsappFlow}', [WhatsAppFlowController::class, 'destroy']);
    Route::post('whatsapp-flows/{whatsappFlow}/publish', [WhatsAppFlowController::class, 'publish']);
    Route::post('whatsapp-flows/{whatsappFlow}/deprecate', [WhatsAppFlowController::class, 'deprecate']);
    Route::post('whatsapp-flows/{whatsappFlow}/clone', [WhatsAppFlowController::class, 'clone']);
    Route::get('whatsapp-flows/{whatsappFlow}/preview', [WhatsAppFlowController::class, 'preview']);
    Route::post('conversations/{conversation}/send-flow', [WhatsAppFlowController::class, 'send']);
    Route::post('conversations/{conversation}/whatsapp-checkout', [WhatsAppCheckoutController::class, 'store']);
    Route::get('conversations/{conversation}/whatsapp-checkout', [WhatsAppCheckoutController::class, 'show']);
    Route::post('conversations/{conversation}/whatsapp-catalog', [WhatsAppCheckoutController::class, 'catalog']);
    Route::get('conversations/{conversation}/scheduled-messages', [ScheduledMessageController::class, 'index']);
    Route::post('conversations/{conversation}/scheduled-messages', [ScheduledMessageController::class, 'store']);
    Route::put('scheduled-messages/{scheduledMessage}', [ScheduledMessageController::class, 'update']);
    Route::delete('scheduled-messages/{scheduledMessage}', [ScheduledMessageController::class, 'destroy']);
    Route::get('conversations/{conversation}/outside-window', [OutsideWindowController::class, 'show']);
    Route::post('conversations/{conversation}/outside-window/messages', [OutsideWindowController::class, 'store']);
    Route::post('channels/{channel}/greeting-templates', [OutsideWindowController::class, 'requestGreetings']);
    // V5.23 composer: resumen IA, stickers y GIFs.
    Route::post('conversations/{conversation}/summary', [ConversationSummaryController::class, 'store'])->middleware('throttle:ai-drafts');
    Route::get('composer-features', [GifController::class, 'features']);
    Route::get('stickers', [StickerController::class, 'index']);
    Route::post('stickers', [StickerController::class, 'store'])->middleware('throttle:30,1');
    Route::patch('stickers/{sticker}', [StickerController::class, 'update']);
    Route::delete('stickers/{sticker}', [StickerController::class, 'destroy']);
    Route::post('conversations/{conversation}/stickers/{sticker}', [StickerController::class, 'send'])->middleware('throttle:30,1');
    Route::get('gifs', [GifController::class, 'search'])->middleware('throttle:60,1');
    Route::post('conversations/{conversation}/gifs', [GifController::class, 'send'])->middleware('throttle:30,1');

    Route::get('invitations', [InvitationController::class, 'index']);
    Route::post('invitations', [InvitationController::class, 'store']);
    Route::delete('invitations/{invitation}', [InvitationController::class, 'destroy']);
    Route::post('invitations/accept', [InvitationController::class, 'accept']);
});

// Public: view invitation details by token (no auth required)
Route::get('invitations/by-token/{token}', [InvitationController::class, 'showByToken']);

// Public: catálogo de planes (lo consume /pricing, también visible sin sesión)
Route::get('plans', [PlanController::class, 'index']);

Route::match(['get', 'post'], 'whatsapp-webhook', [WhatsAppController::class, 'webhook']);

Route::post('whatsapp-flow-endpoint/{token}', WhatsAppFlowEndpointController::class);

// El job vuelve a consultar el pago en la API de Mercado Pago: el cuerpo de la notificación no se usa como fuente.
Route::post('mercadopago-webhook/{token}', MercadoPagoWebhookController::class)
    ->middleware('throttle:incoming-webhooks');

// Firmado con HMAC (X-WC-Webhook-Signature) con el secreto que registró el CRM.
Route::post('woocommerce-webhook/{token}', WooCommerceWebhookController::class)
    ->middleware('throttle:incoming-webhooks');

Route::match(['get', 'post'], 'instagram-webhook', [InstagramController::class, 'webhook']);

Route::match(['get', 'post'], 'messenger-webhook', [MessengerController::class, 'webhook']);

Route::post('facebook/data-deletion', [FacebookDataDeletionController::class, 'handle']);

// Público: Google redirige acá tras el consentimiento OAuth, sin credenciales
// Sanctum. El `state` de un solo uso es el único vínculo de identidad.
Route::get('google-calendar/callback', [GoogleCalendarConnectionController::class, 'callback']);

// Público: Mercado Libre redirige acá tras el consentimiento OAuth, sin
// credenciales Sanctum. El `state` de un solo uso es el único vínculo de identidad.
Route::get('mercadolibre/callback', [MercadoLibreConnectionController::class, 'callback']);

// Public: webhooks entrantes configurables por tenant. Se autentican con
// X-Api-Key por endpoint (no Sanctum). Rate limit por api key (ver AppServiceProvider).
Route::post('incoming-webhooks/{slug}', [IncomingWebhookController::class, 'handle'])
    ->middleware('throttle:incoming-webhooks');

// Import bulk asíncrono: acepta batches grandes, responde 202 y procesa en cola.
// El status del delivery se consulta por GET (polling), misma X-Api-Key.
Route::post('incoming-webhooks/{slug}/bulk', [IncomingWebhookController::class, 'bulk'])
    ->middleware('throttle:incoming-webhooks');
Route::get('incoming-webhooks/{slug}/deliveries/{deliveryId}', [IncomingWebhookController::class, 'showDelivery'])
    ->middleware('throttle:incoming-webhooks');
