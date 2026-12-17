<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\GuestJourneyService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;
use App\Mail\WelcomeEmail;

class SocialAuthController extends Controller
{
    public function redirect(string $provider)
    {
        if (!in_array($provider, ["google", "facebook"])) {
            abort(404);
        }
        if (!$this->providerConfigured($provider)) {
            return redirect("/login")->with("error", ucfirst($provider) . " login is not configured yet. Please use email login or contact the administrator.");
        }
        return Socialite::driver($provider)->redirect();
    }

    public function callback(string $provider)
    {
        if (!in_array($provider, ["google", "facebook"])) {
            abort(404);
        }
        if (!$this->providerConfigured($provider)) {
            return redirect("/login")->with("error", ucfirst($provider) . " login is not configured yet.");
        }

        try {
            $socialUser = Socialite::driver($provider)->user();
        } catch (\Exception $e) {
            return redirect("/login")->with("error", "Social login failed. Please try again.");
        }

        $idField = $provider . "_id";
        $user = User::where($idField, $socialUser->getId())->first();

        if (!$user) {
            // Portal-side roles only: Google handing back an address that also
            // belongs to an HCT login must not sign the visitor in as staff.
            $user = User::findByEmailForRoles($socialUser->getEmail(), User::PORTAL_ROLES);
            if ($user) {
                $user->update([$idField => $socialUser->getId()]);
            } else {
                // Mirror the OAuth avatar locally (no-CDN spirit). On any failure
                // fall back to storing the remote URL so login never breaks.
                $avatar = $socialUser->getAvatar();
                if (!empty($avatar)) {
                    try {
                        $local = \App\Services\ImageUploadService::storeRemoteImage($avatar, 'users', 512);
                        if ($local) {
                            $avatar = $local;
                        }
                    } catch (\Throwable $e) {
                        Log::warning('Could not mirror OAuth avatar locally: ' . $e->getMessage());
                    }
                }

                $user = User::create([
                    "full_name" => $socialUser->getName(),
                    "email" => $socialUser->getEmail(),
                    "auth_type" => $provider,
                    $idField => $socialUser->getId(),
                    "avatar" => $avatar,
                    "user_role" => "traveller",
                ]);

                try {
                    Mail::to($user->email)->send(new WelcomeEmail($user->full_name ?: 'Traveller', \App\Support\SiteUrl::portal('/home')));
                } catch (\Throwable $e) {
                    Log::error('Welcome email failed for social signup [' . $user->id . ']: ' . $e->getMessage());
                }
            }
        }

        Auth::login($user, true);

        // The guest's journey joins the account the same way it does for a
        // sign-in by email.
        $guestTrip = session('guest_trip');
        $syncedTripId = null;
        $notes = [];
        if ($user->isTraveller() && !empty($guestTrip['experience_ids'] ?? [])) {
            [$syncedTripId, $notes] = app(GuestJourneyService::class)
                ->mergeInto($user, $guestTrip, session('guest_chat') ?: []);
        }
        session()->forget(['guest_chat', 'guest_trip']);

        // Something that could not come across is said, not dropped in silence.
        if ($notes) {
            session()->flash('error', implode(' ', $notes));
        }

        return match(true) {
            $user->isHct() => redirect('//' . config('app.admin_domain') . '/dashboard'),
            $user->isServiceProvider() => redirect("/sp/dashboard"),
            $syncedTripId !== null => redirect("/home?trip_id={$syncedTripId}&tab=journey"),
            default => redirect("/home"),
        };
    }

    private function providerConfigured(string $provider): bool
    {
        return !empty(config("services.{$provider}.client_id"))
            && !empty(config("services.{$provider}.client_secret"));
    }
}
