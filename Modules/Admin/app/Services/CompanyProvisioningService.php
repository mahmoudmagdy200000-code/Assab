<?php

namespace Modules\Admin\Services;

use App\Support\TemporaryPassword;
use Illuminate\Support\Facades\Log;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\BillingInvoice;
use Modules\Admin\Models\BillingInvoiceLine;
use Modules\Admin\Models\CompanySubscription;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Plan;
use Modules\Admin\Notifications\CompanyAdminWelcomeNotification;

/**
 * Provisioning side-effects for admin "Add Company" (FE completion request §1.4):
 * the company-admin account + welcome email, and the optional annual invoice.
 * Kept out of the controller so the HTTP layer stays thin (SRP).
 */
class CompanyProvisioningService
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly RealtimeBroadcaster $rt,
    ) {}

    /**
     * Create the company-admin user + role + active membership and build
     * the welcome notification WITHOUT dispatching mail inside DB transactions.
     *
     * @return array{user: AsabUser, notification: CompanyAdminWelcomeNotification}
     */
    public function createAdminUserWithWelcome(AsabCompany $company, string $email, ?string $name, ?string $phone): array
    {
        $oneTimePassword = TemporaryPassword::generate();

        $user = AsabUser::create([
            'company_id' => $company->id,
            'name' => $name ?: $company->name,
            'email' => $email,
            'phone' => $phone,
            'password' => $oneTimePassword, // hashed by the model's 'hashed' cast
            'status' => 'active',
            'must_change_password' => true,
            'default_page' => '/company/me/dashboard',
        ]);

        AsabUserRole::create([
            'user_id' => $user->id,
            'role_key' => 'company-admin',
            'scope' => 'all',
        ]);

        CompanyUser::firstOrCreate(
            ['company_id' => $company->id, 'user_id' => $user->id],
            ['role_key' => 'company-admin', 'status' => 'active']
        );

        return [
            'user' => $user,
            'notification' => new CompanyAdminWelcomeNotification($company->name, $oneTimePassword),
        ];
    }

    /**
     * Backwards-compatible wrapper returning only the created user.
     */
    public function createAdminUser(AsabCompany $company, string $email, ?string $name, ?string $phone): AsabUser
    {
        return $this->createAdminUserWithWelcome($company, $email, $name, $phone)['user'];
    }

    /**
     * Provision an authoritative subscription for the company (SUB-01 / BE-11).
     *
     * Creates the active subscription record without auto-generating any BillingInvoice.
     * Fails loudly inside the surrounding DB::transaction if the plan catalog entry is missing.
     */
    public function provisionSubscription(AsabCompany $company, string $planLabel, string $billingCycle = 'monthly'): CompanySubscription
    {
        $plan = Plan::where('code', strtolower($planLabel))->first();
        if (! $plan) {
            throw new \InvalidArgumentException("No catalog plan matching '{$planLabel}'");
        }

        $isAnnual = strtolower($billingCycle) === 'annual';
        $sub = CompanySubscription::firstOrCreate(
            ['company_id' => $company->id],
            [
                'plan_id' => $plan->id,
                'status' => 'active',
                'billing_cycle' => $isAnnual ? 'annual' : 'monthly',
                'current_period_start' => now(),
                'current_period_end' => $isAnnual ? now()->addYear() : now()->addMonth(),
                'start_date' => now(),
                'auto_renew' => true,
            ],
        );

        // Also sync company-level AsabSubscription without matching brand/restaurant rows
        \Modules\Admin\Models\AsabSubscription::firstOrCreate(
            ['company_id' => $company->id, 'brand_id' => null, 'restaurant_id' => null],
            [
                'plan' => $plan->name_ar ?? $planLabel,
                'status' => 'active',
                'expires_at' => $isAnnual ? now()->addYear() : now()->addMonth(),
                'days_left' => $isAnnual ? 365 : 30,
                'monthly_price' => $plan->price_monthly ?? 0,
                'reminder_enabled' => true,
                'modules' => $company->modules ?? [],
            ],
        );

        return $sub;
    }

    /**
     * Legacy backward compatibility method: delegates to provisionSubscription with zero invoices.
     */
    public function createAnnualInvoice(AsabCompany $company, string $planLabel): ?BillingInvoice
    {
        $this->provisionSubscription($company, $planLabel, 'annual');

        return null;
    }
}
