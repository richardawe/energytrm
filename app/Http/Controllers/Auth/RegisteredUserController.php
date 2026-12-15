<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\FormSendGuard;
use App\Support\TurnstileVerifier;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    public const FORM = 'register';

    /** Answer given when a registration is not accepted; reveals nothing about the address. */
    public const NEUTRAL_STATUS = 'Thanks. If we can accept your registration, you can now log in with your email and password. Please check your inbox for any next steps.';

    /**
     * Display the registration view.
     */
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request, TurnstileVerifier $turnstile, FormSendGuard $guard): RedirectResponse
    {
        // Bot check first, so a bot without a token cannot even probe which addresses are taken.
        if (! $turnstile->passes($request)) {
            return $this->neutral();
        }

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        if (! $guard->reserve(self::FORM, $request->email)) {
            return $this->neutral();
        }

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
        ]);

        event(new Registered($user));
        $guard->recordSend(self::FORM);

        Auth::login($user);

        return redirect(route('dashboard', absolute: false));
    }

    private function neutral(): RedirectResponse
    {
        return redirect()->route('login')->with('status', __(self::NEUTRAL_STATUS));
    }
}
