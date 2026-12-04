<?php

namespace Modules\Admin\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AuditLog;

/**
 * Records platform audit entries (BACKEND_API_SPEC.md §6.1.7 / §3.6).
 */
class AuditService
{
    public static function denyIfImpersonating(Request $request): void
    {
        if (self::isImpersonationToken($request->user()?->currentAccessToken())) {
            throw new AsabException(
                'IMPERSONATION_RESTRICTED',
                'This security action is not permitted during an impersonation session',
                'هذا الإجراء الأمني غير مسموح به أثناء جلسة الدخول بالنيابة',
                403,
            );
        }
    }

    public static function isImpersonationToken(mixed $token): bool
    {
        if (! $token instanceof PersonalAccessToken) {
            return false;
        }

        if ($token->name === 'impersonation') {
            return true;
        }

        foreach ($token->abilities ?? [] as $ability) {
            if (is_string($ability) && str_starts_with($ability, 'impersonator:')) {
                return true;
            }
        }

        return false;
    }

    public static function resolveImpersonator(?Request $request): ?AsabUser
    {
        $token = $request?->user()?->currentAccessToken();
        if (! self::isImpersonationToken($token)) {
            return null;
        }

        foreach ($token->abilities ?? [] as $ability) {
            if (is_string($ability) && str_starts_with($ability, 'impersonator:')) {
                $impersonatorId = substr($ability, strlen('impersonator:'));
                if ($impersonatorId !== '') {
                    return AsabUser::find($impersonatorId);
                }
            }
        }

        return null;
    }

    public function record(
        string $action,
        ?AsabUser $actor = null,
        ?string $entityType = null,
        ?string $entityId = null,
        ?string $description = null,
        array $before = [],
        array $after = [],
        ?Request $request = null
    ): void {
        $impersonator = self::resolveImpersonator($request);
        $actorLabel = $actor?->name;

        if ($impersonator && $impersonator->id !== $actor?->id) {
            $actorLabel = ($actorLabel ?? 'Unknown').' (impersonated by '.$impersonator->name.')';
            $after = array_merge($after, [
                'isImpersonation' => true,
                'impersonatorUserId' => $impersonator->id,
                'impersonatorLabel' => $impersonator->name,
                'impersonatorRole' => $impersonator->primaryRole(),
                'targetUserId' => $actor?->id,
            ]);
        }

        $companyId = $actor?->company_id ?? $request?->attributes->get('tenant_company_id');

        AuditLog::create([
            'company_id' => $companyId,
            'actor_user_id' => $actor?->id,
            'actor_label' => $actorLabel,
            'actor_role' => $actor?->primaryRole(),
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'description' => $description,
            'ip' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
            'before' => $before ?: null,
            'after' => $after ?: null,
            'occurred_at' => now(),
        ]);
    }

    /**
     * Apply shared audit log query filters for both listing and export.
     *
     * @param  array<string, mixed>  $filters
     */
    public static function applyFilters(Builder $q, array $filters): Builder
    {
        if (array_key_exists('companyIds', $filters) && $filters['companyIds'] !== null) {
            $q->whereIn('company_id', $filters['companyIds']);
        }
        if (! empty($filters['actorUserId'])) {
            $q->where('actor_user_id', $filters['actorUserId']);
        }
        if (! empty($filters['userFilter'])) {
            $userFilter = (string) $filters['userFilter'];
            $q->where('actor_label', 'like', "%{$userFilter}%");
        }
        $action = $filters['action'] ?? $filters['actionType'] ?? null;
        if (! empty($action)) {
            $action = (string) $action;
            if (str_contains($action, '.')) {
                $q->where('action', $action);
            } else {
                $q->where(function (Builder $sub) use ($action) {
                    $sub->where('action', $action)
                        ->orWhere('action', 'like', "%.{$action}")
                        ->orWhere('entity_type', $action);
                });
            }
        }
        if (! empty($filters['entityType'])) {
            $q->where('entity_type', $filters['entityType']);
        }
        if (! empty($filters['dateFrom'])) {
            $q->where('occurred_at', '>=', $filters['dateFrom']);
        }
        if (! empty($filters['dateTo'])) {
            $to = (string) $filters['dateTo'];
            $q->where('occurred_at', '<=', strlen($to) === 10 ? $to.' 23:59:59' : $to);
        }
        if (! empty($filters['search'])) {
            $search = (string) $filters['search'];
            $q->where(function (Builder $sub) use ($search) {
                $sub->where('description', 'like', "%{$search}%")
                    ->orWhere('actor_label', 'like', "%{$search}%")
                    ->orWhere('entity_id', 'like', "%{$search}%");
            });
        }

        return $q;
    }
}
