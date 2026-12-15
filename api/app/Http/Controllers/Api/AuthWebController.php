<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\TenantResolutionException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ActivateViewAsLiderRequest;
use App\Http\Requests\AuthRequest;
use App\Http\Requests\ChangePasswordRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\AuthTokenService;
use App\Services\CookieManager;
use App\Services\IgrejaContext;
use App\Services\TenantResolver;
use App\Services\UserService;
use App\Services\ViewAsLiderService;
use App\Services\WebAuthService;
use App\Services\AppBrandingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Stancl\Tenancy\Tenancy;

class AuthWebController extends Controller
{
    public function __construct(
        protected CookieManager $cookieManager,
        protected WebAuthService $webAuthService,
        protected AuthTokenService $authTokenService,
        protected TenantResolver $tenantResolver,
        protected Tenancy $tenancy,
        protected UserService $userService,
        protected IgrejaContext $igrejaContext,
        protected AuditLogger $auditLogger,
        protected AppBrandingService $appBranding,
        protected ViewAsLiderService $viewAsLider,
    ) {}

    public function auth(AuthRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            $tenant = $this->tenantResolver->resolve($data['tenant']);
        } catch (TenantResolutionException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 404);
        }

        $this->tenancy->initialize($tenant);

        $login = $request->loginIdentifier();
        $user = User::findByLogin($login);

        if ($user && $user->is_active && Hash::check($data['password'], $user->password)) {
            // Não usar Auth::login (sessão web): User vive no DB do tenant e o
            // Sanctum stateful tentaria carregar `users` na conexão central.
            $this->forgetWebSession($request);

            $tokens = $this->webAuthService->generateAccessTokens(
                $user,
                CookieManager::ACCESS_TOKEN_EXPIRY,
                CookieManager::REFRESH_TOKEN_EXPIRY
            );

            // Sem eventos Eloquent: evita audit "updated" a cada login (SPEC-033).
            $user->forceFill(['last_login_at' => now()])->saveQuietly();

            $this->auditLogger->log(
                action: AuditLogger::ACTION_LOGIN_SUCCESS,
                auditable: $user,
                metadata: $this->loginAuditMetadata($login),
                auditableLabel: is_string($user->name) ? $user->name : null,
                request: $request,
                actor: $user,
            );

            return response()->json([
                'success' => true,
                'message' => 'Login efetuado com sucesso!',
                'access_token' => $tokens['access'],
                'tenant' => [
                    'id' => $tenant->id,
                    'name' => $tenant->name,
                    'slug' => $tenant->slug,
                ],
                'user' => (new UserResource($user))->resolve(),
                // SPEC-014: branding no login evita SPA sem cores até o próximo F5/checkAuth
                'branding' => $this->tenantBranding(),
            ])
                ->withCookie($this->cookieManager->createAccessTokenCookie($tokens['access']))
                ->withCookie($this->cookieManager->createRefreshTokenCookie($tokens['refresh']));
        }

        $this->auditLogger->log(
            action: AuditLogger::ACTION_LOGIN_FAILED,
            metadata: [
                ...$this->loginAuditMetadata($login),
                'reason' => $user === null ? 'unknown_user' : ($user->is_active ? 'bad_password' : 'inactive'),
            ],
            request: $request,
            actor: null,
        );

        return response()->json([
            'message' => 'Usuário ou senha incorretos.',
        ], 403);
    }

    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $user = auth('sanctum')->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Usuário não autenticado', 'success' => false], 401);
        }

        $data = $request->validated();

        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['Senha atual incorreta.'],
            ]);
        }

        $user->password = $data['password'];
        $user->must_change_password = false;
        $user->save();

        return response()->json($this->mePayload($user->refresh()));
    }

    public function me(): JsonResponse
    {
        $user = auth('sanctum')->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Usuário não autenticado', 'success' => false], 401);
        }

        return response()->json($this->mePayload($user));
    }

    public function activateViewAsLider(ActivateViewAsLiderRequest $request): JsonResponse
    {
        $user = auth('sanctum')->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Usuário não autenticado', 'success' => false], 401);
        }

        /** @var list<string> $equipeIds */
        $equipeIds = $request->validated('equipe_ids');
        $this->viewAsLider->activate($user, $equipeIds);

        return response()->json($this->mePayload($user));
    }

    public function clearViewAs(): JsonResponse
    {
        $user = auth('sanctum')->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Usuário não autenticado', 'success' => false], 401);
        }

        $this->viewAsLider->clear($user);

        return response()->json($this->mePayload($user));
    }

    /**
     * @return array<string, mixed>
     */
    private function mePayload(User $user): array
    {
        $igrejaId = null;
        try {
            $igrejaId = $this->igrejaContext->current()->id;
            setPermissionsTeamId($igrejaId);
        } catch (\Throwable) {
            setPermissionsTeamId(null);
        }

        $viewAs = $this->viewAsLider->viewAsPayload($user);

        if ($viewAs !== null) {
            $base = (new UserResource($user))->resolve();
            $base['roles'] = [[
                'name' => ViewAsLiderService::MODE,
                'igreja_id' => $igrejaId,
            ]];
            $base['equipes_lideradas'] = $viewAs['equipes'];

            return [
                'success' => true,
                ...$base,
                'permissions' => ViewAsLiderService::LIDER_PERMISSIONS,
                'igreja_id' => $igrejaId,
                'branding' => $this->tenantBranding(),
                'view_as' => $viewAs,
            ];
        }

        $permissions = $user->getAllPermissions()->pluck('name')->values()->all();

        setPermissionsTeamId(null);
        if ($user->hasRole('admin-tenant')) {
            $permissions = Permission::query()->where('guard_name', 'web')->pluck('name')->values()->all();
        } elseif ($user->hasRole('gestor-site')) {
            $orgPermissions = $user->getAllPermissions()->pluck('name')->values()->all();
            $permissions = array_values(array_unique([...$permissions, ...$orgPermissions]));
        }

        return [
            'success' => true,
            ...(new UserResource($user))->resolve(),
            'permissions' => $permissions,
            'igreja_id' => $igrejaId,
            'branding' => $this->tenantBranding(),
            'view_as' => null,
        ];
    }

    /**
     * @return array{logo_path: ?string, logo_url: ?string, cores: ?array<string, string>}
     */
    private function tenantBranding(): array
    {
        return $this->appBranding->brandingPayload();
    }

    public function logout(Request $request): JsonResponse
    {
        $user = auth('sanctum')->user();

        if ($user instanceof User) {
            $this->viewAsLider->clear($user);

            $this->auditLogger->log(
                action: AuditLogger::ACTION_LOGOUT,
                auditable: $user,
                auditableLabel: is_string($user->name) ? $user->name : null,
                request: $request,
                actor: $user,
            );

            $sessionId = $this->resolveSessionIdFromRequest($request, $user);
            $this->authTokenService->revokeTokensForLogout(
                $user,
                AuthTokenService::CHANNEL_WEB,
                $sessionId
            );
        }

        $this->forgetWebSession($request);

        return response()->json(['message' => 'Logout efetuado.'])
            ->withCookie($this->cookieManager->forgetAccessTokenCookie())
            ->withCookie($this->cookieManager->forgetRefreshTokenCookie());
    }

    private function resolveSessionIdFromRequest(Request $request, User $user): ?string
    {
        $bearer = $request->bearerToken();
        if (is_string($bearer) && $bearer !== '') {
            $access = \Laravel\Sanctum\PersonalAccessToken::findToken($bearer);
            $fromBearer = $this->authTokenService->sessionIdFromToken($access);
            if ($fromBearer !== null) {
                return $fromBearer;
            }
        }

        $current = $user->currentAccessToken();
        if ($current instanceof \Laravel\Sanctum\PersonalAccessToken) {
            $fromCurrent = $this->authTokenService->sessionIdFromToken($current);
            if ($fromCurrent !== null) {
                return $fromCurrent;
            }
        }

        $refreshPlain = $this->cookieManager->getRefreshTokenFromRequest($request);
        if (is_string($refreshPlain) && str_contains($refreshPlain, '|')) {
            [$id] = explode('|', $refreshPlain, 2);
            if (is_numeric($id)) {
                $refresh = \Laravel\Sanctum\PersonalAccessToken::query()->find($id);

                return $this->authTokenService->sessionIdFromToken($refresh);
            }
        }

        return null;
    }

    /**
     * Renova o access token a partir do cookie de refresh (ou body).
     */
    public function refresh(Request $request): JsonResponse
    {
        $refreshPlain = $this->cookieManager->getRefreshTokenFromRequest($request);
        if (! is_string($refreshPlain) || $refreshPlain === '') {
            $refreshPlain = $request->input('refresh_token');
        }

        if (! is_string($refreshPlain) || $refreshPlain === '' || ! str_contains($refreshPlain, '|')) {
            return response()->json(['message' => 'Sessão expirada. Faça login novamente.'], 401);
        }

        [$id, $secret] = explode('|', $refreshPlain, 2);
        if (! is_numeric($id) || $secret === '') {
            return response()->json(['message' => 'Sessão expirada. Faça login novamente.'], 401);
        }

        $record = \Laravel\Sanctum\PersonalAccessToken::query()->find($id);
        if (
            $record === null
            || $record->name !== WebAuthService::REFRESH_TOKEN_NAME
            || ! hash_equals($record->token, hash('sha256', $secret))
        ) {
            return response()->json(['message' => 'Sessão expirada. Faça login novamente.'], 401);
        }

        if ($record->expires_at !== null && $record->expires_at->isPast()) {
            return response()->json(['message' => 'Sessão expirada. Faça login novamente.'], 401);
        }

        $user = $record->tokenable;
        if (! $user instanceof User) {
            return response()->json(['message' => 'Sessão expirada. Faça login novamente.'], 401);
        }

        $sessionId = $this->authTokenService->sessionIdFromToken($record);
        if ($sessionId === null) {
            // Refresh legado sem session: cria nova sessão sem apagar outras.
            $sessionId = $this->authTokenService->newSessionId();
            $record->forceFill([
                'abilities' => $this->authTokenService->abilitiesForSession($sessionId),
                'last_used_at' => now(),
            ])->save();
        } else {
            $this->authTokenService->revokeCurrentAccessAndSessionAccessTokens($user, $sessionId);
            $record->forceFill(['last_used_at' => now()])->save();
        }

        $accessToken = $user->createToken(
            WebAuthService::ACCESS_TOKEN_NAME,
            $this->authTokenService->abilitiesForSession($sessionId),
            now()->addMinutes(CookieManager::ACCESS_TOKEN_EXPIRY)
        );

        $plainAccess = $accessToken->plainTextToken;

        return response()->json([
            'success' => true,
            'access_token' => $plainAccess,
        ])
            ->withCookie($this->cookieManager->createAccessTokenCookie($plainAccess))
            ->withCookie($this->cookieManager->createRefreshTokenCookie($refreshPlain));
    }

    private function forgetWebSession(Request $request): void
    {
        // Não chamar Auth::logout(): ele hidrata User e quebra no banco central.
        if ($request->hasSession()) {
            $loginKey = Auth::guard('web')->getName();
            $request->session()->forget($loginKey);
            $request->session()->forget('password_hash_'.$loginKey);
            $request->session()->forget('password_hash_web');
        }
    }

    /**
     * SPEC-013: e-mail mascara em email_hint; SPEC-021: username usa login_hint.
     *
     * @return array<string, string>
     */
    private function loginAuditMetadata(string $login): array
    {
        if (str_contains($login, '@')) {
            return ['email_hint' => $this->auditLogger->emailHint($login)];
        }

        return ['login_hint' => 'username'];
    }
}
