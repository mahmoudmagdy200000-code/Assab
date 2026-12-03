<?php

namespace Modules\BrandOwner\Services;

use App\Exceptions\FirstLoginRequiredException;
use App\Services\FirstLoginPolicy;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use Modules\BrandOwner\Events\BrandOwnerPasswordChanged;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\BrandOwner\Models\BrandOwnerOtp;
use Modules\Notification\Services\OtpDeliveryService;

class AuthService
{
    public function __construct(
        private readonly FirstLoginPolicy $firstLoginPolicy,
        private readonly OtpDeliveryService $otpDelivery,
    ) {}

    /**
     * Handle first login.
     */
    public function firstLogin(string $identifier, string $password): array
    {
        $field = filter_var($identifier, FILTER_VALIDATE_EMAIL) ? 'email' : 'phone';
        $owner = BrandOwner::where($field, $identifier)->first();

        if (! $owner || ! Hash::check($password, $owner->password)) {
            throw new \Exception('Invalid credentials');
        }

        if (! $owner->isActive() || ! app(\Modules\Admin\Services\MobileIdentityStatusGuard::class)->isAccessAllowed($owner)) {
            throw new \Exception('Account is inactive');
        }

        // Signing in with the issued password COMPLETES activation unless the
        // forced flow is switched on (FirstLoginPolicy): the mobile «activate
        // Account» screen posts neither the first-login token nor the default
        // password, and `is_first_login` kept the normal login closed — the
        // account was locked out for good. Idempotent, so a repeat call behaves
        // like a normal login.
        $requiresPasswordReset = $this->firstLoginPolicy->forcesReset() || $owner->isFirstLogin();
        if (! $requiresPasswordReset) {
            $this->completeActivation($owner);
        }

        $token = $owner->createToken('first-login-token')->plainTextToken;

        return [
            'owner' => $owner,
            'token' => $token,
            'requiresPasswordReset' => $requiresPasswordReset,
        ];
    }

    /** Clear the first-login flag once the issued password has been proven. */
    private function completeActivation(BrandOwner $owner): void
    {
        if ($owner->isFirstLogin()) {
            $owner->forceFill(['is_first_login' => false])->save();
        }
    }

    /**
     * Reset password on first login.
     */
    public function resetPasswordFirstLogin(BrandOwner $owner, string $newPassword): BrandOwner
    {
        $owner->update([
            'password' => Hash::make($newPassword),
            'is_first_login' => false,
        ]);

        BrandOwnerPasswordChanged::dispatch($owner);
        $owner->tokens()->delete();

        return $owner;
    }

    /**
     * Handle regular login.
     */
    public function login(string $identifier, string $password): array
    {
        $field = filter_var($identifier, FILTER_VALIDATE_EMAIL) ? 'email' : 'phone';

        $owner = BrandOwner::where($field, $identifier)->first();

        if (! $owner || ! Hash::check($password, $owner->password)) {
            throw new \Exception('Invalid credentials');
        }

        if (! $owner->isActive() || ! app(\Modules\Admin\Services\MobileIdentityStatusGuard::class)->isAccessAllowed($owner)) {
            throw new \Exception('Account is inactive');
        }

        // A correct password here activates the account too, rather than
        // bouncing the user to a screen that cannot complete (2026-07-26) —
        // unless the forced flow is on, where activation is the only way in.
        if ($owner->isFirstLogin()) {
            throw new FirstLoginRequiredException;
        }

        $token = $owner->createToken('brand-owner-token')->plainTextToken;

        return [
            'owner' => $owner,
            'token' => $token,
        ];
    }

    /**
     * Send OTP for password reset.
     */
    public function sendOtp(string $identifier, string $type): BrandOwnerOtp
    {
        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        BrandOwnerOtp::where('identifier', $identifier)->delete();

        $otpRecord = BrandOwnerOtp::create([
            'identifier' => $identifier,
            'otp' => Hash::make($otp),
            'type' => $type,
            'expires_at' => Carbon::now()->addMinutes(10),
            'is_used' => false,
        ]);

        if ($type === 'email') {
            $this->sendOtpByEmail($identifier, $otp);
        } else {
            $this->sendOtpBySms($identifier, $otp);
        }

        return $otpRecord;
    }

    /**
     * Verify OTP.
     */
    public function verifyOtp(string $identifier, string $otp): BrandOwnerOtp
    {
        $otpRecord = BrandOwnerOtp::where('identifier', $identifier)
            ->valid()
            ->latest()
            ->first();

        if (! $otpRecord) {
            throw new \Exception('Invalid or expired OTP');
        }

        if (! Hash::check($otp, $otpRecord->otp)) {
            throw new \Exception('Invalid OTP');
        }

        return $otpRecord;
    }

    /**
     * Generate reset token after OTP verification.
     */
    public function generateResetToken(string $identifier): string
    {
        $resetToken = bin2hex(random_bytes(32));

        BrandOwnerOtp::create([
            'identifier' => $identifier,
            'otp' => $resetToken,
            'type' => 'reset_token',
            'expires_at' => Carbon::now()->addHour(),
            'is_used' => false,
        ]);

        return $resetToken;
    }

    /**
     * Reset password using reset token.
     */
    public function resetPassword(string $identifier, string $resetToken, string $newPassword): BrandOwner
    {
        $otpRecord = BrandOwnerOtp::where('identifier', $identifier)
            ->where('type', 'reset_token')
            ->where('otp', $resetToken)
            ->where('expires_at', '>', Carbon::now())
            ->where('is_used', false)
            ->first();

        if (! $otpRecord) {
            throw new \Exception('Invalid or expired reset token');
        }

        $field = filter_var($identifier, FILTER_VALIDATE_EMAIL) ? 'email' : 'phone';
        $owner = BrandOwner::where($field, $identifier)->first();

        if (! $owner) {
            throw new \Exception('Brand Owner not found');
        }

        $owner->update([
            'password' => Hash::make($newPassword),
        ]);

        BrandOwnerPasswordChanged::dispatch($owner);

        $otpRecord->update(['is_used' => true]);

        BrandOwnerOtp::where('identifier', $identifier)->delete();

        return $owner;
    }

    /**
     * Logout.
     */
    public function logout(BrandOwner $owner): void
    {
        $owner->currentAccessToken()?->delete();
    }

    private function sendOtpByEmail(string $email, string $otp): void
    {
        $this->otpDelivery->sendEmail($email, $otp);
    }

    private function sendOtpBySms(string $phone, string $otp): void
    {
        $this->otpDelivery->sendSms($phone, $otp);
    }
}
